<?php

namespace ControleOnline\Integration\Tests\Service;

use ControleOnline\Entity\People;
use ControleOnline\Service\Client\MercadoLivreClient;
use ControleOnline\Service\ConfigService;
use ControleOnline\Service\ExtraDataService;
use ControleOnline\Service\FileService;
use ControleOnline\Service\LoggerService;
use ControleOnline\Service\MercadoLivreService;
use ControleOnline\Service\PeopleRoleService;
use ControleOnline\Service\PeopleService;
use ControleOnline\Service\StatusService;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use ReflectionMethod;

final class MercadoLivreServiceTest extends TestCase
{
    public function testBuildOAuthCallbackUrlUsesFixedMercadoLivreRoute(): void
    {
        $service = $this->createService();
        $method = new ReflectionMethod(MercadoLivreService::class, 'buildOAuthCallbackUrl');
        $method->setAccessible(true);

        self::assertSame(
            'https://api.controleonline.com/oauth/mercadolivre/return',
            $method->invoke($service, 'https://api.controleonline.com', 'erp.jaguncos.com.br')
        );
    }

    public function testListUserItemIdsFetchesEveryPageAndDeduplicatesResults(): void
    {
        $provider = new class extends People {
        };

        $client = $this->createMock(MercadoLivreClient::class);
        $client
            ->expects(self::exactly(2))
            ->method('searchUserItems')
            ->willReturnCallback(static function (string $userId, ?People $providerArg, int $offset, int $limit): array {
                self::assertSame('seller-1', $userId);
                self::assertInstanceOf(People::class, $providerArg);
                self::assertSame(2, $limit);

                return match ($offset) {
                    0 => [
                        'results' => ['MLB1', 'MLB2'],
                        'paging' => ['total' => 3],
                    ],
                    2 => [
                        'results' => ['MLB2', 'MLB3'],
                        'paging' => ['total' => 3],
                    ],
                    default => [
                        'results' => [],
                        'paging' => ['total' => 3],
                    ],
                };
            });

        $service = $this->createService($client);
        $method = new ReflectionMethod(MercadoLivreService::class, 'listUserItemIds');
        $method->setAccessible(true);

        self::assertSame(
            ['MLB1', 'MLB2', 'MLB3'],
            $method->invoke($service, 'seller-1', $provider, 2)
        );
    }

    private function createService(?MercadoLivreClient $client = null, ?ConfigService $configService = null, ?PeopleService $peopleService = null): MercadoLivreService
    {
        $entityManager = $this->createStub(EntityManagerInterface::class);
        $configService = $configService ?? $this->createStub(ConfigService::class);
        $extraDataService = $this->createStub(ExtraDataService::class);
        $fileService = $this->createStub(FileService::class);
        $peopleService ??= $this->createStub(PeopleService::class);
        $peopleRoleService = $this->createStub(PeopleRoleService::class);
        $statusService = $this->createStub(StatusService::class);

        $loggerService = $this->createStub(LoggerService::class);
        $loggerService->method('getLogger')->willReturn(new NullLogger());

        return new MercadoLivreService(
            $entityManager,
            $client ?? $this->createStub(MercadoLivreClient::class),
            $configService,
            $extraDataService,
            $fileService,
            $peopleService,
            $peopleRoleService,
            $statusService,
            $loggerService,
        );
    }

    /** #357: the buyer of an imported order shows up in Clientes. */
    public function testBuyerIsLinkedToTheSellerAsClient(): void
    {
        $provider = new class extends People {
        };
        $buyer = new class extends People {
        };
        $people = $this->createMock(PeopleService::class);
        $people->expects(self::once())->method('discoveryLink')->with($provider, $buyer, 'client');

        $link = new ReflectionMethod(MercadoLivreService::class, 'linkBuyer');
        $service = $this->createService(null, null, $people);
        $link->invoke($service, $provider, $buyer);
        $link->invoke($service, $provider, $provider);
    }

    public function testBuyerLinkFailureDoesNotBlockTheOrder(): void
    {
        $people = $this->createMock(PeopleService::class);
        $people->expects(self::once())->method('discoveryLink')->willThrowException(new \RuntimeException('denied'));

        (new ReflectionMethod(MercadoLivreService::class, 'linkBuyer'))->invoke(
            $this->createService(null, null, $people),
            new class extends People {
            },
            new class extends People {
            }
        );
    }

    public function testPushItemStockRequiresConnection(): void
    {
        $config = $this->createStub(ConfigService::class);
        $config->method('getConfig')->willReturn(null);
        $service = $this->createService(null, $config);
        $provider = new class extends People {
        };
        $result = $service->pushItemStock($provider, 'MLB9', 3);
        self::assertFalse($result['success']);
        self::assertSame('not_connected', $result['error']);
    }

