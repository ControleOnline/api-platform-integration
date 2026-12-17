<?php

namespace ControleOnline\Service;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Links the buyers of imported marketplace orders to the selling company as "client", which is what the Clientes
 * screen lists (api-platform-integration#357).
 *
 * Only inserts rows in people_link. People are never created or changed. restore() deletes only the links that a
 * backup of this service says it created.
 */
final class MarketplaceClientLinkService
{
    public const LINK_TYPE = 'client';
    private const CHUNK = 500;

    public function __construct(private readonly EntityManagerInterface $entityManager)
    {
    }

    /**
     * @return array{orders: int, orders_without_client: int, buyers: int, already_linked: int, deleted_people: int, own_company: int, pending: list<int>}
     */
    public function plan(int $companyId, string $app): array
    {
        $connection = $this->connection();
        if ($companyId <= 0 || trim($app) === '') {
            throw new \InvalidArgumentException('Informe a empresa e o app.');
        }
        if ($connection->fetchOne('SELECT id FROM people WHERE id = ?', [$companyId]) === false) {
            throw new \InvalidArgumentException('Empresa não encontrada: ' . $companyId);
        }

        $scope = "FROM orders o WHERE o.provider_id = ? AND o.app = ? AND o.order_type = 'sale'";
        $plan = [
            'orders' => (int) $connection->fetchOne("SELECT COUNT(*) $scope", [$companyId, $app]),
            'orders_without_client' => (int) $connection->fetchOne("SELECT COUNT(*) $scope AND o.client_id IS NULL", [$companyId, $app]),
            'buyers' => 0, 'already_linked' => 0, 'deleted_people' => 0, 'own_company' => 0, 'pending' => [],
        ];
        $buyers = $connection->fetchAllAssociative(
            "SELECT p.id, p.deleted,
                    (SELECT COUNT(*) FROM people_link l WHERE l.company_id = ? AND l.people_id = p.id AND l.link_type = ?) AS links
               FROM people p WHERE p.id IN (SELECT o.client_id $scope) ORDER BY p.id",
            [$companyId, self::LINK_TYPE, $companyId, $app],
        );
        $plan['buyers'] = count($buyers);
        foreach ($buyers as $buyer) {
            if ((int) $buyer['id'] === $companyId) {
                ++$plan['own_company'];
            } elseif ((int) $buyer['links'] > 0) {
                ++$plan['already_linked'];
            } elseif ((int) $buyer['deleted'] === 1) {
                ++$plan['deleted_people'];
            } else {
                $plan['pending'][] = (int) $buyer['id'];
            }
        }

        return $plan;
    }

    /**
     * Creates every pending link in one transaction. The backup is on disk before the commit.
     *
     * @return array{created: int, backup: ?string}
     */
    public function apply(int $companyId, string $app, string $backupDir): array
    {
        $connection = $this->connection();
        $connection->beginTransaction();
        try {
            $pending = $this->plan($companyId, $app)['pending'];
            $links = [];
            foreach ($pending as $peopleId) {
                $connection->insert('people_link', [
                    'company_id' => $companyId,
                    'people_id' => $peopleId,
                    'link_type' => self::LINK_TYPE,
                    'enable' => 1,
                    'comission' => 0,
                    'minimum_comission' => 0,
                    'closing_period' => 'monthly',
                    'payment_term_days' => 0,
                ]);
                $links[] = ['id' => (int) $connection->lastInsertId(), 'people_id' => $peopleId];
            }
            $backup = $links === [] ? null : $this->writeBackup($backupDir, $companyId, $app, $links);
            $connection->commit();
        } catch (\Throwable $exception) {
            $connection->rollBack();
            throw $exception;
        }

        return ['created' => count($links), 'backup' => $backup];
    }

    /**
     * Deletes the links created by apply(). A link whose id now holds something else is left alone.
     *
     * @return array{dry_run: bool, in_backup: int, removed: int, not_found: int}
     */
    public function restore(string $file, bool $dryRun = false): array
    {
        $data = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
        if (!is_array($data) || ($data['type'] ?? '') !== 'marketplace-client-links' || !is_array($data['links'] ?? null)) {
            throw new \InvalidArgumentException('Backup não encontrado ou inválido: ' . $file);
        }
        $connection = $this->connection();
        if (($data['database'] ?? null) !== $connection->getDatabase()) {
            throw new \InvalidArgumentException('Este backup é de outro banco de dados.');
        }

        $expected = array_column($data['links'], 'people_id', 'id');
        $found = [];
        $connection->beginTransaction();
        try {
            foreach (array_chunk(array_keys($expected), self::CHUNK) as $ids) {
                $rows = $connection->fetchAllKeyValue(
                    'SELECT id, people_id FROM people_link WHERE id IN (?) AND company_id = ? AND link_type = ?',
                    [$ids, (int) $data['company'], self::LINK_TYPE],
                    [ArrayParameterType::INTEGER],
                );
                $match = [];
                foreach ($rows as $id => $peopleId) {
                    if ((int) $peopleId === (int) $expected[$id]) {
                        $match[] = (int) $id;
                    }
                }
                if (!$dryRun && $match !== []) {
                    $connection->executeStatement('DELETE FROM people_link WHERE id IN (?)', [$match], [ArrayParameterType::INTEGER]);
                }
                array_push($found, ...$match);
            }
            $connection->commit();
        } catch (\Throwable $exception) {
            $connection->rollBack();
            throw $exception;
        }

        return ['dry_run' => $dryRun, 'in_backup' => count($expected), 'removed' => count($found), 'not_found' => count($expected) - count($found)];
    }

    /** @param list<array{id: int, people_id: int}> $links */
    private function writeBackup(string $dir, int $companyId, string $app, array $links): string
    {
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new \RuntimeException('Não foi possível criar a pasta do backup: ' . $dir);
        }
        $database = (string) $this->connection()->getDatabase();
        $file = sprintf('%s/marketplace-client-links-%s-c%d-%s.json', rtrim($dir, '/'), preg_replace('/\W+/', '_', basename($database)), $companyId, date('Ymd-His'));
        $json = json_encode([
            'type' => 'marketplace-client-links', 'created_at' => date('c'), 'database' => $database,
            'company' => $companyId, 'app' => $app, 'links' => $links,
        ], JSON_THROW_ON_ERROR);
        if (file_exists($file) || file_put_contents($file, $json) !== strlen($json)) {
            throw new \RuntimeException('Não foi possível gravar o backup: ' . $file);
        }
        chmod($file, 0600);

        return $file;
    }

    private function connection(): Connection
    {
        return $this->entityManager->getConnection();
    }
}
