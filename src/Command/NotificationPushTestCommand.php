<?php

namespace ControleOnline\Command;

use ControleOnline\Entity\People;
use ControleOnline\Listener\TicketPushSubscriber;
use ControleOnline\Service\DatabaseSwitchService;
use ControleOnline\Service\LoggerService;
use ControleOnline\Service\TicketPushService;
use ControleOnline\Service\TicketRulesService;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Lock\LockFactory;

/**
 * Checks the request pushes of a person without ad-hoc scripts (api-platform-integration#267):
 * - the push tokens stored on the devices (app, android|web, device row), shown only as a hash;
 * - per company where the person works: who is warned of a new request (responders, admins), the company devices
 *   with their push tokens (person next to each token) and the last requests;
 * - sends a push marked [TESTE] to every token and prints the FCM answer per token (--dry-run only lists).
 *
 *   notification:push:test --domain=api.example.com --user=luiz.kim
 *   notification:push:test --domain=api.example.com --user=7 --company=1 --dry-run
 */
#[AsCommand(name: 'notification:push:test', description: 'Lista os tokens de push de um usuário (sem expor) e envia um push [TESTE] mostrando a resposta do FCM.')]
class NotificationPushTestCommand extends DefaultCommand
{
    public function __construct(
        LockFactory $lockFactory,
        DatabaseSwitchService $databaseSwitchService,
        LoggerService $loggerService,
        private readonly EntityManagerInterface $entityManager,
        private readonly TicketPushService $ticketPush,
        private readonly TicketRulesService $ticketRules,
        private readonly TicketPushSubscriber $ticketPushSubscriber,
    ) {
        $this->lockFactory = $lockFactory;
        $this->databaseSwitchService = $databaseSwitchService;
        $this->loggerService = $loggerService;
        parent::__construct('notification:push:test');
    }

    protected function configure(): void
    {
        $this
            ->addOption('user', null, InputOption::VALUE_REQUIRED, 'Login (e-mail, ou o começo antes do @) ou id do usuário/pessoa')
            ->addOption('company', null, InputOption::VALUE_REQUIRED, 'Só esta empresa (people id) no resumo de quem é avisado')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Só lista tokens e destinatários, não envia')
            ->addOption('title', null, InputOption::VALUE_REQUIRED, 'Título do push', '[TESTE] Push de chamados')
            ->addOption('body', null, InputOption::VALUE_REQUIRED, 'Texto do push', 'Teste do ERP: se você está vendo isto, o push de chamados chega neste aparelho.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (trim((string) $input->getOption('domain')) === '' || trim((string) $input->getOption('user')) === '') {
            $output->writeln('<error>Informe --domain=<domínio do tenant> e --user=<login ou id>.</error>');

            return Command::INVALID;
        }

        return parent::execute($input, $output);
    }

    public function addLog(string|iterable $messages, int $options = 0, ?string $logName = 'integration')
    {
        // Diagnostic command: print only, no log rows in the tenant.
        $this->output->writeln($messages, $options);
    }

    protected function runCommand(): int
    {
        $users = $this->findUsers(trim((string) $this->input->getOption('user')));
        if ($users === []) {
            $this->output->writeln('<error>Usuário não encontrado neste tenant.</error>');

            return Command::FAILURE;
        }
        $this->output->writeln('[notification:push:test] usuários');
        $this->render(['user_id', 'username', 'people_id', 'name'], $users);
        $peopleIds = array_values(array_unique(array_map(static fn($row) => (int) $row['people_id'], $users)));

        $entries = $this->ticketPush->tokenEntries($peopleIds);
        $this->output->writeln(sprintf('[notification:push:test] tokens de push: %d', count($entries)));
        $this->render(['device_id', 'app', 'platform', 'people_id', 'phone_id', 'token_hash', 'updated_at'], array_map(static fn($entry) => [
            $entry['deviceId'], $entry['app'], $entry['platform'], $entry['peopleId'], $entry['phoneId'] ?: '-', TicketPushService::tokenHash($entry['token']), $entry['updatedAt'],
        ], $entries));

        $this->companySummary($peopleIds);

        if ($this->input->getOption('dry-run')) {
            $this->output->writeln('[notification:push:test] --dry-run: nada enviado.');

            return Command::SUCCESS;
        }
        if ($entries === []) {
            $this->output->writeln('<comment>Nenhum token gravado: abra o app (Android) ou o ERP no navegador com a notificação permitida e logado com este usuário.</comment>');

            return Command::FAILURE;
        }

        $tokens = [];
        foreach ($entries as $entry) {
            $tokens[$entry['token']] = $entry['platform'];
        }
        $results = $this->ticketPush->deliver(
            $tokens,
            (string) $this->input->getOption('title'),
            (string) $this->input->getOption('body'),
            ['event' => 'push.test'],
            ['tag' => 'push-test'],
        );
        $this->output->writeln('[notification:push:test] resposta do FCM por token');
        $this->render(['token_hash', 'platform', 'ok', 'fcm'], array_map(static fn($result) => [
            $result['tokenHash'], $result['platform'], $result['ok'] ? 'sim' : 'NÃO', $result['ok'] ? $result['response'] : $result['error'],
        ], $results));
        $sent = count(array_filter($results, static fn($result) => $result['ok']));
        $this->output->writeln(sprintf('[notification:push:test] enviados %d de %d.', $sent, count($results)));

        return $sent > 0 ? Command::SUCCESS : Command::FAILURE;
    }

