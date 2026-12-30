<?php

namespace ControleOnline\Integration\Tests\Service;

use ControleOnline\Service\MercadoLivre\MercadoLivreInvoiceData;
use PHPUnit\Framework\TestCase;

class MercadoLivreInvoiceDataTest extends TestCase
{
    public function testCfopFollowsTheFaturadorRules(): void
    {
        self::assertSame('5102', MercadoLivreInvoiceData::cfop('SP', 'SP', false, false));
        self::assertSame('5101', MercadoLivreInvoiceData::cfop('SP', 'sp', true, false));
        self::assertSame('6108', MercadoLivreInvoiceData::cfop('SP', 'RJ', false, false));
        self::assertSame('6107', MercadoLivreInvoiceData::cfop('SP', 'RJ', true, false));
        self::assertSame('6102', MercadoLivreInvoiceData::cfop('SP', 'RJ', false, true));
        self::assertSame('6101', MercadoLivreInvoiceData::cfop('SP', 'RJ', true, true));
    }

    public function testCfopConfigsOverrideTheDefaults(): void
    {
        $defaults = ['cfop_internal' => '5405', 'cfop_interstate' => '6404'];
        self::assertSame('5405', MercadoLivreInvoiceData::cfop('SP', 'SP', false, false, $defaults));
        self::assertSame('6404', MercadoLivreInvoiceData::cfop('SP', 'MG', false, false, $defaults));
    }

    public function testItemUsesNonContributorCfopAndFaturadorPisCofins(): void
    {
        $item = MercadoLivreInvoiceData::item(
            ['item' => ['id' => 'MLB1', 'title' => 'Fone', 'seller_sku' => 'SKU1'], 'quantity' => 2, 'unit_price' => 10.5],
            ['tax_information' => ['ncm' => '8518.30.00', 'cest' => '2110200', 'origin_type' => 'reseller', 'origin_detail' => '2', 'csosn' => '102']],
            '2000001',
            'SP',
            'BA',
            []
        );

        self::assertSame('6108', $item['CFOP']);
        self::assertSame('07', $item['PIS_CST']);
        self::assertSame('07', $item['COFINS_CST']);
        self::assertSame(2, $item['orig']);
        self::assertSame(21.0, $item['vProd']);
    }

    public function testFiscalEntryFindsTheEntryInsideListsAndWrappers(): void
    {
        $entry = ['sku' => 'A', 'tax_information' => ['ncm' => '85183000']];
        self::assertSame($entry, MercadoLivreInvoiceData::fiscalEntry($entry));
        self::assertSame($entry, MercadoLivreInvoiceData::fiscalEntry([$entry]));
        self::assertSame($entry, MercadoLivreInvoiceData::fiscalEntry(['fiscal_information' => $entry]));
        $red = ['variation_id' => '11', 'tax_information' => ['ncm' => '1']];
        $blue = ['variation_id' => '22', 'tax_information' => ['ncm' => '2']];
        self::assertSame($blue, MercadoLivreInvoiceData::fiscalEntry(['variations' => [$red, $blue]], '22'));
        self::assertSame($red, MercadoLivreInvoiceData::fiscalEntry([$red, $blue]));
        self::assertNull(MercadoLivreInvoiceData::fiscalEntry(['message' => 'Item not found.']));
        self::assertNull(MercadoLivreInvoiceData::fiscalEntry(null));
    }

    public function testErpNcmFillsAListingWithoutFiscalDataInMercadoLivre(): void
    {
        // Listing without "dados fiscais" in Mercado Livre (fiscal_information 404): the ERP product NCM is used.
        $fiscal = MercadoLivreInvoiceData::withErpNcm(null, ['', '8517.62.77', '85183000']);
        self::assertSame('85176277', $fiscal['tax_information']['ncm']);
        self::assertSame('erp', $fiscal['ncm_source']);
        self::assertSame('single', $fiscal['type']);

        $item = MercadoLivreInvoiceData::item(
            ['item' => ['id' => 'MLB8090517872', 'title' => 'Capacete'], 'quantity' => 1, 'unit_price' => 199.9],
            $fiscal, '2000010', 'MG', 'MG', ['csosn' => '102']
        );
        self::assertSame('85176277', $item['NCM']);
        self::assertSame('5102', $item['CFOP']);
        self::assertSame('MLB8090517872', $item['cProd']);
    }

    public function testMercadoLivreNcmWinsAndErpOnlyCompletesTheEntry(): void
    {
        $ml = ['type' => 'single', 'tax_information' => ['ncm' => '42029200', 'origin_detail' => '2']];
        self::assertSame($ml, MercadoLivreInvoiceData::withErpNcm($ml, ['85176277']));

        $partial = MercadoLivreInvoiceData::withErpNcm(['type' => 'single', 'sku' => 'X', 'tax_information' => ['ncm' => '', 'origin_detail' => '2', 'csosn' => '500']], ['85176277']);
        self::assertSame(['ncm' => '85176277', 'origin_detail' => '2', 'csosn' => '500'], $partial['tax_information']);
        self::assertSame('X', $partial['sku']);
    }

    public function testWithoutNcmAnywhereTheItemStillFails(): void
    {
        self::assertNull(MercadoLivreInvoiceData::withErpNcm(null, ['', '00000000', '1234', null]));

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('sem NCM nos dados fiscais do Mercado Livre nem no produto do ERP');
        MercadoLivreInvoiceData::item(['item' => ['id' => 'MLB1'], 'quantity' => 1, 'unit_price' => 10], null, '1', 'MG', 'SP');
    }
}
