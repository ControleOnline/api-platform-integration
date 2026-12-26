<?php

namespace ControleOnline\Tests\Service;

use ControleOnline\Library\Dropshipping\DropshippingRouting;
use ControleOnline\Library\Dropshipping\GenericRestSupplierConnector;
use ControleOnline\Library\Dropshipping\SupplierConfig;
use ControleOnline\Library\Dropshipping\SupplierException;
use ControleOnline\Library\Dropshipping\SupplierOrderRequest;
use ControleOnline\Library\Dropshipping\SupplierStockItem;
use ControleOnline\Library\Dropshipping\SupplierTransport;
use PHPUnit\Framework\TestCase;

/** api-platform-integration#533: generic supplier connector and dropshipping stock rules (no network, no database). */
class DropshippingConnectorTest extends TestCase
{
    private const MAPPING = [
        'stock' => ['path' => '/stock', 'sku_param' => 'sku', 'list' => 'data.items', 'sku' => 'sku', 'quantity' => 'stock', 'cost' => 'price', 'lead_time' => 'days'],
        'order' => ['path' => '/orders', 'id' => 'data.id', 'status' => 'data.status', 'tracking' => 'data.tracking'],
        'status' => ['path' => '/orders/{id}', 'status' => 'data.status', 'tracking' => 'data.tracking'],
    ];

    private function transport(array $responses): object
    {
        return new class($responses) implements SupplierTransport {
            public array $calls = [];

            public function __construct(private array $responses)
            {
            }

            public function request(string $method, string $url, array $headers = [], ?array $json = null): array
            {
                $this->calls[] = compact('method', 'url', 'headers', 'json');

                return array_shift($this->responses);
            }
        };
    }

    private function connector(object $transport, string $token = 'secret-token'): GenericRestSupplierConnector
    {
        return new GenericRestSupplierConnector(
            new SupplierConfig('b2drop', 'https://api.supplier.test/v1', $token, 'Authorization', 'Bearer', self::MAPPING),
            $transport
        );
    }

    public function testFetchStockMapsTheSupplierResponseAndSendsTheToken(): void
    {
        $transport = $this->transport([['status' => 200, 'body' => ['data' => ['items' => [
            ['sku' => 'A1', 'stock' => '7', 'price' => '12.5', 'days' => 2],
            ['sku' => 'B2', 'stock' => -3],
            ['sku' => '', 'stock' => 1],
            ['sku' => 'C3', 'stock' => 'n/a'],
        ]]]]]);
        $stock = $this->connector($transport)->fetchStock(['A1', 'B2']);

        self::assertSame(['A1', 'B2'], array_keys($stock));
        self::assertSame(7.0, $stock['A1']->quantity);
        self::assertSame(12.5, $stock['A1']->cost);
        self::assertSame(2, $stock['A1']->leadTimeDays);
        self::assertSame(0.0, $stock['B2']->quantity, 'negative supplier stock is zero');
        self::assertSame('https://api.supplier.test/v1/stock?sku=A1%2CB2', $transport->calls[0]['url']);
        self::assertSame('Bearer secret-token', $transport->calls[0]['headers']['Authorization']);
    }

    public function testHttpErrorNeverLeaksTheUrlOrTheToken(): void
    {
        $transport = $this->transport([['status' => 401, 'body' => ['error' => 'bad token secret-token']]]);
        try {
            $this->connector($transport)->fetchStock(['A1']);
            self::fail('expected SupplierException');
        } catch (SupplierException $exception) {
            self::assertSame('Fornecedor b2drop respondeu HTTP 401.', $exception->getMessage());
            self::assertStringNotContainsString('secret-token', $exception->getMessage());
        }
    }

