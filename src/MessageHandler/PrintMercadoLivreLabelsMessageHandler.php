<?php

namespace ControleOnline\MessageHandler;

use ControleOnline\Entity\People;
use ControleOnline\Entity\Spool;
use ControleOnline\Message\PrintMercadoLivreLabelsMessage;
use ControleOnline\Service\MercadoLivre\MercadoLivreDeviceLabelPrinter;
use ControleOnline\Service\MercadoLivre\LabelSpoolGuard;
use ControleOnline\Service\PrintService;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Builds the labels asked by the print buttons in the worker (api-platform-integration#594). The pending spool
 * created with the request takes the first label (it opens and wakes the device again); when nothing could be
 * built it stays in the queue as "error", and when there was nothing to print it leaves the queue.
 */
#[AsMessageHandler]
class PrintMercadoLivreLabelsMessageHandler
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly MercadoLivreDeviceLabelPrinter $printer,
        private readonly PrintService $printService,
        private readonly ?LoggerInterface $logger = null,
        private readonly ?LabelSpoolGuard $labelSpoolGuard = null,
    ) {}

    public function __invoke(PrintMercadoLivreLabelsMessage $message): void
    {
        $provider = $this->entityManager->getRepository(People::class)->find($message->providerId);
        $pending = $message->spoolId !== null ? $this->entityManager->getRepository(Spool::class)->find($message->spoolId) : null;
        $pending = $pending instanceof Spool ? $pending : null;
        if (!$provider instanceof People) {
            if ($pending) {
                $this->printService->failSpool($pending);
            }

            return;
        }
        $printedBy = $message->printedById !== null ? $this->entityManager->getRepository(People::class)->find($message->printedById) : null;

        try {
            $result = $this->printer->print(
                $provider,
                $message->orderIds,
                $message->onlyUnprinted,
                $message->device,
                $printedBy instanceof People ? $printedBy : null,
                $pending,
            );
        } catch (\Throwable $error) {
            $this->logger?->error('Label print failed in the worker.', ['spoolId' => $message->spoolId, 'class' => $error::class, 'message' => $error->getMessage()]);
            if ($pending) {
                $this->printService->failSpool($pending);
            }

            return;
        }

        // Every spool of this request carries its order key, so the same labels are not queued again (#607).
        $key = LabelSpoolGuard::key($message->orderIds);
        foreach ((array) ($result['spools'] ?? []) as $spoolId) {
            $spool = $this->entityManager->getRepository(Spool::class)->find((int) $spoolId);
            if ($spool instanceof Spool) {
                $this->labelSpoolGuard?->mark($spool, $key);
            }
        }

        $failed = (array) ($result['failed'] ?? []);
        if ($failed !== []) {
            $this->logger?->warning('Some labels could not be built.', ['spoolId' => $message->spoolId, 'failed' => count($failed)]);
        }
        // The first label filled the pending spool: it is open now and the device was told.
        $filled = $pending && in_array((int) $pending->getId(), array_map('intval', (array) ($result['spools'] ?? [])), true);
        if ($pending && !$filled) {
            $failed !== [] ? $this->printService->failSpool($pending) : $this->printService->makePrintDone($pending);
        }
    }
}
