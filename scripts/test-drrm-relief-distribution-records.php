<?php

declare(strict_types=1);

use App\Services\DrrmDataStoreInterface;
use App\Services\DrrmOperationalReportCriteria;
use App\Services\DrrmOperationalReportService;
use App\Services\DrrmReliefGoodsService;
use App\Services\DrrmReliefGoodsValidationException;
use App\Services\SupabaseRestException;

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require __DIR__ . '/fixtures/drrm-operational-report.php';
require __DIR__ . '/../src/Services/DrrmReliefGoodsService.php';

$assertions = 0;
function checkRecord(string $name, bool $passed): void
{
    global $assertions;
    $assertions++;
    echo $name . '=' . ($passed ? 'PASS' : 'FAIL') . PHP_EOL;
    if (!$passed) exit(1);
}

function rejectsRecord(callable $call, string $message): bool
{
    try {
        $call();
    } catch (DrrmReliefGoodsValidationException $error) {
        return $error->getMessage() === $message;
    }
    return false;
}

$tables['relief_distributions'][reportId(304)]['location'] = 'Site outside the period';
$tables['relief_distributions'][reportId(301)]['location'] = 'Rizal Street covered court';
$tables['relief_distributions'][reportId(301)]['created_at'] = $start;
$tables['relief_distributions'][reportId(301)]['responsible_user_reference'] = 'employee-1';
$tables['relief_distributions'][reportId(302)]['received_at'] = '2026-08-25T04:30:00Z';
$tables['relief_stock_movements'] = [['id' => reportId(601), 'movement_type' => 'STOCK_IN']];
foreach ($tables['relief_distributions'] as &$release) {
    $release['relief_distribution_items'] = array_values(array_filter(
        $tables['relief_distribution_items'], static fn (array $line): bool => $line['distribution_id'] === $release['id']
    ));
}
unset($release);
$store = new OperationalReportTestStore($tables);
$service = new DrrmReliefGoodsService($store);
$reference = 'REL-' . strtoupper(reportId(301));
$found = $service->history(['reference' => strtolower($reference)])['rows'];
checkRecord('StableUniqueReferenceSearchUsesPrimaryKey', count($found) === 1
    && $found[0]['distribution_number'] === $reference
    && $service->history(['reference' => reportId(301)])['rows'] === $found
    && $service->history(['reference' => reportId(302)])['rows'][0]['distribution_number'] !== $reference);
checkRecord('GovernedBarangayFilterExcludesCenters', array_column($service->history(['barangay_id' => $one])['rows'], 'id')
    === [reportId(304), reportId(303), reportId(301)]);
checkRecord('StatusFilterAppliesToDistribution', array_column($service->history(['status' => 'RECEIVED'])['rows'], 'id') === [reportId(302)]);
checkRecord('ItemFilterKeepsEntireDistribution', count($itemMatch = $service->history(['relief_item_id' => $water])['rows']) === 1
    && count($itemMatch[0]['relief_distribution_items']) === 2);
checkRecord('CombinedFiltersConstrainSameTransaction', $service->history([
    'reference' => $reference, 'barangay_id' => $one, 'status' => 'RELEASED', 'relief_item_id' => $water,
])['rows'] === $found);
$period = ['date_from' => '2026-08-24', 'date_to' => '2026-08-24'];
$index = count($store->calls);
$history = $service->history($period)['rows'];
checkRecord('ManilaDateUsesReleaseDayAndBothMidnights', array_column($history, 'id') === [reportId(303), reportId(302), reportId(301)]
    && $history[1]['received_at'] === '2026-08-25T04:30:00Z'
    && $store->calls[$index][1]['and'] === '(distributed_at.gte.2026-08-23T16:00:00+00:00,distributed_at.lt.2026-08-24T16:00:00+00:00)');
checkRecord('RecordedSiteAndLegacyHistoryStayDistinct', $found[0]['location'] === 'Rizal Street covered court'
    && $found[0]['created_at'] === $start && !isset($history[1]['location']));
checkRecord('HistoryReadsOnlyDistributionsAndAssistanceLinks', array_unique(array_column($store->calls, 0))
    === ['relief_distributions', 'relief_distribution_beneficiaries']);
