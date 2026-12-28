<?php

declare(strict_types=1);

namespace ControleOnline\Service\Fiscal;

use ControleOnline\Entity\People;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * Extension point of the NCM propagation (api-platform-integration#611): one implementation per sales
 * channel (Mercado Livre now; Shopee, Amazon and the next ones just implement this interface and are
 * picked up by the products:ncm:propagate command).
 */
#[AutoconfigureTag('controleonline.ncm_channel')]
interface NcmChannelInterface
{
    /** Channel key, e.g. "mercadolivre". */
    public function channel(): string;

    /**
     * Published listings of the company: product id => remote listing id (only products published on the channel).
     *
     * @return array<int, string>
     */
    public function listings(People $company): array;

    /**
     * NCM currently registered on the channel for a listing; null when the channel has none.
     */
    public function remoteNcm(People $company, int $productId, string $remoteId, string $sku): ?string;

    /**
     * Sends the NCM to the channel. Must not send anything when $apply is false.
     *
     * @return array{status: string, message?: string} status: sent | would_send | failed
     */
    public function push(People $company, int $productId, string $remoteId, string $sku, string $title, string $ncm, bool $apply): array;
}
