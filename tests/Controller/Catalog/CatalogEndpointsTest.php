<?php

declare(strict_types=1);

namespace ControleOnline\Tests\Controller\Catalog;

use ControleOnline\Controller\Amazon\SellerController;
use ControleOnline\Controller\Google\MarketingController;
use ControleOnline\Controller\LinkedIn\LinkedInController;
use ControleOnline\Controller\Tools\GithubController;
use ControleOnline\Controller\Tools\PaperclipController;
use ControleOnline\Controller\Tools\TrelloController;
use ControleOnline\Entity\Config;
use ControleOnline\Entity\People;
use ControleOnline\Service\ApiCatalog\AmazonApiCatalog;
use ControleOnline\Service\ApiCatalog\GithubApiCatalog;
use ControleOnline\Service\ApiCatalog\GoogleMarketingApiCatalog;
use ControleOnline\Service\ApiCatalog\LinkedInApiCatalog;
use ControleOnline\Service\ApiCatalog\PaperclipApiCatalog;
use ControleOnline\Service\ApiCatalog\TrelloApiCatalog;
use ControleOnline\Service\ConfigService;
use ControleOnline\Service\Google\AdSenseService;
use ControleOnline\Service\Google\GoogleAdsReaderService;
use ControleOnline\Service\Google\GoogleAdsWriterService;
use ControleOnline\Service\Google\GoogleAnalyticsService;
use ControleOnline\Service\Google\GoogleMarketingOAuthService;
use ControleOnline\Service\Google\GoogleMarketingOAuthState;
use ControleOnline\Service\Google\GoogleMarketingTokenStore;
use ControleOnline\Service\Google\GoogleSearchConsoleService;
use ControleOnline\Service\LoggerService;
use ControleOnline\Service\McpAmazonProviderInterface;
use ControleOnline\Service\McpGithubTools;
use ControleOnline\Service\McpLinkedInProviderInterface;
use ControleOnline\Service\McpPaperclipTools;
use ControleOnline\Service\McpTrelloClient;
use ControleOnline\Service\McpTrelloTools;
use ControleOnline\Service\PeopleRoleService;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/** Endpoints converted from the hand-written MCP tools: who gets in, and above all who does not (api-community#1144). */
final class CatalogEndpointsTest extends TestCase
{
    private const OWN_COMPANY = 3;
    private const BOARD = '7b1a2b3c4d5e6f7a8b9c0d1e';
    private const ENV = ['GITHUB_ISSUES_TOKEN', 'PAPERCLIP_URL', 'PAPERCLIP_API_KEY', 'PAPERCLIP_COMPANY_ID', 'TRELLO_API_KEY', 'TRELLO_API_SECRET'];

    /** @var list<array{string, string, mixed}> calls to the outside world */
    private array $sent = [];
    private array $serverEnv = [];

    protected function setUp(): void
    {
        $this->serverEnv = $_SERVER;
        foreach (self::ENV as $name) {
            $_SERVER[$name] = $name === 'PAPERCLIP_URL' ? 'https://paperclip.test' : 'test';
        }
    }

    protected function tearDown(): void
    {
        $_SERVER = $this->serverEnv;
    }

    #[DataProvider('controllers')]
    public function testRoutesMatchTheCatalogAndNeedLogin(string $controller, string $group, string $role): void
    {
        $class = new \ReflectionClass($controller);
        $prefix = ($class->getAttributes(Route::class)[0] ?? null)?->getArguments()[0] ?? '';
        $routes = [];
        foreach ($class->getMethods() as $method) {
            foreach ($method->getAttributes(Route::class) as $attribute) {
                $routes[] = $attribute->getArguments()['methods'][0] . ' ' . $prefix . $attribute->getArguments()[0];
            }
        }

        self::assertSame($role, $class->getAttributes(IsGranted::class)[0]->getArguments()[0]);
        self::assertNotEmpty($routes);
        self::assertEqualsCanonicalizing($routes, match ($group) {
            'github' => array_keys(GithubApiCatalog::ENDPOINTS),
            'paperclip' => array_keys(PaperclipApiCatalog::ENDPOINTS),
            'trello' => array_keys(TrelloApiCatalog::ENDPOINTS),
            'amazon' => array_keys((new AmazonApiCatalog())->endpoints()),
            'linkedin' => array_keys((new LinkedInApiCatalog())->endpoints()),
            'marketing' => array_keys((new GoogleMarketingApiCatalog())->endpoints()),
        });
    }

