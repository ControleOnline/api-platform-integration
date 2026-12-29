<?php

namespace ControleOnline\Service\RealtimeFirebase;

use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;

/** Minimal Realtime Database REST API, authenticated with the service account. */
class RealtimeDatabaseClient
{
    public function __construct(
        private FirebaseMessagingAccount $account,
        private ?ClientInterface $http = null,
    ) {}

    /** Multi-location update: keys are child paths of $path, a null value removes the child. */
    public function update(string $path, array $children, float $timeout = 3): void
    {
        $this->request('PATCH', $path, ['print' => 'silent'], $timeout, $children);
    }

    public function get(string $path, array $query = [], float $timeout = 15): mixed
    {
        return json_decode($this->request('GET', $path, $query, $timeout), true);
    }

    private function request(string $method, string $path, array $query, float $timeout, ?array $body = null): string
    {
        $segments = $path === '' ? '' : implode('/', array_map('rawurlencode', explode('/', $path)));
        $options = [
            'headers' => ['Authorization' => 'Bearer ' . $this->account->accessToken()],
            'query' => $query,
            'timeout' => $timeout,
            'connect_timeout' => 2,
        ];
        if ($body !== null) {
            $options['json'] = $body;
        }
        $this->http ??= new Client();

        return (string) $this->http
            ->request($method, $this->account->databaseUrl() . '/' . $segments . '.json', $options)
            ->getBody();
    }
}
