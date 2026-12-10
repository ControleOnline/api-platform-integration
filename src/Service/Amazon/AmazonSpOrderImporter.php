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

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly PeopleService $peopleService,
        private readonly StatusService $statusService,
        private readonly ExtraDataService $extraDataService,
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

        return $local;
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
