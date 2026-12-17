<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Request;
use App\Core\TenantContext;
use App\Services\OrphanListings;
use App\Services\OrphanScan;

/**
 * GEÇİCİ (2026-12-17): sunucuda komut satırı yokken sahipsiz ilan taramasını panelden SAYIM olarak
 * çalıştırır. Hiçbir şey kaydetmez ve göndermez; kayıt (--apply) yalnız cron/orphan_listings.php ile.
 * Tarama bitince route ve bu dosya kaldırılacak.
 */
final class OrphanScanController extends BaseController
{
    public function count(Request $request): void
    {
        @set_time_limit(300);
        $storeId = $this->container->get(TenantContext::class)->currentStoreId();
        $report = $this->container->get(OrphanScan::class)->run($storeId, OrphanListings::SUPPORTED, false);
        foreach ($report['marketplaces'] as &$m) unset($m['all']);
        unset($m);
        $this->json($report);
    }
}
