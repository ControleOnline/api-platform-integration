<?php

declare(strict_types=1);

namespace ControleOnline\Service\MercadoLivre;

use ControleOnline\Entity\People;
use Psr\Log\LoggerInterface;

/**
 * What the system does with each Mercado Livre notification (api-platform-integration#436, epic #415), reusing the services of
 * the other tasks of the epic. It runs inside the integration queue worker (Symfony Messenger), never in the HTTP request of the
 * webhook, and returns a small summary that the worker stores on the integration row itself (no new table).
 *
 * - sync: the local copy is refreshed through the callbacks the caller provides (item, order, shipment) - these already existed;
 * - attention: the resource is read with the service of its task (questions #432, claims #433) and the summary says whether the
 *   seller has something to do; if the read fails the event STAYS flagged as needing attention (nothing is lost);
 * - info / archive: the resource is read when there is a service for it (Full #431) and the event is recorded in the feed.
 */
class MercadoLivreNotificationReactor
{
    public function __construct(
        private readonly ?MercadoLivreMessagingApi $messaging = null,
        private readonly ?MercadoLivreClaimsApi $claims = null,
        private readonly ?MercadoLivreFullApi $full = null,
        private readonly ?LoggerInterface $logger = null,
        private readonly ?\Closure $clock = null,
    ) {
    }

    /**
     * @param array<string, mixed> $note MercadoLivreNotifications::parse() result
     * @param array{item?: callable, order?: callable, shipment?: callable, payment_order?: callable} $sync callbacks that refresh the local copy; each gets the id and returns true when it was refreshed
     * @return array<string, mixed> status done|failed|skipped, handling, attention, summary, ref, tool, detail, at, retryable
     */
    public function react(?People $provider, array $note, array $sync = []): array
    {
        $topic = (string) $note['topic'];
        $definition = MercadoLivreNotifications::definition($topic);
        $handling = MercadoLivreNotifications::handling($topic);
        $ref = MercadoLivreNotifications::resourceRef($topic, (string) $note['resource']);
        $out = [
            'status' => 'done',
            'handling' => $handling,
            'attention' => false,
            'summary' => $definition['label'] ?? 'Tópico sem tratamento próprio (arquivado)',
            'ref' => $ref,
            'tool' => $definition['tool'] ?? null,
            'detail' => [],
            'retryable' => false,
            'at' => $this->now()->format('Y-m-d H:i:s'),
        ];
        if ($handling === MercadoLivreNotifications::ARCHIVE || $definition === null) {
            return ['status' => 'skipped', 'summary' => $definition['label'] ?? 'Tópico sem tratamento próprio (arquivado)'] + $out;
        }
        if (!$provider instanceof People) {
            return ['status' => 'skipped', 'summary' => 'Vendedor não configurado neste cliente; evento arquivado'] + $out;
        }
        if ($ref === null) {
            // A resource this code does not know is never an error: the event is kept and shown in the feed.
            return ['summary' => 'Recurso não reconhecido; evento arquivado para conferência'] + $out;
        }
        $seller = (string) $note['user_id'];

        try {
            return match ($topic) {
                'items', 'items_prices', 'price_suggestion', 'catalog_item_competition_status' => $this->refresh($out, $sync['item'] ?? null, $ref['id'], 'anúncio'),
                'orders_v2', 'orders_feedback' => $this->refresh($out, $sync['order'] ?? null, $ref['id'], 'pedido'),
                'payments' => $this->refresh($out, $sync['payment_order'] ?? null, $ref['id'], 'pagamento'),
                'shipments', 'flex-handshakes' => $this->refresh($out, $sync['shipment'] ?? null, $ref['id'], 'envio'),
                'questions' => $this->question($provider, $out, $ref['id']),
                'messages' => $this->message($out, $note),
                'post_purchase' => $this->claim($provider, $out, $seller, $ref['id'], $note),
                'public_candidates' => $this->candidate($out, $ref),
                'fbm_stock_operations' => $this->fullOperation($provider, $out, $ref['id']),
                default => $out,
            };
        } catch (\Throwable $exception) {
            $this->logger?->warning('Mercado Livre notification reaction failed', ['topic' => $topic, 'error' => $exception->getMessage()]);

            return ['status' => 'failed', 'retryable' => $handling === MercadoLivreNotifications::SYNC, 'attention' => $handling === MercadoLivreNotifications::ATTENTION, 'summary' => 'Falha ao tratar o evento: ' . mb_substr($exception->getMessage(), 0, 160)] + $out;
        }
    }

    /** @param array<string, mixed> $out @return array<string, mixed> */
    private function refresh(array $out, ?callable $callback, string $id, string $what): array
    {
        if ($callback === null) {
            return ['summary' => 'Atualização do ' . $what . ' não disponível; evento arquivado'] + $out;
        }
        $done = (bool) $callback($id);
        if (!$done) {
            // The read failed or the resource is gone: the worker retries, then keeps the row in "error" (retry tool).
            return ['status' => 'failed', 'retryable' => true, 'summary' => 'Não foi possível atualizar o ' . $what . ' ' . $id . ' no Mercado Livre'] + $out;
        }

        return ['summary' => 'Cópia local do ' . $what . ' ' . $id . ' atualizada'] + $out;
    }

