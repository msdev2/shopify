<?php

require __DIR__ . '/regression.php';

use Illuminate\Container\Container;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Http;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Msdev2\Shopify\Models\Shop;
use Msdev2\Shopify\Console\Commands\RefreshOfflineTokens;
use Msdev2\Shopify\Jobs\SyncShopifyInstallationsJob;
use Msdev2\Shopify\Lib\EnsureBilling;
use Msdev2\Shopify\Services\OfflineTokenException;
use Msdev2\Shopify\Services\OfflineTokenService;

function fakeTokenEndpoint(Container $app, callable $callback): void
{
    Facade::clearResolvedInstance(HttpFactory::class);
    $app->instance(HttpFactory::class, new HttpFactory());
    Http::fake($callback);
}

function expectTokenError(callable $callback, string $reason): void
{
    try {
        $callback();
    } catch (OfflineTokenException $e) {
        check($e->reason() === $reason, 'Unexpected token failure reason');
        return;
    }
    throw new RuntimeException('Expected an offline token failure');
}

Carbon::setTestNow(Carbon::now()->startOfSecond());
$app->make('config')->set('msdev2.shopify_api_key', 'test-key');
$calls = [];
fakeTokenEndpoint($app, function ($request) use (&$calls) {
    $calls[] = $request;
    return HttpFactory::response([], 200);
});
expectTokenError(
    fn () => OfflineTokenService::exchangeAuthorizationCodeAndPersist('test.myshopify.com', 'code'),
    OfflineTokenException::CONFIGURATION
);
check(count($calls) === 0, 'Token exchange must not run before refresh columns exist');

$capsule->schema()->table('shops', function (Blueprint $table) {
    $table->string('refresh_token')->nullable();
    $table->dateTime('refresh_token_expires_at')->nullable();
    $table->dateTime('reauth_required_at')->nullable();
});
$capsule->schema()->table('sessions', function (Blueprint $table) {
    $table->string('refresh_token')->nullable();
    $table->dateTime('refresh_token_expires_at')->nullable();
    $table->dateTime('reauth_required_at')->nullable();
});
OfflineTokenService::resetSchemaCache();

$pair = [
    'access_token' => 'new-access',
    'refresh_token' => 'new-refresh',
    'scope' => 'read_products',
    'expires_in' => 3600,
    'refresh_token_expires_in' => 7776000,
];
$calls = [];
fakeTokenEndpoint($app, function ($request) use (&$calls, $pair) {
    $calls[] = $request;
    return HttpFactory::response($pair);
});
$result = OfflineTokenService::migrateNonExpiringToken($testShop);
check($result['success'] && $result['has_refresh_token'], 'Legacy token migration failed');
check(($calls[0]['subject_token'] ?? null) === 'refreshed-token', 'Migration must exchange the original token');
check(($calls[0]['expiring'] ?? null) == 1, 'Migration must request expiring tokens');
check(($calls[0]['requested_token_type'] ?? null) === 'urn:shopify:params:oauth:token-type:offline-access-token', 'Migration requested the wrong token type');
$testShop->refresh();
check($testShop->access_token === 'new-access' && $testShop->refresh_token === 'new-refresh', 'Migration must store the token pair');
check(Carbon::parse($testShop->expires_at)->equalTo(Carbon::now()->addHour()), 'Migration must store access expiry');
check(Carbon::parse($testShop->refresh_token_expires_at)->equalTo(Carbon::now()->addSeconds(7776000)), 'Migration must store refresh expiry');
check($capsule->table('sessions')->where('session_id', $offline->getId())->value('access_token') === 'new-access', 'Migration must update offline sessions');
check($capsule->table('sessions')->where('session_id', $online->getId())->value('access_token') === 'online-token', 'Migration must not overwrite online sessions');
check(OfflineTokenService::migrateNonExpiringToken($testShop)['already_migrated'], 'Repeated migration must not exchange a migrated token');
check(count($calls) === 1, 'Repeated migration must not call Shopify');

$badShop = Shop::create(['shop' => 'bad.myshopify.com', 'access_token' => 'legacy']);
fakeTokenEndpoint($app, fn () => HttpFactory::response(['access_token' => 'incomplete', 'expires_in' => 3600]));
expectTokenError(fn () => OfflineTokenService::migrateNonExpiringToken($badShop), OfflineTokenException::RETRY);
check($badShop->fresh()->access_token === 'legacy', 'Incomplete migration must not replace the original token');

