<?php

namespace ControleOnline\Command;

use ControleOnline\Service\RealtimeFirebase\FirebaseMessagingAccount;
use ControleOnline\Service\RealtimeFirebase\RealtimeDatabaseClient;
use ControleOnline\Service\RealtimeFirebase\RealtimeFirebaseKeys;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Removes Realtime Database inbox items nobody read (api-community#1023). One run covers every tenant:
 * it only talks to Firebase. Age comes from the push id, so no database index is needed.
 */
#[AsCommand(name: 'integration:realtime-firebase:cleanup', description: 'Remove itens do inbox do Firebase com mais de N horas.')]
class RealtimeFirebaseCleanupCommand extends Command
{
    private const PAGE = 500;

    public function __construct(
        private FirebaseMessagingAccount $account,
        private RealtimeDatabaseClient $database,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('hours', null, InputOption::VALUE_REQUIRED, 'Idade mínima em horas', '24');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (!$this->account->isConfigured()) {
            $output->writeln('Firebase Realtime Database não configurado: nada a fazer.');

            return Command::SUCCESS;
        }

        $hours = max(1, (int) $input->getOption('hours'));
        $cutoff = RealtimeFirebaseKeys::pushIdPrefix((time() - $hours * 3600) * 1000);
        $removed = 0;
        foreach ($this->children('tenants') as $tenant) {
            foreach ($this->children('tenants/' . $tenant . '/devices') as $device) {
                $inbox = RealtimeFirebaseKeys::inboxPath($tenant, $device);
                do {
                    $items = $this->database->get($inbox, [
                        'orderBy' => '"$key"',
                        'endAt' => '"' . $cutoff . '"',
                        'limitToFirst' => self::PAGE,
                    ]) ?? [];
                    if ($items !== []) {
                        $this->database->update($inbox, array_fill_keys(array_keys($items), null), 15);
                        $removed += count($items);
                    }
                } while (count($items) === self::PAGE);
            }
        }
        $output->writeln(sprintf('%d item(ns) removido(s).', $removed));

        return Command::SUCCESS;
    }

    /** @return list<string> */
    private function children(string $path): array
    {
        return array_map('strval', array_keys($this->database->get($path, ['shallow' => 'true']) ?? []));
    }
}
