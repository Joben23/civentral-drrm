-- P6 Module 2: distribution records, destination receipt, and numeric integrity.
begin;

-- These checks validate existing rows in this transaction. Existing NOT NULL,
-- sign, and numeric(14,3) constraints continue to enforce their domains.
alter table public.relief_items
    add constraint relief_items_stock_finite check (current_stock not in ('NaN'::numeric, 'Infinity'::numeric, '-Infinity'::numeric)),
    add constraint relief_items_reorder_finite check (reorder_level not in ('NaN'::numeric, 'Infinity'::numeric, '-Infinity'::numeric));

alter table public.relief_distribution_items
    add constraint relief_distribution_items_quantity_finite check (quantity not in ('NaN'::numeric, 'Infinity'::numeric, '-Infinity'::numeric));

alter table public.relief_stock_movements
    add constraint relief_stock_movements_quantity_finite check (quantity not in ('NaN'::numeric, 'Infinity'::numeric, '-Infinity'::numeric));

alter table public.relief_distribution_beneficiary_items
    add constraint relief_assistance_items_quantity_finite check (quantity_received not in ('NaN'::numeric, 'Infinity'::numeric, '-Infinity'::numeric));

alter table public.relief_distributions
    add column location text,
    add column released_by_name text,
    add column received_at timestamptz,
    add column received_by_reference text,
    add column received_by_name text,
    add column receiving_entity text,
    add constraint relief_distribution_location_check check (
        location is null or (char_length(btrim(location)) between 1 and 240 and location !~ '[[:cntrl:]<>]')
    ),
    add constraint relief_distribution_receipt_check check (
        (received_at is null and received_by_reference is null and received_by_name is null and receiving_entity is null)
        or (status = 'RECEIVED' and received_at is not null
            and received_by_reference is not null and btrim(received_by_reference) <> ''
            and receiving_entity is not null and char_length(btrim(receiving_entity)) between 1 and 240
            and receiving_entity !~ '[[:cntrl:]<>]')
    );

alter function public.set_module2_updated_at() set search_path = pg_catalog, pg_temp;

create or replace function public.receive_relief_stock(
    p_item_id uuid, p_quantity numeric, p_actor_reference text,
    p_source text default null, p_reference_note text default null
)
returns jsonb language plpgsql security definer set search_path = pg_catalog, pg_temp as $function$
declare
    item_row public.relief_items%rowtype;
    resulting_stock numeric;
begin
    -- The application accepts 0.001 through 1,000,000,000 in thousandths.
    if p_quantity is null or p_quantity in ('NaN'::numeric, 'Infinity'::numeric, '-Infinity'::numeric)
        or p_quantity not between 0.001 and 1000000000 or p_quantity <> trunc(p_quantity, 3) then
        raise exception using errcode = 'RG007', message = 'INVALID_QUANTITY';
    end if;
    select * into item_row from public.relief_items where id = p_item_id and is_active for update;
    if not found then
        raise exception using errcode = 'RG002', message = 'ITEM_NOT_FOUND';
    end if;
    if item_row.current_stock is null or item_row.current_stock < 0
        or item_row.current_stock in ('NaN'::numeric, 'Infinity'::numeric, '-Infinity'::numeric) then
        raise exception using errcode = 'RG008', message = 'INVALID_INVENTORY_BALANCE';
    end if;
    resulting_stock := item_row.current_stock + p_quantity;
    if resulting_stock > 99999999999.999 then
        raise exception using errcode = 'RG009', message = 'INVENTORY_BALANCE_LIMIT';
    end if;
    update public.relief_items set current_stock = resulting_stock where id = p_item_id;
    insert into public.relief_stock_movements (relief_item_id, movement_type, quantity, source, reference_note, actor_reference)
    values (p_item_id, 'STOCK_IN', p_quantity, nullif(btrim(p_source), ''), nullif(btrim(p_reference_note), ''), p_actor_reference);
    return jsonb_build_object('item_id', p_item_id, 'current_stock', resulting_stock);
end;
$function$;

