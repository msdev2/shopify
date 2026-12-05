<?php

namespace Msdev2\Shopify\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Carbon;
use Msdev2\Shopify\Events\PlanPurchaseCompleted;
use Msdev2\Shopify\Lib\AuthRedirection;
use Msdev2\Shopify\Lib\DbSessionStorage;
use Msdev2\Shopify\Mail\TicketAdminMail;
use Msdev2\Shopify\Mail\TicketUserEmail;
use Msdev2\Shopify\Models\Session as ModelsSession;
use Msdev2\Shopify\Models\Shop;
use Msdev2\Shopify\Services\OfflineTokenService;
use Msdev2\Shopify\Utils as ShopifyUtils;
use Ramsey\Uuid\Nonstandard\Uuid;
use Shopify\Auth\Session;
use Shopify\Clients\HttpHeaders;
use Shopify\Context;
use Shopify\Exception\UninitializedContextException;
use Shopify\Utils;
use Shopify\Webhooks\Registry;
use Msdev2\Shopify\Jobs\HandleShopInstalledJob;
use Msdev2\Shopify\Traits\LoadsModuleConfiguration;

class ShopifyController extends BaseController
{
    use LoadsModuleConfiguration;

    function fallback(Request $request)
    {
        $this->clearCache();
        Log::warning("install fallback app on ", [$request->all(), $_SERVER]);
        $shopName = $request->shop ?? null;
        if (strpos($request->getRequestUri(), config("msdev2.proxy_path")) !== false && !isset($request->shop)) {
            $shopName = $_SERVER['HTTP_HOST'];
        }
        if ($shopName) {
            $shop = Shop::where('shop', $shopName)->orWhere('domain', $shopName)->first();
            if (!$shop) {
                return redirect(config("app.url") . '/authenticate?shop=' . $shopName);
            }
            if (ShopifyUtils::shouldRedirectToEmbeddedApp($request))
                return redirect(Utils::getEmbeddedAppUrl($request->query("host", null)) . "/" . $request->path());
            return false;
        }
        return ["status" => "fallback success"];
    }

    public function install(Request $request)
    {
        if(config('msdev2.debug')) Log::info("Install called", ['request' => $request->all()]);
        return AuthRedirection::redirect($request);
    }

    public function help(Request $request)
    {
        return view("msdev2::help");
    }

