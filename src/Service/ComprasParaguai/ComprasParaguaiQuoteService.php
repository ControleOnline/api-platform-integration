<?php

namespace ControleOnline\Service\ComprasParaguai;

use ControleOnline\Library\ComprasParaguai\ComprasParaguaiClient;
use ControleOnline\Library\ComprasParaguai\QuoteSplit;
use ControleOnline\Library\Dropshipping\SupplierException;
use ControleOnline\Library\Dropshipping\SupplierTransport;
use ControleOnline\Service\Dropshipping\GuzzleSupplierTransport;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;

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
        private readonly EntityManagerInterface $entityManager,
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
        $last = $this->connection()->fetchOne(
            'SELECT MAX(alter_date) FROM orders WHERE provider_id = ? AND app = ? AND order_type = ?',
            [$companyId, self::APP, self::ORDER_TYPE]
        );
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
                $groups = QuoteSplit::split($client->fetchCategory($slug, $maxPages));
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
        $row = $this->connection()->fetchAssociative(
            'SELECT id, other_informations FROM orders WHERE provider_id = ? AND app = ? AND order_type = ? AND external_code = ? ORDER BY id LIMIT 1',
            [$companyId, self::APP, self::ORDER_TYPE, $code]
        );
        $info = $row ? (json_decode((string) $row['other_informations'], true) ?: []) : [];
        $stored = [];
        foreach ((array) ($info[self::KEY]['items'] ?? []) as $item) {
            if (isset($item['id'])) {
                $stored[(string) $item['id']] = $item;
            }
        }
        $merged = QuoteSplit::merge($stored, $fresh, $now->format('c'));
        $summary = ['items' => count($merged['items']), 'added' => $merged['added'], 'changed' => $merged['changed'], 'removed' => $merged['removed'], 'order_id' => $row ? (int) $row['id'] : null, 'created' => $row === false];
        if ($dryRun) {
            return $summary;
        }
        $info[self::KEY] = [
            'category' => $slug,
            'delivers_in_brazil' => $group === QuoteSplit::DELIVERS,
            'name' => QuoteSplit::label($slug, $group),
            'refreshed_at' => $now->format('c'),
            'items' => array_values($merged['items']),
        ];
        $json = json_encode($info, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
        $date = $now->format('Y-m-d H:i:s');
        if ($row) {
            $this->connection()->update('orders', ['other_informations' => $json, 'alter_date' => $date], ['id' => (int) $row['id']]);
        } else {
            $this->connection()->insert('orders', [
                'provider_id' => $companyId, 'client_id' => $companyId, 'app' => self::APP, 'order_type' => self::ORDER_TYPE,
                'external_code' => $code, 'price' => 0, 'order_date' => $date, 'alter_date' => $date, 'other_informations' => $json,
            ]);
            $summary['order_id'] = (int) $this->connection()->lastInsertId();
        }

        return $summary;
    }

    private function connection(): Connection
    {
        return $this->entityManager->getConnection();
    }
}
