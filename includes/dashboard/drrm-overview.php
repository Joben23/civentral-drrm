<?php
use App\Services\DrrmBarangayCoordinationAuthorizationService;
use App\Services\DrrmEarlyWarningAuthorizationService;
use App\Services\DrrmIncidentAuthorizationService;
use App\Services\DrrmMapAuthorizationService;
use App\Services\DrrmOperationalReportAccess;
use App\Services\DrrmReliefGoodsAuthorizationService;

require_once __DIR__ . '/../../src/Services/DrrmMapAuthorizationService.php';

$canViewDrrmAnalytics = DrrmOperationalReportAccess::canView();
$moduleLinks = [
    ['Hazard & Evacuation Map', 'hazard-evacuation-map.php', 'map-location-dot', DrrmMapAuthorizationService::fromTrustedSession()->canView()],
    ['Incident Reporting & Response', 'incident-reporting-response.php', 'triangle-exclamation', DrrmIncidentAuthorizationService::fromTrustedSession()->canView()],
    ['Relief Goods Distribution', 'relief-goods-distribution.php', 'box-open', DrrmReliefGoodsAuthorizationService::fromTrustedSession()->canView()],
    ['Disaster Early Warning', 'disaster-early-warning.php', 'bell', DrrmEarlyWarningAuthorizationService::fromTrustedSession()->canView()],
    ['Barangay DRRM Coordination', 'barangay-drrm-coordination.php', 'people-group', DrrmBarangayCoordinationAuthorizationService::fromTrustedSession()->canView()],
];
$moduleLinks = array_filter($moduleLinks, static fn (array $module): bool => $module[3]);
$reportUrl = 'drrm/operational-reports.php?period=monthly';
$cards = [
    ['total_incidents', 'Total Incidents', 'clipboard-list', $reportUrl, 'Reported this month'],
    ['active_incidents', 'Active Incidents', 'triangle-exclamation', 'drrm/incident-reporting-response.php', 'Open among incidents reported this month'],
    ['resolved_and_closed', 'Resolved / Closed Incidents', 'circle-check', 'drrm/incident-reporting-response.php', null],
    ['average_response_time_seconds', 'Average First Response Time', 'stopwatch', $reportUrl, null],
    ['active_warnings', 'Active Warnings', 'bell', 'drrm/disaster-early-warning.php', 'In effect among warnings created this month'],
    ['relief_distributions', 'Relief Distributions', 'box-open', 'drrm/relief-goods-distribution.php', 'Released or received by distribution date this month'],
    ['open_requests', 'Open Assistance Requests', 'people-group', 'drrm/barangay-drrm-coordination.php', 'Open among requests filed this month'],
];
$charts = [
    ['by_day', 'Incidents by Day', 'Date', 'lg:col-span-2'],
    ['by_type', 'Incidents by Type', 'Incident type', ''],
    ['by_status', 'Incidents by Status', 'Current status', ''],
];
$dashboardEscape = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
?>
<section class="mx-auto w-full max-w-[1600px] space-y-6" aria-labelledby="drrmOverviewTitle">
  <header class="flex flex-wrap items-start justify-between gap-4 border-b border-slate-200/70 pb-5 dark:border-slate-800">
    <div>
      <h1 id="drrmOverviewTitle" class="text-xl font-black tracking-tight text-slate-900 dark:text-white sm:text-2xl">DRRM Dashboard Overview</h1>
      <p class="mt-1 text-sm text-slate-600 dark:text-slate-400">Caloocan City disaster response, warnings, relief, and barangay coordination.</p>
    </div>
    <?php if ($canViewDrrmAnalytics): ?>
      <a href="<?= $dashboardEscape($reportUrl) ?>" data-dashboard-report class="inline-flex items-center gap-2 rounded-xl bg-brand-dark px-4 py-2.5 text-xs font-bold text-white hover:bg-[#12566d]">
        <i class="fa-solid fa-chart-column" aria-hidden="true"></i> Operational Reports
      </a>
    <?php endif; ?>
  </header>

  <?php if ($canViewDrrmAnalytics): ?>
    <section id="drrmAnalytics" data-endpoint="../api/drrm/dashboard.php" class="space-y-4" aria-labelledby="drrmAnalyticsTitle">
      <div>
        <h2 id="drrmAnalyticsTitle" class="text-base font-black text-slate-800 dark:text-white">Operational Summary</h2>
        <p data-dashboard-period class="mt-1 text-sm font-semibold text-brand-dark dark:text-brand-medium">Current calendar month · Philippine time</p>
        <p data-dashboard-as-of class="mt-1 text-xs text-slate-600 dark:text-slate-400" hidden></p>
      </div>
      <p data-dashboard-loading role="status" class="text-sm text-slate-600 dark:text-slate-300"></p>
      <noscript><p class="text-sm text-slate-600 dark:text-slate-300">Enable JavaScript to load the dashboard, or open Operational Reports for this month’s metrics.</p></noscript>
      <div data-dashboard-error class="rounded-xl border border-rose-200 bg-rose-50 p-4 text-sm text-rose-800 dark:border-rose-900 dark:bg-rose-950/40 dark:text-rose-200" hidden>
        <p data-dashboard-error-message role="alert"></p>
        <button type="button" data-dashboard-retry class="mt-2 rounded-lg border border-current px-3 py-1 font-semibold">Try again</button>
      </div>

      <div data-dashboard-results class="space-y-6" hidden>
        <div class="grid grid-cols-1 gap-3 sm:grid-cols-2 xl:grid-cols-3 2xl:grid-cols-4">
          <?php foreach ($cards as [$key, $label, $icon, $url, $detail]): ?>
            <article class="rounded-2xl border border-slate-200/80 bg-white p-4 shadow-xs dark:border-slate-800 dark:bg-slate-900">
              <div class="flex items-start justify-between gap-3">
                <div>
                  <h3 class="text-xs font-bold text-slate-600 dark:text-slate-300">
                    <a href="<?= $dashboardEscape($url) ?>" <?= $url === $reportUrl ? 'data-dashboard-report' : '' ?> class="underline decoration-slate-300 underline-offset-4 hover:text-brand-dark dark:hover:text-brand-medium"><?= $dashboardEscape($label) ?></a>
                  </h3>
                  <p data-dashboard-value="<?= $dashboardEscape($key) ?>" class="mt-2 text-2xl font-black tabular-nums text-slate-900 dark:text-white"></p>
                </div>
                <span class="flex h-9 w-9 shrink-0 items-center justify-center rounded-xl bg-brand-light text-brand-dark dark:bg-slate-800 dark:text-brand-medium">
                  <i class="fa-solid fa-<?= $dashboardEscape($icon) ?>" aria-hidden="true"></i>
                </span>
              </div>
              <p<?= $detail === null ? ' data-dashboard-detail="' . $dashboardEscape($key) . '"' : '' ?> class="mt-2 text-xs text-slate-600 dark:text-slate-400"><?= $dashboardEscape($detail ?? '') ?></p>
            </article>
          <?php endforeach; ?>
        </div>

        <section aria-labelledby="drrmIncidentsTitle">
          <h2 id="drrmIncidentsTitle" class="mb-3 text-base font-black text-slate-800 dark:text-white">Incident Analytics</h2>
          <p data-dashboard-empty class="rounded-xl border border-slate-200 p-4 text-sm text-slate-600 dark:border-slate-700 dark:text-slate-300" hidden>No incidents were reported in this period.</p>
          <div data-dashboard-charts class="grid grid-cols-1 gap-4 lg:grid-cols-2" hidden>
            <?php foreach ($charts as [$key, $title, $columnLabel, $span]): ?>
              <figure data-dashboard-chart="<?= $dashboardEscape($key) ?>" class="min-w-0 rounded-2xl border border-slate-200/80 bg-white p-4 shadow-xs dark:border-slate-800 dark:bg-slate-900 <?= $dashboardEscape($span) ?>">
                <figcaption id="drrm-chart-<?= $dashboardEscape($key) ?>" class="mb-3 text-sm font-bold text-slate-800 dark:text-white"><?= $dashboardEscape($title) ?></figcaption>
                <div class="relative h-64" hidden>
                  <canvas role="img" aria-labelledby="drrm-chart-<?= $dashboardEscape($key) ?>"></canvas>
                </div>
                <details class="mt-3 text-xs text-slate-600 dark:text-slate-300">
                  <summary class="cursor-pointer font-semibold">View chart data</summary>
                  <table aria-labelledby="drrm-chart-<?= $dashboardEscape($key) ?>" class="mt-2 w-full text-left">
                    <thead><tr class="border-b border-slate-200 dark:border-slate-700"><th scope="col" class="py-1"><?= $dashboardEscape($columnLabel) ?></th><th scope="col" class="py-1 text-right">Incidents</th></tr></thead>
                    <tbody></tbody>
                  </table>
                </details>
              </figure>
            <?php endforeach; ?>
          </div>
        </section>
      </div>
    </section>
  <?php else: ?>
    <p class="rounded-xl border border-slate-200 bg-white p-4 text-sm text-slate-600 dark:border-slate-800 dark:bg-slate-900 dark:text-slate-300">Citywide operational metrics require DRRM reporting access.</p>
  <?php endif; ?>

  <?php if ($moduleLinks !== []): ?>
    <nav aria-labelledby="drrmModulesTitle" class="space-y-3">
      <h2 id="drrmModulesTitle" class="text-base font-black text-slate-800 dark:text-white">DRRM Modules</h2>
      <ul class="grid grid-cols-1 gap-3 sm:grid-cols-2 xl:grid-cols-3">
        <?php foreach ($moduleLinks as [$label, $url, $icon]): ?>
          <li>
            <a href="drrm/<?= $dashboardEscape($url) ?>" class="flex items-center gap-3 rounded-xl border border-slate-200/80 bg-white px-4 py-3 text-sm font-semibold text-slate-700 hover:border-brand-medium hover:text-brand-dark dark:border-slate-800 dark:bg-slate-900 dark:text-slate-200 dark:hover:text-brand-medium">
              <i class="fa-solid fa-<?= $dashboardEscape($icon) ?> w-5 text-center text-brand-dark dark:text-brand-medium" aria-hidden="true"></i>
              <?= $dashboardEscape($label) ?>
            </a>
          </li>
        <?php endforeach; ?>
      </ul>
    </nav>
  <?php endif; ?>
</section>
