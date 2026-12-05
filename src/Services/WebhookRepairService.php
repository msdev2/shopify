<?php

namespace Msdev2\Shopify\Services;

use Msdev2\Shopify\Models\Shop;
use Msdev2\Shopify\Utils;

class WebhookRepairService
{
    /**
     * Repair this app's existing framework webhook endpoints, leaving other endpoints untouched.
     */
    public function repair(Shop $shop, bool $dryRun = false): int
    {
        $callback = WebhookRegistrar::callbackUrl();
        $client = Utils::rest($shop);
        $query = ['limit' => 250];
        $repairs = 0;

        do {
            $response = $client->get('webhooks.json', [], $query);
            if ($response->getStatusCode() !== 200) {
                throw new \RuntimeException('Could not list shop webhook subscriptions (HTTP ' . $response->getStatusCode() . ').');
            }
            $body = $response->getDecodedBody();
            if (!isset($body['webhooks']) || !is_array($body['webhooks'])) {
                throw new \RuntimeException('Shopify returned an invalid webhook subscription list.');
            }

            foreach ($body['webhooks'] as $webhook) {
                $address = $webhook['address'] ?? null;
                if (!is_string($address) || !str_ends_with($address, '/shopify/webhooks') || $address === $callback) {
                    continue;
                }
                $id = $webhook['id'] ?? null;
                if (!is_numeric($id) || (int) $id <= 0) {
                    throw new \RuntimeException('Webhook subscription has an invalid ID.');
                }

                if (!$dryRun) {
                    $updated = $client->put("webhooks/{$id}.json", [
                        'webhook' => ['id' => $id, 'address' => $callback],
                    ]);
                    if ($updated->getStatusCode() !== 200) {
                        throw new \RuntimeException("Could not update webhook subscription $id (HTTP {$updated->getStatusCode()}).");
                    }
                    $updatedBody = $updated->getDecodedBody();
                    if (($updatedBody['webhook']['address'] ?? null) !== $callback) {
                        throw new \RuntimeException("Shopify did not confirm the new address for webhook subscription $id.");
                    }
                }
                $repairs++;
            }

            $page = $response->getPageInfo();
            $query = $page && $page->hasNextPage() ? $page->getNextPageQuery() : null;
        } while ($query !== null);

        return $repairs;
    }
}
