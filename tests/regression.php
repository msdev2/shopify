<?php

require getenv('MSDEV2_TEST_AUTOLOAD') ?: __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../src/Lib/Functions.php';
require __DIR__ . '/ShopUpdateHandler.php';
require __DIR__ . '/ShopTrait.php';

use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository as CacheRepository;
use Illuminate\Config\Repository as ConfigRepository;
use Illuminate\Container\Container;
use Illuminate\Contracts\Routing\ResponseFactory;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Events\Dispatcher;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Routing\Redirector;
use Illuminate\Routing\RouteCollection;
use Illuminate\Routing\Router;
use Illuminate\Routing\UrlGenerator;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store as LaravelSession;
use Illuminate\Support\Facades\Facade;
use Illuminate\View\Engines\EngineResolver;
use Illuminate\View\Factory as ViewFactory;
use Illuminate\View\FileViewFinder;
use Msdev2\Shopify\Http\Controllers\ShopifyController;
use Msdev2\Shopify\Lib\DbSessionStorage;
use Msdev2\Shopify\Lib\TopLevelRedirection;
use Msdev2\Shopify\Utils;
use Psr\Log\NullLogger;
use Shopify\Auth\Session;
use Shopify\Context;

function check($condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$app = new Container();
Container::setInstance($app);
Facade::setFacadeApplication($app);
$app->instance('config', new ConfigRepository([
    'msdev2' => ['shopify_api_secret' => 'test-secret', 'debug' => false],
]));
$app->instance('cache', new CacheRepository(new ArrayStore()));
$app->instance('log', new NullLogger());
$url = new UrlGenerator(new RouteCollection(), Request::create('https://app.example.test/'));
$app->instance('url', $url);
$laravelSession = new LaravelSession('test', new ArraySessionHandler(120));
$laravelSession->start();
$app->instance('session', $laravelSession);
$redirect = new Redirector($url);
$app->instance('redirect', $redirect);
$views = new ViewFactory(new EngineResolver(), new FileViewFinder(new Filesystem(), []), new Dispatcher());
$app->instance(ResponseFactory::class, new \Illuminate\Routing\ResponseFactory($views, $redirect));

$capsule = new Capsule($app);
$capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
$capsule->setAsGlobal();
$capsule->bootEloquent();
$app->instance('db.schema', $capsule->schema());
$capsule->schema()->create('sessions', function (Blueprint $table) {
    $table->id();
    $table->string('session_id')->unique();
    $table->string('shop');
    $table->boolean('is_online');
    $table->string('state');
    $table->string('access_token')->nullable();
    $table->string('scope')->nullable();
    $table->dateTime('expires_at')->nullable();
    $table->timestamps();
});
$capsule->schema()->create('shops', function (Blueprint $table) {
    $table->id();
    $table->string('shop');
    $table->string('access_token')->nullable();
    $table->string('scope')->nullable();
    $table->dateTime('expires_at')->nullable();
    $table->boolean('is_uninstalled')->nullable();
    $table->softDeletes();
    $table->timestamps();
});

$storage = new DbSessionStorage();
Context::initialize('key', 'test-secret', 'read_products', 'https://app.example.test', $storage, '2025-10');
$app->instance('request', Request::create('https://app.example.test/'));
$app->make('cache')->put('session', 'offline_other.myshopify.com');
$app->make('cache')->put('shopName', 'other.myshopify.com');
check(Utils::getSession('test.myshopify.com') === 'offline_test.myshopify.com', 'Session lookup must not use a shared cache key');
check(Utils::getShopName() === null, 'Shop lookup must not use a shared cache key');
$app->instance('router', new Router(new Dispatcher(), $app));
require __DIR__ . '/../src/routes/web.php';
$routes = $app->make('router')->getRoutes();
$routes->refreshNameLookups();
$url->setRoutes($routes);
check(in_array('web', $routes->getByName('msdev2.shopify.saveticket')->gatherMiddleware(), true), 'Browser POST routes must use web middleware');
check(in_array('web', $routes->getByName('msdev2.shopify.plan.subscribe')->gatherMiddleware(), true), 'Plan subscription must use web middleware');
check(!in_array('web', $routes->getByName('msdev2.shopify.webhooks')->gatherMiddleware(), true), 'Webhook must not require Laravel CSRF');
$testShop = \Msdev2\Shopify\Models\Shop::create(['shop' => 'test.myshopify.com', 'access_token' => 'offline-token', 'scope' => 'read_products']);
$offline = new Session('offline_test.myshopify.com', 'test.myshopify.com', false, '');
$offline->setAccessToken('offline-token');
$offline->setScope('read_products');
$online = new Session('test.myshopify.com_1', 'test.myshopify.com', true, '');
$online->setAccessToken('online-token');
$online->setScope('read_products');
check($storage->storeSession($offline), 'Offline session save failed');
check($storage->storeSession($online), 'Online session save failed');
check($storage->loadSession($offline->getId())->getAccessToken() === 'offline-token', 'Online save removed offline session');
$offline->setAccessToken('refreshed-token');
$testShop->access_token = 'refreshed-token';
$testShop->save();
check($storage->storeSession($offline), 'Offline session update failed');
check($storage->loadSession($online->getId())->getAccessToken() === 'online-token', 'Offline update removed online session');
check($storage->loadSession($offline->getId())->getAccessToken() === 'refreshed-token', 'Offline session was not updated');

$browser = TopLevelRedirection::redirect(Request::create('/'), '/authenticate');
check($browser->getStatusCode() === 302, 'Browser requests must redirect');
$api = Request::create('/');
$api->headers->set('Authorization', 'Bearer example');
$response = TopLevelRedirection::redirect($api, '/authenticate');
check($response->getStatusCode() === 401, 'Bearer requests must receive a 401');
check($response->headers->get(TopLevelRedirection::REDIRECT_URL_HEADER) === '/authenticate', 'Missing reauthorization URL');
$requestWithoutSession = Request::create('https://app.example.test/private?shop=test.myshopify.com');
$response = (new \Msdev2\Shopify\Http\Middleware\EnsureShopifySession())->handle(
    $requestWithoutSession,
    fn () => throw new RuntimeException('Request without session must not proceed')
);
check($response->getStatusCode() === 302 && str_contains($response->headers->get('Location'), '/authenticate?shop=test.myshopify.com'), 'Missing sessions must redirect to the configured authorization route');

$controller = new ShopifyController();
$body = '{"id":1}';
$request = Request::create('/shopify/webhooks', 'POST', [], [], [], [], $body);
$app->instance('request', $request);
check($controller->webhooksAction($request)->getStatusCode() === 200, 'Missing webhook HMAC should log and return 200 by default');
$request->headers->set('X-Shopify-Hmac-Sha256', 'invalid');
check($controller->webhooksAction($request)->getStatusCode() === 200, 'Invalid webhook HMAC should log and return 200 by default');
$app->make('config')->set('msdev2.webhook_return_200_on_hmac_error', false);
check($controller->webhooksAction($request)->getStatusCode() === 401, 'Invalid webhook HMAC returns 401 when strict HMAC status is enabled');
$app->make('config')->set('msdev2.webhook_return_200_on_hmac_error', true);
$request->headers->set('X-Shopify-Hmac-Sha256', base64_encode(hash_hmac('sha256', $body, 'test-secret', true)));
check($controller->webhooksAction($request)->getStatusCode() === 200, 'Missing topic should log and return 200');
$request->headers->set('X-Shopify-Topic', 'orders/paid');
$request->headers->set('X-Shopify-Shop-Domain', 'test.myshopify.com');
check($controller->webhooksAction($request)->getStatusCode() === 200, 'Missing handler should log and return 200');
$request->headers->set('X-Shopify-Topic', 'shop/update');
$request->headers->set('X-Shopify-Webhook-Id', 'delivery-1');
\App\Webhook\Handlers\ShopUpdate::$fail = true;
check($controller->webhooksAction($request)->getStatusCode() === 200, 'Failed webhook should log and return 200');
\App\Webhook\Handlers\ShopUpdate::$fail = false;
check($controller->webhooksAction($request)->getStatusCode() === 200, 'A failed delivery must still be retryable');
check($controller->webhooksAction($request)->getStatusCode() === 200, 'A successful duplicate must be acknowledged');
check(\App\Webhook\Handlers\ShopUpdate::$calls === 2, 'A successful duplicate must not run twice');
$request->headers->set('X-Shopify-Webhook-Id', 'delivery-2');
check($controller->webhooksAction($request)->getStatusCode() === 200, 'A distinct delivery must succeed');
check(\App\Webhook\Handlers\ShopUpdate::$calls === 3, 'Distinct deliveries with identical bodies must both run');

echo "Regression checks passed\n";
