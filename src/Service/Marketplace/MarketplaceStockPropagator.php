<?php

declare(strict_types=1);

namespace ControleOnline\Service\Marketplace;

use ControleOnline\Entity\People;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/**
 * After a sale on one channel took stock out of (or put it back in) the ERP warehouse, sends the new quantity of those
 * products to every other connected channel. The channel that originated the change is skipped: it already
 * knows its own sale.
 */
class MarketplaceStockPropagator
{
    /** @param iterable<MarketplaceStockChannelInterface> $channels */
    public function __construct(
        #[AutowireIterator('app.marketplace_stock_channel')]
        private readonly iterable $channels,
    ) {
    }

    /**
     * @param list<int> $productIds
     * @return array<string, array<string, mixed>> result by channel key
     */
    public function propagate(People $company, array $productIds, ?string $originChannel = null): array
    {
        $productIds = array_values(array_unique(array_filter(array_map('intval', $productIds))));
        if ($productIds === []) {
            return [];
        }
        $results = [];
        foreach ($this->channels as $channel) {
            $key = $channel->channelKey();
            if ($key === $originChannel) {
                continue;
            }
            try {
                if (!$channel->isConnected($company)) {
                    continue;
                }
                $results[$key] = $channel->pushProducts($company, $productIds);
            } catch (\Throwable $exception) {
                $results[$key] = ['success' => false, 'error' => $exception::class];
            }
        }

        return $results;
    }
}
