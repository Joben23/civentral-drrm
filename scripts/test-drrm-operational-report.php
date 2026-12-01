<?php

declare(strict_types=1);

use App\Services\DrrmBarangayCatalogService;
use App\Services\DrrmDataStoreInterface;
use App\Services\DrrmEarlyWarningReadService;
use App\Services\DrrmIncidentReadService;
use App\Services\DrrmOperationalReportAccess;
use App\Services\DrrmOperationalReportCriteria as Criteria;
use App\Services\DrrmOperationalReportInputException;
use App\Services\DrrmOperationalReportService;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../src/Services/DrrmOperationalReportAccess.php';
require_once __DIR__ . '/../src/Services/DrrmOperationalReportService.php';
require_once __DIR__ . '/../src/Services/DrrmEarlyWarningReadService.php';

final class OperationalReportTestStore implements DrrmDataStoreInterface
{
    public array $calls = [];

    public function __construct(private readonly array $tables) {}

    public function get(string $resource, array $query = []): array
    {
        $this->calls[] = [$resource, $query];
        if (!array_key_exists($resource, $this->tables)) {
            throw new RuntimeException('Unexpected report source ' . $resource);
        }
        if (in_array($resource, ['barangays', 'dataset_versions'], true)) {
            return $this->tables[$resource];
        }
        $rows = array_filter($this->tables[$resource], function (array $row) use ($query, $resource): bool {
            if (isset($query['id']) && strcmp($row['id'], substr($query['id'], 3)) <= 0) {
                return false;
            }
            $parent = isset($row['distribution_id']) ? $this->tables['relief_distributions'][$row['distribution_id']] : [];
            $matchingItem = $query['matching_items.relief_item_id'] ?? $query['distribution.matching_items.relief_item_id'] ?? null;
            if ($matchingItem !== null) {
                $releaseId = $row['distribution_id'] ?? $row['id'];
                $matches = array_filter($this->tables['relief_distribution_items'], static fn (array $line): bool =>
                    $line['distribution_id'] === $releaseId && 'eq.' . $line['relief_item_id'] === $matchingItem);
                if ($matches === []) {
                    return false;
                }
            }
            foreach (['and' => $row, 'distribution.and' => $parent] as $key => $fields) {
                if (isset($query[$key])) {
                    if (preg_match('/^\((\w+)\.gte\.([^,]+),\1\.lt\.([^)]+)\)$/D', $query[$key], $match) !== 1) {
                        throw new RuntimeException('Invalid date predicate on ' . $resource);
                    }
                    $actual = new DateTimeImmutable($fields[$match[1]]);
                    if ($actual < new DateTimeImmutable($match[2]) || $actual >= new DateTimeImmutable($match[3])) {
                        return false;
                    }
                }
            }
            foreach ([
                'barangay_id' => $row['barangay_id'] ?? null, 'distribution.barangay_id' => $parent['barangay_id'] ?? null,
                'type.code' => $row['type']['code'] ?? null, 'severity.code' => $row['severity']['code'] ?? null,
                'relief_item_id' => $row['relief_item_id'] ?? null, 'hazard_type' => $row['hazard_type'] ?? null,
                'status' => $row['status'] ?? null, 'distribution.status' => $parent['status'] ?? null,
            ] as $field => $value) {
                if (!isset($query[$field])) {
                    continue;
                }
                $operator = substr($query[$field], 0, 3);
                $operand = substr($query[$field], 3);
                if ($operator === 'eq.' && $value !== $operand) {
                    return false;
                }
                if ($operator === 'in.' && !in_array($value, explode(',', trim($operand, '()')), true)) {
                    return false;
                }
            }
            return true;
        });
        usort($rows, static fn (array $a, array $b): int => strcmp($a['id'], $b['id']));
        // Simulate a gateway configured below the service's requested page size.
        return array_slice($rows, 0, min(7, (int) ($query['limit'] ?? 7)));
    }

    public function post(string $resource, array $payload, array $query = []): array
    {
        throw new RuntimeException('Operational reports must never write.');
    }

