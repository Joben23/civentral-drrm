<?php

declare(strict_types=1);

use App\Services\DrrmDataStoreInterface;
use App\Services\DrrmIncidentAuthorizationService;
use App\Services\DrrmIncidentCsrfService;
use App\Services\DrrmIncidentLifecycleException;
use App\Services\DrrmIncidentReadService;
use App\Services\DrrmIncidentValidationException;
use App\Services\DrrmIncidentWriteService;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../src/Services/DrrmDataStoreInterface.php';
require_once __DIR__ . '/../src/Services/DrrmIncidentAuthorizationService.php';
require_once __DIR__ . '/../src/Services/DrrmIncidentCsrfService.php';
require_once __DIR__ . '/../src/Services/DrrmIncidentReadService.php';
require_once __DIR__ . '/../src/Services/DrrmIncidentWriteService.php';

final class IncidentTestStore implements DrrmDataStoreInterface
{
    /** @var list<array{function: string, payload: array<string, mixed>}> */
    public array $rpcCalls = [];
    public array $readCalls = [];
    public ?array $detailRecord = null;

    public function __construct(public string $status = 'SUBMITTED')
    {
    }

    public function get(string $resource, array $query = []): array
    {
        $this->readCalls[] = [$resource, $query];
        if ($resource === 'drrm_incident_types') {
            $codes = DrrmIncidentReadService::INCIDENT_TYPES;
            return array_map(static fn (string $code, int $index): array => [
                'incident_type_id' => $index + 1,
                'code' => $code,
                'label' => ucwords(strtolower(str_replace('_', ' ', $code))),
                'sort_order' => $index + 1,
            ], $codes, array_keys($codes));
        }
        if ($resource === 'drrm_incident_severities') {
            $codes = DrrmIncidentReadService::SEVERITIES;
            return array_map(static fn (string $code, int $index): array => [
                'severity_id' => $index + 1,
                'code' => $code,
                'label' => ucfirst(strtolower($code)),
                'severity_rank' => $index + 1,
            ], $codes, array_keys($codes));
        }
        if ($resource === 'drrm_incidents' && ($query['select'] ?? null) === 'id,status') {
            return [[
                'id' => '11111111-1111-4111-8111-111111111111',
                'status' => $this->status,
            ]];
        }
        if ($resource === 'drrm_incidents' && isset($query['id']) && $this->detailRecord !== null) {
            return [$this->detailRecord];
        }
        if (in_array($resource, [
            'drrm_incidents', 'drrm_incident_status_history',
            'drrm_incident_assignments', 'drrm_incident_response_logs',
        ], true)) {
            return [];
        }
        throw new RuntimeException('Unexpected test resource: ' . $resource);
    }

    public function post(string $resource, array $payload, array $query = []): array
    {
        throw new RuntimeException('No incident foundation test may create an operational record.');
    }

    public function rpc(string $function, array $payload = []): array
    {
        $this->rpcCalls[] = ['function' => $function, 'payload' => $payload];
        if ($function === 'drrm_incident_summary') {
            return [
                'submitted' => 0,
                'under_review' => 0,
                'active_response' => 0,
                'resolved_today' => 0,
                'total' => 0,
            ];
        }
        if ($function === 'transition_drrm_incident') {
            $targets = [
                'REVIEW' => 'UNDER_REVIEW', 'VERIFY' => 'VERIFIED',
                'ASSIGN' => 'ASSIGNED', 'RESOLVE' => 'RESOLVED',
                'CLOSE' => 'CLOSED', 'REJECT' => 'REJECTED',
            ];
            return [
                'id' => $payload['p_incident_id'],
                'incident_number' => 'INC-2026-000001',
                'previous_status' => $this->status,
                'status' => $targets[$payload['p_action']],
            ];
        }
        if ($function === 'add_drrm_incident_response') {
            return [
                'id' => $payload['p_incident_id'],
                'incident_number' => 'INC-2026-000001',
                'previous_status' => $this->status,
                'status' => $this->status === 'ASSIGNED' ? 'RESPONDING' : 'RESPONDING',
                'action_type' => $payload['p_action_type'],
            ];
        }
        throw new RuntimeException('Unexpected test RPC: ' . $function);
    }
}

$failures = [];

function incidentAssert(string $name, bool $condition): void
{
    global $failures;
    echo $name . '=' . ($condition ? 'PASS' : 'FAIL') . PHP_EOL;
    if (!$condition) {
        $failures[] = $name;
    }
}

