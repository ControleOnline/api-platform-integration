<?php

declare(strict_types=1);

namespace ControleOnline\Service\MercadoLivre;

/**
 * Pure rules of the Mercado Livre notifications (webhooks) (api-platform-integration#436, epic #415). Nothing here talks to
 * Mercado Livre or to the database.
 *
 * Official docs (developers.mercadolivre.com.br "Notificações"): the application receives a POST with
 * {_id|id, resource, user_id, topic, actions?, application_id, attempts, sent, received} and must answer HTTP 200 within
 * 500 ms or the notification is sent again for 1 hour (8 attempts) and then goes to GET /missed_feeds?app_id= (kept 2 days).
 * Topics are chosen in the application panel (developers.mercadolivre.com.br > Minhas aplicações > Editar > Tópicos): there is
 * NO endpoint to subscribe/unsubscribe topics, so the topic management is documented here and never automated.
 *
 * Idempotency: a retry repeats the notification `_id`/`id`; older topics (orders_v2, items, shipments...) have no id, then the key
 * is topic + resource + actions + `received` (the moment of the event, which a retry keeps; `sent` changes at each attempt).
 * Two different changes of the same order therefore have different keys and none is dropped.
 */
final class MercadoLivreNotifications
{
    public const QUEUE = 'WebhookCapture';
    public const PROVIDER = 'MercadoLivre';

    /** The notification is read in the API and the local copy is refreshed (item, order, shipment). */
    public const SYNC = 'sync';
    /** Something the seller may have to answer or decide (question, message, claim, promotion candidate). */
    public const ATTENTION = 'attention';
    /** Informational: the resource is read to confirm it and recorded in the feed. */
    public const INFO = 'info';
    /** Topic of another vertical (real estate, vehicles) or without a seller use here: archived only. */
    public const ARCHIVE = 'archive';

    /**
     * topic => group, handling, label (pt-BR), resource (what the resource id means), tool (MCP tool that reads the news),
     * recommended (subscribe it in the panel for a marketplace seller).
     *
     * @var array<string, array{group: string, handling: string, label: string, resource: string, tool: ?string, recommended: bool, existing?: bool}>
     */
    public const TOPICS = [
        'orders_v2' => ['group' => 'Vendas', 'handling' => self::SYNC, 'label' => 'Pedidos criados ou alterados', 'resource' => 'order', 'tool' => 'mercadolivre_get_order', 'recommended' => true, 'existing' => true],
        'orders_feedback' => ['group' => 'Vendas', 'handling' => self::SYNC, 'label' => 'Avaliação de uma venda', 'resource' => 'order', 'tool' => 'mercadolivre_get_order_feedback', 'recommended' => true],
        'payments' => ['group' => 'Vendas', 'handling' => self::SYNC, 'label' => 'Pagamento criado ou com status alterado', 'resource' => 'payment', 'tool' => 'mercadolivre_get_order_payments', 'recommended' => true],
        'shipments' => ['group' => 'Envios', 'handling' => self::SYNC, 'label' => 'Envio criado ou alterado', 'resource' => 'shipment', 'tool' => 'mercadolivre_get_shipment', 'recommended' => true, 'existing' => true],
        'flex-handshakes' => ['group' => 'Envios', 'handling' => self::SYNC, 'label' => 'Transferência de pacote do Flex', 'resource' => 'shipment', 'tool' => 'mercadolivre_get_shipment', 'recommended' => false],
        'fbm_stock_operations' => ['group' => 'Full', 'handling' => self::INFO, 'label' => 'Operação de estoque do Full', 'resource' => 'full_operation', 'tool' => 'mercadolivre_get_full_operation', 'recommended' => true],
        'stock-locations' => ['group' => 'Full', 'handling' => self::INFO, 'label' => 'Estoque de um produto de usuário alterado', 'resource' => 'user_product', 'tool' => 'mercadolivre_get_full_stock', 'recommended' => false],
        'items' => ['group' => 'Anúncios', 'handling' => self::SYNC, 'label' => 'Anúncio alterado', 'resource' => 'item', 'tool' => 'mercadolivre_get_item', 'recommended' => true, 'existing' => true],
        'items_prices' => ['group' => 'Anúncios', 'handling' => self::SYNC, 'label' => 'Preço de um anúncio criado, alterado ou removido', 'resource' => 'item', 'tool' => 'mercadolivre_get_item', 'recommended' => true],
        'price_suggestion' => ['group' => 'Anúncios', 'handling' => self::SYNC, 'label' => 'Sugestão de preço', 'resource' => 'item', 'tool' => 'mercadolivre_get_pricing_automation', 'recommended' => false],
        'catalog_item_competition_status' => ['group' => 'Anúncios', 'handling' => self::SYNC, 'label' => 'Disputa do catálogo (ganhando/perdendo)', 'resource' => 'item', 'tool' => 'mercadolivre_get_price_to_win', 'recommended' => true],
        'catalog_suggestions' => ['group' => 'Anúncios', 'handling' => self::INFO, 'label' => 'Sugestão de produto para o catálogo (Brand Central)', 'resource' => 'catalog_suggestion', 'tool' => null, 'recommended' => false],
        'user_products' => ['group' => 'Anúncios', 'handling' => self::INFO, 'label' => 'Produto de usuário criado, alterado ou removido', 'resource' => 'user_product', 'tool' => null, 'recommended' => false],
        'user_products_families' => ['group' => 'Anúncios', 'handling' => self::INFO, 'label' => 'Família de produtos de usuário', 'resource' => 'family', 'tool' => null, 'recommended' => false],
        'questions' => ['group' => 'Atendimento', 'handling' => self::ATTENTION, 'label' => 'Pergunta feita ou respondida', 'resource' => 'question', 'tool' => 'mercadolivre_get_question', 'recommended' => true],
        'messages' => ['group' => 'Atendimento', 'handling' => self::ATTENTION, 'label' => 'Mensagem pós-venda recebida ou lida', 'resource' => 'message', 'tool' => 'mercadolivre_list_unread_messages', 'recommended' => true],
        'post_purchase' => ['group' => 'Atendimento', 'handling' => self::ATTENTION, 'label' => 'Reclamação (claims) ou ação em reclamação (claims_actions)', 'resource' => 'claim', 'tool' => 'mercadolivre_get_claim', 'recommended' => true],
        'public_candidates' => ['group' => 'Promoções', 'handling' => self::ATTENTION, 'label' => 'Anúncio candidato a uma promoção', 'resource' => 'promotion_candidate', 'tool' => 'mercadolivre_get_item_promotions', 'recommended' => true],
        'public_offers' => ['group' => 'Promoções', 'handling' => self::INFO, 'label' => 'Oferta de promoção criada ou com status alterado', 'resource' => 'promotion_offer', 'tool' => 'mercadolivre_get_item_promotions', 'recommended' => true],
        'invoices' => ['group' => 'Faturamento', 'handling' => self::INFO, 'label' => 'Nota fiscal do Faturador Mercado Livre', 'resource' => 'invoice', 'tool' => null, 'recommended' => false],
        'vis_leads' => ['group' => 'Outros mercados', 'handling' => self::ARCHIVE, 'label' => 'Leads de imóveis e veículos', 'resource' => 'lead', 'tool' => null, 'recommended' => false],
        'leads-credits' => ['group' => 'Outros mercados', 'handling' => self::ARCHIVE, 'label' => 'Crédito de veículos e imóveis', 'resource' => 'credit', 'tool' => null, 'recommended' => false],
        'quotations' => ['group' => 'Outros mercados', 'handling' => self::ARCHIVE, 'label' => 'Cotações (descontinuado em 13/08/2026; use vis_leads)', 'resource' => 'lead', 'tool' => null, 'recommended' => false],
    ];

