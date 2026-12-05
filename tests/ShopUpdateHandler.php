<?php

namespace App\Webhook\Handlers;

use Shopify\Webhooks\Handler;

class ShopUpdate implements Handler
{
    public static int $calls = 0;
    public static bool $fail = false;

    public function handle(string $topic, string $shopName, array $requestBody): void
    {
        self::$calls++;
        if (self::$fail) {
            throw new \RuntimeException('Test webhook failure');
        }
    }
}