$index = count($store->calls);
$service->history(['date_to' => '2026-08-24']);
checkRecord('HistorySingleSidedDateUsesNextManilaMidnight',
    $store->calls[$index][1]['and'] === '(distributed_at.lt.2026-08-24T16:00:00+00:00)');
checkRecord('HistoryDatesAndFiltersAreValidated', rejectsRecord(
    static fn () => $service->history(['date_to' => '2026-02-29']), 'Enter a valid history date.'
) && rejectsRecord(static fn () => $service->history(['date_from' => '2026-08-25', 'date_to' => '2026-08-24']),
    'Choose history dates in chronological order.')
    && rejectsRecord(static fn () => $service->history(['status' => 'in.(RECEIVED)']), 'Choose a valid distribution status.')
    && rejectsRecord(static fn () => $service->history(['region' => 'example']), 'Invalid distribution history filters.'));

$criteria = DrrmOperationalReportCriteria::fromQuery([
    'period' => 'custom', 'start_date' => '2026-08-24', 'end_date' => '2026-08-24', 'section' => 'relief',
]);
$reports = new DrrmOperationalReportService($store);
$screen = $reports->generate($criteria);
$export = $reports->generateForExport($criteria);
$completed = array_filter($history, static fn (array $record): bool => $record['recorded_servings'] !== null);
$servings = array_column($completed, 'recorded_servings', 'id');
checkRecord('PerDistributionServingsReconcileWithP3AndP5Rows',
    array_column($screen['records']['rows'], 'recorded_servings', 'id') === $servings
    && array_column($export['sections']['relief']['rows'], 'recorded_servings', 'id') === $servings);
checkRecord('P3P5UniqueHouseholdsAndServingsRemainDistinct',
    $screen['sections']['relief']['metrics'] === ['total' => 2, 'beneficiary_households' => 1, 'recorded_servings' => 2]
    && $export['sections']['relief']['metrics'] === $screen['sections']['relief']['metrics']
    && array_sum($servings) === 2);
$quantities = [];
$units = array_column($tables['relief_items'], 'unit', 'id');
foreach ($completed as $record) {
    foreach ($record['relief_distribution_items'] as $line) {
        $unit = $units[$line['relief_item_id']];
        $quantities[$unit] = ($quantities[$unit] ?? 0) + (int) round((float) $line['quantity'] * 1000);
    }
}
ksort($quantities);
$quantities = array_map(static fn (int $value) => $value / 1000, $quantities);
checkRecord('P3P5QuantityByUnitMatchesCompletedHistory', $quantities === ['bottles' => 3, 'kg' => 11]
    && $quantities === $screen['sections']['relief']['breakdowns']['quantity_by_unit']
    && $quantities === $export['sections']['relief']['breakdowns']['quantity_by_unit']);

$many = $tables;
for ($index = 700; $index < 730; $index++) {
    $many['relief_distributions'][reportId($index)] = ['id' => reportId($index)] + $releases[reportId(301)];
}
$paging = new DrrmReliefGoodsService(new OperationalReportTestStore($many, 30));
$first = $paging->history([]);
$second = $paging->history(['page' => '2']);
checkRecord('HistoryPaginationIncludesOlderRecordsWithStableTieBreak', count($first['rows']) === 25 && $first['has_next']
    && count($second['rows']) === 9 && !$second['has_next']
    && array_intersect(array_column($first['rows'], 'id'), array_column($second['rows'], 'id')) === []);

