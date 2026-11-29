<?php

namespace Msdev2\Shopify\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Msdev2\Shopify\Models\Session as ModelsSession;
use Msdev2\Shopify\Models\Shop;

class OfflineTokenService
{
    /**
     * Buffer seconds before access_token expiry when proactive refresh triggers.
     */
    public const REFRESH_BUFFER_SECONDS = 300;

    protected static ?bool $shopsHasRefreshCols = null;
    protected static ?bool $sessionsHasRefreshCols = null;

    /**
     * Exchange an OAuth authorization code for an expiring offline access token + refresh token.
     */
    public static function exchangeAuthorizationCode(string $shopDomain, string $code): array
    {
        $url = "https://{$shopDomain}/admin/oauth/access_token";

        $response = Http::withOptions(['verify' => false])
            ->asForm()
            ->acceptJson()
            ->post($url, [
                'client_id' => config('msdev2.shopify_api_key'),
                'client_secret' => config('msdev2.shopify_api_secret'),
                'code' => $code,
                'expiring' => 1,
            ]);

        if (config('msdev2.debug')) {
            Log::info('Access token response', [
                'shop' => $shopDomain,
                'status' => $response->status(),
                'has_refresh_token' => !empty($response->json('refresh_token')),
                'expires_in' => $response->json('expires_in'),
            ]);
        }

        return [
            'ok' => $response->successful(),
            'status' => $response->status(),
            'data' => $response->json() ?? [],
            'body' => $response->body(),
        ];
    }

    /**
     * Persist OAuth / refresh / token-exchange payload onto Shop (and offline Session if present).
     */
    public static function persistTokenData(Shop $shop, array $payload): Shop
    {
        $now = Carbon::now();

        if (!empty($payload['access_token'])) {
            $shop->access_token = $payload['access_token'];
        }
        if (!empty($payload['scope'])) {
            $shop->scope = $payload['scope'];
        }

        $expiresAt = !empty($payload['expires_in'])
            ? $now->copy()->addSeconds((int) $payload['expires_in'])
            : null;
        $shop->expires_at = $expiresAt;

        if (self::shopsSupportsRefreshColumns()) {
            if (!empty($payload['refresh_token'])) {
                $shop->refresh_token = $payload['refresh_token'];
            }
            if (!empty($payload['refresh_token_expires_in'])) {
                $shop->refresh_token_expires_at = $now->copy()->addSeconds((int) $payload['refresh_token_expires_in']);
            }
        }

        $shop->is_uninstalled = 0;
        $shop->save();

        // Keep matching offline session row in sync if it exists
        try {
            $sessionUpdates = [
                'access_token' => $shop->access_token,
                'expires_at' => $expiresAt,
            ];
            if (!empty($shop->scope)) {
                $sessionUpdates['scope'] = $shop->scope;
            }
            if (self::sessionsSupportsRefreshColumns() && self::shopsSupportsRefreshColumns()) {
                $sessionUpdates['refresh_token'] = $shop->refresh_token;
                $sessionUpdates['refresh_token_expires_at'] = $shop->refresh_token_expires_at;
            }
            ModelsSession::where('shop', $shop->shop)
                ->where('is_online', 0)
                ->update($sessionUpdates);
        } catch (\Throwable $e) {
            Log::warning('OfflineTokenService: failed syncing session row', [
                'shop' => $shop->shop,
                'error' => $e->getMessage(),
            ]);
        }

        return $shop;
    }

