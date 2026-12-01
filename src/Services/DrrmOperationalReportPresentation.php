<?php

declare(strict_types=1);

namespace App\Services;

use DateTimeImmutable;
use DateTimeZone;

final class DrrmOperationalReportPresentation
{
    public const PERIODS = ['weekly' => 'Weekly', 'monthly' => 'Monthly', 'custom' => 'Custom date range'];

    public const FILTERS = [
        'barangay_id' => 'Barangay',
        'incident_type' => 'Incident type', 'incident_status' => 'Incident status', 'incident_severity' => 'Incident severity',
        'relief_item_id' => 'Relief item',
        'warning_type' => 'Warning type', 'warning_status' => 'Warning status', 'coordination_status' => 'Assistance request status',
    ];

    public const METRICS = [
        'incidents' => [
            'open' => 'Open', 'resolved' => 'Resolved', 'closed' => 'Closed', 'rejected' => 'Rejected',
            'response_recorded' => 'With dispatch time', 'response_missing' => 'Missing dispatch time',
            'average_response_time_seconds' => 'Average response time', 'median_response_time_seconds' => 'Median response time',
            'average_resolution_time_seconds' => 'Average resolution time', 'resolution_recorded' => 'With resolution time',
        ],
        'relief' => ['beneficiary_households' => 'Unique households recorded', 'recorded_servings' => 'Recorded household servings'],
        'warnings' => ['active' => 'Active now', 'draft' => 'Draft', 'expired' => 'Expired', 'cancelled' => 'Cancelled', 'archived' => 'Archived'],
        'coordination' => [
            'situation_reports' => 'Situation reports', 'assistance_requests' => 'Assistance requests',
            'open_requests' => 'Open requests', 'completed_requests' => 'Completed requests', 'cancelled_requests' => 'Cancelled requests',
        ],
    ];

    public const BREAKDOWNS = [
        'by_type' => 'By type', 'by_status' => 'By status', 'by_barangay' => 'By barangay', 'by_risk' => 'By risk level',
        'quantity_by_unit' => 'Quantity released by unit', 'quantity_by_item' => 'Quantity released by item',
        'by_request_status' => 'By request status', 'by_situation_level' => 'By situation level',
    ];

    public const NOTES = [
        'incidents' => 'Incidents reported in the period, grouped by current status. Response time runs from report to recorded dispatch.',
        'relief' => 'Released and received distributions by distribution date. Barangay filters match direct destinations. Households are counted across matching releases.',
        'warnings' => 'Warnings created in the period. Activity and expiry use the warning validity window as of report generation.',
        'coordination' => 'Situation reports by report date and assistance requests by request date. An assistance status filter selects requests only.',
    ];

    public static function codeLabel(string $code): string
    {
        return ucwords(strtolower(str_replace('_', ' ', $code)));
    }

    public static function number(int|float $value): string
    {
        return rtrim(rtrim(number_format($value, 3, '.', ','), '0'), '.');
    }

    public static function localTime(string $timestamp): DateTimeImmutable
    {
        return (new DateTimeImmutable($timestamp))->setTimezone(new DateTimeZone(DrrmOperationalReportCriteria::TIMEZONE));
    }

    public static function breakdownRow(string $section, string $field, int|string $name, mixed $value): array
    {
        if ($field === 'quantity_by_item') {
            return [$value['label'] . ' · ' . $value['category'] . ' (' . $value['unit'] . ')', $value['quantity']];
        }
        if (in_array($field, ['by_status', 'by_request_status', 'by_risk', 'by_situation_level'], true)
            || ($section === 'warnings' && $field === 'by_type')) {
            $name = self::codeLabel((string) $name);
        }
        return [(string) $name, $value];
    }
}
