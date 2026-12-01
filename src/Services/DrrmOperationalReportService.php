<?php

declare(strict_types=1);

namespace App\Services;

use DateTimeImmutable;
use DateTimeZone;
use RuntimeException;

require_once __DIR__ . '/DrrmOperationalReportCriteria.php';
require_once __DIR__ . '/DrrmBarangayCatalogService.php';
require_once __DIR__ . '/DrrmEarlyWarningLifecyclePolicy.php';

final class DrrmOperationalReportService
{
    private const SOURCE_PAGE_SIZE = 500;
    private const SOURCE_ROW_LIMIT = 10000;
    private const REGISTER_PAGE_SIZE = 25;

    private ?array $options = null;

    public function __construct(private readonly DrrmDataStoreInterface $store) {}

    public function filterOptions(): array
    {
        if ($this->options !== null) {
            return $this->options;
        }
        $barangays = (new DrrmBarangayCatalogService($this->store))->availableBarangays();
        $reliefItems = $this->readAll('relief_items', ['select' => 'id,item_name,category,unit']);
        usort($barangays, static fn (array $a, array $b): int => strnatcasecmp($a['name'], $b['name']));
        usort($reliefItems, static fn (array $a, array $b): int => strnatcasecmp($a['item_name'], $b['item_name']));
        return $this->options = ['barangays' => $barangays, 'relief_items' => $reliefItems];
    }

    /**
     * Metrics use the entire selected cohort. Only the screen register is sliced.
     */
    public function generate(DrrmOperationalReportCriteria $criteria): array
    {
        $report = $this->collect($criteria);
        $records = self::sortRegister($report['sections'][$criteria->section]['rows']);
        foreach ($report['sections'] as &$section) {
            unset($section['rows']);
        }
        unset($section);

        $total = count($records);
        $pages = max(1, (int) ceil($total / self::REGISTER_PAGE_SIZE));
        $page = min($criteria->page, $pages);
        $report['records'] = [
            'section' => $criteria->section,
            'page' => $page,
            'page_size' => self::REGISTER_PAGE_SIZE,
            'total' => $total,
            'pages' => $pages,
            'rows' => array_slice($records, ($page - 1) * self::REGISTER_PAGE_SIZE, self::REGISTER_PAGE_SIZE),
        ];
        return $report;
    }

    public function generateForExport(DrrmOperationalReportCriteria $criteria): array
    {
        $report = $this->collect($criteria);
        foreach ($report['sections'] as &$section) {
            $section['rows'] = self::sortRegister($section['rows']);
        }
        unset($section);
        return $report;
    }

    private static function sortRegister(array $rows): array
    {
        usort($rows, static fn (array $a, array $b): int =>
            strcmp($b['occurred_at'], $a['occurred_at']) ?: strcmp($b['id'], $a['id']));
        return $rows;
    }

    private function collect(DrrmOperationalReportCriteria $criteria): array
    {
        $options = $this->filterOptions();
        $barangayId = $criteria->filters['barangay_id'] ?? null;
        $reliefItemId = $criteria->filters['relief_item_id'] ?? null;
        $items = array_column($options['relief_items'], null, 'id');
        if ($barangayId !== null && !in_array($barangayId, array_column($options['barangays'], 'barangay_id'), true)) {
            throw new DrrmOperationalReportInputException('Choose a barangay from the current reference catalog.');
        }
        if ($reliefItemId !== null && !isset($items[$reliefItemId])) {
            throw new DrrmOperationalReportInputException('Choose an item from the relief catalog.');
        }

        $sections = [
            'incidents' => $this->incidents($criteria),
            'relief' => $this->relief($criteria, $items),
            'warnings' => $this->warnings($criteria),
            'coordination' => $this->coordination($criteria),
        ];
        return [
            'schema_version' => 1,
            'period' => $this->period($criteria),
            'date_basis' => [
                'incidents' => 'reported_at', 'relief' => 'distributed_at', 'warnings' => 'created_at',
                'coordination' => ['situation_reports' => 'reported_at', 'assistance_requests' => 'requested_at'],
            ],
            'filters' => $criteria->filters,
            'choices' => $options,
            'sections' => $sections,
        ];
    }

