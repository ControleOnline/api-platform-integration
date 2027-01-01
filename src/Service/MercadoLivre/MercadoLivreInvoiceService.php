<?php

namespace ControleOnline\Service\MercadoLivre;

use ControleOnline\Entity\Config;
use ControleOnline\Entity\File;
use ControleOnline\Entity\Order;
use ControleOnline\Entity\OrderInvoiceTax;
use ControleOnline\Entity\People;
use ControleOnline\Entity\Phone;
use ControleOnline\Entity\Country;
use ControleOnline\Entity\State;
use ControleOnline\Service\AddressService;
use ControleOnline\Service\ConfigService;
use ControleOnline\Service\Client\MercadoLivreClient;
use ControleOnline\Service\Fiscal\NFeSaleEmissionService;
use ControleOnline\Service\Fiscal\NFeSaleXmlBuilder;
use ControleOnline\Service\FileService;
use ControleOnline\Service\LoggerService;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * Automatic sale NF-e of Mercado Livre orders (api-platform-integration#148): when a shipment waits for the
 * invoice (ready_to_ship / invoice_pending), issues the NF-e in the ERP series with the fiscal data of the
 * listings and the buyer billing info, and imports the XML into the shipment (POST /shipments/{id}/invoice_data),
 * which releases the label.
 *
 * Enabled per company by the config "mercadolivre-nfe-auto-emit" = "1" (off by default). Idempotent: the state
 * of each shipment lives on its orders (other_informations.MercadoLivreInvoice) and, before issuing, the invoice
 * already imported into the shipment, the one issued by the Mercado Livre invoicer (Faturador) and the NF-e
 * already linked to the order are looked up. A shipment never gets a second invoice.
 */
class MercadoLivreInvoiceService
{
    public const CONFIG_ENABLED = 'mercadolivre-nfe-auto-emit';
    public const CONFIG_LOGISTICS = 'mercadolivre-nfe-logistics';
    public const STATE_KEY = 'MercadoLivreInvoice';

    /** Final states: nothing else to do for the shipment. */
    public const FINAL = ['uploaded', 'external', 'faturador', 'cancelled'];

    private const MAX_REJECTED_ATTEMPTS = 3;
    /** Mercado Livre refusals that make the ERP NF-e a duplicate of the invoicer's note. */
    private const ML_REFUSED = ['seller_not_allowed_to_import_nfe', 'nf_already_generated', 'duplicated_fiscal_key'];
    private const CANCEL_WINDOW_SECONDS = 23 * 3600;

    private ?LoggerInterface $logger = null;
    private array $fiscalCache = [];
    private array $nicknameCache = [];

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly MercadoLivreClient $client,
        private readonly FileService $fileService,
        private readonly LoggerService $loggerService,
        private readonly ?NFeSaleEmissionService $emission = null,
        private readonly ?AddressService $addressService = null,
        private readonly ?ConfigService $configService = null,
    ) {
        $this->logger = $this->loggerService->getLogger('MercadoLivreNFe');
    }

    public function isEnabled(People $provider): bool
    {
        return $this->config($provider, self::CONFIG_ENABLED) === '1';
    }

    /** @return list<int> Orders of the company waiting for the NF-e (or with an attempt in progress), last 20 days. */
    private function pendingIds(People $provider, int $limit): array
    {
        return array_map('intval', $this->entityManager->getConnection()->fetchFirstColumn(
            "SELECT o.id FROM orders o
              WHERE o.provider_id = :provider AND o.app = :app AND o.order_date >= :since
                AND other_informations IS NOT NULL AND JSON_VALID(other_informations)
                AND (
                  (JSON_UNQUOTE(JSON_EXTRACT(o.other_informations, '$.MercadoLivreShipment.status')) = 'ready_to_ship'
                   AND JSON_UNQUOTE(JSON_EXTRACT(o.other_informations, '$.MercadoLivreShipment.substatus')) = 'invoice_pending'
                   AND COALESCE(JSON_UNQUOTE(JSON_EXTRACT(o.other_informations, '$.MercadoLivreInvoice.status')), '') NOT IN ('uploaded', 'external', 'faturador', 'cancelled'))
                  OR JSON_UNQUOTE(JSON_EXTRACT(o.other_informations, '$.MercadoLivreInvoice.status')) IN ('pending', 'authorized')
                )
              ORDER BY o.id ASC LIMIT " . max(1, $limit),
            [
                'provider' => $provider->getId(),
                'app' => Order::APP_MERCADO_LIVRE,
                'since' => (new \DateTimeImmutable('-20 days'))->format('Y-m-d H:i:s'),
            ]
        ));
    }

    /** Sales waiting for the NF-e, without buyer data (for the command). */
    public function listPending(People $provider, int $limit = 30): array
    {
        $list = [];
        foreach ($this->pendingIds($provider, $limit) as $id) {
            $order = $this->entityManager->getRepository(Order::class)->find($id);
            if (!$order instanceof Order) {
                continue;
            }
            $shipment = self::orderJson($order, MercadoLivreShipmentSummary::ORDER_KEY);
            $state = self::orderJson($order, self::STATE_KEY);
            $list[] = ['order' => $id, 'shipment' => $shipment['id'] ?? null, 'logistic' => $shipment['logistic_type'] ?? null,
                'substatus' => $shipment['substatus'] ?? null, 'nfe' => $state['status'] ?? null, 'message' => $state['message'] ?? null];
        }

        return $list;
    }

    /** Turns the automatic emission of the company on or off (config mercadolivre-nfe-auto-emit). */
    public function setEnabled(People $provider, bool $enabled): bool
    {
        $config = $this->entityManager->getRepository(Config::class)->findOneBy(['people' => $provider, 'configKey' => self::CONFIG_ENABLED]);
        if (!$config instanceof Config) {
            $config = new Config();
            $config->setConfigKey(self::CONFIG_ENABLED);
            $config->setPeople($provider);
            $config->setVisibility('private');
            if ($this->configService) {
                $config->setModule($this->configService->discoveryModule('integration', '$primary', 'link', 'Integracoes'));
            }
        }
        $config->setConfigValue($enabled ? '1' : '0');
        $this->entityManager->persist($config);
        $this->entityManager->flush();
        $this->logger?->info('NF-e automática ' . ($enabled ? 'ligada' : 'desligada') . ' pelo comando', ['company' => $provider->getId()]);

        return $this->isEnabled($provider);
    }

    /** Called after an order (webhook or reconciliation) is synced. Never throws. */
    public function onOrderSynced(Order $order, People $provider): void
    {
        if (!$this->emission || !$this->isEnabled($provider)) {
            return;
        }
        try {
            $summary = self::orderJson($order, MercadoLivreShipmentSummary::ORDER_KEY);
            $state = self::orderJson($order, self::STATE_KEY);
            $waiting = ($summary['status'] ?? '') === 'ready_to_ship' && ($summary['substatus'] ?? '') === 'invoice_pending';
            $cancelCheck = in_array((string) ($state['status'] ?? ''), ['authorized', 'uploaded'], true)
                && (($summary['status'] ?? '') === 'cancelled' || $order->getStatus()?->getRealStatus() === 'canceled');
            if ($waiting || $cancelCheck || in_array((string) ($state['status'] ?? ''), ['pending', 'authorized'], true)) {
                $this->processOrder($order, $provider);
            }
        } catch (\Throwable $exception) {
            $this->logger?->error('NF-e automática falhou', ['order' => $order->getId(), 'error' => $exception->getMessage()]);
        }
    }

    /**
     * Reconciliation: every recent order whose shipment waits for the invoice, or whose invoice is still in
     * progress, or that was cancelled with an ERP invoice.
     *
     * @return array{processed: int, results: array<string, array>}
     */
    public function processPending(People $provider, int $limit = 30): array
    {
        if (!$this->emission || !$this->isEnabled($provider)) {
            return ['processed' => 0, 'results' => [], 'skipped' => $this->emission ? 'disabled' : 'accounting_unavailable'];
        }

        $ids = $this->pendingIds($provider, $limit);
        $results = [];
        $seenShipments = [];
        foreach ($ids as $id) {
            $order = $this->entityManager->getRepository(Order::class)->find((int) $id);
            if (!$order instanceof Order) {
                continue;
            }
            $shipmentId = (string) (self::orderJson($order, MercadoLivreShipmentSummary::ORDER_KEY)['id'] ?? '');
            if ($shipmentId !== '' && isset($seenShipments[$shipmentId])) {
                continue;
            }
            $seenShipments[$shipmentId] = true;
            try {
                $results[(string) $id] = $this->processOrder($order, $provider);
            } catch (\Throwable $exception) {
                $results[(string) $id] = ['status' => 'error', 'message' => $exception->getMessage()];
            }
        }

        return ['processed' => count($results), 'results' => $results];
    }

    /**
     * Brings the invoice of the order's shipment one step forward. Options:
     *  - force: ignore the retry wait;
     *  - homologation: issue in the SEFAZ test environment only (no upload, state kept apart);
     *  - dry_run: build and return the sale data without issuing (no buyer data in the result).
     */
    public function processOrder(Order $order, People $provider, array $options = []): array
    {
        if (!$this->emission) {
            return ['status' => 'error', 'message' => 'Módulo fiscal (accounting) indisponível.'];
        }
        $homologation = !empty($options['homologation']);
        $dryRun = !empty($options['dry_run']);
        $summary = self::orderJson($order, MercadoLivreShipmentSummary::ORDER_KEY);
        $shipmentId = trim((string) ($summary['id'] ?? ''));
        if ($shipmentId === '') {
            return ['status' => 'skipped', 'message' => 'Pedido sem envio do Mercado Livre.'];
        }

        $lock = 'mlnfe-' . $shipmentId;
        $connection = $this->entityManager->getConnection();
        if ((int) $connection->fetchOne('SELECT GET_LOCK(?, 0)', [$lock]) !== 1) {
            return ['status' => 'busy', 'message' => 'Envio já em processamento.'];
        }

        try {
            return $this->doProcess($order, $provider, $shipmentId, $homologation, $dryRun, !empty($options['force']));
        } finally {
            $connection->fetchOne('SELECT RELEASE_LOCK(?)', [$lock]);
        }
    }

    private function doProcess(Order $order, People $provider, string $shipmentId, bool $homologation, bool $dryRun, bool $force): array
    {
        $orders = $this->shipmentOrders($order, $shipmentId);
        $stateKey = $homologation ? 'homologation' : null;
        $state = $this->readState($order, $stateKey);
        $status = (string) ($state['status'] ?? '');

        $shipment = $this->client->getShipment($shipmentId, $provider);
        if (!is_array($shipment)) {
            return ['status' => 'error', 'message' => 'Envio não encontrado no Mercado Livre.'];
        }
        $logistic = (string) ($shipment['logistic']['type'] ?? $shipment['logistic_type'] ?? '');

        // Cancellation before shipping: cancel the ERP invoice within the legal window, otherwise flag it.
        $mlOrders = $this->fetchOrders($orders, $provider);
        $cancelled = ($shipment['status'] ?? '') === 'cancelled'
            || array_filter($mlOrders, static fn (array $payload): bool => ($payload['status'] ?? '') === 'cancelled') !== [];
        if ($cancelled) {
            if (!$homologation && in_array($status, ['authorized', 'uploaded'], true) && empty($state['cancel'])) {
                return $this->cancelInvoice($orders, $provider, $state);
            }

            return ['status' => $status ?: 'skipped', 'message' => 'Venda cancelada.'];
        }

        if (in_array($status, self::FINAL, true) && !$dryRun) {
            return ['status' => $status, 'key' => $state['key'] ?? null];
        }

        // An attempt with unknown outcome: ask the SEFAZ by key before anything else.
        if ($status === 'pending' && !empty($state['attempt']) && !$dryRun) {
            $attempt = $state['attempt'];
            $attempt['signed_xml'] = $this->readFile((int) ($attempt['file_id'] ?? 0));
            $result = $this->emission->retry($provider, $attempt, $homologation ? [] : $orders);
            return $this->afterEmission($orders, $provider, $shipmentId, $logistic, $result, $state, $homologation);
        }

        // Authorized but not in Mercado Livre yet: upload only.
        if ($status === 'authorized' && !$homologation && !$dryRun) {
            if (!$force && !empty($state['next_retry_at']) && strtotime((string) $state['next_retry_at']) > time()) {
                return ['status' => $status, 'message' => $state['message'] ?? null, 'next_retry_at' => $state['next_retry_at']];
            }
            return $this->upload($orders, $provider, $shipmentId, $logistic, $state);
        }

        if (!$homologation && !$dryRun) {
            if (!in_array($logistic, $this->logistics($provider), true)) {
                return ['status' => 'skipped', 'message' => sprintf('Logística %s fora da emissão automática.', $logistic ?: '?')];
            }
            if (!MercadoLivreInvoiceData::waitsForInvoice($shipment) && $logistic !== 'self_service') {
                return ['status' => 'skipped', 'message' => sprintf('Envio em %s/%s, não aguarda NF-e.', $shipment['status'] ?? '?', $shipment['substatus'] ?? '?')];
            }
            if (!$force && !empty($state['next_retry_at']) && strtotime((string) $state['next_retry_at']) > time()) {
                return ['status' => $status, 'message' => 'Aguardando nova tentativa em ' . $state['next_retry_at']];
            }

            $existing = $this->existingInvoice($orders, $provider, $shipmentId);
            if ($existing !== null) {
                $this->writeState($orders, $existing + ['updated_at' => date('Y-m-d H:i:s')]);
                $this->refreshShipment($orders, $provider, $shipmentId, $existing['key'] ?? null);
                return $existing;
            }
        }

        try {
            $sale = $this->buildSale($orders, $mlOrders, $provider, $shipment);
        } catch (\Throwable $exception) {
            $error = ['status' => 'error', 'stage' => 'dados', 'message' => $exception->getMessage(), 'attempts' => (int) ($state['attempts'] ?? 0) + 1,
                'next_retry_at' => date('Y-m-d H:i:s', time() + 3600), 'updated_at' => date('Y-m-d H:i:s')];
            if (!$dryRun) {
                $this->writeState($orders, $error, $stateKey);
            }
            return $error;
        }

        if ($dryRun) {
            return ['status' => 'dry_run', 'sale' => self::describeSale($sale)];
        }

        $environment = $homologation ? '2' : $this->emission->environment($provider);
        if (!$homologation && $environment !== '1') {
            return ['status' => 'skipped', 'message' => 'Receita Federal em homologação: o Mercado Livre só aceita NF-e de produção.'];
        }

        $sale['orders'] = $homologation ? [] : $orders;
        $result = $this->emission->emit($provider, $sale, [
            'environment' => $environment,
            'onSigned' => function (array $attempt) use ($orders, $provider, $stateKey, $state): void {
                $file = $this->fileService->addFile($provider, (string) $attempt['signed_xml'], 'invoice_tax', 'nfe-' . $attempt['key'] . '-assinada.xml', 'application', 'xml', false);
                unset($attempt['signed_xml']);
                $attempt['file_id'] = $file instanceof File ? $file->getId() : null;
                $this->writeState($orders, [
                    'status' => 'pending',
                    'attempt' => $attempt,
                    'key' => $attempt['key'],
                    'number' => $attempt['number'],
                    'serie' => $attempt['serie'],
                    'environment' => $attempt['environment'],
                    'attempts' => (int) ($state['attempts'] ?? 0) + 1,
                    'updated_at' => date('Y-m-d H:i:s'),
                ], $stateKey);
            },
        ]);

        return $this->afterEmission($orders, $provider, $shipmentId, $logistic, $result, $this->readState($order, $stateKey), $homologation);
    }

    private function afterEmission(array $orders, People $provider, string $shipmentId, string $logistic, array $result, array $state, bool $homologation): array
    {
        $stateKey = $homologation ? 'homologation' : null;
        $now = date('Y-m-d H:i:s');
        $base = [
            'key' => $result['key'] ?? null,
            'number' => $result['number'] ?? null,
            'serie' => $result['serie'] ?? null,
            'environment' => $result['environment'] ?? null,
            'cStat' => $result['cStat'] ?? null,
            'message' => $result['xMotivo'] ?? null,
            'attempts' => (int) ($state['attempts'] ?? 1),
            'updated_at' => $now,
        ];

        switch ($result['status'] ?? 'error') {
            case NFeSaleEmissionService::STATUS_AUTHORIZED:
                $authorized = $base + [
                    'status' => 'authorized',
                    'protocol' => $result['protocol'] ?? null,
                    'authorized_at' => $now,
                    'invoice_tax_id' => $result['invoice_tax_id'] ?? null,
                    'xml_file_id' => $result['xml_file_id'] ?? null,
                ];
                $this->writeState($orders, $authorized, $stateKey);
                $this->logger?->info('NF-e autorizada', ['shipment' => $shipmentId, 'number' => $base['number'], 'environment' => $base['environment']]);
                if ($homologation) {
                    return $authorized;
                }
                return $this->upload($orders, $provider, $shipmentId, $logistic, $authorized, (string) ($result['xml'] ?? ''));

            case NFeSaleEmissionService::STATUS_PENDING:
                $pending = $base + ['status' => 'pending', 'attempt' => $state['attempt'] ?? null, 'next_retry_at' => date('Y-m-d H:i:s', time() + 300)];
                $this->writeState($orders, $pending, $stateKey);
                return $pending;

            case NFeSaleEmissionService::STATUS_REJECTED:
                $attempts = (int) ($state['attempts'] ?? 1);
                $rejected = $base + [
                    'status' => 'rejected',
                    'stage' => 'sefaz',
                    // Rejections rarely fix themselves: a few spaced retries, then wait for a manual retry.
                    'next_retry_at' => $attempts >= self::MAX_REJECTED_ATTEMPTS ? date('Y-m-d H:i:s', time() + 30 * 86400) : date('Y-m-d H:i:s', time() + 2 * 3600),
                ];
                $this->writeState($orders, $rejected, $stateKey);
                $this->logger?->warning('NF-e rejeitada pela SEFAZ', ['shipment' => $shipmentId, 'cStat' => $base['cStat'], 'xMotivo' => $base['message']]);
                return $rejected;

            default:
                $error = $base + ['status' => 'error', 'stage' => 'emissao', 'next_retry_at' => date('Y-m-d H:i:s', time() + 3600)];
                $this->writeState($orders, $error, $stateKey);
                return $error;
        }
    }

    /** Imports the authorized XML into the Mercado Livre shipment (invoice_pending) or attaches it to the pack (Flex). */
    private function upload(array $orders, People $provider, string $shipmentId, string $logistic, array $state, string $xml = ''): array
    {
        if ($xml === '') {
            $xml = $this->readFile((int) ($state['xml_file_id'] ?? 0));
        }
        if ($xml === '') {
            $state['status'] = 'error';
            $state['stage'] = 'envio_ml';
            $state['message'] = 'XML autorizado não encontrado para enviar ao Mercado Livre.';
            $this->writeState($orders, $state);
            return $state;
        }
        if (!str_starts_with(ltrim($xml), '<?xml')) {
            $xml = '<?xml version="1.0" encoding="UTF-8"?>' . $xml;
        }

        if ($logistic === 'self_service') {
            $packId = $this->packId($orders);
            $response = $this->client->requestMultipart('/packs/' . rawurlencode($packId) . '/fiscal_documents', 'fiscal_document', 'nfe-' . $state['key'] . '.xml', $xml, 'application/xml', $provider);
        } else {
            $response = $this->client->requestRaw('POST', '/shipments/' . rawurlencode($shipmentId) . '/invoice_data/?siteId=MLB', $xml, 'application/xml', $provider);
        }

        $statusCode = (int) ($response['status'] ?? 0);
        $body = is_array($response['body'] ?? null) ? $response['body'] : [];
        $now = date('Y-m-d H:i:s');
        if ($statusCode >= 200 && $statusCode < 300) {
            $state['status'] = 'uploaded';
            $state['uploaded_at'] = $now;
            $state['ml_invoice_id'] = $body['id'] ?? ($body['ids'][0] ?? null);
            $state['value_coverage'] = $body['value_coverage'] ?? null;
            $state['message'] = 'NF-e enviada ao Mercado Livre.';
            unset($state['ml_error'], $state['next_retry_at']);
            $this->writeState($orders, $state);
            $this->refreshShipment($orders, $provider, $shipmentId, (string) $state['key']);
            $this->logger?->info('NF-e enviada ao Mercado Livre', ['shipment' => $shipmentId, 'number' => $state['number'] ?? null]);

            return $state;
        }

        $error = (string) ($body['error'] ?? $body['error_code'] ?? $body['code'] ?? ('http_' . $statusCode));
        if ($error === 'shipment_invoice_already_saved') {
            $saved = $this->client->requestApi('GET', '/shipments/' . rawurlencode($shipmentId) . '/invoice_data?siteId=MLB', [], $provider);
            if (is_array($saved) && preg_replace('/\D+/', '', (string) ($saved['fiscal_key'] ?? '')) === (string) $state['key']) {
                $state['status'] = 'uploaded';
                $state['uploaded_at'] = $now;
                $this->writeState($orders, $state);
                $this->refreshShipment($orders, $provider, $shipmentId, (string) $state['key']);
                return $state;
            }
        }

        $state['status'] = 'authorized';
        $state['stage'] = 'envio_ml';
        $state['ml_error'] = $error;
        $state['message'] = 'Mercado Livre recusou a NF-e: ' . $error . (isset($body['message']) ? ' - ' . $body['message'] : '');
        $permanent = in_array($error, ['nf_already_generated', 'seller_not_allowed_to_import_nfe', 'duplicated_fiscal_key', 'invalid_shipment', 'forbidden'], true);
        $state['next_retry_at'] = date('Y-m-d H:i:s', time() + ($permanent ? 86400 : 600));
        $this->writeState($orders, $state);
        $this->logger?->warning('Mercado Livre recusou a NF-e', ['shipment' => $shipmentId, 'error' => $error, 'status' => $statusCode]);

        // The sale will be invoiced by the Mercado Livre invoicer (or already was): the ERP NF-e would be a
        // second note for the same sale, so it is cancelled while the legal window is open.
        if (in_array($error, self::ML_REFUSED, true)) {
            if ($error === 'seller_not_allowed_to_import_nfe') {
                $this->disable($provider);
                $state['message'] .= ' Emissão automática desligada: a conta usa o emissor do Mercado Livre.';
            }
            $state = $this->cancelInvoice($orders, $provider, $state, 'NF-e recusada pelo Mercado Livre (' . $error . '); a venda é faturada pelo emissor do Mercado Livre');
        }

        return $state;
    }

    private function disable(People $provider): void
    {
        $config = $this->entityManager->getRepository(Config::class)->findOneBy(['people' => $provider, 'configKey' => self::CONFIG_ENABLED]);
        if ($config instanceof Config) {
            $config->setConfigValue('0');
            $this->entityManager->persist($config);
            $this->entityManager->flush();
        }
        $this->logger?->warning('NF-e automática desligada: o Mercado Livre não aceita NF-e importada nesta conta', ['company' => $provider->getId()]);
    }

    private function cancelInvoice(array $orders, People $provider, array $state, string $justification = 'Venda cancelada pelo comprador no Mercado Livre antes do envio'): array
    {
        $authorizedAt = strtotime((string) ($state['authorized_at'] ?? '')) ?: 0;
        if (!$authorizedAt || time() - $authorizedAt > self::CANCEL_WINDOW_SECONDS || empty($state['protocol'])) {
            $state['cancel'] = ['status' => 'manual', 'message' => 'NF-e autorizada fora do prazo de cancelamento (' . $justification . '): emitir NF-e de entrada/devolução.', 'at' => date('Y-m-d H:i:s')];
            $this->writeState($orders, $state);
            return $state;
        }

        $result = $this->emission->cancel($provider, (string) $state['key'], (string) $state['protocol'], mb_substr($justification, 0, 255), (string) ($state['environment'] ?? '1'));
        if (($result['status'] ?? '') === 'cancelled') {
            $state['status'] = 'cancelled';
            $state['cancel'] = ['status' => 'done', 'protocol' => $result['protocol'] ?? null, 'at' => date('Y-m-d H:i:s')];
        } else {
            $state['cancel'] = ['status' => 'error', 'cStat' => $result['cStat'] ?? null, 'message' => $result['xMotivo'] ?? null, 'at' => date('Y-m-d H:i:s')];
        }
        $this->writeState($orders, $state);

        return $state;
    }

    /** Invoice already in the shipment (imported) or issued by the Mercado Livre invoicer, or already linked in the ERP. */
    private function existingInvoice(array $orders, People $provider, string $shipmentId): ?array
    {
        $imported = $this->client->requestApi('GET', '/shipments/' . rawurlencode($shipmentId) . '/invoice_data?siteId=MLB', [], $provider);
        $key = is_array($imported) ? (string) preg_replace('/\D+/', '', (string) ($imported['fiscal_key'] ?? '')) : '';
        if (strlen($key) === 44) {
            return ['status' => 'external', 'key' => $key, 'number' => $imported['invoice_number'] ?? null, 'serie' => $imported['invoice_serie'] ?? null,
                'message' => 'O envio já tem NF-e no Mercado Livre.'];
        }

        $userId = $this->config($provider, 'mercado-livre-user-id');
        if ($userId !== '') {
            $faturador = $this->client->requestApi('GET', '/users/' . rawurlencode($userId) . '/invoices/shipments/' . rawurlencode($shipmentId), [], $provider);
            $status = is_array($faturador) ? (string) ($faturador['status'] ?? '') : '';
            if (in_array($status, ['authorized', 'processing', 'pending', 'issued'], true)) {
                return ['status' => 'faturador', 'key' => preg_replace('/\D+/', '', (string) ($faturador['attributes']['invoice_key'] ?? '')) ?: null,
                    'number' => $faturador['invoice_number'] ?? null, 'serie' => $faturador['invoice_series'] ?? null,
                    'message' => 'NF-e emitida pelo Faturador do Mercado Livre.'];
            }
        }

        foreach ($orders as $order) {
            $link = $this->entityManager->getRepository(OrderInvoiceTax::class)->findOneBy(['order' => $order, 'invoiceType' => 55]);
            $invoice = $link?->getInvoiceTax();
            if ($invoice && $invoice->getInvoiceKey()) {
                return ['status' => 'authorized', 'key' => $invoice->getInvoiceKey(), 'number' => $invoice->getFiscalNumber() ?: $invoice->getInvoiceNumber(),
                    'serie' => $invoice->getFiscalSeries(), 'environment' => '1', 'xml_file_id' => $invoice->getFile()?->getId(),
                    'invoice_tax_id' => $invoice->getId(), 'authorized_at' => date('Y-m-d H:i:s'), 'protocol' => $invoice->getFiscalProtocol(),
                    'message' => 'NF-e já vinculada ao pedido no ERP; enviando ao Mercado Livre.'];
            }
        }

        return null;
    }

    /**
     * @param list<Order> $orders
     * @param list<array> $mlOrders
     */
    private function buildSale(array $orders, array $mlOrders, People $provider, array $shipment): array
    {
        if ($mlOrders === []) {
            throw new \RuntimeException('Pedidos do Mercado Livre não encontrados.');
        }
        $emitter = $this->emission->resolveEmitter($provider);
        $emitUf = (string) $emitter['address']['UF'];

        $first = $mlOrders[0];
        $billing = $this->fetchBilling($first, $provider);
        if ($billing === []) {
            throw new \RuntimeException('Dados de faturamento do comprador indisponíveis (billing_info).');
        }
        $dest = MercadoLivreInvoiceData::recipient($billing, $shipment);
        if ($dest['document'] === '' || $dest['address']['UF'] === '' || $dest['address']['xMun'] === '' || $dest['address']['CEP'] === '') {
            throw new \RuntimeException('Dados de faturamento do comprador incompletos (documento ou endereço).');
        }
        $destUf = (string) $dest['address']['UF'];

        $defaults = [
            'csosn' => $this->config($provider, 'receita-federal-nfe-csosn') ?: '102',
            // Same default as the Mercado Livre Faturador for Simples Nacional sellers (PIS/COFINS CST 07).
            'pis_cst' => $this->config($provider, 'receita-federal-nfe-pis-cst') ?: '07',
            'cofins_cst' => $this->config($provider, 'receita-federal-nfe-cofins-cst') ?: '07',
            'dest_contributor' => !empty($dest['IE']),
            'cfop_internal' => $this->config($provider, 'receita-federal-nfe-cfop-internal') ?: null,
            'cfop_interstate' => $this->config($provider, 'receita-federal-nfe-cfop-interstate') ?: null,
        ];

        $items = [];
        $orderIds = [];
        foreach ($mlOrders as $mlOrder) {
            $orderId = (string) ($mlOrder['id'] ?? '');
            $orderIds[] = $orderId;
            foreach (is_array($mlOrder['order_items'] ?? null) ? $mlOrder['order_items'] : [] as $orderItem) {
                $items[] = MercadoLivreInvoiceData::item($orderItem, $this->fiscalData($orderItem, $provider), $orderId, $emitUf, $destUf, $defaults);
            }
        }
        if ($items === []) {
            throw new \RuntimeException('Pedido sem itens.');
        }
        $itemsTotal = array_sum(array_map(static fn (array $item): float => (float) $item['vProd'], $items));
        $values = MercadoLivreInvoiceData::values($mlOrders, $itemsTotal);

        $packId = (string) ($first['pack_id'] ?? '');
        $info = sprintf('Venda Mercado Livre %s #%s.', $packId !== '' ? 'carrinho' : 'pedido', $packId !== '' ? $packId : implode(', #', $orderIds));
        if ((int) $emitter['CRT'] === 1) {
            $info .= ' DOCUMENTO EMITIDO POR ME OU EPP OPTANTE PELO SIMPLES NACIONAL. NAO GERA DIREITO A CREDITO FISCAL DE IPI.';
        }

        return [
            'reference' => 'ML envio ' . ($shipment['id'] ?? ''),
            'natOp' => $this->config($provider, 'receita-federal-nfe-natop') ?: 'VENDA DE MERCADORIA',
            'dest' => $dest,
            'items' => $items,
            'freight' => $values['freight'],
            'other' => $values['other'],
            'discount' => 0,
            'payments' => $values['payments'],
            'vTroco' => $values['vTroco'],
            'modFrete' => 0,
            'indPres' => 2,
            'intermediary' => ['CNPJ' => NFeSaleXmlBuilder::MERCADO_LIVRE_CNPJ, 'idCadIntTran' => $this->nickname($provider)],
            'infCpl' => $info,
        ];
    }

    /** Sale summary without buyer data (for the console and the logs). */
    public static function describeSale(array $sale): array
    {
        $total = array_sum(array_map(static fn (array $item): float => (float) $item['vProd'], $sale['items'])) + (float) $sale['freight'] + (float) $sale['other'];

        return [
            'dest' => ['type' => strlen((string) $sale['dest']['document']) === 14 ? 'CNPJ' : 'CPF', 'uf' => $sale['dest']['address']['UF'],
                'contribuinte' => !empty($sale['dest']['IE'])],
            'items' => array_map(static fn (array $item): array => [
                'cProd' => $item['cProd'], 'xProd' => $item['xProd'], 'NCM' => $item['NCM'], 'CFOP' => $item['CFOP'], 'CSOSN' => $item['CSOSN'],
                'orig' => $item['orig'], 'unit' => $item['unit'], 'qCom' => $item['qCom'], 'vProd' => $item['vProd'],
                'ean' => NFeSaleXmlBuilder::gtin($item['ean'] ?? null),
            ], $sale['items']),
            'freight' => $sale['freight'],
            'other' => $sale['other'],
            'payments' => array_map(static fn (array $p): array => ['tPag' => $p['tPag'], 'vPag' => $p['vPag']], $sale['payments']),
            'vTroco' => $sale['vTroco'],
            'total' => round($total, 2),
            'intermediary' => $sale['intermediary'],
        ];
    }

    /** Summary of the latest invoice issued by the Mercado Livre invoicer for a shipment (company data only). */
    private function sellerAddress(People $provider, string $userId): ?array
    {
        $user = $this->client->requestApi('GET', '/users/' . rawurlencode($userId), [], $provider);
        if (!is_array($user)) {
            return null;
        }
        $address = is_array($user['address'] ?? null) ? $user['address'] : [];

        return ['address' => $address['address'] ?? null, 'city' => $address['city'] ?? null, 'state' => $address['state'] ?? null, 'zip_code' => $address['zip_code'] ?? null];
    }

    /**
     * Issuer data registered in the Mercado Livre Faturador (tax identity) for a shipment it invoiced:
     * fills what the company lacks for the NF-e emitter (address, phone, legal name). Changes nothing
     * without $apply, and never overwrites existing data.
     */
    public function syncIssuer(People $provider, string $shipmentId, bool $apply): array
    {
        $userId = $this->config($provider, 'mercado-livre-user-id');
        $invoice = $userId !== '' ? $this->client->requestApi('GET', '/users/' . rawurlencode($userId) . '/invoices/shipments/' . rawurlencode($shipmentId), [], $provider) : null;
        $issuer = is_array($invoice['issuer'] ?? null) ? $invoice['issuer'] : null;
        if ($issuer === null) {
            return ['status' => 'error', 'message' => 'Nota do Faturador não encontrada para este envio.'];
        }
        $cnpj = (string) preg_replace('/\D+/', '', (string) ($issuer['identifications']['cnpj'] ?? ''));
        $companyCnpj = $this->emission?->companyCnpj($provider) ?? '';
        if ($cnpj === '' || $cnpj !== $companyCnpj) {
            return ['status' => 'error', 'message' => 'CNPJ do emitente no Faturador diferente do CNPJ da empresa.'];
        }

        $plan = [];
        $address = is_array($issuer['address'] ?? null) ? $issuer['address'] : [];
        if (count($provider->getAddress()) === 0 && !empty($address['zip_code']) && !empty($address['street_name'])) {
            $plan['address'] = [
                'street' => $address['street_name'], 'number' => $address['street_number'] ?? null, 'complement' => $address['complement'] ?? null,
                'district' => $address['neighborhood'] ?? '', 'city' => $address['city'] ?? '', 'state' => $address['state'] ?? '', 'zip_code' => $address['zip_code'],
            ];
        }
        $ddd = (int) preg_replace('/\D+/', '', (string) ($issuer['phone']['area_code'] ?? ''));
        $number = (int) preg_replace('/\D+/', '', (string) ($issuer['phone']['number'] ?? ''));
        if (count($provider->getPhone()) === 0 && $ddd > 0 && $number > 0) {
            $owner = $this->entityManager->getRepository(Phone::class)->findOneBy(['ddd' => $ddd, 'phone' => $number]);
            $plan['phone'] = $owner instanceof Phone ? ['skipped' => 'Telefone já pertence a outro cadastro.'] : ['ddd' => $ddd, 'phone' => $number];
        }
        $name = trim((string) ($issuer['name'] ?? ''));
        if ($name !== '' && $this->config($provider, 'receita-federal-company-name') === '') {
            $plan['company_name'] = $name;
        }
        if (!$apply || $plan === []) {
            return ['status' => $plan === [] ? 'nothing_to_do' : 'preview', 'plan' => $plan];
        }

        if (isset($plan['address'])) {
            if (!$this->addressService) {
                return ['status' => 'error', 'message' => 'Serviço de endereços indisponível.', 'plan' => $plan];
            }
            $a = $plan['address'];
            $country = $this->brazil($plan);
            $this->ensureState($country, (string) $a['state'], $plan);
            $created = $this->addressService->discoveryAddress($a['zip_code'], $a['number'], $a['street'], $a['district'], $a['city'], $a['state'], $country->getCountrycode(), $provider, $a['complement'], null, null, 'Fiscal');
            $plan['address']['id'] = $created->getId();
        }
        if (isset($plan['phone']['phone'])) {
            $phone = new Phone();
            $phone->setDdi(55);
            $phone->setDdd($plan['phone']['ddd']);
            $phone->setPhone($plan['phone']['phone']);
            $phone->setConfirmed(false);
            $phone->setPeople($provider);
            $this->entityManager->persist($phone);
            $this->entityManager->flush();
            $plan['phone']['id'] = $phone->getId();
        }
        if (isset($plan['company_name'])) {
            $config = new Config();
            $config->setConfigKey('receita-federal-company-name');
            $config->setPeople($provider);
            if ($this->configService) {
                $config->setModule($this->configService->discoveryModule('integration', '$primary', 'link', 'Integracoes'));
            }
            $config->setConfigValue($plan['company_name']);
            $config->setVisibility('private');
            $this->entityManager->persist($config);
            $this->entityManager->flush();
        }
        $this->logger?->info('NF-e ML: dados do emitente completados pelo Faturador', ['company' => $provider->getId(), 'fields' => array_keys($plan)]);

        return ['status' => 'applied', 'plan' => $plan];
    }

    /** Brazil in the country table of the tenant (by code BR/BRA or name); created when the table lacks it. */
    private function brazil(array &$plan): Country
    {
        $repository = $this->entityManager->getRepository(Country::class);
        foreach ([['countrycode' => 'BR'], ['countrycode' => 'BRA'], ['countryname' => 'Brasil'], ['countryname' => 'Brazil']] as $criteria) {
            $country = $repository->findOneBy($criteria);
            if ($country instanceof Country) {
                return $country;
            }
        }
        $country = new Country();
        $country->setCountrycode('BR');
        $country->setCountryname('Brasil');
        $country->setCurrencycode('BRL');
        $country->setIsonumeric('076');
        $this->entityManager->persist($country);
        $this->entityManager->flush();
        $plan['created'][] = 'country BR';

        return $country;
    }

    private const UF = [
        'AC' => [12, 'Acre'], 'AL' => [27, 'Alagoas'], 'AP' => [16, 'Amapá'], 'AM' => [13, 'Amazonas'], 'BA' => [29, 'Bahia'],
        'CE' => [23, 'Ceará'], 'DF' => [53, 'Distrito Federal'], 'ES' => [32, 'Espírito Santo'], 'GO' => [52, 'Goiás'],
        'MA' => [21, 'Maranhão'], 'MT' => [51, 'Mato Grosso'], 'MS' => [50, 'Mato Grosso do Sul'], 'MG' => [31, 'Minas Gerais'],
        'PA' => [15, 'Pará'], 'PB' => [25, 'Paraíba'], 'PR' => [41, 'Paraná'], 'PE' => [26, 'Pernambuco'], 'PI' => [22, 'Piauí'],
        'RJ' => [33, 'Rio de Janeiro'], 'RN' => [24, 'Rio Grande do Norte'], 'RS' => [43, 'Rio Grande do Sul'], 'RO' => [11, 'Rondônia'],
        'RR' => [14, 'Roraima'], 'SC' => [42, 'Santa Catarina'], 'SP' => [35, 'São Paulo'], 'SE' => [28, 'Sergipe'], 'TO' => [17, 'Tocantins'],
    ];

    /** The state of the issuer, created with its name and IBGE code when missing (discoveryState needs the name to create). */
    private function ensureState(Country $country, string $uf, array &$plan): void
    {
        $uf = strtoupper(trim($uf));
        if (!isset(self::UF[$uf]) || $this->entityManager->getRepository(State::class)->findOneBy(['country' => $country, 'uf' => $uf]) instanceof State) {
            return;
        }
        $state = new State();
        $state->setState(self::UF[$uf][1]);
        $state->setIbge(self::UF[$uf][0]);
        $state->setUf($uf);
        $state->setCountry($country);
        $this->entityManager->persist($state);
        $this->entityManager->flush();
        $plan['created'][] = 'state ' . $uf;
    }

    public function shipmentId(Order $order): string
    {
        $summary = self::orderJson($order, MercadoLivreShipmentSummary::ORDER_KEY);

        return trim((string) ($summary['id'] ?? ''));
    }

    public function inspectFaturador(People $provider, string $shipmentId): ?array
    {
        $userId = $this->config($provider, 'mercado-livre-user-id');
        if ($userId === '') {
            return null;
        }
        $invoice = $this->client->requestApi('GET', '/users/' . rawurlencode($userId) . '/invoices/shipments/' . rawurlencode($shipmentId), [], $provider);
        if (!is_array($invoice)) {
            return ['error' => $this->client->getLastError()];
        }

        return [
            'status' => $invoice['status'] ?? null,
            'series' => $invoice['invoice_series'] ?? null,
            'number' => $invoice['invoice_number'] ?? null,
            'issuer' => $invoice['issuer'] ?? null,
            'seller_address' => $this->sellerAddress($provider, $userId),
            'recipient_uf' => $invoice['recipient']['address']['state'] ?? null,
            'shipment' => ['logistic_type' => $invoice['shipment']['logistic_type'] ?? null, 'buyer_cost' => $invoice['shipment']['buyer_cost'] ?? null],
            'items' => array_map(static fn (array $item): array => [
                'product' => $item['product_name'] ?? null,
                'quantity' => $item['quantity'] ?? null,
                'total' => $item['total_amount'] ?? null,
                'shipping_buyer_cost' => $item['shipping_buyer_cost'] ?? null,
                'fiscal' => $item['fiscal_data']['attributes'] ?? null,
                'rules' => array_map(static fn (array $rule): array => ['name' => $rule['name'] ?? null, 'cst' => $rule['attributes']['cst'] ?? null, 'csosn' => $rule['attributes']['csosn'] ?? null], $item['fiscal_data']['rules'] ?? []),
            ], is_array($invoice['items'] ?? null) ? $invoice['items'] : []),
            'amount' => $invoice['amount'] ?? null,
            'fiscal_data' => ['customer_type' => $invoice['fiscal_data']['customer_type'] ?? null, 'transaction_type' => $invoice['fiscal_data']['transaction_type'] ?? null],
        ];
    }

    private function fiscalData(array $orderItem, People $provider): ?array
    {
        $item = is_array($orderItem['item'] ?? null) ? $orderItem['item'] : [];
        $itemId = trim((string) ($item['id'] ?? ''));
        $variationId = trim((string) ($item['variation_id'] ?? ''));
        $sku = trim((string) ($item['seller_sku'] ?? $item['seller_custom_field'] ?? ''));
        $cacheKey = $itemId . '|' . $variationId . '|' . $sku;
        if (array_key_exists($cacheKey, $this->fiscalCache)) {
            return $this->fiscalCache[$cacheKey];
        }
        $raw = $itemId !== '' ? $this->client->requestApi('GET', '/items/' . rawurlencode($itemId) . '/fiscal_information/detail', [], $provider) : null;
        $data = MercadoLivreInvoiceData::fiscalEntry($raw, $variationId);
        if (empty($data['tax_information']['ncm']) && $sku !== '') {
            $data = MercadoLivreInvoiceData::fiscalEntry($this->client->requestApi('GET', '/items/fiscal_information/' . rawurlencode($sku), [], $provider), $variationId) ?? $data;
        }
        if (empty($data['tax_information']['ncm']) && $itemId !== '') {
            $data = MercadoLivreInvoiceData::withErpNcm($data, $this->erpNcms($itemId, $provider));
            if (($data['ncm_source'] ?? null) === 'erp') {
                $this->logger?->info('NCM do anúncio vindo do ERP (sem dados fiscais no Mercado Livre)', ['item' => $itemId, 'ncm' => $data['tax_information']['ncm'] ?? null]);
            }
        }

        return $this->fiscalCache[$cacheKey] = $data;
    }

    /**
     * NCMs the ERP knows for the product linked to the listing, in order of preference: the product NCM
     * (extra_data Fiscal/ncm, api-platform-integration#611), then the latest purchase NF-e items linked to the
     * product or with one of its barcodes (invoice_tax_item, api-platform-accounting#68).
     *
     * @return list<string>
     */
    private function erpNcms(string $itemId, People $provider): array
    {
        $connection = $this->entityManager->getConnection();
        $company = (int) $provider->getId();
        $out = [];
        try {
            $productIds = array_map('intval', $connection->fetchFirstColumn(
                "SELECT DISTINCT de.entity_id FROM extra_data de
                   JOIN extra_fields ef ON ef.id = de.extra_fields_id
                   JOIN product p ON p.id = de.entity_id
                  WHERE ef.context = 'MercadoLivre' AND ef.field_name = 'id' AND de.entity_name = 'Product'
                    AND de.data_value = :item AND p.company_id = :company",
                ['item' => $itemId, 'company' => $company]
            ));
            $listed = (new MercadoLivreListingStore($this->entityManager))->productIdByItem($itemId, $company);
            if ($listed !== null && !in_array($listed, $productIds, true)) {
                $productIds[] = $listed;
            }
            foreach ($productIds as $productId) {
                $out = array_merge($out, $connection->fetchFirstColumn(
                    "SELECT de.data_value FROM extra_data de JOIN extra_fields ef ON ef.id = de.extra_fields_id
                      WHERE ef.context = 'Fiscal' AND ef.field_name = 'ncm' AND de.entity_name = 'Product' AND de.entity_id = :product",
                    ['product' => $productId]
                ));
            }
            foreach ($productIds as $productId) {
                $out = array_merge($out, $connection->fetchFirstColumn(
                    "SELECT i.ncm FROM invoice_tax_item i
                      WHERE i.company_id = :company AND i.ncm IS NOT NULL AND i.ncm <> ''
                        AND (i.product_id = :p1
                             OR (i.ean IS NOT NULL AND i.ean <> '' AND i.ean IN (SELECT b.code FROM product_barcode b WHERE b.product_id = :p2)))
                      ORDER BY (i.product_id = :p3) DESC, i.id DESC LIMIT 5",
                    ['company' => $company, 'p1' => $productId, 'p2' => $productId, 'p3' => $productId]
                ));
            }
        } catch (\Throwable $exception) {
            $this->logger?->warning('NCM do ERP indisponível para o anúncio', ['item' => $itemId, 'error' => $exception->getMessage()]);
        }

        return array_values(array_map('strval', $out));
    }

    /** Shape of the fiscal data Mercado Livre returns for an item (no personal data): keys and tax information. */
    public function inspectFiscal(People $provider, string $itemId): array
    {
        $raw = $this->client->requestApi('GET', '/items/' . rawurlencode($itemId) . '/fiscal_information/detail', [], $provider);
        $shape = static function (mixed $value, int $depth = 0) use (&$shape): mixed {
            if (!is_array($value)) {
                return is_scalar($value) || $value === null ? $value : gettype($value);
            }
            if ($depth >= 4) {
                return '[...]';
            }
            return array_map(static fn ($v) => $shape($v, $depth + 1), array_slice($value, 0, 5, true));
        };

        return [
            'detail' => is_array($raw) ? $shape($raw) : ['error' => $this->client->getLastError()],
            'normalized' => MercadoLivreInvoiceData::fiscalEntry($raw, ''),
            'can_invoice' => $this->client->requestApi('GET', '/can_invoice/items/' . rawurlencode($itemId), [], $provider),
        ];
    }

    private function fetchBilling(array $mlOrder, People $provider): array
    {
        $orderId = (string) ($mlOrder['id'] ?? '');
        $billingId = trim((string) ($mlOrder['buyer']['billing_info']['id'] ?? ''));
        if ($billingId !== '') {
            $billing = $this->client->requestApi('GET', '/orders/billing-info/MLB/' . rawurlencode($billingId) . '?order.id=' . rawurlencode($orderId), [], $provider);
            if (is_array($billing) && $billing !== []) {
                return $billing;
            }
        }
        $billing = $this->client->requestApi('GET', '/orders/' . rawurlencode($orderId) . '/billing_info', [], $provider);

        return is_array($billing) ? $billing : [];
    }

    /** @param list<Order> $orders @return list<array> */
    private function fetchOrders(array $orders, People $provider): array
    {
        $payloads = [];
        foreach ($orders as $order) {
            $remoteId = trim((string) (self::orderJson($order, 'MercadoLivre')['id'] ?? $order->getExternalCode() ?? ''));
            if ($remoteId === '') {
                continue;
            }
            $payload = $this->client->getOrder($remoteId, $provider);
            if (is_array($payload)) {
                $payloads[] = $payload;
            }
        }

        return $payloads;
    }

    /** @return list<Order> every ERP order of the shipment (a cart has several orders and one shipment) */
    private function shipmentOrders(Order $order, string $shipmentId): array
    {
        $ids = $this->entityManager->getConnection()->fetchFirstColumn(
            "SELECT id FROM orders WHERE provider_id = :provider AND app = :app AND other_informations IS NOT NULL AND JSON_VALID(other_informations)
               AND JSON_UNQUOTE(JSON_EXTRACT(other_informations, '$.MercadoLivreShipment.id')) = :shipment ORDER BY id",
            ['provider' => $order->getProvider()?->getId(), 'app' => Order::APP_MERCADO_LIVRE, 'shipment' => $shipmentId]
        );
        $orders = $ids === [] ? [] : $this->entityManager->getRepository(Order::class)->findBy(['id' => array_map('intval', $ids)], ['id' => 'ASC']);

        return $orders !== [] ? array_values($orders) : [$order];
    }

    private function packId(array $orders): string
    {
        foreach ($orders as $order) {
            $state = self::orderJson($order, 'MercadoLivre');
            if (!empty($state['pack_id'])) {
                return (string) $state['pack_id'];
            }
        }

        return (string) (self::orderJson($orders[0], 'MercadoLivre')['id'] ?? '');
    }

    private function refreshShipment(array $orders, People $provider, string $shipmentId, ?string $invoiceKey): void
    {
        $remote = $this->client->getShipment($shipmentId, $provider);
        foreach ($orders as $order) {
            $current = self::orderJson($order, MercadoLivreShipmentSummary::ORDER_KEY);
            $summary = MercadoLivreShipmentSummary::fromRemote($shipmentId, is_array($remote) ? $remote : null, $current);
            if ($invoiceKey) {
                $summary['invoice_key'] = $invoiceKey;
            }
            $order->addOtherInformations(MercadoLivreShipmentSummary::ORDER_KEY, $summary);
            $this->entityManager->persist($order);
        }
        $this->entityManager->flush();
    }

    private function readState(Order $order, ?string $sub = null): array
    {
        $state = self::orderJson($order, self::STATE_KEY);
        if ($sub !== null) {
            return is_array($state[$sub] ?? null) ? $state[$sub] : [];
        }
        unset($state['homologation']);

        return $state;
    }

    /** @param list<Order> $orders */
    private function writeState(array $orders, array $state, ?string $sub = null): void
    {
        foreach ($orders as $order) {
            $current = self::orderJson($order, self::STATE_KEY);
            if ($sub !== null) {
                $current[$sub] = $state;
                $value = $current;
            } else {
                $value = $state;
                if (isset($current['homologation'])) {
                    $value['homologation'] = $current['homologation'];
                }
            }
            $order->addOtherInformations(self::STATE_KEY, $value);
            $this->entityManager->persist($order);
        }
        $this->entityManager->flush();
    }

    private function readFile(int $fileId): string
    {
        if ($fileId <= 0) {
            return '';
        }
        $file = $this->entityManager->getRepository(File::class)->find($fileId);

        return $file instanceof File ? (string) $file->getContent(true) : '';
    }

    private function logistics(People $provider): array
    {
        $value = $this->config($provider, self::CONFIG_LOGISTICS);
        $list = $value !== '' ? array_filter(array_map('trim', explode(',', $value))) : MercadoLivreInvoiceData::INVOICE_PENDING_LOGISTICS;

        return array_values($list);
    }

    private function nickname(People $provider): string
    {
        $id = (int) $provider->getId();
        if (!isset($this->nicknameCache[$id])) {
            $user = $this->client->getCurrentUser($provider);
            $this->nicknameCache[$id] = is_array($user) ? (string) ($user['nickname'] ?? '') : '';
        }

        return $this->nicknameCache[$id] ?: (string) $provider->getAlias();
    }

    private function config(People $provider, string $key): string
    {
        $config = $this->entityManager->getRepository(Config::class)->findOneBy(['people' => $provider, 'configKey' => $key]);

        return $config instanceof Config ? trim((string) $config->getConfigValue()) : '';
    }

    public static function orderJson(Order $order, string $key): array
    {
        $info = $order->getOtherInformations(true);
        $value = is_object($info) && isset($info->$key) ? $info->$key : null;

        return (is_array($value) || is_object($value)) ? (json_decode(json_encode($value), true) ?: []) : [];
    }
}