$writeStore = new class implements DrrmDataStoreInterface {
    public array $calls = [];
    public array $inserts = [];
    public ?string $sqlState = null;
    public function get(string $resource, array $query = []): array
    {
        if ($resource === 'relief_distributions') {
            return [['status' => 'RECEIVED', 'relief_distribution_items' => [['id' => reportId(401), 'quantity' => 2]]]];
        }
        if ($resource === 'relief_distribution_beneficiaries') return [];
        throw new RuntimeException('The release path must delegate stock validation and retries to the transaction.');
    }
    public function post(string $resource, array $payload, array $query = []): array
    {
        if ($resource !== 'relief_items') throw new RuntimeException('Lifecycle writes require an RPC.');
        $this->inserts[] = $payload;
        return [$payload];
    }
    public function rpc(string $function, array $payload = []): array
    {
        $this->calls[] = [$function, $payload];
        if ($this->sqlState !== null) throw new SupabaseRestException('Internal database error', 400, $this->sqlState);
        return ['distribution_id' => reportId(301)];
    }
};
$write = new DrrmReliefGoodsService($writeStore);
$input = [
    'client_reference' => 'fixture-release-token', 'destination_type' => 'BARANGAY', 'destination_id' => $one,
    'location' => '  Covered court  ', 'items' => [['item_id' => $rice, 'quantity' => '1.375']],
    'distributed_at' => '1900-01-01', 'released_at' => '1900-01-01', 'created_at' => '1900-01-01',
    'responsible_user_reference' => 'other', 'released_by_name' => 'Client name',
];
$response = $write->release($input, 'employee-1', 'Trusted Release Officer');
[$rpc, $sent] = $writeStore->calls[0];
checkRecord('ReleaseWritesOnlyGovernedInputsAndAuthenticatedActor', $rpc === 'release_relief_distribution'
    && $sent === ['p_client_reference' => 'fixture-release-token', 'p_destination_type' => 'BARANGAY',
        'p_destination_id' => $one, 'p_notes' => null, 'p_actor_reference' => 'employee-1',
        'p_items' => [['item_id' => $rice, 'quantity' => '1.375']], 'p_location' => 'Covered court',
        'p_released_by_name' => 'Trusted Release Officer']
    && $response['distribution_number'] === $reference);
foreach (["bad\nline", ['array'], str_repeat('a', 241), '<mark>'] as $badLocation) {
    checkRecord('InvalidLocationRejectedBeforeRpc', rejectsRecord(
        static fn () => $write->release(['location' => $badLocation] + $input, 'employee-1'),
        'Enter a street or distribution location of up to 240 characters, on one line.'
    ));
}
checkRecord('SubPrecisionAndDuplicateQuantitiesRejected', rejectsRecord(
    static fn () => $write->release(['items' => [['item_id' => $rice, 'quantity' => '0.0005']]] + $input, 'employee-1'),
    'Quantity must be between 0.001 and 1,000,000,000.'
) && rejectsRecord(static fn () => $write->release(['items' => array_merge($input['items'], $input['items'])] + $input, 'employee-1'),
    'List each relief item once.'));
$receipt = ['distribution_id' => reportId(301), 'receiving_entity' => ' Barangay response team ',
    'received_at' => '1900-01-01', 'received_by_reference' => 'other', 'received_by_name' => 'Client name'];
$write->confirmReceipt($receipt, 'employee-2', 'Trusted Receipt Officer');
checkRecord('ReceivingEntityCannotOverwriteActorOrTimestamp', $writeStore->calls[1] === ['confirm_relief_distribution_receipt', [
    'p_distribution_id' => reportId(301), 'p_actor_reference' => 'employee-2',
    'p_actor_name' => 'Trusted Receipt Officer', 'p_receiving_entity' => 'Barangay response team',
]]);
checkRecord('ReceivingEntityIsValidated', rejectsRecord(
    static fn () => $write->confirmReceipt(['receiving_entity' => '  '] + $receipt, 'employee-2'),
    'Enter a receiving organization or representative of up to 240 characters, on one line.'
));
$write->recordAssistance(['beneficiary_id' => reportId(901), 'distribution_id' => reportId(301),
    'items' => [['distribution_item_id' => reportId(401), 'quantity_received' => '1']]], 'employee-2');
checkRecord('ReceivedDistributionStillAcceptsAssistanceThroughExistingRpc',
    $writeStore->calls[2][0] === 'record_relief_beneficiary_assistance');
