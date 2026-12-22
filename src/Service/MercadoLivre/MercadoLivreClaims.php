<?php

declare(strict_types=1);

namespace ControleOnline\Service\MercadoLivre;

/**
 * Pure rules of the Mercado Livre claims (reclamações) and returns (devoluções)
 * (api-platform-integration#433, epic #415): normalization of claims, messages, evidences, resolutions and returns,
 * and validation of the seller writes. Nothing here talks to Mercado Livre.
 *
 * Official docs (developers.mercadolivre.com.br "Gerenciar reclamações", "Gerenciar mensagem de uma reclamação",
 * "Gerenciar evidências de reclamações", "Gerenciar resolução de reclamações", "Gerenciar devoluções"):
 * - the seller (player `respondent`) may only do what its `available_actions` list allows, and only on an `opened` claim;
 * - claim messages go to the complainant (`send_message_to_complainant`, stage claim) or the mediator
 *   (`send_message_to_mediator`, stage dispute);
 * - a partial refund must use one of the percentages of `partial-refund/available-offers` (never 100);
 * - a failed return review needs a reason of `returns/reasons?flow=seller_return_failed`, and SRF2/SRF4 need attachments.
 * Buyer personal data (name, document, e-mail, address) is never passed on.
 */
final class MercadoLivreClaims
{
    public const STATUSES = ['opened', 'closed'];
    public const TYPES = ['mediations', 'return', 'returns', 'fulfillment', 'ml_case', 'cancel_sale', 'cancel_purchase', 'change', 'service'];
    public const STAGES = ['claim', 'dispute', 'recontact', 'stale', 'none'];
    public const MAX_MESSAGE_LENGTH = 2000;
    public const SHIPPING_METHODS = ['mail', 'entrusted', 'personal_delivery', 'email'];
    public const RETURN_REVIEW_ATTACHMENT_REASONS = ['SRF2', 'SRF4'];

    public static function validId(mixed $id): bool
    {
        return (is_int($id) && $id > 0) || (is_string($id) && preg_match('/^[1-9]\d{0,19}$/', trim($id)) === 1);
    }

    /** @return list<array<string, mixed>> */
    public static function rows(mixed $body, string $key = ''): array
    {
        $rows = $key === '' ? $body : (is_array($body) ? ($body[$key] ?? []) : []);

        return is_array($rows) ? array_values(array_filter($rows, 'is_array')) : [];
    }

    /**
     * @param array<string, mixed> $claim GET /post-purchase/v1/claims/{id}
     * @return array<string, mixed>
     */
    public static function normalizeClaim(array $claim, string $sellerId): array
    {
        $players = self::rows($claim['players'] ?? []);
        $seller = null;
        $buyer = null;
        foreach ($players as $player) {
            $uid = (string) ($player['user_id'] ?? '');
            if ($seller === null && ($uid === $sellerId || (($player['role'] ?? '') === 'respondent' && ($player['type'] ?? '') === 'seller' && $sellerId === ''))) {
                $seller = $player;
            }
            if ($buyer === null && ($player['role'] ?? '') === 'complainant') {
                $buyer = $player;
            }
        }
        $actions = [];
        foreach (self::rows($seller['available_actions'] ?? []) as $action) {
            if (!empty($action['action'])) {
                $actions[] = ['action' => (string) $action['action'], 'mandatory' => (bool) ($action['mandatory'] ?? false), 'due_date' => $action['due_date'] ?? null];
            }
        }
        $resolution = is_array($claim['resolution'] ?? null) ? $claim['resolution'] : null;
        $related = is_array($claim['related_entities'] ?? null) ? array_values(array_map('strval', $claim['related_entities'])) : [];
        $reason = (string) ($claim['reason_id'] ?? '');

        return [
            'id' => isset($claim['id']) ? (string) $claim['id'] : null,
            'resource' => $claim['resource'] ?? null,
            'resource_id' => isset($claim['resource_id']) ? (string) $claim['resource_id'] : null,
            'status' => $claim['status'] ?? null,
            'type' => $claim['type'] ?? null,
            'stage' => $claim['stage'] ?? null,
            'parent_id' => isset($claim['parent_id']) ? (string) $claim['parent_id'] : null,
            'reason_id' => $reason !== '' ? $reason : null,
            'reason_group' => preg_match('/^(PNR|PDD|CS)/', $reason, $m) === 1 ? $m[1] : null,
            'fulfilled' => isset($claim['fulfilled']) ? (bool) $claim['fulfilled'] : null,
            'quantity_type' => $claim['quantity_type'] ?? null,
            'claimed_quantity' => isset($claim['claimed_quantity']) ? (int) $claim['claimed_quantity'] : null,
            'site_id' => $claim['site_id'] ?? null,
            'date_created' => $claim['date_created'] ?? null,
            'last_updated' => $claim['last_updated'] ?? null,
            'buyer_id' => $buyer !== null && isset($buyer['user_id']) ? (string) $buyer['user_id'] : null,
            'seller_is_party' => $seller !== null,
            'seller_actions' => $actions,
            'seller_mandatory_actions' => array_values(array_filter($actions, static fn (array $a): bool => $a['mandatory'])),
            'resolution' => $resolution === null ? null : [
                'reason' => $resolution['reason'] ?? null,
                'date_created' => $resolution['date_created'] ?? null,
                'benefited' => $resolution['benefited'] ?? [],
                'closed_by' => $resolution['closed_by'] ?? null,
                'applied_coverage' => $resolution['applied_coverage'] ?? null,
            ],
            'has_return' => in_array('return', $related, true),
            'related_entities' => $related,
        ];
    }

