<?php

declare(strict_types=1);

namespace ControleOnline\Service\MercadoLivre;

use ControleOnline\Entity\People;
use ControleOnline\Service\Client\MercadoLivreClient;
use Psr\Log\LoggerInterface;

/**
 * Pre-sale questions and post-sale messages of Mercado Livre for the API and the MCP tools
 * (api-platform-integration#432, epic #415). Nothing is stored: reads go live to Mercado Livre (the webhook capture
 * already archives the questions/messages notifications in the integration table) and no table is created.
 *
 * Official endpoints (developers.mercadolivre.com.br, "Perguntas e respostas", "Gerenciamento de perguntas e respostas",
 * "Gestão de mensagens", "Mensagens pendentes"):
 * - GET    /questions/search?seller_id=&status=&item=&from=&limit=&offset=&sort_fields=&sort_types=&api_version=4;
 * - GET    /questions/{id}?api_version=4;
 * - POST   /answers {question_id, text} (text up to 2000 characters);
 * - GET    /users/{seller_id}/questions_blacklist (limit, offset); POST same path {user_id}; DELETE .../{user_id};
 * - GET    /messages/unread?role=seller&tag=post_sale;
 * - GET    /messages/packs/{pack_id}/sellers/{seller_id}?tag=post_sale&mark_as_read=false (pack_id = order_id when the order has no pack);
 * - POST   /messages/packs/{pack_id}/sellers/{seller_id}[/conversations/{type}]?tag=post_sale {from, to, text} (350 characters).
 *
 * Reading never marks messages as read (mark_as_read=false). Every write reads before, validates, sends, reads after
 * and logs before/request/after (no tokens). Buyer contact data (name, e-mail, phone) is not passed on.
 * Not offered: deleting questions, attachments and starting conversations (the seller cannot).
 */
final class MercadoLivreMessagingApi
{
    public function __construct(
        private readonly MercadoLivreClient $client,
        private readonly ?LoggerInterface $logger = null,
    ) {
    }

    /** @return array<string, mixed> */
    public function listQuestions(People $provider, string $sellerId, ?string $status = null, ?string $itemId = null, ?string $fromUserId = null, int $limit = 50, int $offset = 0, string $sort = 'DESC'): array
    {
        if (preg_match('/^\d+$/', trim($sellerId)) !== 1) {
            return self::invalid('seller_not_configured', 'Mercado Livre seller id is not configured');
        }
        $query = ['seller_id' => trim($sellerId), 'api_version' => '4', 'limit' => max(1, min(50, $limit)), 'offset' => max(0, min(9999, $offset)),
            'sort_fields' => 'date_created', 'sort_types' => strtoupper($sort) === 'ASC' ? 'ASC' : 'DESC'];
        if ($status !== null && $status !== '') {
            $status = strtoupper(trim($status));
            if (!in_array($status, MercadoLivreMessaging::QUESTION_STATUSES, true)) {
                return self::invalid('invalid_status', 'status inválido; use ' . implode(', ', MercadoLivreMessaging::QUESTION_STATUSES) . '.');
            }
            $query['status'] = $status;
        }
        if ($itemId !== null && $itemId !== '') {
            $itemId = strtoupper(trim($itemId));
            if (!MercadoLivrePricingAutomationApi::validItemId($itemId)) {
                return self::invalid('invalid_item_id', 'item_id deve ser um id de anúncio, por exemplo MLB1234567890.');
            }
            $query['item'] = $itemId;
        }
        if ($fromUserId !== null && $fromUserId !== '') {
            if (!MercadoLivreMessaging::validUserId($fromUserId)) {
                return self::invalid('invalid_user_id', 'from_user_id inválido.');
            }
            $query['from'] = trim($fromUserId);
        }
        $result = $this->send('GET', '/questions/search', $query, null, $provider);
        if (!$result['ok']) {
            return $this->failure($result, 'list_questions');
        }
        $questions = array_map(MercadoLivreMessaging::normalizeQuestion(...), MercadoLivreMessaging::rows($result['body'], 'questions'));

        return [
            'success' => true,
            'questions' => $questions,
            'summary' => ['returned' => count($questions), 'total' => (int) ($result['body']['total'] ?? count($questions)), 'unanswered' => count(array_filter($questions, static fn (array $q): bool => $q['can_answer']))],
            'paging' => ['limit' => (int) ($result['body']['limit'] ?? $query['limit']), 'offset' => $query['offset']],
        ];
    }

