<?php

namespace ControleOnline\Service\MercadoLivre;

use ControleOnline\Entity\People;
use ControleOnline\Service\PrintService;

/**
 * Prints Mercado Livre label PDFs on a thermal printer through the spool (api-platform-integration#476):
 * every page is rasterized here and queued as its own ESC/POS job that ends with a cut, so the tablet that
 * manages the printer (Bluetooth/USB/IP) prints one label at a time and cuts after each.
 */
class ThermalLabelPrintService
{
    public function __construct(
        private readonly PrintService $printService,
        private readonly LabelPdfRasterizer $rasterizer,
    ) {}

    /**
     * @param array{content_base64?: string, label_pages?: int|null} $document
     * @return list<int> spool ids, one per label page
     */
    public function print(People $provider, string $printerDevice, array $document, int $widthDots = ThermalLabelEscPos::WIDTH_80MM): array
    {
        $pdf = base64_decode((string) ($document['content_base64'] ?? ''), true);
        if ($pdf === false || $pdf === '') {
            throw new \InvalidArgumentException('Label document is empty.');
        }

        $pages = isset($document['label_pages']) ? (int) $document['label_pages'] : null;
        // Everything is rendered before the first job is queued: a bad PDF never leaves half a batch printed.
        $jobs = ThermalLabelEscPos::pageJobs($this->rasterizer->render($pdf, $pages), $widthDots);

        $spools = [];
        foreach ($jobs as $job) {
            $spools[] = (int) $this->printService->addRawToSpool($printerDevice, $provider, base64_encode($job))->getId();
        }

        return $spools;
    }
}
