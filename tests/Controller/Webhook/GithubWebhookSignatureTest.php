<?php

declare(strict_types=1);

namespace ControleOnline\Integration\Tests\Controller\Webhook;

use ControleOnline\Controller\Webhook\CaptureController;
use ControleOnline\Entity\Integration;
use ControleOnline\Service\WebhookCaptureService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

final class GithubWebhookSignatureTest extends TestCase
{
    private const SECRET = 'test-only-secret';
    private const BODY = '{"action":"completed","repository":{"full_name":"acme/app"}}';

    protected function tearDown(): void
    {
        unset($_ENV['WEBHOOK_SECRET_GITHUB']);
    }

    public function testSignedDeliveryIsCaptured(): void
    {
        self::assertSame(200, $this->send(self::sign(self::BODY), self::SECRET, true));
    }

    #[DataProvider('refused')]
    public function testUnprovenOriginIsRefusedAndNothingIsStored(?string $signature): void
    {
        self::assertSame(401, $this->send($signature, self::SECRET, false));
    }

    public static function refused(): iterable
    {
        yield 'missing' => [null];
        yield 'empty' => [''];
        yield 'other secret' => ['sha256=' . hash_hmac('sha256', self::BODY, 'other')];
        yield 'other body' => [self::sign(self::BODY . ' ')];
        yield 'no scheme' => [hash_hmac('sha256', self::BODY, self::SECRET)];
    }

    public function testWithoutSecretNothingIsAccepted(): void
    {
        self::assertSame(503, $this->send('sha256=' . hash_hmac('sha256', self::BODY, ''), '', false));
    }

    private static function sign(string $body): string
    {
        return 'sha256=' . hash_hmac('sha256', $body, self::SECRET);
    }

    private function send(?string $signature, string $secret, bool $captured): int
    {
        $_ENV['WEBHOOK_SECRET_GITHUB'] = $secret;
        $service = $this->createMock(WebhookCaptureService::class);
        $service->expects($captured ? self::once() : self::never())->method('capture')->willReturn($this->createStub(Integration::class));
        $request = Request::create('/webhook/github', 'POST', [], [], [], [], self::BODY);
        if ($signature !== null) {
            $request->headers->set('X-Hub-Signature-256', $signature);
        }

        // The database switch belongs to another package and this route does not use it.
        $class = new \ReflectionClass(CaptureController::class);
        $controller = $class->newInstanceWithoutConstructor();
        $class->getProperty('webhookCaptureService')->setValue($controller, $service);

        return $controller->github($request)->getStatusCode();
    }
}
