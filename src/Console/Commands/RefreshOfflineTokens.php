<?php

namespace Msdev2\Shopify\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Msdev2\Shopify\Models\Shop;
use Msdev2\Shopify\Services\OfflineTokenService;

class RefreshOfflineTokens extends Command
{
    protected $signature = 'msdev2:refresh-offline-tokens';

    protected $description = 'Renew Shopify offline tokens before their refresh tokens expire';

    public function handle(): int
    {
        if (!OfflineTokenService::shopsSupportsRefreshColumns()) {
            $this->error('Missing refresh token columns. Run the package migrations first.');
            return self::FAILURE;
        }

        $failed = 0;
        $query = Shop::query()
            ->where(function ($query) {
                $query->whereNull('is_uninstalled')->orWhere('is_uninstalled', 0);
            })
            ->whereNotNull('refresh_token')
            ->where('refresh_token', '!=', '')
            ->where(function ($query) {
                $query->whereNull('refresh_token_expires_at')
                    ->orWhere('refresh_token_expires_at', '<=', Carbon::now()->addDays(7));
            });

        if (OfflineTokenService::shopsSupportsReauthColumn()) {
            $query->whereNull('reauth_required_at');
        }

        $query->chunkById(100, function ($shops) use (&$failed) {
                foreach ($shops as $shop) {
                    try {
                        OfflineTokenService::requireValidAccessToken($shop, true);
                    } catch (\Throwable $e) {
                        $failed++;
                        $this->error("Token renewal failed for {$shop->shop}: {$e->getMessage()}");
                    }
                }
            });

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
