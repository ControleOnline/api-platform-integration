<?php

declare(strict_types=1);

namespace ControleOnline\Service\MercadoLivre;

use ControleOnline\Entity\People;
use ControleOnline\Service\Client\MercadoLivreClient;
use Psr\Log\LoggerInterface;

/**
 * Claims (reclamações) and returns (devoluções) of Mercado Livre for the API and the MCP tools
 * (api-platform-integration#433, epic #415). Nothing is stored: reads go live to Mercado Livre (the webhook capture
 * already archives the `claims`/`claims_actions` notifications in the integration table, without an importer) and no
 * table is created.
 *
 * Official endpoints (developers.mercadolivre.com.br, "Gerenciar reclamações", "Gerenciar mensagem de uma reclamação",
 * "Gerenciar evidências de reclamações", "Gerenciar resolução de reclamações", "Gerenciar devoluções"):
 * - GET  /post-purchase/v1/claims/search?players.role=respondent&players.user_id=&status=&type=&stage=&order_id=&limit=&offset=&sort=;
 * - GET  /post-purchase/v1/claims/{id}, /detail, /affects-reputation, /messages, /evidences, /actions-history, /status-history,
 *        /expected-resolutions, /partial-refund/available-offers, /charges/return-cost;
 * - GET  /post-purchase/v2/claims/{id}/returns; GET /post-purchase/v1/returns/{return_id}/reviews; GET /post-purchase/v1/returns/reasons?flow=seller_return_failed&claim_id=;
 * - POST /post-purchase/v1/claims/{id}/actions/send-message {receiver_role, message};
 * - POST /post-purchase/v1/claims/{id}/actions/open-dispute;
 * - POST /post-purchase/v1/claims/{id}/expected-resolutions/refund | partial-refund {percentage} | allow-return;
 * - POST /post-purchase/v1/claims/{id}/actions/evidences (shipping evidence) and /claims/{id}/evidences (shipping promise);
 * - POST /post-purchase/v1/returns/{return_id}/return-review ({} = OK; [{reason, message, attachments}] = failed).
 *
 * Every write reads the claim before, only sends when the seller's `available_actions` allow it, reads after, answers
 * before/after and logs before/request/after (no tokens, no buyer contact data). Money and shipping-proof writes
 * (refund, partial refund, evidence) need `confirm=true` because they cannot be undone. Buyer personal data (name,
 * document, e-mail, address) is not passed on. Not offered: attachment upload/download, the shipping promise by
 * `send_potential_shipping` and the tracking-number action.
 */
final class MercadoLivreClaimsApi
{
    private const V1 = '/post-purchase/v1/claims/';

    public function __construct(
        private readonly MercadoLivreClient $client,
        private readonly ?LoggerInterface $logger = null,
    ) {
    }

