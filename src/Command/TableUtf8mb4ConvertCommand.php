<?php

namespace ControleOnline\Command;

use ControleOnline\Service\DatabaseSwitchService;
use ControleOnline\Service\LoggerService;
use ControleOnline\Service\SkyNetService;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\HttpKernel\KernelInterface;
use Symfony\Component\Lock\LockFactory;

/**
 * Converts a tenant table to utf8mb4 without blocking its queue (api-platform-integration#226).
 *
 * MariaDB 10.x rebuilds the table to change a column character set and blocks writes meanwhile, so the table is
 * copied instead: a shadow table in utf8mb4 is filled in id batches while the queue keeps writing to the original;
 * then the delta (new, changed and deleted rows) is synced, and under a short write lock the last delta is copied
 * and the tables are swapped by RENAME. The original stays as {table}_old_{Ymd} (a full copy, kept 7 days;
 * --cleanup-old drops older ones).
 *
 *   integration:table:utf8mb4 --domain=api.example.com --dry-run          rows, size, charsets, FKs, triggers
 *   integration:table:utf8mb4 --domain=api.example.com --backup           gzip JSON lines of the table first
 *   integration:table:utf8mb4 --domain=api.example.com --max-minutes=20   copy only (resumable), no swap
 *   integration:table:utf8mb4 --domain=api.example.com --swap             copy what is left, sync, swap
 *   integration:table:utf8mb4 --domain=api.example.com --cleanup-old      drop {table}_old_* older than 7 days
 */
#[AsCommand(name: 'integration:table:utf8mb4', description: 'Converte uma tabela do tenant para utf8mb4 por tabela-sombra, cópia em lotes e RENAME, sem travar a fila.')]
class TableUtf8mb4ConvertCommand extends DefaultCommand
{
    private const SHADOW_SUFFIX = '__utf8mb4';
    private const OLD_INFIX = '_old_';
    private const KEEP_OLD_DAYS = 7;

    public function __construct(
        LockFactory $lockFactory,
        DatabaseSwitchService $databaseSwitchService,
        LoggerService $loggerService,
        SkyNetService $skyNetService,
        private readonly EntityManagerInterface $entityManager,
        private readonly KernelInterface $kernel,
    ) {
        $this->lockFactory = $lockFactory;
        $this->databaseSwitchService = $databaseSwitchService;
        $this->loggerService = $loggerService;
        $this->skyNetService = $skyNetService;
        parent::__construct('integration:table:utf8mb4');
    }

