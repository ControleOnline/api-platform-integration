<?php

declare(strict_types=1);

namespace ControleOnline\Service\MercadoLivre;

use ControleOnline\Entity\People;
use ControleOnline\Service\Client\MercadoLivreClient;
use Psr\Log\LoggerInterface;

/**
 * Orders, packs, payments, shipments/labels, feedback and billing of Mercado Livre for the API and the MCP tools
 * (api-platform-integration#434, epic #415). It only adds what the API did not expose yet: the orders sync, the label
 * cache/printing (MercadoLivreShippingService) and the order finance in invoices (#407, MercadoLivreOrderFinanceService)
 * stay where they are and are reused by the callers. Nothing is stored (no table): reads go live to Mercado Livre.
 *
 * Official endpoints (developers.mercadolivre.com.br "Gerencie vendas": Orders, Packs, Envios, Notas de Packs,
 * Pagamentos, Feedback de uma venda; "Relatórios de Pagamentos"):
 * - GET  /orders/{id}, /orders/{id}/discounts, /orders/{id}/shipments, /orders/{id}/feedback;  GET /packs/{id};
 * - GET  /shipments/{id} (header X-Format-New: true); GET /shipment_labels?shipment_ids=&response_type=pdf|zpl2;
 * - POST /orders/{id}/feedback {fulfilled, rating, message, reason, restock_item}; POST /feedback/{id}/reply {reply};
 * - GET|POST /packs/{id}/notes (header X-Public: true; body {note}, up to 300 characters);
 * - GET  /billing/integration/monthly/periods, /billing/integration/periods/key/{key}/group/ML/payment/details,
 *        /billing/integration/payment/{payment_id}/charges.
 * Mercado Livre has no public endpoint to cancel an order or to read a Mercado Pago payment with the seller token:
 * those are not offered. Writes read before, read after, answer before/after and log (no token, no buyer data).
 * Buyer personal data (name, document, e-mail, phone, address) is never passed on: only ids, status and amounts.
 */
final class MercadoLivreSalesApi
{
    public const RATINGS = ['positive', 'neutral', 'negative'];
    public const LABEL_TYPES = ['pdf', 'zpl2'];
    public const MAX_NOTE_LENGTH = 300;
    public const MAX_FEEDBACK_LENGTH = 160;
    public const MAX_LABEL_BYTES = 3_000_000;

    public function __construct(
        private readonly MercadoLivreClient $client,
        private readonly ?LoggerInterface $logger = null,
    ) {
    }

    public static function validId(mixed $id): bool
    {
        return (is_int($id) && $id > 0) || (is_string($id) && preg_match('/^[1-9]\d{0,19}$/', trim($id)) === 1);
    }

    // ---------------------------------------------------------------- orders

    /** Order without buyer data: status, cancel detail, items, payments, shipping/pack ids, feedback ids. @return array<string, mixed> */
    public function getOrder(People $provider, string $sellerId, string $orderId): array
    {
        $found = $this->fetchOrder($provider, $sellerId, $orderId);

        return isset($found['order']) ? ['success' => true, 'order' => $found['order']] : $found;
    }

    /** Payments of an order (amounts, fees, approval, method), with the totals. @return array<string, mixed> */
    public function getOrderPayments(People $provider, string $sellerId, string $orderId): array
    {
        $found = $this->fetchOrder($provider, $sellerId, $orderId);
        if (!isset($found['order'])) {
            return $found;
        }
        $order = $found['order'];
        $approved = array_filter($order['payments'], static fn (array $p): bool => ($p['status'] ?? '') === 'approved');

        return ['success' => true, 'order_id' => $order['id'], 'order_status' => $order['status'], 'currency_id' => $order['currency_id'], 'payments' => $order['payments'], 'summary' => [
            'payments' => count($order['payments']),
            'approved' => count($approved),
            'approved_total' => round(array_sum(array_map(static fn (array $p): float => (float) ($p['total_paid_amount'] ?? 0), $approved)), 2),
            'marketplace_fee' => round(array_sum(array_map(static fn (array $p): float => (float) ($p['marketplace_fee'] ?? 0), $approved)), 2),
            'order_total' => $order['total_amount'],
            'paid_amount' => $order['paid_amount'],
        ]];
    }