    /** @return array<string, mixed> */
    public function listClaims(People $provider, string $sellerId, ?string $status = null, ?string $type = null, ?string $stage = null, ?string $orderId = null, ?string $packId = null, int $limit = 30, int $offset = 0): array
    {
        if (preg_match('/^\d+$/', trim($sellerId)) !== 1) {
            return self::invalid('seller_not_configured', 'Mercado Livre seller id is not configured');
        }
        $limit = max(1, min(100, $limit));
        $offset = max(0, min(9999 - $limit, $offset));
        // The ML search needs a narrowing filter: the seller as respondent always is one.
        $query = ['players.role' => 'respondent', 'players.user_id' => trim($sellerId), 'limit' => $limit, 'offset' => $offset, 'sort' => 'date_created:desc'];
        foreach (['status' => [$status, MercadoLivreClaims::STATUSES], 'type' => [$type, MercadoLivreClaims::TYPES], 'stage' => [$stage, MercadoLivreClaims::STAGES]] as $name => [$value, $allowed]) {
            if ($value !== null && $value !== '') {
                $value = strtolower(trim($value));
                if (!in_array($value, $allowed, true)) {
                    return self::invalid('invalid_' . $name, $name . ' inválido; use ' . implode(', ', $allowed) . '.');
                }
                $query[$name] = $value;
            }
        }
        if (($orderId ?? '') !== '' && ($packId ?? '') !== '') {
            return self::invalid('invalid_order_id', 'order_id e pack_id não podem ser usados juntos.');
        }
        foreach (['order_id' => $orderId, 'pack_id' => $packId] as $name => $value) {
            if ($value !== null && $value !== '') {
                if (!MercadoLivreClaims::validId($value)) {
                    return self::invalid('invalid_' . $name, $name . ' inválido.');
                }
                $query[$name] = trim($value);
            }
        }
        $result = $this->send('GET', self::V1 . 'search', $query, null, $provider);
        if (!$result['ok']) {
            return $this->failure($result, 'list_claims');
        }
        $claims = array_map(static fn (array $c): array => MercadoLivreClaims::normalizeClaim($c, trim($sellerId)), MercadoLivreClaims::rows($result['body'], 'data'));
        $needsAction = array_filter($claims, static fn (array $c): bool => $c['seller_mandatory_actions'] !== []);

        return [
            'success' => true,
            'claims' => $claims,
            'summary' => ['returned' => count($claims), 'total' => (int) ($result['body']['paging']['total'] ?? count($claims)), 'waiting_seller_action' => count($needsAction)],
            'paging' => ['limit' => (int) ($result['body']['paging']['limit'] ?? $limit), 'offset' => (int) ($result['body']['paging']['offset'] ?? $offset)],
        ];
    }

    /** Claim with its detail (what is wrong, who must act, due date), the seller's available actions and reputation impact. @return array<string, mixed> */
    public function getClaim(People $provider, string $sellerId, string $claimId): array
    {
        $found = $this->fetchClaim($provider, $sellerId, $claimId);
        if (!isset($found['claim'])) {
            return $found;
        }
        $claimId = trim($claimId);
        $out = ['success' => true, 'claim' => $found['claim'], 'detail' => null, 'affects_reputation' => null];
        $detail = $this->send('GET', self::V1 . $claimId . '/detail', [], null, $provider);
        if ($detail['ok']) {
            $out['detail'] = array_intersect_key($detail['body'], array_flip(['due_date', 'action_responsible', 'title', 'description', 'problem']));
        }
        $rep = $this->send('GET', self::V1 . $claimId . '/affects-reputation', [], null, $provider);
        if ($rep['ok']) {
            $out['affects_reputation'] = array_intersect_key($rep['body'], array_flip(['affects_reputation', 'has_incentive', 'due_date']));
        }

        return $out;
    }

    /** @return array<string, mixed> */
    public function getClaimMessages(People $provider, string $sellerId, string $claimId): array
    {
        $found = $this->fetchClaim($provider, $sellerId, $claimId);
        if (!isset($found['claim'])) {
            return $found;
        }

        return ['success' => true, 'claim_id' => trim($claimId), 'messages' => $this->messages($provider, trim($claimId), $failure), 'claim_status' => $found['claim']['status'], 'claim_stage' => $found['claim']['stage']]
            + ($failure ?? []);
    }

    /** Shipping evidence already sent plus the action history of the claim. @return array<string, mixed> */
    public function getClaimEvidences(People $provider, string $sellerId, string $claimId): array
    {
        $found = $this->fetchClaim($provider, $sellerId, $claimId);
        if (!isset($found['claim'])) {
            return $found;
        }
        $claimId = trim($claimId);
        $result = $this->send('GET', self::V1 . $claimId . '/evidences', [], null, $provider);
        if (!$result['ok']) {
            return $this->failure($result, 'get_claim_evidences');
        }

        return ['success' => true, 'claim_id' => $claimId, 'evidences' => array_map(MercadoLivreClaims::normalizeEvidence(...), MercadoLivreClaims::rows($result['body'])), 'can_add_shipping_evidence' => MercadoLivreClaims::can($found['claim'], 'add_shipping_evidence')];
    }