-- Keep the previous named parameters callable, with two optional fields added.
drop function public.release_relief_distribution(text, text, uuid, text, text, jsonb);
create function public.release_relief_distribution(
    p_client_reference text, p_destination_type text, p_destination_id uuid,
    p_notes text, p_actor_reference text, p_items jsonb,
    p_location text default null, p_released_by_name text default null
)
returns jsonb language plpgsql security definer set search_path = pg_catalog, pg_temp as $function$
declare
    v_distribution_id uuid;
    existing public.relief_distributions%rowtype;
    item_row public.relief_items%rowtype;
    item record;
    requested_items jsonb;
    stored_items jsonb;
    valid_items boolean;
    release_notes text := nullif(btrim(p_notes), '');
    release_location text := nullif(btrim(p_location), '');
    destination_barangay uuid := case when p_destination_type = 'BARANGAY' then p_destination_id end;
    destination_center uuid := case when p_destination_type = 'EVACUATION_CENTER' then p_destination_id end;
begin
    if p_client_reference is null or p_client_reference !~ '^[A-Za-z0-9_-]{16,100}$' then
        raise exception 'REFERENCE_REQUIRED';
    end if;
    if p_destination_type is null or p_destination_type not in ('BARANGAY', 'EVACUATION_CENTER')
        or (p_destination_type = 'BARANGAY' and not exists (
            select 1 from public.barangays where barangay_id = destination_barangay
        ))
        or (p_destination_type = 'EVACUATION_CENTER' and not exists (
            select 1 from public.evacuation_centers where evacuation_center_id = destination_center
        )) then
        raise exception using errcode = 'RG003', message = 'DESTINATION_NOT_FOUND';
    end if;
    if p_items is null or jsonb_typeof(p_items) <> 'array' then
        raise exception using errcode = 'RG007', message = 'ITEMS_REQUIRED';
    end if;
    select jsonb_agg(jsonb_build_object('item_id', line.item_id, 'quantity', line.quantity) order by line.item_id),
        count(*) > 0 and count(*) = count(distinct line.item_id) and bool_and(
            line.quantity is not null and line.quantity between 0.001 and 1000000000
            and line.quantity not in ('NaN'::numeric, 'Infinity'::numeric, '-Infinity'::numeric)
            and line.quantity = trunc(line.quantity, 3)
        )
    into requested_items, valid_items
    from jsonb_to_recordset(p_items) as line(item_id uuid, quantity numeric);
    if valid_items is not true then
        raise exception using errcode = 'RG007', message = 'INVALID_ITEMS';
    end if;

    -- The unique-key claim serializes concurrent retries before any stock lock.
    insert into public.relief_distributions (
        client_reference, destination_type, barangay_id, evacuation_center_id, status,
        notes, location, responsible_user_reference, released_by_name
    ) values (
        p_client_reference, p_destination_type, destination_barangay, destination_center, 'RELEASED',
        release_notes, release_location, p_actor_reference, nullif(left(btrim(p_released_by_name), 180), '')
    )
    on conflict (client_reference) do nothing
    returning id into v_distribution_id;

    if v_distribution_id is null then
        select * into strict existing from public.relief_distributions where client_reference = p_client_reference;
        select jsonb_agg(jsonb_build_object('item_id', line.relief_item_id, 'quantity', line.quantity) order by line.relief_item_id)
        into stored_items
        from public.relief_distribution_items as line where line.distribution_id = existing.id;
        if existing.responsible_user_reference is distinct from p_actor_reference
            or existing.destination_type is distinct from p_destination_type
            or existing.barangay_id is distinct from destination_barangay
            or existing.evacuation_center_id is distinct from destination_center
            or existing.notes is distinct from release_notes
            or existing.location is distinct from release_location
            or stored_items is distinct from requested_items then
            raise exception using errcode = 'RG004', message = 'RELEASE_REFERENCE_CONFLICT';
        end if;
        return jsonb_build_object('distribution_id', existing.id, 'status', existing.status, 'idempotent', true);
    end if;

    -- Lock items in a consistent order so multi-item releases serialize safely.
    for item in select * from jsonb_to_recordset(requested_items) as line(item_id uuid, quantity numeric) order by line.item_id loop
        select * into item_row from public.relief_items where id = item.item_id and is_active for update;
        if not found then
            raise exception using errcode = 'RG002', message = 'ITEM_NOT_FOUND';
        end if;
        if item_row.current_stock is null or item_row.current_stock < 0
            or item_row.current_stock in ('NaN'::numeric, 'Infinity'::numeric, '-Infinity'::numeric) then
            raise exception using errcode = 'RG008', message = 'INVALID_INVENTORY_BALANCE';
        end if;
        if item_row.current_stock < item.quantity then
            raise exception using errcode = 'RG001', message = 'INSUFFICIENT_STOCK';
        end if;
        insert into public.relief_distribution_items (distribution_id, relief_item_id, quantity)
        values (v_distribution_id, item.item_id, item.quantity);
        update public.relief_items set current_stock = current_stock - item.quantity where id = item.item_id;
        insert into public.relief_stock_movements (relief_item_id, movement_type, quantity, distribution_id, actor_reference)
        values (item.item_id, 'DISTRIBUTION_RELEASE', item.quantity, v_distribution_id, p_actor_reference);
    end loop;
    return jsonb_build_object('distribution_id', v_distribution_id, 'status', 'RELEASED', 'idempotent', false);