    /** Discounts (campaign, coupon, cashback) that reached the sale. @return array<string, mixed> */
    public function getOrderDiscounts(People $provider, string $sellerId, string $orderId): array
    {
        $found = $this->fetchOrder($provider, $sellerId, $orderId);
        if (!isset($found['order'])) {
            return $found;
        }
        $result = $this->send('GET', '/orders/' . $found['order']['id'] . '/discounts', [], null, $provider);
        if (!$result['ok']) {
            return $this->failure($result, 'get_order_discounts');
        }

        return ['success' => true, 'order_id' => $found['order']['id'], 'discounts' => self::rows($result['body'], 'details'), 'currency_id' => $result['body']['currency_id'] ?? $found['order']['currency_id']];
    }

    /** Shipment(s) of an order (ids and type: forward/return). @return array<string, mixed> */
    public function getOrderShipments(People $provider, string $sellerId, string $orderId): array
    {
        $found = $this->fetchOrder($provider, $sellerId, $orderId);
        if (!isset($found['order'])) {
            return $found;
        }
        $result = $this->send('GET', '/orders/' . $found['order']['id'] . '/shipments', [], null, $provider);
        if (!$result['ok']) {
            return $this->failure($result, 'get_order_shipments');
        }
        $body = $result['body'];
        $list = isset($body['id']) ? [$body] : self::rows($body);
        $shipments = array_map(static fn (array $s): array => array_filter(['id' => isset($s['id']) ? (string) $s['id'] : null, 'type' => $s['type'] ?? null, 'status' => $s['status'] ?? null], static fn (mixed $v): bool => $v !== null), $list);

        return ['success' => true, 'order_id' => $found['order']['id'], 'shipping_id' => $found['order']['shipping_id'], 'shipments' => array_values($shipments)];
    }

    // ----------------------------------------------------------------- packs

    /** Pack (cart) with the orders that share it and its shipment. @return array<string, mixed> */
    public function getPack(People $provider, string $sellerId, string $packId): array
    {
        $found = $this->fetchPack($provider, $sellerId, $packId);

        return isset($found['pack']) ? ['success' => true, 'pack' => $found['pack']] : $found;
    }

    /** Seller notes of a pack. @return array<string, mixed> */
    public function listPackNotes(People $provider, string $sellerId, string $packId): array
    {
        $found = $this->fetchPack($provider, $sellerId, $packId);
        if (!isset($found['pack'])) {
            return $found;
        }

        return ['success' => true, 'pack_id' => $found['pack']['id']] + $this->notes($provider, $found['pack']['id']);
    }

    /** Adds a private note to a pack. @return array<string, mixed> */
    public function addPackNote(People $provider, string $sellerId, string $packId, mixed $note): array
    {
        if (!is_string($note) || trim($note) === '' || mb_strlen(trim($note)) > self::MAX_NOTE_LENGTH) {
            return self::invalid('invalid_note', 'Informe a nota (até ' . self::MAX_NOTE_LENGTH . ' caracteres).');
        }
        $found = $this->fetchPack($provider, $sellerId, $packId);
        if (!isset($found['pack'])) {
            return $found;
        }
        $id = $found['pack']['id'];
        $before = $this->notes($provider, $id);
        $result = $this->send('POST', '/packs/' . $id . '/notes', [], ['note' => trim($note)], $provider, ['X-Public' => 'true']);
        if (!$result['ok']) {
            $this->log('add_pack_note', 'failed', $provider, $id, ['notes' => $before['count'] ?? null], ['note_length' => mb_strlen(trim($note))], null, $result['status']);

            return ['changed' => false, 'pack_id' => $id] + $this->failure($result, 'add_pack_note');
        }
        $after = $this->notes($provider, $id);
        $this->log('add_pack_note', 'changed', $provider, $id, ['notes' => $before['count'] ?? null], ['note_length' => mb_strlen(trim($note))], ['notes' => $after['count'] ?? null], $result['status']);

        return ['success' => true, 'changed' => true, 'pack_id' => $id, 'http_status' => $result['status'], 'before' => ['notes' => $before['count'] ?? null], 'after' => ['notes' => $after['count'] ?? null, 'created' => self::pick((array) ($result['body']['note'] ?? []), ['id', 'date_created', 'note', 'source_bu'])]];
    }

    // ------------------------------------------------------------- shipments

    /** Shipment: status, mode, tracking, dates and costs; the recipient address is reduced to city/state. @return array<string, mixed> */
    public function getShipment(People $provider, string $sellerId, string $shipmentId): array
    {
        $found = $this->fetchShipment($provider, $sellerId, $shipmentId);

        return isset($found['shipment']) ? ['success' => true, 'shipment' => $found['shipment']] : $found;
    }