    /** Who did what and when (actions) and the stage/status timeline. @return array<string, mixed> */
    public function getClaimHistory(People $provider, string $sellerId, string $claimId): array
    {
        $found = $this->fetchClaim($provider, $sellerId, $claimId);
        if (!isset($found['claim'])) {
            return $found;
        }
        $claimId = trim($claimId);
        $actions = $this->send('GET', self::V1 . $claimId . '/actions-history', [], null, $provider);
        if (!$actions['ok']) {
            return $this->failure($actions, 'get_claim_history');
        }
        $status = $this->send('GET', self::V1 . $claimId . '/status-history', [], null, $provider);

        return [
            'success' => true,
            'claim_id' => $claimId,
            'actions' => array_map(static fn (array $a): array => array_intersect_key($a, array_flip(['action_name', 'player_role', 'action_reason_id', 'claim_stage', 'claim_status', 'date_created'])), MercadoLivreClaims::rows($actions['body'])),
            'status_history' => $status['ok'] ? array_map(static fn (array $s): array => array_intersect_key($s, array_flip(['stage', 'status', 'date', 'change_by'])), MercadoLivreClaims::rows($status['body'])) : null,
        ];
    }

    /** What each side asked for (expected resolutions) and the partial refund offers when the seller may give one. @return array<string, mixed> */
    public function getClaimResolutions(People $provider, string $sellerId, string $claimId): array
    {
        $found = $this->fetchClaim($provider, $sellerId, $claimId);
        if (!isset($found['claim'])) {
            return $found;
        }
        $claimId = trim($claimId);
        $expected = $this->send('GET', self::V1 . $claimId . '/expected-resolutions', [], null, $provider);
        if (!$expected['ok']) {
            return $this->failure($expected, 'get_claim_resolutions');
        }
        $out = [
            'success' => true,
            'claim_id' => $claimId,
            'expected_resolutions' => array_map(MercadoLivreClaims::normalizeExpectedResolution(...), MercadoLivreClaims::rows($expected['body'])),
            'seller_actions' => $found['claim']['seller_actions'],
            'partial_refund_offers' => null,
        ];
        if (MercadoLivreClaims::can($found['claim'], 'allow_partial_refund')) {
            $offers = $this->send('GET', self::V1 . $claimId . '/partial-refund/available-offers', [], null, $provider);
            if ($offers['ok']) {
                $out['partial_refund_offers'] = MercadoLivreClaims::normalizeOffers($offers['body']);
            }
        }

        return $out;
    }

    /** The return linked to the claim (shipments, status, money status), its reviews and the return shipping cost. @return array<string, mixed> */
    public function getClaimReturn(People $provider, string $sellerId, string $claimId): array
    {
        $found = $this->fetchClaim($provider, $sellerId, $claimId);
        if (!isset($found['claim'])) {
            return $found;
        }
        $claimId = trim($claimId);
        $return = $this->fetchReturn($provider, $claimId);
        if (!isset($return['return'])) {
            return $return;
        }
        $out = ['success' => true, 'claim_id' => $claimId, 'return' => $return['return'], 'reviews' => null, 'return_cost' => null,
            'can_review_ok' => MercadoLivreClaims::can($found['claim'], 'return_review_ok'), 'can_review_fail' => MercadoLivreClaims::can($found['claim'], 'return_review_fail')];
        if ($return['return']['has_review'] && $return['return']['id'] !== null) {
            $reviews = $this->send('GET', '/post-purchase/v1/returns/' . $return['return']['id'] . '/reviews', [], null, $provider);
            if ($reviews['ok']) {
                $out['reviews'] = array_map(MercadoLivreClaims::normalizeReview(...), MercadoLivreClaims::rows($reviews['body'], 'reviews'));
            }
        }
        $cost = $this->send('GET', self::V1 . $claimId . '/charges/return-cost', [], null, $provider);
        if ($cost['ok']) {
            $out['return_cost'] = array_intersect_key($cost['body'], array_flip(['currency_id', 'amount']));
        }

        return $out;
    }