    /** @return array<string, mixed> */
    public function getQuestion(People $provider, string $questionId): array
    {
        if (!MercadoLivreMessaging::validQuestionId($questionId)) {
            return self::invalid('invalid_question_id', 'question_id inválido.');
        }
        $result = $this->send('GET', '/questions/' . trim($questionId), ['api_version' => '4'], null, $provider);
        if (!$result['ok']) {
            return $this->failure($result, 'get_question');
        }

        return ['success' => true, 'question' => MercadoLivreMessaging::normalizeQuestion($result['body'])];
    }

    /** @return array<string, mixed> */
    public function answerQuestion(People $provider, string $questionId, mixed $text): array
    {
        if (!MercadoLivreMessaging::validQuestionId($questionId)) {
            return self::invalid('invalid_question_id', 'question_id inválido.');
        }
        $questionId = trim($questionId);
        $before = $this->getQuestion($provider, $questionId);
        if (empty($before['success'])) {
            return $before;
        }
        $check = MercadoLivreMessaging::validateAnswer($text, $before['question']);
        if (!$check['ok']) {
            $this->log('answer_question', 'refused', $provider, $questionId, $before['question'], [], null, null, $check['error']);

            return ['success' => false, 'changed' => false, 'error' => $check['error'], 'message' => $check['message'], 'before' => $before['question']];
        }
        $request = ['question_id' => (int) $questionId, 'text' => $check['text']];
        $result = $this->send('POST', '/answers', [], $request, $provider);
        if (!$result['ok']) {
            $this->log('answer_question', 'failed', $provider, $questionId, $before['question'], $request, null, $result['status']);

            return ['changed' => false, 'before' => $before['question']] + $this->failure($result, 'answer_question');
        }
        $after = $this->getQuestion($provider, $questionId);
        $afterQuestion = !empty($after['success']) ? $after['question'] : MercadoLivreMessaging::normalizeQuestion($result['body']);
        $this->log('answer_question', 'changed', $provider, $questionId, $before['question'], $request, $afterQuestion);

        return ['success' => true, 'changed' => true, 'question_id' => $questionId, 'before' => $before['question'], 'after' => $afterQuestion];
    }

    /** @return array<string, mixed> */
    public function listBlockedBuyers(People $provider, string $sellerId, int $limit = 50, int $offset = 0): array
    {
        if (preg_match('/^\d+$/', trim($sellerId)) !== 1) {
            return self::invalid('seller_not_configured', 'Mercado Livre seller id is not configured');
        }
        $result = $this->send('GET', '/users/' . trim($sellerId) . '/questions_blacklist', ['limit' => max(1, min(1000, $limit)), 'offset' => max(0, $offset)], null, $provider);
        if (!$result['ok']) {
            return $this->failure($result, 'list_blocked_buyers');
        }
        $users = array_map(static fn (array $u): array => ['id' => (string) ($u['id'] ?? ''), 'blocked_at' => $u['blocked_at'] ?? null], MercadoLivreMessaging::rows($result['body'], 'users'));

        return ['success' => true, 'blocked_buyers' => $users, 'paging' => $result['body']['paging'] ?? null];
    }

    /** Blocks a buyer from asking questions; reads the blocklist before and after. @return array<string, mixed> */
    public function blockBuyer(People $provider, string $sellerId, string $buyerId): array
    {
        return $this->changeBlock($provider, $sellerId, $buyerId, true);
    }

    /** @return array<string, mixed> */
    public function unblockBuyer(People $provider, string $sellerId, string $buyerId): array
    {
        return $this->changeBlock($provider, $sellerId, $buyerId, false);
    }

    /** Conversations of the seller with unread buyer messages (post-sale). @return array<string, mixed> */
    public function listUnreadMessages(People $provider): array
    {
        $result = $this->send('GET', '/messages/unread', ['role' => 'seller', 'tag' => 'post_sale'], null, $provider);
        if (!$result['ok']) {
            return $this->failure($result, 'list_unread_messages');
        }
        $rows = [];
        foreach (MercadoLivreMessaging::rows($result['body'], 'results') as $row) {
            $resource = (string) ($row['resource'] ?? '');
            $rows[] = ['resource' => $resource, 'pack_id' => preg_match('#^/packs/(\d+)/#', $resource, $m) === 1 ? $m[1] : null, 'count' => (int) ($row['count'] ?? 0)];
        }

        return ['success' => true, 'conversations' => $rows, 'summary' => ['conversations' => count($rows), 'unread' => array_sum(array_column($rows, 'count'))]];
    }