    /** Names the notifications use that differ from the canonical topic. */
    public const ALIASES = [
        'orders' => 'orders_v2',
        'order' => 'orders_v2',
        'item' => 'items',
        'shipment' => 'shipments',
        'stock-location' => 'stock-locations',
        'stock_locations' => 'stock-locations',
        'flex_handshakes' => 'flex-handshakes',
        'leads_credits' => 'leads-credits',
        'catalog_item_competition' => 'catalog_item_competition_status',
        'claims' => 'post_purchase',
        'claims_actions' => 'post_purchase',
        'question' => 'questions',
        'message' => 'messages',
        'payment' => 'payments',
        'invoice' => 'invoices',
        'fbm-stock-operations' => 'fbm_stock_operations',
    ];

    /** What the seller has to do in the Mercado Livre panel (it cannot be automated: there is no endpoint for the topics). */
    public const GUIDE = [
        'where' => 'developers.mercadolivre.com.br > Minhas aplicações > (aplicação) > Editar > Notificações',
        'callback' => 'URL de retorno de chamada (Callback URL): a mesma do campo "webhook.url" da integração do Mercado Livre',
        'answer' => 'A API responde HTTP 200 e grava o evento na fila de integração; o Mercado Livre exige resposta em até 500 ms e reenvia por 1 hora (8 tentativas)',
        'missed_feeds' => 'GET /missed_feeds?app_id= guarda por 2 dias o que não recebeu 200; mercadolivre_reprocess_missed_feeds repassa cada item pela mesma fila, sem duplicar',
        'subscribe' => 'A inscrição nos tópicos só se faz no painel do Mercado Livre (não há endpoint): marque os tópicos com recommended=true',
    ];

    public static function canonicalTopic(mixed $topic): string
    {
        $topic = strtolower(trim((string) $topic));

        return self::ALIASES[$topic] ?? $topic;
    }

    /** @return array{group: string, handling: string, label: string, resource: string, tool: ?string, recommended: bool, existing?: bool}|null */
    public static function definition(string $topic): ?array
    {
        return self::TOPICS[self::canonicalTopic($topic)] ?? null;
    }

    public static function handling(string $topic): string
    {
        return self::definition($topic)['handling'] ?? self::ARCHIVE;
    }

