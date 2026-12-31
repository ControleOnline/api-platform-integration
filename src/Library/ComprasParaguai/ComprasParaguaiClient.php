<?php

namespace ControleOnline\Library\ComprasParaguai;

use ControleOnline\Library\Dropshipping\SupplierException;
use ControleOnline\Library\Dropshipping\SupplierTransport;

/**
 * Read-only client of the public Compras Paraguai API (api-platform-integration#576): one endpoint per category
 * ("/<slug>/?page=N", 20 items per page). Prices are the lowest offer among the stores, not the landed cost.
 * No credential is involved; HTTP goes through the SupplierTransport seam (fake in the tests, never real there).
 */
class ComprasParaguaiClient
{
    public const BASE_URL = 'https://api.comprasparaguai.com.br';
    private const LIST_KEYS = ['results', 'resultados', 'items', 'produtos', 'data'];
    private const ATTEMPTS = 3;

    /** @param int $pauseMs wait between pages and base of the retry backoff, so the source is never hammered */
    public function __construct(private readonly SupplierTransport $transport, private readonly string $baseUrl = self::BASE_URL, private readonly int $pauseMs = 300)
    {
    }

    /**
     * Every item of a category, normalized. "ecommerce_br" means the item is delivered in Brazil.
     *
     * @return list<array{id: string, name: string, price_brl: ?float, price_usd: ?float, link: string, store_offers: ?int, delivers_in_brazil: bool, delivery_link: string, thumbnail: string}>
     */
    public function fetchCategory(string $slug, int $maxPages = 200): array
    {
        $slug = self::cleanSlug($slug);
        $items = [];
        $seen = [];
        for ($page = 1; $page <= max(1, $maxPages); $page++) {
            if ($page > 1) {
                usleep($this->pauseMs * 1000);
            }
            $body = $this->get(sprintf('%s/%s/?page=%d', rtrim($this->baseUrl, '/'), $slug, $page));
            $rows = self::rows($body);
            $fresh = 0;
            foreach ($rows as $row) {
                $item = self::normalize($row);
                if ($item === null || isset($seen[$item['id']])) {
                    continue;
                }
                $seen[$item['id']] = true;
                $items[] = $item;
                $fresh++;
            }
            $total = isset($body['total']) && is_numeric($body['total']) ? (int) $body['total'] : null;
            // Stop on an empty/repeated page or when the announced total is reached.
            if ($fresh === 0 || ($total !== null && count($items) >= $total)) {
                break;
            }
        }

        return $items;
    }

    /**
     * Flat list of categories (slug => name) from the tree of /categorias/, for the per-company configuration.
     *
     * @return array<string, string>
     */
    public function fetchCategories(): array
    {
        $body = $this->get(rtrim($this->baseUrl, '/') . '/categorias/');
        $out = [];
        $walk = function (array $nodes) use (&$walk, &$out): void {
            foreach ($nodes as $node) {
                if (!is_array($node)) {
                    continue;
                }
                $link = trim((string) ($node['link'] ?? ''), '/');
                $link = basename($link);
                if (preg_match('/^[a-z0-9][a-z0-9-]*$/', $link) && isset($node['nome'])) {
                    $out[$link] = (string) $node['nome'];
                }
                foreach (['children', 'filhos', 'subcategorias'] as $key) {
                    if (is_array($node[$key] ?? null)) {
                        $walk($node[$key]);
                    }
                }
            }
        };
        $walk(self::rows($body));

        return $out;
    }

    public static function cleanSlug(string $slug): string
    {
        $slug = strtolower(trim($slug, " \t\n\r/"));
        if ($slug === '' || !preg_match('/^[a-z0-9][a-z0-9-]*$/', $slug)) {
            throw new SupplierException('Categoria inválida do Compras Paraguai.');
        }

        return $slug;
    }

    /** @return array<mixed> */
    private function get(string $url): array
    {
        for ($attempt = 1; ; $attempt++) {
            try {
                $response = $this->transport->request('GET', $url, ['Accept' => 'application/json']);
                $failure = $response['status'] === 429 || $response['status'] >= 500
                    ? new SupplierException(sprintf('Compras Paraguai respondeu HTTP %d.', $response['status']))
                    : null;
            } catch (SupplierException $exception) {
                $failure = $exception;
            }
            if ($failure === null) {
                break;
            }
            if ($attempt >= self::ATTEMPTS) {
                throw $failure;
            }
            usleep($this->pauseMs * 1000 * $attempt * 2);
        }
        if ($response['status'] < 200 || $response['status'] >= 300 || !is_array($response['body'])) {
            throw new SupplierException(sprintf('Compras Paraguai respondeu HTTP %d.', $response['status']));
        }

        return $response['body'];
    }

    /** @return list<array<mixed>> */
    private static function rows(array $body): array
    {
        if (array_is_list($body)) {
            return array_values(array_filter($body, 'is_array'));
        }
        foreach (self::LIST_KEYS as $key) {
            if (isset($body[$key]) && is_array($body[$key])) {
                return array_values(array_filter($body[$key], 'is_array'));
            }
        }

        return [];
    }

    private static function normalize(array $row): ?array
    {
        $id = trim((string) ($row['id'] ?? ''));
        if ($id === '') {
            return null;
        }
        $money = static fn (mixed $value): ?float => is_numeric($value) && (float) $value > 0 ? round((float) $value, 2) : null;
        $offers = $row['loja_ofertas'] ?? null;

        return [
            'id' => $id,
            'name' => trim((string) ($row['nome'] ?? '')),
            'price_brl' => $money($row['preco_real'] ?? null),
            'price_usd' => $money($row['preco_dolar'] ?? null),
            'link' => (string) ($row['link'] ?? ''),
            'store_offers' => is_numeric($offers) ? (int) $offers : null,
            'delivers_in_brazil' => filter_var($row['ecommerce_br'] ?? false, FILTER_VALIDATE_BOOLEAN),
            'delivery_link' => (string) ($row['ecommerce_br_link'] ?? ''),
            'thumbnail' => (string) ($row['thumbnail'] ?? ''),
        ];
    }
}
