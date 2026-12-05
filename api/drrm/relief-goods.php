<?php

declare(strict_types=1);

use App\Config\SupabaseConfig;
use App\Middleware\AdminSessionGuard;
use App\Services\AuthService;
use App\Services\AdminSessionManager;
use App\Services\DrrmReliefGoodsAuthorizationService;
use App\Services\DrrmReliefGoodsAuthorizationException;
use App\Services\DrrmReliefGoodsCsrfException;
use App\Services\DrrmReliefGoodsCsrfService;
use App\Services\DrrmReliefGoodsService;
use App\Services\DrrmReliefGoodsValidationException;
use App\Services\SupabaseRestClient;

require_once __DIR__ . '/../../config/supabase.php';
require_once __DIR__ . '/../../src/Services/AdminSessionManager.php';
require_once __DIR__ . '/../../src/Middleware/AdminSessionGuard.php';
require_once __DIR__ . '/../../src/Services/AuthService.php';
require_once __DIR__ . '/../../src/Services/DrrmDataStoreInterface.php';
require_once __DIR__ . '/../../src/Services/SupabaseRestClient.php';
require_once __DIR__ . '/../../src/Services/DrrmReliefGoodsAuthorizationService.php';
require_once __DIR__ . '/../../src/Services/DrrmReliefGoodsCsrfService.php';
require_once __DIR__ . '/../../src/Services/DrrmReliefGoodsService.php';

ini_set('display_errors', '0');
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

function reliefResponse(bool $success, mixed $data = null, string $message = '', int $status = 200): never
{
    http_response_code($status);
    echo json_encode($success ? ['success' => true, 'data' => $data ?? []] : ['success' => false, 'message' => $message], JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

AdminSessionManager::start();
(new AdminSessionGuard())->requireApi();
$auth = new AuthService();
$authorization = DrrmReliefGoodsAuthorizationService::fromTrustedSession();
$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
try {
    if ($method === 'GET') $authorization->requireAction(DrrmReliefGoodsAuthorizationService::ACTION_VIEW);
    elseif ($method === 'POST') {
        $authorization->requireAction(DrrmReliefGoodsAuthorizationService::ACTION_CREATE);
        try { (new DrrmReliefGoodsCsrfService())->requireValidHeader(); } catch (DrrmReliefGoodsCsrfException) { reliefResponse(false, null, 'Security token expired. Refresh and try again.', 403); }
    } else reliefResponse(false, null, 'Method not allowed.', 405);

    $service = new DrrmReliefGoodsService(new SupabaseRestClient(SupabaseConfig::fromEnvironment(__DIR__ . '/../../.env')));
    if ($method === 'GET') {
        if (($_GET['view'] ?? null) === 'history') {
            $filters = $_GET;
            unset($filters['view']);
            reliefResponse(true, $service->history($filters));
        }
        $inventory = $service->inventory();
        $distributions = $service->distributions();
        $beneficiaries = $service->beneficiaries();
        reliefResponse(true, [
            'summary' => $service->summary($inventory, $distributions),
            'beneficiary_summary' => $service->beneficiarySummary($beneficiaries),
            'inventory' => $inventory,
            'distributions' => $distributions,
            'beneficiaries' => $beneficiaries,
            'destinations' => $service->destinations(),
            'beneficiary_destinations' => $service->beneficiaryDestinations(),
            'history_items' => $service->historyItems(),
            'capabilities' => $authorization->capabilities(),
            'release_request_token' => $authorization->canCreate() ? bin2hex(random_bytes(24)) : null,
        ]);
    }
    $payload = json_decode((string) file_get_contents('php://input'), true);
    if (!is_array($payload) || !isset($payload['action'])) reliefResponse(false, null, 'Invalid request.', 400);
    $actor = $auth->currentUserId();
    if ((!is_string($actor) && !is_int($actor)) || trim((string) $actor) === '') {
        reliefResponse(false, null, 'Authentication required.', 401);
    }
    $actor = (string) $actor;
    $details = is_array($_SESSION['current_user_details'] ?? null) ? $_SESSION['current_user_details'] : [];
    $actorName = trim(implode(' ', array_filter([
        $details['first_name'] ?? null, $details['middle_name'] ?? null, $details['last_name'] ?? null,
    ], 'is_string')));
    if ($actorName === '' && is_string($details['full_name'] ?? null)) {
        $actorName = trim($details['full_name']);
    }
    $result = match ($payload['action']) {
        'create_item' => $service->createItem($payload),
        'register_beneficiary' => $service->registerBeneficiary($payload, $actor),
        'record_assistance' => $service->recordAssistance($payload, $actor),
        'receive' => $service->receive($payload, $actor),
        'release' => $service->release($payload, $actor, $actorName ?: null),
        'confirm_receipt' => $service->confirmReceipt($payload, $actor, $actorName ?: null),
        default => throw new DrrmReliefGoodsValidationException('Invalid request action.'),
    };
    reliefResponse(true, $result, '', 201);
} catch (DrrmReliefGoodsValidationException $exception) {
    reliefResponse(false, null, $exception->getMessage(), 422);
} catch (DrrmReliefGoodsAuthorizationException) {
    reliefResponse(false, null, 'Module 2 permission required.', 403);
} catch (Throwable) {
    reliefResponse(false, null, 'Request could not be completed.', 502);
}
