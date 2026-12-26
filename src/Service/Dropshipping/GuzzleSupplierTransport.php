<?php

namespace ControleOnline\Service\Dropshipping;

use ControleOnline\Library\Dropshipping\SupplierException;
use ControleOnline\Library\Dropshipping\SupplierTransport;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;

/** Real HTTP of the supplier connectors: short timeouts, no redirects, never logs the URL or the body. */
class GuzzleSupplierTransport implements SupplierTransport
{
    public function request(string $method, string $url, array $headers = [], ?array $json = null): array
    {
        $options = ['headers' => $headers, 'timeout' => 20, 'connect_timeout' => 5, 'http_errors' => false, 'allow_redirects' => false];
        if ($json !== null) {
            $options['json'] = $json;
        }
        try {
            $response = (new Client())->request($method, $url, $options);
        } catch (GuzzleException) {
            throw new SupplierException('Fornecedor indisponível (falha de rede).');
        }
        $decoded = json_decode((string) $response->getBody(), true);

        return ['status' => $response->getStatusCode(), 'body' => is_array($decoded) ? $decoded : null];
    }
}