    public function generateToken(Request $request)
    {
        $this->clearCache();
        $shared_secret = config("msdev2.shopify_api_secret");
        $api_key = config('msdev2.shopify_api_key');
        $params = $request->all(); // Retrieve all request parameters
        $hmac = $request->get('hmac'); // Retrieve HMAC request parameter
        $params = array_diff_key($params, array('hmac' => '')); // Remove hmac from params
        ksort($params); // Sort params lexographically

        // Compute SHA256 digest
        $computed_hmac = hash_hmac('sha256', http_build_query($params), $shared_secret);

        // Use hmac data to check that the response is from Shopify or not
        if (!hash_equals($hmac, $computed_hmac)) {
            return "NOT VALIDATED – Someone is trying to be shady!";
        }
        $host = $request->query('host');
        $shopName = Utils::sanitizeShopDomain($request->query('shop'));

        if (!$shopName || empty($params['code'])) {
            return response('Invalid Shopify authorization request', 400);
        }
        try {
            $tokenResp = OfflineTokenService::exchangeAuthorizationCodeAndPersist($shopName, $params['code']);
        } catch (\Msdev2\Shopify\Services\OfflineTokenException $e) {
            Log::error('Shopify OAuth token storage failed', ['shop' => $shopName, 'reason' => $e->reason()]);
            return response('Failed to store Shopify authorization; please try again', 503);
        }
        if (!$tokenResp['ok']) {
            Log::error('Shopify OAuth access_token exchange failed', [
                'shop' => $shopName,
                'status' => $tokenResp['status'] ?? null,
            ]);
            return response('Failed to obtain Shopify access token', 502);
        }

        $shop = $tokenResp['shop'];
        $shop->refresh();
        $redirectUrl = Utils::getEmbeddedAppUrl($host);
        // Webhook registration deferred to HandleShopInstalledJob to speed up install
        try {
            Context::throwIfUninitialized();
        } catch (UninitializedContextException) {
            Context::initialize(
                apiKey: config('msdev2.shopify_api_key'),
                apiSecretKey: config('msdev2.shopify_api_secret'),
                scopes: config('msdev2.scopes'),
                hostName: config('app.url') ?: ($host ?: 'localhost'),
                sessionStorage: new DbSessionStorage(),
                apiVersion: config('msdev2.api_version'),
                isEmbeddedApp: config('msdev2.is_embedded_app'),
                isPrivateApp: config('msdev2.is_private_app', false),
            );
        }
        $session = \Shopify\Auth\OAuth::getOfflineSessionId($shop->shop);
        if ($session) {
            $sessionStore = new Session($session, $shop->shop, false, Uuid::uuid4()->toString());
            $sessionStore->setScope($shop->scope ?: Context::$SCOPES->toString());
            $sessionStore->setAccessToken($shop->access_token);
            if ($shop->expires_at) {
                $sessionStore->setExpires(Carbon::parse($shop->expires_at)->getTimestamp());
            }
            Context::$SESSION_STORAGE->storeSession($sessionStore);
        }

        // Ensure free billing plan is created synchronously so user lands on dashboard
        $finalRedirect = $redirectUrl;
        if (config('msdev2.billing') && !$shop->activeCharge) {
            $planList = config('msdev2.plan', []);
            $freePlan = null;
            foreach ($planList as $p) {
                if (isset($p['amount']) && (float)$p['amount'] === 0.0) {
                    $freePlan = $p;
                    break;
                }
            }

            if ($freePlan) {
                try {
                    $planType = 'free';
                    $billingOn = Carbon::now();
                    $trialDay = ($freePlan['trialDays'] ?? 0) > $shop->appUsedDay() ? ($freePlan['trialDays'] - $shop->appUsedDay()) : 0;

                    $shop->charges()->create([
                        'charge_id' => 0,
                        'name' => $freePlan['chargeName'],
                        'test' => !(app()->environment() === 'production'),
                        'status' => 'active',
                        'type' => $planType,
                        'price' => $freePlan['amount'],
                        'interval' => $freePlan['interval'] ?? 'ONE_TIME',
                        'capped_amount' => $freePlan['cappedAmount'] ?? 0,
                        'trial_days' => $trialDay,
                        'billing_on' => $billingOn,
                        'activated_on' => Carbon::now(),
                        'trial_ends_on' => Carbon::now()->addDays($trialDay),
                    ]);

                    if (class_exists(PlanPurchaseCompleted::class)) {
                        PlanPurchaseCompleted::dispatch($shop, null, $freePlan['chargeName']);
                    }
                } catch (\Throwable $e) {
                    Log::warning('Failed to create free plan synchronously: ' . $e->getMessage(), ['shop' => $shop->shop]);
                    // If creating free plan failed, send user to plan selection
                    $finalRedirect = $redirectUrl . '/plan';
                }
            } else {
                // Billing enabled but no free plan configured — send to plan page
                $finalRedirect = $redirectUrl . '/plan';
            }
        }

        // Fetch shop details synchronously and persist so views have `detail` immediately
        try {
            $response = ShopifyUtils::rest($shop)->get('shop');
            $data = $response->getDecodedBody();
            if (isset($data['shop'])) {
                $shop->detail = $data['shop'];
                $shop->domain = $data['shop']['domain'] ?? $shop->shop;
                $shop->save();
            } else {
                Log::warning('generateToken: shop details missing from REST response', ['shop' => $shop->shop]);
            }
        } catch (\Throwable $e) {
            Log::warning('generateToken: failed fetching shop details', ['shop' => $shop->shop, 'error' => $e->getMessage()]);
        }

        // Dispatch background job for remaining install tasks (keep signature expected by job)
        try {
            HandleShopInstalledJob::dispatch($shop->id, $shop->shop, $request->all(), $host);
        } catch (\Throwable $e) {
            Log::warning('Failed to dispatch HandleShopInstalledJob: ' . $e->getMessage(), ['shop' => $shop->shop]);
        }

        return redirect($finalRedirect);
    }