$authPair = array_merge($pair, ['access_token' => 'authorized-access', 'refresh_token' => 'authorized-refresh']);
$calls = [];
fakeTokenEndpoint($app, function ($request) use (&$calls, $authPair) {
    $calls[] = $request;
    return HttpFactory::response($authPair);
});
$result = OfflineTokenService::exchangeAuthorizationCodeAndPersist('auth.myshopify.com', 'auth-code');
check($result['shop']->access_token === 'authorized-access', 'OAuth must persist its token pair');
check(($calls[0]['code'] ?? null) === 'auth-code' && ($calls[0]['expiring'] ?? null) == 1, 'OAuth must request an expiring token');

$testShop->expires_at = Carbon::now()->subMinute();
$testShop->save();
$stale = Shop::find($testShop->id);
$rotated = array_merge($pair, ['access_token' => 'rotated-access', 'refresh_token' => 'rotated-refresh']);
$calls = [];
fakeTokenEndpoint($app, function ($request) use (&$calls, $rotated) {
    $calls[] = $request;
    return HttpFactory::response($rotated);
});
$session = $storage->loadSession($offline->getId());
check($session->getAccessToken() === 'rotated-access' && $session->isValid(), 'Loading an expired offline session must refresh it');
check(($calls[0]['refresh_token'] ?? null) === 'new-refresh', 'Refresh must use the current refresh token');
check(OfflineTokenService::requireValidAccessToken($stale) === 'rotated-access', 'A stale worker must reuse the newly rotated token');
check(count($calls) === 1, 'A stale worker must not rotate the token again');
check($testShop->fresh()->refresh_token === 'rotated-refresh', 'Refresh must store the rotated refresh token');

$testShop->refresh();
$testShop->expires_at = Carbon::now()->subMinute();
$testShop->save();
fakeTokenEndpoint($app, fn () => HttpFactory::response(['error' => 'temporary'], 500));
expectTokenError(fn () => OfflineTokenService::requireValidAccessToken($testShop), OfflineTokenException::RETRY);
check($testShop->fresh()->refresh_token === 'rotated-refresh', 'Failed refresh must not overwrite the stored pair');

$calls = [];
fakeTokenEndpoint($app, function ($request) use (&$calls) {
    $calls[] = $request;
    return HttpFactory::response(['error' => 'invalid_request'], 401);
});
expectTokenError(fn () => OfflineTokenService::requireValidAccessToken($testShop), OfflineTokenException::REAUTHORIZE);
check($testShop->fresh()->reauth_required_at !== null, '401 invalid_request must mark shop for re-authentication');
check($capsule->table('sessions')->where('session_id', $offline->getId())->value('reauth_required_at') !== null, '401 invalid_request must mark offline session for re-authentication');
check(Carbon::parse($capsule->table('sessions')->where('session_id', $offline->getId())->value('expires_at'))->isPast(), '401 invalid_request must expire offline session');
check(count($calls) === 1, 'First 401 invalid_request should hit Shopify once');
expectTokenError(fn () => \Msdev2\Shopify\Utils::rest($testShop), OfflineTokenException::REAUTHORIZE);
check(count($calls) === 1, 'Marked reauth shop must not keep calling Shopify refresh endpoint');
check((new RefreshOfflineTokens())->handle() === 0 && count($calls) === 1, 'Scheduled renewal must skip shops already marked for re-authentication');

$reauthRequest = \Illuminate\Http\Request::create('https://app.example.test/private?shop=test.myshopify.com');
$reauthResponse = (new \Msdev2\Shopify\Http\Middleware\EnsureShopifySession())->handle(
    $reauthRequest,
    fn () => throw new RuntimeException('Marked reauth shop must not proceed')
);
check($reauthResponse->getStatusCode() === 302 && str_contains($reauthResponse->headers->get('Location'), '/authenticate?shop=test.myshopify.com'), 'Merchant reopening app after 401 invalid_request must be redirected to re-authenticate');

$installedRedirect = (new \Msdev2\Shopify\Http\Middleware\EnsureShopifyInstalled())->handle(
    $reauthRequest,
    fn () => throw new RuntimeException('Marked reauth shop must not pass EnsureShopifyInstalled')
);
check($installedRedirect->getStatusCode() === 302, 'EnsureShopifyInstalled must redirect shops marked for re-authentication');

// Re-authorization clears reauth_required_at and restores active tokens
fakeTokenEndpoint($app, fn () => HttpFactory::response($rotated));
$reauthed = OfflineTokenService::exchangeAuthorizationCodeAndPersist('test.myshopify.com', 'reauth-code');
check($reauthed['shop']->fresh()->reauth_required_at === null, 'Re-authorization must clear reauth_required_at');
check($capsule->table('sessions')->where('session_id', $offline->getId())->value('reauth_required_at') === null, 'Re-authorization must clear session reauth_required_at');

