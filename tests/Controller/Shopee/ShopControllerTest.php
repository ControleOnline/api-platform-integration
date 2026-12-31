<?php

declare(strict_types=1);

namespace ControleOnline\Tests\Controller\Shopee;

use ControleOnline\Controller\Shopee\ShopController;
use ControleOnline\Service\ApiCatalog\ShopeeApiCatalog;
use ControleOnline\Service\McpShopeeProviderInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

final class ShopControllerTest extends TestCase
{
    /** Every route is declared in the catalog and every declaration has a route: the AI sees exactly what exists. */
    public function testRoutesMatchTheCatalog(): void
    {
        $routes = [];
        foreach ((new \ReflectionClass(ShopController::class))->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
            foreach ($method->getAttributes(Route::class) as $attribute) {
                $arguments = $attribute->getArguments();
                $routes[] = $arguments['methods'][0] . ' ' . ShopeeApiCatalog::BASE . $arguments[0];
            }
        }

        self::assertEqualsCanonicalizing(array_keys((new ShopeeApiCatalog())->endpoints()), $routes);
    }

    #[DataProvider('calls')]
    public function testPassesTypedInputToTheProvider(string $action, Request $request, string $providerMethod, array $expected): void
    {
        $provider = $this->createMock(McpShopeeProviderInterface::class);
        $provider->expects(self::once())->method($providerMethod)->with(...$expected)->willReturn(['ok' => true]);

        self::assertSame(200, (new ShopController($provider, new ShopeeApiCatalog()))->{$action}($request)->getStatusCode());
    }

    public static function calls(): iterable
    {
        yield 'connection' => ['connection', self::get('company_id=3'), 'getStatus', [3]];
        yield 'items with defaults' => ['items', self::get('company_id=3'), 'listItems', [3, 0, 50, []]];
        yield 'items' => ['items', self::get('company_id=3&offset=50&page_size=10&statuses[]=NORMAL'), 'listItems', [3, 50, 10, ['NORMAL']]];
        yield 'item' => ['item', self::get('company_id=3', ['item_id' => '7']), 'getItem', [3, 7]];
        yield 'orders' => ['orders', self::get('company_id=3&status=SHIPPED'), 'listOrders', [3, null, null, null, 50, 'SHIPPED']];
        yield 'order' => ['order', self::get('company_id=3', ['order_sn' => 'A1']), 'getOrder', [3, 'A1']];
        yield 'tracking' => ['tracking', self::get('company_id=3', ['order_sn' => 'A1']), 'getTrackingNumber', [3, 'A1', null]];
        yield 'import' => ['importOrders', self::send('{"company_id":3}'), 'importOrders', [3, null, 50]];
        yield 'zero stock' => ['stock', self::send('{"company_id":3,"stock":0}', ['item_id' => '7']), 'updateStock', [3, 7, 0, 0]];
        yield 'price' => ['price', self::send('{"company_id":3,"model_id":2,"price":10}', ['item_id' => '7']), 'updatePrice', [3, 7, 2, 10.0]];
        yield 'item update' => ['updateItem', self::send('{"company_id":3,"item_sku":"X"}', ['item_id' => '7']), 'updateItem', [3, 7, ['item_sku' => 'X']]];
        yield 'stock sync' => ['syncStock', self::send('{"company_id":3,"skus":["a",""]}'), 'syncStock', [3, ['a'], 500]];
    }

    #[DataProvider('invalid')]
    public function testInvalidInputNeverReachesTheProvider(string $action, Request $request, string $message): void
    {
        $provider = $this->createMock(McpShopeeProviderInterface::class);
        $provider->expects(self::never())->method(self::anything());
        $response = (new ShopController($provider, new ShopeeApiCatalog()))->{$action}($request);

        self::assertSame([400, ['error' => $message]], [$response->getStatusCode(), json_decode((string) $response->getContent(), true)]);
    }

    public static function invalid(): iterable
    {
        yield 'no company' => ['items', self::get(''), 'company_id is required'];
        yield 'negative stock' => ['stock', self::send('{"company_id":3,"stock":-1}', ['item_id' => '7']), 'stock is invalid'];
        yield 'free price' => ['price', self::send('{"company_id":3,"price":0}', ['item_id' => '7']), 'price is invalid'];
        yield 'nothing to update' => ['updateItem', self::send('{"company_id":3}', ['item_id' => '7']), 'item_name, item_sku or description is required'];
    }

    private static function get(string $query, array $path = []): Request
    {
        return self::routed(Request::create('/?' . $query), $path);
    }

    private static function send(string $body, array $path = []): Request
    {
        return self::routed(Request::create('/', 'POST', content: $body), $path);
    }

    private static function routed(Request $request, array $path): Request
    {
        $request->attributes->add($path);

        return $request;
    }
}
