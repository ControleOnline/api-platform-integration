<?php

namespace ControleOnline\Integration\Tests\Service;

use ControleOnline\Service\Client\MercadoLivreClient;
use PHPUnit\Framework\TestCase;
use Symfony\Contracts\HttpClient\ChunkInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Symfony\Contracts\HttpClient\ResponseStreamInterface;

class MercadoLivreClientTest extends TestCase
{
    public function testRefreshAccessTokenUsesRefreshGrant(): void
    {
        $httpClient = new MercadoLivreRecordingHttpClient(function (string $method, string $url, array $options) {
            self::assertSame('POST', $method);
            self::assertSame('https://api.mercadolibre.com/oauth/token', $url);
            self::assertSame('application/x-www-form-urlencoded', $options['headers']['Content-Type'] ?? null);
            self::assertSame(
                'grant_type=refresh_token&client_id=client-id&client_secret=client-secret&refresh_token=refresh-token',
                $options['body']
            );

            return MercadoLivreRecordedResponse::json([
                'access_token' => 'next-access-token',
                'refresh_token' => 'next-refresh-token',
                'user_id' => 123,
                'expires_in' => 21600,
            ]);
        });

        $client = new MercadoLivreClient($httpClient, $this->createStub(\ControleOnline\Service\ConfigService::class));

        self::assertSame([
            'access_token' => 'next-access-token',
            'refresh_token' => 'next-refresh-token',
            'user_id' => 123,
            'expires_in' => 21600,
        ], $client->refreshAccessToken('client-id', 'client-secret', 'refresh-token'));
    }

    public function testExpiredAccessTokenIsRefreshedAndRequestReplayedOnce(): void
    {
        $token = 'expired-token';
        $authorizations = [];
        $httpClient = new MercadoLivreRecordingHttpClient(function (string $method, string $url, array $options) use (&$authorizations) {
            $authorizations[] = $options['headers']['Authorization'] ?? null;

            return count($authorizations) === 1
                ? MercadoLivreRecordedResponse::json(['message' => 'invalid access token'], 401)
                : MercadoLivreRecordedResponse::json(['results' => [], 'paging' => ['total' => 0]]);
        });

        $configService = $this->createStub(\ControleOnline\Service\ConfigService::class);
        $configService->method('getConfig')->willReturnCallback(static function () use (&$token) {
            return $token;
        });

        $client = new MercadoLivreClient($httpClient, $configService);
        $refreshes = 0;
        $client->setTokenRefresher(static function () use (&$token, &$refreshes): bool {
            $refreshes++;
            $token = 'fresh-token';

            return true;
        });

        $result = $client->searchOrders('123', [], new \ControleOnline\Entity\People());

        self::assertSame(['results' => [], 'paging' => ['total' => 0]], $result);
        self::assertSame(1, $refreshes);
        self::assertSame(['Bearer expired-token', 'Bearer fresh-token'], $authorizations);
    }

    public function testListingWriteEndpoints(): void
    {
        $calls = [];
        $httpClient = new MercadoLivreRecordingHttpClient(function (string $method, string $url, array $options) use (&$calls) {
            $calls[] = [$method, $url, $options['json'] ?? null, $options['query'] ?? null];

            return match (true) {
                str_ends_with($url, '/items/validate') => new MercadoLivreRecordedResponse('', 204),
                $method === 'POST' && str_ends_with($url, '/items') => MercadoLivreRecordedResponse::json(['id' => 'MLB1', 'status' => 'active'], 201),
                str_contains($url, '/description?api_version=2') => MercadoLivreRecordedResponse::json(['message' => 'not found'], 404),
                str_ends_with($url, '/description') => MercadoLivreRecordedResponse::json(['plain_text' => 'x'], 201),
                str_ends_with($url, '/attributes') => MercadoLivreRecordedResponse::json([['id' => 'BRAND']]),
                str_contains($url, '/items/search') => MercadoLivreRecordedResponse::json(['results' => ($options['query']['sku'] ?? null) === 'S1' ? ['MLB9'] : []]),
                default => MercadoLivreRecordedResponse::json(['id' => 'MLB1', 'price' => 10]),
            };
        });
        $client = new MercadoLivreClient($httpClient, $this->createStub(\ControleOnline\Service\ConfigService::class));

        self::assertSame(204, $client->validateItem(['title' => 't'])['status']);
        self::assertSame(['status' => 201, 'body' => ['id' => 'MLB1', 'status' => 'active']], $client->createItem(['title' => 't']));
        self::assertSame(200, $client->updateItem('MLB1', ['price' => 10])['status']);
        self::assertSame(201, $client->updateItemDescription('MLB1', 'x')['status']);
        self::assertSame([['id' => 'BRAND']], $client->getCategoryAttributes('MLB1234'));
        self::assertSame(['MLB9'], $client->findSellerItemIdsBySku('123', 'S1'));

        self::assertSame(['POST', 'https://api.mercadolibre.com/items/validate', ['title' => 't'], null], $calls[0]);
        self::assertSame(['POST', 'https://api.mercadolibre.com/items', ['title' => 't'], null], $calls[1]);
        self::assertSame(['PUT', 'https://api.mercadolibre.com/items/MLB1', ['price' => 10], null], $calls[2]);
        self::assertSame(['PUT', 'https://api.mercadolibre.com/items/MLB1/description?api_version=2', ['plain_text' => 'x'], null], $calls[3]);
        self::assertSame(['POST', 'https://api.mercadolibre.com/items/MLB1/description', ['plain_text' => 'x'], null], $calls[4]);
        self::assertSame(['GET', 'https://api.mercadolibre.com/categories/MLB1234/attributes', null, null], $calls[5]);
        self::assertSame(['seller_sku' => 'S1'], $calls[6][3]);
        self::assertSame(['sku' => 'S1'], $calls[7][3]);
    }