    /**
     * Downloads the label (PDF or ZPL2) of one shipment of the seller. Mercado Livre moves the shipment to "printed"
     * when the label is downloaded, so this is a write: it answers the shipment before/after.
     *
     * @return array<string, mixed>
     */
    public function getShipmentLabel(People $provider, string $sellerId, string $shipmentId, mixed $responseType = 'pdf'): array
    {
        $type = strtolower(trim((string) ($responseType ?? 'pdf')));
        if (!in_array($type, self::LABEL_TYPES, true)) {
            return self::invalid('invalid_response_type', 'response_type inválido; use pdf ou zpl2.');
        }
        $found = $this->fetchShipment($provider, $sellerId, $shipmentId);
        if (!isset($found['shipment'])) {
            return $found;
        }
        $before = self::shipmentSnapshot($found['shipment']);
        if (!in_array($before['status'], ['ready_to_ship', 'shipped', 'handling', 'pending'], true) && $before['status'] !== null && $before['status'] !== '') {
            $this->log('get_shipment_label', 'refused', $provider, $found['shipment']['id'], $before, ['response_type' => $type], null, null, 'label_not_available');

            return ['success' => false, 'changed' => false, 'shipment_id' => $found['shipment']['id'], 'error' => 'label_not_available', 'message' => 'A etiqueta só fica disponível com o envio pronto para enviar (status ' . $before['status'] . ').', 'before' => $before];
        }
        $label = $this->client->getShipmentLabels([$found['shipment']['id']], $type, $provider);
        if (!is_array($label) || !isset($label['content'])) {
            $status = is_array($label) ? (int) ($label['status'] ?? 0) : 0;
            $this->log('get_shipment_label', 'failed', $provider, $found['shipment']['id'], $before, ['response_type' => $type], null, $status);

            return ['changed' => false, 'shipment_id' => $found['shipment']['id'], 'before' => $before] + MercadoLivreListingService::sanitizeError($status, is_array($label['body'] ?? null) ? $label['body'] : [], 'get_shipment_label');
        }
        $content = (string) $label['content'];
        $afterFound = $this->fetchShipment($provider, $sellerId, $shipmentId);
        $after = isset($afterFound['shipment']) ? self::shipmentSnapshot($afterFound['shipment']) : null;
        $this->log('get_shipment_label', 'changed', $provider, $found['shipment']['id'], $before, ['response_type' => $type, 'bytes' => strlen($content)], $after, 200);
        if (strlen($content) > self::MAX_LABEL_BYTES) {
            return ['success' => false, 'changed' => true, 'shipment_id' => $found['shipment']['id'], 'error' => 'label_too_large', 'message' => 'Etiqueta maior que o limite; imprima pelo painel.', 'before' => $before, 'after' => $after];
        }

        return ['success' => true, 'changed' => true, 'shipment_id' => $found['shipment']['id'], 'response_type' => $type, 'content_type' => (string) ($label['content_type'] ?? ''), 'bytes' => strlen($content), 'content_base64' => base64_encode($content), 'before' => $before, 'after' => $after];
    }

    // -------------------------------------------------------------- feedback

    /** Feedback given and received on an order. @return array<string, mixed> */
    public function getOrderFeedback(People $provider, string $sellerId, string $orderId): array
    {
        $found = $this->fetchOrder($provider, $sellerId, $orderId);
        if (!isset($found['order'])) {
            return $found;
        }

        return ['success' => true, 'order_id' => $found['order']['id']] + $this->feedback($provider, $found['order']['id']);
    }