    /** @param array<string, mixed> $claim normalizeClaim() result */
    public static function can(array $claim, string ...$actions): bool
    {
        foreach ($claim['seller_actions'] ?? [] as $a) {
            if (in_array($a['action'], $actions, true)) {
                return true;
            }
        }

        return false;
    }

    /** @param array<string, mixed> $claim @return array<string, mixed> small before/after snapshot */
    public static function snapshot(array $claim): array
    {
        return [
            'status' => $claim['status'] ?? null,
            'stage' => $claim['stage'] ?? null,
            'type' => $claim['type'] ?? null,
            'last_updated' => $claim['last_updated'] ?? null,
            'seller_actions' => array_map(static fn (array $a): string => $a['action'], $claim['seller_actions'] ?? []),
            'resolution' => $claim['resolution'] ?? null,
        ];
    }

    /** @return array<string, mixed> */
    public static function normalizeClaimMessage(array $m): array
    {
        $moderation = is_array($m['message_moderation'] ?? null) ? $m['message_moderation'] : [];
        $attachments = [];
        foreach (self::rows($m['attachments'] ?? []) as $a) {
            $attachments[] = ['filename' => $a['filename'] ?? null, 'size' => $a['size'] ?? null, 'type' => $a['type'] ?? null];
        }

        return [
            'sender_role' => $m['sender_role'] ?? null,
            'receiver_role' => $m['receiver_role'] ?? null,
            'message' => (string) ($m['message'] ?? ''),
            'date_created' => $m['date_created'] ?? ($m['message_date'] ?? null),
            'date_read' => $m['date_read'] ?? null,
            'status' => $m['status'] ?? null,
            'stage' => $m['stage'] ?? null,
            'moderation_status' => $moderation['status'] ?? null,
            'moderation_reason' => $moderation['reason'] ?? null,
            'attachments' => $attachments,
            'hash' => $m['hash'] ?? null,
        ];
    }

    /** @return array<string, mixed> receiver name/document/e-mail are not passed on */
    public static function normalizeEvidence(array $e): array
    {
        $attachments = [];
        foreach (self::rows($e['attachments'] ?? []) as $a) {
            $attachments[] = ['filename' => $a['filename'] ?? null, 'size' => $a['size'] ?? null, 'type' => $a['type'] ?? null];
        }

        return [
            'type' => $e['type'] ?? null,
            'shipping_method' => $e['shipping_method'] ?? null,
            'shipping_company_name' => $e['shipping_company_name'] ?? null,
            'tracking_number' => $e['tracking_number'] ?? null,
            'date_shipped' => $e['date_shipped'] ?? null,
            'date_delivered' => $e['date_delivered'] ?? null,
            'handling_date' => $e['handling_date'] ?? null,
            'has_receiver_data' => ($e['receiver_name'] ?? null) !== null || ($e['receiver_id'] ?? null) !== null || ($e['receiver_email'] ?? null) !== null,
            'attachments' => $attachments,
        ];
    }

