<?php

namespace ControleOnline\Service\MercadoLivre;

use ControleOnline\Entity\People;
use ControleOnline\Entity\Spool;

/** Builds the Mercado Livre labels and queues them on a thermal printer, one spool job per label (#476, #594). */
class MercadoLivreDeviceLabelPrinter
{
    public function __construct(
        private readonly MercadoLivreShippingService $shippingService,
        private readonly ThermalLabelPrintService $thermalLabelPrint,
    ) {}

    /** @param list<int>|null $orderIds */
    /** $pending: spool created when the print was asked; it takes the first label (#594). */
    public function print(People $provider, ?array $orderIds, bool $onlyUnprinted, string $device, ?People $printedBy, ?Spool &$pending = null): array
    {
        $spools = [];
        $result = $this->shippingService->printLabels(
            $provider,
            $orderIds,
            $onlyUnprinted,
            'pdf',
            $printedBy,
            function (array $document) use ($provider, $device, &$spools, &$pending): void {
                array_push($spools, ...$this->thermalLabelPrint->print($provider, $device, $document, ThermalLabelEscPos::WIDTH_80MM, $pending));
            }
        );
        $result['target'] = 'device';
        $result['spools'] = $spools;
        $result['pages'] = count($spools);

        return $result;
    }
}
