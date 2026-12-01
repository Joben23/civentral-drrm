<?php
require_once __DIR__ . '/../src/bootstrap.php';
header('Cache-Control: no-store');
include __DIR__ . '/../includes/header.php';
include __DIR__ . '/../includes/sidebar.php';
?>

<main class="flex-1 min-w-0 w-full p-4 sm:p-6 md:p-8 overflow-y-auto">
  <?php include __DIR__ . '/../includes/dashboard/drrm-overview.php'; ?>
</main>

<?php if ($canViewDrrmAnalytics): ?>
  <script defer src="https://cdnjs.cloudflare.com/ajax/libs/Chart.js/4.5.1/chart.umd.min.js"></script>
  <script defer src="../assets/js/dashboard-analytics.js?v=<?= filemtime(__DIR__ . '/../assets/js/dashboard-analytics.js') ?>"></script>
<?php endif; ?>
<?php include __DIR__ . '/../includes/footer.php'; ?>
