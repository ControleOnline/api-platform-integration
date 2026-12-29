<?php

declare(strict_types=1);

namespace ControleOnline\Service\WebhookWorker;

/** Runs the current handler of a stored event (the same code that used to receive it). */
interface WebhookDispatcher
{
    /**
     * @param array<string, mixed> $event stored document (method, path, query, headers, body, bodyEncoding)
     * @return array{0: int, 1: string} HTTP status of the handler (0 = could not run) and an error excerpt
     */
    public function dispatch(string $id, array $event): array;
}
