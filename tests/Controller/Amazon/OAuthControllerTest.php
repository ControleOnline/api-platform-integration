<?php

declare(strict_types=1);

namespace ControleOnline\Integration\Tests\Controller\Amazon;

use ControleOnline\Controller\Amazon\OAuthController;
use ControleOnline\Entity\People;
use ControleOnline\Service\AmazonSpService;
use ControleOnline\Service\DatabaseSwitchService;
use ControleOnline\Service\DomainService;
use ControleOnline\Service\PeopleService;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\User\UserInterface;

// Framework-less CI: load stand-ins only when controleonline/common is not installed.
if (!class_exists(People::class)) {
    require_once __DIR__ . '/../../Support/PeopleStub.php';
}
require_once __DIR__ . '/../../Support/ControllerServiceStubs.php';

/** The OAuth state must carry the authenticated tenant, never a client-chosen app_domain. */
final class OAuthControllerTest extends TestCase
{
    public function testDivergentPayloadAppDomainIsRejectedAndNeverReachesTheState(): void
    {
        $amazon = $this->createMock(AmazonSpService::class);
        $amazon->expects(self::never())->method('buildAuthorizationPage');

        $response = $this->controller($amazon, 'tenant-a.example.com')
            ->getAuthorizationPage($this->request(['app_domain' => 'tenant-b.example.com'], 'tenant-a.example.com'));

        self::assertSame(400, $response->getStatusCode());
        self::assertSame(['error' => 'app_domain_mismatch'], json_decode((string) $response->getContent(), true));
    }

    public function testDivergentPayloadAppDomainUrlIsRejected(): void
    {
        $amazon = $this->createMock(AmazonSpService::class);
        $amazon->expects(self::never())->method('buildAuthorizationPage');

        $response = $this->controller($amazon, 'tenant-a.example.com')
            ->getAuthorizationPage($this->request(['app_domain' => 'https://tenant-b.example.com/x'], 'tenant-a.example.com'));

        self::assertSame(400, $response->getStatusCode());
    }

    public function testStateUsesTheAuthenticatedTenantDomainWhenPayloadOmitsIt(): void
    {
        $amazon = $this->createMock(AmazonSpService::class);
        $amazon->expects(self::once())
            ->method('buildAuthorizationPage')
            ->with(self::isInstanceOf(People::class), 'https://api.example.com', null, 'tenant-a.example.com')
            ->willReturn(['success' => true, 'authorization_url' => 'https://sellercentral.example/auth']);

        $response = $this->controller($amazon, 'tenant-a.example.com')
            ->getAuthorizationPage($this->request([], 'tenant-a.example.com'));

        self::assertSame(200, $response->getStatusCode());
    }

    public function testMatchingPayloadAppDomainIsAccepted(): void
    {
        $amazon = $this->createMock(AmazonSpService::class);
        $amazon->expects(self::once())
            ->method('buildAuthorizationPage')
            ->with(self::anything(), self::anything(), '/integrations-page', 'tenant-a.example.com')
            ->willReturn(['success' => true]);

        $response = $this->controller($amazon, 'tenant-a.example.com')->getAuthorizationPage(
            $this->request(['app_domain' => ' Tenant-A.example.com ', 'return_url' => '/integrations-page'], 'tenant-a.example.com')
        );

        self::assertSame(200, $response->getStatusCode());
    }

    private function controller(AmazonSpService $amazon, string $tenantDomain): OAuthController
    {
        $people = $this->createStub(People::class);
        $people->method('getId')->willReturn(7);
        $user = new class ($people) implements UserInterface {
            public function __construct(private People $people)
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
        $token = $this->createStub(TokenInterface::class);
        $token->method('getUser')->willReturn($user);
        $tokenStorage = $this->createStub(TokenStorageInterface::class);
        $tokenStorage->method('getToken')->willReturn($token);
        $domainService = $this->createStub(DomainService::class);
        $domainService->method('getDomain')->willReturn($tenantDomain);

        return new OAuthController(
            $this->createStub(EntityManagerInterface::class),
            $tokenStorage,
            $this->createStub(PeopleService::class),
            $amazon,
            $this->createStub(DatabaseSwitchService::class),
            $domainService,
        );
    }

    private function request(array $payload, string $headerDomain): Request
    {
        return Request::create(
            '/integrations/amazon/authorization-page',
            'POST',
            [],
            [],
            [],
            ['HTTPS' => 'on', 'HTTP_HOST' => 'api.example.com', 'HTTP_APP_DOMAIN' => $headerDomain],
            (string) json_encode($payload)
        );
    }
}