$writeStore->sqlState = 'RG001';
checkRecord('InsufficientStockErrorIsSanitized', rejectsRecord(static fn () => $write->release($input, 'employee-1'), 'Insufficient stock.'));
$writeStore->sqlState = 'RG004';
checkRecord('ConflictingRetryGetsSafeError', rejectsRecord(static fn () => $write->release($input, 'employee-1'),
    'This release request was already used with different details. Check Distribution Records.'));

$writeStore->sqlState = null;
$stockInput = ['item_id' => $rice, 'quantity' => '0.300'];
$assistanceInput = ['beneficiary_id' => reportId(901), 'distribution_id' => reportId(301)];
$rpcCount = count($writeStore->calls);
foreach (['NaN', 'Infinity', '-Infinity', INF, -INF, NAN, '1e309', '0', '-1', null, '1000000000.001', '0.0015'] as $invalid) {
    $validation = $invalid === '0.0015'
        ? 'Use up to three decimal places for quantity.'
        : 'Quantity must be between 0.001 and 1,000,000,000.';
    checkRecord('ApiRejectsInvalidQuantityAcrossAllWritePaths', rejectsRecord(
        static fn () => $write->receive(['quantity' => $invalid] + $stockInput, 'employee-1'), $validation
    ) && rejectsRecord(static fn () => $write->release([
        'items' => [['item_id' => $rice, 'quantity' => $invalid]],
    ] + $input, 'employee-1'), $validation) && rejectsRecord(static fn () => $write->recordAssistance([
        'items' => [['distribution_item_id' => reportId(401), 'quantity_received' => $invalid]],
    ] + $assistanceInput, 'employee-1'), $validation));
}
checkRecord('InvalidQuantitiesNeverReachAnRpc', count($writeStore->calls) === $rpcCount);
$write->receive($stockInput, 'employee-1');
checkRecord('StockReceiptKeepsExistingRpcContractAndPrecision',
    $writeStore->calls[$rpcCount] === ['receive_relief_stock', [
        'p_item_id' => $rice, 'p_quantity' => '0.300', 'p_actor_reference' => 'employee-1',
        'p_source' => null, 'p_reference_note' => null,
    ]]);
$item = ['item_name' => 'Test food', 'category' => 'Food', 'unit' => 'kg'];
$write->createItem(['reorder_level' => '0.1234'] + $item);
checkRecord('InventoryCreationSetsOnlyMetadataAndKeepsExistingRounding', $writeStore->inserts === [
    $item + ['reorder_level' => '0.123'],
]);
checkRecord('ReorderLevelHeedsFiniteStorageDomain',
    rejectsRecord(static fn () => $write->createItem(['reorder_level' => '1e309'] + $item),
        'Reorder level must be a finite, nonnegative quantity.')
    && rejectsRecord(static fn () => $write->createItem(['reorder_level' => '100000000000'] + $item),
        'Reorder level exceeds the inventory quantity limit.'));
$writeStore->sqlState = 'RG008';
checkRecord('InvalidBalanceErrorsAreSanitizedForReleaseAndStockReceipt',
    rejectsRecord(static fn () => $write->release($input, 'employee-1'), 'Inventory balance is invalid. Contact an administrator.')
    && rejectsRecord(static fn () => $write->receive($stockInput, 'employee-1'), 'Inventory balance is invalid. Contact an administrator.'));
$writeStore->sqlState = 'RG009';
checkRecord('BalanceOverflowErrorIsSanitized',
    rejectsRecord(static fn () => $write->receive($stockInput, 'employee-1'), 'Receiving this quantity would exceed the inventory balance limit.'));
$writeStore->sqlState = 'RG011';
checkRecord('LockedAllocationLimitErrorIsSanitized', rejectsRecord(static fn () => $write->recordAssistance([
    'items' => [['distribution_item_id' => reportId(401), 'quantity_received' => '0.200']],
] + $assistanceInput, 'employee-2'), 'Allocated quantity exceeds the remaining released quantity.'));