    public function rpc(string $function, array $payload = []): array
    {
        throw new RuntimeException('Operational reports must read the existing source tables.');
    }
}

function reportAssert(string $name, bool $value): void
{
    echo $name . '=' . ($value ? 'PASS' : 'FAIL') . PHP_EOL;
    if (!$value) {
        exit(1);
    }
}

function reportRejects(callable $call): bool
{
    try {
        $call();
    } catch (DrrmOperationalReportInputException) {
        return true;
    }
    return false;
}

function reportId(int $number): string
{
    return sprintf('00000000-0000-4000-8000-%012d', $number);
}

$now = new DateTimeImmutable('2026-08-30T17:00:00Z');
$week = Criteria::fromQuery([], $now);
reportAssert('WeeklyUsesManilaMondayAcrossUtcDayBoundary',
    $week->start->format(DATE_ATOM) === '2026-08-31T00:00:00+08:00'
    && $week->endDate() === '2026-09-06'
    && $week->datePredicate('reported_at') === '(reported_at.gte.2026-08-30T16:00:00+00:00,reported_at.lt.2026-09-06T16:00:00+00:00)');
$month = Criteria::fromQuery(['period' => 'monthly', 'start_date' => '2028-02-29'], $now);
reportAssert('MonthlyCoversEntireLeapMonth',
    $month->start->format('Y-m-d') === '2028-02-01'
    && $month->endExclusive->format('Y-m-d') === '2028-03-01'
    && $month->endDate() === '2028-02-29');
$custom = ['period' => 'custom', 'start_date' => '2026-08-24', 'end_date' => '2026-08-24'];
reportAssert('SingleDayCustomUsesBothLocalMidnightBoundaries',
    Criteria::fromQuery($custom, $now)->datePredicate('created_at')
        === '(created_at.gte.2026-08-23T16:00:00+00:00,created_at.lt.2026-08-24T16:00:00+00:00)');
foreach ([
    'MalformedDate' => ['start_date' => '2026-02-30'] + $custom,
    'MalformedDateArray' => ['start_date' => ['2026-08-24']] + $custom,
    'ReversedRange' => ['end_date' => '2026-08-23'] + $custom,
    'MissingCustomEnd' => ['end_date' => ''] + $custom,
    'ExcessiveRange' => ['start_date' => '2020-01-01'] + $custom,
    'UncontrolledStatus' => ['incident_status' => 'eq.RESOLVED'] + $custom,
    'UncontrolledBarangay' => ['barangay_id' => '1)'] + $custom,
    'ClientAggregateInput' => ['average_response_time_seconds' => '0'] + $custom,
    'ClientTotalInput' => ['total' => '1'] + $custom,
    'InvalidSection' => ['section' => 'other'] + $custom,
] as $label => $query) {
    reportAssert($label . 'Rejected', reportRejects(static fn () => Criteria::fromQuery($query, $now)));
}