    /** @return array<string, mixed> */
    public static function normalizeExpectedResolution(array $r): array
    {
        $details = [];
        foreach (self::rows($r['details'] ?? ($r['detail'] ?? [])) as $d) {
            if (isset($d['key'])) {
                $details[(string) $d['key']] = $d['value'] ?? null;
            }
        }

        return [
            'player_role' => $r['player_role'] ?? null,
            'expected_resolution' => $r['expected_resolution'] ?? null,
            'status' => $r['status'] ?? null,
            'details' => $details,
            'date_created' => $r['date_created'] ?? null,
            'last_updated' => $r['last_updated'] ?? ($r['last_update'] ?? null),
        ];
    }

    /** @return array<string, mixed> */
    public static function normalizeOffers(array $body): array
    {
        $offers = [];
        foreach (self::rows($body['available_offers'] ?? []) as $o) {
            $offers[] = ['percentage' => (float) ($o['percentage'] ?? 0), 'amount' => isset($o['amount']) ? (float) $o['amount'] : null];
        }

        return [
            'currency_id' => $body['currency_id'] ?? null,
            'available_offers' => $offers,
            'recommendations' => array_map(static fn (array $r): array => ['percentage' => (float) ($r['percentage'] ?? 0), 'reason' => $r['reason'] ?? null, 'type' => $r['type'] ?? null], self::rows($body['recommendations'] ?? [])),
            'restrictions' => array_map(static fn (array $r): array => ['percentage' => (float) ($r['percentage'] ?? 0), 'reason' => $r['reason'] ?? null, 'type' => $r['type'] ?? null], self::rows($body['restrictions'] ?? [])),
        ];
    }

    /** @return array<string, mixed> shipping addresses of the return are reduced to the destination kind and city/state */
    public static function normalizeReturn(array $r): array
    {
        $shipments = [];
        foreach (self::rows($r['shipments'] ?? []) as $s) {
            $destination = is_array($s['destination'] ?? null) ? $s['destination'] : [];
            $address = is_array($destination['shipping_address'] ?? null) ? $destination['shipping_address'] : [];
            $shipments[] = [
                'shipment_id' => isset($s['shipment_id']) ? (string) $s['shipment_id'] : null,
                'status' => $s['status'] ?? null,
                'type' => $s['type'] ?? null,
                'tracking_number' => $s['tracking_number'] ?? null,
                'destination' => $destination['name'] ?? null,
                'destination_city' => is_array($address['city'] ?? null) ? ($address['city']['name'] ?? null) : null,
                'destination_state' => is_array($address['state'] ?? null) ? ($address['state']['name'] ?? null) : null,
            ];
        }
        $orders = [];
        foreach (self::rows($r['orders'] ?? []) as $o) {
            $orders[] = [
                'order_id' => isset($o['order_id']) ? (string) $o['order_id'] : null,
                'item_id' => $o['item_id'] ?? null,
                'variation_id' => $o['variation_id'] ?? null,
                'context_type' => $o['context_type'] ?? null,
                'total_quantity' => isset($o['total_quantity']) ? (int) $o['total_quantity'] : null,
                'return_quantity' => isset($o['return_quantity']) ? (int) $o['return_quantity'] : null,
            ];
        }
        $related = is_array($r['related_entities'] ?? null) ? array_values(array_map('strval', $r['related_entities'])) : [];

        return [
            'id' => isset($r['id']) ? (string) $r['id'] : null,
            'claim_id' => isset($r['claim_id']) ? (string) $r['claim_id'] : null,
            'status' => $r['status'] ?? null,
            'subtype' => $r['subtype'] ?? null,
            'status_money' => $r['status_money'] ?? null,
            'refund_at' => $r['refund_at'] ?? null,
            'resource_type' => $r['resource_type'] ?? null,
            'intermediate_check' => isset($r['intermediate_check']) ? (bool) $r['intermediate_check'] : null,
            'date_created' => $r['date_created'] ?? null,
            'date_closed' => $r['date_closed'] ?? null,
            'last_updated' => $r['last_updated'] ?? null,
            'shipments' => $shipments,
            'orders' => $orders,
            'related_entities' => $related,
            'has_review' => in_array('reviews', $related, true),
        ];
    }

