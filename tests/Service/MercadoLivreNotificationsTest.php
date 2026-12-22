<?php

declare(strict_types=1);

namespace ControleOnline\Integration\Tests\Service;

use ControleOnline\Entity\People;
use ControleOnline\Service\Client\MercadoLivreClient;
use ControleOnline\Service\MercadoLivre\MercadoLivreClaimsApi;
use ControleOnline\Service\MercadoLivre\MercadoLivreFullApi;
use ControleOnline\Service\MercadoLivre\MercadoLivreMessagingApi;
use ControleOnline\Service\MercadoLivre\MercadoLivreNotificationReactor;
use ControleOnline\Service\MercadoLivre\MercadoLivreNotifications as N;
use ControleOnline\Service\MercadoLivre\MercadoLivreNotificationsApi;
use ControleOnline\Service\MercadoLivre\MercadoLivreNotificationStore;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

if (!class_exists(People::class)) {
    require_once __DIR__ . '/../Support/PeopleStub.php';
}

/** Notifications (webhooks): topics, idempotency key, reactions with the services of the epic and the feed/retry/missed_feeds API (api-platform-integration#436). Mercado Livre is mocked. */
final class MercadoLivreNotificationsTest extends TestCase
{
    private const SELLER = '419059118';

    private People $provider;

