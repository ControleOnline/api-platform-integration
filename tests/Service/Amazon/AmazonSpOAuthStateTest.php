<?php

declare(strict_types=1);

namespace ControleOnline\Integration\Tests\Service\Amazon;

use ControleOnline\Service\Amazon\AmazonSpOAuthState;
use PHPUnit\Framework\TestCase;

final class AmazonSpOAuthStateTest extends TestCase
{
    private mixed $previousSecret;

    protected function setUp(): void
    {
        $this->previousSecret = $_ENV['OAUTH_AMAZON_STATE_SECRET'] ?? null;
        $_ENV['OAUTH_AMAZON_STATE_SECRET'] = 'test-secret';
    }

    protected function tearDown(): void
    {
        if ($this->previousSecret === null) {
            unset($_ENV['OAUTH_AMAZON_STATE_SECRET']);
        } else {
            $_ENV['OAUTH_AMAZON_STATE_SECRET'] = $this->previousSecret;
        }
    }

    public function testRoundTrip(): void
    {
        $state = new AmazonSpOAuthState();
        $payload = $state->decode($state->encode(['provider_id' => 7, 'app_domain' => 'admin.controleonline.com']));

        self::assertSame(7, $payload['provider_id']);
        self::assertSame('admin.controleonline.com', $payload['app_domain']);
    }

    public function testForgedCompanyIsRejected(): void
    {
        $state = new AmazonSpOAuthState();
        [, $signature] = explode('.', $state->encode(['provider_id' => 7]));
        $forgedBody = rtrim(strtr(base64_encode((string) json_encode(['provider_id' => 8, 'issued_at' => time()])), '+/', '-_'), '=');

        self::assertNull($state->decode($forgedBody . '.' . $signature));
        self::assertNull($state->decode('garbage'));
    }

    public function testExpiredStateIsRejected(): void
    {
        $state = new AmazonSpOAuthState();

        self::assertNull($state->decode($state->encode(['provider_id' => 7, 'issued_at' => time() - AmazonSpOAuthState::TTL_SECONDS - 1])));
    }
}
