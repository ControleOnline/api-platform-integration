<?php

declare(strict_types=1);

namespace ControleOnline\Service\Marketplace;

use ControleOnline\Entity\Module;
use ControleOnline\Entity\People;
use ControleOnline\Service\Amazon\AmazonSpStockSource;
use ControleOnline\Service\ConfigService;
use ControleOnline\Service\Shopee\ShopeeStockPolicy;
use Doctrine\ORM\EntityManagerInterface;

/** Reads and saves the source warehouse of the Shopee and Amazon channels (own warehouses only, never the ML Full). */
class ChannelStockSettings
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly ConfigService $configService,
        private readonly ShopeeStockPolicy $shopeeStock,
        private readonly AmazonSpStockSource $amazonStock,
    ) {
    }

    /** @return array{stock_inventory_id: ?int, stock_inventories: list<array{id: int, name: string}>} */
    public function describe(People $company, string $channel): array
    {
        return [
            'stock_inventory_id' => $this->selected($company, $channel),
            'stock_inventories' => $this->options($company),
        ];
    }

    /** @return list<array{id: int, name: string}> */
    public function options(People $company): array
    {
        $rows = $this->entityManager->getConnection()->fetchAllAssociative(
            'SELECT id, inventory, type FROM inventory WHERE people_id = ? ORDER BY id',
            [(int) $company->getId()]
        );

        return ChannelStockChoice::selectable($rows);
    }

    public function selected(People $company, string $channel): ?int
    {
        return $channel === 'amazon' ? $this->amazonStock->ownInventoryId($company) : $this->shopeeStock->sourceInventoryId($company);
    }

    /** @return array<string, mixed> */
    public function save(People $company, string $channel, int $inventoryId): array
    {
        if (!in_array($channel, ['shopee', 'amazon'], true)) {
            return ['success' => false, 'error' => 'invalid_channel'];
        }
        if (!ChannelStockChoice::isAllowed($this->options($company), $inventoryId)) {
            return ['success' => false, 'error' => 'invalid_inventory'];
        }
        $key = $channel === 'amazon' ? AmazonSpStockSource::CONFIG_INVENTORIES : ShopeeStockPolicy::CONFIG;
        $value = $channel === 'amazon' ? ['own' => $inventoryId] : ['source' => $inventoryId];
        $config = $this->configService->discoveryConfig($company, $key);
        if ($config === null) {
            return ['success' => false, 'error' => 'config_unavailable'];
        }
        if (!$config->getModule() instanceof Module) {
            $config->setModule($this->configService->discoveryModule('integration', '$primary', 'link', 'Integracoes'));
        }
        $config->setConfigValue((string) json_encode($value));
        $config->setVisibility('private');
        $this->entityManager->persist($config);
        $this->entityManager->flush();

        return ['success' => true] + $this->describe($company, $channel);
    }
}