    /** @return array<string, mixed> */
    public static function normalizeReview(array $r): array
    {
        $resourceReviews = [];
        foreach (self::rows($r['resource_reviews'] ?? []) as $x) {
            $resourceReviews[] = [
                'status' => $x['status'] ?? null,
                'product_condition' => $x['product_condition'] ?? null,
                'product_destination' => $x['product_destination'] ?? null,
                'reason_id' => $x['reason_id'] ?? null,
                'benefited' => $x['benefited'] ?? null,
                'seller_status' => $x['seller_status'] ?? null,
                'seller_reason' => $x['seller_reason'] ?? null,
                'missing_quantity' => $x['missing_quantity'] ?? null,
            ];
        }

        return ['resource' => $r['resource'] ?? null, 'resource_id' => isset($r['resource_id']) ? (string) $r['resource_id'] : null, 'method' => $r['method'] ?? null,
            'date_created' => $r['date_created'] ?? null, 'resource_reviews' => $resourceReviews];
    }

    /** @param array<string, mixed>|null $claim @return array{ok: true}|array{ok: false, error: string, message: string} */
    public static function validateActionable(?array $claim, string ...$actions): array
    {
        if ($claim === null || empty($claim['seller_is_party'])) {
            return self::refuse('claim_not_found', 'Reclamação não encontrada para este vendedor.');
        }
        if (($claim['status'] ?? '') !== 'opened') {
            return self::refuse('claim_closed', 'A reclamação está encerrada (status ' . ($claim['status'] ?? 'desconhecido') . '); o ML não aceita novas ações.');
        }
        if ($actions !== [] && !self::can($claim, ...$actions)) {
            $have = array_map(static fn (array $a): string => $a['action'], $claim['seller_actions'] ?? []);

            return self::refuse('action_not_available', 'A ação (' . implode(' ou ', $actions) . ') não está disponível ao vendedor agora; ações disponíveis: ' . ($have === [] ? 'nenhuma' : implode(', ', $have)) . '.');
        }

        return ['ok' => true];
    }

    /** @param array<string, mixed> $claim @return array{ok: true, text: string, receiver_role: string}|array{ok: false, error: string, message: string} */
    public static function validateMessage(mixed $text, mixed $receiverRole, array $claim): array
    {
        $role = is_string($receiverRole) ? strtolower(trim($receiverRole)) : '';
        if (!in_array($role, ['complainant', 'mediator'], true)) {
            return self::refuse('invalid_receiver', 'receiver_role deve ser complainant (comprador) ou mediator (mediador do ML).');
        }
        $text = is_string($text) ? trim(str_replace("\r\n", "\n", $text)) : '';
        if ($text === '' || mb_strlen($text) > self::MAX_MESSAGE_LENGTH) {
            return self::refuse('invalid_text', 'A mensagem deve ter de 1 a ' . self::MAX_MESSAGE_LENGTH . ' caracteres (limite conservador; a documentação do ML não informa o máximo).');
        }
        if (preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x{007F}-\x{009F}]/u', $text) === 1) {
            return self::refuse('invalid_text', 'A mensagem não pode ter caracteres de controle.');
        }
        $check = self::validateActionable($claim, $role === 'mediator' ? 'send_message_to_mediator' : 'send_message_to_complainant');
        if (!$check['ok']) {
            return $check;
        }