$testShop->refresh();
$testShop->expires_at = Carbon::now()->subMinute();
$testShop->refresh_token_expires_at = Carbon::now()->subSecond();
$testShop->save();
$calls = [];
fakeTokenEndpoint($app, function ($request) use (&$calls) {
    $calls[] = $request;
    return HttpFactory::response([], 200);
});
expectTokenError(fn () => OfflineTokenService::requireValidAccessToken($testShop), OfflineTokenException::REAUTHORIZE);
check(count($calls) === 0, 'An expired refresh token must not be sent to Shopify');

$testShop->refresh_token_expires_at = Carbon::now()->addDay();
$testShop->reauth_required_at = null;
$testShop->save();
$calls = [];
fakeTokenEndpoint($app, function ($request) use (&$calls, $rotated) {
    $calls[] = $request;
    return HttpFactory::response($rotated);
});
$command = new RefreshOfflineTokens();
check($command->handle() === 0, 'Scheduled renewal failed');
check(count($calls) === 1, 'Scheduled renewal must rotate a token at most once per run');

$originalFactory = \Shopify\Context::$HTTP_CLIENT_FACTORY;
\Shopify\Context::$HTTP_CLIENT_FACTORY = new class {
    public function client(): Client
    {
        return new Client(['handler' => HandlerStack::create(new MockHandler([
            new Response(200, ['Content-Type' => 'application/json'], '{"errors":[{"message":"temporarily unavailable"}]}'),
        ]))]);
    }
};
$sync = new class extends SyncShopifyInstallationsJob {
    public function fetchForTest(Shop $shop): array
    {
        return $this->fetchShopifyData($shop);
    }
};
try {
    $sync->fetchForTest($testShop->fresh());
    throw new RuntimeException('GraphQL errors must not be treated as an uninstall');
} catch (RuntimeException $e) {
    check(str_contains($e->getMessage(), 'incomplete data'), 'Unexpected installation query result');
}
check(!$testShop->fresh()->is_uninstalled, 'A failed installation query must not mark the shop uninstalled');

$validate = new ReflectionMethod(\Msdev2\Shopify\Http\Middleware\EnsureShopifySession::class, 'validateActiveSession');
$response = $validate->invoke(
    new \Msdev2\Shopify\Http\Middleware\EnsureShopifySession(),
    $storage->loadSession($offline->getId()),
    \Illuminate\Http\Request::create('/')
);
check($response instanceof \Symfony\Component\HttpFoundation\Response && $response->getStatusCode() === 503, 'GraphQL errors must not redirect a valid session to login');

\Shopify\Context::$HTTP_CLIENT_FACTORY = new class {
    public function client(): Client
    {
        return new Client(['handler' => HandlerStack::create(new MockHandler([
            new Response(200, ['Content-Type' => 'application/json'], '{"data":{"currentAppInstallation":{"activeSubscriptions":[{"id":"sub-1","name":"Paid","test":false}]}}}'),
        ]))]);
    }
};
$billingShop = new class extends Shop {
    public function appUsedDay(): int { return 0; }
    public function isTestStore(): bool { return false; }
};
$billingShop->forceFill($testShop->fresh()->getAttributes());
[$hasPayment, $confirmation] = EnsureBilling::check($billingShop, [
    'trialDays' => 0, 'amount' => 10, 'interval' => 'EVERY_30_DAYS', 'chargeName' => 'Paid',
]);
check($hasPayment && $confirmation === null, 'Existing active subscriptions must not create another payment');
\Shopify\Context::$HTTP_CLIENT_FACTORY = $originalFactory;

// Migration error classification checks (invalid_subject_token, invalid_requested_token_type, 7-day retry recovery)
$errShop = Shop::create(['shop' => 'err.myshopify.com', 'access_token' => 'legacy-token']);
fakeTokenEndpoint($app, fn () => HttpFactory::response(['error' => 'invalid_requested_token_type'], 400));
$resType = OfflineTokenService::migrateNonExpiringToken($errShop);
check(!$resType['success'] && $resType['error'] === 'invalid_requested_token_type' && !$resType['requires_reauth'], 'invalid_requested_token_type must be reported cleanly');
check($errShop->fresh()->access_token === 'legacy-token', 'Failed migration must preserve stored token');

fakeTokenEndpoint($app, fn () => HttpFactory::response(['error' => 'server_error'], 500));
$resRetry = OfflineTokenService::migrateNonExpiringToken($errShop);
check(!$resRetry['success'] && $resRetry['retryable'] === true && $errShop->fresh()->access_token === 'legacy-token', 'Transient migration failure must keep original token for 7-day retry');

fakeTokenEndpoint($app, fn () => HttpFactory::response(['error' => 'invalid_subject_token'], 400));
$resSubject = OfflineTokenService::migrateNonExpiringToken($errShop);
check(!$resSubject['success'] && $resSubject['error'] === 'invalid_subject_token' && $resSubject['requires_reauth'] === true, 'invalid_subject_token must require re-authentication');
check($errShop->fresh()->reauth_required_at !== null, 'invalid_subject_token must mark shop for re-authentication');

