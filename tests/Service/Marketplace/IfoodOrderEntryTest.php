<?php

declare(strict_types=1);

namespace ControleOnline\Integration\Tests\Service\Marketplace;

use ControleOnline\Entity\Integration;
use ControleOnline\Entity\Order;
use ControleOnline\Entity\People;
use ControleOnline\Entity\Product;
use ControleOnline\Service\Client\IfoodClient;
use ControleOnline\Service\DefaultFoodService;
use ControleOnline\Service\ExtraDataService;
use ControleOnline\Service\iFoodService;
use ControleOnline\Service\Marketplace\IfoodOrderOperationsService;
use ControleOnline\Service\Marketplace\IfoodStoreOperationsService;
use ControleOnline\Service\PeopleRoleService;
use ControleOnline\Service\ProductCatalogAccessService;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Contracts\HttpClient\ResponseInterface;

/** A new iFood order has no logged user: its items must be saved and the order confirmed anyway. */
final class IfoodOrderEntryTest extends TestCase
{
    protected function setUp(): void
    {
        (new \ReflectionProperty(DefaultFoodService::class, 'logger'))->setValue(null, new NullLogger());
    }

    public function testNewItemsOfTheOrderMayBeCreatedInItsOwnStoreOnly(): void
    {
        $store = $this->company(7);
        $access = $this->access();
        $created = false;
        $this->service($access, $store, function () use ($access, $store, &$created): void {
            $access->assertWrite((new Product())->setCompany($store));
            try {
                $access->assertWrite((new Product())->setCompany($this->company(8)));
                self::fail('another company must stay refused');
            } catch (AccessDeniedException) {
                $created = true;
            }
        })->integrate($this->placed());

        self::assertTrue($created);
        $this->expectException(AccessDeniedException::class);
        $access->assertManageCompany($store);
    }

    public function testUnknownStoreGetsNoPermission(): void
    {
        $access = $this->access();
        $this->expectException(AccessDeniedException::class);
        $this->service($access, null, fn () => $access->assertManageCompany($this->company(7)))->integrate($this->placed());
    }

    public function testEntryConfirmsThroughTheOrderService(): void
    {
        $order = new Order();
        foreach ([['errno' => 0, true], ['errno' => 404, false]] as $case) {
            $orders = $this->createMock(IfoodOrderOperationsService::class);
            $orders->expects(self::once())->method('performConfirmAction')->with(self::identicalTo($order))->willReturn(['errno' => $case['errno']]);
            $stores = new class($orders) extends IfoodStoreOperationsService {
                public function __construct(private object $orders)
                {
                }

                protected function resolveMarketplaceServiceInstance(string $serviceClass): ?object
                {
                    return $serviceClass === IfoodOrderOperationsService::class ? $this->orders : null;
                }
            };
            $confirm = new \ReflectionMethod(IfoodStoreOperationsService::class, 'autoConfirmOrder');
            self::assertSame($case[0], $confirm->invoke($stores, $order, 'remote-1'));
        }
    }

    public function testConfirmationUsesTheCredentialsOfTheStore(): void
    {
        $store = $this->company(7);
        $response = $this->createStub(ResponseInterface::class);
        $response->method('getStatusCode')->willReturn(202);
        $response->method('getContent')->willReturn('');
        $client = $this->createMock(IfoodClient::class);
        $client->expects(self::once())->method('requestOrderEndpoint')
            ->with('POST', '/orders/remote-1/confirm', self::anything(), self::identicalTo($store))->willReturn($response);
        $orders = (new \ReflectionClass(IfoodOrderOperationsService::class))->newInstanceWithoutConstructor();
        $this->set($orders, 'ifoodClient', $client);

        self::assertSame(202, (new \ReflectionMethod($orders, 'confirmOrder'))->invoke($orders, 'remote-1', $store)['status']);
    }

    private function placed(): Integration
    {
        return (new Integration())->setBody((string) json_encode(['fullCode' => 'PLACED', 'orderId' => 'remote-1', 'merchantId' => 'store-1']));
    }

    private function service(ProductCatalogAccessService $access, ?People $store, \Closure $work): iFoodService
    {
        $extra = $this->createStub(ExtraDataService::class);
        $extra->method('getEntityByExtraData')->willReturnCallback(static fn ($app, $field, $code, $class) => $class === People::class ? $store : null);
        $class = new class($work) extends iFoodService {
            public function __construct(private \Closure $work)
            {
            }

            protected function init(): void
            {
            }

            public function __call(string $name, array $arguments): mixed
            {
                if ($name === 'addOrder') {
                    ($this->work)();
                }

                return $name === 'isStoreStatusWebhookEvent' ? false : null;
            }
        };
        $this->set($class, 'extraDataService', $extra);
        $class->setCatalogAccess($access);

        return $class;
    }

    private function access(): ProductCatalogAccessService
    {
        $roles = $this->createStub(PeopleRoleService::class);
        $roles->method('canAccessCompany')->willReturn(false);

        return new ProductCatalogAccessService($roles, $this->createStub(EntityManagerInterface::class));
    }

    private function company(int $id): People
    {
        $company = new People();
        $this->set($company, 'id', $id);

        return $company;
    }

    private function set(object $object, string $property, mixed $value): void
    {
        $class = new \ReflectionClass($object);
        while (!$class->hasProperty($property)) {
            $class = $class->getParentClass();
        }
        $class->getProperty($property)->setValue($object, $value);
    }
}
