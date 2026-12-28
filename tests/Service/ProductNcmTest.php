<?php

namespace ControleOnline\Integration\Tests\Service;

use ControleOnline\Entity\People;
use ControleOnline\Service\Fiscal\NcmChannelInterface;
use ControleOnline\Service\Fiscal\NcmRules;
use ControleOnline\Service\Fiscal\ProductNcmPropagationService;
use ControleOnline\Service\Fiscal\ProductNcmService;
use PHPUnit\Framework\TestCase;

if (!class_exists(People::class)) {
    require_once __DIR__ . '/../Support/PeopleStub.php';
}

/** NCM of the products (api-platform-integration#611): NF-e first, Mercado Livre as support, review on divergence. */
final class ProductNcmTest extends TestCase
{
    private const NFE = '<?xml version="1.0"?><nfeProc xmlns="http://www.portalfiscal.inf.br/nfe"><NFe><infNFe>'
        . '<det nItem="1"><prod><cProd>ABC-1</cProd><cEAN>7891234567895</cEAN><xProd>Pochete</xProd><NCM>4202.92.00</NCM><qCom>10.0000</qCom></prod></det>'
        . '<det nItem="2"><prod><cProd>XYZ</cProd><cEAN>SEM GTIN</cEAN><cEANTrib>SEM GTIN</cEANTrib><xProd>Sem ncm</xProd><NCM>00</NCM><qCom>1</qCom></prod></det>'
        . '</infNFe></NFe></nfeProc>';

    public function testNormalizeAcceptsOnlyEightDigits(): void
    {
        self::assertSame('42029200', NcmRules::normalize('4202.92.00'));
        self::assertNull(NcmRules::normalize('4202'));
        self::assertNull(NcmRules::normalize('00000000'));
        self::assertNull(NcmRules::normalize(null));
        self::assertSame('4202.92.00', NcmRules::format('42029200'));
    }

    public function testPurchaseItemsReadsSupplierCodeGtinAndNcm(): void
    {
        $items = NcmRules::purchaseItems(self::NFE);

        self::assertCount(2, $items);
        self::assertSame(['cProd' => 'ABC-1', 'gtin' => '7891234567895', 'xProd' => 'Pochete', 'ncm' => '42029200', 'qty' => 10.0], $items[0]);
        self::assertSame('', $items[1]['gtin']);
        self::assertNull($items[1]['ncm']);
        self::assertSame([], NcmRules::purchaseItems('not xml'));
        self::assertSame([], NcmRules::purchaseItems(''));
    }

    public function testDecideNoteFirstMlSupportDivergenceToReview(): void
    {
        self::assertSame(['group' => 'filled_purchase', 'ncm' => '42029200'], NcmRules::decide('4202.92.00', null));
        self::assertSame(['group' => 'filled_purchase', 'ncm' => '42029200'], NcmRules::decide('42029200', '42029200'));
        self::assertSame(['group' => 'filled_ml', 'ncm' => '85176277'], NcmRules::decide(null, '85176277'));
        self::assertSame(['group' => 'divergent', 'ncm' => null], NcmRules::decide('42029200', '85176277'));
        self::assertSame(['group' => 'no_source', 'ncm' => null], NcmRules::decide(null, null));
    }

    public function testSourceOptionLimitsWhatIsConsidered(): void
    {
        self::assertSame('filled_ml', NcmRules::decide('42029200', '85176277', 'ml')['group']);
        self::assertSame('filled_purchase', NcmRules::decide('42029200', '85176277', 'purchase')['group']);
        self::assertSame('no_source', NcmRules::decide(null, '85176277', 'purchase')['group']);
    }

    public function testPurchaseNcmMatchesBySupplierCodeOrGtinAndRefusesConflicts(): void
    {
        $index = ['supplier' => ['7|ABC-1' => '42029200', '7|B' => '11111111'], 'gtin' => ['7891234567895' => '42029200', '5' . '' => '22222222']];

        self::assertSame('42029200', NcmRules::purchaseNcm(1, $index, ['7|ABC-1'], []));
        self::assertSame('42029200', NcmRules::purchaseNcm(1, $index, [], ['07891234567895']));
        self::assertSame('42029200', NcmRules::purchaseNcm(1, $index, ['7|ABC-1'], ['7891234567895']));
        self::assertNull(NcmRules::purchaseNcm(1, $index, ['7|B'], ['7891234567895']), 'two NCMs for one product: no automatic choice');
        self::assertNull(NcmRules::purchaseNcm(1, $index, ['8|ABC-1'], []), 'other supplier');
    }

