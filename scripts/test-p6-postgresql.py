"""Run the P6 cases using psql and a fresh, dedicated native Windows database.

The administrator uses libpq's password file (set PGPASSFILE externally).
Only the explicitly named empty loopback database is accepted. Synthetic rows
and schema evidence remain in that database. The temporary test login is removed.
"""

import base64
import hashlib
import hmac
import json
import os
from pathlib import Path
import queue
import re
import secrets
import subprocess
import threading
import time


ROOT = Path(__file__).resolve().parents[1]
PSQL = Path("D:/postresql/bin/psql.exe")
DATABASE = "civentral_p6_test"
MIGRATIONS = ROOT / "supabase" / "migrations"
FOUNDATION = MIGRATIONS / "20260911000100_module2_relief_goods_foundation.sql"
ASSISTANCE = MIGRATIONS / "20260911000200_module2_beneficiary_assistance.sql"
P6 = MIGRATIONS / "20261202000100_module2_distribution_records.sql"
PREFLIGHT = ROOT / "scripts" / "preflight-module2-relief-numeric-integrity.sql"
GUARD = f"""
do $isolation$
begin
    if current_database() <> '{DATABASE}' or inet_server_addr() is distinct from '127.0.0.1'::inet
        or inet_server_port() is distinct from 5432 then
        raise exception 'Refusing to use a database outside the P6 fixture endpoint';
    end if;
end;
$isolation$;
"""


def uid(index):
    return f"00000000-0000-4000-8000-{index:012d}"


def literal(value):
    return "'" + value.replace("'", "''") + "'"


def reference(case, attempt="a"):
    return f"p6-native-case-{case:02d}-{attempt}"


def items(*lines):
    return literal(json.dumps([{"item_id": uid(item), "quantity": quantity} for item, quantity in lines]))


def release(case, lines, attempt="a", location=None):
    suffix = f", p_location => {literal(location)}, p_released_by_name => 'Fixture officer'" if location else ""
    return (
        "select public.release_relief_distribution("
        f"p_client_reference => {literal(reference(case, attempt))}, p_destination_type => 'BARANGAY',"
        f"p_destination_id => '{uid(1)}', p_notes => null, p_actor_reference => 'fixture-release',"
        f"p_items => {items(*lines)}::jsonb{suffix});"
    )


def scram_verifier(password):
    salt = secrets.token_bytes(16)
    salted = hashlib.pbkdf2_hmac("sha256", password.encode(), salt, 4096)
    client_key = hmac.digest(salted, b"Client Key", "sha256")
    stored = hashlib.sha256(client_key).digest()
    server = hmac.digest(salted, b"Server Key", "sha256")
    return "SCRAM-SHA-256$4096:" + base64.b64encode(salt).decode() + "$" + ":".join(
        base64.b64encode(key).decode() for key in (stored, server)
    )


