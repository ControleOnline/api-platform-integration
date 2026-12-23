<?php

declare(strict_types=1);

namespace ControleOnline\Service\MercadoLivre;

/**
 * Pure rules of the Mercado Livre pre-sale questions and post-sale messages (api-platform-integration#432, epic #415):
 * normalization of questions, blocked buyers and messages, and validation of the writes (answer, block, message).
 * Nothing here talks to Mercado Livre.
 *
 * Official docs (developers.mercadolivre.com.br "Perguntas e respostas", "Gerenciamento de perguntas e respostas",
 * "Gestão de mensagens" and "Mensagens pendentes"):
 * - an answer has at most 2000 characters and only an UNANSWERED question accepts it;
 * - a post-sale message has at most 350 characters, the seller never starts a conversation, and for MLB the
 *   `to.user_id` is the id of the messaging agent (the GET returns it as `from.user_id` of the buyer messages).
 */
final class MercadoLivreMessaging
{
    public const QUESTION_STATUSES = ['ANSWERED', 'BANNED', 'CLOSED_UNANSWERED', 'DELETED', 'DISABLED', 'UNANSWERED', 'UNDER_REVIEW'];
    public const MAX_ANSWER_LENGTH = 2000;
    public const MAX_MESSAGE_LENGTH = 350;
    /** Messaging agent user id per site (documented table); used only when the conversation shows no agent. */
    public const AGENT_IDS = ['MLC' => '3020819166', 'MCO' => '3037204123', 'MLM' => '3037204279', 'MLA' => '3037674934', 'MLB' => '3037675074', 'MLU' => '3037204685'];

    public static function validQuestionId(mixed $id): bool
    {
        return (is_int($id) && $id > 0) || (is_string($id) && preg_match('/^[1-9]\d{0,19}$/', trim($id)) === 1);
    }

    public static function validUserId(mixed $id): bool
    {
        return self::validQuestionId($id);
    }

    public static function validPackId(mixed $id): bool
    {
        return self::validQuestionId($id);
    }

    /** @return array<string, mixed> buyer contact data (name, e-mail, phone) is never passed on */
    public static function normalizeQuestion(array $q): array
    {
        $answer = is_array($q['answer'] ?? null) ? $q['answer'] : null;
        $from = is_array($q['from'] ?? null) ? $q['from'] : [];
        $status = strtoupper((string) ($q['status'] ?? ''));

        return [
            'id' => isset($q['id']) ? (string) $q['id'] : null,
            'item_id' => $q['item_id'] ?? null,
            'seller_id' => isset($q['seller_id']) ? (string) $q['seller_id'] : null,
            'buyer_id' => isset($from['id']) ? (string) $from['id'] : (isset($q['buyer_id']) ? (string) $q['buyer_id'] : null),
            'buyer_answered_questions' => isset($from['answered_questions']) ? (int) $from['answered_questions'] : null,
            'status' => $status !== '' ? $status : null,
            'text' => (string) ($q['text'] ?? ''),
            'date_created' => $q['date_created'] ?? null,
            'hold' => (bool) ($q['hold'] ?? false),
            'deleted_from_listing' => (bool) ($q['deleted_from_listing'] ?? false),
            'suspected_spam' => (bool) ($q['suspected_spam'] ?? false),
            'can_answer' => $status === 'UNANSWERED' && empty($q['deleted_from_listing']),
            'answer' => $answer === null ? null : [
                'text' => (string) ($answer['text'] ?? ''),
                'status' => $answer['status'] ?? null,
                'date_created' => $answer['date_created'] ?? null,
            ],
        ];
    }

    /** @return list<array<string, mixed>> */
    public static function rows(array $body, string $key): array
    {
        $rows = $body[$key] ?? [];

        return is_array($rows) ? array_values(array_filter($rows, 'is_array')) : [];
    }

    /** @return array<string, mixed> */
    public static function normalizeMessage(array $m, string $sellerId): array
    {
        $from = is_array($m['from'] ?? null) ? (string) ($m['from']['user_id'] ?? '') : '';
        $to = is_array($m['to'] ?? null) ? (string) ($m['to']['user_id'] ?? '') : '';
        $date = is_array($m['message_date'] ?? null) ? $m['message_date'] : [];
        $moderation = is_array($m['message_moderation'] ?? null) ? $m['message_moderation'] : [];
        $attachments = is_array($m['message_attachments'] ?? null) ? $m['message_attachments'] : [];

        return [
            'id' => $m['id'] ?? null,
            'direction' => $from !== '' && $from === $sellerId ? 'seller' : 'buyer',
            'from_user_id' => $from !== '' ? $from : null,
            'to_user_id' => $to !== '' ? $to : null,
            'status' => $m['status'] ?? null,
            'text' => is_string($m['text'] ?? null) ? $m['text'] : (string) ($m['text']['plain'] ?? ''),
            'created' => $date['created'] ?? null,
            'available' => $date['available'] ?? null,
            'read' => $date['read'] ?? null,
            'moderation_status' => $moderation['status'] ?? null,
            'moderation_reason' => $moderation['reason'] ?? null,
            'attachments' => count($attachments),
            'conversation_id' => $m['conversation_id'] ?? null,
        ];
    }

