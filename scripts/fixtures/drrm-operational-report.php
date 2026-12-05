<?php

declare(strict_types=1);

use App\Services\DrrmBarangayCatalogService;
use App\Services\DrrmDataStoreInterface;

require_once __DIR__ . '/../../src/Services/DrrmOperationalReportService.php';

final class OperationalReportTestStore implements DrrmDataStoreInterface
{
    public array $calls = [];

    public function __construct(private readonly array $tables, private readonly int $pageSize = 7) {}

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
            if (str_starts_with($query['id'] ?? '', 'gt.') && strcmp($row['id'], substr($query['id'], 3)) <= 0) {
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
                    foreach (explode(',', trim($query[$key], '()')) as $term) {
                        if (preg_match('/^(\w+)\.(gte|lt)\.(.+)$/D', $term, $match) !== 1) {
                            throw new RuntimeException('Invalid date predicate on ' . $resource);
                        }
                        $actual = new DateTimeImmutable($fields[$match[1]]);
                        $boundary = new DateTimeImmutable($match[3]);
                        if ($match[2] === 'gte' ? $actual < $boundary : $actual >= $boundary) {
                            return false;
                        }
                    }
                }
            }
            foreach ([
                'id' => $row['id'], 'distribution_id' => $row['distribution_id'] ?? null,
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
        if (($query['order'] ?? null) === 'distributed_at.desc,id.desc') {
            usort($rows, static fn (array $a, array $b): int =>
                (new DateTimeImmutable($b['distributed_at'])) <=> (new DateTimeImmutable($a['distributed_at']))
                    ?: strcmp($b['id'], $a['id']));
        } else {
            usort($rows, static fn (array $a, array $b): int => strcmp($a['id'], $b['id']));
        }
        // Simulate a gateway configured below the service's requested page size.
        return array_slice($rows, (int) ($query['offset'] ?? 0), min($this->pageSize, (int) ($query['limit'] ?? $this->pageSize)));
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

function reportId(int $number): string
{
    return sprintf('00000000-0000-4000-8000-%012d', $number);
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