$barangays = [];
for ($number = 1; $number <= 188; $number++) {
    if ($number !== 176) {
        $barangays[] = [
            'barangay_id' => reportId(1000 + $number), 'barangay_code' => sprintf('13801%05d', $number),
            'name' => 'Barangay ' . $number, 'boundary_dataset_version_id' => DrrmBarangayCatalogService::LEGACY_DRAFT_DATASET_VERSION_ID,
            'record_status' => 'INACTIVE',
        ];
    }
}
$one = reportId(1001);
$two = reportId(1002);
$rice = reportId(2001);
$water = reportId(2002);
$start = '2026-08-23T16:00:00Z';
$end = '2026-08-24T16:00:00Z';
$last = '2026-08-24T15:59:59.999999Z';
$incident = [
    'incident_number' => 'INC-2026-000001', 'title' => 'Fixture incident', 'reported_at' => $start,
    'type' => ['code' => 'FLOOD', 'label' => 'Flood'], 'severity' => ['code' => 'HIGH', 'label' => 'High'],
    'status' => 'SUBMITTED', 'barangay_id' => $one, 'barangay' => ['name' => 'Barangay 1'], 'resolved_at' => null,
    'status_history' => [],
];
$event = ['from_status' => 'ASSIGNED', 'to_status' => 'RESPONDING', 'changed_at' => '2026-08-23T16:08:00Z'];
$incidents = [
    ['id' => reportId(1), 'status' => 'RESPONDING', 'status_history' => [$event]] + $incident,
    ['id' => reportId(2), 'status' => 'RESOLVED', 'resolved_at' => '2026-08-23T17:00:00Z',
        'status_history' => [['changed_at' => '2026-08-24T00:02:00+08:00'] + $event]] + $incident,
    ['id' => reportId(3), 'status' => 'CLOSED', 'resolved_at' => '2026-08-23T18:00:00Z',
        'status_history' => [['changed_at' => '2026-08-23T15:59:59Z'] + $event],
        'barangay_id' => $two, 'barangay' => ['name' => 'Barangay 2']] + $incident,
    ['id' => reportId(4), 'status' => 'REJECTED', 'type' => ['code' => 'FIRE', 'label' => 'Fire']] + $incident,
    ['id' => reportId(5), 'reported_at' => $last] + $incident,
    ['id' => reportId(6), 'reported_at' => $end] + $incident,
    ['id' => reportId(7), 'reported_at' => '2026-08-23T15:59:59.999999Z'] + $incident,
];
for ($number = 8; $number <= 202; $number++) {
    $incidents[] = ['id' => reportId($number), 'resolved_at' => '2026-08-23T18:00:00Z'] + $incident;
}
$release = [
    'destination_type' => 'BARANGAY', 'distributed_at' => $start, 'status' => 'RELEASED',
    'barangay_id' => $one, 'barangay' => ['name' => 'Barangay 1'],
];
$releases = [
    reportId(301) => ['id' => reportId(301)] + $release,
    reportId(302) => ['id' => reportId(302), 'status' => 'RECEIVED', 'destination_type' => 'EVACUATION_CENTER',
        'barangay_id' => null, 'barangay' => null, 'center' => ['name' => 'Test evacuation center']] + $release,
    reportId(303) => ['id' => reportId(303), 'status' => 'CANCELLED'] + $release,
    reportId(304) => ['id' => reportId(304), 'distributed_at' => $end] + $release,
];
$warning = [
    'title' => 'Fixture warning', 'hazard_type' => 'FLOOD', 'created_at' => $start,
    'status' => 'ACTIVE', 'issued_at' => $start, 'valid_until' => null, 'risk' => ['code' => 'HIGH'],
];
$tables = [
    'dataset_versions' => [], 'barangays' => $barangays, 'drrm_incidents' => $incidents,
    'relief_items' => [
        ['id' => $rice, 'item_name' => 'Rice', 'category' => 'Food', 'unit' => 'kg'],
        ['id' => $water, 'item_name' => 'Water', 'category' => 'Drinks', 'unit' => 'bottles'],
    ],
    'relief_distributions' => $releases,
    'relief_distribution_items' => [
        ['id' => reportId(401), 'distribution_id' => reportId(301), 'relief_item_id' => $rice, 'quantity' => '10.125'],
        ['id' => reportId(402), 'distribution_id' => reportId(302), 'relief_item_id' => $rice, 'quantity' => '0.875'],
        ['id' => reportId(403), 'distribution_id' => reportId(301), 'relief_item_id' => $water, 'quantity' => 3],
        ['id' => reportId(404), 'distribution_id' => reportId(303), 'relief_item_id' => $rice, 'quantity' => 100],
        ['id' => reportId(405), 'distribution_id' => reportId(304), 'relief_item_id' => $rice, 'quantity' => 100],
    ],
    'relief_distribution_beneficiaries' => [
        ['id' => reportId(501), 'distribution_id' => reportId(301), 'beneficiary_id' => reportId(901)],
        ['id' => reportId(502), 'distribution_id' => reportId(302), 'beneficiary_id' => reportId(901)],
        ['id' => reportId(503), 'distribution_id' => reportId(303), 'beneficiary_id' => reportId(902)],
    ],
    'early_warnings' => [
        ['id' => reportId(601)] + $warning,
        ['id' => reportId(602), 'valid_until' => $end] + $warning,
        ['id' => reportId(603), 'status' => 'CANCELLED', 'hazard_type' => 'HEAVY_RAINFALL'] + $warning,
        ['id' => reportId(604), 'created_at' => $end] + $warning,
    ],
    'drrm_barangay_status_reports' => [
        ['id' => reportId(701), 'reported_at' => $start, 'situation_level' => 'ELEVATED',
            'barangay_id' => $one, 'barangay' => ['name' => 'Barangay 1']],
    ],
    'drrm_barangay_assistance_requests' => [
        ['id' => reportId(801), 'requested_at' => $start, 'request_category' => 'RELIEF_GOODS',
            'status' => 'IN_PROGRESS', 'barangay_id' => $one, 'barangay' => ['name' => 'Barangay 1']],
        ['id' => reportId(802), 'requested_at' => $last, 'request_category' => 'EQUIPMENT',
            'status' => 'COMPLETED', 'barangay_id' => $two, 'barangay' => ['name' => 'Barangay 2']],
    ],
];
$store = new OperationalReportTestStore($tables);
$service = new DrrmOperationalReportService($store);
$generate = static fn (array $query = []): array => $service->generate(Criteria::fromQuery($query + $custom, $now));
$report = $generate();
$incidentMetrics = $report['sections']['incidents']['metrics'];
reportAssert('ReportIncludesStartAndLastMicrosecondExcludesMidnightAfterEnd',
    $incidentMetrics['total'] === 200 && $report['records']['rows'][0]['id'] === reportId(5));
