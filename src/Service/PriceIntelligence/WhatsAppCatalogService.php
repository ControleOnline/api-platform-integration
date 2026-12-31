<?php

namespace ControleOnline\Service\PriceIntelligence;

use ControleOnline\Library\ComprasParaguai\QuoteSplit;
use ControleOnline\Library\Dropshipping\SupplierException;
use ControleOnline\Library\Dropshipping\SupplierTransport;
use ControleOnline\Library\PriceIntelligence\WhatsAppCatalog;
use ControleOnline\Service\Dropshipping\GuzzleSupplierTransport;
use ControleOnline\Service\SupplierAutomation\SupplierAutomationRules;

/**
 * Supplier WhatsApp catalogs as cost quotes (api-platform-integration#577): one quote order per company and supplier
 * (app "WhatsAppCatalog"). It only READS the catalog through the company's own WhatsApp session (api-whatsapp
 * GET /contacts/{session}/catalog/{number}); no message is ever sent to the supplier.
 */
class WhatsAppCatalogService
{
    public const KEY = 'whatsapp_catalog';

    public function __construct(
        private readonly OrderQuoteStore $store,
        private readonly GuzzleSupplierTransport $transport,
    ) {
    }

    /**
     * @param array<string, mixed> $map config "supplier-automation"
     * @param array{server: string, token: string, session_phone: ?string} $gateway
     * @return array<string, array<string, mixed>> per supplier id
     */
    public function sync(int $companyId, array $map, array $gateway, bool $dryRun = true, ?SupplierTransport $transport = null, ?\DateTimeImmutable $now = null): array
    {
        $now ??= new \DateTimeImmutable();
        $result = [];
        foreach (SupplierAutomationRules::activeSuppliers($map, SupplierAutomationRules::WHATSAPP) as $supplierId) {
            $record = (array) ($map[(string) $supplierId][SupplierAutomationRules::WHATSAPP] ?? []);
            try {
                $products = $this->read($record, $gateway, $transport ?? $this->transport);
            } catch (SupplierException $exception) {
                // The stored quote stays as it was.
                $result[(string) $supplierId] = ['error' => $exception->getMessage()];
                continue;
            }
            $result[(string) $supplierId] = $this->save($companyId, $supplierId, WhatsAppCatalog::normalize($products), $dryRun, $now);
        }

        return $result;
    }

    /** @return list<array<mixed>> */
    private function read(array $record, array $gateway, SupplierTransport $transport): array
    {
        $session = (string) ($record['session'] ?? SupplierAutomationRules::DEFAULT_SESSION);
        if ($session === SupplierAutomationRules::DEFAULT_SESSION) {
            $session = (string) $gateway['session_phone'];
        }
        $session = preg_replace('/\D+/', '', $session) ?? '';
        $number = SupplierAutomationRules::normalizeNumber((string) ($record['whatsapp_number'] ?? ''));
        if ($session === '' || $number === null || $gateway['server'] === '') {
            throw new SupplierException('Sessão de WhatsApp da empresa ou número do fornecedor não configurado.');
        }
        $response = $transport->request(
            'GET',
            rtrim($gateway['server'], '/') . '/contacts/' . $session . '/catalog/' . $number,
            ['Accept' => 'application/json', 'Authorization' => 'Bearer ' . $gateway['token']]
        );
        if ($response['status'] !== 200 || !is_array($response['body']['products'] ?? null)) {
            throw new SupplierException(sprintf('Não foi possível ler o catálogo (HTTP %d).', $response['status']));
        }

        return array_values(array_filter($response['body']['products'], 'is_array'));
    }

    private function save(int $companyId, int $supplierId, array $fresh, bool $dryRun, \DateTimeImmutable $now): array
    {
        $code = 'wa-' . $supplierId;
        $row = $this->store->find($companyId, OrderQuoteStore::APP_WHATSAPP, OrderQuoteStore::TYPE_QUOTE, $code);
        $stored = [];
        foreach ((array) ($row['info'][self::KEY]['items'] ?? []) as $item) {
            $stored[(string) $item['id']] = $item;
        }
        // An empty answer for a catalog that had products is a reading problem far more often than an emptied shop.
        if ($fresh === [] && $stored !== []) {
            return ['error' => 'Catálogo voltou vazio; itens anteriores mantidos.'];
        }
        $merged = QuoteSplit::merge($stored, $fresh, $now->format('c'));
        $summary = ['items' => count($merged['items']), 'added' => $merged['added'], 'changed' => $merged['changed'], 'removed' => $merged['removed'], 'order_id' => $row['id'] ?? null];
        if (!$dryRun) {
            $summary['order_id'] = $this->store->save($companyId, OrderQuoteStore::APP_WHATSAPP, OrderQuoteStore::TYPE_QUOTE, $code, self::KEY, [
                'supplier_id' => $supplierId,
                'refreshed_at' => $now->format('c'),
                'last_changes' => ['added' => $merged['added'], 'changed' => $merged['changed'], 'removed' => $merged['removed']],
                'items' => array_values($merged['items']),
            ], $now);
        }

        return $summary;
    }
}