    /** Seller feedback of an order (once only: Mercado Livre refuses a second one), so it needs confirm=true. @return array<string, mixed> */
    public function sendOrderFeedback(People $provider, string $sellerId, string $orderId, mixed $fulfilled, mixed $rating, mixed $message, mixed $reason, mixed $restockItem, bool $confirm): array
    {
        if (!is_bool($fulfilled)) {
            return self::invalid('invalid_fulfilled', 'fulfilled deve ser true ou false.');
        }
        $rating = is_string($rating) ? strtolower(trim($rating)) : '';
        if (!in_array($rating, self::RATINGS, true)) {
            return self::invalid('invalid_rating', 'rating inválido; use positive, neutral ou negative.');
        }
        if ($message !== null && (!is_string($message) || mb_strlen(trim($message)) > self::MAX_FEEDBACK_LENGTH)) {
            return self::invalid('invalid_message', 'message deve ter até ' . self::MAX_FEEDBACK_LENGTH . ' caracteres.');
        }
        if ($reason !== null && (!is_string($reason) || preg_match('/^[A-Z_]{3,60}$/', $reason) !== 1)) {
            return self::invalid('invalid_reason', 'reason inválido (ex.: OUT_OF_STOCK).');
        }
        if (!$fulfilled && ($reason === null)) {
            return self::invalid('invalid_reason', 'Venda não concretizada exige reason.');
        }
        if ($restockItem !== null && !is_bool($restockItem)) {
            return self::invalid('invalid_restock_item', 'restock_item deve ser true ou false.');
        }
        $found = $this->fetchOrder($provider, $sellerId, $orderId);
        if (!isset($found['order'])) {
            return $found;
        }
        $id = $found['order']['id'];
        $before = $this->feedback($provider, $id);
        if (!$confirm) {
            return ['success' => false, 'changed' => false, 'order_id' => $id, 'error' => 'confirmation_required', 'message' => 'O feedback só pode ser enviado uma vez: envie confirm=true depois de conferir.', 'before' => $before];
        }
        if (is_array($before['sale'] ?? null)) {
            $this->log('send_order_feedback', 'refused', $provider, $id, $before, [], null, null, 'feedback_exists');

            return ['success' => false, 'changed' => false, 'order_id' => $id, 'error' => 'feedback_exists', 'message' => 'O vendedor já enviou o feedback desta venda.', 'before' => $before];
        }
        $request = ['fulfilled' => $fulfilled, 'rating' => $rating];
        if ($message !== null && trim($message) !== '') {
            $request['message'] = trim($message);
        }
        if ($reason !== null) {
            $request['reason'] = $reason;
        }
        if ($restockItem !== null) {
            $request['restock_item'] = $restockItem;
        }
        $result = $this->send('POST', '/orders/' . $id . '/feedback', [], $request, $provider);
        if (!$result['ok']) {
            $this->log('send_order_feedback', 'failed', $provider, $id, $before, self::redact($request), null, $result['status']);

            return ['changed' => false, 'order_id' => $id, 'before' => $before] + $this->failure($result, 'send_order_feedback');
        }
        $after = $this->feedback($provider, $id);
        $this->log('send_order_feedback', 'changed', $provider, $id, $before, self::redact($request), $after, $result['status']);

        return ['success' => true, 'changed' => true, 'order_id' => $id, 'http_status' => $result['status'], 'before' => $before, 'after' => $after];
    }

    /** Public reply of the seller to the feedback received. @return array<string, mixed> */
    public function replyOrderFeedback(People $provider, string $sellerId, string $orderId, mixed $reply): array
    {
        if (!is_string($reply) || trim($reply) === '' || mb_strlen(trim($reply)) > self::MAX_FEEDBACK_LENGTH) {
            return self::invalid('invalid_reply', 'Informe a resposta (até ' . self::MAX_FEEDBACK_LENGTH . ' caracteres).');
        }
        $found = $this->fetchOrder($provider, $sellerId, $orderId);
        if (!isset($found['order'])) {
            return $found;
        }
        $id = $found['order']['id'];
        $before = $this->feedback($provider, $id);
        $feedbackId = $before['purchase']['id'] ?? null;
        if ($feedbackId === null || !self::validId($feedbackId)) {
            return ['success' => false, 'changed' => false, 'order_id' => $id, 'error' => 'feedback_not_found', 'message' => 'O comprador ainda não deixou feedback nesta venda.', 'before' => $before];
        }
        if (($before['purchase']['reply'] ?? null) !== null && $before['purchase']['reply'] !== '') {
            return ['success' => false, 'changed' => false, 'order_id' => $id, 'error' => 'reply_exists', 'message' => 'O feedback já tem resposta.', 'before' => $before];
        }
        $result = $this->send('POST', '/feedback/' . $feedbackId . '/reply', [], ['reply' => trim($reply)], $provider);
        if (!$result['ok']) {
            $this->log('reply_order_feedback', 'failed', $provider, $id, $before, ['reply_length' => mb_strlen(trim($reply))], null, $result['status']);

            return ['changed' => false, 'order_id' => $id, 'before' => $before] + $this->failure($result, 'reply_order_feedback');
        }
        $after = $this->feedback($provider, $id);
        $this->log('reply_order_feedback', 'changed', $provider, $id, $before, ['reply_length' => mb_strlen(trim($reply))], $after, $result['status']);

        return ['success' => true, 'changed' => true, 'order_id' => $id, 'http_status' => $result['status'], 'before' => $before, 'after' => $after];
    }

