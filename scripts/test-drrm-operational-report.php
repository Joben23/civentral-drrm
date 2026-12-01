<?php

declare(strict_types=1);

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

require __DIR__ . '/fixtures/drrm-operational-report.php';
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