class Suite:
    def __init__(self):
        suffix = secrets.token_hex(4)
        self.owner = "p6_fixture_owner_" + suffix
        self.login = "p6_fixture_login_" + suffix
        self.password = secrets.token_urlsafe(32)
        self.provisioned = False
        self.executions = 0
        self.case_count = 0

    def command(self, admin):
        return [
            str(PSQL), "-X", "-w", "-h", "127.0.0.1", "-p", "5432",
            "-d", DATABASE, "-U", "postgres" if admin else self.login,
            "-qAt", "-v", "ON_ERROR_STOP=1", "-v", "VERBOSITY=verbose",
        ]

    def environment(self, admin, name):
        env = {key: value for key, value in os.environ.items() if not key.upper().startswith("PG")}
        env["PGAPPNAME"] = name
        env["PGCLIENTENCODING"] = "UTF8"
        env["PGCONNECT_TIMEOUT"] = "5"
        if admin:
            if os.environ.get("PGPASSFILE"):
                env["PGPASSFILE"] = os.environ["PGPASSFILE"]
        else:
            env["PGPASSWORD"] = self.password
        return env

    def sql(self, query, *, role=None, admin=False, error=None, name="p6-native"):
        script = GUARD + (f"set role {role};\n" if role else "") + query + "\n"
        try:
            result = subprocess.run(
                self.command(admin), env=self.environment(admin, name), input=script, text=True,
                encoding="utf-8", capture_output=True, timeout=35, check=False,
            )
        except subprocess.TimeoutExpired:
            raise AssertionError(f"{name}: psql timed out") from None
        return self.outcome(result.returncode, result.stdout, result.stderr, error)

    def outcome(self, code, output, errors, expected=None):
        if code != 2:
            self.executions += 1
        found = re.search(r"ERROR:\s+([0-9A-Z]{5}):", errors)
        state = found.group(1) if found else None
        if expected is not None:
            if code == 0 or state not in expected.split("|"):
                raise AssertionError(f"Expected SQLSTATE {expected}; exit {code}, state {state}: {errors}")
            return state
        if code != 0:
            raise AssertionError(f"psql exit {code}, state {state}: {errors}")
        return output.strip()

    def api(self, query, **options):
        return self.sql(query, role="service_role", **options)

    def fixture(self, query, **options):
        return self.sql(query, role=self.owner, **options)

    def case(self, number, text, **evidence):
        self.case_count += 1
        print(f"{number:02d} PASS {text} " + json.dumps(evidence, sort_keys=True), flush=True)

    def snapshot(self, case, *stock):
        ids = ",".join(literal(uid(item)) for item in stock)
        prefix = literal(f"p6-native-case-{case:02d}-%")
        return json.loads(self.api(f"""
            select jsonb_build_object(
                'stock', (select jsonb_agg(current_stock::text order by id) from public.relief_items where id in ({ids})),
                'distributions', (select count(*) from public.relief_distributions where client_reference like {prefix}),
                'lines', (select count(*) from public.relief_distribution_items where relief_item_id in ({ids})),
                'ledger', (select count(*) from public.relief_stock_movements where relief_item_id in ({ids}))
            );
        """))

    def stock(self, item, amount):
        self.fixture(f"""
            insert into public.relief_items(id, item_name, category, unit, current_stock)
            values ('{uid(item)}', 'Synthetic {item}', 'Test', 'kg', {amount});
        """)

    def provision(self):
        identity = self.sql("""
            select current_database(), inet_server_addr(), inet_server_port(),
                current_setting('server_version'), current_user;
        """, admin=True)
        objects = self.sql("""
            select nspname from pg_namespace
            where nspname not in ('pg_catalog','information_schema','public') and nspname not like 'pg_%'
            union all
            select c.relname from pg_class c join pg_namespace n on n.oid=c.relnamespace where n.nspname='public'
            union all
            select p.proname from pg_proc p join pg_namespace n on n.oid=p.pronamespace where n.nspname='public'
            union all
            select extname from pg_extension where extname<>'plpgsql';
        """, admin=True)
        if objects:
            raise AssertionError("The target has user objects. A verified empty fixture database is required.")
        print(f"IDENTITY {identity}; empty user schema; no operational rows", flush=True)
        existing_roles = json.loads(self.sql("""
            select coalesce(jsonb_agg(jsonb_build_object(
                'name', rolname, 'login', rolcanlogin, 'super', rolsuper, 'bypass', rolbypassrls,
                'create_db', rolcreatedb, 'create_role', rolcreaterole, 'replicate', rolreplication
            )), '[]') from pg_roles where rolname in ('anon','authenticated','service_role');
        """, admin=True))
        for role in existing_roles:
            if (
                any(role[key] for key in ("login", "super", "create_db", "create_role", "replicate"))
                or role["bypass"] != (role["name"] == "service_role")
            ):
                raise AssertionError(f"Existing role {role['name']} differs from the expected local API role")
        known_roles = {role["name"] for role in existing_roles}
        new_roles = [role for role in ("anon", "authenticated", "service_role") if role not in known_roles]
        role_sql = "".join(
            f"create role {role} nologin {'bypassrls' if role == 'service_role' else 'nobypassrls'};\n"
            for role in new_roles
        )
        self.sql(f"""
            begin;
            set local log_statement = 'none';
            {role_sql}
            create role {self.owner} nologin;
            create role {self.login} login noinherit password {literal(scram_verifier(self.password))};
            grant {self.owner}, anon, authenticated, service_role to {self.login};
            grant usage, create on schema public to {self.owner};
            commit;
        """, admin=True)
        self.provisioned = True
        self.fixture(f"""
            create table public.barangays (barangay_id uuid primary key, name text not null);
            create table public.evacuation_centers (evacuation_center_id uuid primary key, name text not null);
            insert into public.barangays values ('{uid(1)}','Synthetic barangay');
            insert into public.evacuation_centers values ('{uid(2)}','Synthetic evacuation center');
            grant select on public.barangays, public.evacuation_centers to service_role;
            alter default privileges in schema public grant all on tables to anon, authenticated, service_role;
            alter default privileges in schema public grant execute on functions to anon, authenticated, service_role;
        """)
        for migration in (FOUNDATION, ASSISTANCE):
            self.fixture(self.include(migration))
            print(f"PREREQUISITE PASS {migration.name}", flush=True)
        print(f"LOCAL SUBSTITUTE roles created={new_roles}; migrations owned by {self.owner}", flush=True)

    @staticmethod
    def include(path):
        return "\\i " + literal(path.as_posix())

    def legacy(self):
        self.stock(3, 0)
        self.fixture(f"""
            insert into public.relief_beneficiaries(id, household_head_name, barangay_id, household_size, created_by_reference)
            values ('{uid(4)}','Synthetic household','{uid(1)}',3,'fixture');
        """)
        self.api(f"select public.receive_relief_stock('{uid(3)}',10,'fixture-stock');")
        self.api(release(1, [(3, "3.000")]))
        self.api(f"""
            select public.record_relief_beneficiary_assistance(
                '{uid(4)}', d.id, 'fixture', null,
                jsonb_build_array(jsonb_build_object('distribution_item_id', l.id, 'quantity_received', 1.125))
            ) from public.relief_distributions d join public.relief_distribution_items l on l.distribution_id=d.id
            where d.client_reference={literal(reference(1))};
        """)

        def legacy_record():
            return json.loads(self.api(f"""
                select jsonb_build_object(
                    'item', (select to_jsonb(i) from public.relief_items i where id='{uid(3)}'),
                    'distribution', (select to_jsonb(d) - array['location','released_by_name','received_at',
                        'received_by_reference','received_by_name','receiving_entity'] from public.relief_distributions d
                        where client_reference={literal(reference(1))}),
                    'items', (select jsonb_agg(to_jsonb(l) order by id) from public.relief_distribution_items l),
                    'ledger', (select jsonb_agg(to_jsonb(m) order by id) from public.relief_stock_movements m),
                    'assistance', (select jsonb_agg(to_jsonb(a) order by id) from public.relief_distribution_beneficiaries a),
                    'allocations', (select jsonb_agg(to_jsonb(a) order by id) from public.relief_distribution_beneficiary_items a)
                );
            """))

        before = legacy_record()
        baseline = self.snapshot(1, 3)
        assert self.api(self.include(PREFLIGHT)) == ""
        self.stock(5, "'NaN'::numeric")
        flagged = self.api(self.include(PREFLIGHT))
        assert flagged == f"relief_items|current_stock|{uid(5)}|not_a_number", flagged
        failure = self.fixture(self.include(P6), error="23514")
        assert self.fixture(f"""
            select current_stock::text, not exists(
                select from information_schema.columns where table_schema='public'
                and table_name='relief_distributions' and column_name='location'
            ), to_regprocedure('public.release_relief_distribution(text,text,uuid,text,text,jsonb)') is not null,
            not exists(select from pg_constraint where conname='relief_items_stock_finite')
            from public.relief_items where id='{uid(5)}';
        """) == "NaN|t|t|t"
        assert legacy_record() == before
        self.case(11, "invalid legacy fixture rejects P6 and rolls back DDL", sqlstate=failure,
                  finding=flagged, invalid_stock_after="NaN", unaffected=baseline)
        self.fixture(f"delete from public.relief_items where id='{uid(5)}' and current_stock='NaN'::numeric;")
        assert self.api(self.include(PREFLIGHT)) == ""
        self.fixture(self.include(P6))
        print(f"MIGRATION PASS {P6.name}", flush=True)
        after = self.snapshot(1, 3)
        assert legacy_record() == before and baseline == after
        assert self.api("""
            select location is null and released_by_name is null and received_at is null
                and receiving_entity is null from public.relief_distributions;
        """) == "t"
        self.case(1, "valid legacy rows and timestamps preserved", before=baseline, after=after)

    def concurrent(self, first_sql, second_sql, second_error=None):
        first_name = "p6-holds-" + secrets.token_hex(4)
        second_name = "p6-waits-" + secrets.token_hex(4)
        first = subprocess.Popen(
            self.command(False), env=self.environment(False, first_name), stdin=subprocess.PIPE,
            stdout=subprocess.PIPE, stderr=subprocess.PIPE, text=True, encoding="utf-8",
        )
        if first.stdout is None or first.stdin is None:
            raise AssertionError("First connection closed before launch")
        other_result = queue.Queue()
        worker = None
        try:
            first.stdin.write(GUARD + "set role service_role;\nbegin;\n" + first_sql + "\nselect 'P6_LOCK_HELD';\n")
            first.stdin.flush()
            holding = ""
            for _ in range(20):
                if first.poll() is not None:
                    raise AssertionError("First connection closed before lock: " + first.stderr.read())
                holding = self.sql(f"""
                    select pid from pg_stat_activity where application_name={literal(first_name)}
                        and state='idle in transaction' and query like '%P6_LOCK_HELD%';
                """)
                if holding:
                    break
                time.sleep(0.1)
            assert holding, "The first connection never held an open transaction after its write"

            def run_second():
                try:
                    other_result.put(self.api(second_sql, error=second_error, name=second_name))
                except Exception as error:
                    other_result.put(error)

            worker = threading.Thread(target=run_second, daemon=True)
            worker.start()
            lock = ""
            for _ in range(15):
                lock = self.sql(f"""
                    select holder.pid, waiter.pid, waiter.wait_event
                    from pg_stat_activity holder cross join pg_stat_activity waiter
                    where holder.application_name={literal(first_name)}
                        and waiter.application_name={literal(second_name)}
                        and holder.pid<>waiter.pid and waiter.wait_event_type='Lock'
                        and holder.pid=any(pg_blocking_pids(waiter.pid));
                """)
                if lock:
                    break
                time.sleep(0.1)
            assert lock, "The second connection never demonstrably waited for the first"
            first.stdin.write("commit;\n\\q\n")
            first.stdin.flush()
            first.wait(timeout=10)
            first_output = self.outcome(first.returncode, first.stdout.read(), first.stderr.read()).splitlines()
            assert first_output[-1] == "P6_LOCK_HELD"
            result = other_result.get(timeout=15)
            if isinstance(result, Exception):
                raise result
            return json.loads(first_output[-2]), result, lock
        finally:
            if first.poll() is None:
                first.kill()
                first.wait(timeout=10)
            if worker:
                worker.join(timeout=15)
            first.stdin.close()
            first.stdout.close()
            first.stderr.close()

    def run(self):
        self.provision()
        self.legacy()
        self.numeric_cases()
        receipt_id = self.release_cases()
        self.receipt_cases(receipt_id)
        self.permissions()
        assert self.api(self.include(PREFLIGHT)) == ""
        assert self.case_count == 25, self.case_count

    def numeric_cases(self):
        self.stock(10, 5)
        update = f"update public.relief_items set current_stock={{}} where id='{uid(10)}';"
        self.case(2, "NaN balance rejected by constraint",
                  sqlstate=self.fixture(update.format("'NaN'::numeric"), error="23514"))
        states = [self.fixture(update.format(literal(value) + "::numeric"), error="22003|23514")
                  for value in ("Infinity", "-Infinity")]
        self.case(3, "both infinities rejected", sqlstates=states)
        self.case(4, "negative and null balance rejected",
                  sqlstates=[self.fixture(update.format("-1"), error="23514"),
                             self.fixture(update.format("null"), error="23502")])
        invalid = ["NaN", "Infinity", "-Infinity", "0", "-1", None, "0.0015", "1000000000.001"]
        before = self.snapshot(5, 10)
        states = [self.api(release(5, [(10, value)]), error="RG007") for value in invalid]
        line_state = self.fixture(f"""
            update public.relief_distribution_items set quantity='NaN'::numeric where relief_item_id='{uid(3)}';
        """, error="23514")
        assert self.snapshot(5, 10) == before
        self.case(5, "invalid release amounts rejected", before=before, after=before, sqlstates=states,
                  direct_line=line_state)
        before = self.snapshot(6, 10)
        states = [self.api(
            f"select public.receive_relief_stock('{uid(10)}',"
            f"{'null' if value is None else literal(value) + '::numeric'},'fixture');", error="RG007"
        ) for value in invalid]
        assert self.snapshot(6, 10) == before
        self.stock(11, "99999999999.999")
        overflow = self.api(f"select public.receive_relief_stock('{uid(11)}',0.001,'fixture');", error="RG009")
        assert self.snapshot(6, 11)["stock"] == ["99999999999.999"]
        self.case(6, "invalid stock receipts and a valid quantity that would overflow are rejected",
                  before=before, after=before, sqlstates=states, overflow=overflow)

        # Deliberately relax just the fixture constraints to exercise the RPCs'
        # defense against corrupted balances independently of the new checks.
        with_constraints = self.fixture("""
            select string_agg(format('add constraint %I %s', conname, pg_get_constraintdef(oid)), ', ')
            from pg_constraint where conrelid='public.relief_items'::regclass
                and conname in ('relief_items_stock_finite','relief_items_stock_nonnegative');
        """)
        assert "relief_items_stock_finite" in with_constraints and "relief_items_stock_nonnegative" in with_constraints
        self.stock(19, 1)
        self.fixture("""
            alter table public.relief_items drop constraint relief_items_stock_finite,
                drop constraint relief_items_stock_nonnegative, alter column current_stock drop not null,
                alter column current_stock type numeric;
        """)
        try:
            release_errors, receive_errors = {}, {}
            for label, value in [
                ("NaN", "'NaN'::numeric"), ("Infinity", "'Infinity'::numeric"),
                ("-Infinity", "'-Infinity'::numeric"), ("negative", "-1"), ("null", "null"),
            ]:
                self.fixture(f"update public.relief_items set current_stock={value} where id='{uid(19)}';")
                before = self.snapshot(9, 19)
                release_errors[label] = self.api(release(9, [(19, "0.500")]), error="RG008")
                receive_errors[label] = self.api(f"select public.receive_relief_stock('{uid(19)}',1,'fixture');", error="RG008")
                assert before == self.snapshot(9, 19) and before["ledger"] == 0 and before["lines"] == 0
            self.case(9, "release refuses corrupted legacy stock", unchanged=True, errors=release_errors)
            self.case(10, "stock receipt refuses corrupted legacy stock", unchanged=True, errors=receive_errors)
        finally:
            self.fixture(f"""
                delete from public.relief_items where id='{uid(19)}';
                alter table public.relief_items alter column current_stock type numeric(14,3),
                    alter column current_stock set not null, {with_constraints};
            """)

    def release_cases(self):
        self.stock(12, "10.125")
        before = self.snapshot(12, 12)
        first = json.loads(self.api(release(12, [(12, "3.125")])))
        replay = json.loads(self.api(release(12, [(12, "3.125")])))
        after = self.snapshot(12, 12)
        assert not first["idempotent"] and replay["idempotent"] and first["distribution_id"] == replay["distribution_id"]
        assert after == dict(stock=["7.000"], distributions=1, lines=1, ledger=1), after
        self.case(12, "one exact deduction despite replay", before=before, after=after,
                  outcomes=[first["idempotent"], replay["idempotent"]])
        invalid_ledger = [self.fixture(
            f"update public.relief_stock_movements set quantity={value} where relief_item_id='{uid(12)}';", error=error
        ) for value, error in [("'NaN'::numeric", "23514"), ("0", "23514"), ("-1", "23514"), ("null", "23502")]]
        assert self.snapshot(12, 12) == after
        self.case(7, "invalid ledger updates rejected", sqlstates=invalid_ledger, after=after)
        conflict = self.api(release(12, [(12, "2.125")]), error="RG004")
        assert self.snapshot(12, 12) == after
        self.case(17, "conflicting replay rejected", sqlstate=conflict, before=after, after=after)

        self.stock(13, "1.250")
        self.stock(14, "2.125")
        self.stock(114, "0.500")
        for case, lines, initial in [
            (13, [(13, "1.251")], (13,)),
            (14, [(114, "0.501"), (14, "2.000")], (14, 114)),
        ]:
            before = self.snapshot(case, *initial)
            state = self.api(release(case, lines), error="RG001")
            assert self.snapshot(case, *initial) == before
            self.case(case, "insufficient stock rolls back all writes", before=before, after=before, sqlstate=state)

        self.stock(15, 5)
        before = self.snapshot(15, 15)
        first, second, pids = self.concurrent(
            release(15, [(15, "4.000")]), release(15, [(15, "4.000")], "b"), "RG001"
        )
        after = self.snapshot(15, 15)
        assert not first["idempotent"] and after == dict(stock=["1.000"], distributions=1, lines=1, ledger=1)
        self.case(15, "concurrent releases serialize stock", lock=pids, before=before, after=after, second=second)

        self.stock(16, 5)
        before = self.snapshot(16, 16)
        first, result, pids = self.concurrent(release(16, [(16, "4.000")]), release(16, [(16, "4.000")]))
        second = json.loads(result)
        after = self.snapshot(16, 16)
        assert first["distribution_id"] == second["distribution_id"] and not first["idempotent"] and second["idempotent"]
        assert after == dict(stock=["1.000"], distributions=1, lines=1, ledger=1)
        self.case(16, "concurrent same-key releases create one header", lock=pids, before=before, after=after,
                  second_idempotent=second["idempotent"])
        return first["distribution_id"]

    def report_totals(self):
        return json.loads(self.api("""
            with cohort as (
                select id from public.relief_distributions where status in ('RELEASED', 'RECEIVED')
                and distributed_at >= date_trunc('day', now() at time zone 'Asia/Manila') at time zone 'Asia/Manila'
                and distributed_at < (date_trunc('day', now() at time zone 'Asia/Manila') + interval '1 day') at time zone 'Asia/Manila'
            ), item_totals as (
                select i.item_name, i.unit, sum(l.quantity)::text as quantity
                from cohort c join public.relief_distribution_items l on l.distribution_id=c.id
                join public.relief_items i on i.id=l.relief_item_id group by i.id
            )
            select jsonb_build_object(
                'distributions', (select count(*) from cohort),
                'households', (select count(distinct a.beneficiary_id) from cohort c
                    join public.relief_distribution_beneficiaries a on a.distribution_id=c.id),
                'servings', (select count(*) from cohort c
                    join public.relief_distribution_beneficiaries a on a.distribution_id=c.id),
                'items', (select jsonb_object_agg(item_name || ':' || unit, quantity) from item_totals)
            );
        """))

    def receipt_cases(self, distribution):
        def receipt(actor, entity):
            return f"select public.confirm_relief_distribution_receipt('{distribution}',{literal(actor)},'Fixture',{literal(entity)});"

        def row():
            return json.loads(self.api(f"select to_jsonb(d) from public.relief_distributions d where id='{distribution}';"))

        initial_row = row()
        before = self.snapshot(16, 16)
        reports_before = self.report_totals()
        first, second, pids = self.concurrent(
            receipt("fixture-receiver", "Synthetic desk"), receipt("different-actor", "Different desk"), "RG006"
        )
        confirmed = row()
        replay = json.loads(self.api(receipt("fixture-receiver", "Synthetic desk")))
        assert not first["idempotent"] and replay["idempotent"] and row() == confirmed
        assert confirmed["received_at"] and confirmed["receiving_entity"] == "Synthetic desk"
        self.case(18, "concurrent receipt cannot overwrite the first", lock=pids, second=second,
                  replay_idempotent=replay["idempotent"], receiver=confirmed["received_by_reference"])
        after = self.snapshot(16, 16)
        assert after == before
        self.case(19, "receipt does not deduct again", before=before, after=after)
        assert initial_row["distributed_at"] == confirmed["distributed_at"]
        self.case(24, "receipt keeps original distributed_at", before=initial_row["distributed_at"],
                  after=confirmed["distributed_at"], received_at=confirmed["received_at"])
        reports_after = self.report_totals()
        assert reports_before == reports_after
        self.case(25, "PostgreSQL totals using shared P3/P5 definitions stay equal", before=reports_before, after=reports_after)

        allocation_sql = f"""
            select public.record_relief_beneficiary_assistance(
                '{uid(4)}','{distribution}','fixture',null,
                jsonb_build_array(jsonb_build_object('distribution_item_id',id,'quantity_received',0.200))
            ) from public.relief_distribution_items where distribution_id='{distribution}';
        """
        allocated = json.loads(self.api(allocation_sql))
        assert allocated["distribution_id"] == distribution and self.snapshot(16, 16) == after
        self.case(20, "household assistance works after receipt without inventory changes",
                  amount="0.200", before=after, after=self.snapshot(16, 16))
        bad = [self.fixture(
            f"update public.relief_distribution_beneficiary_items set quantity_received={value} where assistance_id='{allocated['id']}';",
            error=error,
        ) for value, error in [("'NaN'::numeric", "23514"), ("0", "23514"), ("-1", "23514"), ("null", "23502")]]
        assert self.api(f"select quantity_received from public.relief_distribution_beneficiary_items where assistance_id='{allocated['id']}';") == "0.200"
        self.case(8, "invalid stored assistance quantities rejected", sqlstates=bad, quantity_after="0.200")

    def permissions(self):
        checks = [
            release(21, [(16, "1.000")]),
            f"select public.receive_relief_stock('{uid(16)}',1,'fixture');",
            f"select public.record_relief_beneficiary_assistance('{uid(4)}','{uid(5)}','fixture',null,'[]');",
            f"select public.confirm_relief_distribution_receipt('{uid(5)}','fixture',null,'desk');",
        ]
        denied = {
            role: [self.sql(query, role=role, error="42501") for query in checks]
            for role in ("anon", "authenticated")
        }
        self.case(21, "API roles cannot execute restricted functions", denied=denied)
        self.api("""
            insert into public.relief_items(item_name,category,unit,reorder_level)
            values ('Synthetic metadata','Test','kg',0.500);
            update public.relief_items set reorder_level=0.750 where item_name='Synthetic metadata';
        """)
        assert self.api("select current_stock,reorder_level from public.relief_items where item_name='Synthetic metadata';") == "0.000|0.750"
        denied = [self.api(query, error="42501") for query in [
            f"update public.relief_items set current_stock=2 where id='{uid(16)}';",
            "insert into public.relief_items(item_name,category,unit,current_stock) values ('Forbidden','Test','kg',2);",
            f"delete from public.relief_items where id='{uid(16)}';",
            "truncate public.relief_items;",
        ]]
        assert self.api("""
            select has_column_privilege(current_user,'public.relief_items','current_stock','UPDATE'),
                has_column_privilege(current_user,'public.relief_items','current_stock','INSERT'),
                has_column_privilege(current_user,'public.relief_items','reorder_level','UPDATE');
        """) == "f|f|t"
        self.case(22, "stock DML denied and metadata workflow retained", sqlstates=denied, metadata="0.000|0.750")
        self.stock(23, 5)
        before = self.snapshot(23, 23)
        self.api(release(23, [(23, "1.125")]))
        self.api(release(23, [(23, "2.250")], "b", "Synthetic covered court"))
        after = self.snapshot(23, 23)
        assert after == dict(stock=["1.625"], distributions=2, lines=2, ledger=2)
        assert self.api(f"""
            select location is null from public.relief_distributions where client_reference={literal(reference(23))}
            union all
            select location='Synthetic covered court' from public.relief_distributions
                where client_reference={literal(reference(23, 'b'))};
        """) == "t\nt"
        assert self.api("""
            select to_regprocedure('public.release_relief_distribution(text,text,uuid,text,text,jsonb)') is null;
        """) == "t"
        self.case(23, "six and eight named SQL arguments work on hardened release function", before=before, after=after)

    def close(self):
        if self.provisioned:
            self.sql(f"drop role {self.login};", admin=True)
        print(f"POSTGRESQL_EXECUTIONS={self.executions} CASES_PASSED={self.case_count}", flush=True)


if __name__ == "__main__":
    suite = Suite()
    try:
        suite.run()
    finally:
        suite.close()
