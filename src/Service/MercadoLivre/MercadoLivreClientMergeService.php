<?php

namespace ControleOnline\Service\MercadoLivre;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;

/**
 * One person per Mercado Livre buyer (api-platform-integration#361): the import used to create a person per order.
 *
 * Every active client of the Mercado Livre sales receives its buyer id. People holding the same buyer id become one:
 * the references of the repeated ones move to the main one and the repeated ones are soft deleted (the row stays,
 * with "merged_into"). Names are never compared. A group with anything doubtful is left out as a whole and counted.
 *
 * Everything is one transaction, with the previous values in a backup written before the commit. restore() undoes it.
 */
final class MercadoLivreClientMergeService
{
    public const FIELD_MERGED_INTO = 'merged_into';
    public const REASON_USER = 'com_usuario';
    public const REASON_DOCUMENT = 'documento_diferente';
    public const REASON_COMPANY = 'vinculo_outra_empresa';
    public const REASON_LINK = 'outro_vinculo';
    public const REASON_ORIGIN = 'nao_criada_pela_importacao';
    public const REASON_BUYERS = 'mais_de_um_comprador';
    public const REASON_ADDRESS = 'endereco_igual';
    public const REASON_EXTRA = 'dado_extra';
    public const REASON_REFERENCE = 'referenciada_por:';

