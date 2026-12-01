<?php

use App\Services\DrrmOperationalReportExport;
use App\Services\DrrmOperationalReportPresentation;

if (!isset($sections, $metadata, $filters, $escape)) {
    http_response_code(404);
    exit;
}

$display = static function (mixed $value, string $label): string {
    if ($value instanceof DateTimeImmutable) {
        return $value->format($label === 'Generated At' ? 'Y-m-d H:i:s' : 'Y-m-d');
    }
    return (string) $value;
};
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <title>CIVENTRAL DRRM Operational Report</title>
  <style>
    @page { margin: 28pt 32pt 31pt; }
    body { color: #182f3a; font: 9pt "DejaVu Sans", sans-serif; margin: 0; }
    .brand { color: #176672; font-size: 12pt; font-weight: bold; letter-spacing: 1.5pt; margin: 0 0 3pt; }
    .office { font-size: 10pt; margin: 0 0 5pt; }
    h1 { color: #173d47; font-size: 25pt; margin: 0 0 10pt; }
    h2 { background: #173d47; color: #fff; font-size: 10.5pt; margin: 0; padding: 5pt 6pt; }
    h3 { color: #173d47; font-size: 11pt; margin: 0 0 4pt; }
    table { border-collapse: collapse; table-layout: fixed; width: 100%; }
    .layout > tbody > tr > td { padding: 0 6pt 7pt 0; vertical-align: top; }
    .layout > tbody > tr > td + td { padding: 0 0 7pt 6pt; }
    .values th, .values td { border-bottom: 0.5pt solid #d7e2e5; overflow-wrap: break-word; padding: 2pt 5pt; text-align: left; }
    .values th { color: #334b56; font-weight: normal; }
    .meta th { width: 45%; }
    .summary > tbody > tr > td { padding: 0 4pt; width: 25%; }
    .summary > tbody > tr > td:first-child { padding-left: 0; }
    .summary > tbody > tr > td:last-child { padding-right: 0; }
    .summary h2 { height: 32pt; line-height: 12pt; }
    .metric td { text-align: right; width: 26%; }
  </style>
</head>
<body>
  <div class="brand">CIVENTRAL</div>
  <div class="office">Disaster Risk Reduction &amp; Management</div>
  <h1>Operational Report</h1>
  <table class="layout"><tbody><tr>
    <?php foreach (['Report Details' => $metadata, 'Applied Filters' => $filters] as $heading => $entries): ?>
      <td>
        <h3><?= $escape($heading) ?></h3>
        <table class="values meta"><tbody>
          <?php foreach ($entries as $label => $value): ?>
            <tr><th scope="row"><?= $escape($label) ?></th><td><?= $escape($display($value, $label)) ?></td></tr>
          <?php endforeach; ?>
        </tbody></table>
      </td>
    <?php endforeach; ?>
  </tr></tbody></table>
  <table class="layout summary"><tbody><tr>
    <?php foreach (DrrmOperationalReportExport::SECTIONS as $key => $layout): ?>
      <td>
        <h2><?= $escape($layout['summary']) ?></h2>
        <table class="values metric"><tbody>
          <?php foreach ($sections[$key]['metrics'] as $metric => $value): ?>
            <tr>
              <th scope="row"><?= $escape(DrrmOperationalReportExport::metricLabel($key, $metric)) ?></th>
              <td><?= $escape($value === null ? 'Not recorded' : DrrmOperationalReportPresentation::number($value)) ?></td>
            </tr>
          <?php endforeach; ?>
        </tbody></table>
      </td>
    <?php endforeach; ?>
  </tr></tbody></table>
</body>
</html>
