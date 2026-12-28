<?php

namespace ControleOnline\Integration\Tests\MessageHandler;

use ControleOnline\Entity\People;
use ControleOnline\Message\PrintMercadoLivreLabelsMessage;
use ControleOnline\MessageHandler\PrintMercadoLivreLabelsMessageHandler;
use ControleOnline\Service\MercadoLivre\MercadoLivreDeviceLabelPrinter;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ObjectRepository;
use PHPUnit\Framework\TestCase;

if (!class_exists(People::class)) {
    require_once __DIR__ . '/../Support/PeopleStub.php';
}

/** Print buttons answer at once; the worker builds the labels (api-platform-integration#594). */
class PrintMercadoLivreLabelsMessageHandlerTest extends TestCase
{
    private function handler(array $people, MercadoLivreDeviceLabelPrinter $printer): PrintMercadoLivreLabelsMessageHandler
    {
        $repository = $this->createMock(ObjectRepository::class);
        $repository->method('find')->willReturnCallback(static fn ($id) => $people[(int) $id] ?? null);
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->method('getRepository')->willReturn($repository);

        return new PrintMercadoLivreLabelsMessageHandler($entityManager, $printer);
    }

    public function testWorkerBuildsTheLabelsOfTheRequestedOrdersOnTheChosenPrinter(): void
    {
        $provider = new People(1);
        $operator = new People(7);
        $printer = $this->createMock(MercadoLivreDeviceLabelPrinter::class);
        $printer->expects(self::once())->method('print')
            ->with($provider, [10, 11], false, 'tablet-1', $operator)
            ->willReturn(['pages' => 2]);

        ($this->handler([1 => $provider, 7 => $operator], $printer))(
            new PrintMercadoLivreLabelsMessage(1, [10, 11], false, 'tablet-1', 7)
        );
    }

    public function testPrintAllWithoutOperatorStillPrints(): void
    {
        $provider = new People(1);
        $printer = $this->createMock(MercadoLivreDeviceLabelPrinter::class);
        $printer->expects(self::once())->method('print')->with($provider, null, true, 'tablet-1', null)->willReturn([]);

        ($this->handler([1 => $provider], $printer))(new PrintMercadoLivreLabelsMessage(1, null, true, 'tablet-1'));
    }

    public function testUnknownCompanyPrintsNothing(): void
    {
        $printer = $this->createMock(MercadoLivreDeviceLabelPrinter::class);
        $printer->expects(self::never())->method('print');

        ($this->handler([], $printer))(new PrintMercadoLivreLabelsMessage(99, null, true, 'tablet-1'));
    }
}