/** @param class-string<Throwable> $exceptionClass */
function incidentAssertThrows(string $name, string $exceptionClass, callable $operation): void
{
    try {
        $operation();
    } catch (Throwable $exception) {
        incidentAssert($name, $exception instanceof $exceptionClass);
        return;
    }
    incidentAssert($name, false);
}

$testSessionPath = sys_get_temp_dir();
if (!is_dir($testSessionPath) || !is_writable($testSessionPath)) {
    throw new RuntimeException('A writable temporary directory is required.');
}
session_save_path($testSessionPath);
session_id('module3-foundation-' . bin2hex(random_bytes(8)));
session_start();

$_SESSION = [
    'user_id' => '42',
    'current_user_details' => ['is_superadmin' => false, 'is_global_access' => true],
    'user_permissions_map' => [DrrmIncidentAuthorizationService::RESOURCE => ['VIEW']],
];
$viewOnly = DrrmIncidentAuthorizationService::fromTrustedSession();
incidentAssert('ViewPermissionAccepted', $viewOnly->canView());
incidentAssert('UnauthorizedTransitionRejected', !$viewOnly->allowsLifecycleAction('VERIFY'));
incidentAssert('GlobalAccessDoesNotBypassModuleRbac', !$viewOnly->isSuperadmin());

$_SESSION['user_permissions_map'] = ['incident reporting' => ['VIEW', 'VERIFY_INCIDENT']];
$alias = DrrmIncidentAuthorizationService::fromTrustedSession();
incidentAssert('ResourceAliasRejected', !$alias->canView());

$_SESSION['current_user_details']['is_superadmin'] = true;
$superadmin = DrrmIncidentAuthorizationService::fromTrustedSession();
incidentAssert('SuperadminCanUseAllIncidentActions',
    $superadmin->canView()
    && $superadmin->allowsLifecycleAction('REVIEW')
    && $superadmin->allowsLifecycleAction('VERIFY')
    && $superadmin->allowsLifecycleAction('ASSIGN')
    && $superadmin->canUpdateResponse()
    && $superadmin->allowsLifecycleAction('RESOLVE')
    && $superadmin->allowsLifecycleAction('CLOSE')
    && $superadmin->allowsLifecycleAction('REJECT')
);

$csrf = new DrrmIncidentCsrfService();
$csrfToken = $csrf->token();
incidentAssert('CsrfTokenValid', strlen($csrfToken) === 43 && $csrf->validate($csrfToken));
incidentAssert('CsrfMissingRejected', !$csrf->validate(null));
incidentAssert('CsrfInvalidRejected', !$csrf->validate('invalid'));
$_SESSION['drrm_incident_csrf']['issued_at'] = time() - DrrmIncidentCsrfService::TOKEN_TTL_SECONDS;
incidentAssert('CsrfExpiredRejected', !$csrf->validate($csrfToken));

$emptyStore = new IncidentTestStore();
$readService = new DrrmIncidentReadService($emptyStore);
$summary = $readService->summary();
incidentAssert('SummaryReturnsRealZeroCounts', $summary === [
    'submitted' => 0,
    'under_review' => 0,
    'active_response' => 0,
    'resolved_today' => 0,
    'total' => 0,
]);
$list = $readService->incidents();
incidentAssert('EmptyIncidentListReturned', $list['incidents'] === [] && $list['count'] === 0);
incidentAssertThrows('MalformedFilterRejected', InvalidArgumentException::class,
    fn () => $readService->incidents(['status' => 'ACTIVE'])
);