    /** Reasons the seller may give for a failed return review (SRF*). @return array<string, mixed> */
    public function listReturnReasons(People $provider, string $sellerId, string $claimId): array
    {
        $found = $this->fetchClaim($provider, $sellerId, $claimId);
        if (!isset($found['claim'])) {
            return $found;
        }
        $reasons = $this->reasons($provider, trim($claimId));
        if (!isset($reasons['reasons'])) {
            return $reasons;
        }

        return ['success' => true, 'claim_id' => trim($claimId), 'reasons' => $reasons['reasons']];
    }

    /** Message to the buyer (complainant) or to the ML mediator. @return array<string, mixed> */
    public function sendClaimMessage(People $provider, string $sellerId, string $claimId, mixed $receiverRole, mixed $text): array
    {
        return $this->write($provider, $sellerId, $claimId, 'send_claim_message',
            fn (array $claim): array => MercadoLivreClaims::validateMessage($text, $receiverRole, $claim),
            fn (array $check): array => ['POST', self::V1 . trim($claimId) . '/actions/send-message', ['receiver_role' => $check['receiver_role'], 'message' => $check['text']]],
            fn (): array => $this->messageSummary($provider, trim($claimId)));
    }

    /** Asks Mercado Livre to mediate. @return array<string, mixed> */
    public function openDispute(People $provider, string $sellerId, string $claimId): array
    {
        return $this->write($provider, $sellerId, $claimId, 'open_dispute',
            fn (array $claim): array => MercadoLivreClaims::validateActionable($claim, 'open_dispute'),
            fn (): array => ['POST', self::V1 . trim($claimId) . '/actions/open-dispute', null],
            null);
    }

    /** Full refund to the buyer (cannot be undone: needs confirm=true). @return array<string, mixed> */
    public function refund(People $provider, string $sellerId, string $claimId, bool $confirm): array
    {
        return $this->write($provider, $sellerId, $claimId, 'refund',
            fn (array $claim): array => MercadoLivreClaims::validateActionable($claim, 'refund'),
            fn (): array => ['POST', self::V1 . trim($claimId) . '/expected-resolutions/refund', null],
            fn (): array => $this->resolutionSummary($provider, trim($claimId)),
            $confirm);
    }

    /** Partial refund offer (percentage among the offered ones, 100 excluded; needs confirm=true). @return array<string, mixed> */
    public function partialRefund(People $provider, string $sellerId, string $claimId, mixed $percentage, bool $confirm): array
    {
        return $this->write($provider, $sellerId, $claimId, 'partial_refund',
            function (array $claim) use ($provider, $claimId, $percentage): array {
                $check = MercadoLivreClaims::validateActionable($claim, 'allow_partial_refund');
                if (!$check['ok']) {
                    return $check;
                }
                $result = $this->send('GET', self::V1 . trim($claimId) . '/partial-refund/available-offers', [], null, $provider);
                if (!$result['ok']) {
                    return ['ok' => false, 'error' => 'offers_unavailable', 'message' => 'O ML não devolveu as ofertas de reembolso parcial (HTTP ' . $result['status'] . ').'];
                }

                return MercadoLivreClaims::validatePartialRefund($percentage, MercadoLivreClaims::normalizeOffers($result['body']));
            },
            fn (array $check): array => ['POST', self::V1 . trim($claimId) . '/expected-resolutions/partial-refund', ['percentage' => $check['percentage']]],
            fn (): array => $this->resolutionSummary($provider, trim($claimId)),
            $confirm);
    }

