<?php

declare(strict_types=1);

namespace WebhookReceiver;

/**
 * Local-disk shock absorber for the rare moment Firestore (or the network) is unreachable: one JSON
 * file per event in a directory outside the docroot, drained to Firestore by bin/drain-spool.php (cron).
 * It replaces a Redis/Memcached buffer: durable (a file survives a restart), nothing to install.
 */
final class Spool
{
    public function __construct(private readonly string $dir)
    {
    }

    /** @param array<string, mixed> $document */
    public function put(string $provider, string $id, array $document): void
    {
        if (!is_dir($this->dir) && !@mkdir($this->dir, 0700, true) && !is_dir($this->dir)) {
            throw new \RuntimeException('spool directory not writable');
        }
        $file = $this->dir . '/' . $provider . '__' . $id . '.json';
        $tmp = $file . '.tmp';
        if (false === file_put_contents($tmp, json_encode(['provider' => $provider, 'id' => $id, 'document' => $document]), LOCK_EX) || !rename($tmp, $file)) {
            throw new \RuntimeException('spool write failed');
        }
    }

    /** @param \Closure(string, string, array): void $store @return int events drained */
    public function drain(\Closure $store, int $limit = 200, ?string $provider = null): int
    {
        $count = 0;
        foreach (glob($this->dir . '/' . ($provider === null ? '' : $provider . '__') . '*.json') ?: [] as $file) {
            if ($count >= $limit) {
                break;
            }
            $event = json_decode((string) @file_get_contents($file), true);
            if (!is_array($event) || !isset($event['provider'], $event['id'], $event['document'])) {
                continue;
            }
            $store($event['provider'], $event['id'], $event['document']);
            // Another request may have sent the same file: the document id makes it the same write.
            @unlink($file);
            ++$count;
        }

        return $count;
    }
}
