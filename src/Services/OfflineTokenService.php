<?php

namespace Msdev2\Shopify\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Client\ConnectionException;
use Msdev2\Shopify\Models\Session as ModelsSession;
use Msdev2\Shopify\Models\Shop;
use Shopify\Auth\OAuth;
use Shopify\Clients\HttpResponse;
use Shopify\Utils as ShopifyUtils;

class OfflineTokenService
{
    /**
     * Buffer seconds before access_token expiry when proactive refresh triggers.
     */
    public const REFRESH_BUFFER_SECONDS = 300;

    public const NON_EXPIRING_FORBIDDEN_MESSAGE = 'Non-expiring access tokens are no longer accepted for the Admin API';

    protected static ?bool $shopsHasRefreshCols = null;
    protected static ?bool $sessionsHasRefreshCols = null;
    protected static ?bool $shopsHasReauthCol = null;
    protected static ?bool $sessionsHasReauthCol = null;

    /**
     * Exchange an OAuth authorization code for an expiring offline access token + refresh token.
     */
    public static function exchangeAuthorizationCode(string $shopDomain, string $code): array
    {
        self::requireRefreshColumns();
        $shopDomain = self::validateShopDomain($shopDomain);
        $url = "https://{$shopDomain}/admin/oauth/access_token";

        $response = Http::asForm()
            ->acceptJson()
            ->timeout(20)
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
     * Serialize authorization with refresh and migration for the same shop.
     */
    public static function exchangeAuthorizationCodeAndPersist(string $shopDomain, string $code): array
    {
        $shopDomain = self::validateShopDomain($shopDomain);
        self::requireRefreshColumns();

        return self::withShopLock($shopDomain, function () use ($shopDomain, $code) {
            $result = self::exchangeAuthorizationCode($shopDomain, $code);
            if ($result['ok']) {
                $shop = Shop::firstOrNew(['shop' => $shopDomain]);
                self::persistTokenData($shop, $result['data'], true);
                $result['shop'] = $shop;
            }
            return $result;
        });
    }

    /**
     * Persist OAuth / refresh / token-exchange payload onto Shop (and offline Session if present).
     */
    public static function persistTokenData(Shop $shop, array $payload, bool $markInstalled = false): Shop
    {
        self::requireRefreshColumns();
        foreach (['access_token', 'refresh_token'] as $field) {
            if (!isset($payload[$field]) || !is_string($payload[$field]) || $payload[$field] === '') {
                throw new OfflineTokenException('Shopify returned an incomplete offline token pair.', OfflineTokenException::RETRY);
            }
        }
        foreach (['expires_in', 'refresh_token_expires_in'] as $field) {
            if (!isset($payload[$field]) || !is_numeric($payload[$field]) || (int) $payload[$field] <= 0) {
                throw new OfflineTokenException('Shopify returned an incomplete offline token expiry.', OfflineTokenException::RETRY);
            }
        }
        $now = Carbon::now();
        $shop->access_token = $payload['access_token'];
        $shop->refresh_token = $payload['refresh_token'];
        if (!empty($payload['scope'])) {
            $shop->scope = $payload['scope'];
        }
        $shop->expires_at = $now->copy()->addSeconds((int) $payload['expires_in']);
        $shop->refresh_token_expires_at = $now->copy()->addSeconds((int) $payload['refresh_token_expires_in']);
        if ($markInstalled) {
            $shop->is_uninstalled = 0;
        }
        if (self::shopsSupportsReauthColumn()) {
            $shop->reauth_required_at = null;
        }
        $shop->getConnection()->transaction(function () use ($shop) {
            $shop->save();
            $sessionUpdates = [
                'access_token' => $shop->access_token,
                'expires_at' => $shop->expires_at,
                'is_online' => false,
            ];
            if (!empty($shop->scope)) {
                $sessionUpdates['scope'] = $shop->scope;
            }
            if (self::sessionsSupportsRefreshColumns()) {
                $sessionUpdates['refresh_token'] = $shop->refresh_token;
                $sessionUpdates['refresh_token_expires_at'] = $shop->refresh_token_expires_at;
            }
            if (self::sessionsSupportsReauthColumn()) {
                $sessionUpdates['reauth_required_at'] = null;
            }
            ModelsSession::on($shop->getConnectionName())->where('shop', $shop->shop)
                ->where(function ($query) use ($shop) {
                    $query->where('is_online', 0)->orWhere('session_id', OAuth::getOfflineSessionId($shop->shop));
                })
                ->update($sessionUpdates);
        });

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

        if (self::shopRequiresReauth($shop)) {
            throw new OfflineTokenException('Shopify authorization must be renewed.', OfflineTokenException::REAUTHORIZE);
        }

        if (!$shop->expires_at && (!self::shopsSupportsRefreshColumns() || empty($shop->refresh_token))) {
            return $shop->access_token;
        }
        self::requireRefreshColumns();
        if (!$forceRefresh && $shop->expires_at &&
            Carbon::parse($shop->expires_at)->gt(Carbon::now()->addSeconds(self::REFRESH_BUFFER_SECONDS))) {
            return $shop->access_token;
        }
        $previousToken = $shop->access_token;
        return self::withShopLock($shop->shop, function () use ($shop, $forceRefresh, $previousToken) {
            $shop->refresh();
            if (self::shopRequiresReauth($shop)) {
                throw new OfflineTokenException('Shopify authorization must be renewed.', OfflineTokenException::REAUTHORIZE);
            }
            if ((!$forceRefresh || $shop->access_token !== $previousToken) && $shop->expires_at &&
                Carbon::parse($shop->expires_at)->gt(Carbon::now()->addSeconds(self::REFRESH_BUFFER_SECONDS))) {
                return $shop->access_token;
            }
            if (empty($shop->refresh_token) || ($shop->refresh_token_expires_at &&
                Carbon::parse($shop->refresh_token_expires_at)->isPast())) {
                self::markRequiresReauthorization($shop);
                throw new OfflineTokenException('Shopify authorization must be renewed.', OfflineTokenException::REAUTHORIZE);
            }
            try {
                $domain = self::validateShopDomain($shop->shop);
                $url = "https://{$domain}/admin/oauth/access_token";
                $response = Http::asForm()
                    ->acceptJson()
                    ->timeout(20)
                    ->post($url, [
                        'client_id' => config('msdev2.shopify_api_key'),
                        'client_secret' => config('msdev2.shopify_api_secret'),
                        'grant_type' => 'refresh_token',
                        'refresh_token' => $shop->refresh_token,
                    ]);
                $data = $response->json() ?? [];
                if ($response->successful() && is_array($data)) {
                    self::persistTokenData($shop, $data);
                    return $shop->access_token;
                }
                Log::error('OfflineTokenService: failed refreshing access token', [
                    'shop' => $shop->shop,
                    'status' => $response->status(),
                    'error' => is_array($data) ? ($data['error'] ?? null) : null,
                ]);
                if ($response->status() === 401 && is_array($data) && ($data['error'] ?? null) === 'invalid_request') {
                    self::markRequiresReauthorization($shop);
                    throw new OfflineTokenException('Shopify authorization must be renewed.', OfflineTokenException::REAUTHORIZE);
                }
                throw new OfflineTokenException('Shopify token refresh failed; retry later.', OfflineTokenException::RETRY);
            } catch (ConnectionException $e) {
                throw new OfflineTokenException('Shopify token refresh could not connect; retry later.', OfflineTokenException::RETRY, $e);
            }
        });
    }

    public static function requireValidAccessToken(Shop $shop, bool $forceRefresh = false): string
    {
        $token = self::getValidAccessToken($shop, $forceRefresh);
        if (!$token) {
            throw new OfflineTokenException('Shopify authorization must be renewed.', OfflineTokenException::REAUTHORIZE);
        }
        return $token;
    }

    /**
     * One-time token exchange converting an existing non-expiring offline token into an expiring + refresh token pair.
     */
    public static function migrateNonExpiringToken(Shop $shop): array
    {
        self::requireRefreshColumns();
        return self::withShopLock($shop->shop, function () use ($shop) {
            $shop->refresh();
            if (empty($shop->access_token)) {
                return ['success' => false, 'message' => 'Missing existing access token'];
            }
            if (!empty($shop->refresh_token)) {
                return ['success' => true, 'already_migrated' => true, 'message' => 'Already using expiring token'];
            }
            if ($shop->expires_at) {
                return ['success' => false, 'message' => 'Token already expires but has no refresh token; reauthorization is required'];
            }
            $domain = self::validateShopDomain($shop->shop);
            $url = "https://{$domain}/admin/oauth/access_token";
            try {
                $response = Http::asForm()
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
            } catch (ConnectionException $e) {
                return [
                    'success' => false,
                    'error' => 'connection_error',
                    'retryable' => true,
                    'requires_reauth' => false,
                    'message' => 'Could not connect to Shopify; retry within 7 days using the existing stored token.',
                ];
            }

            $data = $response->json() ?? [];
            if ($response->successful() && is_array($data)) {
                self::persistTokenData($shop, $data);
                return [
                    'success' => true,
                    'already_migrated' => false,
                    'expires_at' => Carbon::parse($shop->expires_at)->toIso8601String(),
                    'has_refresh_token' => true,
                ];
            }

            $errorCode = is_array($data) ? ($data['error'] ?? null) : null;
            $message = is_array($data) ? ($data['error_description'] ?? $errorCode ?? 'Token exchange failed') : 'Token exchange failed';

            if ($errorCode === 'invalid_subject_token') {
                self::markRequiresReauthorization($shop);
                return [
                    'success' => false,
                    'status' => $response->status(),
                    'error' => 'invalid_subject_token',
                    'retryable' => false,
                    'requires_reauth' => true,
                    'message' => $message,
                ];
            }

            if ($errorCode === 'invalid_requested_token_type') {
                return [
                    'success' => false,
                    'status' => $response->status(),
                    'error' => 'invalid_requested_token_type',
                    'retryable' => false,
                    'requires_reauth' => false,
                    'message' => $message,
                ];
            }

            return [
                'success' => false,
                'status' => $response->status(),
                'error' => $errorCode ?: 'token_exchange_failed',
                'retryable' => $response->status() === 429 || $response->serverError(),
                'requires_reauth' => false,
                'message' => $message,
            ];
        });
    }

    /**
     * Determine whether a shop is marked for merchant re-authentication.
     */
    public static function shopRequiresReauth(?Shop $shop): bool
    {
        if (!$shop) {
            return false;
        }
        return self::shopsSupportsReauthColumn() && !empty($shop->reauth_required_at);
    }

    /**
     * Mark a shop and its offline sessions for merchant re-authentication on next app open.
     */
    public static function markRequiresReauthorization(?Shop $shop): void
    {
        if (!$shop) {
            return;
        }

        $now = Carbon::now();
        $shop->getConnection()->transaction(function () use ($shop, $now) {
            if (self::shopsSupportsReauthColumn()) {
                $shop->reauth_required_at = $now;
                $shop->save();
            }

            if (Schema::hasTable('sessions')) {
                $sessionUpdates = [
                    'expires_at' => $now->copy()->subSecond(),
                ];
                if (self::sessionsSupportsReauthColumn()) {
                    $sessionUpdates['reauth_required_at'] = $now;
                }
                ModelsSession::on($shop->getConnectionName())
                    ->where('shop', $shop->shop)
                    ->where(function ($query) use ($shop) {
                        $query->where('is_online', 0)->orWhere('session_id', OAuth::getOfflineSessionId($shop->shop));
                    })
                    ->update($sessionUpdates);
            }
        });
    }

    /**
     * Check whether an Admin API response indicates a rejected non-expiring offline token (403).
     * Distinguishes this from missing-scope 403 errors.
     */
    public static function isNonExpiringTokenForbidden(int $statusCode, mixed $body): bool
    {
        if ($statusCode !== 403) {
            return false;
        }

        if (is_string($body)) {
            $decoded = json_decode($body, true);
            if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
                $body = $decoded;
            } else {
                return stripos($body, self::NON_EXPIRING_FORBIDDEN_MESSAGE) !== false;
            }
        }

        if (!is_array($body) || !array_key_exists('errors', $body)) {
            return false;
        }

        $errors = $body['errors'];
        if (is_string($errors)) {
            return stripos($errors, self::NON_EXPIRING_FORBIDDEN_MESSAGE) !== false;
        }

        if (is_array($errors)) {
            foreach ($errors as $error) {
                if (is_string($error) && stripos($error, self::NON_EXPIRING_FORBIDDEN_MESSAGE) !== false) {
                    return true;
                }
                if (is_array($error) && isset($error['message']) && is_string($error['message']) &&
                    stripos($error['message'], self::NON_EXPIRING_FORBIDDEN_MESSAGE) !== false) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Throw OfflineTokenException::REAUTHORIZE if Shopify rejected a non-expiring token with 403.
     */
    public static function assertAuthorizedAdminResponse(HttpResponse $response, ?Shop $shop = null): void
    {
        $status = $response->getStatusCode();
        if (self::isNonExpiringTokenForbidden($status, $response->getDecodedBody())) {
            Log::warning('OfflineTokenService: Shopify rejected non-expiring offline token (403)', [
                'shop' => $shop?->shop,
            ]);
            self::markRequiresReauthorization($shop);
            throw new OfflineTokenException(
                self::NON_EXPIRING_FORBIDDEN_MESSAGE . '; reauthorization required.',
                OfflineTokenException::REAUTHORIZE
            );
        }
    }

    private static function requireRefreshColumns(): void
    {
        if (!self::shopsSupportsRefreshColumns()) {
            throw new OfflineTokenException('Missing Shopify refresh token columns; run the package migrations first.', OfflineTokenException::CONFIGURATION);
        }
        if (!Schema::hasTable('sessions') || !Schema::hasColumns('sessions', ['session_id', 'shop', 'is_online', 'access_token', 'expires_at'])) {
            throw new OfflineTokenException('Missing Shopify session storage columns; run the package migrations first.', OfflineTokenException::CONFIGURATION);
        }
    }

    private static function validateShopDomain(string $domain): string
    {
        $sanitized = ShopifyUtils::sanitizeShopDomain($domain);
        if (!$sanitized || $sanitized !== strtolower($domain)) {
            throw new OfflineTokenException('Invalid Shopify shop domain.', OfflineTokenException::CONFIGURATION);
        }
        return $sanitized;
    }

    private static function withShopLock(string $shopDomain, callable $callback)
    {
        $lock = Cache::lock('msdev2_offline_token_' . hash('sha256', config('msdev2.shopify_api_key') . ':' . $shopDomain), 60);
        try {
            return $lock->block(10, $callback);
        } catch (LockTimeoutException $e) {
            throw new OfflineTokenException('Shopify token operation is busy; retry later.', OfflineTokenException::RETRY, $e);
        }
    }

    public static function shopsSupportsRefreshColumns(): bool
    {
        if (self::$shopsHasRefreshCols !== null) {
            return self::$shopsHasRefreshCols;
        }
        self::$shopsHasRefreshCols = Schema::hasColumn('shops', 'refresh_token')
            && Schema::hasColumn('shops', 'refresh_token_expires_at');
        return self::$shopsHasRefreshCols;
    }

    public static function sessionsSupportsRefreshColumns(): bool
    {
        if (self::$sessionsHasRefreshCols !== null) {
            return self::$sessionsHasRefreshCols;
        }
        self::$sessionsHasRefreshCols = Schema::hasColumn('sessions', 'refresh_token')
            && Schema::hasColumn('sessions', 'refresh_token_expires_at');
        return self::$sessionsHasRefreshCols;
    }

    public static function shopsSupportsReauthColumn(): bool
    {
        if (self::$shopsHasReauthCol !== null) {
            return self::$shopsHasReauthCol;
        }
        self::$shopsHasReauthCol = Schema::hasTable('shops')
            && Schema::hasColumn('shops', 'reauth_required_at');
        return self::$shopsHasReauthCol;
    }

    public static function sessionsSupportsReauthColumn(): bool
    {
        if (self::$sessionsHasReauthCol !== null) {
            return self::$sessionsHasReauthCol;
        }
        self::$sessionsHasReauthCol = Schema::hasTable('sessions')
            && Schema::hasColumn('sessions', 'reauth_required_at');
        return self::$sessionsHasReauthCol;
    }

    /**
     * Reset cached schema checks (useful in tests after migrations).
     */
    public static function resetSchemaCache(): void
    {
        self::$shopsHasRefreshCols = null;
        self::$sessionsHasRefreshCols = null;
        self::$shopsHasReauthCol = null;
        self::$sessionsHasReauthCol = null;
    }
}