// 403 Non-expiring token rejection vs missing-scope 403 handling
$legacyShop = Shop::create(['shop' => 'legacy403.myshopify.com', 'access_token' => 'legacy-non-expiring']);
$legacySession = new \Shopify\Auth\Session('offline_legacy403.myshopify.com', 'legacy403.myshopify.com', false, '');
$legacySession->setAccessToken('legacy-non-expiring');
$legacySession->setScope('read_products');
$storage->storeSession($legacySession);

$mockHandler403 = new MockHandler([
    new Response(403, ['Content-Type' => 'application/json'], '{"errors":[{"message":"Access denied for orders field. Required access: `read_orders` access scope."}]}'),
    new Response(403, ['Content-Type' => 'application/json'], '{"errors":"Non-expiring access tokens are no longer accepted for the Admin API."}'),
    new Response(403, ['Content-Type' => 'application/json'], '{"errors":[{"message":"Non-expiring access tokens are no longer accepted for the Admin API"}]}'),
    new Response(403, ['Content-Type' => 'application/json'], '{"errors":"[API] This action requires merchant approval for read_orders scope."}'),
    new Response(403, ['Content-Type' => 'application/json'], '{"errors":[{"message":"Non-expiring access tokens are no longer accepted for the Admin API"}]}'),
]);
\Shopify\Context::$HTTP_CLIENT_FACTORY = new class($mockHandler403) {
    public function __construct(private MockHandler $handler) {}
    public function client(): Client
    {
        return new Client(['handler' => HandlerStack::create($this->handler)]);
    }
};

// Missing-scope 403 must NOT trigger reauth in EnsureShopifySession (returns 503)
$scopeResp = $validate->invoke(
    new \Msdev2\Shopify\Http\Middleware\EnsureShopifySession(),
    $storage->loadSession($legacySession->getId()),
    \Illuminate\Http\Request::create('/?shop=legacy403.myshopify.com')
);
check($scopeResp instanceof \Symfony\Component\HttpFoundation\Response && $scopeResp->getStatusCode() === 503, 'Missing scope 403 must not be confused with non-expiring token 403');
check($legacyShop->fresh()->reauth_required_at === null, 'Missing scope 403 must not mark shop for reauth');

// Non-expiring 403 must trigger reauth (returns false from validateActiveSession and marks shop)
$nonExpiringResp = $validate->invoke(
    new \Msdev2\Shopify\Http\Middleware\EnsureShopifySession(),
    $storage->loadSession($legacySession->getId()),
    \Illuminate\Http\Request::create('/?shop=legacy403.myshopify.com')
);
check($nonExpiringResp === false, 'Non-expiring token 403 must trigger re-authentication in EnsureShopifySession');
check($legacyShop->fresh()->reauth_required_at !== null, 'Non-expiring token 403 must mark shop for reauth');

// mGraph proxy must throw REAUTHORIZE on non-expiring 403 and pass through missing-scope 403
$legacyShop->reauth_required_at = null;
$legacyShop->save();
expectTokenError(fn () => mGraph($legacyShop)->query('{ shop { name } }'), OfflineTokenException::REAUTHORIZE);
check($legacyShop->fresh()->reauth_required_at !== null, 'mGraph must mark shop for reauth on non-expiring 403');

$legacyShop->reauth_required_at = null;
$legacyShop->save();
$scopeProxyResp = mRest($legacyShop)->get('orders');
check($scopeProxyResp->getStatusCode() === 403, 'Missing-scope 403 on mRest must not throw OfflineTokenException');
check($legacyShop->fresh()->reauth_required_at === null, 'Missing-scope 403 on mRest must not mark shop for reauth');

// EnsureBilling must throw REAUTHORIZE on non-expiring 403 and mark shop for reauth
$billingLegacyShop = new class extends Shop {
    protected $table = 'shops';
    public function appUsedDay(): int { return 0; }
    public function isTestStore(): bool { return false; }
};
$billingLegacyShop->forceFill($legacyShop->fresh()->getAttributes());
$billingLegacyShop->exists = true;
expectTokenError(fn () => EnsureBilling::check($billingLegacyShop, [
    'trialDays' => 0, 'amount' => 10, 'interval' => 'EVERY_30_DAYS', 'chargeName' => 'Paid',
]), OfflineTokenException::REAUTHORIZE);
check($legacyShop->fresh()->reauth_required_at !== null, 'EnsureBilling must mark shop for reauth on non-expiring 403');

\Shopify\Context::$HTTP_CLIENT_FACTORY = $originalFactory;

Carbon::setTestNow();
echo "Offline token checks passed\n";
