<?php

namespace ControleOnline\Service\MercadoLivre;

use ControleOnline\Entity\People;
use ControleOnline\Service\Client\MercadoLivreClient;
use ControleOnline\Service\ConfigService;
use ControleOnline\Service\MercadoLivreService;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Asks Mercado Livre who bought each order, 50 orders per call (GET /orders/search), with a pause between calls.
 * Only reads (api-platform-integration#361).
 */
class MercadoLivreOrderBuyerReader
{
    private const PAGE = 50;
    private const WINDOW_DAYS = 30;
    private const MAX_SINGLE = 200;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly MercadoLivreClient $client,
        private readonly ConfigService $configService,
        // Its constructor installs the token refresher on the shared client.
        private readonly MercadoLivreService $mercadoLivreService,
    ) {
    }

    /**
     * @param array<string, string> $orders remote order id => local order date
     * @return array<string, string> remote order id => buyer id. Orders Mercado Livre does not answer are missing.
     */
    public function buyers(int $companyId, array $orders): array
    {
        if ($orders === []) {
            return [];
        }
        $company = $this->entityManager->find(People::class, $companyId);
        $sellerId = $company instanceof People ? trim((string) ($this->configService->getConfig($company, 'mercado-livre-user-id') ?? ''), "\" \n") : '';
        if ($sellerId === '') {
            throw new \InvalidArgumentException('Empresa sem conta do Mercado Livre conectada.');
        }

        return $this->mercadoLivreService->runAsProviderAdmin($company, fn (): array => self::collect(
            $orders,
            fn (array $query): ?array => $this->client->searchOrders($sellerId, $query, $company),
            fn (string $orderId): ?array => $this->client->getOrder($orderId, $company),
            static fn (int $milliseconds) => usleep($milliseconds * 1000),
        ));
    }

    /**
     * @param array<array-key, string> $orders
     * @param callable(array): ?array $search
     * @param callable(string): ?array $single
     * @param callable(int): mixed $pause
     * @return array<array-key, string>
     */
    public static function collect(array $orders, callable $search, callable $single, callable $pause): array
    {
        $found = [];
        $last = (new \DateTimeImmutable(max($orders)))->modify('+1 day');
        $from = (new \DateTimeImmutable(min($orders)))->modify('-1 day');
        while ($from < $last && count($found) < count($orders)) {
            $to = min($from->modify('+' . self::WINDOW_DAYS . ' days'), $last);
            for ($offset = 0, $total = 1; $offset < $total; $offset += self::PAGE) {
                $page = null;
                foreach ([0, 2000, 10000, 30000] as $wait) {
                    $pause($wait);
                    if (is_array($page = $search([
                        'order.date_created.from' => $from->format('Y-m-d\TH:i:s.000P'), 'order.date_created.to' => $to->format('Y-m-d\TH:i:s.000P'),
                        'sort' => 'date_asc', 'limit' => self::PAGE, 'offset' => $offset,
                    ]))) {
                        break;
                    }
                }
                if (!is_array($page)) {
                    throw new \RuntimeException('O Mercado Livre não respondeu à consulta de pedidos. Nada foi alterado; tente de novo mais tarde.');
                }
                $total = (int) ($page['paging']['total'] ?? 0);
                foreach ((array) ($page['results'] ?? []) as $row) {
                    self::note($orders, $found, $row);
                }
                $pause(250);
            }
            $from = $to;
        }
        foreach (array_slice(array_keys(array_diff_key($orders, $found)), 0, self::MAX_SINGLE) as $orderId) {
            self::note($orders, $found, $single((string) $orderId));
            $pause(250);
        }

        return $found;
    }

    private static function note(array $orders, array &$found, mixed $row): void
    {
        $id = is_array($row) ? trim((string) ($row['id'] ?? '')) : '';
        $buyer = is_array($row) && is_array($row['buyer'] ?? null) ? trim((string) ($row['buyer']['id'] ?? '')) : '';
        if ($id !== '' && $buyer !== '' && $buyer !== '0' && isset($orders[$id])) {
            $found[$id] = $buyer;
        }
    }
}
