<?php

declare(strict_types=1);

namespace ControleOnline\Tests\Controller\Catalog;

use ControleOnline\Controller\MercadoLivre;
use ControleOnline\Entity\People;
use ControleOnline\Service\ApiCatalog\MercadoLivreItemsApiCatalog;
use ControleOnline\Service\ApiCatalog\MercadoLivreLabelsApiCatalog;
use ControleOnline\Service\ApiCatalog\MercadoLivreListingsApiCatalog;
use ControleOnline\Service\ApiCatalog\MercadoLivreOperationsApiCatalog;
use ControleOnline\Service\ApiCatalog\MercadoLivrePromotionsApiCatalog;
use ControleOnline\Service\ApiCatalog\MercadoLivreSalesApiCatalog;
use ControleOnline\Service\ApiCatalog\MercadoLivreServiceApiCatalog;
use ControleOnline\Service\Mcp\MercadoLivreMcpProvider;
use ControleOnline\Service\McpBusinessTools;
use ControleOnline\Service\McpMercadoLivreProviderInterface;
use ControleOnline\Service\MercadoLivreService;
use ControleOnline\Service\PeopleRoleService;
use ControleOnline\Service\PeopleService;
use ControleOnline\Service\RequestPayloadService;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\User\UserInterface;

/** Mercado Livre in the API catalog: what is declared exists, takes these inputs and refuses other companies. */
final class MercadoLivreCatalogTest extends TestCase
{
    private const CONTROLLERS = [
        MercadoLivre\AdsController::class, MercadoLivre\CatalogEligibilityController::class, MercadoLivre\ClaimsController::class,
        MercadoLivre\CompetitionController::class, MercadoLivre\FullController::class, MercadoLivre\ItemsController::class,
        MercadoLivre\ListingsController::class, MercadoLivre\MessagingController::class, MercadoLivre\NotificationsController::class,
        MercadoLivre\OrderFinanceController::class, MercadoLivre\PricingAutomationController::class, MercadoLivre\PromotionsController::class,
        MercadoLivre\SalesController::class, MercadoLivre\ShippingLabelController::class,
    ];

    public function testEveryToolHasOneDeclaredEndpointAndEveryDeclarationHasARoute(): void
    {
        $declared = self::declared();
        // Labels: printing, scan and settings are declared too, and were never mercadolivre_* tools.
        self::assertCount(count(McpBusinessTools::mercadoLivreDefinitions(true)) + 3, $declared);
        self::assertSame([], array_values(array_diff(array_keys($declared), array_keys(self::routes()))));
    }

    public function testOnlyGetIsARead(): void
    {
        foreach (self::declared() as $endpoint => $declaration) {
            self::assertSame(!str_starts_with($endpoint, 'GET '), $declaration['write'] ?? false, $endpoint);
        }
    }

    /** The controller of each declared endpoint names every declared parameter, so none is silently ignored. */
    public function testDeclaredParametersAreTheOnesTheControllersRead(): void
    {
        $passedWhole = ['ads->updateCampaign', 'addShippingEvidence', 'reviewReturn', 'addVariation', 'updateVariation', 'promotions->join'];
        foreach (self::declared() as $endpoint => $declaration) {
            $method = self::routes()[$endpoint];
            if ($method->class === MercadoLivre\ItemsController::class) {
                continue; // reads its own declaration
            }
            $code = implode('', array_slice(file($method->getFileName()), $method->getStartLine() - 1, $method->getEndLine() - $method->getStartLine() + 1));
            $whole = array_filter($passedWhole, static fn (string $call): bool => str_contains($code, $call)) !== [];
            $fields = [...array_keys($declaration['query'] ?? []), ...($whole ? [] : array_keys($declaration['body']['properties'] ?? []))];
            foreach (array_diff($fields, ['company_id', 'provider_id']) as $field) {
                self::assertStringContainsString("'{$field}'", $code, "{$endpoint}: {$field}");
            }
        }
    }

