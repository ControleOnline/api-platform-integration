<?php

namespace ControleOnline\MessageHandler;

use ControleOnline\Entity\People;
use ControleOnline\Message\PrintMercadoLivreLabelsMessage;
use ControleOnline\Service\MercadoLivre\MercadoLivreDeviceLabelPrinter;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/** Builds the labels asked by the print buttons in the worker (api-platform-integration#594). */
#[AsMessageHandler]
class PrintMercadoLivreLabelsMessageHandler
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly MercadoLivreDeviceLabelPrinter $printer,
    ) {}

    public function __invoke(PrintMercadoLivreLabelsMessage $message): void
    {
        $people = $this->entityManager->getRepository(People::class);
        $provider = $people->find($message->providerId);
        if (!$provider instanceof People) {
            return;
        }
        $printedBy = $message->printedById !== null ? $people->find($message->printedById) : null;

        $this->printer->print(
            $provider,
            $message->orderIds,
            $message->onlyUnprinted,
            $message->device,
            $printedBy instanceof People ? $printedBy : null,
        );
    }
}