    /**
     * Return a valid access token for the shop, refreshing proactively via refresh_token when near expiry.
     */
    public static function getValidAccessToken(?Shop $shop, bool $forceRefresh = false): ?string
    {
        if (!$shop || empty($shop->access_token)) {
            return null;
        }

        if (!self::shopsSupportsRefreshColumns() || empty($shop->refresh_token)) {
            return $shop->access_token;
        }

        // If access token is still valid beyond buffer and not forced, reuse it
        if (!$forceRefresh && $shop->expires_at) {
            $expiresAt = Carbon::parse($shop->expires_at);
            if ($expiresAt->gt(Carbon::now()->addSeconds(self::REFRESH_BUFFER_SECONDS))) {
                return $shop->access_token;
            }
        }

        // Do not attempt refresh if refresh_token itself is already expired
        if ($shop->refresh_token_expires_at && Carbon::parse($shop->refresh_token_expires_at)->isPast()) {
            Log::warning('OfflineTokenService: refresh token expired; merchant re-auth required', [
                'shop' => $shop->shop,
                'refresh_token_expires_at' => $shop->refresh_token_expires_at,
            ]);
            return $shop->access_token;
        }

        $lockKey = "msdev2_refresh_token_{$shop->id}";
        $lock = Cache::lock($lockKey, 15);

        $runRefresh = function () use ($shop, $forceRefresh): ?string {
            $shop->refresh();

            // Another concurrent worker may have already rotated & refreshed the token
            if (!$forceRefresh && $shop->expires_at) {
                $expiresAt = Carbon::parse($shop->expires_at);
                if ($expiresAt->gt(Carbon::now()->addSeconds(self::REFRESH_BUFFER_SECONDS))) {
                    return $shop->access_token;
                }
            }

            if (empty($shop->refresh_token)) {
                return $shop->access_token;
            }

            try {
                $url = "https://{$shop->shop}/admin/oauth/access_token";
                $response = Http::withOptions(['verify' => false])
                    ->asForm()
                    ->acceptJson()
                    ->timeout(15)
                    ->post($url, [
                        'client_id' => config('msdev2.shopify_api_key'),
                        'client_secret' => config('msdev2.shopify_api_secret'),
                        'grant_type' => 'refresh_token',
                        'refresh_token' => $shop->refresh_token,
                    ]);

                $data = $response->json() ?? [];
                if ($response->successful() && !empty($data['access_token'])) {
                    self::persistTokenData($shop, $data);
                    return $shop->access_token;
                }

                Log::error('OfflineTokenService: failed refreshing access token', [
                    'shop' => $shop->shop,
                    'status' => $response->status(),
                    'error' => $data['error'] ?? $response->body(),
                ]);
            } catch (\Throwable $e) {
                Log::error('OfflineTokenService: exception while refreshing access token', [
                    'shop' => $shop->shop,
                    'error' => $e->getMessage(),
                ]);
            }

            return $shop->access_token;
        };

        try {
            return $lock->block(10, $runRefresh);
        } catch (\Throwable $e) {
            return $runRefresh();
        }
    }

    /**
     * One-time token exchange converting an existing non-expiring offline token into an expiring + refresh token pair.
     */
    public static function migrateNonExpiringToken(Shop $shop): array
    {
        if (empty($shop->access_token)) {
            return ['success' => false, 'message' => 'Missing existing access_token'];
        }

        if (self::shopsSupportsRefreshColumns() && !empty($shop->refresh_token)) {
            return ['success' => true, 'already_migrated' => true, 'message' => 'Already using expiring token'];
        }

        $url = "https://{$shop->shop}/admin/oauth/access_token";
        $response = Http::withOptions(['verify' => false])
            ->asForm()
            ->acceptJson()
            ->timeout(20)
            ->post($url, [
                'grant_type' => 'urn:ietf:params:oauth:grant-type:token-exchange',
                'client_id' => config('msdev2.shopify_api_key'),
                'client_secret' => config('msdev2.shopify_api_secret'),
                'subject_token' => $shop->access_token,
                'subject_token_type' => 'urn:shopify:params:oauth:token-type:offline-access-token',
                'requested_token_type' => 'urn:shopify:params:oauth:token-type:offline-access-token',
                'expiring' => 1,
            ]);

        $data = $response->json() ?? [];
        if ($response->successful() && !empty($data['access_token'])) {
            self::persistTokenData($shop, $data);
            return [
                'success' => true,
                'already_migrated' => false,
                'expires_at' => $shop->expires_at?->toIso8601String(),
                'has_refresh_token' => !empty($data['refresh_token']),
            ];
        }

        return [
            'success' => false,
            'status' => $response->status(),
            'message' => $data['error_description'] ?? $data['error'] ?? $response->body(),
        ];
    }

    public static function shopsSupportsRefreshColumns(): bool
    {
        if (self::$shopsHasRefreshCols !== null) {
            return self::$shopsHasRefreshCols;
        }
        try {
            self::$shopsHasRefreshCols = Schema::hasColumn('shops', 'refresh_token')
                && Schema::hasColumn('shops', 'refresh_token_expires_at');
        } catch (\Throwable $e) {
            self::$shopsHasRefreshCols = false;
        }
        return self::$shopsHasRefreshCols;
    }

    public static function sessionsSupportsRefreshColumns(): bool
    {
        if (self::$sessionsHasRefreshCols !== null) {
            return self::$sessionsHasRefreshCols;
        }
        try {
            self::$sessionsHasRefreshCols = Schema::hasColumn('sessions', 'refresh_token')
                && Schema::hasColumn('sessions', 'refresh_token_expires_at');
        } catch (\Throwable $e) {
            self::$sessionsHasRefreshCols = false;
        }
        return self::$sessionsHasRefreshCols;
    }

    /**
     * Reset cached schema checks (useful in tests after migrations).
     */
    public static function resetSchemaCache(): void
    {
        self::$shopsHasRefreshCols = null;
        self::$sessionsHasRefreshCols = null;
    }
}
