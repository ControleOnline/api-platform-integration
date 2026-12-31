<?php

declare(strict_types=1);

namespace WebhookWorker;

/**
 * Each integration has its own Firebase project, so one that stops (quota, credential, outage) never holds the
 * others. For the provider "ifood": FIRESTORE_PROJECT_IFOOD and FIRESTORE_CREDENTIALS_IFOOD (empty on Google, where
 * the identity of the service is used). A provider without its own project uses FIRESTORE_PROJECT and
 * FIRESTORE_CREDENTIALS.
 */
final class Queues
{
    /** @var array<string, Firestore> */
    private array $queues = [];

    public function __construct(private readonly \Closure $env, private readonly \Closure $http)
    {
    }

    public function of(string $provider): Firestore
    {
        $suffix = '_' . strtoupper($provider);
        $own = $provider !== '' && ($this->env)('FIRESTORE_PROJECT' . $suffix) !== '';

        return $this->queues[$own ? $provider : ''] ??= new Firestore(
            $own
                ? fn (string $name): string => ($this->env)(in_array($name, ['FIRESTORE_PROJECT', 'FIRESTORE_CREDENTIALS'], true) ? $name . $suffix : $name)
                : $this->env,
            $this->http,
        );
    }
}
