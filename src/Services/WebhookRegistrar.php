<?php

namespace Msdev2\Shopify\Services;

use Shopify\Context;
use Shopify\Webhooks\RegisterResponse;
use Shopify\Webhooks\Registry;

class WebhookRegistrar
{
    public static function callbackUrl(): string
    {
        $url = rtrim((string) config('app.url'), '/');
        $parts = parse_url($url);
        if (!$parts || ($parts['scheme'] ?? null) !== 'https' || empty($parts['host'])
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
            throw new \RuntimeException('APP_URL must be a valid HTTPS URL for Shopify webhooks.');
        }

        return $url . route('msdev2.shopify.webhooks', [], false);
    }

    public static function register(string $topic, string $shop, string $accessToken): RegisterResponse
    {
        $url = self::callbackUrl();
        $parts = parse_url($url);
        $originalHost = Context::$HOST_NAME;
        Context::$HOST_NAME = $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');

        try {
            return Registry::register($parts['path'], $topic, $shop, $accessToken);
        } finally {
            Context::$HOST_NAME = $originalHost;
        }
    }
}