    /** @param array<string, mixed> $out @return array<string, mixed> */
    private function question(People $provider, array $out, string $id): array
    {
        $out['attention'] = true;
        $out['summary'] = 'Pergunta ' . $id . ' (leitura indisponível: conferir)';
        if ($this->messaging === null) {
            return $out;
        }
        $read = $this->messaging->getQuestion($provider, $id);
        $question = is_array($read['question'] ?? null) ? $read['question'] : null;
        if ($question === null) {
            return $out;
        }
        $out['attention'] = (bool) ($question['can_answer'] ?? true);
        $out['summary'] = ($out['attention'] ? 'Pergunta sem resposta ' : 'Pergunta ') . $id . ($question['item_id'] ? ' no anúncio ' . $question['item_id'] : '');
        $out['detail'] = array_filter(['status' => $question['status'] ?? null, 'item_id' => $question['item_id'] ?? null, 'date_created' => $question['date_created'] ?? null], static fn (mixed $v): bool => $v !== null);
        $out['tool_args'] = ['question_id' => $id];

        return $out;
    }

    /** @param array<string, mixed> $out @param array<string, mixed> $note @return array<string, mixed> */
    private function message(array $out, array $note): array
    {
        $read = in_array('read', (array) $note['actions'], true) && !in_array('created', (array) $note['actions'], true);
        $out['attention'] = !$read;
        $out['summary'] = $read ? 'Mensagem pós-venda lida' : 'Mensagem pós-venda recebida';
        $out['detail'] = ['actions' => $note['actions']];

        return $out;
    }

    /** @param array<string, mixed> $out @param array<string, mixed> $note @return array<string, mixed> */
    private function claim(People $provider, array $out, string $seller, string $id, array $note): array
    {
        $out['attention'] = true;
        $out['summary'] = 'Reclamação ' . $id . ' (leitura indisponível: conferir)';
        $out['detail'] = ['actions' => $note['actions']];
        $out['tool_args'] = ['claim_id' => $id];
        if ($this->claims === null || preg_match('/^\d+$/', $seller) !== 1) {
            return $out;
        }
        $read = $this->claims->getClaim($provider, $seller, $id);
        $claim = is_array($read['claim'] ?? null) ? $read['claim'] : null;
        if ($claim === null) {
            return $out;
        }
        $closed = strtolower((string) ($claim['status'] ?? '')) === 'closed';
        $mandatory = array_map(static fn (array $a): string => (string) $a['action'], (array) ($claim['seller_mandatory_actions'] ?? []));
        $out['attention'] = !$closed && ($claim['seller_actions'] ?? []) !== [];
        $out['summary'] = ($closed ? 'Reclamação encerrada ' : ($out['attention'] ? 'Reclamação com ação do vendedor ' : 'Reclamação em andamento ')) . $id;
        $out['detail'] = array_filter([
            'actions' => $note['actions'],
            'status' => $claim['status'] ?? null,
            'stage' => $claim['stage'] ?? null,
            'type' => $claim['type'] ?? null,
            'order_id' => ($claim['resource'] ?? null) === 'order' ? ($claim['resource_id'] ?? null) : null,
            'mandatory_actions' => $mandatory ?: null,
        ], static fn (mixed $v): bool => $v !== null);

        return $out;
    }

    /** @param array<string, mixed> $out @param array{type: string, id: string, item_id?: string} $ref @return array<string, mixed> */
    private function candidate(array $out, array $ref): array
    {
        $out['attention'] = true;
        $out['summary'] = 'Anúncio candidato a promoção' . (isset($ref['item_id']) ? ' ' . $ref['item_id'] : '');
        if (isset($ref['item_id'])) {
            $out['detail'] = ['item_id' => $ref['item_id']];
            $out['tool_args'] = ['item_id' => $ref['item_id']];
        }

        return $out;
    }

    /** @param array<string, mixed> $out @return array<string, mixed> */
    private function fullOperation(People $provider, array $out, string $id): array
    {
        if ($this->full === null) {
            return $out;
        }
        $read = $this->full->getOperation($provider, $id);
        $operation = is_array($read['operation'] ?? null) ? $read['operation'] : null;
        if ($operation === null) {
            return ['summary' => 'Operação de estoque do Full ' . $id . ' (leitura indisponível)'] + $out;
        }
        $out['summary'] = 'Operação de estoque do Full ' . $id . (($operation['type'] ?? null) ? ' (' . $operation['type'] . ')' : '');
        $out['detail'] = array_filter(['type' => $operation['type'] ?? null, 'inventory_id' => $operation['inventory_id'] ?? null, 'available_delta' => $operation['available_delta'] ?? null], static fn (mixed $v): bool => $v !== null);
        $out['tool_args'] = ['operation_id' => $id];

        return $out;
    }

    private function now(): \DateTimeImmutable
    {
        return $this->clock !== null ? ($this->clock)() : new \DateTimeImmutable('now', new \DateTimeZone('America/Sao_Paulo'));
    }
}