    /** Accepts the return of the product (the buyer gets a return label). @return array<string, mixed> */
    public function allowReturn(People $provider, string $sellerId, string $claimId): array
    {
        return $this->write($provider, $sellerId, $claimId, 'allow_return',
            fn (array $claim): array => MercadoLivreClaims::validateActionable($claim, 'allow_return', 'allow_return_label'),
            fn (): array => ['POST', self::V1 . trim($claimId) . '/expected-resolutions/allow-return', null],
            fn (): array => $this->resolutionSummary($provider, trim($claimId)));
    }

    /**
     * Proof of shipping (shipping_evidence) or shipping promise (handling_shipping_evidence). It cannot be edited after
     * it is sent, hence confirm=true.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function addShippingEvidence(People $provider, string $sellerId, string $claimId, array $input, bool $confirm): array
    {
        $claimId = trim($claimId);

        return $this->write($provider, $sellerId, $claimId, 'add_shipping_evidence',
            function (array $claim) use ($input, $claimId): array {
                $check = MercadoLivreClaims::validateActionable($claim, 'add_shipping_evidence');
                if (!$check['ok']) {
                    return $check;
                }
                if (($claim['stage'] ?? '') === 'dispute') {
                    return ['ok' => false, 'error' => 'action_not_available', 'message' => 'Em mediação (dispute) o vendedor não pode enviar prova de envio.'];
                }

                return MercadoLivreClaims::validateEvidence($input, $claimId);
            },
            fn (array $check): array => ['POST', $check['path'], $check['request']],
            fn (): array => $this->evidenceSummary($provider, $claimId),
            $confirm);
    }

    /**
     * Seller review of a return that arrived: no reason = OK (product as expected); a reason from `returns/reasons`
     * (SRF*) with a message = failed review.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function reviewReturn(People $provider, string $sellerId, string $claimId, array $input, bool $confirm): array
    {
        $claimId = trim($claimId);
        $returnId = null;

        return $this->write($provider, $sellerId, $claimId, 'review_return',
            function (array $claim) use ($provider, $claimId, $input, &$returnId): array {
                $failed = ($input['reason'] ?? null) !== null && $input['reason'] !== '';
                $check = MercadoLivreClaims::validateActionable($claim, $failed ? 'return_review_fail' : 'return_review_ok');
                if (!$check['ok']) {
                    return $check;
                }
                $return = $this->fetchReturn($provider, $claimId);
                if (!isset($return['return']) || $return['return']['id'] === null) {
                    return ['ok' => false, 'error' => 'return_not_found', 'message' => 'A reclamação não tem devolução para revisar.'];
                }
                $returnId = $return['return']['id'];
                $reasons = [];
                if ($failed) {
                    $loaded = $this->reasons($provider, $claimId);
                    if (!isset($loaded['reasons'])) {
                        return ['ok' => false, 'error' => 'reasons_unavailable', 'message' => 'O ML não devolveu os motivos de revisão com falha.'];
                    }
                    $reasons = $loaded['reasons'];
                }

                return MercadoLivreClaims::validateReturnReview($input, $reasons);
            },
            function (array $check) use (&$returnId): array {
                return ['POST', '/post-purchase/v1/returns/' . $returnId . '/return-review', $check['request']];
            },
            function () use ($provider, $claimId): array {
                $return = $this->fetchReturn($provider, $claimId);

                return ['return' => $return['return'] ?? null];
            },
            $confirm);
    }

    /**
     * Common write flow: read the claim, validate against the seller's available actions, send, read again and log.
     *
     * @param callable(array<string, mixed>): array<string, mixed> $validate
     * @param callable(array<string, mixed>): array{0: string, 1: string, 2: array<int|string, mixed>|null} $build
     * @param (callable(): array<string, mixed>)|null $extra
     * @return array<string, mixed>
     */
    private function write(People $provider, string $sellerId, string $claimId, string $operation, callable $validate, callable $build, ?callable $extra, bool $confirm = true): array
    {
        $found = $this->fetchClaim($provider, $sellerId, $claimId);
        if (!isset($found['claim'])) {
            return $found;
        }
        $claimId = trim($claimId);
        if (!$confirm) {
            return ['success' => false, 'changed' => false, 'claim_id' => $claimId, 'error' => 'confirmation_required', 'message' => 'Ação sem volta: envie confirm=true depois de conferir a reclamação.', 'before' => ['claim' => MercadoLivreClaims::snapshot($found['claim'])]];
        }
        $check = $validate($found['claim']);
        $before = ['claim' => MercadoLivreClaims::snapshot($found['claim'])] + ($extra === null ? [] : $extra());
        if (!$check['ok']) {
            $this->log($operation, 'refused', $provider, $claimId, $before, [], null, null, $check['error']);

            return ['success' => false, 'changed' => false, 'claim_id' => $claimId, 'error' => $check['error'], 'message' => $check['message'], 'before' => $before];
        }
        [$method, $path, $request] = $build($check);
        $result = $this->send($method, $path, [], $request, $provider);
        if (!$result['ok']) {
            $this->log($operation, 'failed', $provider, $claimId, $before, self::redact($request), null, $result['status']);

            return ['changed' => false, 'claim_id' => $claimId, 'before' => $before] + $this->failure($result, $operation);
        }
        $afterClaim = $this->fetchClaim($provider, $sellerId, $claimId);
        $after = isset($afterClaim['claim']) ? ['claim' => MercadoLivreClaims::snapshot($afterClaim['claim'])] + ($extra === null ? [] : $extra()) : null;
        $this->log($operation, 'changed', $provider, $claimId, $before, self::redact($request), $after, $result['status']);

        return ['success' => true, 'changed' => true, 'claim_id' => $claimId, 'http_status' => $result['status'], 'before' => $before, 'after' => $after];
    }