    /** @return list<array{user_id: int, username: string, people_id: int, name: string}> */
    private function findUsers(string $user): array
    {
        $sql = 'SELECT u.id AS user_id, u.username, u.people_id, COALESCE(NULLIF(p.alias, \'\'), p.name) AS name
                FROM users u LEFT JOIN people p ON p.id = u.people_id WHERE ';
        if (ctype_digit($user)) {
            $rows = $this->entityManager->getConnection()->fetchAllAssociative($sql . 'u.id = ? OR u.people_id = ? ORDER BY u.id', [(int) $user, (int) $user]);
        } elseif (str_contains($user, '@')) {
            $rows = $this->entityManager->getConnection()->fetchAllAssociative($sql . 'u.username = ? ORDER BY u.id', [$user]);
        } else {
            $rows = $this->entityManager->getConnection()->fetchAllAssociative($sql . '(u.username = ? OR u.username LIKE ?) ORDER BY u.id', [$user, $user . '@%']);
        }

        return $rows;
    }

    /** Who is warned of a new request in each company of the person, and the last requests there. */
    private function companySummary(array $peopleIds): void
    {
        $connection = $this->entityManager->getConnection();
        $company = (int) $this->input->getOption('company');
        $companies = $company > 0 ? [$company] : array_map('intval', $connection->fetchFirstColumn(
            'SELECT DISTINCT company_id FROM people_link WHERE people_id IN (?) AND link_type IN (?) AND enable = 1 ORDER BY company_id LIMIT 20',
            [$peopleIds, TicketPushSubscriber::ADMIN_LINKS],
            [ArrayParameterType::INTEGER, ArrayParameterType::STRING],
        ));
        if ($companies === []) {
            $this->output->writeln('[notification:push:test] o usuário não é owner/director/manager/admin de nenhuma empresa: só recebe chamados como responsável ou atendente.');

            return;
        }

        $rows = [];
        foreach ($companies as $companyId) {
            $people = $this->entityManager->getRepository(People::class)->find($companyId);
            if (!$people instanceof People) {
                continue;
            }
            $admins = array_map(static fn(People $p) => (int) $p->getId(), $this->ticketPushSubscriber->admins($people));
            foreach (TicketRulesService::TYPES as $type) {
                $responders = array_map(static fn(People $p) => (int) $p->getId(), $this->ticketRules->responders($people, $type));
                $warned = array_values(array_unique(array_merge($responders, $admins)));
                $rows[] = [
                    $companyId,
                    mb_substr((string) ($people->getAlias() ?: $people->getName()), 0, 30),
                    $type,
                    implode(',', $responders) ?: '-',
                    implode(',', $admins) ?: '-',
                    array_intersect($peopleIds, $warned) !== [] ? 'sim' : 'não',
                    (int) $connection->fetchOne(
                        'SELECT COUNT(*) FROM tasks WHERE provider_id = ? AND task_type = ? AND created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)',
                        [$companyId, $type]
                    ),
                ];
            }
        }
        $this->output->writeln('[notification:push:test] quem é avisado de chamado novo (ids de pessoa)');
        $this->render(['company', 'nome', 'tipo', 'atendentes', 'admins', 'usuário avisado', 'chamados 30d'], $rows);

        $this->companyDevices($companies);

        $recent = $connection->fetchAllAssociative(
            'SELECT t.id, t.provider_id, t.task_type, t.created_at, t.registered_by_id, t.client_id, t.task_for_id, t.ai_agent, t.announce
             FROM tasks t WHERE t.provider_id IN (?) AND t.task_type IN (?) ORDER BY t.id DESC LIMIT 10',
            [$companies, array_merge(TicketRulesService::TYPES, ['ia', 'triage'])],
            [ArrayParameterType::INTEGER, ArrayParameterType::STRING],
        );
        $this->output->writeln('[notification:push:test] últimos chamados dessas empresas');
        $this->render(['id', 'company', 'tipo', 'criado', 'aberto_por', 'cliente', 'responsável', 'ia', 'origem'], array_map(static fn($row) => [
            $row['id'], $row['provider_id'], $row['task_type'], $row['created_at'], $row['registered_by_id'], $row['client_id'],
            $row['task_for_id'] ?? '-', $row['ai_agent'] ?? '-', mb_substr((string) ($row['announce'] ?? ''), 0, 40),
        ], $recent));
    }

