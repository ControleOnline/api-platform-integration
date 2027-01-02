<?php

namespace ControleOnline\Service\PriceIntelligence;

use ControleOnline\Library\PriceIntelligence\CompetitorSource;
use ControleOnline\Library\PriceIntelligence\CompetitorSourceException;

/**
 * Competitor prices kept as orders of type "competitor_price" (api-platform-integration#604): one order per company and
 * channel, one item per supplier item or own product ("ref"). Collected from a CompetitorSource or typed by the user.
 */
class CompetitorPriceService
{
    public const KEY = 'competitor_prices';

    public function __construct(private readonly OrderQuoteStore $store)
    {
    }

    public static function app(string $channel): string
    {
        return 'Competitor:' . $channel;
    }

    /** @return array<string, array<string, mixed>> ref => price of a channel */
    public function prices(int $companyId, string $channel): array
    {
        $row = $this->store->find($companyId, self::app($channel), OrderQuoteStore::TYPE_COMPETITOR, 'comp-' . $channel);
        $items = [];
        foreach ((array) ($row['info'][self::KEY]['items'] ?? []) as $item) {
            $items[(string) $item['ref']] = $item;
        }

        return $items;
    }

    /** @return array<string, array<string, array<string, mixed>>> channel => ref => price */
    public function all(int $companyId, array $settings): array
    {
        $out = [];
        foreach (array_keys($settings['channels']) as $channel) {
            $out[$channel] = $this->prices($companyId, $channel);
        }

        return $out;
    }

    /**
     * Price typed on the screen (channels without an automatic source, like Shopee).
     *
     * @param array{price: float, title?: ?string, url?: ?string, seller?: ?string} $entry
     */
    public function record(int $companyId, string $channel, string $ref, array $entry, ?\DateTimeImmutable $now = null): void
    {
        $now ??= new \DateTimeImmutable();
        $items = $this->prices($companyId, $channel);
        $items[$ref] = [
            'ref' => $ref,
            'price' => round((float) $entry['price'], 2),
            'title' => $entry['title'] ?? null,
            'url' => $entry['url'] ?? null,
            'seller' => $entry['seller'] ?? null,
            'offers' => null,
            'manual' => true,
            'previous_price' => $items[$ref]['price'] ?? null,
            'collected_at' => $now->format('c'),
        ];
        $this->save($companyId, $channel, $items, $now);
    }

    /**
     * Reads the source for the supplier items never read or read longest ago, at most max_items_per_run.
     *
     * @param list<array<string, mixed>> $supplierItems
     * @return array{channel: string, read: int, priced: int, errors: int, stopped: ?string, dry_run: bool}
     */
    public function collect(int $companyId, CompetitorSource $source, array $supplierItems, array $settings, bool $dryRun = true, ?\DateTimeImmutable $now = null, ?int $deadline = null): array
    {
        $now ??= new \DateTimeImmutable();
        $channel = $source->channel();
        $config = $settings['channels'][$channel];
        $items = $this->prices($companyId, $channel);
        $dueBefore = $now->getTimestamp() - $settings['interval_days'] * 86400;
        $due = [];
        foreach ($supplierItems as $item) {
            $stored = $items[$item['ref']] ?? null;
            $read = isset($stored['checked_at']) || isset($stored['collected_at']) ? strtotime((string) ($stored['checked_at'] ?? $stored['collected_at'])) : 0;
            if ($item['name'] !== '' && $read <= $dueBefore) {
                $due[] = [$read, $item];
            }
        }
        usort($due, static fn (array $a, array $b): int => $a[0] <=> $b[0]);

        $registered = array_column($config['competitors'], 'name', 'seller_id');
        unset($registered['']);
        $summary = ['channel' => $channel, 'read' => 0, 'priced' => 0, 'errors' => 0, 'stopped' => null, 'dry_run' => $dryRun];
        foreach (array_slice($due, 0, $settings['max_items_per_run']) as [, $item]) {
            if ($deadline !== null && time() >= $deadline) {
                $summary['stopped'] = 'time';
                break;
            }
            try {
                $offers = $source->offers($companyId, $item['name']);
            } catch (CompetitorSourceException $exception) {
                $summary['errors']++;
                if ($exception->stopRun) {
                    $summary['stopped'] = $exception->getMessage();
                    break;
                }
                continue;
            }
            $summary['read']++;
            // The company's own listings are not competitors (own products are read too, #604).
            $own = (array) ($item['own_items'] ?? []);
            if ($own !== []) {
                $offers = array_values(array_filter($offers, static fn (array $o): bool => !in_array((string) ($o['item'] ?? ''), $own, true)));
            }
            if ($config['only_registered'] && $registered !== []) {
                $offers = array_values(array_filter($offers, static fn (array $o): bool => isset($registered[$o['seller']])));
            }
            usort($offers, static fn (array $a, array $b): int => $a['price'] <=> $b['price']);
            $cheapest = $offers[0] ?? null;
            $previous = $items[$item['ref']] ?? null;
            // A price typed by the user is not erased by a search that found nothing.
            if ($cheapest === null && !empty($previous['manual'])) {
                $items[$item['ref']]['checked_at'] = $now->format('c');
                continue;
            }
            $summary['priced'] += $cheapest === null ? 0 : 1;
            $items[$item['ref']] = [
                'ref' => $item['ref'],
                'price' => $cheapest['price'] ?? null,
                'title' => $cheapest['title'] ?? null,
                'url' => $cheapest['url'] ?? null,
                'seller' => $cheapest === null ? null : ($registered[$cheapest['seller']] ?? $cheapest['seller']),
                'offers' => count($offers),
                'manual' => false,
                'previous_price' => $previous['price'] ?? null,
                'collected_at' => $now->format('c'),
            ];
        }
        if (!$dryRun && ($summary['read'] > 0)) {
            $this->save($companyId, $channel, $items, $now);
        }

        return $summary;
    }

    /** @param array<string, array<string, mixed>> $items */
    private function save(int $companyId, string $channel, array $items, \DateTimeImmutable $now): void
    {
        $this->store->save($companyId, self::app($channel), OrderQuoteStore::TYPE_COMPETITOR, 'comp-' . $channel, self::KEY, [
            'channel' => $channel,
            'refreshed_at' => $now->format('c'),
            'items' => array_values($items),
        ], $now);
    }
}