    /** @return array{claim: array<string, mixed>}|array<string, mixed> */
    private function fetchClaim(People $provider, string $sellerId, string $claimId): array
    {
        if (preg_match('/^\d+$/', trim($sellerId)) !== 1) {
            return self::invalid('seller_not_configured', 'Mercado Livre seller id is not configured');
        }
        if (!MercadoLivreClaims::validId($claimId)) {
            return self::invalid('invalid_claim_id', 'claim_id inválido.');
        }
        $result = $this->send('GET', self::V1 . trim($claimId), [], null, $provider);
        if (!$result['ok']) {
            return $this->failure($result, 'get_claim');
        }
        $claim = MercadoLivreClaims::normalizeClaim($result['body'], trim($sellerId));
        if (!$claim['seller_is_party']) {
            return self::invalid('claim_not_found', 'Reclamação não encontrada para este vendedor.');
        }

        return ['claim' => $claim];
    }

    /** @return array{return: array<string, mixed>}|array<string, mixed> */
    private function fetchReturn(People $provider, string $claimId): array
    {
        $result = $this->send('GET', '/post-purchase/v2/claims/' . $claimId . '/returns', [], null, $provider);
        if (!$result['ok']) {
            return $this->failure($result, 'get_claim_return');
        }
        $body = $result['body'];
        if (!isset($body['id']) && isset($body['data'][0]) && is_array($body['data'][0])) {
            $body = $body['data'][0];
        }
        if (!isset($body['id'])) {
            return self::invalid('return_not_found', 'A reclamação não tem devolução.');
        }

        return ['return' => MercadoLivreClaims::normalizeReturn($body)];
    }

    /** @return array{reasons: list<array<string, mixed>>}|array<string, mixed> */
    private function reasons(People $provider, string $claimId): array
    {
        $result = $this->send('GET', '/post-purchase/v1/returns/reasons', ['flow' => 'seller_return_failed', 'claim_id' => $claimId], null, $provider);
        if (!$result['ok']) {
            return $this->failure($result, 'list_return_reasons');
        }

        return ['reasons' => array_map(static fn (array $r): array => ['id' => (string) ($r['id'] ?? ''), 'name' => $r['name'] ?? null, 'detail' => $r['detail'] ?? null, 'apply' => $r['apply'] ?? []], MercadoLivreClaims::rows($result['body']))];
    }