    public function webhooksAction(Request $request, $name = null)
    {
        $shopName = null;
        $topic = null;
        $webhookId = null;
        $lock = null;

        try {
            if (function_exists('base_path')) {
                try {
                    $this->loadModuleFromHost($request->getHost());
                } catch (\Throwable $e) {
                    Log::warning('Webhook module config load failed', ['host' => $request->getHost(), 'error' => $e->getMessage()]);
                }
            }

            $rawHeaders = $request->headers->all();
            $headers = new HttpHeaders($rawHeaders);

            $topic = $headers->get(HttpHeaders::X_SHOPIFY_TOPIC);
            if (!$topic && $name) {
                $topicMap = [
                    'request' => 'customers/data_request',
                    'erasure' => 'customers/redact',
                    'shop' => 'shop/redact',
                ];
                $topic = $topicMap[$name] ?? $name;
            }

            $shopName = $headers->get(HttpHeaders::X_SHOPIFY_DOMAIN) ?? $request->input('shop_domain') ?? $request->input('myshopify_domain');
            $webhookId = $request->header('X-Shopify-Webhook-Id');

            // HMAC validation
            $shared_secret = config("msdev2.shopify_api_secret");
            $hmacHeader = $request->header('X-Shopify-Hmac-Sha256') ?? $request->header('x-shopify-hmac-sha256');
            $rawBody = $request->getContent();
            if (!is_string($hmacHeader) || $hmacHeader === '' || !$shared_secret ||
                !hash_equals(base64_encode(hash_hmac('sha256', $rawBody, $shared_secret, true)), $hmacHeader)) {
                Log::warning('Webhook HMAC validation failed', [
                    'shop' => $shopName,
                    'topic' => $topic,
                    'webhook_id' => $webhookId,
                    'host' => $request->getHost(),
                    'has_hmac' => is_string($hmacHeader) && $hmacHeader !== '',
                    'has_secret' => !empty($shared_secret),
                    'body_length' => strlen((string) $rawBody),
                ]);
                $hmacStatus = config('msdev2.webhook_return_200_on_hmac_error', true) ? 200 : 401;
                return mErrorResponse([], 'Invalid webhook HMAC', $hmacStatus);
            }

            if (!$topic) {
                Log::warning('Webhook received with missing topic', [
                    'shop' => $shopName,
                    'webhook_id' => $webhookId,
                ]);
                return mErrorResponse([], 'Missing webhook topic', 200);
            }

            $hookClass = ucwords(str_replace(['/', '_'], ' ', $topic));
            $classWebhookFramework = "\\Msdev2\\Shopify\\Webhook\\" . str_replace(' ', '', $hookClass);
            $classWebhookModules = "\\Modules\\" . explode('.',request()->getHost())[0] . "\\Http\\Webhook\\" . str_replace(' ', '', $hookClass);
            $classWebhook = "\\App\\Webhook\\Handlers\\" . str_replace(' ', '', $hookClass);
            $shopName = $headers->get(HttpHeaders::X_SHOPIFY_DOMAIN) ?: $shopName;
            $dedupeKey = $webhookId ? 'webhook_dedupe:' . hash('sha256', $webhookId) : null;
            if (!class_exists($classWebhook) && !class_exists($classWebhookFramework) && !class_exists($classWebhookModules)) {
                Log::warning('Webhook handler not found for topic ' . $topic, [
                    'shop' => $shopName,
                    'topic' => $topic,
                    'webhook_id' => $webhookId,
                    'webhook' => [$classWebhook, $classWebhookFramework, $classWebhookModules],
                ]);
                return mErrorResponse([], 'Webhook handler not found', 200);
            }// first modules then app then framework
            $finalClassWebhook = class_exists($classWebhookModules) ? $classWebhookModules : (class_exists($classWebhook) ? $classWebhook : $classWebhookFramework);

            $lockKey = $dedupeKey ?: hash('sha256', ($shopName ?: '') . ':' . $topic . ':' . $rawBody);
            $lock = Cache::lock('webhook_lock:' . $lockKey, 60);
            if (!$lock->get()) {
                Log::warning('Webhook processing already in progress', [
                    'shop' => $shopName,
                    'topic' => $topic,
                    'webhook_id' => $webhookId,
                ]);
                return mErrorResponse([], 'Webhook processing already in progress', 200);
            }

            if ($dedupeKey && Cache::has($dedupeKey)) {
                return mSuccessResponse([], 'Duplicate webhook ignored');
            }
            Registry::addHandler(strtoupper(str_replace(' ', '_', $hookClass)), new $finalClassWebhook());
            $response = Registry::process($rawHeaders, $rawBody);
            if ($response->isSuccess()) {
                if ($hookClass == "AppUninstalled") {
                    ModelsSession::where('shop', $shopName)->delete();
                    $this->clearCache(true);
                }
                if ($dedupeKey) {
                    Cache::put($dedupeKey, true, 86400);
                }
                return mSuccessResponse([], 'Webhook processed');
            } else {
                Log::error('Webhook handler failed', [
                    'shop' => $shopName,
                    'topic' => $topic,
                    'webhook_id' => $webhookId,
                    'error' => $response->getErrorMessage(),
                ]);
                return mErrorResponse([], 'Webhook handler failed', 200);
            }
        } catch (\Throwable $error) {
            Log::error('Webhook processing failed', [
                'shop' => $shopName,
                'topic' => $topic,
                'webhook_id' => $webhookId,
                'error' => $error->getMessage(),
            ]);
            return mErrorResponse([], 'Webhook processing failed', 200);
        } finally {
            if ($lock) {
                try { $lock->release(); } catch (\Throwable $e) { /* ignore */ }
            }
        }
    }
    
