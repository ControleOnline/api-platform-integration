<?php

declare(strict_types=1);

namespace ControleOnline\Tests\Controller\Google;

use ControleOnline\Controller\Google\MarketingCampaignController;
use ControleOnline\Controller\Google\MarketingOAuthController;
use ControleOnline\Controller\Google\MarketingReportController;
use ControleOnline\Entity\People;
use ControleOnline\Service\Google\GoogleMarketingCompanyService;
use ControleOnline\Service\Google\GoogleMarketingScopes;
use ControleOnline\Service\PeopleService;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use Doctrine\ORM\Query;
use Doctrine\ORM\QueryBuilder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/** Every marketing endpoint that receives a company only reaches Google for the user's own companies. */
final class MarketingCompanyIsolationTest extends TestCase
{
    private const OWN = 3;
    private const OTHER = 9;
    private const CONTROLLERS = [MarketingCampaignController::class, MarketingReportController::class, MarketingOAuthController::class];

    private int $googleCalls = 0;
    private array $env = [];

    protected function setUp(): void
    {
        $this->env = $_ENV;
        foreach (['OAUTH_GOOGLE_CLIENT_ID', 'OAUTH_GOOGLE_CLIENT_SECRET'] as $name) {
            $_ENV[$name] = 'test';
        }
    }

    protected function tearDown(): void
    {
        $_ENV = $this->env;
    }

    #[DataProvider('endpoints')]
    public function testAnotherCompanyNeverReachesGoogle(string $controller, string $action): void
    {
        foreach ([self::OTHER, '/people/' . self::OTHER, (string) self::OTHER] as $reference) {
            $response = $this->call($controller, $action, $reference, [self::OWN]);

            self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
            self::assertSame(['error' => 'provider_not_found'], json_decode((string) $response->getContent(), true));
        }
        self::assertSame(0, $this->googleCalls);
    }

    #[DataProvider('endpoints')]
    public function testUserWithoutCompaniesReachesNothing(string $controller, string $action): void
    {
        self::assertSame(Response::HTTP_BAD_REQUEST, $this->call($controller, $action, self::OWN, [])->getStatusCode());
        self::assertSame(0, $this->googleCalls);
    }

    #[DataProvider('endpoints')]
    public function testOwnCompanyKeepsWorking(string $controller, string $action): void
    {
        try {
            $answer = (string) $this->call($controller, $action, '/people/' . self::OWN, [self::OWN])->getContent();
        } catch (\RuntimeException $exception) {
            // Past the company check: the fake company just has no Ads account configured.
            $answer = $exception->getMessage();
            self::assertStringContainsString('GOOGLE_ADS_CUSTOMER', $answer);
        }

        self::assertStringNotContainsString('provider_not_found', $answer);
    }

    /** New routes in these controllers are covered automatically. */
    public static function endpoints(): iterable
    {
        foreach (self::CONTROLLERS as $controller) {
            foreach ((new \ReflectionClass($controller))->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
                // The Google callback has no user: its company comes from the signed state.
                if ($method->getAttributes(Route::class) !== [] && $method->getName() !== 'callback') {
                    yield $method->getName() => [$controller, $method->getName()];
                }
            }
        }
    }

    private function call(string $controller, string $action, mixed $company, array $own): Response
    {
        $input = ['people' => $company, 'provider_id' => $company, 'scope_set' => GoogleMarketingScopes::SET_ADS, 'conversions' => []];
        $request = new Request($input, content: json_encode($input, JSON_THROW_ON_ERROR));
        $arguments = array_map(
            static fn (\ReflectionParameter $parameter): mixed => $parameter->getName() === 'id' ? '123' : $request,
            (new \ReflectionMethod($controller, $action))->getParameters()
        );

        return $this->controller($controller, $own)->{$action}(...$arguments);
    }

    private function controller(string $class, array $own): object
    {
        $arguments = [];
        foreach ((new \ReflectionMethod($class, '__construct'))->getParameters() as $parameter) {
            $type = $parameter->getType()->getName();
            $arguments[] = match ($type) {
                GoogleMarketingCompanyService::class => $this->companies($own),
                EntityManagerInterface::class => $this->createStub(EntityManagerInterface::class),
                default => $this->google($type),
            };
        }

        return new $class(...$arguments);
    }

    /** Real Google services over fake edges: reading a company credential or calling Google counts as reaching it. */
    private function google(string $class): object
    {
        $reflection = new \ReflectionClass($class);
        if ($reflection->isFinal()) {
            return new $class(...array_map(
                fn (\ReflectionParameter $parameter): mixed => $parameter->isDefaultValueAvailable() ? $parameter->getDefaultValue() : $this->google($parameter->getType()->getName()),
                $reflection->getConstructor()?->getParameters() ?? []
            ));
        }

        $edge = $this->createStub($class);
        foreach ($reflection->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
            if (!$method->isConstructor() && !$method->isStatic() && !$method->isFinal() && in_array((string) $method->getReturnType(), ['', 'mixed', '?array', 'array'], true)) {
                $edge->method($method->getName())->willReturnCallback(function () use ($method): ?array {
                    $this->googleCalls++;

                    return (string) $method->getReturnType() === 'array' ? [] : null;
                });
            }
        }

        return $edge;
    }

    /** Answers the query the way the database would: only with the conditions the service really applied. */
    private function companies(array $own): GoogleMarketingCompanyService
    {
        $where = [];
        $parameters = [];
        $builder = $this->createStub(QueryBuilder::class);
        $builder->method('andWhere')->willReturnCallback(static function (string $condition) use (&$where, $builder): QueryBuilder {
            $where[] = $condition;

            return $builder;
        });
        $builder->method('setParameter')->willReturnCallback(static function (string $name, mixed $value) use (&$parameters, $builder): QueryBuilder {
            $parameters[$name] = $value;

            return $builder;
        });
        $builder->method('getQuery')->willReturnCallback(function () use (&$where, &$parameters): Query {
            $id = $parameters['company'];
            $visible = !in_array('1 = 0', $where, true)
                && (!in_array('company.id IN(:companies)', $where, true) || in_array($id, $parameters['companies'], true));
            $query = $this->createStub(Query::class);
            $query->method('getOneOrNullResult')->willReturn($visible ? $this->person($id) : null);

            return $query;
        });

        $repository = $this->createStub(EntityRepository::class);
        $repository->method('createQueryBuilder')->willReturn($builder);
        $manager = $this->createStub(EntityManagerInterface::class);
        $manager->method('getRepository')->willReturn($repository);
        $people = $this->createStub(PeopleService::class);
        $people->method('getMyCompanies')->willReturn(array_map($this->person(...), $own));

        return new GoogleMarketingCompanyService($manager, $people);
    }

    private function person(int $id): People
    {
        $person = $this->createStub(People::class);
        $person->method('getId')->willReturn($id);

        return $person;
    }
}
