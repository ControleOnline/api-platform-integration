<?php

namespace ControleOnline\Entity;

use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\ORM\Mapping as ORM;

/**
 * Barcodes of a product, api-platform-integration#274: EAN/UPC/GTIN read from a marketplace listing, or a
 * code the operator taught the picking display. `variation_id` is the marketplace variation the code
 * belongs to; empty means the code applies to the whole product. Codes are stored normalized
 * (PickingRules::normalizeBarcode), so a scan matches with or without leading zeros.
 */
#[ORM\Table(name: 'product_barcode')]
#[ORM\UniqueConstraint(name: 'pb_product_variation_code_unique', columns: ['product_id', 'variation_id', 'code'])]
#[ORM\Index(name: 'pb_code_idx', columns: ['code'])]
#[ORM\Entity]
class ProductBarcode
{
    public const SOURCE_MERCADO_LIVRE = 'mercadolivre';
    public const SOURCE_OPERATOR = 'operator';

    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column(name: 'id', type: 'integer')]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Product::class)]
    #[ORM\JoinColumn(name: 'product_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private ?Product $product = null;

    #[ORM\Column(name: 'variation_id', type: 'string', length: 64, options: ['default' => ''])]
    private string $variationId = '';

    #[ORM\Column(name: 'variation', type: 'string', length: 255, nullable: true)]
    private ?string $variation = null;

    #[ORM\Column(name: 'code', type: 'string', length: 64)]
    private string $code = '';

    #[ORM\Column(name: 'source', type: 'string', length: 32)]
    private string $source = self::SOURCE_OPERATOR;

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

    public function getProduct(): ?Product
    {
        return $this->product;
    }

    public function getVariationId(): string
    {
        return $this->variationId;
    }

    public function getVariation(): ?string
    {
        return $this->variation;
    }

    public function getCode(): string
    {
        return $this->code;
    }

    public function getSource(): string
    {
        return $this->source;
    }

    public function getCreatedAt(): DateTimeInterface
    {
        return $this->createdAt;
    }
}