    #[DataProvider('panelControllers')]
    public function testPanelEndpointsRefuseOtherCompanies(string $class): void
    {
        $called = 0;
        foreach (self::declared() as $endpoint => $declaration) {
            $method = self::routes()[$endpoint];
            if ($method->class !== $class) {
                continue;
            }
            $request = Request::create('/?company_id=9&provider_id=9', explode(' ', $endpoint)[0], content: str_starts_with($endpoint, 'GET ') ? null : '{}');
            $arguments = array_map(
                static fn (\ReflectionParameter $parameter): mixed => $parameter->getName() === 'request' ? $request : 'MLB1',
                $method->getParameters()
            );
            $response = $method->invoke($this->panelController($class), ...$arguments);

            self::assertContains($response->getStatusCode(), [400, 403], $endpoint);
            self::assertStringContainsStringIgnoringCase('provider', (string) $response->getContent(), $endpoint);
            ++$called;
        }
        self::assertGreaterThan(0, $called);
    }

    public static function panelControllers(): iterable
    {
        foreach (array_diff(self::CONTROLLERS, [MercadoLivre\ItemsController::class]) as $class) {
            yield (new \ReflectionClass($class))->getShortName() => [$class];
        }
    }

    public function testNewEndpointsRefuseOtherCompaniesBeforeReachingMercadoLivre(): void
    {
        $service = $this->createMock(MercadoLivreService::class);
        $service->expects(self::never())->method(self::anything());
        $provider = (new \ReflectionClass(MercadoLivreMcpProvider::class))->newInstanceWithoutConstructor();
        foreach (['entityManager' => $this->entities(), 'peopleRoleService' => $this->roles(), 'mercadoLivreService' => $service] as $name => $value) {
            (new \ReflectionProperty($provider, $name))->setValue($provider, $value);
        }
        $controller = $this->items($provider);

        foreach (self::validCalls() as $method => [$path, $body]) {
            $response = $controller->{$method}(self::request('company_id=9', $path, $body));
            self::assertSame(403, $response->getStatusCode(), $method . ' ' . $response->getContent());
        }
        self::assertCount(count(MercadoLivreItemsApiCatalog::TOOLS), self::validCalls());
    }

    public function testNewEndpointsReachTheProviderWithTypedInput(): void
    {
        $provider = $this->createMock(McpMercadoLivreProviderInterface::class);
        $provider->expects(self::once())->method('searchItems')->with(3, 0, 10)->willReturn(['ids' => []]);
        $provider->expects(self::once())->method('updateItem')->with(3, 'MLB1', ['price' => 9.5])->willReturn([]);
        $provider->expects(self::once())->method('uploadItemClip')->with(3, 'MLB1', 'a.mp4', 'video', null)->willReturn([]);
        $controller = $this->items($provider);

        self::assertSame(200, $controller->searchItems(self::request('company_id=3&limit=10'))->getStatusCode());
        self::assertSame(200, $controller->updateItem(self::request('company_id=3', ['item_id' => 'MLB1'], '{"fields":{"price":9.5}}'))->getStatusCode());
        self::assertSame(200, $controller->uploadItemClip(self::request('company_id=3', ['item_id' => 'MLB1'], '{"filename":"a.mp4","video_base64":"dmlkZW8="}'))->getStatusCode());
    }

    #[DataProvider('unsafeCalls')]
    public function testUnsafeWritesAreRefused(string $method, string $query, string $body): void
    {
        $provider = $this->createMock(McpMercadoLivreProviderInterface::class);
        $provider->expects(self::never())->method(self::anything());

        self::assertSame(400, $this->items($provider)->{$method}(self::request($query, ['item_id' => 'MLB1'], $body))->getStatusCode());
    }

    public static function unsafeCalls(): iterable
    {
        yield 'closing without confirmation' => ['updateItemStatus', 'company_id=3', '{"status":"closed"}'];
        yield 'status hidden in the fields' => ['updateItem', 'company_id=3', '{"fields":{"status":"closed"}}'];
        yield 'no company' => ['syncItem', '', '{}'];
        yield 'company in the body' => ['syncItem', 'company_id=3', '{"company_id":9}'];
        yield 'incomplete item' => ['createItem', 'company_id=3', '{"item":{"title":"x"}}'];
    }

