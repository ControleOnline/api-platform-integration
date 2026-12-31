<?php

declare(strict_types=1);

namespace ControleOnline\Service\WebhookWorker;

/** Classifies the HTTP status returned by a WebhookDispatcher (api-platform-integration#455 / QA of #486). */
final class DispatchOutcome
{
    /** API unreachable (0), throttled or behind a failing proxy: never an attempt of the event. */
    public const TRANSIENT_STATUSES = [0, 429, 502, 503, 504];

    public static function isTransient(int $status): bool
    {
        return in_array($status, self::TRANSIENT_STATUSES, true);
    }

    public static function isSuccess(int $status): bool
    {
        return $status >= 200 && $status < 300;
    }
}
