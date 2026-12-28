<?php

namespace ControleOnline\Service\MercadoLivre;

use ControleOnline\Entity\People;

/** Builds the Mercado Livre labels and queues them on a thermal printer, one spool job per label (#476, #594). */
class MercadoLivreDeviceLabelPrinter
{
    public function __construct(
        private readonly MercadoLivreShippingService $shippingService,
        private readonly ThermalLabelPrintService $thermalLabelPrint,
    ) {}

    /** @param list<int>|null $orderIds */
    public function print(People $provider, ?array $orderIds, bool $onlyUnprinted, string $device, ?People $printedBy): array
    {
        $spools = [];
        $result = $this->shippingService->printLabels(
            $provider,
            $orderIds,
            $onlyUnprinted,
            'pdf',
            $printedBy,
            function (array $document) use ($provider, $device, &$spools): void {
                array_push($spools, ...$this->thermalLabelPrint->print($provider, $device, $document));
            }
        );
        $result['target'] = 'device';
        $result['spools'] = $spools;
        $result['pages'] = count($spools);

        return $result;
    }
}