        return ['ok' => true, 'text' => $text, 'receiver_role' => $role];
    }

    /**
     * @param array<string, mixed> $offers normalizeOffers() result
     * @return array{ok: true, percentage: float}|array{ok: false, error: string, message: string}
     */
    public static function validatePartialRefund(mixed $percentage, array $offers): array
    {
        if (!is_int($percentage) && !is_float($percentage) && !(is_string($percentage) && is_numeric($percentage))) {
            return self::refuse('invalid_percentage', 'percentage deve ser um número (porcentagem do reembolso parcial).');
        }
        $percentage = (float) $percentage;
        if ($percentage <= 0 || $percentage >= 100) {
            return self::refuse('invalid_percentage', 'O reembolso parcial deve ser maior que 0 e menor que 100% (100% é o reembolso total).');
        }
        $allowed = array_map(static fn (array $o): float => $o['percentage'], $offers['available_offers'] ?? []);
        if (!in_array($percentage, $allowed, true)) {
            return self::refuse('percentage_not_offered', 'O ML só aceita as porcentagens oferecidas: ' . ($allowed === [] ? 'nenhuma disponível' : implode(', ', $allowed)) . '.');
        }
        foreach ($offers['restrictions'] ?? [] as $r) {
            if (($r['type'] ?? '') === 'minimum' && $percentage < $r['percentage']) {
                return self::refuse('percentage_below_minimum', 'O ML exige no mínimo ' . $r['percentage'] . '% (' . ($r['reason'] ?? 'restrição') . ').');
            }
        }

        return ['ok' => true, 'percentage' => $percentage];
    }

    /**
     * Shipping evidence (proof that the seller shipped) or a shipping promise; sent once and not editable.
     *
     * @param array<string, mixed> $input
     * @return array{ok: true, path: string, request: array<string, mixed>}|array{ok: false, error: string, message: string}
     */
    public static function validateEvidence(array $input, string $claimId): array
    {
        $type = (string) ($input['type'] ?? 'shipping_evidence');
        $attachments = $input['attachments'] ?? [];
        if (!is_array($attachments) || count($attachments) > 10 || array_filter($attachments, static fn (mixed $a): bool => !is_string($a) || preg_match('/^[A-Za-z0-9_.\-]{1,125}$/', $a) !== 1) !== []) {
            return self::refuse('invalid_attachments', 'attachments deve listar até 10 nomes de arquivo já enviados ao ML (letras, números, ponto, hífen e sublinhado).');
        }
        if ($type === 'handling_shipping_evidence') {
            $date = (string) ($input['handling_date'] ?? '');
            if (!self::validDate($date)) {
                return self::refuse('invalid_date', 'handling_date deve ser uma data (aaaa-MM-dd ou aaaa-MM-dd\'T\'HH:mm:ss.SSS±hhmm).');
            }

            return ['ok' => true, 'path' => '/post-purchase/v1/claims/' . $claimId . '/evidences', 'request' => ['type' => $type, 'handling_date' => $date]];
        }
        if ($type !== 'shipping_evidence') {
            return self::refuse('invalid_type', 'type deve ser shipping_evidence ou handling_shipping_evidence.');
        }
        $method = (string) ($input['shipping_method'] ?? '');
        if (!in_array($method, self::SHIPPING_METHODS, true)) {
            return self::refuse('invalid_shipping_method', 'shipping_method deve ser ' . implode(', ', self::SHIPPING_METHODS) . '.');
        }
        $request = ['type' => $type, 'shipping_method' => $method, 'attachments' => array_values($attachments)];
        $required = match ($method) {
            'mail' => ['shipping_company_name', 'date_shipped'],
            'entrusted' => ['shipping_company_name', 'date_shipped', 'destination_agency', 'receiver_name'],
            'email' => ['receiver_email', 'date_shipped'],
            default => [],
        };
        $optional = match ($method) {
            'mail' => ['tracking_number'],
            'entrusted' => ['receiver_id', 'tracking_number', 'date_delivered', 'receiver_email'],
            'email' => [],
            default => ['date_delivered'],
        };
        foreach ($required as $field) {
            $value = $input[$field] ?? null;
            if (!is_string($value) || trim($value) === '' || mb_strlen($value) > 200) {
                return self::refuse('invalid_' . $field, $field . ' é obrigatório para shipping_method=' . $method . ' (até 200 caracteres).');
            }
            $request[$field] = trim($value);
        }
        foreach ($optional as $field) {
            if (isset($input[$field]) && $input[$field] !== '') {
                if (!is_string($input[$field]) || mb_strlen($input[$field]) > 200) {
                    return self::refuse('invalid_' . $field, $field . ' inválido (texto de até 200 caracteres).');
                }
                $request[$field] = trim($input[$field]);
            }
        }
        foreach (['date_shipped', 'date_delivered'] as $field) {
            if (isset($request[$field]) && !self::validDate($request[$field])) {
                return self::refuse('invalid_date', $field . ' deve ser uma data (aaaa-MM-dd ou aaaa-MM-dd\'T\'HH:mm:ss.SSS±hhmm).');
            }
        }
        if (isset($request['receiver_email']) && filter_var($request['receiver_email'], FILTER_VALIDATE_EMAIL) === false) {
            return self::refuse('invalid_receiver_email', 'receiver_email inválido.');
        }

        return ['ok' => true, 'path' => '/post-purchase/v1/claims/' . $claimId . '/actions/evidences', 'request' => $request];
    }

    /**
     * @param array<string, mixed> $input
     * @param list<array<string, mixed>> $reasons returns/reasons?flow=seller_return_failed
     * @return array{ok: true, request: array<int|string, mixed>}|array{ok: false, error: string, message: string}
     */
    public static function validateReturnReview(array $input, array $reasons): array
    {
        $reason = $input['reason'] ?? null;
        if ($reason === null || $reason === '') {
            return ['ok' => true, 'request' => []];
        }
        if (!is_string($reason) || !in_array($reason, array_map(static fn (array $r): string => (string) ($r['id'] ?? ''), $reasons), true)) {
            return self::refuse('invalid_reason', 'reason inválido; use um id de returns/reasons (flow seller_return_failed), por exemplo SRF2.');
        }
        $message = $input['message'] ?? null;
        if (!is_string($message) || trim($message) === '' || mb_strlen(trim($message)) > self::MAX_MESSAGE_LENGTH) {
            return self::refuse('invalid_text', 'message é obrigatório na revisão com falha (1 a ' . self::MAX_MESSAGE_LENGTH . ' caracteres).');
        }
        $attachments = $input['attachments'] ?? [];
        if (!is_array($attachments) || count($attachments) > 10 || array_filter($attachments, static fn (mixed $a): bool => !is_string($a) || preg_match('/^[A-Za-z0-9_.\-]{1,125}$/', $a) !== 1) !== []) {
            return self::refuse('invalid_attachments', 'attachments deve listar até 10 nomes de arquivo já enviados ao ML.');
        }
        if (in_array($reason, self::RETURN_REVIEW_ATTACHMENT_REASONS, true) && $attachments === []) {
            return self::refuse('attachments_required', 'Os motivos SRF2 e SRF4 exigem evidência (attachments); o envio de arquivos não é oferecido por esta API.');
        }
        $item = ['reason' => $reason, 'message' => trim($message)];
        if ($attachments !== []) {
            $item['attachments'] = array_values($attachments);
        }
        if (isset($input['order_id'])) {
            if (!self::validId($input['order_id'])) {
                return self::refuse('invalid_order_id', 'order_id inválido.');
            }
            $item['order_id'] = (int) $input['order_id'];
        }

        return ['ok' => true, 'request' => [$item]];
    }

    private static function validDate(string $date): bool
    {
        return preg_match('/^\d{4}-\d{2}-\d{2}(T\d{2}:\d{2}:\d{2}(\.\d{1,3})?(Z|[+-]\d{2}:?\d{2})?)?$/', $date) === 1 && strtotime($date) !== false;
    }

    /** @return array{ok: false, error: string, message: string} */
    private static function refuse(string $error, string $message): array
    {
        return ['ok' => false, 'error' => $error, 'message' => $message];
    }
}