reportAssert('ReportTotalIndependentOfRegisterPageAndGatewayPageSize',
    count($report['records']['rows']) === 25 && $report['records']['pages'] === 8
    && $generate(['page' => '8'])['records']['total'] === 200);
reportAssert('IncidentStatusMetricsReconcile',
    $incidentMetrics['open'] === 197 && $incidentMetrics['resolved'] === 1
    && $incidentMetrics['closed'] === 1 && $incidentMetrics['rejected'] === 1);
reportAssert('ResponseAggregationUsesOnlyP2ValidMilestones',
    $incidentMetrics['response_recorded'] === 2 && $incidentMetrics['response_missing'] === 198
    && $incidentMetrics['average_response_time_seconds'] === 300.0 && $incidentMetrics['median_response_time_seconds'] === 300.0);
reportAssert('ResolutionAggregationRequiresResolvedOrClosedAndValidTimestamp',
    $incidentMetrics['resolution_recorded'] === 2 && $incidentMetrics['average_resolution_time_seconds'] === 5400.0);
$resolved = $generate(['incident_status' => 'RESOLVED', 'incident_type' => 'FLOOD', 'incident_severity' => 'HIGH', 'barangay_id' => $one]);
$p2 = DrrmIncidentReadService::lifecycleTiming($incidents[1]);
reportAssert('IncidentFiltersAndRegisterMatchP2Duration',
    $resolved['sections']['incidents']['metrics']['total'] === 1 && $resolved['records']['total'] === 1
    && $resolved['records']['rows'][0]['response_time_seconds'] === $p2['response_time_seconds']
    && $resolved['records']['rows'][0]['resolution_time_seconds'] === $p2['resolution_time_seconds']
    && $generate(['incident_type' => 'FIRE'])['sections']['incidents']['metrics']['response_recorded'] === 0);
reportAssert('UnknownWellFormedBarangayIsRejected', reportRejects(static fn () => $generate(['barangay_id' => reportId(9999)])));
reportAssert('BarangayFilterAppliesToIncidentsDirectReliefAndCoordination',
    $resolved['sections']['relief']['metrics']['total'] === 1 && $resolved['sections']['coordination']['metrics']['total'] === 2
    && $generate(['barangay_id' => $two])['sections']['incidents']['metrics']['total'] === 1);