    /** Citywide monthly aggregates for the dashboard, without the report register or filter catalogs. */
    public function generateDashboard(?DateTimeImmutable $now = null): array
    {
        $criteria = DrrmOperationalReportCriteria::fromQuery(['period' => 'monthly'], $now);
        $incidents = $this->incidents($criteria);
        $incidentMetrics = $incidents['metrics'];
        $releases = $this->reliefReleases($criteria, $this->reliefReleaseFilters($criteria), 'id');
        $warnings = $this->warnings($criteria);
        $coordination = $this->coordination($criteria);

        $dailyCounts = [];
        $timezone = new DateTimeZone(DrrmOperationalReportCriteria::TIMEZONE);
        for ($day = $criteria->start; $day < $criteria->endExclusive; $day = $day->modify('+1 day')) {
            $dailyCounts[$day->format('Y-m-d')] = 0;
        }
        foreach ($incidents['rows'] as $incident) {
            $day = (new DateTimeImmutable($incident['occurred_at']))->setTimezone($timezone)->format('Y-m-d');
            $dailyCounts[$day]++;
        }

        return [
            'period' => $this->period($criteria),
            'metrics' => [
                'total_incidents' => $incidentMetrics['total'],
                'active_incidents' => $incidentMetrics['open'],
                'resolved_incidents' => $incidentMetrics['resolved'],
                'closed_incidents' => $incidentMetrics['closed'],
                'resolved_and_closed' => $incidentMetrics['resolved'] + $incidentMetrics['closed'],
                'average_response_time_seconds' => $incidentMetrics['average_response_time_seconds'],
                'response_recorded' => $incidentMetrics['response_recorded'],
                'active_warnings' => $warnings['metrics']['active'],
                'relief_distributions' => count($releases),
                'open_requests' => $coordination['metrics']['open_requests'],
            ],
            'incident_breakdowns' => [
                'by_type' => $incidents['breakdowns']['by_type'],
                'by_status' => $incidents['breakdowns']['by_status'],
                'by_day' => $dailyCounts,
            ],
        ];
    }

    private function period(DrrmOperationalReportCriteria $criteria): array
    {
        return [
            'kind' => $criteria->period,
            'start_date' => $criteria->start->format('Y-m-d'),
            'end_date' => $criteria->endDate(),
            'timezone' => DrrmOperationalReportCriteria::TIMEZONE,
            'start_inclusive' => $criteria->start->format(DATE_ATOM),
            'end_exclusive' => $criteria->endExclusive->format(DATE_ATOM),
            'status_as_of' => $criteria->asOf->format(DATE_ATOM),
        ];
    }

    private function incidents(DrrmOperationalReportCriteria $criteria): array
    {
        $query = [
            'select' => 'id,incident_number,title,reported_at,status,resolved_at,barangay_id,'
                . 'type:drrm_incident_types!inner(code,label),severity:drrm_incident_severities!inner(code,label),'
                . 'barangay:barangays!drrm_incidents_barangay_id_fkey(name),'
                . 'status_history:drrm_incident_status_history(from_status,to_status,changed_at)',
            'and' => $criteria->datePredicate('reported_at'),
            'status_history.from_status' => 'eq.ASSIGNED',
            'status_history.to_status' => 'eq.RESPONDING',
        ] + $this->filters($criteria, [
            'incident_type' => 'type.code', 'incident_status' => 'status',
            'incident_severity' => 'severity.code', 'barangay_id' => 'barangay_id',
        ]);
        $rows = [];
        $responseTimes = [];
        $resolutionTimes = [];
        foreach ($this->readAll('drrm_incidents', $query) as $incident) {
            $timing = DrrmIncidentReadService::lifecycleTiming($incident);
            if ($timing['response_time_seconds'] !== null) {
                $responseTimes[] = $timing['response_time_seconds'];
            }
            if ($timing['resolution_time_seconds'] !== null) {
                $resolutionTimes[] = $timing['resolution_time_seconds'];
            }
            $rows[] = [
                'id' => $incident['id'],
                'reference' => $incident['incident_number'],
                'title' => $incident['title'],
                'occurred_at' => $this->instant($incident['reported_at']),
                'type' => $incident['type']['label'],
                'severity' => $incident['severity']['label'],
                'status' => $incident['status'],
                'barangay' => $incident['barangay']['name'] ?? 'Unspecified barangay',
                'first_response_at' => $timing['first_response_at'],
                'response_time_seconds' => $timing['response_time_seconds'],
                'resolved_at' => $timing['resolved_at'],
                'resolution_time_seconds' => $timing['resolution_time_seconds'],
            ];
        }
        $statuses = $this->countsBy($rows, 'status');
        return [
            'metrics' => [
                'total' => count($rows),
                'open' => $this->sumCounts($statuses, ['SUBMITTED', 'UNDER_REVIEW', 'VERIFIED', 'ASSIGNED', 'RESPONDING']),
                'resolved' => $statuses['RESOLVED'] ?? 0,
                'closed' => $statuses['CLOSED'] ?? 0,
                'rejected' => $statuses['REJECTED'] ?? 0,
                'response_recorded' => count($responseTimes),
                'response_missing' => count($rows) - count($responseTimes),
                'average_response_time_seconds' => $this->average($responseTimes),
                'median_response_time_seconds' => $this->median($responseTimes),
                'average_resolution_time_seconds' => $this->average($resolutionTimes),
                'resolution_recorded' => count($resolutionTimes),
            ],
            'breakdowns' => [
                'by_type' => $this->countsBy($rows, 'type'),
                'by_status' => $statuses,
                'by_barangay' => $this->countsBy($rows, 'barangay'),
            ],
            'rows' => $rows,
        ];
    }

