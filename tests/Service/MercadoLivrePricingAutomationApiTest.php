<?php

declare(strict_types=1);

namespace ControleOnline\Integration\Tests\Service;

use ControleOnline\Entity\People;
use ControleOnline\Service\Client\MercadoLivreClient;
use ControleOnline\Service\MercadoLivre\MercadoLivrePricingAutomationApi;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

if (!class_exists(People::class)) {
    require_once __DIR__ . '/../Support/PeopleStub.php';
}

/** Pricing automation read/write for the API and MCP (api-platform-integration#427). Mercado Livre is mocked. */
final class MercadoLivrePricingAutomationApiTest extends TestCase
{
    private MercadoLivreClient&MockObject $client;
    private MercadoLivrePricingAutomationApi $api;
    private People $provider;

    protected function setUp(): void
    {
        $this->client = $this->createMock(MercadoLivreClient::class);
        $this->api = new MercadoLivrePricingAutomationApi($this->client);
        $this->provider = (new \ReflectionClass(People::class))->newInstanceWithoutConstructor();
    }

    /** @param list<array{status: int, body: array}> $responses in call order */
    private function script(array $responses, array &$calls): void
    {
        $this->client->method('sendPricingAutomation')->willReturnCallback(
            function (string $method, string $itemId, string $suffix, ?array $json) use (&$responses, &$calls): array {
                $calls[] = [$method, $suffix, $json];

                return array_shift($responses) ?? ['status' => 500, 'body' => []];
            }
        );
    }

    public function testReadReturnsAutomationAndRules(): void
    {
        $calls = [];
        $this->script([
            ['status' => 200, 'body' => ['item_rule' => ['rule_id' => 'INT'], 'min_price' => 150, 'max_price' => 200, 'status' => 'ACTIVE']],
            ['status' => 200, 'body' => ['rules' => [['rule_id' => 'INT_EXT'], ['rule_id' => 'INT']]]],
        ], $calls);

        $result = $this->api->read($this->provider, 'MLB123');

        self::assertTrue($result['success']);
        self::assertTrue($result['has_automation']);
        self::assertSame(['rule_id' => 'INT', 'min_price' => 150.0, 'max_price' => 200.0, 'status' => 'ACTIVE'], $result['automation']);
        self::assertSame(['INT_EXT', 'INT'], $result['available_rules']);
        self::assertSame('INT', $result['suggested_rule']);
    }

    public function testReadWithoutAutomationIsNotAnError(): void
    {
        $calls = [];
        $this->script([['status' => 404, 'body' => []], ['status' => 200, 'body' => ['rules' => [['rule_id' => 'INT']]]]], $calls);

        $result = $this->api->read($this->provider, 'MLB123');

        self::assertTrue($result['success']);
        self::assertFalse($result['has_automation']);
        self::assertNull($result['automation']);
    }

    public function testInvalidItemIdNeverCallsMercadoLivre(): void
    {
        $this->client->expects(self::never())->method('sendPricingAutomation');

        self::assertSame('invalid_item_id', $this->api->read($this->provider, '../x')['error']);
        self::assertSame('invalid_item_id', $this->api->setRange($this->provider, 'abc', 10.0)['error']);
    }

    public function testInvalidRangeNeverCallsMercadoLivre(): void
    {
        $this->client->expects(self::never())->method('sendPricingAutomation');

        self::assertSame('invalid_min_price', $this->api->setRange($this->provider, 'MLB1', 0.0)['error']);
        self::assertSame('invalid_max_price', $this->api->setRange($this->provider, 'MLB1', 10.0, 10.0)['error']);
    }

    public function testSetCreatesWithPostWhenThereIsNoAutomation(): void
    {
        $calls = [];
        $this->script([
            ['status' => 404, 'body' => []],
            ['status' => 200, 'body' => ['rules' => [['rule_id' => 'INT']]]],
            ['status' => 201, 'body' => []],
            ['status' => 200, 'body' => ['item_rule' => ['rule_id' => 'INT'], 'min_price' => 99.9, 'max_price' => 120]],
        ], $calls);

        $result = $this->api->setRange($this->provider, 'MLB1', 99.9, 120.0);

        self::assertTrue($result['success']);
        self::assertTrue($result['changed']);
        self::assertSame('POST', $result['method']);
        self::assertNull($result['before']);
        self::assertSame(99.9, $result['after']['min_price']);
        self::assertSame(['POST', '/automation', ['rule_id' => 'INT', 'min_price' => 99.9, 'max_price' => 120.0]], $calls[2]);
    }