    public function testPushItemStockSuccess(): void
    {
        $client = $this->createMock(MercadoLivreClient::class);
        $client->expects(self::once())
            ->method('updateItemAvailableQuantity')
            ->with('MLB9', 4, self::isInstanceOf(People::class))
            ->willReturn(['id' => 'MLB9', 'available_quantity' => 4, 'status' => 'active']);

        $config = $this->createStub(ConfigService::class);
        $config->method('getConfig')->willReturnCallback(
            static fn ($provider, $key) => $key === 'mercado-livre-access-token' ? 'tok' : null
        );

        $service = $this->createService($client, $config);
        $provider = new class extends People {
        };
        $result = $service->pushItemStock($provider, 'MLB9', 4);
        self::assertTrue($result['success']);
        self::assertSame(4, $result['available_quantity']);
    }


    public function testSearchOrdersRequiresSellerId(): void
    {
        $config = $this->createStub(ConfigService::class);
        $config->method('getConfig')->willReturn(null);
        $service = $this->createService(null, $config);
        $provider = new class extends People {
        };
        $result = $service->searchOrders($provider, 0, 10);
        self::assertFalse($result['success']);
        self::assertSame('missing_user_id', $result['error']);
    }


    private function connectedConfig(): ConfigService
    {
        $config = $this->createStub(ConfigService::class);
        $config->method('getConfig')->willReturnCallback(
            static fn ($provider, $key) => $key === 'mercado-livre-access-token' ? 'tok' : null
        );

        return $config;
    }

    /** #143: same quantity in ML already, nothing is sent. */
    public function testPushItemStockSkipsWhenQuantityIsAlreadyTheSame(): void
    {
        $client = $this->createMock(MercadoLivreClient::class);
        $client->method('getItem')->willReturn(['id' => 'MLB9', 'available_quantity' => 4, 'status' => 'active']);
        $client->expects(self::never())->method('updateItemAvailableQuantity');
        $client->expects(self::never())->method('updateItemStatus');

        $result = $this->createService($client, $this->connectedConfig())->pushItemStock(new class extends People {}, 'MLB9', 4);

        self::assertTrue($result['success']);
        self::assertTrue($result['unchanged']);
        self::assertNull($result['status_change']);
    }

    /** #143: stock 0 pauses an active listing. */
    public function testPushItemStockZeroPausesActiveListing(): void
    {
        $client = $this->createMock(MercadoLivreClient::class);
        $client->method('getItem')->willReturn(['id' => 'MLB9', 'available_quantity' => 3, 'status' => 'active']);
        $client->expects(self::once())->method('updateItemAvailableQuantity')->with('MLB9', 0)
            ->willReturn(['id' => 'MLB9', 'available_quantity' => 0, 'status' => 'active']);
        $client->expects(self::once())->method('updateItemStatus')->with('MLB9', 'paused')->willReturn(['id' => 'MLB9', 'status' => 'paused']);

        $result = $this->createService($client, $this->connectedConfig())->pushItemStock(new class extends People {}, 'MLB9', 0);

        self::assertTrue($result['success']);
        self::assertSame('paused', $result['status_change']);
    }

    /** #143: stock back reactivates a listing paused for lack of stock. */
    public function testPushItemStockBackReactivatesOutOfStockListing(): void
    {
        $client = $this->createMock(MercadoLivreClient::class);
        $client->method('getItem')->willReturn(['id' => 'MLB9', 'available_quantity' => 0, 'status' => 'paused', 'sub_status' => ['out_of_stock']]);
        $client->expects(self::once())->method('updateItemAvailableQuantity')->with('MLB9', 5)
            ->willReturn(['id' => 'MLB9', 'available_quantity' => 5, 'status' => 'paused', 'sub_status' => ['out_of_stock']]);
        $client->expects(self::once())->method('updateItemStatus')->with('MLB9', 'active')->willReturn(['id' => 'MLB9', 'status' => 'active']);

        $result = $this->createService($client, $this->connectedConfig())->pushItemStock(new class extends People {}, 'MLB9', 5);

        self::assertSame('activated', $result['status_change']);
    }

    /** #143: a listing paused by the seller is never reactivated by the stock. */
    public function testPushItemStockDoesNotReactivateListingPausedBySeller(): void
    {
        $client = $this->createMock(MercadoLivreClient::class);
        $client->method('getItem')->willReturn(['id' => 'MLB9', 'available_quantity' => 0, 'status' => 'paused', 'sub_status' => []]);
        $client->expects(self::once())->method('updateItemAvailableQuantity')
            ->willReturn(['id' => 'MLB9', 'available_quantity' => 5, 'status' => 'paused']);
        $client->expects(self::never())->method('updateItemStatus');

        $result = $this->createService($client, $this->connectedConfig())->pushItemStock(new class extends People {}, 'MLB9', 5);

        self::assertTrue($result['success']);
        self::assertNull($result['status_change']);
    }

    /** #143: without the ERP as stock master nothing is sent to Mercado Livre. */
    public function testSyncStockToMarketplaceRespectsStockMaster(): void
    {
        $client = $this->createMock(MercadoLivreClient::class);
        $client->expects(self::never())->method('updateItemAvailableQuantity');
        $client->expects(self::never())->method('getItem');

        $result = $this->createService($client, $this->connectedConfig())->syncStockToMarketplace(new class extends People {});

        self::assertSame('stock_master_is_marketplace', $result['skipped']);
    }
}