    protected function configure(): void
    {
        $this
            ->addOption('table', null, InputOption::VALUE_REQUIRED, 'Tabela a converter', 'integration')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'So mede: linhas, tamanho, charsets, FKs e triggers')
            ->addOption('backup', null, InputOption::VALUE_NONE, 'Grava a tabela em var/backups (gzip JSON lines) antes de copiar')
            ->addOption('batch', null, InputOption::VALUE_REQUIRED, 'Linhas por lote', '2000')
            ->addOption('max-minutes', null, InputOption::VALUE_REQUIRED, 'Tempo maximo de copia nesta execucao (retoma na proxima)', '25')
            ->addOption('swap', null, InputOption::VALUE_NONE, 'Depois da copia, sincroniza o delta e troca as tabelas')
            ->addOption('cleanup-old', null, InputOption::VALUE_NONE, 'Apaga {tabela}_old_* com mais de 7 dias');
    }

    protected function runCommand(): int
    {
        if (trim((string) $this->input->getOption('domain')) === '') {
            $this->addLog('[integration:table:utf8mb4] --domain e obrigatorio (um tenant por vez).');

            return Command::FAILURE;
        }

        $table = (string) $this->input->getOption('table');
        if (!preg_match('/^[a-z0-9_]{1,40}$/', $table)) {
            $this->addLog('[integration:table:utf8mb4] nome de tabela invalido.');

            return Command::FAILURE;
        }

        $connection = $this->entityManager->getConnection();
        $schema = (string) $connection->fetchOne('SELECT DATABASE()');
        $tag = sprintf('[integration:table:utf8mb4] db=%s table=%s', $schema, $table);

        if ((bool) $this->input->getOption('cleanup-old')) {
            return $this->cleanupOld($connection, $table, $tag);
        }

        $info = $this->inspect($connection, $table);
        if ($info === null) {
            $this->addLog($tag . ' | tabela nao existe');

            return Command::FAILURE;
        }
        $this->report($tag, $info);

        $blockers = $this->blockers($info);
        if ($blockers !== []) {
            $this->addLog($tag . ' | nao converte: ' . implode('; ', $blockers));

            return Command::FAILURE;
        }
        if ($info['pending_columns'] === []) {
            $this->addLog($tag . ' | ja esta em utf8mb4, nada a fazer');

            return Command::SUCCESS;
        }
        if ((bool) $this->input->getOption('dry-run')) {
            $this->addLog($tag . ' | dry-run: nada alterado');

            return Command::SUCCESS;
        }

        if ((bool) $this->input->getOption('backup')) {
            $started = microtime(true);
            [$file, $rows] = $this->backup($connection, $table, $info['columns']);
            $this->addLog(sprintf('%s | backup=%s | rows=%d | %.1fs', $tag, $file, $rows, microtime(true) - $started));
        }

        $shadow = $table . self::SHADOW_SUFFIX;
        $this->prepareShadow($connection, $table, $shadow, $info, $tag);

        $columns = array_map(static fn (array $c): string => (string) $c['COLUMN_NAME'], $info['columns']);
        $batch = max(100, min(20000, (int) $this->input->getOption('batch')));
        $deadline = microtime(true) + 60 * max(1, (int) $this->input->getOption('max-minutes'));

        $connection->executeStatement('SET SESSION foreign_key_checks = 0');
        try {
            $copied = $this->copyNew($connection, $table, $shadow, $columns, $batch, $deadline, $tag);
            $left = (int) $connection->fetchOne(sprintf(
                'SELECT COUNT(*) FROM `%s` WHERE `id` > (SELECT COALESCE(MAX(`id`), 0) FROM `%s`)',
                $table,
                $shadow
            ));
            $this->addLog(sprintf('%s | copiadas nesta execucao=%d | faltam=%d', $tag, $copied, $left));
            if ($left > 0 || !(bool) $this->input->getOption('swap')) {
                $this->addLog($tag . ($left > 0 ? ' | tempo esgotado: rode de novo para continuar' : ' | copia completa; rode com --swap para trocar'));

                return Command::SUCCESS;
            }

            // Delta without lock: the queue keeps writing; this leaves little for the locked step.
            $started = microtime(true);
            $delta = $this->syncDelta($connection, $table, $shadow, $columns, $batch, false);
            $this->addLog(sprintf('%s | delta sem trava: %s | %.1fs', $tag, json_encode($delta), microtime(true) - $started));

            return $this->swap($connection, $table, $shadow, $columns, $batch, $tag);
        } finally {
            $connection->executeStatement('SET SESSION foreign_key_checks = 1');
        }
    }

    /** @return array<string, mixed>|null */
    private function inspect(Connection $connection, string $table): ?array
    {
        $status = $connection->fetchAssociative(
            'SELECT TABLE_ROWS, DATA_LENGTH, INDEX_LENGTH, TABLE_COLLATION, AUTO_INCREMENT, ENGINE
               FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t',
            ['t' => $table]
        );
        if ($status === false) {
            return null;
        }

        $columns = $connection->fetchAllAssociative(
            'SELECT COLUMN_NAME, COLUMN_TYPE, CHARACTER_SET_NAME, COLLATION_NAME, COLUMN_KEY, EXTRA
               FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t
              ORDER BY ORDINAL_POSITION',
            ['t' => $table]
        );

        return [
            'status' => $status,
            'version' => (string) $connection->fetchOne('SELECT VERSION()'),
            'rows' => (int) $connection->fetchOne(sprintf('SELECT COUNT(*) FROM `%s`', $table)),
            'max_id' => (int) $connection->fetchOne(sprintf('SELECT COALESCE(MAX(`id`), 0) FROM `%s`', $table)),
            'columns' => $columns,
            'pending_columns' => array_values(array_map(
                static fn (array $c): string => $c['COLUMN_NAME'] . ' ' . $c['CHARACTER_SET_NAME'],
                array_filter($columns, static fn (array $c): bool => $c['CHARACTER_SET_NAME'] !== null && $c['CHARACTER_SET_NAME'] !== 'utf8mb4')
            )),
            'fks_out' => $connection->fetchAllAssociative(
                'SELECT k.CONSTRAINT_NAME, k.COLUMN_NAME, k.REFERENCED_TABLE_NAME, k.REFERENCED_COLUMN_NAME, r.UPDATE_RULE, r.DELETE_RULE
                   FROM information_schema.KEY_COLUMN_USAGE k
                   JOIN information_schema.REFERENTIAL_CONSTRAINTS r
                     ON r.CONSTRAINT_SCHEMA = k.CONSTRAINT_SCHEMA AND r.CONSTRAINT_NAME = k.CONSTRAINT_NAME
                  WHERE k.TABLE_SCHEMA = DATABASE() AND k.TABLE_NAME = :t AND k.REFERENCED_TABLE_NAME IS NOT NULL
                  ORDER BY k.CONSTRAINT_NAME, k.ORDINAL_POSITION',
                ['t' => $table]
            ),
            'fks_in' => $connection->fetchAllAssociative(
                'SELECT TABLE_NAME, CONSTRAINT_NAME FROM information_schema.KEY_COLUMN_USAGE
                  WHERE REFERENCED_TABLE_SCHEMA = DATABASE() AND REFERENCED_TABLE_NAME = :t AND TABLE_NAME <> :t',
                ['t' => $table]
            ),
            'triggers' => $connection->fetchFirstColumn(
                'SELECT TRIGGER_NAME FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE() AND EVENT_OBJECT_TABLE = :t',
                ['t' => $table]
            ),
        ];
    }

    private function report(string $tag, array $info): void
    {
        $status = $info['status'];
        $this->addLog(sprintf(
            '%s | server=%s | engine=%s | rows=%d | max_id=%d | data=%.1fMB | index=%.1fMB | collation=%s | auto_increment=%s',
            $tag,
            $info['version'],
            $status['ENGINE'],
            $info['rows'],
            $info['max_id'],
            ((int) $status['DATA_LENGTH']) / 1048576,
            ((int) $status['INDEX_LENGTH']) / 1048576,
            $status['TABLE_COLLATION'],
            $status['AUTO_INCREMENT'] ?? '-'
        ));
        $this->addLog(sprintf(
            '%s | colunas fora de utf8mb4: %s | fks_saida=%d | fks_entrada=%d | triggers=%d',
            $tag,
            $info['pending_columns'] === [] ? '-' : implode(', ', $info['pending_columns']),
            count($info['fks_out']),
            count($info['fks_in']),
            count($info['triggers'])
        ));
    }

    /** @return list<string> */
    private function blockers(array $info): array
    {
        $blockers = [];
        $id = array_values(array_filter($info['columns'], static fn (array $c): bool => $c['COLUMN_NAME'] === 'id'))[0] ?? null;
        if ($id === null || $id['COLUMN_KEY'] !== 'PRI' || !str_contains((string) $id['COLUMN_TYPE'], 'int')) {
            $blockers[] = 'precisa de chave primaria inteira `id`';
        }
        if ($info['fks_in'] !== []) {
            $blockers[] = 'outras tabelas referenciam esta (FK de entrada)';
        }
        if ($info['triggers'] !== []) {
            $blockers[] = 'a tabela tem triggers';
        }

        return $blockers;
    }

    private function prepareShadow(Connection $connection, string $table, string $shadow, array $info, string $tag): void
    {
        $exists = (bool) $connection->fetchOne(
            'SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t',
            ['t' => $shadow]
        );
        if ($exists) {
            $this->addLog($tag . ' | tabela-sombra ja existe: retomando a copia');

            return;
        }

        $collation = self::utf8mb4Collation((string) $info['status']['TABLE_COLLATION']);
        $connection->executeStatement(sprintf('CREATE TABLE `%s` LIKE `%s`', $shadow, $table));
        $connection->executeStatement(sprintf('ALTER TABLE `%s` CONVERT TO CHARACTER SET utf8mb4 COLLATE %s', $shadow, $collation));

        $byName = [];
        foreach ($info['fks_out'] as $fk) {
            $byName[$fk['CONSTRAINT_NAME']][] = $fk;
        }
        foreach ($byName as $name => $parts) {
            $connection->executeStatement(sprintf(
                'ALTER TABLE `%s` ADD CONSTRAINT `%s` FOREIGN KEY (%s) REFERENCES `%s` (%s) ON DELETE %s ON UPDATE %s',
                $shadow,
                substr($name, 0, 58) . '_u8mb4',
                implode(', ', array_map(static fn (array $p): string => '`' . $p['COLUMN_NAME'] . '`', $parts)),
                $parts[0]['REFERENCED_TABLE_NAME'],
                implode(', ', array_map(static fn (array $p): string => '`' . $p['REFERENCED_COLUMN_NAME'] . '`', $parts)),
                $parts[0]['DELETE_RULE'],
                $parts[0]['UPDATE_RULE']
            ));
        }
        $this->addLog(sprintf('%s | tabela-sombra %s criada (%s, %d FKs)', $tag, $shadow, $collation, count($byName)));
    }

    public static function utf8mb4Collation(string $collation): string
    {
        if (preg_match('/^utf8(?:mb3|mb4)?_(.+)$/', $collation, $m) === 1) {
            return 'utf8mb4_' . $m[1];
        }

        return 'utf8mb4_unicode_ci';
    }

    private function copyNew(Connection $connection, string $table, string $shadow, array $columns, int $batch, float $deadline, string $tag): int
    {
        $list = self::columnList($columns);
        $copied = 0;
        $batches = 0;
        $started = microtime(true);
        while (microtime(true) < $deadline) {
            $last = (int) $connection->fetchOne(sprintf('SELECT COALESCE(MAX(`id`), 0) FROM `%s`', $shadow));
            $inserted = $connection->executeStatement(
                sprintf('INSERT INTO `%s` (%s) SELECT %s FROM `%s` WHERE `id` > :last ORDER BY `id` LIMIT %d', $shadow, $list, $list, $table, $batch),
                ['last' => $last],
                ['last' => ParameterType::INTEGER]
            );
            if ($inserted === 0) {
                break;
            }
            $copied += $inserted;
            if (++$batches % 50 === 0) {
                $this->addLog(sprintf('%s | copiando: %d linhas em %.0fs (ate id %d)', $tag, $copied, microtime(true) - $started, $last));
            }
        }

        return $copied;
    }

    /**
     * Brings the shadow in line with the table: rows added after the copy, rows deleted (queue cleanup) and rows
     * changed (status, retry). Text is compared as bytes, which are the same in utf8 and utf8mb4.
     */
    private function syncDelta(Connection $connection, string $table, string $shadow, array $columns, int $batch, bool $locked): array
    {
        $added = $this->copyNew($connection, $table, $shadow, $columns, $locked ? 1000000 : $batch, microtime(true) + 600, '');
        $deleted = $this->deleteGone($connection, $table, $shadow);
        $changed = $this->syncChanged($connection, $table, $shadow, $columns);

        return ['added' => $added, 'deleted' => $deleted, 'changed' => $changed];
    }

    private function deleteGone(Connection $connection, string $table, string $shadow): int
    {
        return $connection->executeStatement(sprintf(
            'DELETE s FROM `%s` AS s LEFT JOIN `%s` AS o ON o.`id` = s.`id` WHERE o.`id` IS NULL',
            $shadow,
            $table
        ));
    }

    private function syncChanged(Connection $connection, string $table, string $shadow, array $columns): int
    {
        $set = [];
        $same = [];
        foreach ($columns as $column) {
            if ($column === 'id') {
                continue;
            }
            $set[] = sprintf('s.`%1$s` = o.`%1$s`', $column);
            $same[] = sprintf('CAST(s.`%1$s` AS BINARY) <=> CAST(o.`%1$s` AS BINARY)', $column);
        }
        return $set === [] ? 0 : $connection->executeStatement(sprintf(
            'UPDATE `%s` AS s JOIN `%s` AS o ON o.`id` = s.`id` SET %s WHERE NOT (%s)',
            $shadow,
            $table,
            implode(', ', $set),
            implode(' AND ', $same)
        ));
    }

    private function swap(Connection $connection, string $table, string $shadow, array $columns, int $batch, string $tag): int
    {
        $old = $table . self::OLD_INFIX . date('Ymd');
        if ((bool) $connection->fetchOne('SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t', ['t' => $old])) {
            $old .= date('His');
        }

        $connection->executeStatement('SET SESSION lock_wait_timeout = 15');
        $lockedAt = microtime(true);
        $connection->executeStatement(sprintf(
            'LOCK TABLES `%1$s` WRITE, `%1$s` AS o WRITE, `%2$s` WRITE, `%2$s` AS s WRITE',
            $table,
            $shadow
        ));

        $path = 'lock+rename';
        try {
            $delta = $this->syncDelta($connection, $table, $shadow, $columns, $batch, true);
            $autoIncrement = (int) $connection->fetchOne(
                'SELECT AUTO_INCREMENT FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t',
                ['t' => $table]
            );
            $maxId = (int) $connection->fetchOne(sprintf('SELECT COALESCE(MAX(`id`), 0) FROM `%s`', $table));
            // A margin keeps new ids clear of rows the original may still take if the rename has to run unlocked.
            $connection->executeStatement(sprintf('ALTER TABLE `%s` AUTO_INCREMENT = %d', $shadow, max($autoIncrement, $maxId + 1) + 1000));

            try {
                $connection->executeStatement(sprintf('RENAME TABLE `%s` TO `%s`, `%s` TO `%s`', $table, $old, $shadow, $table));
            } catch (\Throwable $renameUnderLock) {
                $this->addLog($tag . ' | RENAME sob LOCK TABLES recusado: ' . $renameUnderLock->getMessage());
                $path = 'rename-unlocked';
            }
        } finally {
            $connection->executeStatement('UNLOCK TABLES');
        }

        if ($path === 'rename-unlocked') {
            // Atomic swap without the lock; rows written to the original in the instant before it are copied after.
            $connection->executeStatement(sprintf('RENAME TABLE `%s` TO `%s`, `%s` TO `%s`', $table, $old, $shadow, $table));
            // Only rows the original took after the locked sync (ids up to the margin) and their later changes;
            // nothing is deleted here, the new table already receives the queue.
            $list = self::columnList($columns);
            $added = $connection->executeStatement(
                sprintf('INSERT IGNORE INTO `%s` (%s) SELECT %s FROM `%s` WHERE `id` > :last', $table, $list, $list, $old),
                ['last' => $maxId ?? 0],
                ['last' => ParameterType::INTEGER]
            );
            $changed = $this->syncChanged($connection, $old, $table, $columns);
            $this->addLog(sprintf('%s | delta depois da troca: added=%d changed=%d', $tag, $added, $changed));
        }
        $lockSeconds = microtime(true) - $lockedAt;

        $this->addLog(sprintf(
            '%s | trocado (%s) | delta sob trava: %s | escrita bloqueada por %.2fs | antiga mantida como %s (%d dias)',
            $tag,
            $path,
            json_encode($delta ?? []),
            $lockSeconds,
            $old,
            self::KEEP_OLD_DAYS
        ));

        $check = $this->inspect($connection, $table);
        $this->report($tag . ' (depois)', $check ?? []);

        return Command::SUCCESS;
    }

    private function cleanupOld(Connection $connection, string $table, string $tag): int
    {
        $limit = date('Ymd', strtotime(sprintf('-%d days', self::KEEP_OLD_DAYS)));
        $tables = $connection->fetchFirstColumn(
            'SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE :p',
            ['p' => str_replace('_', '\\_', $table . self::OLD_INFIX) . '%']
        );
        $dropped = 0;
        foreach ($tables as $name) {
            if (preg_match('/' . preg_quote($table . self::OLD_INFIX, '/') . '(\d{8})/', (string) $name, $m) !== 1 || $m[1] >= $limit) {
                continue;
            }
            if ((bool) $this->input->getOption('dry-run')) {
                $this->addLog(sprintf('%s | dry-run: apagaria %s', $tag, $name));
                continue;
            }
            $connection->executeStatement(sprintf('DROP TABLE `%s`', $name));
            $this->addLog(sprintf('%s | apagada %s', $tag, $name));
            $dropped++;
        }
        $this->addLog(sprintf('%s | cleanup-old: %d apagadas (mantidas as de %s em diante)', $tag, $dropped, $limit));

        return Command::SUCCESS;
    }

    /** @return array{0: string, 1: int} */
    private function backup(Connection $connection, string $table, array $columns): array
    {
        $dir = $this->kernel->getProjectDir() . '/var/backups';
        if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new \RuntimeException('Cannot create ' . $dir);
        }
        $file = sprintf('%s/%s-%s-%s.jsonl.gz', $dir, $table, preg_replace('/[^a-z0-9_]+/i', '_', (string) $connection->fetchOne('SELECT DATABASE()')), date('Ymd-His'));
        $gz = gzopen($file, 'wb6');
        if ($gz === false) {
            throw new \RuntimeException('Cannot write ' . $file);
        }

        $rows = 0;
        $last = 0;
        try {
            do {
                $chunk = $connection->fetchAllAssociative(
                    sprintf('SELECT * FROM `%s` WHERE `id` > :last ORDER BY `id` LIMIT 5000', $table),
                    ['last' => $last],
                    ['last' => ParameterType::INTEGER]
                );
                foreach ($chunk as $row) {
                    gzwrite($gz, json_encode($row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) . "\n");
                    $last = (int) $row['id'];
                    $rows++;
                }
            } while ($chunk !== []);
        } finally {
            gzclose($gz);
        }
        @chmod($file, 0600);

        return [$file, $rows];
    }

    private static function columnList(array $columns): string
    {
        return implode(', ', array_map(static fn (string $c): string => '`' . $c . '`', $columns));
    }
}
