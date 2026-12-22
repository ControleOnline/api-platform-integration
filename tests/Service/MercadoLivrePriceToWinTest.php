<?php

declare(strict_types=1);

namespace ControleOnline\Integration\Tests\Service;

use ControleOnline\Service\MercadoLivre\MercadoLivrePriceToWin;
use PHPUnit\Framework\TestCase;

/** Pure rules of the catalog competition (api-platform-integration#413). */
final class MercadoLivrePriceToWinTest extends TestCase
{
    public function testCompetingIsLosingAndCarriesThePriceToWinAndTheGap(): void
    {
        $row = MercadoLivrePriceToWin::normalize([
            'status' => 'competing', 'current_price' => 120.0, 'price_to_win' => 99.9, 'visit_share' => 'minimum',
            'winner' => ['item_id' => 'MLB9', 'price' => 99.9, 'boosts' => [['id' => 'free_shipping', 'status' => 'opportunity', 'description' => 'Frete grátis']]],
            'boosts' => [['id' => 'free_shipping', 'status' => 'opportunity', 'description' => 'Ofereça frete grátis']],
        ], 'MLB1');

        self::assertSame('competing', $row['status']);
        self::assertTrue($row['losing']);
        self::assertSame(120.0, $row['our_price']);
        self::assertSame(99.9, $row['price_to_win']);
        self::assertSame(20.1, $row['difference']);
        self::assertSame(16.75, $row['difference_pct']);
        self::assertSame('MLB9', $row['best_competitor']['item_id']);
        self::assertSame(99.9, $row['best_competitor']['price']);
        self::assertSame('free_shipping', $row['boosts'][0]['id']);
        self::assertNull($row['no_data_reason']);
    }

    public function testWinningAndSharingAreNotLosingAndHaveNoGap(): void
    {
        $winning = MercadoLivrePriceToWin::normalize(['status' => 'winning', 'current_price' => 80, 'price_to_win' => 80], 'MLB1');
        $sharing = MercadoLivrePriceToWin::normalize(['status' => 'sharing_first_place', 'current_price' => 80, 'price_to_win' => 80, 'competitors_sharing_first_place' => 2], 'MLB2');

        self::assertFalse($winning['losing']);
        self::assertNull($winning['difference']);
        self::assertSame('sharing_first_place', $sharing['status']);
        self::assertFalse($sharing['losing']);
        self::assertSame(2, $sharing['competitors_sharing_first_place']);
    }

    public function testMissingOrUnknownDataIsNoDataNeverWinning(): void
    {
        foreach ([null, [], ['status' => 'listed', 'price_to_win' => 50], ['status' => 'banana'], ['current_price' => 10]] as $body) {
            $row = MercadoLivrePriceToWin::normalize($body, 'MLB1', 100.0);
            self::assertSame('no_data', $row['status'], json_encode($body));
            self::assertFalse($row['losing']);
            self::assertNull($row['price_to_win'], 'no data never carries a price to win');
            self::assertNull($row['best_competitor']);
            self::assertSame([], $row['boosts']);
            self::assertSame((float) ($body['current_price'] ?? 100.0), $row['our_price']);
            self::assertNotNull($row['no_data_reason']);
        }
        self::assertSame('not_in_catalog', MercadoLivrePriceToWin::normalize(null, 'MLB1', null, 'not_in_catalog')['no_data_reason']);
        self::assertSame('status_listed', MercadoLivrePriceToWin::normalize(['status' => 'listed'], 'MLB1')['no_data_reason']);
    }

    public function testOffersAreSortedCheapestFirstAndOurPositionIsFound(): void
    {
        $result = MercadoLivrePriceToWin::offers(['results' => [
            ['item_id' => 'MLB3', 'seller_id' => 30, 'price' => 130, 'shipping' => ['free_shipping' => false]],
            ['item_id' => 'MLB1', 'seller_id' => 10, 'price' => 100.5, 'shipping' => ['free_shipping' => true, 'logistic_type' => 'fulfillment'], 'official_store_id' => 7],
            ['item_id' => 'MLB2', 'seller_id' => 20, 'price' => 'x'],
            ['item_id' => 'MLB4', 'seller_id' => 40, 'price' => 115],
        ]], 'MLB4');

        self::assertSame(3, $result['total']);
        self::assertSame(100.5, $result['cheapest_price']);
        self::assertSame(['MLB1', 'MLB4', 'MLB3'], array_column($result['offers'], 'item_id'));
        self::assertSame(2, $result['our_position']);
        self::assertTrue($result['offers'][0]['free_shipping']);
        self::assertTrue($result['offers'][0]['official_store']);
        self::assertTrue($result['offers'][1]['own']);
        self::assertFalse($result['offers'][2]['own']);
        self::assertSame(['offers' => [], 'total' => 0, 'our_position' => null, 'cheapest_price' => null], MercadoLivrePriceToWin::offers(null));
    }

    public function testOurOfferCanBeFoundBySellerId(): void
    {
        $result = MercadoLivrePriceToWin::offers(['results' => [['item_id' => 'MLB8', 'seller_id' => 55, 'price' => 90]]], null, '55');

        self::assertSame(1, $result['our_position']);
    }

    public function testSummaryCountsEveryStatusAndSortsLosingFirstByBiggestGap(): void
    {
        $rows = [
            ['item_id' => 'A', 'status' => 'winning'],
            ['item_id' => 'B', 'status' => 'competing', 'difference' => 5.0],
            ['item_id' => 'C', 'status' => 'no_data'],
            ['item_id' => 'D', 'status' => 'competing', 'difference' => 30.0],
            ['item_id' => 'E', 'status' => 'sharing_first_place'],
        ];

        self::assertSame(['competing' => 2, 'sharing_first_place' => 1, 'winning' => 1, 'no_data' => 1, 'total' => 5], MercadoLivrePriceToWin::summarize($rows));
        self::assertSame(['D', 'B', 'E', 'A', 'C'], array_column(MercadoLivrePriceToWin::sortForReport($rows), 'item_id'));
        self::assertSame(['competing' => 0, 'sharing_first_place' => 0, 'winning' => 0, 'no_data' => 0, 'total' => 0], MercadoLivrePriceToWin::summarize([]));
    }

    public function testStartedLosingNeedsAPreviousReadingThatWasNotLosing(): void
    {
        $losing = ['status' => 'competing'];

        self::assertTrue(MercadoLivrePriceToWin::startedLosing(['status' => 'winning'], $losing));
        self::assertTrue(MercadoLivrePriceToWin::startedLosing(['status' => 'no_data'], $losing));
        self::assertFalse(MercadoLivrePriceToWin::startedLosing(['status' => 'competing'], $losing));
        self::assertFalse(MercadoLivrePriceToWin::startedLosing(null, $losing), 'first reading is not a transition');
        self::assertFalse(MercadoLivrePriceToWin::startedLosing(['status' => 'competing'], ['status' => 'winning']));
    }
}