    public static function controllers(): iterable
    {
        yield 'GitHub' => [GithubController::class, 'github', 'ROLE_SUPER'];
        yield 'Paperclip' => [PaperclipController::class, 'paperclip', 'ROLE_SUPER'];
        yield 'Trello' => [TrelloController::class, 'trello', 'ROLE_HUMAN'];
        yield 'Amazon' => [SellerController::class, 'amazon', 'ROLE_HUMAN'];
        yield 'LinkedIn' => [LinkedInController::class, 'linkedin', 'ROLE_HUMAN'];
        yield 'Google marketing' => [MarketingController::class, 'marketing', 'ROLE_HUMAN'];
    }

    public function testGithubAndPaperclipAreInvisibleAndClosedToOthers(): void
    {
        self::assertSame([], $this->github(false)->endpoints());
        self::assertSame([], $this->paperclip(false)->endpoints());

        $calls = [
            (new GithubController($this->github(false)))->issues(self::get('')),
            (new GithubController($this->github(false)))->createIssue(self::send('{"title":"a","body":"b","confirm":true}')),
            (new PaperclipController($this->paperclip(false)))->agents(self::get('')),
            (new PaperclipController($this->paperclip(false)))->updateIssue(self::send('{"status":"done","confirm":true}', ['issue' => 'CON-1'])),
        ];
        self::assertSame([403, 403, 403, 403], array_map(static fn (Response $response): int => $response->getStatusCode(), $calls));
        self::assertSame([], $this->sent);
    }

    /** The provider refuses by itself too, should the catalog ever be bypassed. */
    public function testProvidersRefuseOthersByThemselves(): void
    {
        foreach ([[$this->github(false), 'GET /integrations/github/issues'], [$this->paperclip(false), 'GET /integrations/paperclip/agents']] as [$catalog, $endpoint]) {
            try {
                $catalog->call($endpoint, []);
                self::fail('Expected a refusal.');
            } catch (\InvalidArgumentException $exception) {
                self::assertStringContainsString('super admin', $exception->getMessage());
            }
        }
        self::assertSame([], $this->sent);
    }

    public function testSuperAdminUsesGithubAndPaperclip(): void
    {
        $issues = (new GithubController($this->github(true)))->issues(self::get('repository=app-community&limit=5'));
        self::assertSame(200, $issues->getStatusCode());
        self::assertStringContainsString('repo%3AControleOnline%2Fapp-community', $this->sent[0][1]);

        $comment = (new PaperclipController($this->paperclip(true)))->comment(self::send('{"body":"oi","confirm":true}', ['issue' => 'con-7']));
        self::assertSame(['message' => 'OK: comment added to CON-7.'], json_decode((string) $comment->getContent(), true));
        self::assertSame(['POST', '/api/issues/CON-7/comments'], array_slice($this->sent[1], 0, 2));
    }

    public function testWithoutConfirmationNothingIsWritten(): void
    {
        $response = (new GithubController($this->github(true)))->createIssue(self::send('{"title":"a","body":"b","confirm":false}'));

        self::assertStringContainsString('NOT CREATED', (string) $response->getContent());
        self::assertSame([], $this->sent);
    }