$incidentId = '11111111-1111-4111-8111-111111111111';
$timingStore = new IncidentTestStore();
$timingService = new DrrmIncidentReadService($timingStore);
$reportedAt = '2026-08-24T00:00:00.850000+00:00';
$assignedAt = '2026-08-24T00:04:00+00:00';
$dispatchAt = '2026-08-24T08:08:01.100000+08:00';
$resolvedAt = '2026-08-24T01:12:00.850000+00:00';
$closedAt = '2026-08-24T01:22:00+00:00';
$reviewAt = '2026-08-24T00:02:00+00:00';
$dispatchEvent = ['from_status' => 'ASSIGNED', 'to_status' => 'RESPONDING', 'changed_at' => $dispatchAt];
$incidentRecord = [
    'id' => $incidentId,
    'incident_number' => 'INC-2026-000001',
    'title' => 'Flooded road',
    'description' => 'Water is crossing the road.',
    'status' => 'RESPONDING',
    'reported_at' => $reportedAt,
    'reporter_type' => 'CITIZEN',
    'source' => 'CITIZEN_MOBILE',
    'verification_status' => 'VERIFIED',
    'verified_at' => '2026-08-24T00:03:00+00:00',
    'created_at' => $reportedAt,
    'updated_at' => '2026-08-24T00:30:00+00:00',
    'location_description' => 'Samson Road',
    'latitude' => null,
    'longitude' => null,
    'incident_type' => ['code' => 'FLOOD', 'label' => 'Flood'],
    'severity' => ['code' => 'MODERATE', 'label' => 'Moderate'],
    'status_history' => [
        ['from_status' => 'SUBMITTED', 'to_status' => 'UNDER_REVIEW', 'changed_at' => $reviewAt],
        ['from_status' => 'VERIFIED', 'to_status' => 'ASSIGNED', 'changed_at' => $assignedAt],
        $dispatchEvent,
    ],
    'assignments' => [['assigned_at' => $assignedAt, 'assigned_by_reference' => 'USER:42']],
    'response_logs' => [['action_type' => 'DISPATCH_NOTE', 'created_at' => $dispatchAt]],
];
$timingStore->detailRecord = $incidentRecord;
$details = $timingService->details($incidentId);
incidentAssert('ReportedTimestampIsPreserved', $details['reported_at'] === $reportedAt);
incidentAssert('ReviewAndVerificationHaveDistinctTimestamps',
    $details['reviewed_at'] === $reviewAt && $details['verified_at'] === $incidentRecord['verified_at']);
incidentAssert('AssignmentTimestampUsesAssignmentRecord', $details['assigned_at'] === $assignedAt);
incidentAssert('OperationalDispatchDefinesFirstResponse', $details['first_response_at'] === $dispatchAt);
incidentAssert('ResponseSecondsRespectTimezonesAndSubseconds', $details['response_time_seconds'] === 480);
incidentAssert('DetailsReadOneSnapshotAndPreserveAuditTrails',
    count($timingStore->readCalls) === 1
    && str_contains($timingStore->readCalls[0][1]['select'], 'status_history:drrm_incident_status_history(')
    && ($timingStore->readCalls[0][1]['status_history.order'] ?? null) === 'changed_at.asc'
    && $details['status_history'] === $incidentRecord['status_history']
    && $details['assignments'] === $incidentRecord['assignments']
    && $details['response_logs'] === $incidentRecord['response_logs']
    && $timingStore->rpcCalls === []);

$timingStore->detailRecord['response_logs'][] = ['action_type' => 'DISPATCH_NOTE', 'created_at' => '2026-08-24T00:10:00Z'];
$timingStore->detailRecord['response_logs'][] = ['action_type' => 'RESPONSE_UPDATE', 'created_at' => '2026-08-24T00:25:00Z'];
$details = $timingService->details($incidentId);
incidentAssert('RepeatedDispatchAndUpdatesPreserveFirstResponse',
    $details['first_response_at'] === $dispatchAt
    && $details['response_time_seconds'] === 480
    && count($details['response_logs']) === 3);

$timingStore->detailRecord = array_replace($incidentRecord, [
    'assignments' => [],
    'status_history' => array_slice($incidentRecord['status_history'], 0, 2),
    'response_logs' => [['action_type' => 'RESPONSE_UPDATE', 'created_at' => $dispatchAt]],
    'resolved_at' => $resolvedAt,
    'closed_at' => $closedAt,
]);
$details = $timingService->details($incidentId);
incidentAssert('AssignmentRequiresAnAssignmentRecord', $details['assigned_at'] === null);
incidentAssert('ResponseLogsAloneDoNotEstablishDispatch',
    $details['first_response_at'] === null && $details['response_time_seconds'] === null);
incidentAssert('OpenIncidentHasNoResolutionOrClosure',
    $details['resolved_at'] === null && $details['resolution_time_seconds'] === null && $details['closed_at'] === null);

$timingStore->detailRecord['status_history'][] = array_replace($dispatchEvent, ['changed_at' => '2026-08-24T00:00:00.800000Z']);
$timingStore->detailRecord['status_history'][] = array_replace($dispatchEvent, ['changed_at' => '2026-08-32T00:08:01Z']);
$details = $timingService->details($incidentId);
incidentAssert('PreReportAndMalformedResponsesAreExcluded',
    $details['first_response_at'] === null && $details['response_time_seconds'] === null);

