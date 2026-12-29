<?php

namespace ControleOnline\Service\MercadoLivre;

use ControleOnline\Entity\DeviceConfig;
use ControleOnline\Entity\People;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * Prints the Mercado Livre shipping labels of a company by itself, even with no screen open: the first
 * display device with `display-auto-print-product` on and a `printer` receives one label (and one cut)
 * per shipment. The printed mark keeps a label from going out twice; a failure leaves it unprinted.
 */
class MercadoLivreLabelAutoPrintService
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly MercadoLivreShippingService $shippingService,
        private readonly ThermalLabelPrintService $thermalLabelPrint,
        private readonly ?LoggerInterface $logger = null,
    ) {}

    /** @return array{printer?: string, printed?: int, failed?: int, skipped?: string} */
    public function run(People $company): array
    {
        $rows = [];
        foreach ($this->entityManager->getRepository(DeviceConfig::class)->findBy(['people' => $company]) as $deviceConfig) {
            if ($deviceConfig instanceof DeviceConfig) {
                $configs = $deviceConfig->getConfigs(true);
                $rows[] = ['type' => $deviceConfig->getType(), 'configs' => is_array($configs) ? $configs : []];
            }
        }
        $printers = MercadoLivreLabelAutoPrint::printers($rows);
        if ($printers === []) {
            return ['skipped' => 'no_device'];
        }

        // Notifications keep the local shipment summaries current: no call to Mercado Livre on every run.
        $orderIds = [];
        foreach ($this->shippingService->listPendingShipments($company, false) as $entry) {
            if (MercadoLivreLabelAutoPrint::shouldPrint($entry['shipment'])) {
                foreach ($entry['orders'] as $order) {
                    $orderIds[] = (int) $order->getId();
                }
            }
        }
        if ($orderIds === []) {
            return ['skipped' => 'nothing_to_print'];
        }

        $printer = $printers[0];
        try {
            $result = $this->shippingService->printLabels(
                $company,
                $orderIds,
                // The orders were chosen above by shouldPrint; the generic "unprinted" filter would drop the ones
                // Mercado Livre already shows as `printed` (its own label download), the very case fixed here.
                false,
                'pdf',
                null,
                function (array $document) use ($company, $printer): void {
                    $this->thermalLabelPrint->print($company, $printer, $document);
                },
                false
            );
        } catch (\Throwable $exception) {
            $this->logger?->error('Mercado Livre label auto print failed', ['company' => $company->getId(), 'error' => $exception->getMessage()]);

            return ['printer' => $printer, 'printed' => 0, 'failed' => count($orderIds)];
        }
        foreach ($result['failed'] as $failure) {
            $this->logger?->warning('Mercado Livre label auto print: shipment left unprinted', $failure);
        }

        return ['printer' => $printer, 'printed' => count($result['printed']), 'failed' => count($result['failed'])];
    }
}