    /**
     * Notification body as the Mercado Livre sends it, in one shape.
     *
     * @param array<string, mixed> $payload
     * @param array<string, mixed> $webhook the "__webhook" meta stored with the capture (optional)
     * @return array{topic: string, raw_topic: string, resource: string, user_id: string, application_id: string, actions: list<string>, attempts: int, notification_id: ?string, sent: ?string, received: ?string, key: string}
     */
    public static function parse(array $payload, array $webhook = []): array
    {
        $rawTopic = strtolower(trim((string) ($payload['topic'] ?? $webhook['event_type'] ?? '')));
        $actions = [];
        foreach ((array) ($payload['actions'] ?? []) as $action) {
            $action = strtolower(trim((string) $action));
            if ($action !== '' && !in_array($action, $actions, true)) {
                $actions[] = $action;
            }
        }
        sort($actions);
        // "claims" / "claims_actions" arrive as topic post_purchase + action; the old topic names carry the action in the name.
        if (in_array($rawTopic, ['claims', 'claims_actions'], true) && !in_array($rawTopic, $actions, true)) {
            $actions[] = $rawTopic;
        }
        $id = trim((string) ($payload['_id'] ?? $payload['id'] ?? ''));
        $sent = self::text($payload['sent'] ?? null);
        $received = self::text($payload['received'] ?? $payload['recieved'] ?? null);
        $topic = self::canonicalTopic($rawTopic);
        $resource = trim((string) ($payload['resource'] ?? $webhook['resource'] ?? ''));
        $userId = trim((string) ($payload['user_id'] ?? ''));

        return [
            'topic' => $topic,
            'raw_topic' => $rawTopic,
            'resource' => $resource,
            'user_id' => $userId,
            'application_id' => trim((string) ($payload['application_id'] ?? '')),
            'actions' => $actions,
            'attempts' => max(0, (int) ($payload['attempts'] ?? 0)),
            'notification_id' => $id !== '' ? $id : null,
            'sent' => $sent,
            'received' => $received,
            'key' => self::key($topic, $resource, $userId, $actions, $id, $received ?? $sent),
        ];
    }

    /**
     * Idempotency key of a notification: the notification id when it has one, otherwise topic + resource + user + actions +
     * the moment of the event (not the attempt).
     *
     * @param list<string> $actions
     */
    public static function key(string $topic, string $resource, string $userId, array $actions, string $notificationId = '', ?string $moment = null): string
    {
        if ($notificationId !== '') {
            return 'mercadolivre:' . $notificationId;
        }

        return 'mercadolivre:' . hash('sha256', implode('|', [$topic, $resource, $userId, implode(',', $actions), (string) $moment]));
    }

    /**
     * The id a resource points at, by kind: item, order, payment, shipment, claim, question, message, full_operation,
     * user_product, promotion_offer, promotion_candidate, invoice. Null when the resource does not carry one.
     *
     * @return array{type: string, id: string, item_id?: string}|null
     */
    public static function resourceRef(string $topic, string $resource): ?array
    {
        $definition = self::definition($topic);
        $type = $definition['resource'] ?? null;
        $resource = trim($resource);
        if ($type === null || $resource === '') {
            return null;
        }
        $patterns = [
            'item' => '#(?:^|/)items/([A-Za-z]{3}\d{6,20})(?:/|$)#',
            'order' => '#(?:^|/)orders/(\d{1,20})(?:/|$)#',
            'payment' => '#(?:^|/)collections/(\d{1,20})(?:/|$)#',
            'shipment' => '#(?:^|/)shipments/(\d{1,20})(?:/|$)#',
            'claim' => '#(?:^|/)claims/(\d{1,20})(?:/|$)#',
            'question' => '#(?:^|/)questions/(\d{1,20})(?:/|$)#',
            'message' => '#^/?(?:messages/)?([A-Za-z0-9_-]{8,64})$#',
            'full_operation' => '#(?:^|/)operations/(\d{1,20})(?:/|$)#',
            'user_product' => '#(?:^|/)user-products/([A-Za-z]{1,5}\d{1,12})(?:/|$)#',
            'promotion_offer' => '#(?:^|/)offers/([A-Za-z0-9_-]{1,64})(?:/|$)#',
            'promotion_candidate' => '#(?:^|/)candidates/((?:CANDIDATE-)?[A-Za-z0-9_-]{1,80})(?:/|$)#',
            'invoice' => '#(?:^|/)invoices/(\d{1,20})(?:/|$)#',
        ];
        if (!isset($patterns[$type]) || preg_match($patterns[$type], $resource, $m) !== 1) {
            return null;
        }
        $ref = ['type' => $type, 'id' => $m[1]];
        if ($type === 'promotion_candidate' && preg_match('/^CANDIDATE-([A-Z]{3}\d{6,20})-/', $m[1], $c) === 1) {
            $ref['item_id'] = $c[1];
        }

        return $ref;
    }

    /** @param array<string, mixed> $note parse() result */
    public static function isValid(array $note): bool
    {
        return $note['topic'] !== '' && $note['resource'] !== '';
    }

    private static function text(mixed $value): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }
}
