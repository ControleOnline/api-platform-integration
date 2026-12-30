<?php

declare(strict_types=1);

namespace ControleOnline\Service\Fiscal;

use ControleOnline\Entity\People;
use ControleOnline\Service\ExtraDataService;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/**
 * Where the product NCM lives and how it is filled/propagated (api-platform-integration#611).
 *
 * Storage: the product has no NCM column; it is kept in extra_data (context "Fiscal", entity Product, field "ncm",
 * source "nfe" | "mercadolivre" | "operator"). A divergence between purchase NF-e and Mercado Livre is kept as
 * field "ncm_review" ("nfe:<ncm>;ml:<ncm>"), never as the NCM.
 *
 * Sources, in order: the purchase NF-e (invoice_tax of the company issued by someone else, items linked to the
 * product by supplier code in product_people or by GTIN/EAN in product_barcode), then the Mercado Livre listing.
 */
class ProductNcmService
{
    public const CONTEXT = 'Fiscal';
    public const FIELD = 'ncm';
    public const FIELD_REVIEW = 'ncm_review';

    /** @param iterable<NcmChannelInterface> $channels */
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly ExtraDataService $extraData,
        private readonly MercadoLivreNcmChannel $mercadoLivre,
        #[AutowireIterator('controleonline.ncm_channel')]
        private readonly iterable $channels = [],
    ) {
    }

    /** @return list<NcmChannelInterface> */
    public function channels(): array
    {
        return array_values(is_array($this->channels) ? $this->channels : iterator_to_array($this->channels, false));
    }

    /**
     * Report of the products without NCM. Writes only when $apply is true.
     *
     * @return array<string, mixed>
     */
    public function sync(People $company, string $source, bool $apply, ?int $limit = null): array
    {
        $companyId = (int) $company->getId();
        $products = $this->products($companyId);
        $ncms = $this->storedNcms($companyId);
        $purchase = in_array(NcmRules::SOURCE_PURCHASE, explode(',', $source), true) ? $this->purchaseIndex($companyId) : ['notes' => 0, 'items' => 0, 'supplier' => [], 'gtin' => []];
        $links = $this->mercadoLivre->listings($company);
        $useMl = in_array(NcmRules::SOURCE_ML, explode(',', $source), true);

        $groups = [
            NcmRules::GROUP_FILLED_PURCHASE => [], NcmRules::GROUP_FILLED_ML => [],
            NcmRules::GROUP_DIVERGENT => [], NcmRules::GROUP_NO_SOURCE => [], NcmRules::GROUP_ALREADY_SET => [],
        ];
        $mlRead = 0;
        foreach ($products as $product) {
            $id = (int) $product['id'];
            if (isset($ncms[$id])) {
                $groups[NcmRules::GROUP_ALREADY_SET][] = ['product_id' => $id, 'sku' => $product['sku'], 'ncm' => $ncms[$id]];
                continue;
            }
            $fromPurchase = NcmRules::purchaseNcm($id, $purchase, $this->supplierSkus($companyId)[$id] ?? [], $this->barcodes($companyId)[$id] ?? []);
            $mlNcm = null;
            if ($useMl && isset($links[$id]) && ($limit === null || $mlRead < $limit)) {
                $mlRead++;
                $mlNcm = $this->mercadoLivre->remoteNcm($company, $id, $links[$id], (string) $product['sku']);
            }
            $decision = NcmRules::decide($fromPurchase, $mlNcm, $source);
            $row = ['product_id' => $id, 'sku' => $product['sku'], 'product' => $product['product'], 'ncm' => $decision['ncm'], 'purchase' => $fromPurchase, 'ml' => $mlNcm, 'listing' => $links[$id] ?? null];
            $groups[$decision['group']][] = $row;
            if (!$apply) {
                continue;
            }
            if ($decision['group'] === NcmRules::GROUP_FILLED_PURCHASE) {
                $this->store($id, (string) $decision['ncm'], 'nfe');
            } elseif ($decision['group'] === NcmRules::GROUP_FILLED_ML) {
                $this->store($id, (string) $decision['ncm'], 'mercadolivre');
            } elseif ($decision['group'] === NcmRules::GROUP_DIVERGENT) {
                $this->extraData->upsertExtraDataValue(self::CONTEXT, 'Product', $id, self::FIELD_REVIEW, 'nfe:' . $fromPurchase . ';ml:' . $mlNcm, 'text', 'review');
            }
        }

        return [
            'dry_run' => !$apply,
            'source' => $source,
            'products' => count($products),
            'purchase_notes' => $purchase['notes'],
            'purchase_items' => $purchase['items'],
            'ml_listings_read' => $mlRead,
            'counts' => array_map('count', $groups),
            'groups' => $groups,
        ];
    }

    public function store(int $productId, string $ncm, string $source): void
    {
        $this->extraData->upsertExtraDataValue(self::CONTEXT, 'Product', $productId, self::FIELD, $ncm, 'text', $source);
    }

    /**
     * Resolves one product of the review list: stores the NCM approved by the operator (source "operator") and
     * clears "ncm_review", so the propagation stops skipping it.
     *
     * @return array{status: string, product_id: int, ncm?: string, review?: string, message?: string}
     */
    public function approveReview(int $companyId, int $productId, ?string $ncm, ?string $accept, bool $apply): array
    {
        $review = $this->reviewList($companyId)[$productId] ?? null;
        if ($review === null) {
            return ['status' => 'not_in_review', 'product_id' => $productId, 'message' => 'Produto não está na lista de revisão desta empresa.'];
        }
        $approved = NcmRules::resolveReview($review, $ncm, $accept);
        if ($approved === null) {
            return ['status' => 'invalid', 'product_id' => $productId, 'review' => $review, 'message' => 'Informe --ncm com 8 dígitos ou --accept=nfe|ml (se os dois, iguais).'];
        }
        if (!$apply) {
            return ['status' => 'would_approve', 'product_id' => $productId, 'ncm' => $approved, 'review' => $review];
        }
        $this->store($productId, $approved, 'operator');
        $this->clearReview($productId);

        return ['status' => 'approved', 'product_id' => $productId, 'ncm' => $approved, 'review' => $review];
    }

    /** Removes the review flag of a product (upsertExtraDataValue ignores empty values, so it cannot clear it). */
    public function clearReview(int $productId): void
    {
        $this->connection()->executeStatement(
            "DELETE de FROM extra_data de JOIN extra_fields ef ON ef.id = de.extra_fields_id
              WHERE ef.context = :context AND ef.field_name = :field AND de.entity_name = 'Product' AND de.entity_id = :id",
            ['context' => self::CONTEXT, 'field' => self::FIELD_REVIEW, 'id' => $productId]
        );
    }

    /** NCM stored in the ERP: product id => ncm. @return array<int, string> */
    public function storedNcms(int $companyId): array
    {
        return $this->fieldValues($companyId, self::FIELD);
    }

    /** @return array<int, string> */
    public function reviewList(int $companyId): array
    {
        return $this->fieldValues($companyId, self::FIELD_REVIEW);
    }

    /** NCM last sent to a channel: product id => ncm. @return array<int, string> */
    public function pushedNcms(int $companyId, string $channel): array
    {
        return $this->fieldValues($companyId, 'ncm_pushed_' . $channel);
    }

    public function markPushed(int $productId, string $channel, string $ncm): void
    {
        $this->extraData->upsertExtraDataValue(self::CONTEXT, 'Product', $productId, 'ncm_pushed_' . $channel, $ncm, 'text', $channel);
    }

    /** @return list<array{id: int, sku: string, product: string}> */
    public function products(int $companyId): array
    {
        $rows = $this->connection()->fetchAllAssociative('SELECT id, sku, product FROM product WHERE company_id = :c AND active = 1 ORDER BY id', ['c' => $companyId]);

        return array_map(static fn (array $r): array => ['id' => (int) $r['id'], 'sku' => (string) $r['sku'], 'product' => (string) $r['product']], $rows);
    }

    /**
     * Purchase items of the company: NCM by supplier code (per supplier) and by GTIN; the most recent note wins.
     *
     * @return array{notes: int, items: int, supplier: array<string, string>, gtin: array<string, string>}
     */
    public function purchaseIndex(int $companyId): array
    {
        $notes = $this->connection()->fetchAllAssociative(
            'SELECT id, issuer_id, file_id FROM invoice_tax WHERE company_id = :c AND file_id IS NOT NULL AND (issuer_id IS NULL OR issuer_id <> :c) ORDER BY id ASC',
            ['c' => $companyId]
        );
        $index = ['notes' => 0, 'items' => 0, 'supplier' => [], 'gtin' => []];
        foreach ($notes as $note) {
            $content = $this->connection()->fetchOne('SELECT content FROM files WHERE id = :id', ['id' => (int) $note['file_id']]);
            $items = is_string($content) ? NcmRules::purchaseItems($content) : [];
            if ($items === []) {
                continue;
            }
            $index['notes']++;
            foreach ($items as $item) {
                $index['items']++;
                if ($item['ncm'] === null) {
                    continue;
                }
                if ($item['cProd'] !== '' && $note['issuer_id'] !== null) {
                    $index['supplier'][(int) $note['issuer_id'] . '|' . $item['cProd']] = $item['ncm'];
                }
                if ($item['gtin'] !== '') {
                    $index['gtin'][NcmRules::gtinKey($item['gtin'])] = $item['ncm'];
                }
            }
        }

        return $index;
    }

    /** @return array<int, list<string>> */
    private function supplierSkus(int $companyId): array
    {
        static $cache = [];
        if (!isset($cache[$companyId])) {
            $out = [];
            foreach ($this->connection()->fetchAllAssociative(
                "SELECT pp.product_id, pp.people_id, pp.supplier_sku FROM product_people pp JOIN product p ON p.id = pp.product_id
                  WHERE p.company_id = :c AND pp.role = 'supplier' AND pp.supplier_sku IS NOT NULL AND pp.supplier_sku <> ''",
                ['c' => $companyId]
            ) as $r) {
                $out[(int) $r['product_id']][] = (int) $r['people_id'] . '|' . trim((string) $r['supplier_sku']);
            }
            $cache[$companyId] = $out;
        }

        return $cache[$companyId];
    }

    /** @return array<int, list<string>> */
    private function barcodes(int $companyId): array
    {
        static $cache = [];
        if (!isset($cache[$companyId])) {
            $out = [];
            foreach ($this->connection()->fetchAllAssociative(
                'SELECT b.product_id, b.code FROM product_barcode b JOIN product p ON p.id = b.product_id WHERE p.company_id = :c',
                ['c' => $companyId]
            ) as $r) {
                $out[(int) $r['product_id']][] = (string) $r['code'];
            }
            $cache[$companyId] = $out;
        }

        return $cache[$companyId];
    }

    /** @return array<int, string> */
    private function fieldValues(int $companyId, string $field): array
    {
        $rows = $this->connection()->fetchAllAssociative(
            "SELECT de.entity_id AS product_id, de.data_value AS value
               FROM extra_data de
               JOIN extra_fields ef ON ef.id = de.extra_fields_id
               JOIN product p ON p.id = de.entity_id
              WHERE ef.context = :context AND ef.field_name = :field AND de.entity_name = 'Product' AND p.company_id = :c AND de.data_value <> ''",
            ['context' => self::CONTEXT, 'field' => $field, 'c' => $companyId]
        );
        $out = [];
        foreach ($rows as $r) {
            $out[(int) $r['product_id']] = (string) $r['value'];
        }

        return $out;
    }

    private function connection(): Connection
    {
        return $this->entityManager->getConnection();
    }
}