    private function relief(DrrmOperationalReportCriteria $criteria, array $items): array
    {
        // Both children use the same dated release cohort as the transaction register.
        $releaseFilters = $this->reliefReleaseFilters($criteria);
        $releases = $this->reliefReleases(
            $criteria,
            $releaseFilters,
            'id,destination_type,distributed_at,status,barangay_id,barangay:barangays(name),center:evacuation_centers(name)'
        );
        $itemId = $criteria->filters['relief_item_id'] ?? null;
        $releaseIds = array_fill_keys(array_column($releases, 'id'), true);
        $childFilters = [];
        foreach ($releaseFilters as $field => $filter) {
            $childFilters['distribution.' . $field] = $filter;
        }
        $lineQuery = $childFilters + [
            'select' => 'id,distribution_id,relief_item_id,quantity,distribution:relief_distributions!inner(id)',
        ] + $this->filters($criteria, ['relief_item_id' => 'relief_item_id']);
        $quantities = [];
        foreach ($releases === [] ? [] : $this->readAll('relief_distribution_items', $lineQuery) as $line) {
            if (!isset($releaseIds[$line['distribution_id']])) {
                continue;
            }
            $id = $line['relief_item_id'];
            $quantity = $line['quantity'];
            if (!isset($items[$id]) || !is_numeric($quantity) || (float) $quantity <= 0 || (float) $quantity >= 1e11) {
                throw new RuntimeException('Invalid relief distribution line.');
            }
            // The source stores three decimal places. Sum integer thousandths.
            $quantities[$id] = ($quantities[$id] ?? 0) + (int) round((float) $quantity * 1000);
        }

        $byItem = [];
        $byUnit = [];
        foreach ($items as $item) {
            $id = $item['id'];
            if (!isset($quantities[$id])) {
                continue;
            }
            $byItem[] = ['item_id' => $id, 'label' => $item['item_name'], 'category' => $item['category'],
                'unit' => $item['unit'], 'quantity' => $quantities[$id] / 1000];
            $byUnit[$item['unit']] = ($byUnit[$item['unit']] ?? 0) + $quantities[$id];
        }
        ksort($byUnit, SORT_NATURAL | SORT_FLAG_CASE);
        foreach ($byUnit as &$quantity) {
            $quantity /= 1000;
        }
        unset($quantity);

        $beneficiaryQuery = $childFilters + [
            'select' => 'id,beneficiary_id,distribution_id,distribution:relief_distributions!inner(id)',
        ];
        if ($itemId !== null) {
            $beneficiaryQuery['select'] = 'id,beneficiary_id,distribution_id,'
                . 'distribution:relief_distributions!inner(id,matching_items:relief_distribution_items!inner(id))';
            $beneficiaryQuery['distribution.matching_items.relief_item_id'] = 'eq.' . $itemId;
        }
        $households = [];
        $servings = [];
        foreach ($releases === [] ? [] : $this->readAll('relief_distribution_beneficiaries', $beneficiaryQuery) as $serving) {
            $id = $serving['distribution_id'];
            if (isset($releaseIds[$id])) {
                $households[$serving['beneficiary_id']] = true;
                $servings[$id] = ($servings[$id] ?? 0) + 1;
            }
        }
        $rows = [];
        foreach ($releases as $release) {
            $direct = $release['destination_type'] === 'BARANGAY';
            $barangay = $direct ? ($release['barangay']['name'] ?? 'Unspecified barangay') : 'Evacuation center destinations';
            $rows[] = [
                'id' => $release['id'],
                'occurred_at' => $this->instant($release['distributed_at']),
                'destination' => $direct ? $barangay : ($release['center']['name'] ?? 'Evacuation center'),
                'barangay' => $barangay,
                'status' => $release['status'],
                'recorded_servings' => $servings[$release['id']] ?? 0,
            ];
        }
        return [
            'metrics' => [
                'total' => count($releases),
                'beneficiary_households' => count($households),
                'recorded_servings' => array_sum($servings),
            ],
            'breakdowns' => [
                'by_barangay' => $this->countsBy($rows, 'barangay'),
                'quantity_by_unit' => $byUnit,
                'quantity_by_item' => $byItem,
            ],
            'rows' => $rows,
        ];
    }