    public function testReadsAreNotDeclaredAsWritesNorTheOtherWayRound(): void
    {
        foreach ([$this->github(true), $this->paperclip(true), $this->trello()] as $catalog) {
            foreach ($catalog->endpoints() as $endpoint => $declaration) {
                self::assertSame(!str_starts_with($endpoint, 'GET '), $declaration['write'] ?? false, $endpoint);
            }
        }
    }

    public function testNotConfiguredOnTheServerMeansNotOffered(): void
    {
        unset($_SERVER['PAPERCLIP_API_KEY'], $_SERVER['GITHUB_ISSUES_TOKEN']);

        self::assertSame([], $this->paperclip(true)->endpoints());
        self::assertSame([], $this->github(true)->endpoints());
    }

    #[DataProvider('companies')]
    public function testCompanyEndpointsOnlyServeTheUsersCompanies(int $status, int $company): void
    {
        $trello = (new TrelloController($this->trello()))->board(self::get('company_id=' . $company, ['board_id' => self::BOARD]));
        $trelloWrite = (new TrelloController($this->trello()))->createLabel(self::send('{"company_id":' . $company . ',"name":"x"}', ['board_id' => self::BOARD]));
        $google = $this->marketing()->connections(self::get('company_id=' . $company));

        self::assertSame([$status, $status, $status], [$trello->getStatusCode(), $trelloWrite->getStatusCode(), $google->getStatusCode()]);
        self::assertCount($status === 200 ? 2 : 0, $this->sent);
    }

    public static function companies(): iterable
    {
        yield 'own' => [200, self::OWN_COMPANY];
        yield 'of the chain or a stranger' => [403, 9];
    }

    public function testMarketingWritesAreRefusedForOtherCompanies(): void
    {
        $response = $this->marketing()->pause(self::send('{"company_id":9}', ['campaign_id' => '123']));

        self::assertSame(403, $response->getStatusCode());
    }

    public function testAmazonAndLinkedInRefusalsBecome403(): void
    {
        $refusal = new \InvalidArgumentException('Company is not accessible to the current user');
        $amazon = $this->createStub(McpAmazonProviderInterface::class);
        $amazon->method('updateListingPrice')->willThrowException($refusal);
        $linkedIn = $this->createStub(McpLinkedInProviderInterface::class);
        $linkedIn->method('createPost')->willThrowException($refusal);

        self::assertSame(403, (new SellerController($amazon, new AmazonApiCatalog()))->price(self::send('{"company_id":9,"sku":"A","amount":1}'))->getStatusCode());
        self::assertSame(403, (new LinkedInController($linkedIn, new LinkedInApiCatalog()))->post(self::send('{"company_id":9,"text":"oi"}'))->getStatusCode());
    }

    public function testAmazonAndLinkedInPassTypedInput(): void
    {
        $amazon = $this->createMock(McpAmazonProviderInterface::class);
        $amazon->expects(self::once())->method('updateListingPrice')->with(3, 'A/1', 10.0, 'USD')->willReturn([]);
        $amazon->expects(self::once())->method('listOrders')->with(3, null, null, 50, ['Shipped'])->willReturn([]);
        $seller = new SellerController($amazon, new AmazonApiCatalog());
        self::assertSame(200, $seller->price(self::send('{"company_id":3,"sku":"A/1","amount":10,"currency":"usd"}'))->getStatusCode());
        self::assertSame(200, $seller->orders(self::get('company_id=3&statuses[]=Shipped'))->getStatusCode());

        $linkedIn = $this->createMock(McpLinkedInProviderInterface::class);
        $linkedIn->expects(self::once())->method('createOrganizationPost')->with(3, 'urn:li:organization:1', 'oi')->willReturn([]);
        self::assertSame(200, (new LinkedInController($linkedIn, new LinkedInApiCatalog()))
            ->organizationPost(self::send('{"company_id":3,"organization_urn":"urn:li:organization:1","text":" oi "}'))->getStatusCode());
    }

