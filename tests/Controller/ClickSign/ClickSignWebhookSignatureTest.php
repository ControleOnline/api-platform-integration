<?php

declare(strict_types=1);

namespace ControleOnline\Integration\Tests\Controller\ClickSign;

use ControleOnline\Controller\ClickSign\ClickSignController;
use ControleOnline\Entity\Integration;
use ControleOnline\Service\IntegrationService;
use ControleOnline\Service\RequestPayloadService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\Request;

/**
 * Real Clicksign handler (api-platform-integration#494): public route, Content-Hmac checked against
 * WEBHOOK_SECRET_CLICKSIGN. Only a signed delivery reaches the integration queue; never a 2xx without proof of origin.
 */
final class ClickSignWebhookSignatureTest extends TestCase
{
    private const SECRET = 'test-only-secret';
    private const BODY = '{"event":{"name":"sign"},"document":{"key":"doc-1"}}';

    protected function tearDown(): void
    {
        unset($_ENV[ClickSignController::SECRET_ENV]);
    }

    public function testSignedDeliveryIsQueued(): void
    {
        self::assertSame(202, $this->send(self::sign(self::BODY, self::SECRET), self::SECRET, true));
    }

    public function testUppercaseSignatureIsQueued(): void
    {
        self::assertSame(202, $this->send(strtoupper(self::sign(self::BODY, self::SECRET)), self::SECRET, true));
    }

    public function testAnyOfTheConfiguredAccountsIsQueued(): void
    {
        self::assertSame(202, $this->send(self::sign(self::BODY, self::SECRET), 'other-account, ' . self::SECRET, true));
    }

    #[DataProvider('refused')]
    public function testUnprovenOriginIsRefusedAndNothingIsQueued(?string $signature): void
    {
        self::assertSame(401, $this->send($signature, self::SECRET, false));
    }

    public static function refused(): iterable
    {
        yield 'missing' => [null];
        yield 'empty' => [''];
        yield 'other secret' => [self::sign(self::BODY, 'other')];
        yield 'other body' => [self::sign(self::BODY . ' ', self::SECRET)];
        yield 'no scheme' => [hash_hmac('sha256', self::BODY, self::SECRET)];
    }

    #[DataProvider('withoutSecret')]
    public function testWithoutSecretNothingIsAccepted(string $secret): void
    {
        self::assertSame(503, $this->send(self::sign(self::BODY, ''), $secret, false));
    }

    public static function withoutSecret(): iterable
    {
        yield 'empty' => [''];
        yield 'blank list' => [' , '];
    }

    public function testRouteNeedsNoUserRole(): void
    {
        $method = new \ReflectionMethod(ClickSignController::class, 'handleClickSignWebhook');
        $security = array_filter(
            $method->getAttributes(),
            static fn (\ReflectionAttribute $a): bool => str_ends_with($a->getName(), '\\Security') || str_ends_with($a->getName(), '\\IsGranted'),
        );
        self::assertSame([], $security, 'Clicksign sends no user token: the signature is the authentication');
    }

    private static function sign(string $body, string $secret): string
    {
        return 'sha256=' . hash_hmac('sha256', $body, $secret);
    }

    private function send(?string $signature, string $secret, bool $queued): int
    {
        $_ENV[ClickSignController::SECRET_ENV] = $secret;
        $integrations = $this->createMock(IntegrationService::class);
        $integrations->expects($queued ? self::once() : self::never())
            ->method('addIntegration')
            ->with(self::BODY, 'ClickSign')
            ->willReturn($this->createStub(Integration::class));
        $request = Request::create('/webhook/clicksign?company=7', 'POST', [], [], [], [], self::BODY);
        if ($signature !== null) {
            $request->headers->set(ClickSignController::SIGNATURE_HEADER, $signature);
        }

        // The logger factory belongs to another package; the handler only needs a PSR logger.
        $class = new \ReflectionClass(ClickSignController::class);
        $controller = $class->newInstanceWithoutConstructor();
        $class->getProperty('requestPayloadService')->setValue($controller, new RequestPayloadService());
        $class->getProperty('logger')->setValue(null, new NullLogger());

        return $controller->handleClickSignWebhook($request, $integrations)->getStatusCode();
    }
}