    private function reliefReleaseFilters(DrrmOperationalReportCriteria $criteria): array
    {
        return [
            'and' => $criteria->datePredicate('distributed_at'),
            'status' => 'in.(RELEASED,RECEIVED)',
        ] + $this->filters($criteria, ['barangay_id' => 'barangay_id']);
    }

    private function reliefReleases(DrrmOperationalReportCriteria $criteria, array $filters, string $select): array
    {
        $query = $filters + ['select' => $select];
        $itemId = $criteria->filters['relief_item_id'] ?? null;
        if ($itemId !== null) {
            $query['select'] .= ',matching_items:relief_distribution_items!inner(id)';
            $query['matching_items.relief_item_id'] = 'eq.' . $itemId;
        }
        return $this->readAll('relief_distributions', $query);
    }

    private function warnings(DrrmOperationalReportCriteria $criteria): array
    {
        $query = [
            'select' => 'id,title,hazard_type,status,created_at,issued_at,valid_until,risk:risk_levels(code)',
            'and' => $criteria->datePredicate('created_at'),
        ] + $this->filters($criteria, ['warning_type' => 'hazard_type']);
        $statusFilter = $criteria->filters['warning_status'] ?? null;
        if ($statusFilter !== null) {
            $query['status'] = $statusFilter === 'EXPIRED' ? 'in.(ACTIVE,EXPIRED)' : 'eq.' . $statusFilter;
        }
        $rows = [];
        $active = 0;
        foreach ($this->readAll('early_warnings', $query) as $warning) {
            $status = DrrmEarlyWarningLifecyclePolicy::effectiveStatus($warning, $criteria->asOf);
            $isActive = DrrmEarlyWarningLifecyclePolicy::isEffectivelyActive($warning, $criteria->asOf);
            if ($statusFilter !== null && ($statusFilter !== $status || ($statusFilter === 'ACTIVE' && !$isActive))) {
                continue;
            }
            $active += (int) $isActive;
            $rows[] = [
                'id' => $warning['id'],
                'title' => $warning['title'],
                'occurred_at' => $this->instant($warning['created_at']),
                'type' => $warning['hazard_type'],
                'risk' => $warning['risk']['code'],
                'status' => $status,
            ];
        }
        $statuses = $this->countsBy($rows, 'status');
        return [
            'metrics' => [
                'total' => count($rows), 'active' => $active, 'draft' => $statuses['DRAFT'] ?? 0,
                'expired' => $statuses['EXPIRED'] ?? 0, 'cancelled' => $statuses['CANCELLED'] ?? 0,
                'archived' => $statuses['ARCHIVED'] ?? 0,
            ],
            'breakdowns' => [
                'by_type' => $this->countsBy($rows, 'type'), 'by_status' => $statuses,
                'by_risk' => $this->countsBy($rows, 'risk'),
            ],
            'rows' => $rows,
        ];
    }