// Check the migration contract without applying it to any database.
$sql = file_get_contents(__DIR__ . '/../supabase/migrations/20261202000100_module2_distribution_records.sql');
$foundation = file_get_contents(__DIR__ . '/../supabase/migrations/20260911000100_module2_relief_goods_foundation.sql');
$preflight = file_get_contents(__DIR__ . '/preflight-module2-relief-numeric-integrity.sql');
$stockSql = explode('drop function public.release_relief_distribution', explode(
    'create or replace function public.receive_relief_stock', $sql, 2
)[1], 2)[0];
$releaseSql = explode('create function public.confirm_relief_distribution_receipt', explode(
    'create function public.release_relief_distribution', $sql, 2
)[1], 2)[0];
$receiptSql = explode('create or replace function public.record_relief_beneficiary_assistance', explode(
    'create function public.confirm_relief_distribution_receipt', $sql, 2
)[1], 2)[0];
checkRecord('SqlReleaseReusesServerTimeAndAuthoritativeDestinationConstraints',
    str_contains($foundation, 'distributed_at timestamptz not null default now()')
    && str_contains($foundation, 'references public.barangays (barangay_id)')
    && str_contains($sql, 'select 1 from public.barangays where barangay_id = destination_barangay')
    && !str_contains($sql, 'p_distributed_at'));
checkRecord('SqlReleaseClaimsOnceAndLocksBeforeStockMutation', str_contains($foundation, 'current_stock >= 0')
    && strpos($releaseSql, 'on conflict (client_reference) do nothing') < strpos($releaseSql, 'for update')
    && strpos($releaseSql, 'for update') < strpos($releaseSql, 'current_stock is null')
    && strpos($releaseSql, 'current_stock is null') < strpos($releaseSql, 'current_stock < item.quantity')
    && strpos($releaseSql, 'current_stock < item.quantity') < strpos($releaseSql, 'current_stock - item.quantity')
    && str_contains($releaseSql, 'order by line.item_id loop')
    && str_contains($releaseSql, "'DISTRIBUTION_RELEASE', item.quantity, v_distribution_id, p_actor_reference"));
checkRecord('SqlReceiptIsOneWayRecordsServerTimeAndDoesNotMoveStock',
    str_contains($receiptSql, 'for update') && str_contains($receiptSql, "existing.status is distinct from 'RELEASED'")
    && str_contains($receiptSql, 'received_at = clock_timestamp()') && !str_contains($receiptSql, 'relief_items')
    && !str_contains($receiptSql, 'distributed_at') && !str_contains($receiptSql, 'responsible_user_reference'));
checkRecord('SqlHistoryTableWritesAndRpcsAreRestricted', str_contains($sql, 'revoke all on table public.relief_distributions')
    && str_contains($sql, 'public.relief_distribution_beneficiary_items to service_role;')
    && str_contains($sql, 'from public, anon, authenticated;'));
$nonFinite = "('NaN'::numeric, 'Infinity'::numeric, '-Infinity'::numeric)";
checkRecord('SqlValidatesAllFiveNumericChecksOnExistingRows',
    preg_match_all('/add constraint \w+_finite check \(\w+ not in /', $sql) === 5
    && substr_count($sql, 'not in ' . $nonFinite) >= 5
    && !preg_match('/\bnot\s+valid\b/i', $sql));
checkRecord('SqlRejectsInvalidBalancesOnlyAfterTakingTheStockLock',
    str_contains($stockSql, 'p_quantity in ' . $nonFinite)
    && str_contains($stockSql, 'item_row.current_stock in ' . $nonFinite)
    && str_contains($releaseSql, 'item_row.current_stock in ' . $nonFinite)
    && strpos($stockSql, 'for update') < strpos($stockSql, 'current_stock is null')
    && strpos($stockSql, 'resulting_stock > 99999999999.999') < strpos($stockSql, 'set current_stock = resulting_stock')
    && str_contains($stockSql, "'STOCK_IN', p_quantity"));
checkRecord('SqlAssistanceChecksFiniteThousandthsBeforePersisting',
    str_contains($sql, 'requested_quantity in ' . $nonFinite)
    && str_contains($sql, 'requested_quantity <> trunc(requested_quantity, 3)')
    && str_contains($sql, 'allocated_quantity + requested_quantity > released_quantity'));
