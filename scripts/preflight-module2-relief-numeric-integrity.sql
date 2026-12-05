-- Run with a read-only account that can see all Module 2 rows.
-- An empty result means no violations were found in that snapshot.
-- Reconcile any flagged records against the ledger before migration.
begin transaction isolation level repeatable read read only;
-- Treat incomplete visibility from RLS as an error.
set local row_security = off;

with numeric_fields as (
    select 'relief_items' as table_name, field.column_name, item.id as record_id,
        field.amount, 0::numeric as minimum, 99999999999.999::numeric as maximum, 3 as decimal_places
    from public.relief_items as item
    cross join lateral (values
        ('current_stock', item.current_stock),
        ('reorder_level', item.reorder_level)
    ) as field(column_name, amount)
    union all
    select 'relief_distribution_items', 'quantity', line.id, line.quantity, 0.001, 99999999999.999, 3
    from public.relief_distribution_items as line
    union all
    select 'relief_stock_movements', 'quantity', movement.id, movement.quantity, 0.001, 99999999999.999, 3
    from public.relief_stock_movements as movement
    union all
    select 'relief_distribution_beneficiary_items', 'quantity_received', allocation.id,
        allocation.quantity_received, 0.001, 99999999999.999, 3
    from public.relief_distribution_beneficiary_items as allocation
    union all
    select 'relief_beneficiaries', 'household_size', household.id, household.household_size::numeric, 1, 1000, 0
    from public.relief_beneficiaries as household
),
violations as (
    select table_name, column_name, record_id,
        case
            when amount is null then 'unexpected_null'
            when amount = 'NaN'::numeric then 'not_a_number'
            when amount = 'Infinity'::numeric then 'positive_infinity'
            when amount = '-Infinity'::numeric then 'negative_infinity'
            when amount < 0 then 'negative_value'
            when amount = 0 and minimum > 0 then 'zero_not_allowed'
            when amount < minimum then 'below_minimum'
            when amount > maximum then 'above_maximum'
            when amount <> trunc(amount, decimal_places) then 'invalid_decimal_scale'
        end as reason
    from numeric_fields
),
allocation_overruns as (
    select 'relief_distribution_items' as table_name, 'quantity' as column_name, line.id as record_id,
        'total_household_allocations_exceed_released_quantity' as reason
    from public.relief_distribution_items as line
    join public.relief_distribution_beneficiary_items as allocation on allocation.distribution_item_id = line.id
    where line.quantity between 0.001 and 99999999999.999
        and allocation.quantity_received between 0.001 and 99999999999.999
    group by line.id, line.quantity
    having sum(allocation.quantity_received) > line.quantity
)
select table_name, column_name, record_id, reason from violations where reason is not null
union all
select table_name, column_name, record_id, reason from allocation_overruns
order by table_name, column_name, record_id, reason;

commit;