    /** Messages of a pack/order without marking them as read. @return array<string, mixed> */
    public function getPackMessages(People $provider, string $sellerId, string $packId, int $limit = 50, int $offset = 0): array
    {
        $bad = $this->checkPack($sellerId, $packId);
        if ($bad !== null) {
            return $bad;
        }
        $result = $this->readConversation($provider, $sellerId, $packId, max(1, min(100, $limit)), max(0, $offset));
        if (isset($result['error'])) {
            return $result;
        }

        return ['success' => true, 'pack_id' => trim($packId)] + $result['conversation'];
    }

    /**
     * Answers the buyer of a pack/order. The seller never starts a conversation; the recipient and the route come from
     * the conversation read before.
     *
     * @return array<string, mixed>
     */
    public function sendPackMessage(People $provider, string $sellerId, string $packId, mixed $text): array
    {
        $bad = $this->checkPack($sellerId, $packId);
        if ($bad !== null) {
            return $bad;
        }
        $packId = trim($packId);
        $before = $this->readConversation($provider, $sellerId, $packId, 50, 0);
        if (isset($before['error'])) {
            return $before;
        }
        $site = 'MLB';
        $check = MercadoLivreMessaging::validateMessage($text, $before['conversation'], $packId, trim($sellerId), $site);
        $summary = self::summary($before['conversation']);
        if (!$check['ok']) {
            $this->log('send_message', 'refused', $provider, $packId, $summary, [], null, null, $check['error']);

            return ['success' => false, 'changed' => false, 'pack_id' => $packId, 'error' => $check['error'], 'message' => $check['message'], 'before' => $summary];
        }
        $request = ['from' => ['user_id' => trim($sellerId)], 'to' => ['user_id' => $check['to_user_id']], 'text' => $check['text']];
        $result = $this->send('POST', $check['path'], ['tag' => 'post_sale'], $request, $provider);
        if (!$result['ok']) {
            $this->log('send_message', 'failed', $provider, $packId, $summary, $request, null, $result['status']);

            return ['changed' => false, 'pack_id' => $packId, 'before' => $summary] + $this->failure($result, 'send_message');
        }
        $after = $this->readConversation($provider, $sellerId, $packId, 50, 0);
        $afterSummary = isset($after['error']) ? null : self::summary($after['conversation']);
        $this->log('send_message', 'changed', $provider, $packId, $summary, $request, $afterSummary, $result['status']);

        return [
            'success' => true,
            'changed' => true,
            'pack_id' => $packId,
            'http_status' => $result['status'],
            'message_status' => $result['body']['status'] ?? null,
            'pending_review' => $result['status'] === 202 || ($result['body']['status'] ?? null) === 'pending_review',
            'before' => $summary,
            'after' => $afterSummary,
        ];
    }

    /** @return array<string, mixed> */
    private function changeBlock(People $provider, string $sellerId, string $buyerId, bool $block): array
    {
        $sellerId = trim($sellerId);
        $buyerId = trim($buyerId);
        $operation = $block ? 'block_buyer' : 'unblock_buyer';
        if (preg_match('/^\d+$/', $sellerId) !== 1) {
            return self::invalid('seller_not_configured', 'Mercado Livre seller id is not configured');
        }
        if (!MercadoLivreMessaging::validUserId($buyerId)) {
            return self::invalid('invalid_user_id', 'user_id do comprador inválido.');
        }
        $before = $this->blockedIds($provider, $sellerId);
        if (isset($before['error'])) {
            return $before;
        }
        $check = $block ? MercadoLivreMessaging::validateBlock($buyerId, $sellerId, $before['ids']) : MercadoLivreMessaging::validateUnblock($buyerId, $before['ids']);
        if (!$check['ok']) {
            $this->log($operation, 'refused', $provider, $buyerId, ['blocked_total' => count($before['ids'])], [], null, null, $check['error']);

            return ['success' => false, 'changed' => false, 'buyer_id' => $buyerId, 'error' => $check['error'], 'message' => $check['message'], 'before' => ['blocked' => $before['ids']]];
        }
        $request = $block ? ['user_id' => (int) $buyerId] : [];
        $path = '/users/' . $sellerId . '/questions_blacklist' . ($block ? '' : '/' . $buyerId);
        $result = $this->send($block ? 'POST' : 'DELETE', $path, [], $block ? $request : null, $provider);
        if (!$result['ok']) {
            $this->log($operation, 'failed', $provider, $buyerId, ['blocked_total' => count($before['ids'])], $request, null, $result['status']);

            return ['changed' => false, 'buyer_id' => $buyerId, 'before' => ['blocked' => $before['ids']]] + $this->failure($result, $operation);
        }
        $after = $this->blockedIds($provider, $sellerId);
        $afterIds = isset($after['error']) ? null : $after['ids'];
        $this->log($operation, 'changed', $provider, $buyerId, ['blocked_total' => count($before['ids'])], $request, $afterIds === null ? null : ['blocked_total' => count($afterIds)]);

        return ['success' => true, 'changed' => true, 'buyer_id' => $buyerId, 'before' => ['blocked' => $before['ids']], 'after' => $afterIds === null ? null : ['blocked' => $afterIds]];
    }