    /**
     * Devices configured for the companies (device_configs) and the push tokens on each, with the person
     * stored next to the token ("-" = token without person: order pushes reach it, request pushes do not).
     */
    private function companyDevices(array $companies): void
    {
        $rows = $this->entityManager->getConnection()->fetchAllAssociative(
            'SELECT d.id, GROUP_CONCAT(DISTINCT dc.device_type) AS types, GROUP_CONCAT(DISTINCT dc.people_id) AS companies, d.metadata
             FROM device_configs dc JOIN device d ON d.id = dc.device_id
             WHERE dc.people_id IN (?) GROUP BY d.id, d.metadata ORDER BY d.id DESC',
            [$companies],
            [ArrayParameterType::INTEGER],
        );
        $out = [];
        $withoutToken = 0;
        foreach ($rows as $row) {
            $metadata = json_decode((string) ($row['metadata'] ?? ''), true);
            $metadata = is_array($metadata) ? $metadata : [];
            $hint = trim(implode(' ', array_filter([
                is_array($metadata['browser'] ?? null) ? ($metadata['browser']['name'] ?? '') : '',
                $metadata['brand'] ?? $metadata['manufacturer'] ?? '',
                $metadata['model'] ?? $metadata['modelName'] ?? '',
                $metadata['appVersion'] ?? $metadata['version'] ?? '',
            ], static fn($value) => is_scalar($value) && (string) $value !== '')));
            $found = false;
            foreach ((array) ($metadata['pushTokens'] ?? []) as $app => $platforms) {
                foreach (['android', 'web'] as $platform) {
                    $entry = is_array($platforms) ? ($platforms[$platform] ?? null) : null;
                    $token = is_array($entry) ? trim((string) ($entry['deviceToken'] ?? '')) : '';
                    if ($token === '') {
                        continue;
                    }
                    $found = true;
                    $out[] = [$row['id'], $row['types'], $row['companies'], mb_substr($hint, 0, 30), $app, $platform,
                        (string) ($entry['peopleId'] ?? '') ?: '-', TicketPushService::tokenHash($token), (string) ($entry['updatedAt'] ?? '')];
                }
            }
            if (!$found) {
                $withoutToken++;
            }
        }
        $this->output->writeln(sprintf('[notification:push:test] aparelhos das empresas: %d, sem token de push: %d', count($rows), $withoutToken));
        $this->render(['device_id', 'tipo', 'empresas', 'aparelho', 'app', 'platform', 'people_id', 'token_hash', 'updated_at'], array_slice($out, 0, 40));
    }

    private function render(array $headers, array $rows): void
    {
        if ($rows === []) {
            $this->output->writeln('  (nada)');

            return;
        }
        $table = new Table($this->output);
        $table->setHeaders($headers);
        foreach ($rows as $row) {
            $table->addRow(array_map(static fn($value) => $value === null ? '' : (string) $value, array_values($row)));
        }
        $table->render();
    }
}
