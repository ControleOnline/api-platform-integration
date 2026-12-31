<?php

declare(strict_types=1);

namespace ControleOnline\Service\WebhookWorker;

use Symfony\Component\HttpFoundation\Request;

/** Processes the `integration` rows a webhook event produced, before the event is deleted from Firebase. */
interface IntegrationRowRunner
{
    /**
     * @param list<int> $rows
     * @param string|null $domain tenant chosen by the handler; null = the one of the request
     * @return array{0: int, 1: string} 200, or DispatchOutcome::PROCESSING_* and an error excerpt
     */
    public function run(Request $request, array $rows, ?string $domain): array;
}