    public function testListingPayloadNcmIsReadAndStripped(): void
    {
        self::assertSame('85176277', NcmRules::fromListing(['ncm' => '8517.62.77']));
        self::assertSame('85176277', NcmRules::fromListing(['fiscal_information' => ['ncm' => '85176277']]));
        self::assertNull(NcmRules::fromListing(['title' => 'x']));
        self::assertSame(['title' => 'x'], NcmRules::stripFromListing(['title' => 'x', 'ncm' => '85176277', 'fiscal_information' => ['ncm' => '1']]));
    }

    public function testFiscalPayloadOnlyReplacesTheNcm(): void
    {
        $current = ['sku' => 'S', 'type' => 'single', 'tax_information' => ['ncm' => '11111111', 'origin_type' => 'reseller']];

        self::assertSame(
            ['sku' => 'S', 'type' => 'single', 'tax_information' => ['ncm' => '42029200', 'origin_type' => 'reseller']],
            NcmRules::fiscalPayload($current, 'S', 't', '42029200')
        );
        self::assertSame('42029200', NcmRules::fiscalPayload(null, 'S', 't', '42029200')['tax_information']['ncm']);
    }

    public function testPropagationIsDryRunUnlessApplyAndSkipsReviewAndSyncedProducts(): void
    {
        $company = $this->company();
        $channel = $this->createMock(NcmChannelInterface::class);
        $channel->method('channel')->willReturn('mercadolivre');
        $channel->method('listings')->willReturn([1 => 'MLB1', 2 => 'MLB2', 3 => 'MLB3', 4 => 'MLB4', 5 => 'MLB5']);
        $channel->method('remoteNcm')->willReturnCallback(static fn ($c, int $id): ?string => [1 => null, 2 => '99999999', 3 => '42029200', 4 => null, 5 => null][$id]);

        $ncm = $this->createMock(ProductNcmService::class);
        $ncm->method('storedNcms')->willReturn([1 => '42029200', 2 => '42029200', 3 => '42029200', 4 => '42029200']);
        $ncm->method('reviewList')->willReturn([4 => 'nfe:42029200;ml:85176277']);
        $ncm->method('pushedNcms')->willReturn([]);
        $ncm->method('products')->willReturn([['id' => 1, 'sku' => 'A', 'product' => 'P1'], ['id' => 2, 'sku' => 'B', 'product' => 'P2']]);
        $ncm->method('channels')->willReturn([$channel]);

        $service = new ProductNcmPropagationService($ncm);

        $channel->expects(self::exactly(2))->method('push')->willReturnCallback(static fn ($c, $id, $r, $s, $t, $n, bool $apply): array => ['status' => $apply ? 'sent' : 'would_send']);
        $ncm->expects(self::never())->method('markPushed');
        $dry = $service->propagate($company, null, false);
        self::assertTrue($dry['dry_run']);
        self::assertSame(['listings' => 5, 'no_erp_ncm' => 1, 'in_review' => 1, 'in_sync' => 1, 'would_send' => 2, 'sent' => 0, 'failed' => 0], $dry['channels']['mercadolivre']);
    }

    public function testApplyMarksPushedOnlyOnSuccess(): void
    {
        $company = $this->company();
        $channel = $this->createMock(NcmChannelInterface::class);
        $channel->method('channel')->willReturn('mercadolivre');
        $channel->method('listings')->willReturn([1 => 'MLB1', 2 => 'MLB2']);
        $channel->method('remoteNcm')->willReturn(null);
        $channel->method('push')->willReturnCallback(static fn ($c, int $id): array => $id === 1 ? ['status' => 'sent'] : ['status' => 'failed', 'message' => 'x']);

        $ncm = $this->createMock(ProductNcmService::class);
        $ncm->method('storedNcms')->willReturn([1 => '42029200', 2 => '42029200']);
        $ncm->method('reviewList')->willReturn([]);
        $ncm->method('pushedNcms')->willReturn([]);
        $ncm->method('products')->willReturn([]);
        $ncm->method('channels')->willReturn([$channel]);
        $ncm->expects(self::once())->method('markPushed')->with(1, 'mercadolivre', '42029200');

        $report = (new ProductNcmPropagationService($ncm))->propagate($company, 'mercadolivre', true);

        self::assertSame(1, $report['channels']['mercadolivre']['sent']);
        self::assertSame(1, $report['channels']['mercadolivre']['failed']);
    }

    private function company(): People
    {
        $company = $this->createStub(People::class);
        $company->method('getId')->willReturn(1);

        return $company;
    }
}
