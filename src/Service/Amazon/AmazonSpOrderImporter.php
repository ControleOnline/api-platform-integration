<?php

declare(strict_types=1);

namespace ControleOnline\Service\Amazon;

use ControleOnline\Entity\Order;
use ControleOnline\Entity\OrderProduct;
use ControleOnline\Entity\People;
use ControleOnline\Entity\Product;
use ControleOnline\Entity\Status;
use ControleOnline\Service\ExtraDataService;
use ControleOnline\Service\PeopleService;
use ControleOnline\Service\StatusService;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Materializes Amazon orders as local sale orders of the connected company.
 * Items are linked to local products by SKU of the same company. Buyer PII is
 * restricted on SP-API, so orders use one placeholder client per company.
 */
class AmazonSpOrderImporter
{
    public const ORDER_APP = 'Amazon';
    private const FIELD_OUT = 'stock_out_inventory';
    private const FIELD_RESTORED = 'stock_restored';

    /** @var array<int, list<int>> */
    private array $movedByOrder = [];

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly PeopleService $peopleService,
        private readonly StatusService $statusService,
        private readonly ExtraDataService $extraDataService,
        private readonly AmazonSpStockSource $stockSource,
    ) {
    }

    public function findImported(People $company, string $amazonOrderId): ?Order
    {
        $order = $this->entityManager->getRepository(Order::class)->findOneBy([
            'app' => self::ORDER_APP,
            'externalCode' => $amazonOrderId,
            'provider' => $company,
        ]);

        return $order instanceof Order ? $order : null;
    }

    /** @param list<array<string, mixed>> $items */
    public function import(People $company, array $order, array $items): Order
    {
        $amazonOrderId = (string) $order['amazon_order_id'];
        $client = $this->placeholderClient($company);
        $local = new Order();
        $local->setProvider($company);
        $local->setClient($client);
        $local->setPayer($client);
        $local->setApp(self::ORDER_APP);
        $local->setOrderType(Order::ORDER_TYPE_SALE);
        $local->setExternalCode($amazonOrderId);
        $local->setOrderDate($this->parseDate($order['purchase_date'] ?? null));
        $local->setAlterDate(new \DateTimeImmutable());
        $local->setStatus($this->resolveStatus((string) ($order['status'] ?? '')));
        $local->setPrice((float) ($order['order_total']['Amount'] ?? 0));
        $local->setComments('Amazon #' . $amazonOrderId);
        $local->addOtherInformations(AmazonSpConnectionStore::APP_CONTEXT, [
            'id' => $amazonOrderId,
            'status' => $order['status'] ?? null,
            'fulfillment_channel' => $order['fulfillment_channel'] ?? null,
            'marketplace_id' => $order['marketplace_id'] ?? null,
            'unmatched_skus' => $this->unmatchedSkus($company, $items),
            'last_synced_at' => date('Y-m-d H:i:s'),
        ]);
        $this->entityManager->persist($local);
        $this->addProducts($company, $local, $items);
        $this->entityManager->flush();
        $this->movedByOrder[spl_object_id($local)] = $this->applyStock($company, $local, (string) ($order['status'] ?? ''));

        return $local;
    }

    /** Products whose stock moved when this order was imported (read once). @return list<int> */
    public function movedProducts(Order $local): array
    {
        $moved = $this->movedByOrder[spl_object_id($local)] ?? [];
        unset($this->movedByOrder[spl_object_id($local)]);

        return $moved;
    }

    /**
     * Brings an already imported order up to date: new status and, when Amazon cancelled it, the stock back in the
     * warehouse it left. Returns the products whose stock moved.
     *
     * @return list<int>
     */
    public function refresh(People $company, Order $local, array $order): array
    {
        $status = (string) ($order['status'] ?? '');
        if ($status === '') {
            return [];
        }
        $local->setStatus($this->resolveStatus($status));
        $local->setAlterDate(new \DateTimeImmutable());
        $this->entityManager->persist($local);
        $this->entityManager->flush();

        return $this->applyStock($company, $local, $status);
    }

    /**
     * Takes each item out of the own warehouse once (after the stock mark = connection date) and puts it back once
     * when the order is cancelled. Idempotent per OrderProduct through extra data.
     *
     * @return list<int> product ids whose stock moved
     */
    public function applyStock(People $company, Order $order, string $remoteStatus): array
    {
        $inventoryId = (int) $this->stockSource->ownInventoryId($company);
        $state = $this->amazonState($company);
        $mark = strtotime((string) ($state['stock_mark_at'] ?? $state['connected_at'] ?? '')) ?: null;
        $orderDate = $order->getOrderDate() instanceof \DateTimeInterface ? $order->getOrderDate()->getTimestamp() : null;
        if ($inventoryId <= 0 || $mark === null || $orderDate === null || $orderDate < $mark) {
            return [];
        }
        $moved = [];
        foreach ($order->getOrderProducts() as $orderProduct) {
            if (!$orderProduct instanceof OrderProduct || !$orderProduct->getId() || $orderProduct->getProduct() === null) {
                continue;
            }
            $id = (int) $orderProduct->getId();
            $productId = (int) $orderProduct->getProduct()->getId();
            $out = (int) ($this->extraDataService->getExtraDataValue(AmazonSpConnectionStore::APP_CONTEXT, 'OrderProduct', $id, self::FIELD_OUT) ?? 0);
            $restored = $out !== 0 && $this->extraDataService->getExtraDataValue(AmazonSpConnectionStore::APP_CONTEXT, 'OrderProduct', $id, self::FIELD_RESTORED) !== null;
            $move = AmazonSpStockSource::decideMove($remoteStatus, $inventoryId, $out, $restored);
            if ($move === 'out') {
                $this->stockSource->move($inventoryId, $productId, -(float) $orderProduct->getQuantity());
                $this->extraDataService->upsertExtraDataValue(AmazonSpConnectionStore::APP_CONTEXT, 'OrderProduct', $id, self::FIELD_OUT, (string) $inventoryId, 'text', 'amazon');
                $moved[] = $productId;
            } elseif ($move === 'restore') {
                $this->stockSource->move($out, $productId, (float) $orderProduct->getQuantity());
                $this->extraDataService->upsertExtraDataValue(AmazonSpConnectionStore::APP_CONTEXT, 'OrderProduct', $id, self::FIELD_RESTORED, date('c'), 'text', 'amazon');
                $moved[] = $productId;
            }
        }

        return array_values(array_unique($moved));
    }

    private function amazonState(People $company): array
    {
        $info = $company->getOtherInformations(true);
        $state = is_object($info) && isset($info->{AmazonSpConnectionStore::APP_CONTEXT}) ? $info->{AmazonSpConnectionStore::APP_CONTEXT} : [];

        return json_decode((string) json_encode($state), true) ?: [];
    }

    private function addProducts(People $company, Order $order, array $items): void
    {
        foreach ($items as $item) {
            $product = $this->findProduct($company, (string) ($item['sku'] ?? ''));
            if (!$product instanceof Product) {
                continue;
            }
            $quantity = max(1, (int) ($item['quantity_ordered'] ?? 1));
            // ItemPrice is the line total (unit price x quantity) on SP-API.
            $total = (float) ($item['item_price']['Amount'] ?? ($product->getPrice() * $quantity));
            $orderProduct = new OrderProduct();
            $orderProduct->setOrder($order);
            $orderProduct->setProduct($product);
            $orderProduct->setStatus($this->statusService->discoveryStatus('open', 'open', 'order_product'));
            $orderProduct->setQuantity($quantity);
            $orderProduct->setPrice($total / $quantity);
            $orderProduct->setTotal($total);
            $orderProduct->setOutInventory($product->getDefaultOutInventory());
            $order->addOrderProduct($orderProduct);
            $this->entityManager->persist($orderProduct);
        }
    }

    private function unmatchedSkus(People $company, array $items): array
    {
        $skus = [];
        foreach ($items as $item) {
            $sku = (string) ($item['sku'] ?? '');
            if (!$this->findProduct($company, $sku) instanceof Product) {
                $skus[] = $sku;
            }
        }

        return $skus;
    }

    private function findProduct(People $company, string $sku): ?Product
    {
        if (trim($sku) === '') {
            return null;
        }
        $product = $this->entityManager->getRepository(Product::class)->findOneBy(['company' => $company, 'sku' => trim($sku)]);

        return $product instanceof Product ? $product : null;
    }

    private function placeholderClient(People $company): People
    {
        $companyId = (string) $company->getId();
        $client = $this->extraDataService->getEntityByExtraData(AmazonSpConnectionStore::APP_CONTEXT, 'buyer_of', $companyId, People::class);
        if ($client instanceof People) {
            return $client;
        }
        $client = $this->peopleService->discoveryPeople(null, null, [], 'Cliente Amazon', 'F');
        $this->extraDataService->upsertExtraDataValue(AmazonSpConnectionStore::APP_CONTEXT, 'People', (int) $client->getId(), 'buyer_of', $companyId, 'text', 'amazon');

        return $client;
    }

    private function resolveStatus(string $remoteStatus): Status
    {
        return match ($remoteStatus) {
            'Unshipped', 'PartiallyShipped' => $this->statusService->discoveryStatus('open', 'open', 'order'),
            'Shipped', 'InvoiceUnconfirmed' => $this->statusService->discoveryStatus('closed', 'closed', 'order'),
            'Canceled', 'Unfulfillable' => $this->statusService->discoveryStatus('canceled', 'canceled', 'order'),
            default => $this->statusService->discoveryStatus('pending', 'waiting payment', 'order'),
        };
    }

    private function parseDate(mixed $value): \DateTimeImmutable
    {
        try {
            return new \DateTimeImmutable(is_string($value) && $value !== '' ? $value : 'now');
        } catch (\Exception) {
            return new \DateTimeImmutable();
        }
    }
}
