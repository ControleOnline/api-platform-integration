<?php

declare(strict_types=1);

namespace ControleOnline\Service\Shopee;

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
 * Materializes Shopee orders as local sale orders of the connected company.
 * Items are linked to local products by SKU (model_sku, then item_sku) of the
 * same company. Buyer data is masked by Shopee, so orders use one placeholder
 * client per company.
 */
class ShopeeOrderImporter
{
    public const ORDER_APP = 'Shopee';

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly PeopleService $peopleService,
        private readonly StatusService $statusService,
        private readonly ExtraDataService $extraDataService,
    ) {
    }

    public function findImported(People $company, string $orderSn): ?Order
    {
        $order = $this->entityManager->getRepository(Order::class)->findOneBy([
            'app' => self::ORDER_APP,
            'externalCode' => $orderSn,
            'provider' => $company,
        ]);

        return $order instanceof Order ? $order : null;
    }

    /** @param array<string, mixed> $order summarized by ShopeeOrderOperations */
    public function import(People $company, array $order): Order
    {
        $orderSn = (string) $order['order_sn'];
        $client = $this->placeholderClient($company);
        $local = new Order();
        $local->setProvider($company);
        $local->setClient($client);
        $local->setPayer($client);
        $local->setApp(self::ORDER_APP);
        $local->setOrderType(Order::ORDER_TYPE_SALE);
        $local->setExternalCode($orderSn);
        $local->setOrderDate($this->parseDate($order['create_time'] ?? null));
        $local->setAlterDate(new \DateTimeImmutable());
        $local->setStatus($this->resolveStatus((string) ($order['status'] ?? '')));
        $local->setPrice((float) ($order['total_amount'] ?? 0));
        $local->setComments('Shopee #' . $orderSn);
        $items = is_array($order['items'] ?? null) ? $order['items'] : [];
        $local->addOtherInformations(ShopeeConnectionStore::APP_CONTEXT, [
            'id' => $orderSn,
            'status' => $order['status'] ?? null,
            'shipping_carrier' => $order['shipping_carrier'] ?? null,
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
            $product = $this->findProduct($company, $this->itemSku($item));
            if (!$product instanceof Product) {
                continue;
            }
            $quantity = max(1, (int) ($item['quantity'] ?? 1));
            // model_discounted_price is the unit price actually paid.
            $unitPrice = (float) ($item['unit_price'] ?? $product->getPrice());
            $orderProduct = new OrderProduct();
            $orderProduct->setOrder($order);
            $orderProduct->setProduct($product);
            $orderProduct->setStatus($this->statusService->discoveryStatus('open', 'open', 'order_product'));
            $orderProduct->setQuantity($quantity);
            $orderProduct->setPrice($unitPrice);
            $orderProduct->setTotal($unitPrice * $quantity);
            $orderProduct->setOutInventory($product->getDefaultOutInventory());
            $order->addOrderProduct($orderProduct);
            $this->entityManager->persist($orderProduct);
        }
    }

    private function unmatchedSkus(People $company, array $items): array
    {
        $skus = [];
        foreach ($items as $item) {
            $sku = $this->itemSku($item);
            if (!$this->findProduct($company, $sku) instanceof Product) {
                $skus[] = $sku !== '' ? $sku : 'item:' . ($item['item_id'] ?? '?') . '/model:' . ($item['model_id'] ?? 0);
            }
        }

        return $skus;
    }

    private function itemSku(array $item): string
    {
        $modelSku = trim((string) ($item['model_sku'] ?? ''));

        return $modelSku !== '' ? $modelSku : trim((string) ($item['item_sku'] ?? ''));
    }

    private function findProduct(People $company, string $sku): ?Product
    {
        if ($sku === '') {
            return null;
        }
        $product = $this->entityManager->getRepository(Product::class)->findOneBy(['company' => $company, 'sku' => $sku]);

        return $product instanceof Product ? $product : null;
    }

    private function placeholderClient(People $company): People
    {
        $companyId = (string) $company->getId();
        $client = $this->extraDataService->getEntityByExtraData(ShopeeConnectionStore::APP_CONTEXT, 'buyer_of', $companyId, People::class);
        if ($client instanceof People) {
            return $client;
        }
        $client = $this->peopleService->discoveryPeople(null, null, [], 'Cliente Shopee', 'F');
        $this->extraDataService->upsertExtraDataValue(ShopeeConnectionStore::APP_CONTEXT, 'People', (int) $client->getId(), 'buyer_of', $companyId, 'text', 'shopee');

        return $client;
    }

    private function resolveStatus(string $remoteStatus): Status
    {
        return match ($remoteStatus) {
            'READY_TO_SHIP', 'PROCESSED', 'RETRY_SHIP', 'INVOICE_PENDING', 'TO_RETURN' => $this->statusService->discoveryStatus('open', 'open', 'order'),
            'SHIPPED', 'TO_CONFIRM_RECEIVE', 'COMPLETED' => $this->statusService->discoveryStatus('closed', 'closed', 'order'),
            'IN_CANCEL', 'CANCELLED' => $this->statusService->discoveryStatus('canceled', 'canceled', 'order'),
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