    /** @return array<string, array{array<string, string>, string|null}> one valid call per new endpoint */
    private static function validCalls(): array
    {
        $item = ['item_id' => 'MLB1'];
        $category = ['category_id' => 'MLB2'];

        return [
            'status' => [[], null],
            'getCurrentUser' => [[], null],
            'searchItems' => [[], null],
            'getItemDescription' => [$item, null],
            'getItemClips' => [$item, null],
            'getCategory' => [$category, null],
            'getCategoryAttributes' => [$category, null],
            'searchOrders' => [[], null],
            'importOrders' => [[], '{}'],
            'importProducts' => [[], '{"showcase_id":1}'],
            'createItem' => [[], '{"item":{"title":"x","category_id":"MLB2","price":1,"currency_id":"BRL","available_quantity":1,"listing_type_id":"free"}}'],
            'updateItem' => [$item, '{"fields":{"price":1}}'],
            'updateItemDescription' => [$item, '{"plain_text":"x"}'],
            'updateItemStatus' => [$item, '{"status":"paused"}'],
            'syncItem' => [$item, '{}'],
            'uploadItemClip' => [$item, '{"filename":"a.mp4","video_base64":"dmlkZW8="}'],
        ];
    }

    private function items(McpMercadoLivreProviderInterface $provider): MercadoLivre\ItemsController
    {
        return new MercadoLivre\ItemsController(new McpBusinessTools(mercadoLivreProvider: $provider), new MercadoLivreItemsApiCatalog());
    }

    /** The company exists and the user is logged in, but has no access to it. Reaching any other service is an error. */
    private function panelController(string $class): object
    {
        $people = $this->createStub(PeopleService::class);
        $people->method('canAccessCompany')->willReturn(false);
        $user = new class($this->people(1)) implements UserInterface {
            public function __construct(private readonly People $people)
            {
            }

            public function getPeople(): People
            {
                return $this->people;
            }

            public function getRoles(): array
            {
                return ['ROLE_HUMAN'];
            }

            public function eraseCredentials(): void
            {
            }

            public function getUserIdentifier(): string
            {
                return 'user';
            }
        };
        $tokens = new TokenStorage();
        $tokens->setToken(new UsernamePasswordToken($user, 'main', ['ROLE_HUMAN']));

        $controller = (new \ReflectionClass($class))->newInstanceWithoutConstructor();
        $services = ['entityManager' => $this->entities(), 'security' => $tokens, 'peopleService' => $people, 'requestPayloadService' => new RequestPayloadService()];
        foreach ($services as $name => $service) {
            (new \ReflectionProperty($controller, $name))->setValue($controller, $service);
        }

        return $controller;
    }

    private function entities(): EntityManagerInterface
    {
        $repository = $this->createStub(EntityRepository::class);
        $repository->method('find')->willReturnCallback(fn (mixed $id): People => $this->people((int) $id));
        $entities = $this->createStub(EntityManagerInterface::class);
        $entities->method('getRepository')->willReturn($repository);

        return $entities;
    }

    private function roles(): PeopleRoleService
    {
        $roles = $this->createStub(PeopleRoleService::class);
        $roles->method('getAccessibleCompaniesForPeople')->willReturn([$this->people(3)]);

        return $roles;
    }

    private function people(int $id): People
    {
        $people = $this->createStub(People::class);
        $people->method('getId')->willReturn($id);

        return $people;
    }

    /** @return array<string, array<string, mixed>> */
    private static function declared(): array
    {
        return array_merge(...array_map(static fn (object $catalog): array => $catalog->endpoints(), [
            new MercadoLivreItemsApiCatalog(), new MercadoLivreLabelsApiCatalog(), new MercadoLivreListingsApiCatalog(),
            new MercadoLivreOperationsApiCatalog(), new MercadoLivrePromotionsApiCatalog(), new MercadoLivreSalesApiCatalog(),
            new MercadoLivreServiceApiCatalog(),
        ]));
    }

    /** @return array<string, \ReflectionMethod> */
    private static function routes(): array
    {
        $routes = [];
        foreach (self::CONTROLLERS as $controller) {
            $class = new \ReflectionClass($controller);
            $prefix = ($class->getAttributes(Route::class)[0] ?? null)?->getArguments()[0] ?? '';
            foreach ($class->getMethods() as $method) {
                foreach ($method->getAttributes(Route::class) as $attribute) {
                    foreach ($attribute->getArguments()['methods'] as $verb) {
                        $routes[$verb . ' ' . $prefix . $attribute->getArguments()[0]] = $method;
                    }
                }
            }
        }

        return $routes;
    }

    private static function request(string $query, array $path = [], ?string $body = null): Request
    {
        $request = Request::create('/?' . $query, $body === null ? 'GET' : 'POST', content: $body);
        $request->attributes->add($path);

        return $request;
    }
}