$relief = $report['sections']['relief'];
reportAssert('ReliefCountsReleasesAndUniqueHouseholdsWithoutAddingUnrelatedUnits',
    $relief['metrics'] === ['total' => 2, 'beneficiary_households' => 1, 'recorded_servings' => 2]
    && $relief['breakdowns']['quantity_by_unit'] === ['bottles' => 3, 'kg' => 11]);
$waterReport = $generate(['relief_item_id' => $water, 'section' => 'relief']);
reportAssert('ReliefItemFilterQualifiesBothTransactionAndQuantity',
    $waterReport['records']['total'] === 1
    && $waterReport['sections']['relief']['metrics']['recorded_servings'] === 1
    && $waterReport['sections']['relief']['breakdowns']['quantity_by_unit'] === ['bottles' => 3]);

$warnings = $report['sections']['warnings'];
reportAssert('WarningsUseOfficialRecordsAndGovernedEffectiveExpiry',
    $warnings['metrics']['total'] === 3 && $warnings['metrics']['active'] === 1
    && $warnings['metrics']['expired'] === 1 && $warnings['metrics']['cancelled'] === 1
    && $warnings['breakdowns']['by_risk'] === ['HIGH' => 3]);
$expired = $generate(['warning_status' => 'EXPIRED', 'warning_type' => 'FLOOD', 'section' => 'warnings']);
reportAssert('WarningFiltersMatchRegister',
    $expired['records']['total'] === 1 && $expired['records']['rows'][0]['status'] === 'EXPIRED');
reportAssert('NoAiOrInventoryLedgerSourcesQueried',
    array_diff(array_unique(array_column($store->calls, 0)), [
        'dataset_versions', 'barangays', 'drrm_incidents', 'relief_items', 'relief_distributions',
        'relief_distribution_items', 'relief_distribution_beneficiaries', 'early_warnings',
        'drrm_barangay_status_reports', 'drrm_barangay_assistance_requests',
    ]) === []);
$coordination = $report['sections']['coordination']['metrics'];
reportAssert('CoordinationCountsRealReportsAndRequestStates',
    $coordination['total'] === 3 && $coordination['situation_reports'] === 1
    && $coordination['open_requests'] === 1 && $coordination['completed_requests'] === 1);
$completed = $generate(['coordination_status' => 'COMPLETED', 'section' => 'coordination']);
reportAssert('AssistanceFilterReconcilesWithRegister',
    $completed['records']['total'] === 1 && $completed['records']['rows'][0]['status'] === 'COMPLETED');

$dashboardNow = new DateTimeImmutable('2026-08-31T15:59:59Z');
$previousMonth = '2026-07-31T15:59:59.999999Z';
$nextMonth = '2026-08-31T16:00:00Z';
$tables['drrm_incidents'][] = ['id' => reportId(203), 'reported_at' => $previousMonth, 'status' => 'RESPONDING'] + $incident;
$tables['drrm_incidents'][] = ['id' => reportId(204), 'reported_at' => $nextMonth] + $incident;
foreach (['UNDER_REVIEW', 'VERIFIED', 'ASSIGNED'] as $index => $status) {
    $tables['drrm_incidents'][] = ['id' => reportId(205 + $index), 'status' => $status] + $incident;
}
$tables['drrm_incidents'][] = ['id' => reportId(208), 'status_history' => [['changed_at' => $start] + $event]] + $incident;
$tables['early_warnings'][] = ['id' => reportId(605), 'created_at' => $previousMonth, 'issued_at' => $previousMonth] + $warning;
$tables['early_warnings'][] = ['id' => reportId(606), 'issued_at' => $nextMonth] + $warning;
$tables['early_warnings'][] = ['id' => reportId(607), 'issued_at' => null, 'status' => 'DRAFT'] + $warning;
$tables['early_warnings'][] = ['id' => reportId(608), 'valid_until' => $dashboardNow->format(DATE_ATOM)] + $warning;
foreach ($tables['early_warnings'] as &$officialWarning) {
    $officialWarning += ['source_id' => reportId(990), 'warning_level_id' => 4, 'summary' => 'Fixture'];
}
unset($officialWarning);
foreach (['PENDING', 'ACKNOWLEDGED', 'CANCELLED'] as $index => $status) {
    $tables['drrm_barangay_assistance_requests'][] = ['id' => reportId(803 + $index), 'status' => $status]
        + $tables['drrm_barangay_assistance_requests'][0];
}
$tables['drrm_barangay_assistance_requests'][] = ['id' => reportId(806), 'requested_at' => $previousMonth]
    + $tables['drrm_barangay_assistance_requests'][0];