    /** @return array{ids: list<string>}|array<string, mixed> */
    private function blockedIds(People $provider, string $sellerId): array
    {
        $ids = [];
        for ($offset = 0, $guard = 0; $guard < 20; $guard++) {
            $page = $this->listBlockedBuyers($provider, $sellerId, 1000, $offset);
            if (empty($page['success'])) {
                return $page;
            }
            foreach ($page['blocked_buyers'] as $user) {
                $ids[] = $user['id'];
            }
            $total = (int) ($page['paging']['total'] ?? count($ids));
            $offset += max(1, count($page['blocked_buyers']));
            if ($page['blocked_buyers'] === [] || $offset >= $total) {
                break;
            }
        }

        return ['ids' => array_values(array_unique($ids))];
    }

    /** @return array{conversation: array<string, mixed>}|array<string, mixed> */
    private function readConversation(People $provider, string $sellerId, string $packId, int $limit, int $offset): array
    {
        $result = $this->send('GET', '/messages/packs/' . trim($packId) . '/sellers/' . trim($sellerId), ['tag' => 'post_sale', 'mark_as_read' => 'false', 'limit' => $limit, 'offset' => $offset], null, $provider);
        if (!$result['ok']) {
            return ['pack_id' => trim($packId)] + $this->failure($result, 'get_pack_messages');
        }

        return ['conversation' => MercadoLivreMessaging::normalizeConversation($result['body'], trim($sellerId))];
    }

    /** @param array<string, mixed> $conversation @return array<string, mixed> */
    private static function summary(array $conversation): array
    {
        $messages = $conversation['messages'];
        $last = $messages === [] ? null : $messages[array_key_last($messages)];

        return [
            'total' => (int) ($conversation['paging']['total'] ?? count($messages)),
            'conversation_status' => $conversation['conversation_status']['status'] ?? null,
            'last_message' => $last === null ? null : ['id' => $last['id'], 'direction' => $last['direction'], 'status' => $last['status'], 'text' => $last['text'], 'created' => $last['created']],
        ];
    }

    /** @return array<string, mixed>|null */
    private function checkPack(string $sellerId, string $packId): ?array
    {
        if (preg_match('/^\d+$/', trim($sellerId)) !== 1) {
            return self::invalid('seller_not_configured', 'Mercado Livre seller id is not configured');
        }
        if (!MercadoLivreMessaging::validPackId($packId)) {
            return self::invalid('invalid_pack_id', 'pack_id inválido (use o order_id quando o pedido não tem pack).');
        }

        return null;
    }

    /**
     * @param array<string, scalar> $query
     * @param array<string, mixed>|null $json
     * @return array{ok: bool, status: int, body: array<string, mixed>}
     */
    private function send(string $method, string $path, array $query, ?array $json, People $provider): array
    {
        $response = $this->client->sendCommunication($method, $path, $query, $json, $provider);
        $status = (int) ($response['status'] ?? 0);

        return ['ok' => $status >= 200 && $status < 300, 'status' => $status, 'body' => is_array($response['body'] ?? null) ? $response['body'] : []];
    }

    /** @param array{status: int, body: array<string, mixed>} $result @return array<string, mixed> */
    private function failure(array $result, string $operation): array
    {
        $this->logger?->warning('Mercado Livre messaging failed', ['operation' => $operation, 'http_status' => $result['status']]);

        return MercadoLivreListingService::sanitizeError($result['status'], $result['body'], $operation);
    }

    private static function invalid(string $error, string $message): array
    {
        return ['success' => false, 'error' => $error, 'message' => $message];
    }

    /** @param array<string, mixed>|null $before @param array<string, mixed> $request @param array<string, mixed>|null $after */
    private function log(string $operation, string $outcome, People $provider, ?string $resource, ?array $before, array $request, ?array $after, ?int $httpStatus = null, ?string $reason = null): void
    {
        $this->logger?->info('Mercado Livre messaging ' . $operation . ' ' . $outcome, [
            'company_id' => $provider->getId(),
            'resource' => $resource,
            'before' => $before,
            'request' => $request,
            'after' => $after,
            'http_status' => $httpStatus,
            'reason' => $reason,
        ]);
    }
}
