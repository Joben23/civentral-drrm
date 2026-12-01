<?php

use App\Config\SupabaseConfig;
use App\Services\DrrmOperationalReportAccess;
use App\Services\DrrmOperationalReportCriteria;
use App\Services\DrrmOperationalReportInputException;
use App\Services\DrrmOperationalReportService;
use App\Services\SupabaseRestClient;

$basePath = '../../';
require_once __DIR__ . '/../../src/bootstrap.php';
require_once __DIR__ . '/../../config/supabase.php';
require_once __DIR__ . '/../../src/Services/SupabaseRestClient.php';
require_once __DIR__ . '/../../src/Services/DrrmOperationalReportAccess.php';
require_once __DIR__ . '/../../src/Services/DrrmOperationalReportService.php';

if (!DrrmOperationalReportAccess::canView()) {
    header('Location: ../dashboard.php');
    exit;
}
header('Cache-Control: no-store');
ini_set('display_errors', '0');
session_write_close();

$report = null;
$reportError = null;
$criteria = null;
$choices = [];
try {
    $criteria = DrrmOperationalReportCriteria::fromQuery($_GET);
    $service = new DrrmOperationalReportService(new SupabaseRestClient(SupabaseConfig::fromEnvironment(__DIR__ . '/../../.env')));
    $choices = $service->filterOptions();
    $report = $service->generate($criteria);
} catch (DrrmOperationalReportInputException $exception) {
    http_response_code(422);
    $reportError = $exception->getMessage();
} catch (Throwable) {
    http_response_code(502);
    $reportError = 'The operational report could not be loaded. Try again.';
}

$escape = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$codeLabel = static fn (string $code): string => ucwords(strtolower(str_replace('_', ' ', $code)));
$input = static fn (string $key, string $default = ''): string =>
    is_string($_GET[$key] ?? null) && strlen($_GET[$key]) <= 64 ? $_GET[$key] : $default;
$defaultCriteria = $criteria ?? DrrmOperationalReportCriteria::fromQuery([]);
$periods = ['weekly' => 'Weekly', 'monthly' => 'Monthly', 'custom' => 'Custom date range'];
$sectionLabels = DrrmOperationalReportCriteria::SECTIONS;
$controlLabels = [
    'incident_type' => 'Incident type', 'incident_status' => 'Incident status', 'incident_severity' => 'Incident severity',
    'warning_type' => 'Warning type', 'warning_status' => 'Warning status', 'coordination_status' => 'Assistance request status',
];
$controlOptions = [];
foreach (DrrmOperationalReportCriteria::CODE_FILTERS as $key => $codes) {
    $controlOptions[$key] = array_combine($codes, array_map($codeLabel, $codes));
}
$controlOptions['barangay_id'] = array_column($choices['barangays'] ?? [], 'name', 'barangay_id');
$controlOptions['relief_item_id'] = array_column($choices['relief_items'] ?? [], 'item_name', 'id');
$select = static function (string $name, string $label, array $options, string $value, ?string $placeholder = 'All') use ($escape): void {
    ?>
    <label class="block min-w-0 text-xs font-semibold text-slate-700 dark:text-slate-200">
      <?= $escape($label) ?>
      <select name="<?= $escape($name) ?>" class="mt-1 block w-full rounded-xl border border-slate-200 bg-white px-3 py-2 text-xs text-slate-900 dark:border-slate-700 dark:bg-slate-950 dark:text-white">
        <?php if ($placeholder !== null): ?><option value=""><?= $escape($placeholder) ?></option><?php endif; ?>
        <?php foreach ($options as $key => $nameLabel): ?>
          <option value="<?= $escape($key) ?>"<?= (string) $key === $value ? ' selected' : '' ?>><?= $escape($nameLabel) ?></option>
        <?php endforeach; ?>
      </select>
    </label>
    <?php
};
$number = static fn (int|float $value): string => rtrim(rtrim(number_format($value, 3, '.', ','), '0'), '.');
$duration = static function (int|float|null $value): string {
    if ($value === null) {
        return 'Not recorded';
    }
    $seconds = (int) round($value);
    $hours = intdiv($seconds, 3600);
    $minutes = intdiv($seconds % 3600, 60);
    return $hours > 0 ? "{$hours} h {$minutes} min" : ($minutes > 0 ? "{$minutes} min" : "{$seconds} sec");
};
$localTime = static fn (string $timestamp): string => (new DateTimeImmutable($timestamp))
    ->setTimezone(new DateTimeZone(DrrmOperationalReportCriteria::TIMEZONE))->format('M j, Y g:i a');

