<?php

namespace ControleOnline\Service\PriceIntelligence;

use ControleOnline\Entity\Order;
use ControleOnline\Entity\People;
use ControleOnline\Service\StatusService;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Price references kept as orders (api-platform-integration#576, #577, #604): supplier quotes (order_type "quote") and
 * competitor prices (order_type "competitor_price"). One order per (company, app, order_type, external_code); the items
 * live in orders.other_informations[<key>]. Reads are plain SQL; writes go through the Order entity so the required
 * columns (status, order date) are filled like in any other order.
 */
class OrderQuoteStore
{
    public const TYPE_QUOTE = 'quote';
    public const TYPE_COMPETITOR = 'competitor_price';
    public const APP_COMPRAS_PARAGUAI = 'ComprasParaguai';
    public const APP_WHATSAPP = 'WhatsAppCatalog';

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly StatusService $statusService,
    ) {
    }

    /** @return array{id: int, info: array<string, mixed>}|null */
    public function find(int $companyId, string $app, string $type, string $code): ?array
    {
        $row = $this->entityManager->getConnection()->fetchAssociative(
            'SELECT id, other_informations FROM orders WHERE provider_id = ? AND app = ? AND order_type = ? AND external_code = ? ORDER BY id LIMIT 1',
            [$companyId, $app, $type, $code]
        );

        return $row ? ['id' => (int) $row['id'], 'info' => self::decode($row['other_informations'])] : null;
    }

    /** @return list<array{id: int, app: string, info: array<string, mixed>}> every order of an app and type */
    public function all(int $companyId, string $type, string $app): array
    {
        $rows = $this->entityManager->getConnection()->fetchAllAssociative(
            'SELECT id, other_informations FROM orders WHERE provider_id = ? AND app = ? AND order_type = ? ORDER BY id',
            [$companyId, $app, $type]
        );

        return array_map(static fn (array $row): array => ['id' => (int) $row['id'], 'app' => $app, 'info' => self::decode($row['other_informations'])], $rows);
    }

    /** Most recent write of a company for an app and type, or null when it never ran. */
    public function lastUpdate(int $companyId, string $app, string $type): ?string
    {
        $last = $this->entityManager->getConnection()->fetchOne(
            'SELECT MAX(alter_date) FROM orders WHERE provider_id = ? AND app = ? AND order_type = ?',
            [$companyId, $app, $type]
        );

        return $last ? (string) $last : null;
    }

    /** Creates or updates the order and returns its id. @param array<string, mixed> $data */
    public function save(int $companyId, string $app, string $type, string $code, string $key, array $data, \DateTimeInterface $now): int
    {
        $found = $this->find($companyId, $app, $type, $code);
        $order = $found !== null ? $this->entityManager->find(Order::class, $found['id']) : null;
        if (!$order instanceof Order) {
            $company = $this->entityManager->find(People::class, $companyId);
            if (!$company instanceof People) {
                throw new \InvalidArgumentException('company_not_found');
            }
            $order = new Order();
            $order->setStatus($this->statusService->discoveryStatus('pending', 'quote', 'order'));
            $order->setProvider($company);
            $order->setClient($company);
            $order->setApp($app);
            $order->setOrderType($type);
            $order->setExternalCode($code);
            $order->setOrderDate(\DateTime::createFromInterface($now));
            $order->setPrice(0);
        }
        $order->addOtherInformations($key, $data);
        $order->setAlterDate(\DateTime::createFromInterface($now));
        $this->entityManager->persist($order);
        $this->entityManager->flush();

        return (int) $order->getId();
    }

    /** @return array<string, mixed> */
    private static function decode(mixed $json): array
    {
        $value = json_decode((string) $json, true);

        return is_array($value) ? $value : [];
    }
}
