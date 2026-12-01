<?php

declare(strict_types=1);

namespace App\Services;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

require_once __DIR__ . '/DrrmIncidentReadService.php';
require_once __DIR__ . '/DrrmEarlyWarningWriteService.php';
require_once __DIR__ . '/DrrmBarangayCoordinationService.php';

final class DrrmOperationalReportInputException extends InvalidArgumentException {}

final class DrrmOperationalReportCriteria
{
    public const TIMEZONE = 'Asia/Manila';
    public const WARNING_STATUSES = ['DRAFT', 'ACTIVE', 'EXPIRED', 'CANCELLED', 'ARCHIVED'];
    public const SECTIONS = [
        'incidents' => 'Incidents', 'relief' => 'Relief distributions',
        'warnings' => 'Early warnings', 'coordination' => 'Barangay coordination',
    ];
    public const CODE_FILTERS = [
        'incident_type' => DrrmIncidentReadService::INCIDENT_TYPES,
        'incident_status' => DrrmIncidentReadService::STATUSES,
        'incident_severity' => DrrmIncidentReadService::SEVERITIES,
        'warning_type' => DrrmEarlyWarningWriteService::HAZARD_TYPES,
        'warning_status' => self::WARNING_STATUSES,
        'coordination_status' => DrrmBarangayCoordinationService::REQUEST_STATUSES,
    ];

    private function __construct(
        public readonly string $period,
        public readonly DateTimeImmutable $start,
        public readonly DateTimeImmutable $endExclusive,
        public readonly DateTimeImmutable $asOf,
        public readonly array $filters,
        public readonly string $section,
        public readonly int $page
    ) {}

    public static function fromQuery(array $query, ?DateTimeImmutable $now = null): self
    {
        $keys = [
            'period', 'start_date', 'end_date', 'barangay_id', 'relief_item_id', 'section', 'page',
            ...array_keys(self::CODE_FILTERS),
        ];
        foreach ($query as $key => $value) {
            if (!in_array($key, $keys, true) || !is_string($value) || strlen($value) > 64) {
                throw new DrrmOperationalReportInputException('Invalid report query parameters.');
            }
        }

        $timezone = new DateTimeZone(self::TIMEZONE);
        $asOf = ($now ?? new DateTimeImmutable('now'))->setTimezone($timezone);
        $period = $query['period'] ?? 'weekly';
        $startInput = self::date($query['start_date'] ?? '', $timezone);
        $endInput = self::date($query['end_date'] ?? '', $timezone);
        $anchor = $startInput ?? $asOf->setTime(0, 0);
        switch ($period) {
            case 'weekly':
                $start = $anchor->modify('monday this week');
                $endExclusive = $start->modify('+7 days');
                break;
            case 'monthly':
                $start = $anchor->modify('first day of this month');
                $endExclusive = $start->modify('+1 month');
                break;
            case 'custom':
                if ($startInput === null || $endInput === null || $startInput > $endInput) {
                    throw new DrrmOperationalReportInputException('Enter a start and end date in chronological order.');
                }
                $start = $startInput;
                $endExclusive = $endInput->modify('+1 day');
                if ($start->diff($endExclusive)->days > 366) {
                    throw new DrrmOperationalReportInputException('Custom reports can cover up to 366 days.');
                }
                break;
            default:
                throw new DrrmOperationalReportInputException('Choose a supported report period.');
        }
        if (strlen($start->format('Y-m-d')) !== 10 || strlen($endExclusive->format('Y-m-d')) !== 10) {
            throw new DrrmOperationalReportInputException('The report dates are outside the supported calendar range.');
        }

        $filters = [];
        foreach (self::CODE_FILTERS as $key => $codes) {
            $value = $query[$key] ?? '';
            if ($value !== '') {
                if (!in_array($value, $codes, true)) {
                    throw new DrrmOperationalReportInputException('Choose a supported report filter.');
                }
                $filters[$key] = $value;
            }
        }
        foreach (['barangay_id', 'relief_item_id'] as $key) {
            $value = strtolower($query[$key] ?? '');
            if ($value !== '') {
                if (!self::isUuid($value)) {
                    throw new DrrmOperationalReportInputException('Choose a valid barangay or relief item.');
                }
                $filters[$key] = $value;
            }
        }
        $section = $query['section'] ?? 'incidents';
        $page = $query['page'] ?? '1';
        if (!isset(self::SECTIONS[$section]) || preg_match('/^[1-9][0-9]{0,3}$/D', $page) !== 1) {
            throw new DrrmOperationalReportInputException('Choose a valid record section and page.');
        }
        return new self($period, $start, $endExclusive, $asOf, $filters, $section, (int) $page);
    }

    public function endDate(): string
    {
        return $this->endExclusive->modify('-1 day')->format('Y-m-d');
    }

    /** Inclusive Philippine start midnight and exclusive midnight after the selected end date. */
    public function datePredicate(string $column): string
    {
        $utc = new DateTimeZone('UTC');
        return '(' . $column . '.gte.' . $this->start->setTimezone($utc)->format(DATE_ATOM)
            . ',' . $column . '.lt.' . $this->endExclusive->setTimezone($utc)->format(DATE_ATOM) . ')';
    }

    public static function isUuid(mixed $value): bool
    {
        return is_string($value)
            && preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D', $value) === 1;
    }

    private static function date(string $value, DateTimeZone $timezone): ?DateTimeImmutable
    {
        if ($value === '') {
            return null;
        }
        $date = preg_match('/^(?!0000)[0-9]{4}-[0-9]{2}-[0-9]{2}$/D', $value) === 1
            ? DateTimeImmutable::createFromFormat('!Y-m-d', $value, $timezone)
            : false;
        if ($date === false || $date->format('Y-m-d') !== $value) {
            throw new DrrmOperationalReportInputException('Use valid calendar dates in YYYY-MM-DD format.');
        }
        return $date;
    }
}
