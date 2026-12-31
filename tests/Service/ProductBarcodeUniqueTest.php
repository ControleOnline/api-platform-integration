<?php

namespace ControleOnline\Tests\Service;

use ControleOnline\Service\Picking\ProductBarcodeService;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;

/** A barcode belongs to only one product of each company (app-community#2343). */
final class ProductBarcodeUniqueTest extends TestCase
{
    public function testCodeOfAnotherProductIsNotWritten(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('fetchAssociative')->willReturn(['id' => '7', 'name' => 'Caneta']);
        $db->expects(self::never())->method('executeStatement');

        self::assertSame(['id' => 7, 'name' => 'Caneta'], $this->service($db)->store(9, '', null, '000789', 'operator'));
    }

    public function testFreeCodeIsWrittenNormalized(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('fetchAssociative')->willReturn(false);
        $db->expects(self::once())->method('executeStatement')
            ->with(self::anything(), self::callback(static fn (array $params): bool => $params['code'] === '789'));

        self::assertNull($this->service($db)->store(9, '', null, '000789', 'operator'));
    }

    private function service(Connection $db): ProductBarcodeService
    {
        $manager = $this->createMock(EntityManagerInterface::class);
        $manager->method('getConnection')->willReturn($db);

        return new ProductBarcodeService($manager);
    }
}
