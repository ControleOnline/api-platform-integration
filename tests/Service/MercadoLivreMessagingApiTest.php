<?php

declare(strict_types=1);

namespace ControleOnline\Integration\Tests\Service;

use ControleOnline\Entity\People;
use ControleOnline\Service\Client\MercadoLivreClient;
use ControleOnline\Service\MercadoLivre\MercadoLivreMessaging;
use ControleOnline\Service\MercadoLivre\MercadoLivreMessagingApi;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;

if (!class_exists(People::class)) {
    require_once __DIR__ . '/../Support/PeopleStub.php';
}

/** Pre-sale questions and post-sale messages: list, answer, block buyer, unread, pack messages and reply with before/after (api-platform-integration#432). Mercado Livre is mocked. */
final class MercadoLivreMessagingApiTest extends TestCase
{
    private const SELLER = '419059118';

    private MercadoLivreClient&MockObject $client;
    private MercadoLivreMessagingApi $api;
    private People $provider;
    /** @var list<array{string, string, array, ?array}> */
    private array $calls = [];
    /** @var list<array{string, array}> */
    public array $logs = [];

    protected function setUp(): void
    {
        $this->client = $this->createMock(MercadoLivreClient::class);
        $logger = null;
        if (class_exists(AbstractLogger::class)) {
            $logger = new class($this) extends AbstractLogger {
                public function __construct(private MercadoLivreMessagingApiTest $test) {}
                public function log($level, string|\Stringable $message, array $context = []): void { $this->test->logs[] = [(string) $message, $context]; }
            };
        }
        $this->api = new MercadoLivreMessagingApi($this->client, $logger);
        $this->provider = (new \ReflectionClass(People::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(People::class, 'id'))->setValue($this->provider, 7);
    }

    /** @param list<array{int, mixed}> $responses status/body in call order */
    private function script(array $responses): void
    {
        $this->client->method('sendCommunication')->willReturnCallback(function (string $m, string $p, array $q, ?array $j) use (&$responses): array {
            $this->calls[] = [$m, $p, $q, $j];
            [$status, $body] = array_shift($responses) ?? [500, []];

            return ['status' => $status, 'body' => $body];
        });
    }

    private static function question(string $status = 'UNANSWERED', ?string $answer = null): array
    {
        return ['id' => 11436370259, 'item_id' => 'MLB1623490410', 'seller_id' => 419059118, 'status' => $status, 'text' => 'Tem na cor azul?', 'date_created' => '2026-12-20T13:22:01.600-04:00',
            'hold' => false, 'deleted_from_listing' => false, 'from' => ['id' => 555, 'answered_questions' => 3, 'first_name' => 'Joao', 'email' => 'joao@example.com', 'phone' => ['number' => '999']],
            'answer' => $answer === null ? null : ['text' => $answer, 'status' => 'ACTIVE', 'date_created' => '2026-12-20T14:00:00.000-04:00']];
    }

    private static function conversation(array $messages, string $path = '/packs/2000001/sellers/419059118', string $status = 'active'): array
    {
        return ['paging' => ['limit' => 50, 'offset' => 0, 'total' => count($messages)], 'conversation_status' => ['path' => $path, 'status' => $status, 'substatus' => null, 'claim_id' => null, 'shipping_id' => 99],
            'messages' => $messages, 'seller_max_message_length' => 350];
    }

    private static function buyerMessage(string $from = '3037675074'): array
    {
        return ['id' => 'm1', 'from' => ['user_id' => $from], 'to' => ['user_id' => 419059118], 'status' => 'available', 'text' => 'Onde está meu pedido?',
            'message_date' => ['created' => '2026-12-21T10:00:00.000Z', 'read' => null], 'message_moderation' => ['status' => 'clean'], 'message_attachments' => null];
    }

    private function logged(string $needle): ?array
    {
        foreach ($this->logs as [$message, $context]) {
            if (str_contains($message, $needle)) {
                return $context;
            }
        }

        return null;
    }

    public function testListQuestionsUsesApiVersion4AndDropsBuyerContactData(): void
    {
        $this->script([[200, ['total' => 2, 'limit' => 50, 'questions' => [self::question(), self::question('ANSWERED', 'Sim')]]]]);
        $r = $this->api->listQuestions($this->provider, self::SELLER, 'unanswered', 'mlb1623490410', '555', 20, 5, 'asc');

        self::assertTrue($r['success']);
        self::assertSame(['GET', '/questions/search'], [$this->calls[0][0], $this->calls[0][1]]);
        self::assertSame(['seller_id' => self::SELLER, 'api_version' => '4', 'limit' => 20, 'offset' => 5, 'sort_fields' => 'date_created', 'sort_types' => 'ASC', 'status' => 'UNANSWERED', 'item' => 'MLB1623490410', 'from' => '555'], $this->calls[0][2]);
        self::assertSame(['returned' => 2, 'total' => 2, 'unanswered' => 1], $r['summary']);
        self::assertSame('555', $r['questions'][0]['buyer_id']);
        self::assertTrue($r['questions'][0]['can_answer']);
        self::assertFalse($r['questions'][1]['can_answer']);
        self::assertStringNotContainsString('joao@example.com', json_encode($r));
        self::assertStringNotContainsString('999', json_encode($r['questions'][0]));
    }

    public function testListQuestionsRejectsBadFiltersWithoutCallingMercadoLivre(): void
    {
        $this->client->expects(self::never())->method('sendCommunication');
        self::assertSame('invalid_status', $this->api->listQuestions($this->provider, self::SELLER, 'weird')['error']);
        self::assertSame('invalid_item_id', $this->api->listQuestions($this->provider, self::SELLER, null, '../x')['error']);
        self::assertSame('invalid_user_id', $this->api->listQuestions($this->provider, self::SELLER, null, null, 'a')['error']);
        self::assertSame('seller_not_configured', $this->api->listQuestions($this->provider, '')['error']);
        self::assertSame('invalid_question_id', $this->api->getQuestion($this->provider, '1;2')['error']);
    }

    public function testAnswerReadsBeforeSendsAndReadsAfterWithLog(): void
    {
        $this->script([[200, self::question()], [200, ['id' => 11436370259, 'status' => 'ANSWERED']], [200, self::question('ANSWERED', 'Temos sim.')]]);
        $r = $this->api->answerQuestion($this->provider, '11436370259', '  Temos sim.  ');

        self::assertTrue($r['success']);
        self::assertTrue($r['changed']);
        self::assertSame('UNANSWERED', $r['before']['status']);
        self::assertSame('ANSWERED', $r['after']['status']);
        self::assertSame('Temos sim.', $r['after']['answer']['text']);
        self::assertSame(['GET', 'POST', 'GET'], array_column($this->calls, 0));
        self::assertSame('/answers', $this->calls[1][1]);
        self::assertSame(['question_id' => 11436370259, 'text' => 'Temos sim.'], $this->calls[1][3]);
        if ($this->logs !== []) {
            $log = $this->logged('answer_question changed');
            self::assertSame('UNANSWERED', $log['before']['status']);
            self::assertSame('ANSWERED', $log['after']['status']);
            self::assertSame('Temos sim.', $log['request']['text']);
            self::assertStringNotContainsString('Bearer', json_encode($this->logs));
        }
    }

    public function testAnswerRefusesAnsweredQuestionEmptyAndLongTextWithoutSending(): void
    {
        $this->script([[200, self::question('ANSWERED', 'ok')], [200, self::question()], [200, self::question()]]);
        $r = $this->api->answerQuestion($this->provider, '11436370259', 'Outra resposta');
        self::assertFalse($r['success']);
        self::assertSame('not_unanswered', $r['error']);
        self::assertFalse($r['changed']);
        self::assertSame('invalid_text', $this->api->answerQuestion($this->provider, '11436370259', '   ')['error']);
        self::assertSame('invalid_text', $this->api->answerQuestion($this->provider, '11436370259', str_repeat('a', 2001))['error']);
        self::assertNotContains('POST', array_column($this->calls, 0));
        if ($this->logs !== []) {
            self::assertSame('not_unanswered', $this->logged('answer_question refused')['reason']);
        }
    }

    public function testAnswerFailureIsSanitizedAndNotChanged(): void
    {
        $this->script([[200, self::question()], [403, ['message' => 'forbidden', 'error' => 'forbidden', 'access_token' => 'APP_USR-secret']]]);
        $r = $this->api->answerQuestion($this->provider, '11436370259', 'Oi');
        self::assertFalse($r['success']);
        self::assertFalse($r['changed']);
        self::assertSame(403, $r['http_status']);
        self::assertStringNotContainsString('APP_USR', json_encode($r));
    }

    public function testBlockBuyerReadsBlocklistBeforeAndAfter(): void
    {
        $this->script([
            [200, ['paging' => ['total' => 1, 'limit' => 1000, 'offset' => 0], 'users' => [['id' => 70927648]]]],
            [200, ['user_id' => 555]],
            [200, ['paging' => ['total' => 2, 'limit' => 1000, 'offset' => 0], 'users' => [['id' => 70927648], ['id' => 555]]]],
        ]);
        $r = $this->api->blockBuyer($this->provider, self::SELLER, '555');

        self::assertTrue($r['success']);
        self::assertSame(['70927648'], $r['before']['blocked']);
        self::assertSame(['70927648', '555'], $r['after']['blocked']);
        self::assertSame(['POST', '/users/' . self::SELLER . '/questions_blacklist', [], ['user_id' => 555]], $this->calls[1]);
    }

    public function testBlockRefusesSelfAndAlreadyBlockedAndUnblockRefusesNotBlocked(): void
    {
        $page = [200, ['paging' => ['total' => 1, 'limit' => 1000, 'offset' => 0], 'users' => [['id' => 555]]]];
        $this->script([$page, $page, $page]);
        self::assertSame('cannot_block_self', $this->api->blockBuyer($this->provider, self::SELLER, self::SELLER)['error']);
        self::assertSame('already_blocked', $this->api->blockBuyer($this->provider, self::SELLER, '555')['error']);
        self::assertSame('not_blocked', $this->api->unblockBuyer($this->provider, self::SELLER, '777')['error']);
        self::assertNotContains('POST', array_column($this->calls, 0));
        self::assertNotContains('DELETE', array_column($this->calls, 0));
    }

    public function testUnblockSendsDelete(): void
    {
        $this->script([
            [200, ['paging' => ['total' => 1, 'limit' => 1000, 'offset' => 0], 'users' => [['id' => 555]]]],
            [200, []],
            [200, ['paging' => ['total' => 0, 'limit' => 1000, 'offset' => 0], 'users' => []]],
        ]);
        $r = $this->api->unblockBuyer($this->provider, self::SELLER, '555');
        self::assertTrue($r['success']);
        self::assertSame(['DELETE', '/users/' . self::SELLER . '/questions_blacklist/555'], [$this->calls[1][0], $this->calls[1][1]]);
        self::assertSame([], $r['after']['blocked']);
    }

    public function testUnreadListsConversationsWithPackId(): void
    {
        $this->script([[200, ['user_id' => 419059118, 'results' => [['resource' => '/packs/2000001/sellers/419059118', 'count' => 2], ['resource' => '/packs/2000002/sellers/419059118', 'count' => 1]]]]]);
        $r = $this->api->listUnreadMessages($this->provider);
        self::assertSame(['role' => 'seller', 'tag' => 'post_sale'], $this->calls[0][2]);
        self::assertSame(['conversations' => 2, 'unread' => 3], $r['summary']);
        self::assertSame('2000001', $r['conversations'][0]['pack_id']);
    }

    public function testPackMessagesDoNotMarkAsReadAndSeparateDirections(): void
    {
        $seller = ['id' => 'm2', 'from' => ['user_id' => 419059118], 'to' => ['user_id' => 3037675074], 'status' => 'available', 'text' => 'Saiu hoje', 'message_date' => ['created' => '2026-12-21T11:00:00.000Z']];
        $this->script([[200, self::conversation([self::buyerMessage(), $seller])]]);
        $r = $this->api->getPackMessages($this->provider, self::SELLER, '2000001', 500, 0);

        self::assertSame('/messages/packs/2000001/sellers/' . self::SELLER, $this->calls[0][1]);
        self::assertSame('false', $this->calls[0][2]['mark_as_read']);
        self::assertSame('post_sale', $this->calls[0][2]['tag']);
        self::assertSame(100, $this->calls[0][2]['limit']);
        self::assertSame(['buyer', 'seller'], array_column($r['messages'], 'direction'));
        self::assertSame(350, $r['seller_max_message_length']);
        self::assertSame('invalid_pack_id', $this->api->getPackMessages($this->provider, self::SELLER, 'x/y')['error']);
    }

    public function testSendMessageUsesTheAgentFromTheConversationAndReadsBeforeAfter(): void
    {
        $sent = ['id' => 'm3', 'from' => ['user_id' => 419059118], 'to' => ['user_id' => 3037675074], 'status' => 'available', 'text' => 'Seu pedido saiu hoje.', 'message_date' => ['created' => '2026-12-22T09:00:00.000Z']];
        $this->script([[200, self::conversation([self::buyerMessage()])], [201, ['id' => 'm3', 'status' => 'available']], [200, self::conversation([self::buyerMessage(), $sent])]]);
        $r = $this->api->sendPackMessage($this->provider, self::SELLER, '2000001', 'Seu pedido saiu hoje.');

        self::assertTrue($r['success']);
        self::assertSame(1, $r['before']['total']);
        self::assertSame(2, $r['after']['total']);
        self::assertSame('seller', $r['after']['last_message']['direction']);
        self::assertSame(['POST', '/messages/packs/2000001/sellers/' . self::SELLER, ['tag' => 'post_sale'], ['from' => ['user_id' => self::SELLER], 'to' => ['user_id' => '3037675074'], 'text' => 'Seu pedido saiu hoje.']], $this->calls[1]);
        if ($this->logs !== []) {
            self::assertSame('Seu pedido saiu hoje.', $this->logged('send_message changed')['request']['text']);
        }
    }

    public function testSendMessageFollowsTheConversationTypePathAndFlagsPendingReview(): void
    {
        $this->script([[200, self::conversation([self::buyerMessage('3037204279')], '/packs/2000001/sellers/419059118/conversations/resale-seller')], [202, ['status' => 'pending_review']], [200, self::conversation([self::buyerMessage('3037204279')])]]);
        $r = $this->api->sendPackMessage($this->provider, self::SELLER, '2000001', 'Olá!');

        self::assertSame('/messages/packs/2000001/sellers/' . self::SELLER . '/conversations/resale-seller', $this->calls[1][1]);
        self::assertSame('3037204279', $this->calls[1][3]['to']['user_id']);
        self::assertTrue($r['pending_review']);
    }

    public function testSendMessageRefusesWithoutSendingWhenInvalid(): void
    {
        $this->script([
            [200, self::conversation([])],
            [200, self::conversation([self::buyerMessage()])],
            [200, self::conversation([self::buyerMessage()])],
            [200, self::conversation([self::buyerMessage()])],
            [200, self::conversation([self::buyerMessage()], '/packs/2000001/sellers/419059118', 'blocked')],
            [200, self::conversation([self::buyerMessage()])],
        ]);
        self::assertSame('no_buyer_message', $this->api->sendPackMessage($this->provider, self::SELLER, '2000001', 'Oi')['error']);
        self::assertSame('invalid_text', $this->api->sendPackMessage($this->provider, self::SELLER, '2000001', "linha 1\nlinha 2")['error']);
        self::assertSame('invalid_text', $this->api->sendPackMessage($this->provider, self::SELLER, '2000001', str_repeat('a', 351))['error']);
        self::assertSame('invalid_text', $this->api->sendPackMessage($this->provider, self::SELLER, '2000001', 'a<b')['error']);
        self::assertSame('conversation_blocked', $this->api->sendPackMessage($this->provider, self::SELLER, '2000001', 'Oi')['error']);
        self::assertSame('invalid_text', $this->api->sendPackMessage($this->provider, self::SELLER, '2000001', '')['error']);
        self::assertNotContains('POST', array_column($this->calls, 0));
    }

    public function testSendMessageFailureIsNotChanged(): void
    {
        $this->script([[200, self::conversation([self::buyerMessage()])], [403, ['message' => 'blocked_conversation_send_message_forbidden', 'error' => 'forbidden']]]);
        $r = $this->api->sendPackMessage($this->provider, self::SELLER, '2000001', 'Oi');
        self::assertFalse($r['success']);
        self::assertFalse($r['changed']);
        self::assertSame(403, $r['http_status']);
    }

    public function testMessageRulesAcceptLinksAndRejectBrokenTags(): void
    {
        $conversation = MercadoLivreMessaging::normalizeConversation(self::conversation([self::buyerMessage()]), self::SELLER);
        self::assertTrue(MercadoLivreMessaging::validateMessage('Rastreio: <a href="https://x.com/r">aqui</a>', $conversation, '1', self::SELLER)['ok']);
        foreach (['a<b', 'x<p', 'a</>b', "a\u{0085}b"] as $bad) {
            self::assertFalse(MercadoLivreMessaging::validateMessage($bad, $conversation, '1', self::SELLER)['ok'], $bad);
        }
    }
}