    public function testSetUpdatesWithPutKeepingRuleAndMaximum(): void
    {
        $calls = [];
        $this->script([
            ['status' => 200, 'body' => ['item_rule' => ['rule_id' => 'INT_EXT'], 'min_price' => 100, 'max_price' => 200]],
            ['status' => 200, 'body' => []],
            ['status' => 200, 'body' => ['item_rule' => ['rule_id' => 'INT_EXT'], 'min_price' => 110, 'max_price' => 200]],
        ], $calls);

        $result = $this->api->setRange($this->provider, 'MLB1', 110.0);

        self::assertSame('PUT', $result['method']);
        self::assertSame(100.0, $result['before']['min_price']);
        self::assertSame(110.0, $result['after']['min_price']);
        self::assertSame(['PUT', '/automation', ['rule_id' => 'INT_EXT', 'min_price' => 110.0, 'max_price' => 200.0]], $calls[1]);
    }

    public function testSetWithSameRangeSendsNothing(): void
    {
        $calls = [];
        $this->script([['status' => 200, 'body' => ['item_rule' => ['rule_id' => 'INT'], 'min_price' => 100, 'max_price' => 200]]], $calls);

        $result = $this->api->setRange($this->provider, 'MLB1', 100.0, 200.0);

        self::assertTrue($result['success']);
        self::assertFalse($result['changed']);
        self::assertCount(1, $calls);
    }

    public function testMercadoLivreErrorIsSanitizedAndReportsBefore(): void
    {
        $calls = [];
        $this->script([
            ['status' => 200, 'body' => ['item_rule' => ['rule_id' => 'INT'], 'min_price' => 100, 'max_price' => 200]],
            ['status' => 400, 'body' => ['message' => 'min_price invalid', 'error' => 'bad_request', 'access_token' => 'SECRET']],
        ], $calls);

        $result = $this->api->setRange($this->provider, 'MLB1', 90.0, 200.0);

        self::assertFalse($result['success']);
        self::assertSame(400, $result['http_status']);
        self::assertSame(100.0, $result['before']['min_price']);
        self::assertStringNotContainsString('SECRET', json_encode($result));
    }

    public function testNoRuleAvailableRefusesToWrite(): void
    {
        $calls = [];
        $this->script([['status' => 404, 'body' => []], ['status' => 200, 'body' => ['rules' => []]]], $calls);

        self::assertSame('no_rule_available', $this->api->setRange($this->provider, 'MLB1', 50.0)['error']);
        self::assertCount(2, $calls);
    }

    public function testRemoveDeletesExistingAutomationAndReportsBeforeAfter(): void
    {
        $calls = [];
        $this->script([
            ['status' => 200, 'body' => ['item_rule' => ['rule_id' => 'INT'], 'min_price' => 100, 'max_price' => 200, 'status' => 'ACTIVE']],
            ['status' => 200, 'body' => []],
            ['status' => 404, 'body' => []],
        ], $calls);

        $result = $this->api->remove($this->provider, 'MLB1');

        self::assertTrue($result['success']);
        self::assertTrue($result['changed']);
        self::assertSame('DELETE', $result['method']);
        self::assertSame(100.0, $result['before']['min_price']);
        self::assertNull($result['after']);
        self::assertSame(['DELETE', '/automation', null], $calls[1]);
    }

    public function testRemoveWithoutAutomationSendsNothing(): void
    {
        $calls = [];
        $this->script([['status' => 404, 'body' => []]], $calls);

        $result = $this->api->remove($this->provider, 'MLB1');

        self::assertTrue($result['success']);
        self::assertFalse($result['changed']);
        self::assertCount(1, $calls);
    }

    public function testRemoveInvalidItemIdNeverCallsMercadoLivre(): void
    {
        $this->client->expects(self::never())->method('sendPricingAutomation');

        self::assertSame('invalid_item_id', $this->api->remove($this->provider, 'MLB1/../x')['error']);
    }

    public function testRemoveErrorIsSanitizedAndReportsBefore(): void
    {
        $calls = [];
        $this->script([
            ['status' => 200, 'body' => ['item_rule' => ['rule_id' => 'INT'], 'min_price' => 100, 'max_price' => 200]],
            ['status' => 403, 'body' => ['message' => 'forbidden', 'error' => 'forbidden', 'access_token' => 'SECRET']],
        ], $calls);

        $result = $this->api->remove($this->provider, 'MLB1');

        self::assertFalse($result['success']);
        self::assertSame(403, $result['http_status']);
        self::assertSame(100.0, $result['before']['min_price']);
        self::assertStringNotContainsString('SECRET', json_encode($result));
    }
}
