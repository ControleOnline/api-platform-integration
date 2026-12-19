<?php

namespace ControleOnline\Service;

use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Saved notification preferences of the recipient, read by the real senders
 * (api-platform-integration#375, ui-common#243).
 *
 * Single place that loads extra_data context "notifications", field
 * "notificationPreferences" per People, in one query per batch, cached for the
 * request / messenger message (ResetInterface clears it between them).
 * A person without saved preferences gets everything enabled, and a read
 * failure also falls back to enabled: a broken read must never silence alerts.
 */
class NotificationRecipientPreferencesService implements ResetInterface
{
    public const EXTRA_DATA_CONTEXT = 'notifications';
    public const EXTRA_DATA_FIELD = 'notificationPreferences';

    /** @var array<int, array> peopleId => stored preferences ([] = none saved) */
    private array $cache = [];

    public function __construct(
        private EntityManagerInterface $manager,
        private ?LoggerInterface $logger = null,
    ) {}

    public function isEnabled(int $peopleId, string $type, string $channel): bool
    {
        if ($peopleId <= 0) {
            return true;
        }
        $this->load([$peopleId]);

        return NotificationPreferencesService::isChannelEnabled($this->cache[$peopleId] ?? [], $type, $channel);
    }

    /**
     * Recipients that still want this type on this channel, original order kept.
     *
     * @param list<int|string> $peopleIds
     * @return list<int>
     */
    public function filterPeople(array $peopleIds, string $type, string $channel): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $peopleIds), static fn (int $id): bool => $id > 0)));
        $this->load($ids);

        return array_values(array_filter(
            $ids,
            fn (int $id): bool => NotificationPreferencesService::isChannelEnabled($this->cache[$id] ?? [], $type, $channel),
        ));
    }

    public function reset(): void
    {
        $this->cache = [];
    }

    /** @param list<int> $peopleIds */
    private function load(array $peopleIds): void
    {
        $missing = array_values(array_filter($peopleIds, fn (int $id): bool => $id > 0 && !array_key_exists($id, $this->cache)));
        if ($missing === []) {
            return;
        }
        foreach ($missing as $id) {
            $this->cache[$id] = [];
        }

        try {
            $placeholders = implode(', ', array_fill(0, count($missing), '?'));
            $rows = $this->manager->getConnection()->fetchAllAssociative(
                "SELECT ed.entity_id, ed.data_value
                   FROM extra_data ed
                   INNER JOIN extra_fields ef ON ef.id = ed.extra_fields_id
                  WHERE ef.context = ? AND ef.field_name = ? AND ed.entity_name = 'People'
                    AND ed.entity_id IN ($placeholders)
                  ORDER BY ed.id ASC",
                [self::EXTRA_DATA_CONTEXT, self::EXTRA_DATA_FIELD, ...array_map('strval', $missing)],
            );
        } catch (\Throwable $e) {
            $this->logger?->warning('Unable to read notification preferences; sending with defaults.', [
                'peopleIds' => $missing,
                'error' => $e->getMessage(),
            ]);

            return;
        }

        // Newest row wins when a person somehow has more than one.
        foreach ($rows as $row) {
            $decoded = json_decode((string) ($row['data_value'] ?? ''), true);
            $this->cache[(int) $row['entity_id']] = is_array($decoded) ? $decoded : [];
        }
    }
}
