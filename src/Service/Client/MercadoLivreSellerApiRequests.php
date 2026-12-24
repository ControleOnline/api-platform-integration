<?php

namespace ControleOnline\Service\Client;

use ControleOnline\Entity\People;

/**
 * Seller API families that return status + body: pricing automation,
 * promotions, Product Ads, Full/Fulfillment and questions/messages.
 * Composed by MercadoLivreClient (api-platform-mcp#230), which provides
 * requestApi(), sendWithRefresh() and requestMultipart().
 */
trait MercadoLivreSellerApiRequests
{
    /**
     * Pricing automation of a listing: GET|POST|PUT /pricing-automation/items/{item}/automation and GET .../rules
     * (api-platform-integration#427). $suffix is "/automation" or "/rules".
     *
     * @param array<string, mixed>|null $json
     * @return array{status: int, body: array}
     */
    public function sendPricingAutomation(string $method, string $itemId, string $suffix, ?array $json, ?People $provider = null): array
    {
        $options = $json === null ? [] : ['json' => $json];

        return $this->sendWithRefresh($method, '/pricing-automation/items/' . rawurlencode(trim($itemId)) . $suffix, $options, $provider);
    }

    /**
     * Seller promotions (api-platform-integration#429): GET|POST|DELETE under /seller-promotions, always app_version=v2.
     *
     * @param array<string, scalar> $query
     * @param array<string, mixed>|null $json
     * @return array{status: int, body: array}
     */
    public function sendSellerPromotions(string $method, string $path, array $query, ?array $json, ?People $provider = null): array
    {
        $options = ['query' => $query + ['app_version' => 'v2']];
        if ($json !== null) {
            // An empty list would be sent as `[]`; the endpoints that take an empty body expect `{}`.
            $options['json'] = $json === [] ? new \stdClass() : $json;
        }

        return $this->sendWithRefresh($method, $path, $options, $provider);
    }

    /**
     * Product Ads (api-platform-integration#430): GET|PUT under /advertising or /marketplace/advertising with the
     * `api-version` header the documentation asks for (1 for the advertiser lookup, 2 for campaigns and ads).
     *
     * @param array<string, scalar> $query
     * @param array<string, mixed>|null $json
     * @return array{status: int, body: array}
     */
    public function sendAdvertising(string $method, string $path, array $query, ?array $json, string $apiVersion, ?People $provider = null): array
    {
        $options = ['query' => $query, 'headers' => ['api-version' => $apiVersion]];
        if ($json !== null) {
            $options['json'] = $json;
        }

        return $this->sendWithRefresh($method, $path, $options, $provider);
    }

    /**
     * Full / Fulfillment reads (api-platform-integration#431): GET /inventories/{id}/stock/fulfillment,
     * /stock/fulfillment/operations and /marketplace/fbm/.../replenishment. Returns the status and the body so that 206
     * (partial content) is not mistaken for a failure.
     *
     * @param array<string, scalar> $query
     * @return array{status: int, body: array}
     */
    public function sendFulfillment(string $method, string $path, array $query, ?People $provider = null): array
    {
        return $this->sendWithRefresh($method, $path, ['query' => $query], $provider);
    }

    /**
     * Pre-sale questions and post-sale messages (api-platform-integration#432): /questions, /answers, /users/{id}/questions_blacklist
     * and /messages. Returns the status and the body (202 pending_review is not a failure).
     *
     * @param array<string, scalar> $query
     * @param array<string, mixed>|null $json
     * @param array<string, string> $headers extra request headers (e.g. X-Public for the pack notes)
     * @return array{status: int, body: array}
     */
    public function sendCommunication(string $method, string $path, array $query, ?array $json, ?People $provider = null, array $headers = []): array
    {
        $options = ['query' => $query];
        if ($headers !== []) {
            $options['headers'] = $headers;
        }
        if ($json !== null) {
            $options['json'] = $json;
        }

        return $this->sendWithRefresh($method, $path, $options, $provider);
    }
}