    /**
     * Persist review result (success true/false) and schedule next review.
     */
    public function markReviewRequested(Request $request)
    {
        $shop = mShop();
        if (!$shop) return mErrorResponse('Shop not found', [], 404);

        $success = (bool) ($request->input('success') ?? false);

        try {
            // store the raw result for auditing
            $shop->meta('request-review-result', ['success' => $success, 'at' => Carbon::now()->toDateTimeString()]);

            // schedule next review to avoid immediate repeats
            $shop->meta('request-review', Carbon::now()->addDays(30)->toDateTimeString());

            return mSuccessResponse(['next' => $shop->meta('request-review'), 'result' => $success]);
        } catch (\Throwable $e) {
            Log::warning('markReviewRequested failed', ['shop' => $shop->shop ?? null, 'error' => $e->getMessage()]);
            return mErrorResponse('Failed to set next review date');
        }
    }
    public function ticket(Request $request)
    {
        return view("msdev2::ticket");
    }
    public function ticketStore(Request $request)
    {
        $request->validate([
            'email' => 'required',
            'subject' => 'required|max:150',
            'category' => 'required',
            'detail' => 'required|max:2000'
        ]);
        $shop = mShop();
        $filelist = [];
        if(!empty($request->input("files"))){
            foreach($request->input("files") as $file){
                list($mime, $base64Data) = explode(';', $file['source']);
                $base64Data = explode(',', $base64Data);
                // Get the file extension from the mime type
                $extension = $file["extension"];
                $decodedImage = base64_decode($base64Data[1]);
                // Generate a unique filename with the extracted extension
                $filename = '/' . mShopName() . '/' . uniqid() . '.' . $extension;
                $filelist[] = $filename;
                // Define the storage path
                $storagePath = ('public'.$filename); // You can adjust the storage path as needed
                // Save the image to the storage path
                Storage::put($storagePath, $decodedImage);
            }
        }
        $data = $shop->tickets()->create([
            'email'=>$request->email,
            'subject'=>$request->subject,
            'category'=>$request->category,
            'detail'=>$request->detail,
            'password'=>$request->password,
            'priority'=>$request->priority,
            'ip_address'=>$request->ip(),
            'files'=>implode(",",$filelist),
        ]);
        if($data){
            $input = $request->all();
            $email = config('msdev2.contact_email','mragankshekhatr@gmail.com');
            if(!empty($email)) {
                Mail::to(config('msdev2.contact_email','mragankshekhatr@gmail.com'))->queue(new TicketAdminMail($input, $shop, "New ticket Created"));
            }
            Mail::to($request->email)->queue(new TicketUserEmail("Acknowledgement of Your Ticket Creation", $data));
            
            return mSuccessResponse($data);
        }
        return mErrorResponse();
    }

    private function clearCache($all = false): void
    {
        if ($all) Artisan::call('cache:forget shop');
        Artisan::call('cache:forget shopname');
    }
}