    /** @param array<string, mixed>|null $failure @return list<array<string, mixed>> */
    private function messages(People $provider, string $claimId, ?array &$failure = null): array
    {
        $result = $this->send('GET', self::V1 . $claimId . '/messages', [], null, $provider);
        if (!$result['ok']) {
            $failure = ['messages_error' => $this->failure($result, 'get_claim_messages')];

            return [];
        }

        return array_map(MercadoLivreClaims::normalizeClaimMessage(...), MercadoLivreClaims::rows($result['body']));
    }

    /** @return array<string, mixed> */
    private function messageSummary(People $provider, string $claimId): array
    {
        $messages = $this->messages($provider, $claimId);
        usort($messages, static fn (array $a, array $b): int => strcmp((string) $b['date_created'], (string) $a['date_created']));
        $last = $messages[0] ?? null;

        return ['messages' => ['total' => count($messages), 'last' => $last === null ? null : ['sender_role' => $last['sender_role'], 'receiver_role' => $last['receiver_role'], 'status' => $last['status'], 'moderation_status' => $last['moderation_status'], 'message' => $last['message'], 'date_created' => $last['date_created']]]];
    }

    /** @return array<string, mixed> */
    private function resolutionSummary(People $provider, string $claimId): array
    {
        $result = $this->send('GET', self::V1 . $claimId . '/expected-resolutions', [], null, $provider);

        return ['expected_resolutions' => $result['ok'] ? array_map(MercadoLivreClaims::normalizeExpectedResolution(...), MercadoLivreClaims::rows($result['body'])) : null];
    }

    /** @return array<string, mixed> */
    private function evidenceSummary(People $provider, string $claimId): array
    {
        $result = $this->send('GET', self::V1 . $claimId . '/evidences', [], null, $provider);

        return ['evidences' => $result['ok'] ? array_map(MercadoLivreClaims::normalizeEvidence(...), MercadoLivreClaims::rows($result['body'])) : null];
    }

    /** @param array<int|string, mixed>|null $request @return array<int|string, mixed> receiver data is not logged */
    private static function redact(?array $request): array
    {
        if ($request === null) {
            return [];
        }
        $out = [];
        foreach ($request as $key => $value) {
            $out[$key] = is_array($value) ? self::redact($value) : (in_array($key, ['receiver_name', 'receiver_id', 'receiver_email'], true) ? '[omitted]' : $value);
        }

        return $out;
    }

    /**
     * @param array<string, scalar> $query
     * @param array<int|string, mixed>|null $json
     * @return array{ok: bool, status: int, body: array<int|string, mixed>}
     */
    private function send(string $method, string $path, array $query, ?array $json, People $provider): array
    {
        $response = $this->client->sendCommunication($method, $path, $query, $json, $provider);
        $status = (int) ($response['status'] ?? 0);

        return ['ok' => $status >= 200 && $status < 300, 'status' => $status, 'body' => is_array($response['body'] ?? null) ? $response['body'] : []];
    }

    /** @param array{status: int, body: array<int|string, mixed>} $result @return array<string, mixed> */
    private function failure(array $result, string $operation): array
    {
        $this->logger?->warning('Mercado Livre claims failed', ['operation' => $operation, 'http_status' => $result['status']]);

        return MercadoLivreListingService::sanitizeError($result['status'], $result['body'], $operation);
    }

    private static function invalid(string $error, string $message): array
    {
        return ['success' => false, 'error' => $error, 'message' => $message];
    }

    /** @param array<string, mixed>|null $before @param array<int|string, mixed> $request @param array<string, mixed>|null $after */
    private function log(string $operation, string $outcome, People $provider, ?string $resource, ?array $before, array $request, ?array $after, ?int $httpStatus = null, ?string $reason = null): void
    {
        $this->logger?->info('Mercado Livre claims ' . $operation . ' ' . $outcome, [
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
