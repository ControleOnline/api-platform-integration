<?php

namespace ControleOnline\Service\Picking;

use ControleOnline\Entity\DeviceConfig;
use ControleOnline\Entity\Order;
use ControleOnline\Entity\OrderProduct;
use ControleOnline\Entity\People;
use ControleOnline\Service\MercadoLivre\MercadoLivreOrderShipmentStore;
use ControleOnline\Service\MercadoLivre\MercadoLivreShipmentOrders;
use ControleOnline\Service\MercadoLivre\MercadoLivreShipmentSummary;
use ControleOnline\Service\MercadoLivreService;
use Doctrine\ORM\EntityManagerInterface;

/**
 * "Reconferir" of the picking display: sends an order back to "A separar". The packed mark is cleared and
 * the picked quantities are undone with negative ledger rows (idempotency key "rc-…"), which keep who did
 * it, from which device and when. The label print mark stays.
 */
class PickingRecheckService
{
    private const SYNC_MAX_AGE_SECONDS = 60;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly MercadoLivreService $mercadoLivreService,
        private readonly MarketplacePickingService $pickingService,
        private readonly PickingLedger $ledger,
    ) {}

    /** The setting of the display's device; a device without it (or unknown) is allowed. */
    public function isAllowed(People $provider, ?string $device): bool
    {
        $device = trim((string) $device);
        if ($device === '') {
            return true;
        }
        foreach ($this->entityManager->getRepository(DeviceConfig::class)->findBy(['people' => $provider]) as $config) {
            if ($config instanceof DeviceConfig && (string) $config->getDevice()?->getDevice() === $device) {
                $configs = $config->getConfigs(true);
                if (!PickingRecheckRules::isAllowed(is_array($configs) ? $configs : [])) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * The whole shipment of an order (one label, one parcel): unpacked and nothing picked.
     * The caller has already checked that the order belongs to the company.
     *
     * @return array{blocked: ?string, order_ids: list<int>, reversed: float, unpacked: bool}
     */
    public function recheckOrder(People $provider, Order $order, ?People $actor, ?string $device): array
    {
        $orders = $this->mercadoLivreService->findShipmentOrders($order);
        $shipment = MercadoLivreOrderShipmentStore::read($order);
        $shipmentId = (string) ($shipment['id'] ?? '');
        if ($shipmentId !== '' && MercadoLivreShipmentSummary::isStale($shipment, self::SYNC_MAX_AGE_SECONDS)) {
            $shipment = $this->mercadoLivreService->shipments()->sync($order, $shipmentId, $provider) ?? $shipment;
            foreach ($orders as $sibling) {
                if ($sibling !== $order) {
                    $this->mercadoLivreService->shipments()->store($sibling, MercadoLivreShipmentOrders::mergeShipment($sibling, $shipment));
                }
            }
            $this->entityManager->flush();
        }

        $orderIds = MercadoLivreShipmentOrders::ids($orders);
        $cancelled = false;
        $orderOf = [];
        foreach ($orders as $candidate) {
            $cancelled = $cancelled || $candidate->getStatus()?->getRealStatus() === 'canceled';
            foreach ($candidate->getOrderProducts() as $orderProduct) {
                if ($orderProduct instanceof OrderProduct) {
                    $orderOf[(int) $orderProduct->getId()] = (int) $candidate->getId();
                }
            }
        }
        $blocked = PickingRecheckRules::blockReason($shipment, $cancelled);
        if ($blocked !== null) {
            return ['blocked' => $blocked, 'order_ids' => $orderIds, 'reversed' => 0.0, 'unpacked' => false];
        }

        $reversed = 0.0;
        $unpacked = false;
        $this->entityManager->wrapInTransaction(function () use ($orders, $orderOf, $actor, $device, &$reversed, &$unpacked): void {
            $reversed = $this->reverse($orderOf, $actor, $device);
            $now = date('Y-m-d H:i:s');
            foreach ($orders as $shipmentOrder) {
                $summary = MercadoLivreOrderShipmentStore::read($shipmentOrder);
                if (empty($summary['packed_at'])) {
                    continue;
                }
                $summary['packed_at'] = null;
                $summary['rechecked_at'] = $now;
                $summary['rechecked_by'] = $actor?->getId();
                $this->mercadoLivreService->shipments()->store($shipmentOrder, $summary);
                $unpacked = true;
            }
        });

        return ['blocked' => null, 'order_ids' => $orderIds, 'reversed' => $reversed, 'unpacked' => $unpacked];
    }

    /**
     * One product of the "Separados" list: only its picking is undone (those shipments are not packed, and
     * shipped or cancelled ones are not on the list). Null when the group is not on the list.
     *
     * @return ?array{blocked: ?string, order_ids: list<int>, reversed: float, unpacked: bool}
     */
    public function recheckGroup(People $provider, string $key, ?People $actor, ?string $device, ?int $displayId = null): ?array
    {
        $orderOf = [];
        foreach ($this->pickingService->lines($provider, $displayId) as $line) {
            if (PickingRules::groupKey((int) $line['product_id'], (string) $line['variation_id'], (string) $line['variation']) === $key) {
                $orderOf[(int) $line['order_product_id']] = (int) $line['order_id'];
            }
        }
        if ($orderOf === []) {
            return null;
        }

        $reversed = 0.0;
        $this->ledger->connection()->transactional(function () use ($orderOf, $actor, $device, &$reversed): void {
            $reversed = $this->reverse($orderOf, $actor, $device);
        });

        return ['blocked' => null, 'order_ids' => array_values(array_unique($orderOf)), 'reversed' => $reversed, 'unpacked' => false];
    }

    /**
     * Must run inside a transaction.
     *
     * @param array<int, int> $orderOf order_product_id => order_id
     * @return float units taken back
     */
    private function reverse(array $orderOf, ?People $actor, ?string $device): float
    {
        $ids = array_keys($orderOf);
        $this->ledger->lockOrderProducts($ids);
        $request = 'rc-' . bin2hex(random_bytes(12));
        $reversed = 0.0;
        foreach (PickingRecheckRules::reversals($this->ledger->pickedByOrderProduct($ids)) as $orderProductId => $quantity) {
            $this->ledger->record($orderOf[$orderProductId], $orderProductId, $quantity, $request, $actor?->getId() ? (int) $actor->getId() : null, $device);
            $reversed -= $quantity;
        }

        return $reversed;
    }
}