$timingStore->detailRecord = array_replace($incidentRecord, [
    'status' => 'RESOLVED',
    'resolved_at' => $resolvedAt,
    'closed_at' => $closedAt,
]);
$details = $timingService->details($incidentId);
incidentAssert('ResolvedIncidentExposesResolutionTime',
    $details['resolved_at'] === $resolvedAt && $details['resolution_time_seconds'] === 4320 && $details['closed_at'] === null);
$timingStore->detailRecord['status'] = 'CLOSED';
incidentAssert('ClosedIncidentExposesActualClosure', $timingService->details($incidentId)['closed_at'] === $closedAt);
$timingStore->detailRecord['resolved_at'] = '2026-08-23T23:50:00Z';
$details = $timingService->details($incidentId);
incidentAssert('PreReportResolutionIsExcluded',
    $details['resolved_at'] === null && $details['resolution_time_seconds'] === null && $details['closed_at'] === null);

$submittedStore = new IncidentTestStore('SUBMITTED');
$submittedService = new DrrmIncidentWriteService($submittedStore);
incidentAssertThrows('InvalidBackwardOrSkippedTransitionRejected', DrrmIncidentLifecycleException::class,
    fn () => $submittedService->transition([
        'incident_id' => $incidentId,
        'action' => 'VERIFY',
    ], 'USER:42')
);
incidentAssertThrows('BrowserSuppliedStatusRejected', DrrmIncidentValidationException::class,
    fn () => $submittedService->transition([
        'incident_id' => $incidentId,
        'action' => 'REVIEW',
        'status' => 'CLOSED',
    ], 'USER:42')
);
incidentAssertThrows('HtmlResponseRejected', DrrmIncidentValidationException::class,
    fn () => (new DrrmIncidentWriteService(new IncidentTestStore('RESPONDING')))->addResponse([
        'incident_id' => $incidentId,
        'action_type' => 'RESPONSE_UPDATE',
        'message' => '<b>unsafe</b>',
    ], 'USER:42')
);
incidentAssertThrows('AssignmentTargetRequired', DrrmIncidentValidationException::class,
    fn () => (new DrrmIncidentWriteService(new IncidentTestStore('VERIFIED')))->transition([
        'incident_id' => $incidentId,
        'action' => 'ASSIGN',
    ], 'USER:42')
);
incidentAssertThrows('ResolutionNoteRequired', DrrmIncidentValidationException::class,
    fn () => (new DrrmIncidentWriteService(new IncidentTestStore('RESPONDING')))->transition([
        'incident_id' => $incidentId,
        'action' => 'RESOLVE',
    ], 'USER:42')
);

$reviewResult = $submittedService->transition([
    'incident_id' => $incidentId,
    'action' => 'REVIEW',
    'notes' => 'Initial verification review started.',
], 'USER:42');
incidentAssert('ReviewTransitionAccepted', $reviewResult['status'] === 'UNDER_REVIEW');

$assignmentService = new DrrmIncidentWriteService(new IncidentTestStore('VERIFIED'));
$assignmentResult = $assignmentService->transition([
    'incident_id' => $incidentId,
    'action' => 'ASSIGN',
    'assigned_department_reference' => 'DEPARTMENT:12',
], 'USER:42');
incidentAssert('AssignmentTransitionAccepted', $assignmentResult['status'] === 'ASSIGNED');