    /**
     * Conversation summary of a GET /messages/packs/... answer.
     *
     * @return array<string, mixed>
     */
    public static function normalizeConversation(array $body, string $sellerId): array
    {
        $status = is_array($body['conversation_status'] ?? null) ? $body['conversation_status'] : [];
        $messages = array_map(static fn (array $m): array => self::normalizeMessage($m, $sellerId), self::rows($body, 'messages'));

        return [
            'paging' => $body['paging'] ?? null,
            'conversation_status' => $status === [] ? null : [
                'path' => $status['path'] ?? null,
                'status' => $status['status'] ?? null,
                'substatus' => $status['substatus'] ?? null,
                'claim_id' => $status['claim_id'] ?? null,
                'shipping_id' => $status['shipping_id'] ?? null,
            ],
            'messages' => $messages,
            'seller_max_message_length' => (int) ($body['seller_max_message_length'] ?? self::MAX_MESSAGE_LENGTH),
        ];
    }

    /** @return array{ok: true, text: string}|array{ok: false, error: string, message: string} */
    public static function validateAnswer(mixed $text, ?array $question): array
    {
        $text = self::cleanText($text);
        if ($text === '' || mb_strlen($text) > self::MAX_ANSWER_LENGTH) {
            return self::refuse('invalid_text', 'A resposta deve ter de 1 a ' . self::MAX_ANSWER_LENGTH . ' caracteres.');
        }
        if ($question === null) {
            return self::refuse('question_not_found', 'Pergunta não encontrada.');
        }
        if (empty($question['can_answer'])) {
            return self::refuse('not_unanswered', 'Só uma pergunta sem resposta (UNANSWERED) pode ser respondida; status atual: ' . ($question['status'] ?? 'desconhecido') . '.');
        }

        return ['ok' => true, 'text' => $text];
    }

    /**
     * @param list<string> $blocked ids already in the blocklist
     * @return array{ok: true}|array{ok: false, error: string, message: string}
     */
    public static function validateBlock(string $buyerId, string $sellerId, array $blocked): array
    {
        if (!self::validUserId($buyerId)) {
            return self::refuse('invalid_user_id', 'user_id do comprador inválido.');
        }
        if ($buyerId === $sellerId) {
            return self::refuse('cannot_block_self', 'O vendedor não pode bloquear a si mesmo.');
        }
        if (in_array($buyerId, $blocked, true)) {
            return self::refuse('already_blocked', 'Esse comprador já está bloqueado para perguntas.');
        }

        return ['ok' => true];
    }

    /** @param list<string> $blocked @return array{ok: true}|array{ok: false, error: string, message: string} */
    public static function validateUnblock(string $buyerId, array $blocked): array
    {
        if (!self::validUserId($buyerId)) {
            return self::refuse('invalid_user_id', 'user_id do comprador inválido.');
        }
        if (!in_array($buyerId, $blocked, true)) {
            return self::refuse('not_blocked', 'Esse comprador não está bloqueado para perguntas.');
        }

        return ['ok' => true];
    }

    /**
     * Validates a post-sale message and picks its route/recipient from the conversation read before.
     *
     * @param array<string, mixed> $conversation normalizeConversation() result
     * @return array{ok: true, text: string, path: string, to_user_id: string}|array{ok: false, error: string, message: string}
     */
    public static function validateMessage(mixed $text, array $conversation, string $packId, string $sellerId, string $siteHint = 'MLB'): array
    {
        $text = is_string($text) ? trim($text) : '';
        if ($text === '' || mb_strlen($text) > self::MAX_MESSAGE_LENGTH) {
            return self::refuse('invalid_text', 'A mensagem deve ter de 1 a ' . self::MAX_MESSAGE_LENGTH . ' caracteres.');
        }
        if (preg_match('/[\x00-\x08\x0B-\x1F\x{007F}-\x{009F}]|\r|\n/u', $text) === 1) {
            return self::refuse('invalid_text', 'A mensagem não pode ter quebra de linha nem caracteres de controle (o ML rejeita com 403).');
        }
        if (preg_match('/<(?![A-Za-z\/][^<>]*>)|<[A-Za-z\/][^<>]*$|<\/(?![A-Za-z])/u', $text) === 1) {
            return self::refuse('invalid_text', 'A mensagem tem etiqueta HTML incompleta (o ML rejeita com 403).');
        }
        $buyerMessages = array_values(array_filter($conversation['messages'] ?? [], static fn (array $m): bool => ($m['direction'] ?? '') === 'buyer'));
        if ($buyerMessages === []) {
            return self::refuse('no_buyer_message', 'O vendedor não pode iniciar a conversa: só responde depois de uma mensagem do comprador.');
        }
        $status = $conversation['conversation_status'] ?? null;
        if (is_array($status) && in_array(strtolower((string) ($status['status'] ?? '')), ['blocked', 'closed'], true)) {
            return self::refuse('conversation_blocked', 'A conversa está bloqueada (' . $status['status'] . '); o ML não aceita novas mensagens.');
        }
        $to = (string) ($buyerMessages[array_key_last($buyerMessages)]['from_user_id'] ?? '');
        if (!self::validUserId($to)) {
            $to = self::AGENT_IDS[strtoupper($siteHint)] ?? self::AGENT_IDS['MLB'];
        }
        $path = '/messages/packs/' . $packId . '/sellers/' . $sellerId;
        $conversationPath = is_array($status) ? (string) ($status['path'] ?? '') : '';
        if (preg_match('#/conversations/([A-Za-z0-9_-]{1,40})$#', $conversationPath, $m) === 1) {
            $path .= '/conversations/' . $m[1];
        }

        return ['ok' => true, 'text' => $text, 'path' => $path, 'to_user_id' => $to];
    }

    private static function cleanText(mixed $text): string
    {
        return is_string($text) ? trim(str_replace("\r\n", "\n", $text)) : '';
    }

    /** @return array{ok: false, error: string, message: string} */
    private static function refuse(string $error, string $message): array
    {
        return ['ok' => false, 'error' => $error, 'message' => $message];
    }
}
