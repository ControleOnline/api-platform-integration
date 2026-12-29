<?php

namespace ControleOnline\Service\MercadoLivre;

use ControleOnline\Entity\Order;
use ControleOnline\Entity\OrderProduct;
use ControleOnline\Entity\People;
use ControleOnline\Service\Client\MercadoLivreClient;
use ControleOnline\Service\Marketplace\Jobs\MarketplaceJobService;
use ControleOnline\Service\Marketplace\Jobs\MercadoLivreLabelCacheJob;
use ControleOnline\Service\MercadoLivreService;
use ControleOnline\Service\Picking\PickingLedger;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Day labels for the conference display: lists the Mercado Livre shipments that still go out from here
 * (Flex, agency, collection; never Full nor returns), prints their labels in one go and resolves a scanned
 * label back to the order and product to pack.
 */
class MercadoLivreShippingService
{
    private const LOOKBACK_DAYS = 7;
    private const LABEL_BATCH = 50;
    private const FINAL_STATUSES = ['shipped', 'delivered', 'cancelled', 'not_delivered'];
    /** A stored shipment summary older than this is read again from Mercado Livre when its label is scanned. */
    private const SCAN_REFRESH_SECONDS = 300;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly MercadoLivreClient $mercadoLivreClient,
        private readonly MercadoLivreService $mercadoLivreService,
        private readonly PickingLedger $pickingLedger,
        private readonly ?MercadoLivreLabelCacheService $labelCache = null,
        private readonly ?MarketplaceJobService $jobService = null,
    ) {}

    /**
     * Label shipments of the last days, one entry per shipment (a cart with several orders shares one
     * label): the ones that print now and the count of those Mercado Livre does not release yet.
     *
     * `$refreshOrderIds` (api-platform-integration#584): with `$refresh`, only the shipments holding one of these
     * orders are synced with Mercado Livre; the others keep what is stored. null syncs every shipment.
     *
     * @param list<int>|null $refreshOrderIds
     * @return array{printable: list<array{order: Order, orders: list<Order>, shipment: array}>, waiting: array<string, int>}
     */
    public function collectShipments(People $provider, bool $refresh = true, ?array $refreshOrderIds = null): array
    {
        $refreshWanted = $refreshOrderIds === null ? null : array_flip(array_map('intval', $refreshOrderIds));
        $since = new \DateTimeImmutable('-' . self::LOOKBACK_DAYS . ' days');
        $orders = $this->entityManager->getRepository(Order::class)->createQueryBuilder('o')
            ->andWhere('o.app = :app')
            ->andWhere('o.provider = :provider')
            ->andWhere('o.alterDate >= :since')
            ->setParameter('app', Order::APP_MERCADO_LIVRE)
            ->setParameter('provider', $provider)
            ->setParameter('since', $since)
            ->orderBy('o.orderDate', 'ASC')
            ->getQuery()
            ->getResult();

        /** @var array<string, array{order: Order, orders: list<Order>, shipment: array}> $groups */
        $groups = [];
        // Shipments packed today that already left (shipped): not pending any more, but part of "worked today".
        $workedFinal = [];
        // Shipped and not delivered yet (or failed today): candidates of "Entregas de hoje" (CON-1814).
        $finalGroups = [];
        $today = date('Y-m-d');
        foreach ($orders as $order) {
            if (!$order instanceof Order) {
                continue;
            }

            $shipment = MercadoLivreOrderShipmentStore::read($order);
            $shipmentId = (string) ($shipment['id'] ?? '');
            if ($shipmentId !== '' && in_array($shipment['status'] ?? '', self::FINAL_STATUSES, true)) {
                if (($shipment['status'] ?? '') !== 'cancelled' && str_starts_with((string) ($shipment['packed_at'] ?? ''), $today)) {
                    $workedFinal[$shipmentId]['orders'][] = $order;
                    $workedFinal[$shipmentId]['shipment'] = $shipment;
                }
                if (MercadoLivreDeliveryStatus::onList($shipment, $today)) {
                    $finalGroups[$shipmentId]['orders'][] = $order;
                    $finalGroups[$shipmentId]['shipment'] = $shipment;
                }
                continue;
            }
            if ($shipmentId === '') {
                continue;
            }

            if (isset($groups[$shipmentId])) {
                $groups[$shipmentId]['orders'][] = $order;
                continue;
            }

            $groups[$shipmentId] = ['order' => $order, 'orders' => [$order], 'shipment' => $shipment];
        }

        // Synced after grouping, so a scoped refresh also finds a wanted order that is not the first of its cart.
        // Every label tap used to sync all the week's shipments (one Mercado Livre call and one write each):
        // slow, and two taps waited on each other's row locks until MySQL gave up (prod 2026-12-28, 500).
        $synced = false;
        foreach ($groups as $shipmentId => $group) {
            if (!$refresh || !MercadoLivreShipmentSummary::needsSync($group['shipment'], MercadoLivreShipmentOrders::ids($group['orders']), $refreshWanted)) {
                continue;
            }
            $groups[$shipmentId]['shipment'] = $this->mercadoLivreService->shipments()->sync($group['order'], (string) $shipmentId, $provider) ?? $group['shipment'];
            $groups[$shipmentId]['synced'] = true;
            $synced = true;
        }

        $printable = [];
        $waiting = [];
        $waitingEntries = [];
        foreach ($groups as $group) {
            // Full refresh: as before, every cart's siblings take the shipment. Scoped: only the synced carts.
            $storeSiblings = $refresh && ($refreshWanted === null || !empty($group['synced']));
            unset($group['synced']);
            if ($storeSiblings) {
                foreach (array_slice($group['orders'], 1) as $sibling) {
                    $this->mercadoLivreService->shipments()->store($sibling, MercadoLivreShipmentOrders::mergeShipment($sibling, $group['shipment']));
                }
            }

            if (MercadoLivreShipmentSummary::isPrintable($group['shipment'])) {
                $printable[] = $group;
                continue;
            }

            $reason = MercadoLivreShipmentSummary::waitingReason($group['shipment']);
            if ($reason !== null) {
                $waiting[$reason] = ($waiting[$reason] ?? 0) + 1;
                $waitingEntries[] = $group + ['reason' => $reason];
            }
        }

        if ($refresh && ($refreshWanted === null || $synced)) {
            $this->entityManager->flush();
        }

        $labelCached = $this->labelCache?->isEnabled($provider) ? $this->labelCache->cachedShipments($provider) : [];
        if ($refresh && $refreshWanted === null && $this->labelCache?->isEnabled($provider)) {
            $this->queueMissingLabels($provider, $printable, $labelCached);
        }

        $deliveries = [];
        foreach ($groups as $group) {
            if (MercadoLivreDeliveryStatus::onList($group['shipment'], $today)) {
                $deliveries[] = ['orders' => $group['orders'], 'shipment' => $group['shipment']];
            }
        }

        return [
            'deliveries' => array_merge($deliveries, array_values($finalGroups)),
            'label_cached' => $labelCached,
            'printable' => $printable,
            'waiting' => $waiting,
            'waiting_entries' => $waitingEntries,
            'worked_final' => array_values($workedFinal),
            'print_danfe' => $this->mercadoLivreService->isLabelDanfeEnabled($provider),
        ];
    }

    /**
     * @return list<array{order: Order, orders: list<Order>, shipment: array}>
     */
    public function listPendingShipments(People $provider, bool $refresh = true, ?array $refreshOrderIds = null): array
    {
        return $this->collectShipments($provider, $refresh, $refreshOrderIds)['printable'];
    }

    /**
     * @param array{printable: list<array>, waiting?: array<string, int>} $collected
     */
    public function summarize(array $collected): array
    {
        $rows = [];
        $byMode = [];
        $today = date('Y-m-d');
        $worked = [];
        // Packed today and already gone (shipped/delivered): off "Embalados" (CON-1814), listed apart.
        $left = [];
        foreach ($collected['worked_final'] ?? [] as $entry) {
            $left[] = $this->workedRow($this->describe($entry['orders'], $entry['shipment']), true);
        }
        foreach ($collected['printable'] as $entry) {
            $shipment = $entry['shipment'];
            $mode = MercadoLivreShipmentSummary::modeLabel($shipment);
            $byMode[$mode] = ($byMode[$mode] ?? 0) + 1;
            $row = $this->describe($entry['orders'] ?? [$entry['order']], $shipment);
            $row['label_cached'] = !empty($collected['label_cached'][$row['shipment_id']]);
            $rows[] = $row;
            // Packed and not gone yet stays on the list, even when packed on an earlier day (ui-ppc#185 follow-up);
            // handed over at the agency/carrier is gone (CON-1814).
            if (MercadoLivreShipmentSummary::onPackedList($row['packed'], $row['packed_at'], $shipment['status'] ?? null, $today, $shipment['substatus'] ?? null)) {
                $worked[] = $this->workedRow($row);
            }
        }

        $deliveries = [];
        foreach ($collected['deliveries'] ?? [] as $entry) {
            $deliveries[] = $this->deliveryRow($this->describe($entry['orders'], $entry['shipment']), $entry['shipment']);
        }
        // Parcels that already left first (collected, on the way), then by delivery day.
        usort($deliveries, static fn (array $a, array $b): int => [(int) !$a['left'], (string) $a['delivery_day']] <=> [(int) !$b['left'], (string) $b['delivery_day']]);

        return [
            'total' => count($rows),
            'unprinted' => count(array_filter($rows, static fn (array $row): bool => !$row['printed'])),
            'by_mode' => $byMode,
            'waiting' => (object) ($collected['waiting'] ?? []),
            'print_danfe' => $collected['print_danfe'] ?? null,
            'shipments' => $rows,
            // Packed and still on the bench ("Embalados"), grouped by the screen per channel and delivery type (ui-ppc#22).
            'worked_today' => $worked,
            // Packed today and already left (Flex collected, shipped, delivered): not on "Embalados" any more.
            'left_today' => $left,
            // Due today and not delivered yet, with the Mercado Livre status in Portuguese (CON-1814): delivered or
            // cancelled is off; the `marketplace.shipment.updated` event refreshes it in real time.
            'delivery_today' => $deliveries,
        ];
    }

    /** Card of "Entregas de hoje": the worked row plus the shipment status and the delivery day. */
    private function deliveryRow(array $row, array $shipment): array
    {
        $status = MercadoLivreDeliveryStatus::describe($shipment, (bool) $row['packed']);

        return $this->workedRow($row, MercadoLivreShipmentSummary::hasLeft($shipment['status'] ?? null, $shipment['substatus'] ?? null)) + [
            'receiver_name' => $row['receiver_name'],
            'status' => (string) ($shipment['status'] ?? ''),
            'substatus' => (string) ($shipment['substatus'] ?? ''),
            'delivery_status' => $status['key'],
            'delivery_label' => $status['label'],
            'delivery_day' => MercadoLivreDeliveryStatus::deliveryDay($shipment),
        ];
    }

    /**
     * Compact row of a shipment worked today: order, channel, delivery type and products. The order travels
     * too, so a parcel that already left (not in `shipments` any more, sent in `left_today`) keeps its number;
     * `left` tells the screen it cannot go back to "A separar" (CON-1814).
     */
    private function workedRow(array $row, bool $left = false): array
    {
        return [
            'order_id' => $row['order_id'],
            'order_ids' => $row['order_ids'],
            'external_code' => $row['external_code'],
            'left' => $left,
            'shipment_id' => $row['shipment_id'],
            'channel' => $row['channel'],
            'mode' => $row['mode'],
            'logistic_type' => $row['logistic_type'],
            'packed_at' => $row['packed_at'],
            'products' => array_map(static fn (array $product): array => [
                'product_id' => $product['product_id'],
                'name' => $product['name'],
                'sku' => $product['sku'],
                'quantity' => $product['quantity'],
                'variation' => $product['variation'],
            ], $row['products']),
        ];
    }

    /**
     * @param list<int>|null $orderIds limit to these orders; null prints every pending shipment
     * @return array{documents: list<array{content_type: string, content_base64: string, shipments: list<string>}>, printed: list<int>, failed: list<array>}
     */
    /**
     * `$deliver(array $document)` (api-platform-integration#476): when given, every label document goes to it
     * (the thermal printer spool) instead of being returned, and its shipments are only marked as printed
     * once it returned; if it throws they land in `failed` and stay unprinted.
     */
    public function printLabels(People $provider, ?array $orderIds, bool $onlyUnprinted, string $responseType, ?People $printedBy = null, ?callable $deliver = null, bool $refresh = true): array
    {
        // The labels of some orders (one picking line) only sync those shipments (api-platform-integration#584).
        $collected = $this->collectShipments($provider, $refresh, $orderIds);
        $pending = $collected['printable'];
        if ($orderIds !== null) {
            // A parcel packed today that already left (Flex collected) prints again when asked by order (CON-1814);
            // "print everything pending" never takes it.
            foreach ($collected['worked_final'] ?? [] as $gone) {
                $pending[] = ['order' => $gone['orders'][0], 'orders' => $gone['orders'], 'shipment' => $gone['shipment']];
            }
            $wanted = array_flip(array_map('intval', $orderIds));
            $pending = array_values(array_filter($pending, fn (array $entry): bool => MercadoLivreShipmentOrders::hasAny($entry['orders'], $wanted)));
        }
        if ($onlyUnprinted) {
            $pending = array_values(array_filter($pending, fn (array $entry): bool => !$this->isPrinted($entry['shipment'])));
        }

        $documents = [];
        $printed = [];
        $failed = [];
        $labelOnly = !$this->mercadoLivreService->isLabelDanfeEnabled($provider);

        // Labels already in the cache (shipping_label_cache) print without asking Mercado Livre again;
        // the browser merges the documents into one batch.
        $now = date('Y-m-d H:i:s');
        $uncached = [];
        foreach ($pending as $entry) {
            $cached = $this->labelCache?->document($provider, $entry, $responseType, false);
            if ($cached === null) {
                $uncached[] = $entry;
                continue;
            }
            $document = [
                'content_type' => $cached['content_type'],
                'content_base64' => base64_encode($cached['content']),
                'shipments' => [(string) $entry['shipment']['id']],
                'label_pages' => $cached['label_pages'],
                'cached' => true,
            ];
            if (!$this->deliverDocument($deliver, $document, [$entry], $documents, $failed)) {
                continue;
            }
            $this->markPrinted($entry, $now, $printedBy);
            $printed[] = (int) $entry['order']->getId();
        }
        $pending = $uncached;

        foreach (MercadoLivreShipmentSummary::labelBatches($pending, self::LABEL_BATCH, $labelOnly) as $batch) {
            $ids = array_map(static fn (array $entry): string => (string) $entry['shipment']['id'], $batch);
            $result = $this->mercadoLivreClient->getShipmentLabels($ids, $responseType, $provider);
            $withDanfe = $labelOnly && !MercadoLivreShipmentSummary::isLabelOnlyShipment($batch[0]['shipment']);
            if ($withDanfe && is_array($result) && isset($result['content']) && $responseType === 'zpl2') {
                $result['content'] = MercadoLivreShipmentSummary::firstZplLabel((string) $result['content']);
            }
            if (!is_array($result) || !isset($result['content'])) {
                foreach ($batch as $entry) {
                    $failed[] = [
                        'order_id' => (int) $entry['order']->getId(),
                        'order_ids' => MercadoLivreShipmentOrders::ids($entry['orders']),
                        'shipment_id' => (string) $entry['shipment']['id'],
                        'error' => is_array($result) ? ($result['body']['message'] ?? $result['error'] ?? 'labels_request_failed') : 'labels_request_failed',
                    ];
                }
                continue;
            }

            $document = [
                'content_type' => $result['content_type'],
                'content_base64' => base64_encode($result['content']),
                'shipments' => $ids,
                // One shipment whose PDF carries the simplified DANFE after the label: print only page 1.
                'label_pages' => $withDanfe && $responseType === 'pdf' ? 1 : null,
            ];
            if (!$this->deliverDocument($deliver, $document, $batch, $documents, $failed)) {
                continue;
            }

            foreach ($batch as $entry) {
                $this->markPrinted($entry, $now, $printedBy);
                $printed[] = (int) $entry['order']->getId();
            }
        }

        $this->entityManager->flush();

        return ['documents' => $documents, 'printed' => $printed, 'failed' => $failed];
    }

    /**
     * Resolves a scanned label to every order of its shipment. Cancelled sales and parcels that already
     * left answer found=false with the reason, so the display never asks to pack them.
     *
     * @return array{found: bool, reason?: string, order_id?: int, shipment?: array, products?: list<array>}
     */
    public function resolveScan(People $provider, string $code): array
    {
        $parsed = MercadoLivreShipmentSummary::parseScanCode($code);
        if ($parsed === null) {
            return ['found' => false, 'reason' => 'unknown_code'];
        }

        $order = $parsed['type'] === 'invoice_key'
            ? $this->mercadoLivreService->shipments()->findOrderByInvoiceKey($parsed['value'])
            : $this->mercadoLivreService->shipments()->findOrderByShipmentId($parsed['value']);

        if (!$order instanceof Order || $order->getProvider()?->getId() !== $provider->getId()) {
            return ['found' => false, 'reason' => 'not_found', 'code_type' => $parsed['type']];
        }

        $shipment = MercadoLivreOrderShipmentStore::read($order);
        if (!MercadoLivreShipmentSummary::usesLabel($shipment)) {
            return ['found' => false, 'reason' => 'not_a_label_shipment', 'order_id' => (int) $order->getId()];
        }

        $orders = $this->mercadoLivreService->findShipmentOrders($order);
        $shipmentId = (string) ($shipment['id'] ?? '');
        if ($shipmentId !== '' && MercadoLivreShipmentSummary::isStale($shipment, self::SCAN_REFRESH_SECONDS)) {
            $shipment = $this->mercadoLivreService->shipments()->sync($order, $shipmentId, $provider) ?? $shipment;
            foreach ($orders as $sibling) {
                if ($sibling !== $order) {
                    $this->mercadoLivreService->shipments()->store($sibling, MercadoLivreShipmentOrders::mergeShipment($sibling, $shipment));
                }
            }
            $this->entityManager->flush();
        }

        $cancelled = false;
        foreach ($orders as $candidate) {
            $cancelled = $cancelled || $candidate->getStatus()?->getRealStatus() === 'canceled';
        }
        $blockReason = MercadoLivreShipmentSummary::scanBlockReason($shipment, $cancelled);
        if ($blockReason !== null) {
            // The blocked result keeps the shipment details (order, mode, recipient, zip, products), so
            // "Pacote já enviado" still shows what was scanned (ui-ppc#73).
            return array_merge($this->describe($orders, $shipment), [
                'found' => false,
                'reason' => $blockReason,
                'order_id' => (int) $orders[0]->getId(),
                'order_ids' => MercadoLivreShipmentOrders::ids($orders),
                'shipment_status' => (string) ($shipment['status'] ?? ''),
            ]);
        }

        return array_merge(['found' => true], $this->describe($orders, $shipment));
    }

    /** Marks every order of the shipment as packed: one label, one parcel. */
    public function markPacked(Order $order): array
    {
        $now = date('Y-m-d H:i:s');
        $summary = [];
        foreach ($this->mercadoLivreService->findShipmentOrders($order) as $shipmentOrder) {
            $shipment = MercadoLivreOrderShipmentStore::read($shipmentOrder);
            $shipment['packed_at'] = $now;
            $this->mercadoLivreService->shipments()->store($shipmentOrder, $shipment);
            if ($shipmentOrder === $order) {
                $summary = $shipment;
            }
        }
        $this->entityManager->flush();

        return $summary;
    }

    /**
     * Without a `$deliver` callback the document is returned to the caller (browser printing); with one it is
     * handed over and a failure marks the whole batch as failed. True when the batch may be marked as printed.
     *
     * @param list<array> $batch
     * @param list<array> $documents
     * @param list<array> $failed
     */
    private function deliverDocument(?callable $deliver, array $document, array $batch, array &$documents, array &$failed): bool
    {
        if ($deliver === null) {
            $documents[] = $document;

            return true;
        }
        try {
            $deliver($document);

            return true;
        } catch (\Throwable $exception) {
            foreach ($batch as $entry) {
                $failed[] = [
                    'order_id' => (int) $entry['order']->getId(),
                    'order_ids' => MercadoLivreShipmentOrders::ids($entry['orders']),
                    'shipment_id' => (string) $entry['shipment']['id'],
                    'error' => 'print_failed',
                    'message' => $exception->getMessage(),
                ];
            }

            return false;
        }
    }

    private function markPrinted(array $entry, string $now, ?People $printedBy): void
    {
        foreach ($entry['orders'] as $order) {
            $shipment = MercadoLivreShipmentOrders::mergeShipment($order, $entry['shipment']);
            $shipment['printed_at'] = $now;
            $shipment['printed_by'] = $printedBy?->getId();
            $this->mercadoLivreService->shipments()->store($order, $shipment);
        }
    }

    /**
     * The panel opened with labels not cached yet (or changed): the cache job is queued so they become local.
     *
     * @param array<string, bool> $labelCached
     */
    private function queueMissingLabels(People $provider, array $printable, array $labelCached): void
    {
        foreach ($printable as $entry) {
            if (empty($labelCached[(string) ($entry['shipment']['id'] ?? '')])) {
                try {
                    $this->jobService?->enqueue($provider, MercadoLivreLabelCacheJob::TYPE);
                } catch (\Throwable) {
                    // The routine queues it again later.
                }

                return;
            }
        }
    }

    private function isPrinted(array $shipment): bool
    {
        return !empty($shipment['printed_at']) || ($shipment['substatus'] ?? '') === 'printed';
    }

    /**
     * @param list<Order> $orders every order of the shipment, the first one is the reference
     */
    private function describe(array $orders, array $shipment): array
    {
        $products = [];
        $packed = true;
        $orderProductIds = [];
        foreach ($orders as $order) {
            foreach ($order->getOrderProducts() as $orderProduct) {
                if ($orderProduct instanceof OrderProduct) {
                    $orderProductIds[] = (int) $orderProduct->getId();
                }
            }
        }
        // Picking (separação) done before packing, api-platform-integration#274: the packing display shows "separado".
        $picked = $this->pickingLedger->pickedByOrderProduct($orderProductIds);
        foreach ($orders as $order) {
            $packed = $packed && !empty(MercadoLivreOrderShipmentStore::read($order)['packed_at']);
            foreach ($order->getOrderProducts() as $orderProduct) {
                if (!$orderProduct instanceof OrderProduct) {
                    continue;
                }
                $product = $orderProduct->getProduct();
                $products[] = [
                    'order_id' => (int) $order->getId(),
                    'order_product_id' => (int) $orderProduct->getId(),
                    'product_id' => $product ? (int) $product->getId() : null,
                    'name' => $product ? (string) $product->getProduct() : '',
                    'sku' => $product ? (string) $product->getSku() : '',
                    'quantity' => (float) $orderProduct->getQuantity(),
                    'variation' => $this->mercadoLivreService->shipments()->getVariation($orderProduct),
                    'picked_quantity' => min((float) $orderProduct->getQuantity(), $picked[(int) $orderProduct->getId()] ?? 0.0),
                ];
            }
        }

        $first = $orders[0];

        return [
            'order_id' => (int) $first->getId(),
            'order_ids' => MercadoLivreShipmentOrders::ids($orders),
            'external_code' => (string) $first->getExternalCode(),
            'shipment_id' => (string) ($shipment['id'] ?? ''),
            // Sales channel of the unit (contract of ui-ppc#22): the panel groups and brands rows by it.
            'channel' => 'mercadolivre',
            'mode' => MercadoLivreShipmentSummary::modeLabel($shipment),
            'logistic_type' => (string) ($shipment['logistic_type'] ?? ''),
            'handling_limit' => $shipment['handling_limit'] ?? null,
            'receiver_name' => $shipment['receiver_name'] ?? $this->clientName($first),
            'zip_code' => $shipment['zip_code'] ?? null,
            'printed' => $this->isPrinted($shipment),
            'packed' => $packed || !empty($shipment['packed_at']),
            'packed_at' => $shipment['packed_at'] ?? null,
            'products' => $products,
        ];
    }

    /** Buyer name of the order: the recipient while the shipment summary has none stored yet. */
    private function clientName(Order $order): ?string
    {
        $name = trim((string) ($order->getClient()?->getName() ?? ''));

        return $name !== '' ? $name : null;
    }
}