exception when invalid_text_representation or numeric_value_out_of_range then
    raise exception using errcode = 'RG007', message = 'INVALID_ITEMS';
end;
$function$;

create function public.confirm_relief_distribution_receipt(
    p_distribution_id uuid, p_actor_reference text, p_actor_name text, p_receiving_entity text
)
returns jsonb language plpgsql security definer set search_path = pg_catalog, pg_temp as $function$
declare
    existing public.relief_distributions%rowtype;
    entity text := nullif(btrim(p_receiving_entity), '');
begin
    if entity is null or char_length(entity) > 240 or entity ~ '[[:cntrl:]<>]'
        or p_actor_reference is null or btrim(p_actor_reference) = '' then
        raise exception 'INVALID_RECEIPT';
    end if;
    select * into existing from public.relief_distributions where id = p_distribution_id for update;
    if existing.status = 'RECEIVED' then
        if existing.received_by_reference = p_actor_reference and existing.receiving_entity = entity then
            return jsonb_build_object('distribution_id', p_distribution_id, 'status', 'RECEIVED', 'idempotent', true);
        end if;
        raise exception using errcode = 'RG006', message = 'RECEIPT_ALREADY_CONFIRMED';
    end if;
    if existing.status is distinct from 'RELEASED' then
        raise exception using errcode = 'RG005', message = 'RELEASED_DISTRIBUTION_REQUIRED';
    end if;
    update public.relief_distributions
    set status = 'RECEIVED', received_at = clock_timestamp(), received_by_reference = p_actor_reference,
        received_by_name = nullif(left(btrim(p_actor_name), 180), ''), receiving_entity = entity
    where id = p_distribution_id;
    return jsonb_build_object('distribution_id', p_distribution_id, 'status', 'RECEIVED', 'idempotent', false);
end;
$function$;

-- Destination receipt can precede household allocation. Keep the existing
-- stock-independent assistance rules and extend only the status gate.
create or replace function public.record_relief_beneficiary_assistance(
    p_beneficiary_id uuid, p_distribution_id uuid, p_served_by_reference text, p_notes text, p_items jsonb
)
returns jsonb language plpgsql security definer set search_path = pg_catalog, pg_temp as $function$
declare
    assistance_id uuid;
    item_entry jsonb;
    v_distribution_item_id uuid;
    requested_quantity numeric;
    released_quantity numeric;
    allocated_quantity numeric;
begin
    if p_items is null or jsonb_typeof(p_items) is distinct from 'array' then
        raise exception 'ITEMS_REQUIRED';
    end if;
    if jsonb_array_length(p_items) = 0 then
        raise exception 'ITEMS_REQUIRED';
    end if;
    if not exists (select 1 from public.relief_beneficiaries where id = p_beneficiary_id) then
        raise exception 'BENEFICIARY_NOT_FOUND';
    end if;
    perform 1 from public.relief_distributions where id = p_distribution_id and status in ('RELEASED', 'RECEIVED') for update;
    if not found then raise exception 'RELEASED_DISTRIBUTION_REQUIRED'; end if;
    if exists (select 1 from public.relief_distribution_beneficiaries where beneficiary_id = p_beneficiary_id and distribution_id = p_distribution_id) then
        raise exception using errcode = 'RG012', message = 'DUPLICATE_ASSISTANCE';
    end if;
    insert into public.relief_distribution_beneficiaries (beneficiary_id, distribution_id, served_by_reference, notes)
    values (p_beneficiary_id, p_distribution_id, p_served_by_reference, nullif(btrim(p_notes), ''))
    returning id into assistance_id;
    for item_entry in select value from jsonb_array_elements(p_items) loop
        v_distribution_item_id := (item_entry->>'distribution_item_id')::uuid;
        requested_quantity := (item_entry->>'quantity_received')::numeric;
        if requested_quantity is null or requested_quantity in ('NaN'::numeric, 'Infinity'::numeric, '-Infinity'::numeric)
            or requested_quantity not between 0.001 and 1000000000 or requested_quantity <> trunc(requested_quantity, 3) then
            raise exception using errcode = 'RG007', message = 'INVALID_QUANTITY';
        end if;
        select rdi.quantity into released_quantity from public.relief_distribution_items as rdi where rdi.id = v_distribution_item_id and rdi.distribution_id = p_distribution_id for update;
        if not found then raise exception 'ITEM_NOT_IN_DISTRIBUTION'; end if;
        select coalesce(sum(rdbi.quantity_received), 0) into allocated_quantity from public.relief_distribution_beneficiary_items as rdbi where rdbi.distribution_item_id = v_distribution_item_id;
        if allocated_quantity + requested_quantity > released_quantity then
            raise exception using errcode = 'RG011', message = 'ALLOCATION_EXCEEDS_RELEASED';
        end if;
        insert into public.relief_distribution_beneficiary_items (assistance_id, distribution_item_id, quantity_received)
        values (assistance_id, v_distribution_item_id, requested_quantity);
    end loop;
    return jsonb_build_object('id', assistance_id, 'beneficiary_id', p_beneficiary_id, 'distribution_id', p_distribution_id);
