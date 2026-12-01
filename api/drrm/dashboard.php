<?php

declare(strict_types=1);

use App\Config\SupabaseConfig;
use App\Middleware\AdminSessionGuard;
use App\Services\DrrmOperationalReportAccess;
use App\Services\DrrmOperationalReportService;
use App\Services\SupabaseRestClient;

require_once __DIR__ . '/_bootstrap.php';
require_once __DIR__ . '/../../src/Services/DrrmOperationalReportAccess.php';
require_once __DIR__ . '/../../src/Services/DrrmOperationalReportService.php';

ini_set('display_errors', '0');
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
session_write_close();

if ($_GET !== []) {
    drrmApiRespond(false, null, 'Invalid dashboard query parameters.', 400);
}

try {
    $service = new DrrmOperationalReportService(new SupabaseRestClient(SupabaseConfig::fromEnvironment(__DIR__ . '/../../.env')));
    drrmApiRespond(true, $service->generateDashboard());
} catch (Throwable) {
    drrmApiRespond(false, null, 'The DRRM dashboard could not be loaded.', 502);
}