    private const BACKUP_TYPE = 'mercadolivre-client-merge';
    private const CHUNK = 500;
    /** The import creates the person and then the order, in the same run. */
    private const CREATED_WITH_ORDER_SECONDS = 120;
    /** Columns that follow the person. Any other column pointing to a repeated person leaves the group out. */
    private const MOVED = [
        'orders' => ['client_id', 'payer_people_id', 'retrieve_people_id', 'delivery_people_id', 'retrieve_contact_id', 'delivery_contact_id'],
        'invoice' => ['payer_id', 'receiver_id'],
        'invoice_tax' => ['client_id'],
        'address' => ['people_id'],
        'document' => ['people_id'],
        'email' => ['people_id'],
        'phone' => ['people_id'],
        'tasks' => ['client_id'],
    ];
    /** Checked one by one, with their own reasons. */
    private const CHECKED = ['people_link.people_id', 'people_link.company_id', 'users.people_id'];

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly MercadoLivreOrderBuyerReader $reader,
        private readonly MercadoLivreBuyerRegistry $registry,
    ) {
    }

    /** What would change. Reads the database and, for clients without a buyer id, Mercado Livre. Writes nothing. */
    public function plan(int $companyId): array
    {
        $this->assertCompany($companyId);

        return $this->compute($companyId, $this->fetchBuyers($companyId));
    }

    /** Counts only, without any customer data. */
    public function summarize(array $plan): array
    {
        $sizes = [];
        $reasons = [];
        $moved = 0;
        foreach ($plan['merges'] as $merge) {
            $sizes[$merge['people']] = ($sizes[$merge['people']] ?? 0) + 1;
            $moved += count($merge['repeated']);
        }
        foreach ($plan['left_out'] as $group) {
            foreach ($group['reasons'] as $reason) {
                $reasons[$reason] = ($reasons[$reason] ?? 0) + 1;
            }
        }
        ksort($sizes);
        ksort($reasons);

        return $plan['totals'] + [
            'buyers' => $plan['buyers'],
            'to_identify' => count($plan['identify']),
            'groups_to_merge' => count($plan['merges']),
            'people_to_merge' => $moved,
            'percent_of_clients' => $plan['totals']['clients'] > 0 ? round(100 * $moved / $plan['totals']['clients'], 1) : 0.0,
            'groups_by_number_of_people' => $sizes,
            'most_orders_in_a_group' => $plan['most_orders'],
            'groups_left_out' => count($plan['left_out']),
            'people_left_out' => array_sum(array_column($plan['left_out'], 'people')),
            'left_out_reasons' => $reasons,
            'without_buyer_id' => $plan['without_buyer_id'],
            'several_buyer_ids' => $plan['several_buyer_ids'],
            'pending' => count($plan['identify']) + $moved,
        ];
    }

    /**
     * @return array{identified: int, merged_people: int, moved_rows: array<string, int>, backup: ?string}
     */
    public function apply(int $companyId, string $backupDir, float $maxPercent = 60.0, int $maxOrders = 50): array
    {
        $this->assertCompany($companyId);
        $fetched = $this->fetchBuyers($companyId);
        $connection = $this->connection();
        $connection->beginTransaction();
        try {
            $plan = $this->compute($companyId, $fetched);
            $summary = $this->summarize($plan);
            if ($summary['percent_of_clients'] > $maxPercent || $plan['most_orders'] > $maxOrders) {
                throw new \InvalidArgumentException(sprintf('Fora do limite de segurança (%s%% dos clientes, até %d pedidos por comprador). Nada foi alterado.', $summary['percent_of_clients'], $plan['most_orders']));
            }
            $backup = ['people' => [], 'moves' => [], 'links' => [], 'extra' => []];
            foreach ($plan['identify'] as $peopleId => $buyerId) {
                $this->addExtra($backup, $peopleId, MercadoLivreBuyerRegistry::FIELD, (string) $buyerId);
            }
            $into = [];
            foreach ($plan['merges'] as $merge) {
                foreach ($merge['repeated'] as $peopleId) {
                    $into[$peopleId] = $merge['main'];
                }
            }
            $this->merge($companyId, $into, $backup);
            if ($this->totals($companyId) !== ['clients' => $plan['totals']['clients'] - count($into)] + $plan['totals']) {
                throw new \RuntimeException('As vendas mudaram durante a execução. Nada foi alterado; rode de novo.');
            }
            $file = $backup['extra'] === [] && $into === [] ? null : $this->writeBackup($backupDir, $companyId, $backup);
            $connection->commit();
        } catch (\Throwable $exception) {
            $connection->rollBack();
            throw $exception;
        }
        $rows = [];
        foreach ($backup['moves'] as $move) {
            $key = $move['table'] . '.' . $move['column'];
            $rows[$key] = ($rows[$key] ?? 0) + count($move['ids']);
        }

        return ['identified' => count($plan['identify']), 'merged_people' => count($into), 'moved_rows' => $rows, 'backup' => $file];
    }

    /**
     * Undoes one apply(). A row that changed since then is left alone and counted, so it can be repeated.
     *
     * @return array<string, mixed>
     */
    public function restore(string $file, bool $dryRun = false): array
    {
        $data = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
        if (!is_array($data) || ($data['type'] ?? '') !== self::BACKUP_TYPE) {
            throw new \InvalidArgumentException('Backup não encontrado ou inválido: ' . $file);
        }
        $connection = $this->connection();
        if (($data['database'] ?? null) !== $connection->getDatabase()) {
            throw new \InvalidArgumentException('Este backup é de outro banco de dados.');
        }
        $done = ['people' => 0, 'rows' => 0, 'links' => 0, 'extra' => 0];
        $expected = ['people' => count($data['people']), 'rows' => 0, 'links' => count($data['links']), 'extra' => count($data['extra'])];
        $connection->beginTransaction();
        try {
            $timestamps = $this->autoTimestamps();
            foreach ($data['people'] as $row) {
                $done['people'] += $connection->executeStatement(
                    'UPDATE people SET enable = ?, deleted = ?, deleted_at = ? WHERE id = ? AND deleted = 1',
                    [$row['enable'], $row['deleted'], $row['deleted_at'], $row['id']],
                );
            }
            foreach ($data['moves'] as $move) {
                if (!in_array($move['column'], self::MOVED[$move['table']] ?? [], true)) {
                    throw new \InvalidArgumentException('Backup inválido: ' . $move['table']);
                }
                $expected['rows'] += count($move['ids']);
                $done['rows'] += $this->repoint($move['table'], $move['column'], $move['ids'], $move['to'], $move['from'], $timestamps);
            }
            foreach ($data['links'] as $link) {
                $done['links'] += $connection->executeStatement(
                    'UPDATE people_link SET people_id = ?, enable = ? WHERE id = ? AND people_id = ? AND enable = ?',
                    [$link['from'], $link['enable'], $link['id'], $link['to'], $link['new_enable']],
                );
            }
            foreach ($data['extra'] as $row) {
                $done['extra'] += $connection->executeStatement(
                    "DELETE FROM extra_data WHERE id = ? AND entity_name = 'People' AND entity_id = ? AND data_value = ?",
                    [$row['id'], $row['people_id'], $row['value']],
                );
            }
            $dryRun ? $connection->rollBack() : $connection->commit();
        } catch (\Throwable $exception) {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
            throw $exception;
        }

        return ['dry_run' => $dryRun, 'in_backup' => $expected, 'restored' => $done];
    }

    /** @return array<array-key, string> remote order id => buyer id, only for sales whose client has no buyer id yet */
    private function fetchBuyers(int $companyId): array
    {
        $sales = $this->sales($companyId);
        $known = $this->storedBuyers(array_column($sales, 'client_id'));
        $missing = [];
        foreach ($sales as $sale) {
            if (!isset($known[(int) $sale['client_id']]) && trim((string) $sale['external_code']) !== '') {
                $missing[trim((string) $sale['external_code'])] = (string) $sale['order_date'];
            }
        }

        return $this->reader->buyers($companyId, $missing);
    }

    /** @param array<array-key, string> $fetched */
    private function compute(int $companyId, array $fetched): array
    {
        $sales = $this->sales($companyId);
        $orders = [];
        foreach ($sales as $sale) {
            $orders[(int) $sale['client_id']][] = $sale;
        }
        $stored = $this->storedBuyers(array_keys($orders));
        $plan = ['totals' => $this->totals($companyId), 'buyers' => 0, 'identify' => [], 'merges' => [], 'left_out' => [], 'most_orders' => 0, 'without_buyer_id' => 0, 'several_buyer_ids' => 0];
        $groups = [];
        $several = [];
        foreach ($orders as $peopleId => $rows) {
            $buyers = $stored[$peopleId] ?? [];
            foreach ($rows as $row) {
                $buyer = $fetched[trim((string) $row['external_code'])] ?? null;
                if ($buyer !== null) {
                    $buyers[$buyer] = true;
                }
            }
            if ($buyers === []) {
                ++$plan['without_buyer_id'];
                continue;
            }
            if (count($buyers) > 1) {
                ++$plan['several_buyer_ids'];
                $several[$peopleId] = true;
            } elseif (!isset($stored[$peopleId])) {
                $plan['identify'][$peopleId] = (string) array_key_first($buyers);
            }
            foreach (array_keys($buyers) as $buyer) {
                $groups[$buyer][] = $peopleId;
            }
        }
        $plan['buyers'] = count($groups);
        $groups = array_filter($groups, static fn (array $people): bool => count($people) > 1);
        $candidates = $groups === [] ? [] : array_values(array_unique(array_merge(...array_values($groups))));
        $facts = $this->facts($companyId, $candidates, $orders);
        foreach ($groups as $people) {
            sort($people);
            $reasons = [];
            $types = [];
            $addresses = [];
            $count = 0;
            foreach ($people as $peopleId) {
                $count += count($orders[$peopleId]);
                $reasons += $facts['reasons'][$peopleId] ?? [];
                if (isset($several[$peopleId])) {
                    $reasons[self::REASON_BUYERS] = true;
                }
                foreach ($facts['documents'][$peopleId] ?? [] as $type) {
                    isset($types[$type]) ? $reasons[self::REASON_DOCUMENT] = true : $types[$type] = true;
                }
                foreach ($facts['addresses'][$peopleId] ?? [] as $address) {
                    isset($addresses[$address]) ? $reasons[self::REASON_ADDRESS] = true : $addresses[$address] = true;
                }
            }
            if ($reasons !== []) {
                $plan['left_out'][] = ['people' => count($people), 'reasons' => array_keys($reasons)];
                continue;
            }
            $plan['most_orders'] = max($plan['most_orders'], $count);
            // The one with a document, then with an e-mail, then the oldest.
            $main = $people[0];
            foreach ($people as $peopleId) {
                if (($facts['weight'][$peopleId] ?? 0) > ($facts['weight'][$main] ?? 0)) {
                    $main = $peopleId;
                }
            }
            $plan['merges'][] = ['main' => $main, 'repeated' => array_values(array_diff($people, [$main])), 'people' => count($people), 'orders' => $count];
        }

        return $plan;
    }

    /**
     * @param list<int> $people
     * @param array<int, list<array<string, mixed>>> $orders
     */
    private function facts(int $companyId, array $people, array $orders): array
    {
        $facts = ['reasons' => [], 'documents' => [], 'addresses' => [], 'weight' => []];
        if ($people === []) {
            return $facts;
        }
        $flag = static function (iterable $ids, string $reason) use (&$facts): void {
            foreach ($ids as $id) {
                $facts['reasons'][(int) $id][$reason] = true;
            }
        };
        $created = [];
        foreach ($this->rows('SELECT id, register_date FROM people WHERE id IN (?)', $people) as $row) {
            $created[(int) $row['id']] = (string) $row['register_date'];
        }
        foreach ($people as $id) {
            if (!self::createdWithOrder($created[$id] ?? '', $orders[$id] ?? [])) {
                $flag([$id], self::REASON_ORIGIN);
            }
        }
        $flag(array_column($this->rows('SELECT DISTINCT people_id AS id FROM users WHERE people_id IN (?)', $people), 'id'), self::REASON_USER);
        $flag(array_column($this->rows('SELECT DISTINCT client_id AS id FROM orders WHERE client_id IN (?) AND provider_id <> ' . $companyId, $people), 'id'), self::REASON_COMPANY);
        $flag(array_column($this->rows('SELECT DISTINCT company_id AS id FROM people_link WHERE company_id IN (?)', $people), 'id'), self::REASON_COMPANY);
        foreach ($this->rows('SELECT people_id, company_id, link_type FROM people_link WHERE people_id IN (?)', $people) as $row) {
            if ((int) $row['company_id'] !== $companyId) {
                $flag([$row['people_id']], self::REASON_COMPANY);
            } elseif ($row['link_type'] !== 'client') {
                $flag([$row['people_id']], self::REASON_LINK);
            }
        }
        $flag(array_column($this->rows(
            "SELECT DISTINCT d.entity_id AS id FROM extra_data d JOIN extra_fields f ON f.id = d.extra_fields_id
              WHERE d.entity_name = 'People' AND d.entity_id IN (?) AND NOT (f.context = '" . MercadoLivreBuyerRegistry::CONTEXT . "' AND f.field_name = '" . MercadoLivreBuyerRegistry::FIELD . "')",
            $people,
        ), 'id'), self::REASON_EXTRA);
        foreach ($this->rows('SELECT people_id, document_type_id FROM document WHERE people_id IN (?)', $people) as $row) {
            $facts['documents'][(int) $row['people_id']][] = (int) $row['document_type_id'];
            $facts['weight'][(int) $row['people_id']] = 2;
        }
        foreach ($this->rows('SELECT DISTINCT people_id FROM email WHERE people_id IN (?)', $people) as $row) {
            $facts['weight'][(int) $row['people_id']] ??= 1;
        }
        foreach ($this->rows('SELECT people_id, number, street_id, complement FROM address WHERE people_id IN (?)', $people) as $row) {
            $facts['addresses'][(int) $row['people_id']][] = mb_strtolower($row['street_id'] . '|' . $row['number'] . '|' . trim((string) $row['complement']));
        }
        foreach ($this->references() as [$table, $column]) {
            $name = $table . '.' . $column;
            if (!in_array($name, self::CHECKED, true) && !in_array($column, self::MOVED[$table] ?? [], true)) {
                $flag(array_column($this->rows("SELECT DISTINCT `$column` AS id FROM `$table` WHERE `$column` IN (?)", $people), 'id'), self::REASON_REFERENCE . $name);
            }
        }

        return $facts;
    }

    /** True when the person was born with one of its sales: proof that the import created it. */
    private static function createdWithOrder(string $registered, array $orders): bool
    {
        $person = strtotime($registered);
        foreach ($orders as $order) {
            $snapshot = json_decode((string) ($order['operational_snapshot'] ?? ''), true);
            // Same clock as register_date, so the offset is dropped.
            $at = strtotime(substr((string) ($snapshot['appliedAt'] ?? ''), 0, 19));
            if ($person !== false && $at !== false && abs($at - $person) <= self::CREATED_WITH_ORDER_SECONDS) {
                return true;
            }
        }

        return false;
    }

    /** @param array<int, int> $into repeated person => main person */
    private function merge(int $companyId, array $into, array &$backup): void
    {
        $connection = $this->connection();
        $timestamps = $this->autoTimestamps();
        $existing = array_map(static fn (array $reference): string => implode('.', $reference), $this->references());
        foreach (self::MOVED as $table => $columns) {
            foreach ($columns as $column) {
                if ($into === [] || !in_array($table . '.' . $column, $existing, true)) {
                    continue;
                }
                $ids = [];
                foreach ($this->rows("SELECT id, `$column` AS person FROM `$table` WHERE `$column` IN (?) ORDER BY id", array_keys($into)) as $row) {
                    $ids[(int) $row['person']][] = (int) $row['id'];
                }
                foreach ($ids as $from => $rows) {
                    if ($this->repoint($table, $column, $rows, $from, $into[$from], $timestamps) !== count($rows)) {
                        throw new \RuntimeException("Nem todas as linhas de $table foram movidas. Nada foi alterado.");
                    }
                    $backup['moves'][] = ['table' => $table, 'column' => $column, 'from' => $from, 'to' => $into[$from], 'ids' => $rows];
                }
            }
        }
        $linked = array_flip(array_map('intval', array_column($into === [] ? [] : $this->rows(
            "SELECT people_id FROM people_link WHERE people_id IN (?) AND link_type = 'client' AND company_id = " . $companyId,
            array_values(array_unique($into)),
        ), 'people_id')));
        foreach ($into === [] ? [] : $this->rows('SELECT id, people_id, enable FROM people_link WHERE people_id IN (?) ORDER BY id', array_keys($into)) as $row) {
            $from = (int) $row['people_id'];
            $link = ['id' => (int) $row['id'], 'from' => $from, 'to' => $from, 'enable' => (int) $row['enable'], 'new_enable' => 0];
            if (!isset($linked[$into[$from]])) {
                $linked[$into[$from]] = true;
                $link = ['to' => $into[$from], 'new_enable' => $link['enable']] + $link;
            }
            $connection->executeStatement('UPDATE people_link SET people_id = ?, enable = ? WHERE id = ?', [$link['to'], $link['new_enable'], $link['id']]);
            $backup['links'][] = $link;
        }
        foreach ($into === [] ? [] : $this->rows('SELECT id, enable, deleted, deleted_at FROM people WHERE id IN (?) ORDER BY id', array_keys($into)) as $row) {
            $backup['people'][] = ['id' => (int) $row['id'], 'enable' => (int) $row['enable'], 'deleted' => (int) $row['deleted'], 'deleted_at' => $row['deleted_at']];
            $connection->executeStatement('UPDATE people SET enable = 0, deleted = 1, deleted_at = ? WHERE id = ?', [date('Y-m-d H:i:s'), $row['id']]);
            $this->addExtra($backup, (int) $row['id'], self::FIELD_MERGED_INTO, (string) $into[(int) $row['id']]);
        }
    }

    /** @param list<int> $ids @param array<string, list<string>> $timestamps */
    private function repoint(string $table, string $column, array $ids, int $from, int $to, array $timestamps): int
    {
        $set = "`$column` = ?";
        foreach ($timestamps[$table] ?? [] as $timestamp) {
            $set .= ", `$timestamp` = `$timestamp`";
        }
        $changed = 0;
        foreach (array_chunk($ids, self::CHUNK) as $chunk) {
            $changed += $this->connection()->executeStatement(
                "UPDATE `$table` SET $set WHERE id IN (?) AND `$column` = ?",
                [$to, $chunk, $from],
                [1 => ArrayParameterType::INTEGER],
            );
        }

        return $changed;
    }

    private function addExtra(array &$backup, int $peopleId, string $field, string $value): void
    {
        $id = $this->registry->add($peopleId, $field, $value);
        if ($id !== null) {
            $backup['extra'][] = ['id' => $id, 'people_id' => $peopleId, 'value' => $value];
        }
    }

    /** Sales with an active client other than the company itself. @return list<array<string, mixed>> */
    private function sales(int $companyId): array
    {
        return $this->connection()->fetchAllAssociative(
            "SELECT o.id, o.client_id, o.external_code, o.order_date, o.operational_snapshot FROM orders o JOIN people p ON p.id = o.client_id AND p.deleted = 0
              WHERE o.provider_id = ? AND o.app = ? AND o.order_type = 'sale' AND o.client_id <> o.provider_id ORDER BY o.id",
            [$companyId, MercadoLivreBuyerRegistry::CONTEXT],
        );
    }

    /** @return array{sales: int, sales_without_client: int, sales_amount: string, clients: int} */
    private function totals(int $companyId): array
    {
        $row = $this->connection()->fetchAssociative(
            "SELECT COUNT(*) AS sales, SUM(client_id IS NULL) AS missing, COALESCE(SUM(price), 0) AS amount, COUNT(DISTINCT client_id) AS clients
               FROM orders WHERE provider_id = ? AND app = ? AND order_type = 'sale'",
            [$companyId, MercadoLivreBuyerRegistry::CONTEXT],
        );

        return ['clients' => (int) $row['clients'], 'sales' => (int) $row['sales'], 'sales_without_client' => (int) $row['missing'], 'sales_amount' => (string) $row['amount']];
    }

    /** @param list<int|string|null> $people @return array<int, array<array-key, true>> person => buyer ids */
    private function storedBuyers(array $people): array
    {
        $stored = [];
        foreach ($this->rows(
            "SELECT d.entity_id, d.data_value FROM extra_data d JOIN extra_fields f ON f.id = d.extra_fields_id
              WHERE d.entity_name = 'People' AND f.context = '" . MercadoLivreBuyerRegistry::CONTEXT . "' AND f.field_name = '" . MercadoLivreBuyerRegistry::FIELD . "' AND d.entity_id IN (?)",
            array_values(array_unique(array_map('intval', $people))),
        ) as $row) {
            $stored[(int) $row['entity_id']][(string) $row['data_value']] = true;
        }

        return $stored;
    }

    /** Declared foreign keys to people plus columns with a conventional name. @return list<array{0: string, 1: string}> */
    private function references(): array
    {
        return array_map('array_values', $this->connection()->fetchAllAssociative(
            "SELECT c.TABLE_NAME AS t, c.COLUMN_NAME AS c FROM information_schema.COLUMNS c
               JOIN information_schema.TABLES b ON b.TABLE_SCHEMA = c.TABLE_SCHEMA AND b.TABLE_NAME = c.TABLE_NAME AND b.TABLE_TYPE = 'BASE TABLE'
               LEFT JOIN (SELECT TABLE_NAME, COLUMN_NAME, MAX(REFERENCED_TABLE_NAME = 'people') AS person FROM information_schema.KEY_COLUMN_USAGE
                           WHERE TABLE_SCHEMA = DATABASE() AND REFERENCED_TABLE_NAME IS NOT NULL GROUP BY TABLE_NAME, COLUMN_NAME) k
                 ON k.TABLE_NAME = c.TABLE_NAME AND k.COLUMN_NAME = c.COLUMN_NAME
              WHERE c.TABLE_SCHEMA = DATABASE()
                AND (k.person = 1 OR (k.person IS NULL AND c.DATA_TYPE IN ('int', 'bigint')
                     AND c.COLUMN_NAME IN ('people_id', 'client_id', 'customer_id', 'payer_id', 'payer_people_id', 'contact_id', 'people_client_id')))
              ORDER BY c.TABLE_NAME, c.COLUMN_NAME",
        ));
    }

    /** Columns that MySQL would touch by itself on an update. @return array<string, list<string>> */
    private function autoTimestamps(): array
    {
        $columns = [];
        foreach ($this->connection()->fetchAllAssociative(
            "SELECT TABLE_NAME AS t, COLUMN_NAME AS c FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND LOWER(EXTRA) LIKE '%on update%'",
        ) as $row) {
            $columns[(string) $row['t']][] = (string) $row['c'];
        }

        return $columns;
    }

    /** @param list<int> $ids bound to the only "IN (?)" of $sql @return list<array<string, mixed>> */
    private function rows(string $sql, array $ids): array
    {
        $rows = [];
        foreach (array_chunk($ids, self::CHUNK) as $chunk) {
            array_push($rows, ...$this->connection()->fetchAllAssociative($sql, [$chunk], [ArrayParameterType::INTEGER]));
        }

        return $rows;
    }

    private function writeBackup(string $dir, int $companyId, array $backup): string
    {
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new \RuntimeException('Não foi possível criar a pasta do backup: ' . $dir);
        }
        $database = (string) $this->connection()->getDatabase();
        $file = sprintf('%s/%s-%s-c%d-%s.json', rtrim($dir, '/'), self::BACKUP_TYPE, preg_replace('/\W+/', '_', $database), $companyId, date('Ymd-His'));
        $json = json_encode(['type' => self::BACKUP_TYPE, 'created_at' => date('c'), 'database' => $database, 'company' => $companyId] + $backup, JSON_THROW_ON_ERROR);
        if (file_exists($file) || file_put_contents($file, $json) !== strlen($json)) {
            throw new \RuntimeException('Não foi possível gravar o backup: ' . $file);
        }
        chmod($file, 0600);

        return $file;
    }

    private function assertCompany(int $companyId): void
    {
        if ($companyId <= 0 || $this->connection()->fetchOne('SELECT id FROM people WHERE id = ?', [$companyId]) === false) {
            throw new \InvalidArgumentException('Informe --company (empresa existente).');
        }
    }

    private function connection(): Connection
    {
        return $this->entityManager->getConnection();
    }
}
