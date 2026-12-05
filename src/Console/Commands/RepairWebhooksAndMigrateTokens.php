<?php

namespace Msdev2\Shopify\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;
use Msdev2\Shopify\Models\Shop;
use Msdev2\Shopify\Services\OfflineTokenService;
use Msdev2\Shopify\Services\WebhookRegistrar;
use Msdev2\Shopify\Services\WebhookRepairService;

class RepairWebhooksAndMigrateTokens extends Command
{
    protected $signature = 'msdev2:repair-webhooks-and-migrate-tokens
        {--shop= : Process one myshopify.com domain}
        {--dry-run : Preview changes without updating subscriptions or migrating tokens}
        {--after-id=0 : Resume after this shop ID}
        {--limit=0 : Maximum shops to process; 0 means no limit}
        {--batch-size=100 : Number of shops loaded at once (1-1000)}';

    protected $description = 'Repair framework webhook URLs and migrate offline tokens for installed, accessible shops';

    public function handle(WebhookRepairService $webhooks): int
    {
        $after = $this->option('after-id');
        $limit = $this->option('limit');
        $batch = $this->option('batch-size');
        if (!ctype_digit((string) $after) || !ctype_digit((string) $limit) || !ctype_digit((string) $batch)
            || (int) $batch < 1 || (int) $batch > 1000) {
            $this->error('after-id and limit must be non-negative integers; batch-size must be between 1 and 1000.');
            return self::FAILURE;
        }
        if (!OfflineTokenService::shopsSupportsRefreshColumns()
            || !Schema::hasTable('sessions')
            || !Schema::hasColumns('sessions', ['session_id', 'shop', 'is_online', 'access_token', 'expires_at'])) {
            $this->error('Missing Shopify token or session columns; run the package migrations first.');
            return self::FAILURE;
        }

        WebhookRegistrar::callbackUrl();
        if ((int) ini_get('max_execution_time') > 0 && !set_time_limit(0)) {
            $this->error('Could not remove the PHP execution time limit. Run this command from the CLI.');
            return self::FAILURE;
        }

        $query = Shop::query()
            ->where('id', '>', (int) $after)
            ->where(function ($query) {
                $query->whereNull('is_uninstalled')->orWhere('is_uninstalled', 0);
            });
        if ($shop = $this->option('shop')) {
            $query->where('shop', $shop);
        }
        $processed = 0;
        $failed = 0;
        $repairs = 0;
        $migrated = 0;
        $query->chunkById((int) $batch, function ($shops) use ($webhooks, $limit, &$processed, &$failed, &$repairs, &$migrated) {
            foreach ($shops as $shop) {
                $processed++;
                try {
                    $count = $webhooks->repair($shop, (bool) $this->option('dry-run'));
                    $repairs += $count;
                    if ($this->option('dry-run')) {
                        $tokenStatus = $shop->refresh_token ? 'already migrated' : ($shop->expires_at ? 'requires reauthorization' : 'migration candidate');
                    } else {
                        $result = OfflineTokenService::migrateNonExpiringToken($shop);
                        if (!$result['success']) {
                            throw new \RuntimeException('Token migration failed: ' . ($result['error'] ?? $result['message'] ?? 'unknown error')
                                . (isset($result['status']) ? ' (HTTP ' . $result['status'] . ')' : ''));
                        }
                        $tokenStatus = !empty($result['already_migrated']) ? 'already migrated' : 'migrated';
                        if (empty($result['already_migrated'])) {
                            $migrated++;
                        }
                    }
                    $this->line("Shop {$shop->id} {$shop->shop}: webhook repairs=$count, token=$tokenStatus");
                } catch (\Throwable $e) {
                    $failed++;
                    $this->error("Shop {$shop->id} {$shop->shop}: {$e->getMessage()}");
                }
                $this->line("Completed shop ID {$shop->id}");
                if ((int) $limit > 0 && $processed >= (int) $limit) {
                    return false;
                }
            }
        });

        $this->info("Processed $processed shops; webhook repairs=$repairs, tokens migrated=$migrated, failed=$failed.");
        if ($processed === 0 && $this->option('shop')) {
            $this->error('No installed shop matched the supplied domain.');
            return self::FAILURE;
        }
        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
