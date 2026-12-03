<?php

namespace Msdev2\Shopify\Console\Commands;

use Illuminate\Console\Command;
use Msdev2\Shopify\Models\Shop;
use Msdev2\Shopify\Services\OfflineTokenService;

class MigrateExpiringTokens extends Command
{
    protected $signature = 'msdev2:migrate-expiring-tokens
                            {--shop= : Migrate a single shop domain}
                            {--dry-run : Preview shops that need migration without calling Shopify}';

    protected $description = 'Migrate existing non-expiring Shopify offline tokens to expiring offline access tokens + refresh tokens';

    public function handle(): int
    {
        if (!OfflineTokenService::shopsSupportsRefreshColumns()) {
            $this->error('Missing refresh_token columns on shops table. Run `php artisan migrate` first.');
            return self::FAILURE;
        }

        $query = Shop::query()
            ->where(function ($q) {
                $q->whereNull('is_uninstalled')->orWhere('is_uninstalled', 0);
            })
            ->whereNotNull('access_token')
            ->where('access_token', '!=', '')
            ->where(function ($q) {
                $q->whereNull('refresh_token')->orWhere('refresh_token', '');
            });

        if ($shopDomain = $this->option('shop')) {
            $query->where('shop', $shopDomain);
        }

        $shops = $query->get();

        if ($shops->isEmpty()) {
            $this->info('No shops found with non-expiring offline tokens.');
            return self::SUCCESS;
        }

        $this->info("Found {$shops->count()} shop(s) with non-expiring offline tokens.");

        if ($this->option('dry-run')) {
            foreach ($shops as $shop) {
                $this->line(" - [DRY RUN] Would migrate {$shop->shop} (id: {$shop->id})");
            }
            return self::SUCCESS;
        }

        $ok = 0;
        $failed = 0;

        foreach ($shops as $shop) {
            try {
                $res = OfflineTokenService::migrateNonExpiringToken($shop);
            } catch (\Throwable $e) {
                $failed++;
                $this->warn("Failed {$shop->shop}: " . $e->getMessage());
                continue;
            }
            if (!empty($res['success'])) {
                $ok++;
                $this->info("Migrated {$shop->shop} (expires_at: " . ($res['expires_at'] ?? 'n/a') . ')');
            } else {
                $failed++;
                $this->warn("Failed {$shop->shop}: " . ($res['message'] ?? 'Unknown error'));
            }
        }

        $this->info("Migration complete: {$ok} succeeded, {$failed} failed.");
        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
