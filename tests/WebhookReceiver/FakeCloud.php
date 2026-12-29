<?php

declare(strict_types=1);

namespace ControleOnline\Integration\Tests\WebhookReceiver;

use ControleOnline\Service\WebhookWorker\BatchProcessor;
use ControleOnline\Service\WebhookWorker\ConsolidationStore;
use ControleOnline\Service\WebhookWorker\KernelWebhookDispatcher;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use WebhookReceiver\Firestore as ReceiverFirestore;
use WebhookWorker\Worker;

require_once __DIR__ . '/../../webhook-receiver/src/Firestore.php';
require_once __DIR__ . '/../../webhook-receiver/src/Receiver.php';
require_once __DIR__ . '/../../webhook-worker/src/bootstrap.php';

/**
 * Firestore REST and the API batch endpoint in memory, so the whole chain runs for real:
 * receiver document encoding -> worker -> BatchProcessor -> handler -> answer applied to Firestore.
 */
final class FakeCloud
{
    public const API = 'https://api.controleonline.com';
    public const TOKEN = 'worker-token-0123456789-0123456789';

    /** @var array<string, array<string, mixed>> "provider/id" => typed fields */
    public array $documents = [];
    public int $apiStatus = 200;
    public int $batches = 0;

    public function __construct(private readonly HttpKernelInterface $kernel, private readonly ConsolidationStore $store)
    {
    }

    public function write(string $provider, string $id, array $document): void
    {
        $this->documents["$provider/$id"] ??= json_decode((string) json_encode(ReceiverFirestore::fields($document)), true);
    }

    public function worker(): Worker
    {
        $env = static fn (string $name): string => [
            'WEBHOOK_API_URL' => self::API,
            'WEBHOOK_WORKER_TOKEN' => self::TOKEN,
            'FIRESTORE_PROJECT' => 'p',
        ][$name] ?? '';

        return \WebhookWorker\build($env, $this->http(...));
    }

    public function http(string $method, string $url, string $body, array $headers, int $timeout): array
    {
        if (str_starts_with($url, 'http://metadata.google.internal/')) {
            return [200, '{"access_token":"t","expires_in":3600}'];
        }
        if ($url === self::API . '/webhook/internal/v1/batch') {
            if ($this->apiStatus !== 200) {
                return [$this->apiStatus, ''];
            }
            ++$this->batches;
            $events = json_decode($body, true)['events'];

            return [200, (string) json_encode((new BatchProcessor($this->store))->process($events, new KernelWebhookDispatcher($this->kernel, self::API), static function (): void {
            }))];
        }
        if (str_ends_with($url, 'documents:runQuery')) {
            $rows = [];
            foreach (array_slice($this->documents, 0, json_decode($body, true)['structuredQuery']['limit'], true) as $key => $fields) {
                $rows[] = ['document' => self::document($key, $fields)];
            }

            return [200, (string) json_encode($rows)];
        }
        preg_match('#/documents/webhooks/([^/]+)/events/([^?]+)#', $url, $m);
        $key = $m[1] . '/' . $m[2];
        if (!isset($this->documents[$key])) {
            return [404, '{}'];
        }
        if ($method === 'DELETE') {
            unset($this->documents[$key]);

            return [200, '{}'];
        }
        if ($method === 'PATCH') {
            $this->documents[$key] = json_decode($body, true)['fields'] + $this->documents[$key];
        }

        return [200, (string) json_encode(self::document($key, $this->documents[$key]))];
    }

    private static function document(string $key, array $fields): array
    {
        [$provider, $id] = explode('/', $key, 2);

        return ['name' => "projects/p/databases/(default)/documents/webhooks/$provider/events/$id", 'fields' => $fields];
    }
}
