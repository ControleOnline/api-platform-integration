<?php

namespace ControleOnline\Command;

use ControleOnline\Entity\People;
use ControleOnline\Service\DatabaseSwitchService;
use ControleOnline\Service\Fulfillment\FulfillmentShipmentService;
use ControleOnline\Service\LoggerService;
use ControleOnline\Service\SkyNetService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Lock\LockFactory;

/**
 * Operator path of the fulfillment shipments (api-platform-integration#534): the same service as the screen.
 *
 *   fulfillment:shipments --domain=erp.example.com --company=1 --find=morsa                      products by title/SKU (read only)
 *   fulfillment:shipments --domain=erp.example.com --company=1 --list
 *   fulfillment:shipments --domain=erp.example.com --company=1 --create --item=123:8 --external-code=85049851 [--note=...]
 *   fulfillment:shipments --domain=erp.example.com --company=1 --id=90001 [--stage=awaiting_pickup] [--logistics='{"volumes":2}'] [--invoice='{...}']
 *   fulfillment:shipments --domain=erp.example.com --company=1 --id=90001 --show
 *   fulfillment:shipments --domain=erp.example.com --company=1 --scan=FULL-90001-1-2
 * Revert of a created shipment: --id=<id> --stage=canceled (the order stays in the history, the reservation ends).
 */
#[AsCommand(name: 'fulfillment:shipments', description: 'Envios Full pelo console (mesmo serviço da tela): procurar produto, listar, criar, atualizar etapa/logística/NF-e, mostrar e bipar volume.')]
class FulfillmentShipmentsCommand extends DefaultCommand
{
    public function __construct(
        LockFactory $lockFactory,
        DatabaseSwitchService $databaseSwitchService,
        LoggerService $loggerService,
        SkyNetService $skyNetService,
        private readonly EntityManagerInterface $entityManager,
        private readonly FulfillmentShipmentService $shipments,
    ) {
        $this->lockFactory = $lockFactory;
        $this->databaseSwitchService = $databaseSwitchService;
        $this->loggerService = $loggerService;
        $this->skyNetService = $skyNetService;
        parent::__construct('fulfillment:shipments');
    }

    protected function configure(): void
    {
        $this
            ->addOption('company', null, InputOption::VALUE_REQUIRED, 'ID da empresa (people)')
            ->addOption('find', null, InputOption::VALUE_REQUIRED, 'Procura produtos pelo título ou SKU')
            ->addOption('list', null, InputOption::VALUE_NONE, 'Lista os envios')
            ->addOption('create', null, InputOption::VALUE_NONE, 'Cria um envio Full do Mercado Livre')
            ->addOption('item', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'produto:quantidade (repita)')
            ->addOption('external-code', null, InputOption::VALUE_REQUIRED, 'Número do envio no Mercado Livre')
            ->addOption('note', null, InputOption::VALUE_REQUIRED, 'Observação')
            ->addOption('id', null, InputOption::VALUE_REQUIRED, 'ID do envio (pedido)')
            ->addOption('stage', null, InputOption::VALUE_REQUIRED, 'Nova etapa')
            ->addOption('logistics', null, InputOption::VALUE_REQUIRED, 'JSON da logística')
            ->addOption('invoice', null, InputOption::VALUE_REQUIRED, 'JSON da NF-e de transferência')
            ->addOption('show', null, InputOption::VALUE_NONE, 'Mostra o envio')
            ->addOption('scan', null, InputOption::VALUE_REQUIRED, 'Código de volume bipado');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (trim((string) $input->getOption('domain')) === '' || (int) $input->getOption('company') <= 0) {
            $output->writeln('<error>Informe --domain=<domínio do tenant> e --company=<id>.</error>');
            return Command::INVALID;
        }

        return parent::execute($input, $output);
    }

    protected function runCommand(): int
    {
        $company = $this->entityManager->getRepository(People::class)->find((int) $this->input->getOption('company'));
        if (!$company instanceof People) {
            $this->output->writeln('<error>Empresa não encontrada.</error>');
            return Command::FAILURE;
        }
        $in = $this->input;
        $id = (int) $in->getOption('id');
        $result = match (true) {
            $in->getOption('find') !== null => $this->find($company, (string) $in->getOption('find')),
            (bool) $in->getOption('list') => $this->shipments->list($company, null, null, null, null, 50, 0),
            (bool) $in->getOption('create') => $this->create($company),
            $in->getOption('scan') !== null => $this->shipments->scan($company, (string) $in->getOption('scan')),
            $id > 0 && (bool) $in->getOption('show') => $this->shipments->detail($company, $id),
            $id > 0 => $this->update($company, $id),
            default => ['success' => false, 'error' => 'missing_action', 'message' => 'Use --find, --list, --create, --id, --show ou --scan.'],
        };
        $this->output->writeln((string) json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        return empty($result['success']) ? Command::FAILURE : Command::SUCCESS;
    }

    private function find(People $company, string $text): array
    {
        $like = '%' . trim($text) . '%';
        $rows = $this->entityManager->getConnection()->fetchAllAssociative(
            'SELECT id, sku, product, price, active FROM product WHERE company_id = ? AND (product LIKE ? OR sku LIKE ?) ORDER BY id LIMIT 30',
            [(int) $company->getId(), $like, $like]
        );

        return ['success' => true, 'products' => $rows];
    }

    private function create(People $company): array
    {
        $items = [];
        foreach ((array) $this->input->getOption('item') as $raw) {
            if (preg_match('/^(\d+):(\d+)$/', trim((string) $raw), $m) !== 1) {
                return ['success' => false, 'error' => 'invalid_item', 'message' => 'Use --item=<produto>:<quantidade>.'];
            }
            $items[] = ['product_id' => (int) $m[1], 'quantity' => (int) $m[2]];
        }
        $payload = ['marketplace' => 'mercadolivre', 'items' => $items, 'external_code' => $this->input->getOption('external-code'), 'note' => $this->input->getOption('note')];
        foreach (['logistics', 'invoice'] as $key) {
            if ($this->input->getOption($key) !== null) {
                $payload[$key] = json_decode((string) $this->input->getOption($key), true);
            }
        }

        return $this->shipments->create($company, $payload);
    }

    private function update(People $company, int $id): array
    {
        $payload = [];
        if ($this->input->getOption('stage') !== null) {
            $payload['stage'] = (string) $this->input->getOption('stage');
        }
        if ($this->input->getOption('external-code') !== null) {
            $payload['external_code'] = (string) $this->input->getOption('external-code');
        }
        foreach (['logistics', 'invoice'] as $key) {
            if ($this->input->getOption($key) !== null) {
                $decoded = json_decode((string) $this->input->getOption($key), true);
                if (!is_array($decoded)) {
                    return ['success' => false, 'error' => 'invalid_' . $key, 'message' => '--' . $key . ' deve ser um JSON de objeto.'];
                }
                $payload[$key] = $decoded;
            }
        }

        return $this->shipments->update($company, $id, $payload);
    }
}
