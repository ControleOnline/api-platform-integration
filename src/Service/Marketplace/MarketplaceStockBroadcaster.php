<?php

declare(strict_types=1);

namespace ControleOnline\Service\Marketplace;

use ControleOnline\Entity\People;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/** Re-sends the ERP stock of products to every marketplace channel (except the one that originated the move). */
class MarketplaceStockBroadcaster
{
    /** @param iterable<MarketplaceStockChannelInterface> $channels */
    public function __construct(
        #[AutowireIterator('app.marketplace_stock_channel')] private readonly iterable $channels = [],
    ) {
    }

    /**
     * @param list<int> $productIds
     * @param list<string> $exceptChannels channel keys left out (already updated by the caller)
     * @return array<string, array<string, mixed>> result by channel key
     */
    public function broadcast(People $company, array $productIds, array $exceptChannels = []): array
    {
        $productIds = array_values(array_unique(array_filter(array_map('intval', $productIds))));
        $results = [];
        if ($productIds === []) {
            return $results;
        }
        foreach ($this->channels as $channel) {
            $key = $channel->channelKey();
            if (in_array($key, $exceptChannels, true)) {
                continue;
            }
            try {
                $results[$key] = $channel->pushProducts($company, $productIds);
            } catch (\Throwable $exception) {
                // One broken channel never blocks the others.
                $results[$key] = ['success' => false, 'error' => $exception::class];
            }
        }

        return $results;
    }
}