checkRecord('SqlInventoryMetadataGrantExcludesDirectStockWritesAndChecksEffectivePrivileges',
    str_contains($sql, 'revoke all on table public.relief_items from public, anon, authenticated, service_role;')
    && str_contains($sql, 'update (item_name, category, unit, reorder_level, is_active)')
    && str_contains($sql, "has_column_privilege(api_role, 'public.relief_items', 'current_stock', 'INSERT')")
    && str_contains($sql, "has_column_privilege(api_role, 'public.relief_items', 'current_stock', 'UPDATE')")
    && str_contains($sql, "has_function_privilege('authenticated', rpc::oid, 'EXECUTE')")
    && substr_count($sql, 'security definer set search_path = pg_catalog, pg_temp') === 4);
checkRecord('PreflightUsesReadOnlySnapshotAndOutputsIdentifiersWithReasons',
    str_contains($preflight, 'begin transaction isolation level repeatable read read only;')
    && str_contains($preflight, 'set local row_security = off;')
    && str_contains($preflight, 'select table_name, column_name, record_id, reason')
    && str_contains($preflight, 'total_household_allocations_exceed_released_quantity')
    && str_contains($preflight, 'household_size')
    && !preg_match('/^\s*(insert|update|delete|alter|truncate)\b/im', $preflight));

function reliefEndpoint(array $session, string $method): array
{
    $code = sprintf(<<<'PHP'
        require 'src/Services/AdminSessionManager.php';
        \App\Services\AdminSessionManager::start();
        $_SESSION = %s;
        $_SERVER['REQUEST_METHOD'] = %s;
        $_GET = ['view' => 'history'];
        putenv('SUPABASE_URL=p6-invalid-local-test-value');
        putenv('SUPABASE_SECRET_KEY=sb_secret_p6_fixture_only');
        register_shutdown_function(static function (): void {
            echo "\n" . http_response_code();
            if (session_status() === PHP_SESSION_ACTIVE) session_destroy();
        });
        require 'api/drrm/relief-goods.php';
        PHP, var_export($session, true), var_export($method, true));
    $process = proc_open([PHP_BINARY, '-d', 'session.save_path=' . sys_get_temp_dir(), '-r', $code], [
        0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w'],
    ], $pipes, dirname(__DIR__));
    if (!is_resource($process)) throw new RuntimeException('Could not start relief endpoint test.');
    fclose($pipes[0]);
    $output = stream_get_contents($pipes[1]);
    $error = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    if (proc_close($process) !== 0 || $error !== '') {
        throw new RuntimeException('Relief endpoint test did not complete cleanly: ' . $error);
    }
    [$body, $status] = explode("\n", $output, 2);
    return [(int) $status, json_decode($body, true, 512, JSON_THROW_ON_ERROR)];
}

$employee = ['admin_auth_context' => 'employee', 'user_id' => 'fixture-employee', 'LAST_ACTIVITY' => time()];
$view = ['user_permissions_map' => ['relief goods distribution tracker' => ['VIEW']]] + $employee;
$create = ['user_permissions_map' => ['relief goods distribution tracker' => ['CREATE']]] + $employee;
$citizen = ['admin_auth_context' => 'citizen', 'citizen_id' => 'fixture-citizen'] + $create;
checkRecord('CitizenSessionCannotAccessStaffHistoryOrMutate',
    reliefEndpoint($citizen, 'GET')[0] === 401 && reliefEndpoint($citizen, 'POST')[0] === 401);
checkRecord('EmployeeWithoutModulePermissionCannotReadHistory', reliefEndpoint($employee, 'GET')[0] === 403);
checkRecord('ViewOnlyEmployeeCannotMutate', reliefEndpoint($view, 'POST')[0] === 403);
checkRecord('CreateEmployeeMustPassCsrf', reliefEndpoint($create, 'POST') === [
    403, ['success' => false, 'message' => 'Security token expired. Refresh and try again.'],
]);
checkRecord('BackendErrorsExposeOnlySafeResponse', reliefEndpoint($view, 'GET') === [
    502, ['success' => false, 'message' => 'Request could not be completed.'],
]);

echo 'Assertions=' . $assertions . PHP_EOL;
