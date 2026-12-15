<?php

namespace ControleOnline\Service\MercadoLivre;

use ControleOnline\Entity\Order;
use ControleOnline\Entity\OrderProduct;
use ControleOnline\Entity\People;
use ControleOnline\Service\Client\MercadoLivreClient;
use ControleOnline\Service\MercadoLivreService;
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

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly MercadoLivreClient $mercadoLivreClient,
        private readonly MercadoLivreService $mercadoLivreService,
    ) {}

    /**
     * @return list<array{order: Order, shipment: array}>
     */
    public function listPendingShipments(People $provider, bool $refresh = true): array
    {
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

        $pending = [];
        foreach ($orders as $order) {
            if (!$order instanceof Order) {
                continue;
            }

            $shipment = MercadoLivreService::readOrderShipment($order);
            if (($shipment['id'] ?? '') === '' || in_array($shipment['status'] ?? '', self::FINAL_STATUSES, true)) {
                continue;
            }

            if ($refresh && ($shipment['logistic_type'] ?? '') !== 'fulfillment') {
                $shipment = $this->mercadoLivreService->syncOrderShipment($order, (string) $shipment['id'], $provider) ?? $shipment;
            }

            if (MercadoLivreShipmentSummary::isPrintable($shipment)) {
                $pending[] = ['order' => $order, 'shipment' => $shipment];
            }
        }

        if ($refresh) {
            $this->entityManager->flush();
        }

        return $pending;
    }

    public function summarize(array $pending): array
    {
        $rows = [];
        $byMode = [];
        foreach ($pending as $entry) {
            $shipment = $entry['shipment'];
            $mode = MercadoLivreShipmentSummary::modeLabel($shipment);
            $byMode[$mode] = ($byMode[$mode] ?? 0) + 1;
            $rows[] = $this->describe($entry['order'], $shipment);
        }

        return [
            'total' => count($rows),
            'unprinted' => count(array_filter($rows, static fn (array $row): bool => !$row['printed'])),
            'by_mode' => $byMode,
            'shipments' => $rows,
        ];
    }

    /**
     * @param list<int>|null $orderIds limit to these orders; null prints every pending shipment
     * @return array{documents: list<array{content_type: string, content_base64: string, shipments: list<string>}>, printed: list<int>, failed: list<array>}
     */
    public function printLabels(People $provider, ?array $orderIds, bool $onlyUnprinted, string $responseType, ?People $printedBy = null): array
    {
        $pending = $this->listPendingShipments($provider);
        if ($orderIds !== null) {
            $wanted = array_flip(array_map('intval', $orderIds));
            $pending = array_values(array_filter($pending, static fn (array $entry): bool => isset($wanted[(int) $entry['order']->getId()])));
        }
        if ($onlyUnprinted) {
            $pending = array_values(array_filter($pending, fn (array $entry): bool => !$this->isPrinted($entry['shipment'])));
        }

        $documents = [];
        $printed = [];
        $failed = [];
        foreach (array_chunk($pending, self::LABEL_BATCH) as $batch) {
            $ids = array_map(static fn (array $entry): string => (string) $entry['shipment']['id'], $batch);
            $result = $this->mercadoLivreClient->getShipmentLabels($ids, $responseType, $provider);
            if (!is_array($result) || !isset($result['content'])) {
                foreach ($batch as $entry) {
                    $failed[] = [
                        'order_id' => (int) $entry['order']->getId(),
                        'shipment_id' => (string) $entry['shipment']['id'],
                        'error' => is_array($result) ? ($result['body']['message'] ?? $result['error'] ?? 'labels_request_failed') : 'labels_request_failed',
                    ];
                }
                continue;
            }

            $documents[] = [
                'content_type' => $result['content_type'],
                'content_base64' => base64_encode($result['content']),
                'shipments' => $ids,
            ];

            $now = date('Y-m-d H:i:s');
            foreach ($batch as $entry) {
                $shipment = $entry['shipment'];
                $shipment['printed_at'] = $now;
                $shipment['printed_by'] = $printedBy?->getId();
                $this->mercadoLivreService->storeOrderShipment($entry['order'], $shipment);
                $printed[] = (int) $entry['order']->getId();
            }
        }

        $this->entityManager->flush();

        return ['documents' => $documents, 'printed' => $printed, 'failed' => $failed];
    }

    /**
     * @return array{found: bool, reason?: string, order_id?: int, shipment?: array, products?: list<array>}
     */
    public function resolveScan(People $provider, string $code): array
    {
        $parsed = MercadoLivreShipmentSummary::parseScanCode($code);
        if ($parsed === null) {
            return ['found' => false, 'reason' => 'unknown_code'];
        }

        $order = $parsed['type'] === 'invoice_key'
            ? $this->mercadoLivreService->findOrderByInvoiceKey($parsed['value'])
            : $this->mercadoLivreService->findOrderByShipmentId($parsed['value']);

        if (!$order instanceof Order || $order->getProvider()?->getId() !== $provider->getId()) {
            return ['found' => false, 'reason' => 'not_found', 'code_type' => $parsed['type']];
        }

        $shipment = MercadoLivreService::readOrderShipment($order);
        if (!MercadoLivreShipmentSummary::usesLabel($shipment)) {
            return ['found' => false, 'reason' => 'not_a_label_shipment', 'order_id' => (int) $order->getId()];
        }

        return array_merge(['found' => true], $this->describe($order, $shipment));
    }

    public function markPacked(Order $order): array
    {
        $shipment = MercadoLivreService::readOrderShipment($order);
        $shipment['packed_at'] = date('Y-m-d H:i:s');
        $this->mercadoLivreService->storeOrderShipment($order, $shipment);
        $this->entityManager->flush();

        return $shipment;
    }

    private function isPrinted(array $shipment): bool
    {
        return !empty($shipment['printed_at']) || ($shipment['substatus'] ?? '') === 'printed';
    }

    private function describe(Order $order, array $shipment): array
    {
        $products = [];
        foreach ($order->getOrderProducts() as $orderProduct) {
            if (!$orderProduct instanceof OrderProduct) {
                continue;
            }
            $product = $orderProduct->getProduct();
            $products[] = [
                'order_product_id' => (int) $orderProduct->getId(),
                'product_id' => $product ? (int) $product->getId() : null,
                'name' => $product ? (string) $product->getProduct() : '',
                'sku' => $product ? (string) $product->getSku() : '',
                'quantity' => (float) $orderProduct->getQuantity(),
                'variation' => $this->mercadoLivreService->getOrderProductVariation($orderProduct),
            ];
        }

        return [
            'order_id' => (int) $order->getId(),
            'external_code' => (string) $order->getExternalCode(),
            'shipment_id' => (string) ($shipment['id'] ?? ''),
            'mode' => MercadoLivreShipmentSummary::modeLabel($shipment),
            'logistic_type' => (string) ($shipment['logistic_type'] ?? ''),
            'handling_limit' => $shipment['handling_limit'] ?? null,
            'printed' => $this->isPrinted($shipment),
            'packed' => !empty($shipment['packed_at']),
            'products' => $products,
        ];
    }
}
