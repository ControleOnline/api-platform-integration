<?php

declare(strict_types=1);

namespace ControleOnline\Service\MercadoLivre;

use ControleOnline\Entity\People;
use Psr\Log\LoggerInterface;

/**
 * The only write of the Full tools (api-platform-integration#431): a manual run of the replenishment sync that the
 * routine already does (MercadoLivreFullReplenishmentService), storing the ML suggestion and the stock the channel
 * reports on the ERP's Full warehouse. It never touches Mercado Livre (read-only there) and never changes the sellable
 * stock. Reads the ERP rows before, runs, reads after, answers with before/after and logs both (no tokens).
 */
final class MercadoLivreFullSyncApi
{
    private const MAX_CHANGES = 200;

    public function __construct(
        private readonly MercadoLivreFullReplenishmentService $service,
        private readonly ?LoggerInterface $logger = null,
    ) {
    }

    /** @return array<string, mixed> */
    public function sync(People $provider, string $country = 'BR'): array
    {
        if (!MercadoLivreFull::validCountry($country)) {
            return ['success' => false, 'error' => 'invalid_country', 'message' => 'country deve ter duas letras maiúsculas (ex.: BR).'];
        }
        $before = $this->service->snapshot($provider);
        $summary = $this->service->sync($provider, $country);
        if (empty($summary['success'])) {
            $this->log('failed', $provider, $country, $summary, null, null);

            return ['success' => false, 'error' => (string) ($summary['error'] ?? 'sync_failed'), 'changed' => false, 'summary' => $summary];
        }
        $after = $this->service->snapshot($provider);
        $changes = [];
        foreach ($after as $productId => $row) {
            $old = $before[$productId] ?? null;
            if ($old !== $row) {
                $changes[] = ['product_id' => $productId, 'before' => $old, 'after' => $row];
            }
        }
        $total = count($changes);
        $changes = array_slice($changes, 0, self::MAX_CHANGES);
        $this->log('changed', $provider, $country, $summary, ['rows' => count($before)], ['rows' => count($after), 'changed_rows' => $total, 'changes' => array_slice($changes, 0, 20)]);

        return [
            'success' => true,
            'changed' => $total > 0,
            'summary' => $summary,
            'before' => ['rows' => count($before)],
            'after' => ['rows' => count($after), 'changed_rows' => $total],
            'changes' => $changes,
            'changes_truncated' => $total > count($changes),
        ];
    }

    /** @param array<string, mixed> $summary @param array<string, mixed>|null $before @param array<string, mixed>|null $after */
    private function log(string $outcome, People $provider, string $country, array $summary, ?array $before, ?array $after): void
    {
        $this->logger?->info('Mercado Livre full sync ' . $outcome, [
            'company_id' => $provider->getId(),
            'request' => ['country' => $country],
            'summary' => $summary,
            'before' => $before,
            'after' => $after,
        ]);
    }
}