    private function coordination(DrrmOperationalReportCriteria $criteria): array
    {
        $barangay = $this->filters($criteria, ['barangay_id' => 'barangay_id']);
        $reports = isset($criteria->filters['coordination_status']) ? [] : $this->readAll('drrm_barangay_status_reports', [
            'select' => 'id,reported_at,situation_level,barangay:barangays(name)',
            'and' => $criteria->datePredicate('reported_at'),
        ] + $barangay);
        $requests = $this->readAll('drrm_barangay_assistance_requests', [
            'select' => 'id,requested_at,request_category,status,barangay:barangays(name)',
            'and' => $criteria->datePredicate('requested_at'),
        ] + $barangay + $this->filters($criteria, ['coordination_status' => 'status']));
        $rows = [];
        foreach ($reports as $report) {
            $rows[] = [
                'id' => $report['id'], 'kind' => 'Situation report', 'occurred_at' => $this->instant($report['reported_at']),
                'barangay' => $report['barangay']['name'], 'detail' => $report['situation_level'], 'status' => null,
            ];
        }
        foreach ($requests as $request) {
            $rows[] = [
                'id' => $request['id'], 'kind' => 'Assistance request', 'occurred_at' => $this->instant($request['requested_at']),
                'barangay' => $request['barangay']['name'], 'detail' => $request['request_category'], 'status' => $request['status'],
            ];
        }
        $statuses = $this->countsBy($requests, 'status');
        return [
            'metrics' => [
                'total' => count($rows), 'situation_reports' => count($reports), 'assistance_requests' => count($requests),
                'open_requests' => $this->sumCounts($statuses, ['PENDING', 'ACKNOWLEDGED', 'IN_PROGRESS']),
                'completed_requests' => $statuses['COMPLETED'] ?? 0, 'cancelled_requests' => $statuses['CANCELLED'] ?? 0,
            ],
            'breakdowns' => [
                'by_barangay' => $this->countsBy($rows, 'barangay'),
                'by_request_status' => $statuses,
                'by_situation_level' => $this->countsBy($reports, 'situation_level'),
            ],
            'rows' => $rows,
        ];
    }

    private function filters(DrrmOperationalReportCriteria $criteria, array $fields): array
    {
        $filters = [];
        foreach ($fields as $key => $field) {
            if (isset($criteria->filters[$key])) {
                $filters[$field] = 'eq.' . $criteria->filters[$key];
            }
        }
        return $filters;
    }

    /** Walk the UUID keyset through exhaustion, including when the gateway returns a short page. */
    private function readAll(string $resource, array $query): array
    {
        $query['order'] = 'id.asc';
        $query['limit'] = self::SOURCE_PAGE_SIZE;
        $all = [];
        $last = null;
        do {
            $page = $this->store->get($resource, $query);
            if (!array_is_list($page) || count($page) > self::SOURCE_PAGE_SIZE) {
                throw new RuntimeException('Invalid report source page.');
            }
            foreach ($page as $row) {
                $id = is_array($row) ? ($row['id'] ?? null) : null;
                if (!DrrmOperationalReportCriteria::isUuid($id) || ($last !== null && strcmp($id, $last) <= 0)) {
                    throw new RuntimeException('Invalid report source cursor.');
                }
                if (count($all) === self::SOURCE_ROW_LIMIT) {
                    throw new DrrmOperationalReportInputException('This report is too large. Use a shorter period or narrower filters.');
                }
                $all[] = $row;
                $last = $id;
            }
            if ($last !== null) {
                $query['id'] = 'gt.' . $last;
            }
        } while ($page !== []);
        return $all;
    }

    private function instant(mixed $value): string
    {
        $timestamp = DrrmEarlyWarningLifecyclePolicy::parseTimestamp($value);
        if ($timestamp === null) {
            throw new RuntimeException('Invalid report source timestamp.');
        }
        return $timestamp->format('Y-m-d\TH:i:s.u\Z');
    }

    private function countsBy(array $rows, string $key): array
    {
        $counts = [];
        foreach ($rows as $row) {
            $label = $row[$key] ?? null;
            if (!is_string($label) || trim($label) === '') {
                throw new RuntimeException('Invalid report grouping value.');
            }
            $counts[$label] = ($counts[$label] ?? 0) + 1;
        }
        arsort($counts, SORT_NUMERIC);
        return $counts;
    }

    private function sumCounts(array $counts, array $keys): int
    {
        return array_sum(array_intersect_key($counts, array_fill_keys($keys, true)));
    }

    private function average(array $values): ?float
    {
        return $values === [] ? null : round(array_sum($values) / count($values), 2);
    }

    private function median(array $values): ?float
    {
        if ($values === []) {
            return null;
        }
        sort($values, SORT_NUMERIC);
        $middle = intdiv(count($values), 2);
        return count($values) % 2 === 0 ? ($values[$middle - 1] + $values[$middle]) / 2 : $values[$middle];
    }
}
