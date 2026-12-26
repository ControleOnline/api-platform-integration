<?php

namespace ControleOnline\Service\MercadoLivre;

use ControleOnline\Entity\Category;
use ControleOnline\Entity\Invoice;
use ControleOnline\Entity\Order;
use ControleOnline\Entity\OrderInvoice;
use ControleOnline\Entity\PaymentType;
use ControleOnline\Entity\People;
use ControleOnline\Entity\Status;
use ControleOnline\Entity\Wallet;
use ControleOnline\Service\Client\MercadoLivreClient;
use ControleOnline\Service\MercadoLivreService;
use ControleOnline\Service\PeopleService;
use ControleOnline\Service\StatusService;
use ControleOnline\Service\WalletService;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Books the financial result of each Mercado Livre sale and the monthly billing charges as invoices
 * (ControleOnline/api-platform-integration#173). It runs after the order import, never inside it: the console
 * command mercadolivre:finance:sync (backfill) and the maintenance routine mercadolivre_finance_sync (new and
 * changed orders). Every invoice it creates carries other_informations.MercadoLivre.generated_by = ml_finance and a
 * stable ml_finance_key, so a re-run updates the same rows and the whole set can be removed or rebuilt.
 *
 * It never calls InvoiceService::createInvoice with the order: that marks the order as paid and would override the
 * status synchronized from Mercado Livre. The link goes straight to order_invoice.
 */
class MercadoLivreOrderFinanceService
{
    public const GENERATED_BY = 'ml_finance';
    public const META_KEY = 'MercadoLivre';
    public const ORDER_STATE_KEY = 'MercadoLivreFinance';
    public const WALLET_NAME = 'Mercado Pago';
    public const PAYMENT_TYPE_NAME = 'Mercado Pago';
    public const COMPETENCE_PAYMENT_TYPE_NAME = 'Custo apropriado (sem caixa)';
    /** Bump to re-book already synced orders (2 = own costs: courier, cost of goods, packaging, #407). */
    public const FINANCE_VERSION = 2;

    private const MERCADO_LIVRE_DOCUMENT = '03007331000141';
    private const MERCADO_LIVRE_NAME = 'Mercado Livre (Ebazar.com.br Ltda)';
    private const MERCADO_PAGO_DOCUMENT = '10573521000191';
    private const MERCADO_PAGO_NAME = 'Mercado Pago Instituição de Pagamento Ltda';
    private const MERCADO_PAGO_API = 'https://api.mercadopago.com';
    /** Billing API: periods page size limit and 5 requests per minute per resource (#189). */
    private const BILLING_PERIODS_PAGE = 12;
    private const BILLING_SPACING_SECONDS = 12.5;

    private float $lastBillingCall = 0.0;
    /** invoice.other_informations is stored double encoded (a JSON string), so match without the quotes. */
    private const MANAGED_LIKE = '%generated_by%' . self::GENERATED_BY . '%';

    /** @var array<string, mixed> per-run cache of categories, people, wallet, statuses */
    private array $cache = [];

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly MercadoLivreService $mercadoLivreService,
        private readonly MercadoLivreClient $mercadoLivreClient,
        private readonly PeopleService $peopleService,
        private readonly WalletService $walletService,
        private readonly StatusService $statusService,
        private readonly ?MercadoLivreFeesService $feesService = null,
    ) {
    }

    /**
     * Orders that need (re)booking: never booked, changed since the last booking, or with an unreleased sale whose
     * release date already arrived. $all ignores that and takes every ML sale of the company.
     *
     * @return list<int>
     */
    public function findOrdersToSync(People $provider, bool $all = false, ?string $since = null, int $limit = 0): array
    {
        $sql = "SELECT o.id FROM orders o
                 WHERE o.provider_id = :provider AND o.app = :app AND o.order_type = 'sale'";
        $versionPath = "IF(JSON_VALID(o.other_informations), JSON_EXTRACT(o.other_informations, '$.MercadoLivreFinance.version'), NULL)";
        $params = ['provider' => $provider->getId(), 'app' => Order::APP_MERCADO_LIVRE];
        if ($since !== null) {
            $sql .= ' AND o.order_date >= :since';
            $params['since'] = $since;
        }
        if (!$all) {
            $sql .= " AND (
                    COALESCE(CAST(JSON_UNQUOTE($versionPath) AS UNSIGNED), 0) < " . self::FINANCE_VERSION . "
                 OR IF(JSON_VALID(o.other_informations), JSON_EXTRACT(o.other_informations, '$.MercadoLivreFinance.synced_at'), NULL) IS NULL
                 OR o.alter_date > JSON_UNQUOTE(IF(JSON_VALID(o.other_informations), JSON_EXTRACT(o.other_informations, '$.MercadoLivreFinance.synced_at'), NULL))
                 OR EXISTS (SELECT 1 FROM order_invoice oi INNER JOIN invoice i ON i.id = oi.invoice_id
                             INNER JOIN status s ON s.id = i.status_id
                             WHERE oi.order_id = o.id AND s.real_status <> 'closed' AND i.due_date <= CURDATE()
                               AND i.other_informations LIKE :managed)
            )";
            $params['managed'] = self::MANAGED_LIKE;
        }
        $sql .= ' ORDER BY o.order_date ASC';
        if ($limit > 0) {
            $sql .= ' LIMIT ' . (int) $limit;
        }

        return array_map('intval', $this->connection()->fetchFirstColumn($sql, $params));
    }

    /**
     * Books one order. Returns the entries written and the reconciliation of each payment.
     */
    public function syncOrder(Order $order): array
    {
        $provider = $order->getProvider();
        $remoteId = $this->remoteOrderId($order);
        if (!$provider instanceof People || $remoteId === '') {
            return ['order_id' => $order->getId(), 'skipped' => 'not_mercadolivre'];
        }

        $payload = $this->mercadoLivreClient->getOrder($remoteId, $provider);
        if (!is_array($payload)) {
            return ['order_id' => $order->getId(), 'remote_id' => $remoteId, 'error' => 'order_fetch_failed'];
        }

        $payments = [];
        $usedFallback = false;
        foreach ((array) ($payload['payments'] ?? []) as $orderPayment) {
            $paymentId = trim((string) ($orderPayment['id'] ?? ''));
            if ($paymentId === '') {
                continue;
            }
            $payment = $this->mercadoLivreClient->requestApi('GET', self::MERCADO_PAGO_API . '/v1/payments/' . rawurlencode($paymentId), [], $provider);
            if (is_array($payment) && isset($payment['id'])) {
                $payments[] = $payment;
            } else {
                $payments[] = $orderPayment;
                $usedFallback = true;
            }
        }

        $costs = null;
        $shipmentId = trim((string) ($payload['shipping']['id'] ?? ''));
        if ($usedFallback && $shipmentId !== '') {
            $costs = $this->mercadoLivreClient->requestApi('GET', '/shipments/' . rawurlencode($shipmentId) . '/costs', [], $provider);
        }

        $breakdown = MercadoLivreFinanceBreakdown::forSale($payload, $payments, is_array($costs) ? $costs : null);
        $ownDelivery = $this->ownDeliveryCost($order, $provider, $shipmentId);
        // Own costs (courier, cost of the goods, packaging) become invoices of the order too (#407).
        $items = $this->orderItems($order, $provider);
        $reconciled = $breakdown['reconciliation'];
        $gross = array_sum(array_map(static fn (array $row): float => (float) $row['gross'], $reconciled));
        $refundedTotal = array_sum(array_map(static fn (array $row): float => (float) $row['refunded'], $reconciled));
        $ownEntries = MercadoLivreOrderCosts::forOrder($items, [
            'date' => MercadoLivreFinanceBreakdown::date($payload['date_created'] ?? null) ?? date('Y-m-d'),
            'cancelled' => strtolower((string) ($payload['status'] ?? '')) === 'cancelled',
            'fully_refunded' => $gross > 0 && $refundedTotal >= $gross,
            'order_remote_id' => $remoteId,
            'own_delivery_cost' => $ownDelivery,
            'own_delivery_source' => 'configured',
        ]);
        $breakdown['entries'] = array_merge($breakdown['entries'], $ownEntries);

        $connection = $this->connection();
        $connection->beginTransaction();
        try {
            $written = $this->upsertEntries($provider, $order, $breakdown['entries'], $this->findOrderManagedInvoices($order), [
                'order_remote_id' => $remoteId,
                'logistic_type' => self::readShipmentLogisticType($order),
            ]);
            $this->entityManager->flush();
            $this->markOrderSynced($order, $breakdown['reconciliation'], $ownDelivery, $items);
            $this->recomputeWalletBalance($provider);
            $connection->commit();
        } catch (\Throwable $exception) {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
            throw $exception;
        }

        return [
            'order_id' => $order->getId(),
            'remote_id' => $remoteId,
            'entries' => $written,
            'reconciliation' => $breakdown['reconciliation'],
            'own_delivery_cost' => $ownDelivery,
        ];
    }

    /**
     * Conference of one order (api-platform-integration#407): order -> linked invoices -> cost per product -> profit.
     * Managed invoices (generated_by ml_finance) count for the profit; invoices added by hand stay listed apart and
     * are never touched or counted.
     *
     * @return array<string, mixed>
     */
    public function orderFinance(People $provider, Order $order): array
    {
        $rows = $this->connection()->fetchAllAssociative(
            'SELECT i.id, i.price, i.due_date, i.description, i.other_informations, s.real_status, oi.real_price,
                    pp.name AS payer_name, pr.name AS receiver_name
               FROM order_invoice oi INNER JOIN invoice i ON i.id = oi.invoice_id
               INNER JOIN status s ON s.id = i.status_id
               LEFT JOIN people pp ON pp.id = i.payer_id LEFT JOIN people pr ON pr.id = i.receiver_id
              WHERE oi.order_id = :order ORDER BY i.due_date ASC, i.id ASC',
            ['order' => $order->getId()]
        );
        $managed = [];
        $manual = [];
        foreach ($rows as $row) {
            $info = $row['other_informations'] ?? null;
            $decoded = is_string($info) ? json_decode($info, true) : null;
            if (is_string($decoded)) {
                $decoded = json_decode($decoded, true);
            }
            $meta = is_array($decoded) && is_array($decoded[self::META_KEY] ?? null) ? $decoded[self::META_KEY] : [];
            $line = [
                'id' => (int) $row['id'],
                'amount' => round((float) $row['real_price'], 2),
                'due_date' => $row['due_date'],
                'description' => $row['description'],
                'paid' => $row['real_status'] === 'closed',
                'payer' => $row['payer_name'],
                'receiver' => $row['receiver_name'],
            ];
            if (($meta['generated_by'] ?? null) === self::GENERATED_BY) {
                $managed[] = $line + [
                    'key' => $meta['ml_finance_key'] ?? null,
                    'category' => (string) ($meta['invoice_purpose'] ?? ''),
                    'kind' => $meta['financial_kind'] ?? null,
                    'cash' => ($meta['cash_effect'] ?? true) !== false,
                    'meta' => $meta,
                ];
            } else {
                $manual[] = $line;
            }
        }
        $state = $this->orderState($order);
        $items = array_map(static fn (array $item): array => $item, $this->orderItems($order, $provider));

        return [
            'order_id' => $order->getId(),
            'remote_id' => $this->remoteOrderId($order),
            'synced_at' => $state['synced_at'] ?? null,
            'invoices' => $managed,
            'manual_invoices' => $manual,
            'items_cost' => array_map(static fn (array $item): array => [
                'order_product_id' => $item['order_product_id'], 'product_id' => $item['product_id'], 'product' => $item['name'], 'quantity' => $item['quantity'],
                'unit_cost' => $item['unit_cost'], 'cost_source' => $item['cost_source'], 'cost_estimated' => $item['cost_estimated'], 'supplier_id' => $item['supplier_id'],
                'packaging_unit' => $item['packaging_unit'],
            ], $items),
        ] + MercadoLivreOrderProfit::compute($managed, $items, isset($state['reported_net']) ? (float) $state['reported_net'] : null);
    }

    /** A Mercado Livre order of the company by local id or Mercado Livre id (external code). */
    public function findCompanyOrder(People $provider, string $id): ?Order
    {
        $id = trim($id);
        if ($id === '') {
            return null;
        }
        $found = $this->connection()->fetchOne(
            "SELECT o.id FROM orders o WHERE o.provider_id = :provider AND o.app = :app AND o.order_type = 'sale'
                AND (o.id = :numeric OR o.external_code = :id) ORDER BY (o.external_code = :id) DESC LIMIT 1",
            ['provider' => $provider->getId(), 'app' => Order::APP_MERCADO_LIVRE, 'numeric' => ctype_digit($id) ? (int) $id : 0, 'id' => $id]
        );

        return $found ? $this->findOrder((int) $found) : null;
    }

    private function orderState(Order $order): array
    {
        $info = json_decode((string) json_encode($order->getOtherInformations(true)), true);
        $state = is_array($info) ? ($info[self::ORDER_STATE_KEY] ?? []) : [];

        return is_array($state) ? $state : [];
    }

    /**
     * What the company pays its own courier for a Flex order (api-platform-integration#251): config
     * mercado-livre-flex-cost, by the region of the buyer zip when regions are configured. Kept on the order
     * (other_informations.MercadoLivreFinance.own_delivery_cost) and booked as a payable invoice of the order
     * (category own_delivery, api-platform-integration#407).
     */
    private function ownDeliveryCost(Order $order, People $provider, string $shipmentId): ?float
    {
        if ($this->feesService === null || self::readShipmentLogisticType($order) !== 'self_service') {
            return null;
        }
        $zip = null;
        if ($shipmentId !== '' && $this->feesService->hasFlexRegions($provider)) {
            $shipment = $this->mercadoLivreClient->getShipment($shipmentId, $provider);
            $zip = is_array($shipment) ? (string) ($shipment['receiver_address']['zip_code'] ?? $shipment['destination']['shipping_address']['zip_code'] ?? '') : null;
        }

        return $this->feesService->flexDeliveryCost($provider, $zip);
    }

    /**
     * Books the monthly billing charges that are not taken from a sale (Product Ads, Full, advance of money, fees
     * charged on the invoice). $periods = how many monthly periods back (the API keeps about 13).
     * The billing API allows 5 requests per minute per resource (api-platform-integration#189): the calls are
     * spaced and a period that does not fit before $deadline is returned in "pending" for a follow-up run.
     * $onlyKeys limits the run to those period keys.
     */
    public function syncBilling(People $provider, int $periods = 2, ?array $onlyKeys = null, ?int $deadline = null): array
    {
        $list = ['results' => []];
        $periods = max(1, min(24, $periods));
        for ($offset = 0; $offset < $periods; $offset += self::BILLING_PERIODS_PAGE) {
            $page = $this->billingRequest($provider, '/billing/integration/monthly/periods', [
                'group' => 'ML', 'document_type' => 'BILL', 'offset' => $offset, 'limit' => min(self::BILLING_PERIODS_PAGE, $periods - $offset),
            ]);
            if (!is_array($page)) {
                $this->connection()->close();

                return ['success' => false, 'error' => 'billing_periods_failed'];
            }
            $results = (array) ($page['results'] ?? []);
            array_push($list['results'], ...$results);
            if (count($results) < self::BILLING_PERIODS_PAGE || $offset + count($results) >= (int) ($page['total'] ?? 0)) {
                break;
            }
        }
        if ($onlyKeys !== null) {
            $list['results'] = array_values(array_filter($list['results'], static fn ($period): bool => in_array((string) ($period['key'] ?? ''), $onlyKeys, true)));
        }

        $summary = [];
        $pending = [];
        foreach ((array) ($list['results'] ?? []) as $period) {
            $key = (string) ($period['key'] ?? '');
            if ($key === '') {
                continue;
            }
            // A period takes at least 3 spaced calls; leave it for the follow-up if they do not fit.
            if ($deadline !== null && time() + 3 * self::BILLING_SPACING_SECONDS > $deadline) {
                $pending[] = $key;
                continue;
            }
            $ml = $this->fetchBillingDetails($provider, sprintf('/billing/integration/periods/key/%s/group/ML/details', $key));
            $full = $this->fetchBillingDetails($provider, sprintf('/billing/integration/periods/key/%s/group/ML/full/details', $key));
            $mp = $this->fetchBillingDetails($provider, sprintf('/billing/integration/periods/key/%s/group/MP/details', $key));
            if ($ml === null || $full === null || $mp === null) {
                $this->connection()->close();
                $summary[$key] = ['error' => 'billing_details_failed'];
                continue;
            }
            // The spaced calls above leave the DB connection idle longer than the tenant wait_timeout (15 s):
            // close it so DBAL reconnects on the next query (#192).
            $this->connection()->close();
            $closed = strtoupper((string) ($period['period_status'] ?? '')) === 'CLOSED';
            $entries = MercadoLivreFinanceBreakdown::forBillingPeriod($key, $ml, $full, $mp, $closed);

            $connection = $this->connection();
            $connection->beginTransaction();
            try {
                $written = $this->upsertEntries($provider, null, $entries, $this->findBillingManagedInvoices($key), [
                    'billing_period' => $key,
                    'billing_period_status' => $period['period_status'] ?? null,
                    'billing_period_amount' => $period['amount'] ?? null,
                ]);
                $this->entityManager->flush();
                $this->recomputeWalletBalance($provider);
                $connection->commit();
            } catch (\Throwable $exception) {
                if ($connection->isTransactionActive()) {
                    $connection->rollBack();
                }
                throw $exception;
            }
            $summary[$key] = [
                'status' => $period['period_status'] ?? null,
                'invoice_amount' => $period['amount'] ?? null,
                'entries' => $written,
            ];
        }

        $this->connection()->close();

        return ['success' => true, 'periods' => $summary, 'pending' => $pending];
    }

    /** Spaced billing call (5 requests/minute) with one retry after the rate-limit window. */
    private function billingRequest(People $provider, string $path, array $query): ?array
    {
        for ($attempt = 0; $attempt < 2; $attempt++) {
            $wait = $this->lastBillingCall + ($attempt === 0 ? self::BILLING_SPACING_SECONDS : 61) - microtime(true);
            if ($wait > 0) {
                usleep((int) ($wait * 1000000));
            }
            // The client reads the access token from the DB: reconnect after the idle wait (wait_timeout 15 s, #192).
            $this->connection()->close();
            $this->lastBillingCall = microtime(true);
            $data = $this->mercadoLivreClient->requestApi('GET', $path, ['query' => $query], $provider);
            if (is_array($data) && !isset($data['status']) && !isset($data['error'])) {
                return $data;
            }
        }

        return null;
    }

    /** Removes every invoice this service created for the company (undo). */
    public function purge(People $provider): int
    {
        $ids = array_map('intval', $this->connection()->fetchFirstColumn(
            'SELECT id FROM invoice WHERE (payer_id = :company OR receiver_id = :company) AND other_informations LIKE :managed',
            ['company' => $provider->getId(), 'managed' => self::MANAGED_LIKE]
        ));
        $connection = $this->connection();
        $connection->beginTransaction();
        try {
            foreach ($ids as $id) {
                $invoice = $this->entityManager->getRepository(Invoice::class)->find($id);
                if ($invoice instanceof Invoice) {
                    $this->removeInvoice($invoice);
                }
            }
            $this->entityManager->flush();
            $this->recomputeWalletBalance($provider);
            $connection->executeStatement(
                "UPDATE orders SET other_informations = IF(JSON_VALID(other_informations), JSON_REMOVE(other_informations, '$.MercadoLivreFinance'), other_informations), alter_date = alter_date
                  WHERE provider_id = :company AND app = :app AND JSON_VALID(other_informations)
                    AND IF(JSON_VALID(other_informations), JSON_EXTRACT(other_informations, '$.MercadoLivreFinance'), NULL) IS NOT NULL",
                ['company' => $provider->getId(), 'app' => Order::APP_MERCADO_LIVRE]
            );
            $connection->commit();
        } catch (\Throwable $exception) {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
            throw $exception;
        }

        return count($ids);
    }

    public function runAsProviderAdmin(People $provider, callable $fn): mixed
    {
        return $this->mercadoLivreService->runAsProviderAdmin($provider, $fn);
    }

    /** @return list<People> */
    public function listConnectedProviders(): array
    {
        return $this->mercadoLivreService->listConnectedProviders();
    }

    public function clearCache(): void
    {
        $this->cache = [];
    }

    public function findOrder(int $orderId): ?Order
    {
        $order = $this->entityManager->getRepository(Order::class)->find($orderId);

        return $order instanceof Order ? $order : null;
    }

    /** Routine bookkeeping on the company (people.other_informations.MercadoLivreFinance). */
    public function getRoutineState(People $provider): array
    {
        $info = json_decode((string) json_encode($provider->getOtherInformations(true)), true);
        $state = is_array($info) ? ($info[self::ORDER_STATE_KEY] ?? []) : [];

        return is_array($state) ? $state : [];
    }

    public function storeRoutineState(People $provider, array $patch): void
    {
        $provider->addOtherInformations(self::ORDER_STATE_KEY, array_merge($this->getRoutineState($provider), $patch));
        $this->entityManager->persist($provider);
        $this->entityManager->flush();
    }

    /**
     * @param array<string, Invoice> $existing managed invoices by ml_finance_key
     * @return list<array{key: string, invoice_id: ?int, amount: float, category: string, paid: bool}>
     */
    private function upsertEntries(People $company, ?Order $order, array $entries, array $existing, array $extraMeta): array
    {
        $written = [];
        foreach ($entries as $entry) {
            $invoice = $existing[$entry['key']] ?? null;
            unset($existing[$entry['key']]);
            $invoice = $this->writeInvoice($company, $order, $entry, $invoice, $extraMeta);
            $written[] = [
                'key' => $entry['key'],
                'invoice_id' => $invoice->getId(),
                'kind' => $entry['kind'],
                'category' => $entry['category'],
                'amount' => $entry['amount'],
                'date' => $entry['date'],
                'paid' => $entry['paid'],
            ];
        }

        foreach ($existing as $stale) {
            $this->removeInvoice($stale);
        }

        return $written;
    }

    private function writeInvoice(People $company, ?Order $order, array $entry, ?Invoice $invoice, array $extraMeta): Invoice
    {
        $wallet = $this->wallet($company);
        $counterparty = $this->counterparty($entry['counterparty'], $order, $company);
        $isReceivable = $entry['kind'] === 'receivable';
        $cash = $entry['cash'] ?? true;
        $isNew = !$invoice instanceof Invoice;

        if ($isNew) {
            $invoice = new Invoice();
            $invoice->setPortion(1);
            $invoice->setInstallments(1);
        }

        $invoice->setPayer($isReceivable ? $counterparty : $company);
        $invoice->setReceiver($isReceivable ? $company : $counterparty);
        // Competence costs (cost of goods, packaging) move no money: no wallet (#407).
        $invoice->setSourceWallet($isReceivable || !$cash ? null : $wallet);
        $invoice->setDestinationWallet($isReceivable && $cash ? $wallet : null);
        $invoice->setPrice($entry['amount']);
        $invoice->setDueDate(new \DateTime($entry['date']));
        $invoice->setStatus($this->invoiceStatus($entry['paid']));
        $invoice->setPaymentType($cash ? $this->paymentType($company, $wallet) : $this->competencePaymentType($company));
        $invoice->setCategory($this->category($company, $entry['category']));
        $invoice->setDescription($entry['description']);
        $invoice->setInvoiceType(match ($entry['category']) {
            MercadoLivreFinanceBreakdown::CATEGORY_SALE, MercadoLivreFinanceBreakdown::CATEGORY_CREDIT, MercadoLivreFinanceBreakdown::CATEGORY_REFUND => Invoice::TYPE_INVOICE,
            MercadoLivreFinanceBreakdown::CATEGORY_DISCOUNT => Invoice::TYPE_DISCOUNT,
            MercadoLivreOrderCosts::CATEGORY_OWN_DELIVERY, MercadoLivreOrderCosts::CATEGORY_PRODUCT_COST, MercadoLivreOrderCosts::CATEGORY_PACKAGING => Invoice::TYPE_INVOICE,
            default => Invoice::TYPE_TAX,
        });

        // The wallet carries only what actually moved: paid entries.
        $applied = $entry['paid'] && $cash ? $entry['amount'] : 0.0;

        $info = $isNew ? [] : $this->readAllInformations($invoice);
        $info[self::META_KEY] = array_merge($extraMeta, $entry['meta'], [
            'marketplace' => Order::APP_MERCADO_LIVRE,
            'generated_by' => self::GENERATED_BY,
            'ml_finance_key' => $entry['key'],
            'invoice_purpose' => $entry['category'],
            'financial_kind' => $isReceivable ? 'account_receivable' : 'account_payable',
            'wallet_applied' => $applied,
            'cash_effect' => $cash,
            'synced_at' => date('Y-m-d H:i:s'),
        ]);
        $invoice->setOtherInformations($info);
        $this->entityManager->persist($invoice);

        if ($order instanceof Order) {
            $link = $isNew ? null : $this->entityManager->getRepository(OrderInvoice::class)->findOneBy(['order' => $order, 'invoice' => $invoice]);
            if (!$link instanceof OrderInvoice) {
                $link = new OrderInvoice();
                $link->setOrder($order);
                $link->setInvoice($invoice);
            }
            $link->setRealPrice($entry['amount']);
            $this->entityManager->persist($link);
        }

        $this->entityManager->flush();

        return $invoice;
    }

    private function removeInvoice(Invoice $invoice): void
    {
        foreach ($this->entityManager->getRepository(OrderInvoice::class)->findBy(['invoice' => $invoice]) as $link) {
            $this->entityManager->remove($link);
        }
        $this->entityManager->remove($invoice);
    }

    /**
     * wallet.balance is an integer column in the tenants: adding each entry would lose the cents every time.
     * The Mercado Pago wallet only moves through these entries, so its balance is the sum of the paid ones.
     */
    public function recomputeWalletBalance(People $company): void
    {
        $wallet = $this->wallet($company);
        $connection = $this->connection();
        $balance = (float) $connection->fetchOne(
            "SELECT COALESCE(SUM(CASE WHEN i.destination_wallet_id = :wallet THEN i.price ELSE 0 END), 0)
                  - COALESCE(SUM(CASE WHEN i.source_wallet_id = :wallet THEN i.price ELSE 0 END), 0)
               FROM invoice i INNER JOIN status s ON s.id = i.status_id
              WHERE (i.destination_wallet_id = :wallet OR i.source_wallet_id = :wallet) AND s.real_status = 'closed'",
            ['wallet' => $wallet->getId()]
        );
        $connection->executeStatement('UPDATE wallet SET balance = :balance WHERE id = :wallet', ['balance' => (int) round($balance), 'wallet' => $wallet->getId()]);
        $wallet->setBalance((int) round($balance));
    }

    /** @return array<string, Invoice> */
    private function findOrderManagedInvoices(Order $order): array
    {
        $ids = $this->connection()->fetchFirstColumn(
            'SELECT i.id FROM order_invoice oi INNER JOIN invoice i ON i.id = oi.invoice_id
              WHERE oi.order_id = :order AND i.other_informations LIKE :managed',
            ['order' => $order->getId(), 'managed' => self::MANAGED_LIKE]
        );

        return $this->loadByKey($ids);
    }

    /** @return array<string, Invoice> */
    private function findBillingManagedInvoices(string $periodKey): array
    {
        $ids = $this->connection()->fetchFirstColumn(
            'SELECT id FROM invoice WHERE other_informations LIKE :managed AND other_informations LIKE :period',
            [
                'managed' => self::MANAGED_LIKE,
                'period' => '%billing:' . $periodKey . ':%',
            ]
        );

        return $this->loadByKey($ids);
    }

    /** @return array<string, Invoice> */
    private function loadByKey(array $ids): array
    {
        $invoices = [];
        foreach ($ids as $id) {
            $invoice = $this->entityManager->getRepository(Invoice::class)->find((int) $id);
            if (!$invoice instanceof Invoice) {
                continue;
            }
            $key = (string) ($this->readMeta($invoice)['ml_finance_key'] ?? '');
            if ($key === '' || isset($invoices[$key])) {
                $this->removeInvoice($invoice); // duplicate or unkeyed leftover
                continue;
            }
            $invoices[$key] = $invoice;
        }

        return $invoices;
    }

    /**
     * All the rows of a billing details resource. The API sometimes answers a page with fewer rows than "total"
     * while last_id is already the last one (#203): fetch again (up to 3 times) and merge by detail_id.
     */
    private function fetchBillingDetails(People $provider, string $path): ?array
    {
        $rows = [];
        $total = 0;
        for ($attempt = 0; $attempt < 3; $attempt++) {
            $fromId = 0;
            for ($page = 0; $page < 50; $page++) {
                $data = $this->billingRequest($provider, $path, ['document_type' => 'BILL', 'limit' => 1000, 'from_id' => $fromId, 'sort_by' => 'ID', 'order_by' => 'ASC']);
                if (!is_array($data)) {
                    return null;
                }
                $total = max($total, (int) ($data['total'] ?? 0));
                $results = is_array($data['results'] ?? null) ? $data['results'] : [];
                foreach ($results as $row) {
                    $id = (string) ($row['charge_info']['detail_id'] ?? '');
                    $id === '' ? $rows[] = $row : $rows[$id] = $row;
                }
                $lastId = (int) ($data['last_id'] ?? 0);
                if ($results === [] || count($rows) >= $total || $lastId <= $fromId) {
                    break;
                }
                $fromId = $lastId;
            }
            if (count($rows) >= $total) {
                break;
            }
        }
        // Still incomplete: fail the period (keeps what was booked) instead of booking partial charges.
        return count($rows) < $total ? null : array_values($rows);
    }

    private function markOrderSynced(Order $order, array $reconciliation, ?float $ownDeliveryCost = null, array $items = []): void
    {
        $differences = array_values(array_filter($reconciliation, static fn (array $row): bool => abs((float) ($row['difference'] ?? 0)) > 0.01));
        $state = json_encode([
            'synced_at' => date('Y-m-d H:i:s'),
            'payments' => count($reconciliation),
            'net' => round(array_sum(array_map(static fn (array $row): float => (float) $row['computed_net'], $reconciliation)), 2),
            'divergent' => $differences !== [],
            'own_delivery_cost' => $ownDeliveryCost,
            'reported_net' => ($reported = array_filter(array_map(static fn (array $row) => $row['reported_net'] ?? null, $reconciliation), static fn ($value): bool => $value !== null)) === [] ? null : round(array_sum($reported), 2),
            'version' => self::FINANCE_VERSION,
            'items' => array_map(static fn (array $item): array => [
                'order_product_id' => $item['order_product_id'], 'product_id' => $item['product_id'], 'quantity' => $item['quantity'],
                'unit_cost' => $item['unit_cost'], 'cost_source' => $item['cost_source'], 'cost_estimated' => $item['cost_estimated'],
                'supplier_id' => $item['supplier_id'], 'packaging_unit' => $item['packaging_unit'],
            ], $items),
        ]);
        // Plain SQL: keeps alter_date and does not fire the order listeners (status, push, websocket).
        $this->connection()->executeStatement(
            "UPDATE orders SET other_informations = JSON_SET(COALESCE(other_informations, '{}'), '$.MercadoLivreFinance', JSON_EXTRACT(:state, '$')),
                    alter_date = alter_date
              WHERE id = :id AND (other_informations IS NULL OR JSON_VALID(other_informations))",
            ['state' => $state, 'id' => $order->getId()]
        );
    }

    private function counterparty(string $kind, ?Order $order, ?People $company = null): People
    {
        // Own costs (#407): the supplier of the item when known, else the company itself (courier not registered yet).
        if (str_starts_with($kind, 'supplier:')) {
            $supplier = $this->entityManager->getRepository(People::class)->find((int) substr($kind, 9));
            if ($supplier instanceof People) {
                return $supplier;
            }
        }
        if (($kind === 'courier' || $kind === 'self' || str_starts_with($kind, 'supplier:')) && $company instanceof People) {
            return $company;
        }

        if ($kind === 'buyer' && $order instanceof Order) {
            $buyer = $order->getPayer() ?? $order->getClient();
            if ($buyer instanceof People) {
                return $buyer;
            }
        }

        return $kind === 'mercadopago'
            ? $this->cache['people_mp'] ??= $this->peopleService->discoveryPeople(self::MERCADO_PAGO_DOCUMENT, null, [], self::MERCADO_PAGO_NAME, 'J')
            : $this->cache['people_ml'] ??= $this->peopleService->discoveryPeople(self::MERCADO_LIVRE_DOCUMENT, null, [], self::MERCADO_LIVRE_NAME, 'J');
    }

    private function wallet(People $company): Wallet
    {
        $key = 'wallet_' . $company->getId();

        return $this->cache[$key] ??= $this->walletService->discoverWallet($company, self::WALLET_NAME);
    }

    private function paymentType(People $company, Wallet $wallet): PaymentType
    {
        $key = 'payment_type_' . $company->getId();
        if (!isset($this->cache[$key])) {
            $paymentType = $this->walletService->discoverPaymentType($company, [
                'paymentType' => self::PAYMENT_TYPE_NAME,
                'frequency' => 'single',
                'installments' => 'single',
            ]);
            $this->walletService->discoverWalletPaymentType($wallet, $paymentType, 'mercadopago');
            $this->cache[$key] = $paymentType;
        }

        return $this->cache[$key];
    }

    /** Payment type of the competence costs (no wallet, no money moved). */
    private function competencePaymentType(People $company): PaymentType
    {
        $key = 'competence_payment_type_' . $company->getId();

        return $this->cache[$key] ??= $this->walletService->discoverPaymentType($company, [
            'paymentType' => self::COMPETENCE_PAYMENT_TYPE_NAME,
            'frequency' => 'single',
            'installments' => 'single',
        ]);
    }

    /**
     * Items sold with the cost snapshot used by the own cost entries (#407). Components of a kit are not counted
     * (their parent line carries the price).
     *
     * @return list<array>
     */
    private function orderItems(Order $order, People $provider): array
    {
        $rows = $this->connection()->fetchAllAssociative(
            'SELECT op.id, op.product_id, op.quantity, op.price, p.product AS name
               FROM order_product op INNER JOIN product p ON p.id = op.product_id
              WHERE op.order_id = :order AND op.order_product_id IS NULL ORDER BY op.id ASC',
            ['order' => $order->getId()]
        );
        $items = [];
        foreach ($rows as $row) {
            $unitPrice = (float) $row['price'];
            $costs = $this->feesService?->orderItemCosts($provider, (int) $row['product_id'], $unitPrice) ?? [
                'unit_cost' => null, 'cost_source' => null, 'cost_estimated' => true, 'supplier_id' => null, 'packaging_unit' => 0.0, 'packaging_source' => 'none',
            ];
            $items[] = [
                'order_product_id' => (int) $row['id'],
                'product_id' => (int) $row['product_id'],
                'name' => (string) $row['name'],
                'quantity' => (float) $row['quantity'],
                'unit_price' => $unitPrice,
            ] + $costs;
        }

        return $items;
    }

    private function invoiceStatus(bool $paid): Status
    {
        $key = $paid ? 'status_paid' : 'status_pending';

        return $this->cache[$key] ??= $paid
            ? $this->statusService->discoveryStatus('closed', 'paid', 'invoice')
            : $this->statusService->discoveryStatus('pending', 'waiting payment', 'invoice');
    }

    private function category(People $company, string $category): Category
    {
        $definition = MercadoLivreFinanceBreakdown::CATEGORIES[$category] ?? MercadoLivreFinanceBreakdown::CATEGORIES[MercadoLivreFinanceBreakdown::CATEGORY_OTHER];
        $cacheKey = 'category_' . $company->getId() . '_' . $category;
        if (isset($this->cache[$cacheKey])) {
            return $this->cache[$cacheKey];
        }

        $parent = $this->findOrCreateCategory($company, MercadoLivreFinanceBreakdown::PARENT_CATEGORY_NAME, $definition['context'], null);

        return $this->cache[$cacheKey] = $this->findOrCreateCategory($company, $definition['name'], $definition['context'], $parent);
    }

    private function findOrCreateCategory(People $company, string $name, string $context, ?Category $parent): Category
    {
        $criteria = ['company' => $company, 'name' => $name, 'context' => $context];
        $category = $this->entityManager->getRepository(Category::class)->findOneBy($criteria);
        if ($category instanceof Category) {
            return $category;
        }
        $category = new Category();
        $category->setCompany($company);
        $category->setName($name);
        $category->setContext($context);
        if ($parent instanceof Category) {
            $category->setParent($parent);
        }
        $category->setColor($context === 'receive' ? '#16A34A' : '#F59E0B');
        $category->setIcon($context === 'receive' ? 'cart-arrow-down' : 'receipt');
        $this->entityManager->persist($category);
        $this->entityManager->flush();

        return $category;
    }

    private function readMeta(Invoice $invoice): array
    {
        $meta = $this->readAllInformations($invoice)[self::META_KEY] ?? [];

        return is_array($meta) ? $meta : [];
    }

    private function readAllInformations(Invoice $invoice): array
    {
        $raw = $invoice->getOtherInformations(false);
        $decoded = is_string($raw) ? json_decode($raw, true) : (is_array($raw) ? $raw : json_decode((string) json_encode($raw), true));
        // Some rows were stored double encoded (json string of a json string).
        if (is_string($decoded)) {
            $decoded = json_decode($decoded, true);
        }

        return is_array($decoded) ? $decoded : [];
    }

    private function remoteOrderId(Order $order): string
    {
        $info = json_decode((string) json_encode($order->getOtherInformations(true)), true);
        $remote = is_array($info) ? (string) ($info[self::META_KEY]['id'] ?? '') : '';

        return $remote !== '' ? $remote : trim((string) $order->getExternalCode());
    }

    private static function readShipmentLogisticType(Order $order): ?string
    {
        $summary = MercadoLivreService::readOrderShipment($order);

        return isset($summary['logistic_type']) ? (string) $summary['logistic_type'] : null;
    }

    private function connection(): Connection
    {
        return $this->entityManager->getConnection();
    }
}
