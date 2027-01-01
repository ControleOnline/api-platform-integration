<?php

namespace ControleOnline\Library\PriceIntelligence;

/**
 * Automatic price reader of one marketplace (api-platform-integration#604). Only official or publicly allowed APIs: a
 * channel without one (Shopee today) has no source and receives its prices through the manual entry.
 */
interface CompetitorSource
{
    public function channel(): string;

    /**
     * Offers for a supplier item or own product, already restricted to titles that match its name.
     *
     * @return list<array{title: string, price: float, seller: string, url: ?string, item?: string}> item = marketplace listing id, used to drop the company's own listings
     *
     * @throws CompetitorSourceException when the marketplace cannot be read (the previous price is then kept)
     */
    public function offers(int $companyId, string $name): array;
}