$metricLabels = [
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
$breakdownLabels = [
    'by_type' => 'By type', 'by_status' => 'By status', 'by_barangay' => 'By barangay', 'by_risk' => 'By risk level',
    'quantity_by_unit' => 'Quantity released by unit', 'quantity_by_item' => 'Quantity released by item',
    'by_request_status' => 'By request status', 'by_situation_level' => 'By situation level',
];
$notes = [
    'incidents' => 'Incidents reported in the period, grouped by current status. Response time runs from report to recorded dispatch.',
    'relief' => 'Released and received distributions by distribution date. Barangay filters match direct destinations. Households are counted across matching releases.',
    'warnings' => 'Warnings created in the period. Activity and expiry use the warning validity window as of report generation.',
    'coordination' => 'Situation reports by report date and assistance requests by request date. An assistance status filter selects requests only.',
];
$columns = [
    'incidents' => ['reference' => 'Incident', 'title' => 'Title', 'type' => 'Type', 'barangay' => 'Barangay',
        'status' => 'Status', 'response_time_seconds' => 'Response time', 'resolution_time_seconds' => 'Resolution time'],
    'relief' => ['destination' => 'Destination', 'status' => 'Status', 'recorded_servings' => 'Household servings'],
    'warnings' => ['title' => 'Warning', 'type' => 'Type', 'risk' => 'Risk level', 'status' => 'Status'],
    'coordination' => ['kind' => 'Record type', 'barangay' => 'Barangay', 'detail' => 'Situation level or request category', 'status' => 'Request status'],
];
$reportLink = static function (string $section, int $page = 1, array $filters = []) use ($report, $escape): string {
    $query = [
        'period' => $report['period']['kind'], 'start_date' => $report['period']['start_date'],
        'end_date' => $report['period']['end_date'], 'section' => $section, 'page' => $page,
    ] + $filters + $report['filters'];
    return $escape('?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986) . '#report-records');
};

include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/sidebar.php';
?>
<main class="flex-1 min-w-0 w-0 overflow-y-auto p-4 sm:p-6 md:p-8">
<div class="mx-auto w-full max-w-[1600px] space-y-6">
  <header class="border-b border-slate-200 pb-5 dark:border-slate-800">
    <h1 class="text-2xl font-black tracking-tight text-slate-900 dark:text-white">DRRM Operational Reports</h1>
    <p class="mt-2 text-sm text-slate-600 dark:text-slate-400">Review incident response, relief distributions, early warnings, and barangay coordination for one reporting period.</p>
  </header>

  <form method="get" class="space-y-4 rounded-2xl border border-slate-200 bg-white p-4 dark:border-slate-800 dark:bg-slate-900 sm:p-5" aria-label="Report filters">
    <div class="grid gap-3 sm:grid-cols-3">
      <?php $select('period', 'Period', $periods, $input('period', 'weekly'), null); ?>
      <?php foreach (['start_date' => 'Start date', 'end_date' => 'End date (custom)'] as $key => $label): ?>
        <?php $dateDefault = $key === 'start_date' ? $defaultCriteria->start->format('Y-m-d') : $defaultCriteria->endDate(); ?>
        <label class="block text-xs font-semibold text-slate-700 dark:text-slate-200">
          <?= $escape($label) ?>
          <input name="<?= $escape($key) ?>" type="date" value="<?= $escape($report['period'][$key] ?? $input($key, $dateDefault)) ?>"
                 class="mt-1 block w-full rounded-xl border border-slate-200 bg-white px-3 py-2 text-xs text-slate-900 dark:border-slate-700 dark:bg-slate-950 dark:text-white">
        </label>
      <?php endforeach; ?>
    </div>
    <p class="text-xs text-slate-600 dark:text-slate-400">Weekly starts Monday. Weekly and monthly use the period containing the start date. Custom uses both dates, including the end date.</p>
    <div class="grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
      <?php $select('barangay_id', 'Barangay', $controlOptions['barangay_id'], $input('barangay_id'), 'All barangays'); ?>
      <?php foreach (['incident_type', 'incident_status', 'incident_severity'] as $key): ?>
        <?php $select($key, $controlLabels[$key], $controlOptions[$key], $input($key)); ?>
      <?php endforeach; ?>
      <?php $select('relief_item_id', 'Relief item', $controlOptions['relief_item_id'], $input('relief_item_id'), 'All items'); ?>
      <?php foreach (['warning_type', 'warning_status', 'coordination_status'] as $key): ?>
        <?php $select($key, $controlLabels[$key], $controlOptions[$key], $input($key)); ?>
      <?php endforeach; ?>
    </div>
    <div class="flex flex-wrap items-center gap-3">
      <button class="rounded-xl bg-brand-dark px-4 py-2 text-xs font-bold text-white" type="submit">Apply filters</button>
      <a class="rounded-xl border border-slate-200 px-4 py-2 text-xs font-bold text-slate-700 dark:border-slate-700 dark:text-slate-200" href="operational-reports.php">Reset</a>
    </div>
  </form>

  <?php if ($reportError !== null): ?>
    <p class="rounded-xl border border-rose-200 bg-rose-50 p-4 text-sm text-rose-800 dark:border-rose-900 dark:bg-rose-950 dark:text-rose-200" role="alert"><?= $escape($reportError) ?></p>
  <?php elseif ($report !== null): ?>
    <section class="space-y-3" aria-labelledby="report-summary">
      <h2 id="report-summary" class="text-lg font-black text-slate-900 dark:text-white">
        <?= $escape($periods[$report['period']['kind']]) ?> · <?= $escape($report['period']['start_date']) ?> to <?= $escape($report['period']['end_date']) ?>
      </h2>
      <p class="text-xs text-slate-600 dark:text-slate-400">Philippine time · Status checked <?= $escape($localTime($report['period']['status_as_of'])) ?></p>
      <div class="grid grid-cols-2 gap-3 lg:grid-cols-4">
        <?php foreach ($sectionLabels as $key => $label): ?>
          <a href="<?= $reportLink($key) ?>" class="block rounded-2xl border border-slate-200 bg-white p-4 hover:border-brand-medium dark:border-slate-800 dark:bg-slate-900">
            <span class="block text-xs font-bold text-slate-600 dark:text-slate-300"><?= $escape($label) ?></span>
            <strong class="mt-1 block text-2xl text-slate-900 dark:text-white"><?= $escape($number($report['sections'][$key]['metrics']['total'])) ?></strong>
            <span class="mt-2 block text-xs font-semibold text-brand-dark dark:text-brand-medium">View records</span>
          </a>
        <?php endforeach; ?>
      </div>
    </section>

    <div class="grid items-start gap-4 xl:grid-cols-2">
      <?php foreach ($report['sections'] as $key => $section): ?>
        <section aria-labelledby="report-<?= $escape($key) ?>" class="min-w-0 space-y-4 rounded-2xl border border-slate-200 bg-white p-4 dark:border-slate-800 dark:bg-slate-900 sm:p-5">
          <div>
            <h2 id="report-<?= $escape($key) ?>" class="text-sm font-black text-slate-900 dark:text-white"><?= $escape($sectionLabels[$key]) ?></h2>
            <p class="mt-1 text-xs leading-relaxed text-slate-600 dark:text-slate-400"><?= $escape($notes[$key]) ?></p>
          </div>
          <dl class="grid grid-cols-2 gap-3 sm:grid-cols-3">
            <?php foreach ($metricLabels[$key] as $field => $label): ?>
              <?php $value = $section['metrics'][$field]; ?>
              <div class="rounded-xl bg-slate-50 p-3 dark:bg-slate-950/60">
                <dt class="text-xs text-slate-600 dark:text-slate-400"><?= $escape($label) ?></dt>
                <dd class="mt-1 text-sm font-black text-slate-900 dark:text-white">
                  <?php if ($key === 'incidents' && in_array($field, ['resolved', 'closed', 'rejected'], true) && $value > 0): ?>
                    <a class="underline decoration-brand-medium underline-offset-4" aria-label="<?= $escape('View ' . strtolower($label) . ' incidents') ?>"
                       href="<?= $reportLink($key, 1, ['incident_status' => strtoupper($field)]) ?>"><?= $escape($number($value)) ?></a>
                  <?php else: ?>
                    <?= $escape(str_ends_with($field, '_seconds') ? $duration($value) : $number($value)) ?>
                  <?php endif; ?>
                </dd>
              </div>
            <?php endforeach; ?>
          </dl>
          <?php foreach ($section['breakdowns'] as $field => $values): ?>
            <details class="rounded-xl border border-slate-200 p-3 dark:border-slate-800"<?= $field === array_key_first($section['breakdowns']) || $field === 'quantity_by_unit' ? ' open' : '' ?>>
              <summary class="cursor-pointer text-xs font-bold text-slate-800 dark:text-slate-200"><?= $escape($breakdownLabels[$field]) ?></summary>
              <?php if ($values === []): ?>
                <p class="mt-2 text-xs text-slate-600 dark:text-slate-400">No matching records.</p>
              <?php else: ?>
                <div class="mt-2 max-h-72 overflow-auto">
                  <table class="w-full text-left text-xs text-slate-700 dark:text-slate-300">
                    <caption class="sr-only"><?= $escape($sectionLabels[$key] . ' ' . $breakdownLabels[$field]) ?></caption>
                    <thead><tr><th scope="col" class="p-2">Group</th><th scope="col" class="p-2 text-right"><?= str_starts_with($field, 'quantity_') ? 'Quantity' : 'Records' ?></th></tr></thead>
                    <tbody class="divide-y divide-slate-100 dark:divide-slate-800">
                      <?php foreach ($values as $name => $value): ?>
                        <?php
                        if ($field === 'quantity_by_item') {
                            $name = $value['label'] . ' · ' . $value['category'] . ' (' . $value['unit'] . ')';
                            $value = $value['quantity'];
                        } elseif (in_array($field, ['by_status', 'by_request_status', 'by_risk', 'by_situation_level'], true)
                            || ($key === 'warnings' && $field === 'by_type')) {
                            $name = $codeLabel((string) $name);
                        }
                        ?>
                        <tr><th scope="row" class="p-2 font-medium"><?= $escape($name) ?></th><td class="p-2 text-right tabular-nums"><?= $escape($number($value)) ?></td></tr>
                      <?php endforeach; ?>
                    </tbody>
                  </table>
                </div>
              <?php endif; ?>
            </details>
          <?php endforeach; ?>
        </section>
      <?php endforeach; ?>
    </div>

    <?php $register = $report['records']; $selected = $register['section']; ?>
    <section id="report-records" class="space-y-3 rounded-2xl border border-slate-200 bg-white p-4 dark:border-slate-800 dark:bg-slate-900 sm:p-5" aria-labelledby="report-records-title">
      <h2 id="report-records-title" class="text-sm font-black text-slate-900 dark:text-white">Filtered records</h2>
      <nav aria-label="Report record section" class="flex flex-wrap gap-2">
        <?php foreach ($sectionLabels as $key => $label): ?>
          <a href="<?= $reportLink($key) ?>"<?= $selected === $key ? ' aria-current="true"' : '' ?>
             class="rounded-xl px-3 py-2 text-xs font-bold <?= $selected === $key ? 'bg-brand-dark text-white' : 'border border-slate-200 text-slate-700 dark:border-slate-700 dark:text-slate-200' ?>">
            <?= $escape($label) ?>
          </a>
        <?php endforeach; ?>
      </nav>
      <?php if ($register['total'] === 0): ?>
        <p class="text-xs text-slate-600 dark:text-slate-400">No <?= $escape(strtolower($sectionLabels[$selected])) ?> match these filters.</p>
      <?php else: ?>
        <div class="overflow-x-auto">
          <table class="w-full text-left text-xs text-slate-700 dark:text-slate-300">
            <caption class="sr-only"><?= $escape($sectionLabels[$selected]) ?> matching the report period and filters</caption>
            <thead class="bg-slate-50 dark:bg-slate-950/60"><tr>
              <th scope="col" class="whitespace-nowrap p-3">Date recorded</th>
              <?php foreach ($columns[$selected] as $label): ?><th scope="col" class="p-3"><?= $escape($label) ?></th><?php endforeach; ?>
            </tr></thead>
            <tbody class="divide-y divide-slate-100 dark:divide-slate-800">
              <?php foreach ($register['rows'] as $row): ?>
                <tr>
                  <td class="whitespace-nowrap p-3"><?= $escape($localTime($row['occurred_at'])) ?></td>
                  <?php foreach ($columns[$selected] as $field => $label): ?>
                    <?php
                    $value = $row[$field];
                    if (str_ends_with($field, '_seconds')) {
                        $value = $duration($value);
                    } elseif ($value !== null && (in_array($field, ['status', 'risk', 'detail'], true)
                        || ($selected === 'warnings' && $field === 'type'))) {
                        $value = $codeLabel($value);
                    }
                    ?>
                    <td class="p-3"><?= $escape($value ?? '—') ?></td>
                  <?php endforeach; ?>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
        <nav class="flex flex-wrap items-center gap-3 text-xs text-slate-700 dark:text-slate-300" aria-label="Record pagination">
          <span><?= $escape($number($register['total'])) ?> records · Page <?= $register['page'] ?> of <?= $register['pages'] ?></span>
          <?php if ($register['page'] > 1): ?><a class="underline" href="<?= $reportLink($selected, $register['page'] - 1) ?>">Previous</a><?php endif; ?>
          <?php if ($register['page'] < $register['pages']): ?><a class="underline" href="<?= $reportLink($selected, $register['page'] + 1) ?>">Next</a><?php endif; ?>
        </nav>
      <?php endif; ?>
    </section>
  <?php endif; ?>
</div>
</main>
<?php include __DIR__ . '/../../includes/footer.php'; ?>
