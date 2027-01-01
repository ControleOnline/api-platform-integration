<?php

namespace ControleOnline\Service\PriceIntelligence;

use ControleOnline\Entity\People;
use ControleOnline\Library\PriceIntelligence\CompetitorSource;
use ControleOnline\Library\PriceIntelligence\CompetitorSourceException;
use ControleOnline\Library\PriceIntelligence\IntelligenceSettings;
use ControleOnline\Library\PriceIntelligence\ProductMatcher;
use ControleOnline\Service\Client\MercadoLivreClient;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Competitor prices of Mercado Livre from the official API, with the company's own token: catalog search
 * (GET /products/search) and the offers of each matching catalog product (GET /products/{id}/items). Only products in
 * the catalog are covered; the open listing search of the site is not available to applications.
 */
class MercadoLivreCompetitorSource implements CompetitorSource
{
    private const MAX_PRODUCTS = 3;
    private const PAUSE_MICROSECONDS = 250000;

    public function __construct(
        private readonly MercadoLivreClient $client,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    public function channel(): string
    {
        return IntelligenceSettings::CHANNEL_MERCADO_LIVRE;
    }

    public function offers(int $companyId, string $name): array
    {
        $company = $this->entityManager->find(People::class, $companyId);
        if (!$company instanceof People) {
            throw new CompetitorSourceException('company_not_found', true);
        }
        $search = $this->get('/products/search', ['status' => 'active', 'site_id' => 'MLB', 'q' => mb_substr($name, 0, 120), 'limit' => 10], $company);
        $offers = [];
        $read = 0;
        foreach ((array) ($search['results'] ?? []) as $product) {
            $id = (string) ($product['id'] ?? '');
            $title = (string) ($product['name'] ?? '');
            if ($id === '' || !ProductMatcher::matches($name, $title)) {
                continue;
            }
            $items = $this->get('/products/' . rawurlencode($id) . '/items', ['limit' => 50], $company, true);
            foreach ((array) ($items['results'] ?? []) as $offer) {
                if (!is_numeric($offer['price'] ?? null) || (float) $offer['price'] <= 0 || ($offer['condition'] ?? 'new') !== 'new') {
                    continue;
                }
                $offers[] = [
                    'title' => $title,
                    'price' => round((float) $offer['price'], 2),
                    'seller' => (string) ($offer['seller_id'] ?? ''),
                    'item' => (string) ($offer['item_id'] ?? ''),
                    'url' => 'https://www.mercadolivre.com.br/p/' . $id,
                ];
            }
            if (++$read >= self::MAX_PRODUCTS) {
                break;
            }
        }

        return $offers;
    }

    private function get(string $path, array $query, People $company, bool $allowNotFound = false): array
    {
        usleep(self::PAUSE_MICROSECONDS);
        $body = $this->client->requestApi('GET', $path, ['query' => $query], $company);
        if ($body !== null) {
            return $body;
        }
        $status = (int) ($this->client->getLastError()['status'] ?? 0);
        if ($status === 404 && $allowNotFound) {
            return [];
        }

        // Token, permission and rate limit problems would repeat on every item: stop the run.
        throw new CompetitorSourceException('mercadolivre_http_' . $status, in_array($status, [401, 403, 429], true));
    }
}
