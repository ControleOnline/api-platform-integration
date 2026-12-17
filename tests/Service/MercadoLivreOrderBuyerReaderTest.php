<?php

namespace ControleOnline\Integration\Tests\Service;

use ControleOnline\Service\MercadoLivre\MercadoLivreOrderBuyerReader;
use PHPUnit\Framework\TestCase;

/** api-platform-integration#361 */
final class MercadoLivreOrderBuyerReaderTest extends TestCase
{
    public function testReadsPagesOfOrdersAndFallsBackToTheSingleOrder(): void
    {
        $orders = ['1001' => '2026-12-01 10:00:00', '1060' => '2026-12-02 10:00:00', '2000' => '2026-12-02 11:00:00', '3000' => '2026-12-02 12:00:00'];
        $offsets = [];
        $single = [];
        $waits = [];
        $failures = 1;
        $found = MercadoLivreOrderBuyerReader::collect(
            $orders,
            static function (array $query) use (&$offsets, &$failures): ?array {
                if ($failures-- > 0) {
                    return null;
                }
                $offsets[] = $query['offset'];
                $rows = [];
                for ($id = 1001 + $query['offset']; $id < min(1051 + $query['offset'], 1071); ++$id) {
                    $rows[] = ['id' => $id, 'buyer' => ['id' => $id % 2 === 0 ? 77 : 88]];
                }

                return ['results' => $rows, 'paging' => ['total' => 70]];
            },
            static function (string $id) use (&$single): ?array {
                $single[] = $id;

                return $id === '2000' ? ['id' => 2000, 'buyer' => ['id' => 99]] : null;
            },
            static function (int $milliseconds) use (&$waits): void {
                $waits[] = $milliseconds;
            },
        );

        self::assertEquals(['1001' => '88', '1060' => '77', '2000' => '99'], $found);
        self::assertSame([0, 50], $offsets);
        self::assertSame(['2000', '3000'], $single);
        self::assertContains(2000, $waits);
    }

    public function testStopsWhenMercadoLivreDoesNotAnswer(): void
    {
        $this->expectException(\RuntimeException::class);
        MercadoLivreOrderBuyerReader::collect(['1' => '2026-12-01 10:00:00'], static fn () => null, static fn () => null, static fn () => null);
    }
}