$responseService = new DrrmIncidentWriteService(new IncidentTestStore('ASSIGNED'));
incidentAssertThrows('DispatchRequiredToStartResponse', DrrmIncidentLifecycleException::class,
    fn () => $responseService->addResponse([
        'incident_id' => $incidentId,
        'action_type' => 'RESPONSE_UPDATE',
        'message' => 'Update recorded.',
    ], 'USER:42')
);
$responseResult = $responseService->addResponse([
    'incident_id' => $incidentId,
    'action_type' => 'DISPATCH_NOTE',
    'message' => 'Response team dispatched.',
], 'USER:42');
incidentAssert('DispatchStartsResponse', $responseResult['status'] === 'RESPONDING');
$timingMutationStore = new IncidentTestStore('RESPONDING');
$timingMutationService = new DrrmIncidentWriteService($timingMutationStore);
foreach ([
    'reported_at' => $reportedAt, 'reviewed_at' => $reviewAt, 'assigned_at' => $assignedAt,
    'first_response_at' => $dispatchAt, 'resolved_at' => $resolvedAt, 'closed_at' => $closedAt,
    'response_time_seconds' => 480, 'resolution_time_seconds' => 4320,
] as $field => $value) {
    incidentAssertThrows('ResponseRejectsClientField_' . $field, DrrmIncidentValidationException::class,
        fn () => $timingMutationService->addResponse([
            'incident_id' => $incidentId, 'action_type' => 'RESPONSE_UPDATE', 'message' => 'Update recorded.',
            $field => $value,
        ], 'USER:42')
    );
    incidentAssertThrows('TransitionRejectsClientField_' . $field, DrrmIncidentValidationException::class,
        fn () => $timingMutationService->transition([
            'incident_id' => $incidentId, 'action' => 'RESOLVE', 'notes' => 'Road reopened.',
            $field => $value,
        ], 'USER:42')
    );
}
incidentAssert('ClientSuppliedTimingNeverReachesDataStore',
    $timingMutationStore->readCalls === [] && $timingMutationStore->rpcCalls === []);
$resolutionResult = $timingMutationService->transition([
    'incident_id' => $incidentId, 'action' => 'RESOLVE', 'notes' => 'Road reopened.',
], 'USER:42');
incidentAssert('ActiveResponseCanBeResolved', $resolutionResult['status'] === 'RESOLVED');
incidentAssert('SessionActorUsesStableReference', DrrmIncidentWriteService::actorReferenceFromSession() === 'USER:42');

$migration = file_get_contents(__DIR__ . '/../supabase/migrations/20260824000100_module3_incident_reporting_foundation.sql');
if (!is_string($migration)) {
    throw new RuntimeException('The Module 3 migration could not be read.');
}
incidentAssert('MigrationTransactionBounded', str_starts_with(ltrim($migration), '-- CIVENTRAL')
    && str_contains($migration, "begin;") && str_ends_with(rtrim($migration), 'commit;'));
incidentAssert('MigrationEnablesAllRls', substr_count($migration, ' enable row level security;') === 6);
incidentAssert('BrowserRolesCannotMutate', substr_count($migration, 'from public, anon, authenticated;') >= 12);
incidentAssert('NoFakeIncidentSeed', !str_contains($migration, 'insert into public.drrm_incidents ('));
incidentAssert('NoWarningAutomation', !str_contains($migration, 'insert into public.early_warnings'));
incidentAssert('NoTensorFlowCoupling', stripos($migration, 'tensorflow') === false);
incidentAssert('IncidentNumberUsesSequence', str_contains($migration, "nextval('public.drrm_incident_number_seq')"));

$sidebar = file_get_contents(__DIR__ . '/../includes/sidebar.php');
incidentAssert('SidebarModuleOrderPreserved', is_string($sidebar)
    && strpos($sidebar, 'Hazard & Evacuation Map System') < strpos($sidebar, 'Relief Goods Distribution Tracker')
    && strpos($sidebar, 'Relief Goods Distribution Tracker') < strpos($sidebar, 'incident-reporting-response.php')
    && strpos($sidebar, 'incident-reporting-response.php') < strpos($sidebar, 'Disaster Early Warning System')
    && strpos($sidebar, 'Disaster Early Warning System') < strpos($sidebar, 'Barangay DRRM Coordination Tool'));
$dashboardScript = file_get_contents(__DIR__ . '/../assets/js/dashboard.js');
incidentAssert('DashboardModule3ReadinessEnabled', is_string($dashboardScript)
    && str_contains($dashboardScript, 'enableIncidentModuleOnDrrmOverview')
    && str_contains($dashboardScript, 'incident-reporting-response.php')
    && str_contains($dashboardScript, "readinessStatus.textContent = 'Available'"));
incidentAssert('DashboardDoesNotEnableModules2Or5', is_string($dashboardScript)
    && !str_contains($dashboardScript, 'Relief Goods Distribution Tracker')
    && !str_contains($dashboardScript, 'Barangay DRRM Coordination Tool'));

$_SESSION = [];
session_destroy();

if ($failures !== []) {
    fwrite(STDERR, 'Module 3 foundation failures: ' . implode(', ', $failures) . PHP_EOL);
    exit(1);
}

echo "Module3Foundation=PASS\n";
