<?php

declare(strict_types=1);

namespace App\Services;

require_once __DIR__ . '/DrrmIncidentAuthorizationService.php';
require_once __DIR__ . '/DrrmReliefGoodsAuthorizationService.php';
require_once __DIR__ . '/DrrmEarlyWarningAuthorizationService.php';
require_once __DIR__ . '/DrrmBarangayCoordinationAuthorizationService.php';

final class DrrmOperationalReportAccess
{
    /** A citywide report must respect every source module's read scope. */
    public static function canView(): bool
    {
        return DrrmIncidentAuthorizationService::fromTrustedSession()->canView()
            && DrrmReliefGoodsAuthorizationService::fromTrustedSession()->canView()
            && DrrmEarlyWarningAuthorizationService::fromTrustedSession()->canView()
            && DrrmBarangayCoordinationAuthorizationService::fromTrustedSession()->canView()
            && DrrmBarangayCoordinationAuthorizationService::hasCitywideScope();
    }
}