    public function testPlaceOrderAndStatus(): void
    {
        $transport = $this->transport([
            ['status' => 201, 'body' => ['data' => ['id' => 987, 'status' => 'received']]],
            ['status' => 200, 'body' => ['data' => ['status' => 'shipped', 'tracking' => 'BR123']]],
            ['status' => 422, 'body' => null],
        ]);
        $connector = $this->connector($transport);
        $order = new SupplierOrderRequest('ORD-10', [['sku' => 'A1', 'quantity' => 2.0]], ['name' => 'Cliente']);

        $placed = $connector->placeOrder($order);
        self::assertTrue($placed->accepted);
        self::assertSame('987', $placed->supplierOrderId);
        self::assertSame('ORD-10', $transport->calls[0]['json']['reference']);
        self::assertSame([['sku' => 'A1', 'quantity' => 2.0]], $transport->calls[0]['json']['items']);

        $status = $connector->orderStatus('987');
        self::assertSame('shipped', $status->status);
        self::assertSame('BR123', $status->tracking);
        self::assertSame('https://api.supplier.test/v1/orders/987', $transport->calls[1]['url']);

        $rejected = $connector->placeOrder($order);
        self::assertFalse($rejected->accepted);
        self::assertNotNull($rejected->error);
    }

    public function testConfigNeedsHttpsAndToken(): void
    {
        self::assertTrue((new SupplierConfig('x', 'https://a.test', 't'))->isUsable());
        self::assertFalse((new SupplierConfig('x', 'http://a.test', 't'))->isUsable());
        self::assertFalse((new SupplierConfig('x', 'https://a.test', ''))->isUsable());
        self::assertSame('https://a.test', SupplierConfig::fromArray(['key' => ' X ', 'base_url' => 'https://a.test/', 'token' => 't'])->baseUrl);
    }

    public function testSupplierStockPlanZeroesSkusTheSupplierNoLongerLists(): void
    {
        $plan = DropshippingRouting::plan(
            ['A1' => new SupplierStockItem('A1', 5.0, 10.0, 3)],
            ['A1' => 11, 'GONE' => 12]
        );
        self::assertSame(['product_id' => 11, 'sku' => 'A1', 'available' => 5.0, 'cost' => 10.0, 'lead_time_days' => 3], $plan[0]);
        self::assertSame(0.0, $plan[1]['available']);
    }

    public function testProductIsDropshippingOnlyWhenEveryWarehouseIsASupplierOne(): void
    {
        $supplier = ['inventory_id' => 9, 'type' => 'dropshipping', 'supplier_id' => 4];
        self::assertSame(['inventory_id' => 9, 'supplier_id' => 4], DropshippingRouting::source([$supplier]));
        self::assertNull(DropshippingRouting::source([$supplier, ['inventory_id' => 1, 'type' => 'own', 'supplier_id' => null]]));
        self::assertNull(DropshippingRouting::source([$supplier, ['inventory_id' => 2, 'type' => 'fulfillment', 'supplier_id' => null]]));
        self::assertNull(DropshippingRouting::source([]));
        self::assertNull(DropshippingRouting::source([['inventory_id' => 9, 'type' => 'dropshipping', 'supplier_id' => null]]));
    }

    /**
     * Preset for the only public spec found among the candidates (DSLite, used by Hayamax; documenter.getpostman.com/view/5316990/RWaRNkaA):
     * "Token" header without scheme, stock at /CrossDocking/PrecoEstoque/{fornecedorid}, field names from its sample response.
     */
    public function testDsliteStyleMappingNeedsNoCodeOnlyConfig(): void
    {
        $transport = $this->transport([['status' => 200, 'body' => ['fornecedorid' => 3, 'produtos' => [
            ['produtoid' => '555', 'estoque' => 12, 'preco_dropshipping' => '19.9'],
            ['produtoid' => '556', 'estoque' => 0, 'preco_dropshipping' => '5'],
        ]]]]]);
        $connector = new GenericRestSupplierConnector(
            new SupplierConfig('dslite', 'https://api.dslite.com.br/v1', 'tok', 'Token', '', [
                'stock' => ['path' => '/CrossDocking/PrecoEstoque/3', 'list' => 'produtos', 'sku' => 'produtoid', 'quantity' => 'estoque', 'cost' => 'preco_dropshipping'],
            ]),
            $transport
        );
        $stock = $connector->fetchStock();

        self::assertSame(12.0, $stock['555']->quantity);
        self::assertSame(19.9, $stock['555']->cost);
        self::assertSame('tok', $transport->calls[0]['headers']['Token']);
        self::assertSame('https://api.dslite.com.br/v1/CrossDocking/PrecoEstoque/3', $transport->calls[0]['url']);
    }
}
