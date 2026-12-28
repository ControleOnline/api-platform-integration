<?php

namespace ControleOnline\Integration\Tests\MessageHandler;

use ControleOnline\Entity\People;
use ControleOnline\Entity\Spool;
use ControleOnline\Message\PrintMercadoLivreLabelsMessage;
use ControleOnline\MessageHandler\PrintMercadoLivreLabelsMessageHandler;
use ControleOnline\Service\MercadoLivre\MercadoLivreDeviceLabelPrinter;
use ControleOnline\Service\PrintService;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use PHPUnit\Framework\TestCase;

if (!class_exists(People::class)) {
    require_once __DIR__ . '/../Support/PeopleStub.php';
}
if (!class_exists(Spool::class)) {
    require_once __DIR__ . '/../Support/SpoolStub.php';
}
if (!class_exists(PrintService::class)) {
    require_once __DIR__ . '/../Support/PrintServiceStub.php';
}

/**
 * Print buttons answer at once with a pending spool; the worker builds the labels (api-platform-integration#594):
 * pending -> ready (first label fills it), pending -> error (nothing built), pending -> gone (nothing to print).
 */
class PrintMercadoLivreLabelsMessageHandlerTest extends TestCase
{
    private function handler(array $people, array $spools, MercadoLivreDeviceLabelPrinter $printer, PrintService $printService): PrintMercadoLivreLabelsMessageHandler
    {
        $peopleRepository = $this->createMock(EntityRepository::class);
        $peopleRepository->method('find')->willReturnCallback(static fn ($id) => $people[(int) $id] ?? null);
        $spoolRepository = $this->createMock(EntityRepository::class);
        $spoolRepository->method('find')->willReturnCallback(static fn ($id) => $spools[(int) $id] ?? null);
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->method('getRepository')->willReturnCallback(
            static fn (string $class) => $class === Spool::class ? $spoolRepository : $peopleRepository
        );

        return new PrintMercadoLivreLabelsMessageHandler($entityManager, $printer, $printService);
    }

    public function testFirstLabelFillsThePendingSpoolAndItIsNotTouchedAgain(): void
    {
        $provider = new People(1);
        $operator = new People(7);
        $pending = new Spool(5);
        $printer = $this->createMock(MercadoLivreDeviceLabelPrinter::class);
        $printer->expects(self::once())->method('print')
            ->with($provider, [10, 11], false, 'tablet-1', $operator, $pending)
            ->willReturn(['pages' => 2, 'spools' => [5, 6], 'failed' => []]); // spool 5 took the first label
        $printService = $this->createMock(PrintService::class);
        $printService->expects(self::never())->method('failSpool');
        $printService->expects(self::never())->method('makePrintDone');

        ($this->handler([1 => $provider, 7 => $operator], [5 => $pending], $printer, $printService))(
            new PrintMercadoLivreLabelsMessage(1, [10, 11], false, 'tablet-1', 7, 5)
        );
    }

    public function testNothingBuiltLeavesThePendingSpoolAsError(): void
    {
        $pending = new Spool(5);
        $printer = $this->createMock(MercadoLivreDeviceLabelPrinter::class);
        $printer->method('print')->willReturn(['pages' => 0, 'failed' => [['order_id' => 10]]]);
        $printService = $this->createMock(PrintService::class);
        $printService->expects(self::once())->method('failSpool')->with($pending);

        ($this->handler([1 => new People(1)], [5 => $pending], $printer, $printService))(
            new PrintMercadoLivreLabelsMessage(1, [10], true, 'tablet-1', null, 5)
        );
    }

    public function testWorkerErrorLeavesThePendingSpoolAsError(): void
    {
        $pending = new Spool(5);
        $printer = $this->createMock(MercadoLivreDeviceLabelPrinter::class);
        $printer->method('print')->willThrowException(new \RuntimeException('ML down'));
        $printService = $this->createMock(PrintService::class);
        $printService->expects(self::once())->method('failSpool')->with($pending);

        ($this->handler([1 => new People(1)], [5 => $pending], $printer, $printService))(
            new PrintMercadoLivreLabelsMessage(1, null, true, 'tablet-1', null, 5)
        );
    }

    public function testNothingToPrintRemovesThePendingSpool(): void
    {
        $pending = new Spool(5);
        $printer = $this->createMock(MercadoLivreDeviceLabelPrinter::class);
        $printer->method('print')->willReturn(['pages' => 0, 'failed' => []]);
        $printService = $this->createMock(PrintService::class);
        $printService->expects(self::once())->method('makePrintDone')->with($pending);
        $printService->expects(self::never())->method('failSpool');

        ($this->handler([1 => new People(1)], [5 => $pending], $printer, $printService))(
            new PrintMercadoLivreLabelsMessage(1, null, true, 'tablet-1', null, 5)
        );
    }

    public function testUnknownCompanyPrintsNothingAndMarksTheSpoolAsError(): void
    {
        $pending = new Spool(5);
        $printer = $this->createMock(MercadoLivreDeviceLabelPrinter::class);
        $printer->expects(self::never())->method('print');
        $printService = $this->createMock(PrintService::class);
        $printService->expects(self::once())->method('failSpool')->with($pending);

        ($this->handler([], [5 => $pending], $printer, $printService))(new PrintMercadoLivreLabelsMessage(99, null, true, 'tablet-1', null, 5));
    }
}
