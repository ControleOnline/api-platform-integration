<?php

declare(strict_types=1);

namespace ControleOnline\Service\Fiscal;

use ControleOnline\Entity\People;
use ControleOnline\Service\Client\MercadoLivreClient;
use ControleOnline\Service\MercadoLivre\MercadoLivreInvoiceData;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Mercado Livre side of the NCM propagation (api-platform-integration#611): reads the fiscal data of the listing
 * (GET /items/{id}/fiscal_information/detail, the same one the invoice uses) and writes the NCM back into the
 * fiscal entry of the SKU (PUT /items/fiscal_information/{sku}, POST /items/fiscal_information when there is none).
 */
final class MercadoLivreNcmChannel implements NcmChannelInterface
{
    public const CONTEXT = 'MercadoLivre';

    public function __construct(
        private readonly MercadoLivreClient $client,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    public function channel(): string
    {
        return 'mercadolivre';
    }

    public function listings(People $company): array
    {
        $rows = $this->entityManager->getConnection()->fetchAllAssociative(
            "SELECT de.entity_id AS product_id, MIN(de.data_value) AS item_id
               FROM extra_data de
               JOIN extra_fields ef ON ef.id = de.extra_fields_id
               JOIN product p ON p.id = de.entity_id
              WHERE ef.context = :context AND ef.field_name = 'id' AND de.entity_name = 'Product'
                AND p.company_id = :company AND p.active = 1 AND de.data_value <> ''
              GROUP BY de.entity_id ORDER BY de.entity_id",
            ['context' => self::CONTEXT, 'company' => (int) $company->getId()]
        );
        $out = [];
        foreach ($rows as $row) {
            $out[(int) $row['product_id']] = (string) $row['item_id'];
        }

        return $out;
    }

    public function remoteNcm(People $company, int $productId, string $remoteId, string $sku): ?string
    {
        return NcmRules::normalize($this->fiscalEntry($company, $remoteId, $sku)['tax_information']['ncm'] ?? null);
    }

    public function push(People $company, int $productId, string $remoteId, string $sku, string $title, string $ncm, bool $apply): array
    {
        $ncm = NcmRules::normalize($ncm);
        if ($ncm === null) {
            return ['status' => 'failed', 'message' => 'NCM inválido (8 dígitos).'];
        }
        if (trim($sku) === '') {
            return ['status' => 'failed', 'message' => 'Produto sem SKU: o Mercado Livre guarda os dados fiscais por SKU.'];
        }
        if (!$apply) {
            return ['status' => 'would_send'];
        }
        $current = $this->fiscalEntry($company, $remoteId, $sku);
        $payload = NcmRules::fiscalPayload($current, $sku, $title, $ncm);
        $body = (string) json_encode($payload, JSON_UNESCAPED_UNICODE);
        $result = $current !== null
            ? $this->client->requestRaw('PUT', '/items/fiscal_information/' . rawurlencode($sku), $body, 'application/json', $company)
            : $this->client->requestRaw('POST', '/items/fiscal_information', $body, 'application/json', $company);
        if ($result['status'] >= 200 && $result['status'] < 300) {
            return ['status' => 'sent'];
        }

        return ['status' => 'failed', 'message' => 'Mercado Livre HTTP ' . $result['status'] . ': ' . mb_substr((string) ($result['body']['message'] ?? $result['body']['error'] ?? ''), 0, 200)];
    }

    /** @return array<string, mixed>|null */
    private function fiscalEntry(People $company, string $itemId, string $sku): ?array
    {
        $raw = $this->client->requestApi('GET', '/items/' . rawurlencode($itemId) . '/fiscal_information/detail', [], $company);
        $entry = MercadoLivreInvoiceData::fiscalEntry($raw, '');
        if (($entry === null || empty($entry['tax_information']['ncm'])) && $sku !== '') {
            $entry = MercadoLivreInvoiceData::fiscalEntry($this->client->requestApi('GET', '/items/fiscal_information/' . rawurlencode($sku), [], $company), '') ?? $entry;
        }

        return $entry;
    }
}