$tables['relief_distributions'][reportId(305)] = ['id' => reportId(305), 'distributed_at' => $previousMonth] + $release;
$tables['relief_stock_movements'] = [['id' => reportId(901), 'quantity' => 999]];
$tables['flood_predictions'] = [['id' => reportId(902), 'risk_level' => 'HIGH']];

$dashboardStore = new OperationalReportTestStore($tables);
$dashboardService = new DrrmOperationalReportService($dashboardStore);
$dashboard = $dashboardService->generateDashboard($dashboardNow);
$dashboardSources = array_values(array_unique(array_column($dashboardStore->calls, 0)));
reportAssert('DashboardReadsOnlyDatedOperationalSourcesWithoutAiStockOrRegisterData',
    $dashboardSources === ['drrm_incidents', 'relief_distributions', 'early_warnings',
        'drrm_barangay_status_reports', 'drrm_barangay_assistance_requests']
    && array_keys($dashboard) === ['period', 'metrics', 'incident_breakdowns']
    && array_filter($dashboardStore->calls, static fn (array $call): bool => !isset($call[1]['and'])) === []);
$monthly = $dashboardService->generate(Criteria::fromQuery(['period' => 'monthly', 'page' => '9'], $dashboardNow));
$monthlySections = $monthly['sections'];
$metrics = $dashboard['metrics'];
$incident = $monthlySections['incidents']['metrics'];
reportAssert('DashboardAndP3UseSameCurrentPhilippineCalendarMonth',
    $dashboard['period'] === $monthly['period'] && $dashboard['period']['start_date'] === '2026-08-01'
    && $dashboard['period']['end_date'] === '2026-08-31' && $dashboard['period']['timezone'] === 'Asia/Manila');
reportAssert('DashboardIncidentCountsMatchP3AcrossGatewayAndRegisterPages',
    $metrics['total_incidents'] === 206 && $metrics['total_incidents'] === $incident['total']
    && $monthly['records']['page'] === 9 && $monthly['records']['total'] === 206
    && $metrics['active_incidents'] === 203 && $metrics['active_incidents'] === $incident['open']
    && $metrics['resolved_incidents'] === 1 && $metrics['resolved_incidents'] === $incident['resolved']
    && $metrics['closed_incidents'] === 1 && $metrics['closed_incidents'] === $incident['closed']
    && $metrics['resolved_and_closed'] === 2 && $incident['rejected'] === 1);
reportAssert('DashboardResponseMatchesP3WithValidZeroAndWithoutMissingOrInvalidTimes',
    $metrics['response_recorded'] === 3 && $metrics['response_recorded'] === $incident['response_recorded']
    && $metrics['average_response_time_seconds'] === 200.0
    && $metrics['average_response_time_seconds'] === $incident['average_response_time_seconds']);
reportAssert('DashboardChartsReconcileToStoredIncidentsIncludingPhilippineDayBoundary',
    $dashboard['incident_breakdowns']['by_type'] === $monthlySections['incidents']['breakdowns']['by_type']
    && $dashboard['incident_breakdowns']['by_status'] === $monthlySections['incidents']['breakdowns']['by_status']
    && count($dashboard['incident_breakdowns']['by_day']) === 31
    && $dashboard['incident_breakdowns']['by_day']['2026-08-23'] === 1
    && $dashboard['incident_breakdowns']['by_day']['2026-08-25'] === 1
    && array_sum($dashboard['incident_breakdowns']['by_day']) === $metrics['total_incidents']);

$sameMonthWarnings = array_values(array_filter($tables['early_warnings'],
    static fn (array $row): bool => new DateTimeImmutable($row['created_at']) > new DateTimeImmutable($previousMonth)));