    protected function setUp(): void
    {
        $this->provider = (new \ReflectionClass(People::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(People::class, 'id'))->setValue($this->provider, 7);
    }

    // ------------------------------------------------------------------ topics and parsing

    public function testEveryTopicOfTheOfficialDocIsKnown(): void
    {
        foreach (['orders_v2', 'orders_feedback', 'messages', 'price_suggestion', 'items', 'user_products', 'user_products_families', 'questions', 'items_prices', 'stock-locations',
            'catalog_item_competition_status', 'catalog_suggestions', 'shipments', 'fbm_stock_operations', 'flex-handshakes', 'public_offers', 'public_candidates', 'vis_leads',
            'post_purchase', 'payments', 'invoices', 'leads-credits', 'quotations'] as $topic) {
            self::assertNotNull(N::definition($topic), $topic);
        }
        self::assertSame('stock-locations', N::canonicalTopic('stock-location'));
        self::assertSame('post_purchase', N::canonicalTopic('claims_actions'));
        self::assertSame('orders_v2', N::canonicalTopic(' ORDERS_V2 '));
        self::assertSame(N::ARCHIVE, N::handling('vis_leads'));
        self::assertSame(N::ARCHIVE, N::handling('something_new'), 'unknown topics are archived, never an error');
    }

    public function testParseReadsAllShapesOfNotification(): void
    {
        $n = N::parse(['_id' => 'abc-1', 'resource' => '/orders/2195160686', 'user_id' => 468424240, 'topic' => 'orders_v2', 'application_id' => 55, 'attempts' => 3, 'sent' => '2026-12-22T10:00:01.000Z', 'received' => '2026-12-22T10:00:00.100Z']);
        self::assertSame('orders_v2', $n['topic']);
        self::assertSame('468424240', $n['user_id']);
        self::assertSame(3, $n['attempts']);
        self::assertSame('abc-1', $n['notification_id']);
        self::assertSame('mercadolivre:abc-1', $n['key']);

        $claim = N::parse(['id' => 'u-1', 'resource' => '/post-purchase/v1/claims/5108684499', 'user_id' => 1, 'topic' => 'post_purchase', 'actions' => ['claims_actions', 'claims']]);
        self::assertSame(['claims', 'claims_actions'], $claim['actions']);

        $old = N::parse(['resource' => '/claims/9', 'user_id' => 1, 'topic' => 'claims_actions']);
        self::assertSame('post_purchase', $old['topic']);
        self::assertSame(['claims_actions'], $old['actions']);

        $misspelled = N::parse(['resource' => '/seller-promotions/offers/1', 'user_id' => 2, 'topic' => 'public_offers', 'recieved' => '2022-01-20T17:13:53.617Z']);
        self::assertSame('2022-01-20T17:13:53.617Z', $misspelled['received']);
    }

    public function testIdempotencyKeyIgnoresTheAttemptButNotANewChange(): void
    {
        $first = ['resource' => '/orders/1', 'user_id' => 9, 'topic' => 'orders_v2', 'attempts' => 1, 'sent' => '2026-12-22T10:00:01Z', 'received' => '2026-12-22T10:00:00.100Z'];
        $retry = ['attempts' => 4, 'sent' => '2026-12-22T10:30:01Z'] + $first;
        $again = ['received' => '2026-12-22T11:20:00.500Z', 'sent' => '2026-12-22T11:20:00.700Z'] + $first;

        self::assertSame(N::parse($first)['key'], N::parse($retry)['key'], 'same resource/topic/event, other attempt: duplicate');
        self::assertNotSame(N::parse($first)['key'], N::parse($again)['key'], 'a new change of the same order is a new event (never dropped)');
        self::assertNotSame(N::parse($first)['key'], N::parse(['topic' => 'orders_feedback'] + $first)['key'], 'other topic, same resource');
        self::assertNotSame(N::parse(['topic' => 'messages', 'resource' => 'abc12345', 'actions' => ['created'], 'user_id' => 1, 'received' => 'x'])['key'], N::parse(['topic' => 'messages', 'resource' => 'abc12345', 'actions' => ['read'], 'user_id' => 1, 'received' => 'x'])['key']);
        self::assertSame('mercadolivre:id-9', N::parse(['_id' => 'id-9', 'topic' => 'items', 'resource' => '/items/MLB1234567'])['key']);
        self::assertSame('mercadolivre:id-9', N::parse(['_id' => 'id-9', 'topic' => 'items', 'resource' => '/items/MLB1234567', 'attempts' => 7])['key']);
    }

    public function testResourceRefByTopic(): void
    {
        self::assertSame(['type' => 'item', 'id' => 'MLB686791111'], N::resourceRef('items_prices', '/items/MLB686791111/prices'));
        self::assertSame(['type' => 'item', 'id' => 'MLB686791111'], N::resourceRef('price_suggestion', 'suggestions/items/MLB686791111/details'));
        self::assertSame(['type' => 'item', 'id' => 'MLB686791111'], N::resourceRef('catalog_item_competition_status', '/items/MLB686791111/price_to_win'));
        self::assertSame(['type' => 'order', 'id' => '2195160686'], N::resourceRef('orders_feedback', '/orders/2195160686/feedback'));
        self::assertSame(['type' => 'payment', 'id' => '3043111111'], N::resourceRef('payments', '/collections/3043111111'));
        self::assertSame(['type' => 'shipment', 'id' => '407323124706'], N::resourceRef('flex-handshakes', '/flex/sites/MLB/shipments/407323124706/assignment/v1'));
        self::assertSame(['type' => 'claim', 'id' => '5108684499'], N::resourceRef('post_purchase', '/post-purchase/v1/claims/5108684499'));
        self::assertSame(['type' => 'question', 'id' => '5036111111'], N::resourceRef('questions', '/questions/5036111111'));
        self::assertSame(['type' => 'message', 'id' => '3f6da1e35ac84f70a24af7360d24c7bc'], N::resourceRef('messages', '3f6da1e35ac84f70a24af7360d24c7bc'));
        self::assertSame(['type' => 'full_operation', 'id' => '9876'], N::resourceRef('fbm_stock_operations', '/stock/fulfillment/operations/9876'));
        self::assertSame(['type' => 'user_product', 'id' => 'MLBU1234567'], N::resourceRef('stock-locations', '/user-products/MLBU1234567/stock'));
        self::assertSame(['type' => 'promotion_offer', 'id' => '1234567'], N::resourceRef('public_offers', '/seller-promotions/offers/1234567'));
        self::assertSame(['type' => 'promotion_candidate', 'id' => 'CANDIDATE-MLB1111111111-11111111', 'item_id' => 'MLB1111111111'], N::resourceRef('public_candidates', '/seller-promotions/candidates/CANDIDATE-MLB1111111111-11111111'));
        self::assertNull(N::resourceRef('items', '/orders/1'));
        self::assertNull(N::resourceRef('unknown_topic', '/x/1'));
        self::assertNull(N::resourceRef('orders_v2', ''));
    }

    // ------------------------------------------------------------------ reactor

    private function reactor(?MercadoLivreMessagingApi $m = null, ?MercadoLivreClaimsApi $c = null, ?MercadoLivreFullApi $f = null): MercadoLivreNotificationReactor
    {
        return new MercadoLivreNotificationReactor($m, $c, $f, null, static fn (): \DateTimeImmutable => new \DateTimeImmutable('2026-12-22 12:00:00'));
    }

    private static function note(string $topic, string $resource, array $extra = []): array
    {
        return N::parse(['topic' => $topic, 'resource' => $resource, 'user_id' => self::SELLER, '_id' => 'n-' . md5($topic . $resource)] + $extra);
    }

    public function testSyncTopicsCallTheMatchingRefresh(): void
    {
        $calls = [];
        $sync = [];
        foreach (['item', 'order', 'payment_order', 'shipment'] as $kind) {
            $sync[$kind] = function (string $id) use (&$calls, $kind): bool { $calls[] = [$kind, $id]; return true; };
        }
        $r = $this->reactor();
        foreach ([
            ['items_prices', '/items/MLB686791111/prices'], ['price_suggestion', 'suggestions/items/MLB686791111/details'], ['catalog_item_competition_status', '/items/MLB686791111/price_to_win'],
            ['orders_feedback', '/orders/2195160686/feedback'], ['payments', '/collections/3043111111'], ['flex-handshakes', '/flex/sites/MLB/shipments/407323124706/assignment/v1'],
        ] as [$topic, $resource]) {
            $out = $r->react($this->provider, self::note($topic, $resource), $sync);
            self::assertSame('done', $out['status'], $topic);
            self::assertSame('sync', $out['handling']);
            self::assertFalse($out['attention']);
        }
        self::assertSame([['item', 'MLB686791111'], ['item', 'MLB686791111'], ['item', 'MLB686791111'], ['order', '2195160686'], ['payment_order', '3043111111'], ['shipment', '407323124706']], $calls);
    }

    public function testSyncFailureIsRetryableAndNeverSilent(): void
    {
        $out = $this->reactor()->react($this->provider, self::note('items_prices', '/items/MLB686791111/prices'), ['item' => static fn (string $id): bool => false]);
        self::assertSame('failed', $out['status']);
        self::assertTrue($out['retryable']);

        $thrown = $this->reactor()->react($this->provider, self::note('payments', '/collections/1'), ['payment_order' => static function (string $id): bool { throw new \RuntimeException('boom'); }]);
        self::assertSame('failed', $thrown['status']);
        self::assertTrue($thrown['retryable']);
        self::assertStringContainsString('boom', $thrown['summary']);

        $none = $this->reactor()->react($this->provider, self::note('items_prices', '/items/MLB686791111/prices'), []);
        self::assertSame('done', $none['status'], 'without a refresh the event is archived, not lost');
        self::assertFalse($none['retryable']);
    }

    public function testQuestionsAreReadWithTheMessagingServiceAndFlagUnanswered(): void
    {
        $client = $this->createStub(MercadoLivreClient::class);
        $answers = ['UNANSWERED', 'ANSWERED'];
        $client->method('sendCommunication')->willReturnCallback(static function (string $m, string $p) use (&$answers): array {
            return ['status' => 200, 'body' => ['id' => 5036111111, 'item_id' => 'MLB1', 'seller_id' => 419059118, 'status' => array_shift($answers), 'text' => 'Tem em estoque?', 'date_created' => '2026-12-22T09:00:00.000-04:00', 'from' => ['id' => 5]]];
        });
        $r = $this->reactor(new MercadoLivreMessagingApi($client));
        $open = $r->react($this->provider, self::note('questions', '/questions/5036111111'));
        self::assertTrue($open['attention']);
        self::assertSame('mercadolivre_get_question', $open['tool']);
        self::assertSame(['question_id' => '5036111111'], $open['tool_args']);
        self::assertArrayNotHasKey('text', $open['detail'], 'the buyer text does not go to the queue row');
        $answered = $r->react($this->provider, self::note('questions', '/questions/5036111111'));
        self::assertFalse($answered['attention']);
    }

    public function testQuestionReadFailureKeepsTheEventAsAttention(): void
    {
        $client = $this->createStub(MercadoLivreClient::class);
        $client->method('sendCommunication')->willReturn(['status' => 502, 'body' => []]);
        $out = $this->reactor(new MercadoLivreMessagingApi($client))->react($this->provider, self::note('questions', '/questions/5036111111'));
        self::assertTrue($out['attention'], 'unknown = needs a look');
        self::assertSame('done', $out['status']);
    }

    public function testMessagesAndCandidatesAndFull(): void
    {
        $r = $this->reactor();
        $created = $r->react($this->provider, self::note('messages', '3f6da1e35ac84f70a24af7360d24c7bc', ['actions' => ['created']]));
        self::assertTrue($created['attention']);
        self::assertSame('mercadolivre_list_unread_messages', $created['tool']);
        $read = $r->react($this->provider, self::note('messages', '3f6da1e35ac84f70a24af7360d24c7bc', ['actions' => ['read']]));
        self::assertFalse($read['attention']);

        $candidate = $r->react($this->provider, self::note('public_candidates', '/seller-promotions/candidates/CANDIDATE-MLB1111111111-11111111'));
        self::assertTrue($candidate['attention']);
        self::assertSame(['item_id' => 'MLB1111111111'], $candidate['tool_args']);

        $client = $this->createStub(MercadoLivreClient::class);
        $client->method('sendFulfillment')->willReturn(['status' => 200, 'body' => ['id' => 9876, 'inventory_id' => 'ABCD1234', 'type' => 'INBOUND_RECEPTION', 'date_created' => '2026-12-22T09:00:00Z', 'detail' => ['available_quantity' => 5], 'result' => ['total' => 5, 'available_quantity' => 5]]]);
        $full = $this->reactor(null, null, new MercadoLivreFullApi($client))->react($this->provider, self::note('fbm_stock_operations', '/stock/fulfillment/operations/9876'));
        self::assertSame('done', $full['status']);
        self::assertFalse($full['attention']);
        self::assertSame('inbound_reception', $full['detail']['type']);
    }

    public function testClaimsFlagOnlyWhenTheSellerHasAnAction(): void
    {
        $client = $this->createStub(MercadoLivreClient::class);
        $claims = [
            ['id' => 5108684499, 'resource_id' => 2000008026430162, 'resource' => 'order', 'status' => 'opened', 'type' => 'mediations', 'stage' => 'claim', 'players' => [['role' => 'complainant', 'user_id' => 1, 'available_actions' => []], ['role' => 'respondent', 'type' => 'seller', 'user_id' => 419059118, 'available_actions' => [['action' => 'send_message_to_complainant', 'mandatory' => true]]]]],
            ['id' => 5108684499, 'resource' => 'order', 'resource_id' => 1, 'status' => 'closed', 'type' => 'mediations', 'stage' => 'claim', 'players' => [['role' => 'respondent', 'type' => 'seller', 'user_id' => 419059118, 'available_actions' => []]]],
        ];
        $client->method('sendCommunication')->willReturnCallback(static function (string $m, string $p) use (&$claims): array {
            return str_ends_with($p, '/detail') || str_ends_with($p, '/affects-reputation') ? ['status' => 200, 'body' => []] : ['status' => 200, 'body' => array_shift($claims)];
        });
        $r = $this->reactor(null, new MercadoLivreClaimsApi($client));
        $open = $r->react($this->provider, self::note('post_purchase', '/post-purchase/v1/claims/5108684499', ['actions' => ['claims']]));
        self::assertTrue($open['attention']);
        self::assertSame(['send_message_to_complainant'], $open['detail']['mandatory_actions']);
        self::assertSame('mercadolivre_get_claim', $open['tool']);
        $closed = $r->react($this->provider, self::note('post_purchase', '/post-purchase/v1/claims/5108684499', ['actions' => ['claims_actions']]));
        self::assertFalse($closed['attention']);
        self::assertSame('closed', $closed['detail']['status']);
    }

    public function testUnknownSellerOrTopicIsArchivedNotFailed(): void
    {
        $r = $this->reactor();
        self::assertSame('skipped', $r->react(null, self::note('questions', '/questions/1'))['status']);
        self::assertSame('skipped', $r->react($this->provider, self::note('vis_leads', '/vis/leads/abc'))['status']);
        self::assertSame('skipped', $r->react($this->provider, self::note('brand_new_topic', '/x/1'))['status']);
        $unknownResource = $r->react($this->provider, self::note('items_prices', '/something/else'));
        self::assertSame('done', $unknownResource['status']);
        self::assertFalse($unknownResource['retryable']);
    }

    // ------------------------------------------------------------------ API (feed, retry, missed_feeds)

    private function store(): object
    {
        return new class implements MercadoLivreNotificationStore {
            /** @var array<int, array<string, mixed>> */
            public array $rows = [];
            public array $ingested = [];
            public array $filters = [];
            public int $cleanups = 0;

            public function search(string $sellerId, array $filters, int $limit, int $offset): array
            {
                $this->filters = $filters;

                return array_slice(array_values(array_filter($this->rows, static fn (array $r): bool => ($filters['status'] ?? null) === null || $r['status'] === $filters['status'])), $offset, $limit);
            }

            public function countByTopic(string $sellerId, string $since): array
            {
                return ['orders_v2' => ['processed' => 4, 'error' => 1], 'claims_actions' => ['processed' => 2], 'surprise' => ['queued' => 1]];
            }

            public function find(string $sellerId, int $id): ?array
            {
                return $this->rows[$id] ?? null;
            }

            public function reopen(string $sellerId, int $id): bool
            {
                if (($this->rows[$id]['status'] ?? '') !== 'error') {
                    return false;
                }
                $this->rows[$id]['status'] = 'queued';
                $this->rows[$id]['retry'] = 0;

                return true;
            }

            public function ingest(array $payload): array
            {
                $key = N::parse($payload)['key'];
                $dup = in_array($key, $this->ingested, true);
                $this->ingested[] = $key;

                return ['id' => $dup ? null : count($this->ingested), 'duplicate' => $dup];
            }

            public function cleanup(\DateTimeInterface $processedBefore, \DateTimeInterface $keptBefore): int
            {
                ++$this->cleanups;

                return 3;
            }
        };
    }

    private static function row(int $id, string $status, array $payload, ?array $reaction = null): array
    {
        $webhook = ['provider' => 'MercadoLivre', 'received_at' => '2026-12-22 10:00:00'] + ($reaction === null ? [] : ['reaction' => $reaction]);

        return ['id' => $id, 'retry' => 3, 'created_at' => '2026-12-22 10:00:00', 'status' => $status, 'real_status' => $status === 'processed' ? 'closed' : 'pending', 'body' => (string) json_encode(['provider' => 'MercadoLivre', 'payload' => $payload]), 'headers' => (string) json_encode(['webhook' => $webhook])];
    }

    private function api(object $store, ?MercadoLivreClient $client = null): MercadoLivreNotificationsApi
    {
        return new MercadoLivreNotificationsApi($store, $client ?? $this->createStub(MercadoLivreClient::class), null, static fn (): \DateTimeImmutable => new \DateTimeImmutable('2026-12-22 12:00:00'));
    }

    public function testTopicsEndpointListsTheCatalogWithCountsAndPanelGuide(): void
    {
        $out = $this->api($this->store())->getTopics(self::SELLER, 7);
        self::assertTrue($out['success']);
        $by = array_column($out['topics'], null, 'topic');
        self::assertSame(5, $by['orders_v2']['received']);
        self::assertTrue($by['orders_v2']['already_handled_before_436']);
        self::assertSame(2, $by['post_purchase']['received'], 'claims_actions counts as post_purchase');
        self::assertFalse($by['items_prices']['seen_in_period']);
        self::assertSame(['surprise'], $out['unknown_topics_received']);
        self::assertStringContainsString('Minhas aplicações', $out['panel']['where']);
        self::assertSame(MercadoLivreNotificationsApi::STATUSES, ['queued', 'processing', 'processed', 'error', 'pending']);
    }

    public function testListEventsValidatesFiltersAndDescribesRows(): void
    {
        $store = $this->store();
        $store->rows[1] = self::row(1, 'processed', ['_id' => 'a', 'topic' => 'questions', 'resource' => '/questions/55', 'user_id' => self::SELLER], ['attention' => true, 'summary' => 'Pergunta sem resposta 55', 'tool' => 'mercadolivre_get_question', 'tool_args' => ['question_id' => '55'], 'at' => '2026-12-22 10:00:02']);
        $store->rows[2] = self::row(2, 'error', ['topic' => 'orders_v2', 'resource' => '/orders/9', 'user_id' => self::SELLER]);
        $api = $this->api($store);

        $all = $api->listEvents(self::SELLER);
        self::assertSame(2, $all['count']);
        self::assertFalse($all['has_more']);
        self::assertSame('questions', $all['events'][0]['topic']);
        self::assertTrue($all['events'][0]['attention']);
        self::assertSame('mercadolivre_get_question', $all['events'][0]['tool']);
        self::assertNull($all['events'][1]['attention'], 'no reaction recorded yet');

        $errors = $api->listEvents(self::SELLER, 'claims', 'error', true, '2026-12-01');
        self::assertSame(['post_purchase', 'claims', 'claims_actions'], $store->filters['topics']);
        self::assertSame('error', $store->filters['status']);
        self::assertSame('2026-12-01 00:00:00', $store->filters['since']);
        self::assertTrue($store->filters['attention']);
        self::assertTrue($errors['success']);

        self::assertSame('invalid_topic', $api->listEvents(self::SELLER, 'nope')['error']);
        self::assertSame('invalid_status', $api->listEvents(self::SELLER, null, 'done')['error']);
        self::assertSame('invalid_date', $api->listEvents(self::SELLER, null, null, false, '22/12/2026')['error']);
        self::assertTrue($api->listEvents(self::SELLER, null, null, false, null, 1)['has_more']);

        self::assertSame('Pergunta sem resposta 55', $api->getEvent(self::SELLER, '1')['event']['summary']);
        self::assertSame('event_not_found', $api->getEvent(self::SELLER, 99)['error']);
        self::assertSame('invalid_event_id', $api->getEvent(self::SELLER, 'x')['error']);
    }

    public function testRetryOnlyForFailedEventsWithBeforeAfter(): void
    {
        $store = $this->store();
        $store->rows[2] = self::row(2, 'error', ['topic' => 'orders_v2', 'resource' => '/orders/9', 'user_id' => self::SELLER]);
        $store->rows[3] = self::row(3, 'processed', ['topic' => 'orders_v2', 'resource' => '/orders/10', 'user_id' => self::SELLER]);
        $api = $this->api($store);

        $ok = $api->retryEvent(self::SELLER, 2);
        self::assertTrue($ok['success']);
        self::assertSame('error', $ok['before']['status']);
        self::assertSame('queued', $ok['after']['status']);
        $notFailed = $api->retryEvent(self::SELLER, 3);
        self::assertSame('event_not_failed', $notFailed['error']);
        self::assertSame('processed', $notFailed['before']['status']);
        self::assertSame('event_not_found', $api->retryEvent(self::SELLER, 77)['error']);
    }

    public function testMissedFeedsAreFilteredBySellerAndReprocessedWithoutDuplicates(): void
    {
        $mine = fn (string $id, string $resource): array => ['_id' => $id, 'topic' => 'orders_v2', 'resource' => $resource, 'user_id' => self::SELLER, 'attempts' => 8, 'received' => '2026-12-21T10:00:00Z'];
        $client = $this->createStub(MercadoLivreClient::class);
        $queries = [];
        $client->method('sendCommunication')->willReturnCallback(function (string $m, string $p, array $q) use (&$queries, $mine): array {
            $queries[] = [$m, $p, $q];
            return ['status' => 200, 'body' => ['messages' => [$mine('m1', '/orders/1'), $mine('m2', '/orders/2'), ['_id' => 'o1', 'topic' => 'orders_v2', 'resource' => '/orders/3', 'user_id' => '999'], $mine('m1', '/orders/1')], 'paging' => ['total' => 4]]];
        });
        $store = $this->store();
        $api = $this->api($store, $client);

        $read = $api->getMissedFeeds($this->provider, self::SELLER, '123456', 'orders');
        self::assertSame(['GET', '/missed_feeds', ['app_id' => '123456', 'limit' => 50, 'offset' => 0, 'topic' => 'orders_v2']], $queries[0]);
        self::assertSame(3, $read['count']);
        self::assertSame(1, $read['other_sellers']);

        $run = $api->reprocessMissedFeeds($this->provider, self::SELLER, '123456');
        self::assertTrue($run['success']);
        self::assertSame(2, $run['queued']);
        self::assertSame(1, $run['duplicates'], 'the repeated m1 is not queued twice');
        self::assertSame(1, $run['other_sellers']);
        self::assertFalse($run['has_more']);
        $again = $api->reprocessMissedFeeds($this->provider, self::SELLER, '123456');
        self::assertSame(0, $again['queued'], 'a second run queues nothing new');
        self::assertSame(3, $again['duplicates']);
    }

    public function testMissedFeedsErrorsAndValidation(): void
    {
        $client = $this->createStub(MercadoLivreClient::class);
        $client->method('sendCommunication')->willReturn(['status' => 500, 'body' => ['message' => 'down', 'access_token' => 'SECRET']]);
        $api = $this->api($this->store(), $client);
        $err = $api->reprocessMissedFeeds($this->provider, self::SELLER, '123456');
        self::assertFalse($err['success']);
        self::assertSame(0, $err['queued']);
        self::assertSame(500, $err['http_status']);
        self::assertStringNotContainsString('SECRET', (string) json_encode($err));
        self::assertSame('app_not_configured', $api->getMissedFeeds($this->provider, self::SELLER, '')['error']);
        self::assertSame('invalid_topic', $api->getMissedFeeds($this->provider, self::SELLER, '1', 'nope')['error']);
    }

    public function testMissedFeedsPagination(): void
    {
        $client = $this->createStub(MercadoLivreClient::class);
        $page = 0;
        $client->method('sendCommunication')->willReturnCallback(function (string $m, string $p, array $q) use (&$page): array {
            ++$page;
            $rows = [];
            for ($i = 0; $i < ($page === 1 ? 50 : 3); ++$i) {
                $rows[] = ['_id' => "p{$page}-{$i}", 'topic' => 'items', 'resource' => '/items/MLB1234567', 'user_id' => self::SELLER];
            }

            return ['status' => 200, 'body' => ['messages' => $rows, 'paging' => ['total' => 53]]];
        });
        $run = $this->api($this->store(), $client)->reprocessMissedFeeds($this->provider, self::SELLER, '1');
        self::assertSame(53, $run['queued']);
        self::assertFalse($run['has_more']);
    }

    public function testCleanupDelegatesToTheStore(): void
    {
        $store = $this->store();
        self::assertSame(['deleted' => 3], $this->api($store)->cleanup());
        self::assertSame(1, $store->cleanups);
    }
}