exception when invalid_text_representation or numeric_value_out_of_range then
    raise exception using errcode = 'RG007', message = 'INVALID_QUANTITY';
end;
$function$;

-- Operational records are written only by their transaction RPCs.
revoke all on table public.relief_distributions, public.relief_distribution_items, public.relief_stock_movements,
    public.relief_distribution_beneficiaries, public.relief_distribution_beneficiary_items from service_role;
grant select on table public.relief_distributions, public.relief_distribution_items, public.relief_stock_movements,
    public.relief_distribution_beneficiaries, public.relief_distribution_beneficiary_items to service_role;

-- Creation uses the stock default. Metadata updates cannot modify the balance.
revoke all on table public.relief_items from public, anon, authenticated, service_role;
revoke insert (current_stock), update (current_stock) on table public.relief_items from public, anon, authenticated, service_role;
grant select on table public.relief_items to service_role;
grant insert (item_name, category, unit, reorder_level, is_active),
    update (item_name, category, unit, reorder_level, is_active) on table public.relief_items to service_role;

revoke all on function public.release_relief_distribution(text, text, uuid, text, text, jsonb, text, text),
    public.confirm_relief_distribution_receipt(uuid, text, text, text),
    public.record_relief_beneficiary_assistance(uuid, uuid, text, text, jsonb),
    public.receive_relief_stock(uuid, numeric, text, text, text) from public, anon, authenticated;
grant execute on function public.release_relief_distribution(text, text, uuid, text, text, jsonb, text, text),
    public.confirm_relief_distribution_receipt(uuid, text, text, text),
    public.record_relief_beneficiary_assistance(uuid, uuid, text, text, jsonb),
    public.receive_relief_stock(uuid, numeric, text, text, text) to service_role;

-- Fail closed on effective grants inherited from another role or supplied by
-- target database configuration. Direct revokes alone cannot remove those.
do $privileges$
declare
    api_role text;
    rpc regprocedure;
begin
    foreach api_role in array array['anon', 'authenticated', 'service_role'] loop
        if has_column_privilege(api_role, 'public.relief_items', 'current_stock', 'INSERT')
            or has_column_privilege(api_role, 'public.relief_items', 'current_stock', 'UPDATE')
            or has_table_privilege(api_role, 'public.relief_items', 'DELETE, TRUNCATE') then
            raise exception 'Unexpected direct relief inventory write privilege for %', api_role;
        end if;
    end loop;

    foreach rpc in array array[
        'public.release_relief_distribution(text,text,uuid,text,text,jsonb,text,text)'::regprocedure,
        'public.confirm_relief_distribution_receipt(uuid,text,text,text)'::regprocedure,
        'public.record_relief_beneficiary_assistance(uuid,uuid,text,text,jsonb)'::regprocedure,
        'public.receive_relief_stock(uuid,numeric,text,text,text)'::regprocedure
    ] loop
        if has_function_privilege('anon', rpc::oid, 'EXECUTE')
            or has_function_privilege('authenticated', rpc::oid, 'EXECUTE')
            or not has_function_privilege('service_role', rpc::oid, 'EXECUTE') then
            raise exception 'Unexpected relief RPC execute privileges for %', rpc;
        end if;
    end loop;
end;
$privileges$;

notify pgrst, 'reload schema';
commit;