$module4 = new DrrmEarlyWarningReadService(new OperationalReportTestStore(['early_warnings' => $sameMonthWarnings]), $dashboardNow);
reportAssert('DashboardOfficialWarningsMatchP3AndModule4ForTheSameCohortAndInstant',
    $metrics['active_warnings'] === 2 && $metrics['active_warnings'] === $monthlySections['warnings']['metrics']['active']
    && $metrics['active_warnings'] === $module4->activeWarningCount());
reportAssert('DashboardReliefCountsOnlyDatedReleasedOrReceivedTransactions',
    $metrics['relief_distributions'] === 3 && $metrics['relief_distributions'] === $monthlySections['relief']['metrics']['total']);
reportAssert('DashboardOpenAssistanceRequestsUseTheSameDatedStatusesAsP3',
    $metrics['open_requests'] === 3 && $metrics['open_requests'] === $monthlySections['coordination']['metrics']['open_requests']);

$emptyService = new DrrmOperationalReportService(new OperationalReportTestStore(array_fill_keys($dashboardSources, [])));
$empty = $emptyService->generateDashboard($dashboardNow);
reportAssert('EmptyDashboardHasZeroCountsNullAverageAndEmptyIncidentBreakdowns',
    $empty['metrics'] === array_replace(array_fill_keys(array_keys($metrics), 0), ['average_response_time_seconds' => null])
    && $empty['incident_breakdowns']['by_type'] === [] && $empty['incident_breakdowns']['by_status'] === []
    && array_sum($empty['incident_breakdowns']['by_day']) === 0);

$_SESSION = ['current_user_details' => ['is_global_access' => true], 'user_permissions_map' => []];
reportAssert('GlobalFlagAloneDoesNotAuthorizeReport', !DrrmOperationalReportAccess::canView());
$_SESSION = ['current_user_details' => [], 'user_permissions_map' => [
    'relief goods distribution tracker' => ['VIEW'], 'incident reporting & response log' => ['VIEW'],
    'barangay drrm coordination tool' => ['VIEW'], 'disaster early warning system' => ['VIEW'],
]];
reportAssert('ScopedModule5ViewerCannotReadCitywideReport', !DrrmOperationalReportAccess::canView());
$renderOverview = static function (): string {
    ob_start();
    require __DIR__ . '/../includes/dashboard/drrm-overview.php';
    return (string) ob_get_clean();
};
$scopedOverview = $renderOverview();
reportAssert('ScopedDashboardShowsPermittedModulesWithoutCitywideAnalytics',
    str_contains($scopedOverview, 'barangay-drrm-coordination.php')
    && !str_contains($scopedOverview, 'id="drrmAnalytics"') && !str_contains($scopedOverview, 'data-dashboard-report'));
$_SESSION['user_permissions_map']['barangay drrm coordination tool'][] = 'EDIT';
reportAssert('CitywideStaffWithAllViewsAuthorized', DrrmOperationalReportAccess::canView());
$citywideOverview = $renderOverview();
reportAssert('DashboardMarkupHasAccessibleChartsAndMonthLinksWithoutStaticMetrics',
    substr_count($citywideOverview, 'data-dashboard-value=') === 7
    && substr_count($citywideOverview, '<canvas role="img" aria-labelledby=') === 3
    && str_contains($citywideOverview, 'operational-reports.php?period=monthly')
    && !preg_match('/Data Integration Pending|Not Connected|Not Yet Implemented|High-Risk Barangays|North\\s*(\\/|vs\\.)\\s*South/i', $citywideOverview));
unset($_SESSION['user_permissions_map']['incident reporting & response log']);
reportAssert('CitywideStaffMissingOneReadPermissionRejected', !DrrmOperationalReportAccess::canView());
$_SESSION = ['current_user_details' => ['is_superadmin' => true]];
reportAssert('TrustedSuperadminAuthorized', DrrmOperationalReportAccess::canView());

echo "DrrmOperationalReport=PASS\n";