    // --------------------------------------------------------------- billing

    /** Monthly billing periods of Mercado Livre (what the seller owes/receives per period). @return array<string, mixed> */
    public function listBillingPeriods(People $provider, int $limit = 12, int $offset = 0): array
    {
        $limit = max(1, min(24, $limit));
        $offset = max(0, min(1000, $offset));
        $result = $this->send('GET', '/billing/integration/monthly/periods', ['group' => 'ML', 'document_type' => 'BILL', 'limit' => $limit, 'offset' => $offset], null, $provider);
        if (!$result['ok']) {
            return $this->failure($result, 'list_billing_periods');
        }
        $periods = array_map(static fn (array $p): array => self::pick($p, ['key', 'amount', 'unpaid_amount', 'expiration_date', 'period_status', 'document_status', 'period', 'document_info']), self::rows($result['body'], 'results'));

        return ['success' => true, 'periods' => $periods, 'paging' => ['limit' => $limit, 'offset' => $offset, 'total' => (int) ($result['body']['total'] ?? count($periods))]];
    }

    /** Payments (liberações/pagamentos) applied in a billing period. @return array<string, mixed> */
    public function getBillingPayments(People $provider, string $periodKey, int $limit = 50, int $offset = 0): array
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', trim($periodKey)) !== 1) {
            return self::invalid('invalid_period_key', 'period_key inválido; use AAAA-MM-DD (chave do período).');
        }
        $limit = max(1, min(200, $limit));
        $offset = max(0, min(10000, $offset));
        $result = $this->send('GET', '/billing/integration/periods/key/' . trim($periodKey) . '/group/ML/payment/details', ['limit' => $limit, 'offset' => $offset], null, $provider);
        if (!$result['ok']) {
            return $this->failure($result, 'get_billing_payments');
        }
        $payments = [];
        foreach (self::rows($result['body'], 'results') ?: self::rows($result['body'], 'payments') ?: self::rows($result['body']) as $row) {
            $info = is_array($row['payment_info'] ?? null) ? $row['payment_info'] : $row;
            $payments[] = self::pick($info, ['payment_id', 'credit_note_number', 'payment_date', 'payment_type', 'payment_method', 'payment_status', 'payment_amount', 'amount_in_this_period', 'amount_in_other_period', 'remaining_amount', 'return_amount']);
        }

        return ['success' => true, 'period_key' => trim($periodKey), 'payments' => $payments, 'paging' => ['limit' => $limit, 'offset' => $offset, 'total' => (int) ($result['body']['total'] ?? count($payments))]];
    }

    /** Charges and taxes a billing payment settled (conciliation). @return array<string, mixed> */
    public function getBillingPaymentCharges(People $provider, string $paymentId, int $limit = 100, int $offset = 0): array
    {
        if (preg_match('/^[A-Za-z0-9_-]{1,40}$/', trim($paymentId)) !== 1) {
            return self::invalid('invalid_payment_id', 'payment_id inválido.');
        }
        $limit = max(1, min(500, $limit));
        $offset = max(0, min(10000, $offset));
        $result = $this->send('GET', '/billing/integration/payment/' . trim($paymentId) . '/charges', ['limit' => $limit, 'offset' => $offset], null, $provider);
        if (!$result['ok']) {
            return $this->failure($result, 'get_billing_payment_charges');
        }
        $charges = [];
        foreach (self::rows($result['body'], 'payment_details') ?: self::rows($result['body'], 'results') as $row) {
            $charges[] = ['payment' => self::pick((array) ($row['payment_info'] ?? []), ['payment_id', 'payment_date', 'association_amount', 'payment_amount']), 'charge' => self::pick((array) ($row['charge_info'] ?? []), ['detail_id', 'detail_description', 'detail_date'])];
        }

        return ['success' => true, 'payment_id' => trim($paymentId), 'charges' => $charges, 'total_associated' => round(array_sum(array_map(static fn (array $c): float => (float) ($c['payment']['association_amount'] ?? 0), $charges)), 2)];
    }

    // --------------------------------------------------------------- helpers

    /** @return array{order: array<string, mixed>}|array<string, mixed> */
    private function fetchOrder(People $provider, string $sellerId, string $orderId): array
    {
        if (!self::validId($orderId)) {
            return self::invalid('invalid_order_id', 'order_id inválido.');
        }
        $result = $this->send('GET', '/orders/' . trim($orderId), [], null, $provider);
        if (!$result['ok']) {
            return $result['status'] === 404 ? ['success' => false, 'error' => 'order_not_found', 'message' => 'Pedido não encontrado.'] : $this->failure($result, 'get_order');
        }
        $sellerOfOrder = (string) ($result['body']['seller']['id'] ?? '');
        if ($sellerOfOrder !== '' && trim($sellerId) !== '' && $sellerOfOrder !== trim($sellerId)) {
            return ['success' => false, 'error' => 'order_not_found', 'message' => 'Pedido não encontrado.'];
        }

        return ['order' => self::normalizeOrder($result['body'])];
    }

    /** @return array{pack: array<string, mixed>}|array<string, mixed> */
    private function fetchPack(People $provider, string $sellerId, string $packId): array
    {
        if (!self::validId($packId)) {
            return self::invalid('invalid_pack_id', 'pack_id inválido.');
        }
        $result = $this->send('GET', '/packs/' . trim($packId), [], null, $provider);
        if (!$result['ok']) {
            return $result['status'] === 404 ? ['success' => false, 'error' => 'pack_not_found', 'message' => 'Pack não encontrado.'] : $this->failure($result, 'get_pack');
        }

        return ['pack' => self::normalizePack($result['body'], trim($packId))];
    }

    /** @return array{shipment: array<string, mixed>}|array<string, mixed> */
    private function fetchShipment(People $provider, string $sellerId, string $shipmentId): array
    {
        if (!self::validId($shipmentId)) {
            return self::invalid('invalid_shipment_id', 'shipment_id inválido.');
        }
        $result = $this->send('GET', '/shipments/' . trim($shipmentId), [], null, $provider, ['X-Format-New' => 'true']);
        if (!$result['ok']) {
            return $result['status'] === 404 ? ['success' => false, 'error' => 'shipment_not_found', 'message' => 'Envio não encontrado.'] : $this->failure($result, 'get_shipment');
        }
        $sender = (string) ($result['body']['sender_id'] ?? '');
        if ($sender !== '' && trim($sellerId) !== '' && $sender !== trim($sellerId)) {
            return ['success' => false, 'error' => 'shipment_not_found', 'message' => 'Envio não encontrado.'];
        }

        return ['shipment' => self::normalizeShipment($result['body'])];
    }

    /** @return array<string, mixed> */
    private function feedback(People $provider, string $orderId): array
    {
        $result = $this->send('GET', '/orders/' . $orderId . '/feedback', [], null, $provider);
        if (!$result['ok']) {
            return ['sale' => null, 'purchase' => null, 'available' => false];
        }
        $pick = static fn (mixed $f): ?array => is_array($f) ? self::pick($f, ['id', 'rating', 'fulfilled', 'message', 'reason', 'reply', 'restock_item', 'date_created', 'visibility_date', 'status', 'role']) : null;

        return ['available' => true, 'sale' => $pick($result['body']['sale'] ?? null), 'purchase' => $pick($result['body']['purchase'] ?? null)];
    }

    /** @return array<string, mixed> */
    private function notes(People $provider, string $packId): array
    {
        $result = $this->send('GET', '/packs/' . $packId . '/notes', [], null, $provider, ['X-Public' => 'true']);
        if (!$result['ok']) {
            return ['notes' => [], 'count' => null, 'available' => false];
        }
        $rows = self::rows($result['body'], 'notes') ?: self::rows($result['body']);
        $notes = array_map(static fn (array $n): array => self::pick($n, ['id', 'date_created', 'date_last_updated', 'note', 'source_bu']), $rows);

        return ['notes' => $notes, 'count' => count($notes), 'available' => true];
    }

    /** @param array<string, mixed> $order @return array<string, mixed> */
    public static function normalizeOrder(array $order): array
    {
        $items = [];
        foreach (self::rows($order, 'order_items') as $line) {
            $item = is_array($line['item'] ?? null) ? $line['item'] : [];
            $items[] = ['item_id' => $item['id'] ?? null, 'title' => $item['title'] ?? null, 'seller_sku' => $item['seller_sku'] ?? ($item['seller_custom_field'] ?? null), 'variation_id' => $item['variation_id'] ?? null,
                'quantity' => $line['quantity'] ?? null, 'unit_price' => $line['unit_price'] ?? null, 'full_unit_price' => $line['full_unit_price'] ?? null, 'sale_fee' => $line['sale_fee'] ?? null, 'listing_type_id' => $line['listing_type_id'] ?? null];
        }
        $cancel = is_array($order['cancel_detail'] ?? null) ? self::pick($order['cancel_detail'], ['group', 'code', 'description', 'requested_by', 'date', 'application_id']) : null;
        $shipping = $order['shipping'] ?? null;
        $shippingId = is_array($shipping) ? ($shipping['id'] ?? null) : $shipping;
        $feedback = is_array($order['feedback'] ?? null) ? $order['feedback'] : [];

        return [
            'id' => (string) ($order['id'] ?? ''),
            'status' => $order['status'] ?? null,
            'status_detail' => $order['status_detail'] ?? null,
            'date_created' => $order['date_created'] ?? null,
            'date_closed' => $order['date_closed'] ?? null,
            'last_updated' => $order['last_updated'] ?? null,
            'expiration_date' => $order['expiration_date'] ?? null,
            'currency_id' => $order['currency_id'] ?? null,
            'total_amount' => $order['total_amount'] ?? null,
            'paid_amount' => $order['paid_amount'] ?? null,
            'pack_id' => isset($order['pack_id']) ? (string) $order['pack_id'] : null,
            'shipping_id' => $shippingId !== null ? (string) $shippingId : null,
            'buyer_id' => isset($order['buyer']['id']) ? (string) $order['buyer']['id'] : null,
            'seller_id' => isset($order['seller']['id']) ? (string) $order['seller']['id'] : null,
            'tags' => is_array($order['tags'] ?? null) ? array_values($order['tags']) : [],
            'fulfilled' => $order['fulfilled'] ?? null,
            'items' => $items,
            'payments' => array_map(self::normalizePayment(...), self::rows($order, 'payments')),
            'cancel_detail' => $cancel,
            'feedback' => ['seller' => self::feedbackId($feedback['seller'] ?? null), 'buyer' => self::feedbackId($feedback['buyer'] ?? null)],
        ];
    }

    private static function feedbackId(mixed $value): ?string
    {
        $id = is_array($value) ? ($value['id'] ?? null) : $value;

        return $id === null ? null : (string) $id;
    }

    /** @param array<string, mixed> $payment @return array<string, mixed> */
    public static function normalizePayment(array $payment): array
    {
        return self::pick($payment, ['id', 'status', 'status_detail', 'payment_type', 'payment_method_id', 'installments', 'currency_id', 'transaction_amount', 'taxes_amount', 'shipping_cost', 'total_paid_amount', 'overpaid_amount', 'coupon_amount', 'marketplace_fee', 'date_approved', 'date_created', 'date_last_modified', 'operation_type'], true);
    }

    /** @param array<string, mixed> $pack @return array<string, mixed> */
    public static function normalizePack(array $pack, string $fallbackId): array
    {
        $orders = array_values(array_filter(array_map(static fn (array $o): ?string => isset($o['id']) ? (string) $o['id'] : null, self::rows($pack, 'orders'))));
        $shipment = $pack['shipment'] ?? null;
        $shipmentId = is_array($shipment) ? ($shipment['id'] ?? null) : $shipment;

        return ['id' => (string) ($pack['id'] ?? $fallbackId), 'status' => $pack['status'] ?? null, 'status_detail' => $pack['status_detail'] ?? null, 'date_created' => $pack['date_created'] ?? null, 'last_updated' => $pack['last_updated'] ?? null,
            'order_ids' => $orders, 'shipment_id' => $shipmentId !== null ? (string) $shipmentId : null, 'family_pack_id' => isset($pack['family_pack_id']) ? (string) $pack['family_pack_id'] : null];
    }

    /** @param array<string, mixed> $shipment @return array<string, mixed> */
    public static function normalizeShipment(array $shipment): array
    {
        $option = is_array($shipment['shipping_option'] ?? null) ? $shipment['shipping_option'] : [];
        $lead = is_array($shipment['lead_time'] ?? null) ? $shipment['lead_time'] : [];
        $costs = is_array($shipment['cost_components'] ?? null) ? $shipment['cost_components'] : [];
        $recipient = is_array($shipment['destination']['shipping_address'] ?? null) ? $shipment['destination']['shipping_address'] : (is_array($shipment['receiver_address'] ?? null) ? $shipment['receiver_address'] : []);
        $estimated = is_array($option['estimated_delivery_final'] ?? null) ? ($option['estimated_delivery_final']['date'] ?? null) : null;

        return [
            'id' => (string) ($shipment['id'] ?? ''),
            'status' => $shipment['status'] ?? null,
            'substatus' => $shipment['substatus'] ?? null,
            'mode' => $shipment['mode'] ?? ($lead['shipping_method']['type'] ?? null),
            'logistic_type' => $shipment['logistic_type'] ?? ($shipment['logistic']['type'] ?? null),
            'tracking_number' => $shipment['tracking_number'] ?? null,
            'tracking_method' => $shipment['tracking_method'] ?? null,
            'order_id' => isset($shipment['order_id']) ? (string) $shipment['order_id'] : null,
            'sender_id' => isset($shipment['sender_id']) ? (string) $shipment['sender_id'] : null,
            'date_created' => $shipment['date_created'] ?? null,
            'last_updated' => $shipment['last_updated'] ?? null,
            'handling_limit' => $shipment['shipping_option']['estimated_handling_limit']['date'] ?? ($shipment['lead_time']['estimated_handling_limit']['date'] ?? null),
            'estimated_delivery' => $estimated ?? ($lead['estimated_delivery_final']['date'] ?? null),
            'costs' => ['shipping_cost' => $option['cost'] ?? ($lead['cost'] ?? null), 'list_cost' => $option['list_cost'] ?? ($lead['list_cost'] ?? null), 'currency_id' => $option['currency_id'] ?? ($lead['currency_id'] ?? null), 'seller_cost' => $costs['sender'] ?? ($costs['seller'] ?? null)],
            'destination' => array_filter(['city' => $recipient['city']['name'] ?? null, 'state' => $recipient['state']['name'] ?? ($recipient['state']['id'] ?? null), 'zip_code' => $recipient['zip_code'] ?? null], static fn (mixed $v): bool => $v !== null),
        ];
    }

    /** @param array<string, mixed> $shipment @return array<string, mixed> */
    private static function shipmentSnapshot(array $shipment): array
    {
        return ['id' => $shipment['id'], 'status' => $shipment['status'], 'substatus' => $shipment['substatus'], 'tracking_number' => $shipment['tracking_number'], 'last_updated' => $shipment['last_updated']];
    }

    /** @param array<string, mixed> $row @param list<string> $keys @return array<string, mixed> */
    private static function pick(array $row, array $keys, bool $stringId = false): array
    {
        $out = array_intersect_key($row, array_flip($keys));
        if ($stringId && isset($out['id'])) {
            $out['id'] = (string) $out['id'];
        }

        return $out;
    }

    /** @return list<array<string, mixed>> */
    private static function rows(mixed $body, string $key = ''): array
    {
        $rows = $key === '' ? $body : (is_array($body) ? ($body[$key] ?? []) : []);

        return is_array($rows) ? array_values(array_filter($rows, 'is_array')) : [];
    }

    /** Free text of the seller is not logged. @param array<string, mixed> $request @return array<string, mixed> */
    private static function redact(array $request): array
    {
        foreach (['message', 'reply', 'note'] as $field) {
            if (isset($request[$field])) {
                $request[$field . '_length'] = mb_strlen((string) $request[$field]);
                unset($request[$field]);
            }
        }

        return $request;
    }

    /**
     * @param array<string, scalar> $query
     * @param array<int|string, mixed>|null $json
     * @param array<string, string> $headers
     * @return array{ok: bool, status: int, body: array<int|string, mixed>}
     */
    private function send(string $method, string $path, array $query, ?array $json, People $provider, array $headers = []): array
    {
        $response = $this->client->sendCommunication($method, $path, $query, $json, $provider, $headers);
        $status = (int) ($response['status'] ?? 0);

        return ['ok' => $status >= 200 && $status < 300, 'status' => $status, 'body' => is_array($response['body'] ?? null) ? $response['body'] : []];
    }

    /** @param array{status: int, body: array<int|string, mixed>} $result @return array<string, mixed> */
    private function failure(array $result, string $operation): array
    {
        $this->logger?->warning('Mercado Livre sales failed', ['operation' => $operation, 'http_status' => $result['status']]);

        return MercadoLivreListingService::sanitizeError($result['status'], $result['body'], $operation);
    }

    private static function invalid(string $error, string $message): array
    {
        return ['success' => false, 'error' => $error, 'message' => $message];
    }

    /** @param array<string, mixed>|null $before @param array<int|string, mixed> $request @param array<string, mixed>|null $after */
    private function log(string $operation, string $outcome, People $provider, ?string $resource, ?array $before, array $request, ?array $after, ?int $httpStatus = null, ?string $reason = null): void
    {
        $this->logger?->info('Mercado Livre sales ' . $operation . ' ' . $outcome, [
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
