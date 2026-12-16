<?php

namespace ControleOnline\Entity;

use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\ORM\Mapping as ORM;

/**
 * Picking (separação) ledger, api-platform-integration#274: each row is a signed quantity picked for one
 * order item, so the picked state of a product + variation is the sum over the items of the pending
 * shipments. Rows are written by MarketplacePickingService inside a transaction that locks the items,
 * and the unique idempotency key makes a repeated request harmless.
 */
#[ORM\Table(name: 'order_product_picking')]
#[ORM\UniqueConstraint(name: 'opp_idempotency_unique', columns: ['idempotency_key'])]
#[ORM\Index(name: 'opp_order_product_idx', columns: ['order_product_id'])]
#[ORM\Index(name: 'opp_order_idx', columns: ['order_id'])]
#[ORM\Index(name: 'opp_created_idx', columns: ['created_at'])]
#[ORM\Entity]
class OrderProductPicking
{
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column(name: 'id', type: 'integer')]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Order::class)]
    #[ORM\JoinColumn(name: 'order_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private ?Order $order = null;

    #[ORM\ManyToOne(targetEntity: OrderProduct::class)]
    #[ORM\JoinColumn(name: 'order_product_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private ?OrderProduct $orderProduct = null;

    #[ORM\Column(name: 'quantity', type: 'float')]
    private float $quantity = 0.0;

    #[ORM\Column(name: 'idempotency_key', type: 'string', length: 80)]
    private string $idempotencyKey = '';

    #[ORM\ManyToOne(targetEntity: People::class)]
    #[ORM\JoinColumn(name: 'actor_id', referencedColumnName: 'id', nullable: true, onDelete: 'SET NULL')]
    private ?People $actor = null;

    #[ORM\Column(name: 'device_origin', type: 'string', length: 64, nullable: true)]
    private ?string $deviceOrigin = null;

    #[ORM\Column(name: 'created_at', type: 'datetime_immutable')]
    private DateTimeInterface $createdAt;

    public function __construct()
    {
        $this->createdAt = new DateTimeImmutable();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getOrder(): ?Order
    {
        return $this->order;
    }

    public function getOrderProduct(): ?OrderProduct
    {
        return $this->orderProduct;
    }

    public function getQuantity(): float
    {
        return $this->quantity;
    }

    public function getIdempotencyKey(): string
    {
        return $this->idempotencyKey;
    }

    public function getActor(): ?People
    {
        return $this->actor;
    }

    public function getDeviceOrigin(): ?string
    {
        return $this->deviceOrigin;
    }

    public function getCreatedAt(): DateTimeInterface
    {
        return $this->createdAt;
    }
}
