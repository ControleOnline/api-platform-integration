<?php

declare(strict_types=1);

namespace ControleOnline\Service\WebhookWorker;

/**
 * Environment of the webhook worker (api-platform-integration#455). Values live in the host env
 * (credentials in TeamPass), never in the repository.
 */
final class WorkerEnv
{
    public static function get(string $name): string
    {
        $value = $_ENV[$name] ?? $_SERVER[$name] ?? getenv($name);

        return is_string($value) ? trim($value) : '';
    }

    public static function enabled(string $name): bool
    {
        return in_array(strtolower(self::get($name)), ['1', 'true', 'yes', 'on'], true);
    }
}
