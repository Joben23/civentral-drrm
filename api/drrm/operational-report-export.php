<?php

declare(strict_types=1);

use App\Config\SupabaseConfig;
use App\Middleware\AdminSessionGuard;
use App\Services\DrrmOperationalReportAccess;
use App\Services\DrrmOperationalReportCriteria;
use App\Services\DrrmOperationalReportExport;
use App\Services\DrrmOperationalReportInputException;
use App\Services\DrrmOperationalReportService;
use App\Services\SupabaseRestClient;

ini_set('display_errors', '0');
require_once __DIR__ . '/_bootstrap.php';
require_once __DIR__ . '/../../src/Services/DrrmOperationalReportAccess.php';
require_once __DIR__ . '/../../src/Services/DrrmOperationalReportExport.php';

drrmApiSendHeaders();
$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
if ($method === 'OPTIONS') {
    http_response_code(204);
    exit;
}
if ($method !== 'GET') {
    drrmApiRespond(false, null, 'Method not allowed.', 405);
}
(new AdminSessionGuard())->requireApi();
if (!DrrmOperationalReportAccess::canView()) {
    drrmApiRespond(false, null, 'Access denied.', 403);
}

$name = [];
foreach (['first_name', 'last_name'] as $field) {
    $part = $_SESSION[$field] ?? null;
    if (is_string($part) && trim($part) !== '') {
        $name[] = trim($part);
    }
}
$generatedBy = $name === [] ? 'CIVENTRAL employee' : mb_substr(implode(' ', $name), 0, 160);
session_write_close();

$output = null;
try {
    $query = $_GET;
    $format = $query['format'] ?? null;
    unset($query['format']);
    if (!is_string($format) || !isset(DrrmOperationalReportExport::FORMATS[$format])) {
        throw new DrrmOperationalReportInputException('Choose PDF or Excel as the export format.');
    }
    $criteria = DrrmOperationalReportCriteria::fromQuery($query);
    require_once __DIR__ . '/../../vendor/runtime/autoload.php';
    $service = new DrrmOperationalReportService(new SupabaseRestClient(SupabaseConfig::fromEnvironment(__DIR__ . '/../../.env')));
    $report = $service->generateForExport($criteria);
    $output = tmpfile();
    if ($output === false) {
        throw new RuntimeException('Unable to create the export stream.');
    }
    (new DrrmOperationalReportExport())->write($format, $report, $generatedBy, $output);
    $size = fstat($output)['size'] ?? 0;
    if ($size < 1 || !rewind($output)) {
        throw new RuntimeException('Unable to read the export stream.');
    }
} catch (DrrmOperationalReportInputException $exception) {
    if (is_resource($output)) {
        fclose($output);
    }
    drrmApiRespond(false, null, $exception->getMessage(), 422);
} catch (Throwable) {
    if (is_resource($output)) {
        fclose($output);
    }
    drrmApiRespond(false, null, 'The operational report could not be exported. Try again.', 502);
}

header('Content-Type: ' . DrrmOperationalReportExport::FORMATS[$format]);
header('Content-Disposition: attachment; filename="' . DrrmOperationalReportExport::filename($criteria, $format) . '"');
header('Content-Length: ' . $size);
fpassthru($output);
fclose($output);