    #[DataProvider('invalid')]
    public function testInvalidInputIsRefused(string $query): void
    {
        self::assertSame(400, $this->marketing()->adsReport(self::get($query))->getStatusCode());
    }

    public static function invalid(): iterable
    {
        yield 'no company' => [''];
        yield 'query injection in the date' => ['company_id=3&start_date=' . rawurlencode("2026-01-01' OR 1=1")];
        yield 'unknown segment' => ['company_id=3&segment=user'];
    }

    private function github(bool $superAdmin): GithubApiCatalog
    {
        return new GithubApiCatalog(new McpGithubTools($this->roles($superAdmin), null, function (string $method, string $path, array $payload = []): array {
            $this->sent[] = [$method, $path, $payload];

            return ['status' => 200, 'body' => ['total_count' => 0, 'items' => []]];
        }));
    }

    private function paperclip(bool $superAdmin): PaperclipApiCatalog
    {
        return new PaperclipApiCatalog(new McpPaperclipTools($this->roles($superAdmin), function (string $method, string $path, ?array $payload): array {
            $this->sent[] = [$method, $path, $payload];

            return ['status' => 200, 'body' => []];
        }));
    }

    private function trello(): TrelloApiCatalog
    {
        $config = $this->createStub(Config::class);
        $config->method('getConfigValue')->willReturn('{"TOKEN":"t"}');
        $configs = $this->createStub(ConfigService::class);
        $configs->method('getConfig')->willReturn(['TOKEN' => 't', 'MEMBER' => 'm']);
        $configs->method('discoveryConfig')->willReturn($config);
        $entities = $this->createStub(EntityManagerInterface::class);
        $entities->method('find')->willReturnCallback(fn (string $class, int $id): People => $this->people($id));
        $client = new McpTrelloClient($configs, $entities, function (string $method, string $url, array $options): array {
            $this->sent[] = [$method, $url, $options];

            return ['status' => 200, 'body' => []];
        });

        // canAccessCompany() says yes to everything, as it does for the commercial chain.
        return new TrelloApiCatalog(new McpTrelloTools($client, $this->roles(false), $entities), $this->roles(false));
    }

    private function marketing(): MarketingController
    {
        $configs = $this->createStub(ConfigService::class);
        $service = static fn (string $class): object => (new \ReflectionClass($class))->newInstanceWithoutConstructor();

        return new MarketingController(
            $this->roles(false),
            new GoogleMarketingApiCatalog(),
            new GoogleMarketingOAuthService(
                $this->createStub(HttpClientInterface::class),
                $service(GoogleMarketingOAuthState::class),
                new GoogleMarketingTokenStore($configs),
                $this->createStub(LoggerService::class)
            ),
            $service(GoogleAnalyticsService::class),
            $service(GoogleAdsReaderService::class),
            $service(GoogleAdsWriterService::class),
            $service(AdSenseService::class),
            $service(GoogleSearchConsoleService::class),
        );
    }

    private function roles(bool $superAdmin): PeopleRoleService
    {
        $roles = $this->createStub(PeopleRoleService::class);
        $roles->method('getCurrentPeople')->willReturn($this->people(1));
        $roles->method('isSuperAdmin')->willReturn($superAdmin);
        $roles->method('canAccessCompany')->willReturn(true);
        $roles->method('getAccessibleCompaniesForPeople')->willReturn([$this->people(self::OWN_COMPANY)]);

        return $roles;
    }

    private function people(int $id): People
    {
        $people = $this->createStub(People::class);
        $people->method('getId')->willReturn($id);

        return $people;
    }

    private static function get(string $query, array $path = []): Request
    {
        $request = Request::create('/?' . $query);
        $request->attributes->add($path);

        return $request;
    }

    private static function send(string $body, array $path = []): Request
    {
        $request = Request::create('/', 'POST', content: $body);
        $request->attributes->add($path);

        return $request;
    }
}