    public function testUpdateItemStatusAcceptsClosed(): void
    {
        $bodies = [];
        $httpClient = new MercadoLivreRecordingHttpClient(function (string $method, string $url, array $options) use (&$bodies) {
            $bodies[] = $options['json'];

            return MercadoLivreRecordedResponse::json(['id' => 'MLB1', 'status' => $options['json']['status']]);
        });
        $client = new MercadoLivreClient($httpClient, $this->createStub(\ControleOnline\Service\ConfigService::class));

        self::assertSame('closed', $client->updateItemStatus('MLB1', 'closed')['status']);
        self::assertNull($client->updateItemStatus('MLB1', 'deleted'));
        self::assertSame([['status' => 'closed']], $bodies);
    }
}

final class MercadoLivreRecordingHttpClient implements HttpClientInterface
{
    /**
     * @param callable(string, string, array):ResponseInterface $responseFactory
     */
    public function __construct(private readonly \Closure $responseFactory)
    {
    }

    public function request(string $method, string $url, array $options = []): ResponseInterface
    {
        $response = ($this->responseFactory)($method, $url, $options);
        if (!$response instanceof ResponseInterface) {
            throw new \RuntimeException('The response factory must return a ResponseInterface instance.');
        }

        return $response;
    }

    public function stream(ResponseInterface|iterable $responses, ?float $timeout = null): ResponseStreamInterface
    {
        return new MercadoLivreEmptyResponseStream();
    }

    public function withOptions(array $options): static
    {
        return $this;
    }
}

final class MercadoLivreRecordedResponse implements ResponseInterface
{
    public function __construct(
        private readonly string $content,
        private readonly int $statusCode = 200,
        private readonly array $headers = ['content-type' => ['application/json']],
    ) {
    }

    public static function json(array $payload, int $statusCode = 200): self
    {
        return new self(json_encode($payload, JSON_THROW_ON_ERROR), $statusCode);
    }

    public function getStatusCode(): int
    {
        return $this->statusCode;
    }

    public function getHeaders(bool $throw = true): array
    {
        return $this->headers;
    }

    public function getContent(bool $throw = true): string
    {
        return $this->content;
    }

    public function toArray(bool $throw = true): array
    {
        $decoded = json_decode($this->content, true);

        return is_array($decoded) ? $decoded : [];
    }

    public function cancel(): void
    {
    }

    public function getInfo(string $type = null): mixed
    {
        return $type === 'http_code' ? $this->statusCode : null;
    }
}

final class MercadoLivreEmptyResponseStream implements ResponseStreamInterface
{
    public function key(): ResponseInterface
    {
        return MercadoLivreRecordedResponse::json([]);
    }

    public function current(): ChunkInterface
    {
        return new MercadoLivreEmptyChunk();
    }

    public function next(): void
    {
    }

    public function valid(): bool
    {
        return false;
    }

    public function rewind(): void
    {
    }
}

final class MercadoLivreEmptyChunk implements ChunkInterface
{
    public function isTimeout(): bool
    {
        return false;
    }

    public function isFirst(): bool
    {
        return false;
    }

    public function isLast(): bool
    {
        return true;
    }

    public function getInformationalStatus(): ?array
    {
        return null;
    }

    public function getContent(): string
    {
        return '';
    }

    public function getOffset(): int
    {
        return 0;
    }

    public function getError(): ?string
    {
        return null;
    }

    public function testUpdateItemAvailableQuantitySendsPutWithJsonBody(): void
    {
        $httpClient = new MercadoLivreRecordingHttpClient(function (string $method, string $url, array $options) {
            self::assertSame('PUT', $method);
            self::assertSame('https://api.mercadolibre.com/items/MLB1', $url);
            self::assertSame(['available_quantity' => 7], $options['json'] ?? null);

            return MercadoLivreRecordedResponse::json([
                'id' => 'MLB1',
                'available_quantity' => 7,
                'status' => 'active',
            ]);
        });

        $client = new MercadoLivreClient($httpClient, $this->createStub(\ControleOnline\Service\ConfigService::class));
        $result = $client->updateItemAvailableQuantity('MLB1', 7, null);
        self::assertSame(7, $result['available_quantity'] ?? null);
    }

}
