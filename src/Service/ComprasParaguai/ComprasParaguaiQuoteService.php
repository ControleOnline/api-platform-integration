<?php

namespace ControleOnline\Service\ComprasParaguai;

use ControleOnline\Library\ComprasParaguai\ComprasParaguaiClient;
use ControleOnline\Library\ComprasParaguai\QuoteSplit;
use ControleOnline\Library\Dropshipping\SupplierException;
use ControleOnline\Library\Dropshipping\SupplierTransport;
use ControleOnline\Service\Dropshipping\GuzzleSupplierTransport;
use ControleOnline\Service\PriceIntelligence\OrderQuoteStore;

/**
 * Compras Paraguai cost quotes (api-platform-integration#576). Per company and configured category it keeps TWO quote
 * orders (orders.order_type = 'quote', app = 'ComprasParaguai'): items delivered in Brazil and items that are not.
 * The items (supplier id, name, BRL/USD price, link, previous price) live in orders.other_informations; no catalog
 * product is created. Idempotent: the quote is found by (provider, app, order_type, external_code) and updated in place.
 *
 * Company settings (config "comprasparaguai-quotes", read by ComprasParaguaiSettings; JSON): {"enabled": true, "categories": ["caixa-de-som"],
 * "interval_days": 7, "max_pages": 200}.
 */
class ComprasParaguaiQuoteService
{
    public const APP = 'ComprasParaguai';
    public const ORDER_TYPE = 'quote';
    public const KEY = 'comprasparaguai';

    public function __construct(
        private readonly OrderQuoteStore $store,
        private readonly GuzzleSupplierTransport $transport,
    ) {
    }

    /** @return list<string> */
    public static function categoriesOf(array $settings): array
    {
        $slugs = [];
        foreach ((array) ($settings['categories'] ?? []) as $slug) {
            $slugs[] = ComprasParaguaiClient::cleanSlug((string) $slug);
        }

        return array_values(array_unique($slugs));
    }

    /** True when the company is enabled and its refresh interval has elapsed (or it never ran). */
    public function isDue(int $companyId, array $settings, ?\DateTimeInterface $now = null): bool
    {
        if (empty($settings['enabled']) || self::categoriesOf($settings) === []) {
            return false;
        }
        $last = $this->store->lastUpdate($companyId, self::APP, self::ORDER_TYPE);
        if (!$last) {
            return true;
        }
        $days = max(1, (int) ($settings['interval_days'] ?? 7));

        return (($now ?? new \DateTimeImmutable())->getTimestamp() - (strtotime((string) $last) ?: 0)) >= $days * 86400;
    }

    /**
     * @param list<string>|null $categories overrides the configured categories (command --category)
     * @return array{dry_run: bool, categories: array<string, array<string, mixed>>}
     */
    public function sync(int $companyId, array $settings, bool $dryRun = true, ?array $categories = null, ?SupplierTransport $transport = null, ?\DateTimeImmutable $now = null): array
    {
        $slugs = $categories !== null ? self::categoriesOf(['categories' => $categories]) : self::categoriesOf($settings);
        if ($slugs === []) {
            throw new SupplierException('Nenhuma categoria do Compras Paraguai configurada para a empresa.');
        }
        $client = new ComprasParaguaiClient($transport ?? $this->transport);
        $maxPages = max(1, (int) ($settings['max_pages'] ?? 200));
        $now ??= new \DateTimeImmutable();
        $result = [];
        foreach ($slugs as $slug) {
            try {
                $items = $client->fetchCategory($slug, $maxPages);
                // No item at all is a reading problem (or a wrong category), never a reason to empty the quotes.
                if ($items === []) {
                    throw new SupplierException('A categoria voltou sem produtos; orçamentos anteriores mantidos.');
                }
                $groups = QuoteSplit::split($items);
            } catch (SupplierException $exception) {
                // One failing category must not stop (or wipe) the others.
                $result[$slug] = ['error' => $exception->getMessage()];
                continue;
            }
            foreach ($groups as $group => $fresh) {
                $result[$slug][$group] = $this->upsertQuote($companyId, $slug, $group, $fresh, $dryRun, $now);
            }
        }

        return ['dry_run' => $dryRun, 'categories' => $result];
    }

    /** @return array{items: int, added: int, changed: int, removed: int, order_id: ?int, created: bool} */
    private function upsertQuote(int $companyId, string $slug, string $group, array $fresh, bool $dryRun, \DateTimeImmutable $now): array
    {
        $code = QuoteSplit::externalCode($slug, $group);
        $row = $this->store->find($companyId, self::APP, self::ORDER_TYPE, $code);
        $info = $row['info'] ?? [];
        $stored = [];
        foreach ((array) ($info[self::KEY]['items'] ?? []) as $item) {
            if (isset($item['id'])) {
                $stored[(string) $item['id']] = $item;
            }
        }
        $merged = QuoteSplit::merge($stored, $fresh, $now->format('c'));
        $summary = ['items' => count($merged['items']), 'added' => $merged['added'], 'changed' => $merged['changed'], 'removed' => $merged['removed'], 'order_id' => $row['id'] ?? null, 'created' => $row === null];
        if ($dryRun) {
            return $summary;
        }
        $summary['order_id'] = $this->store->save($companyId, self::APP, self::ORDER_TYPE, $code, self::KEY, [
            'category' => $slug,
            'delivers_in_brazil' => $group === QuoteSplit::DELIVERS,
            'name' => QuoteSplit::label($slug, $group),
            'refreshed_at' => $now->format('c'),
            'items' => array_values($merged['items']),
        ], $now);

        return $summary;
    }
}
