<?php

declare(strict_types=1);

namespace ControleOnline\Service\Fulfillment;

use ControleOnline\Entity\Category;
use ControleOnline\Entity\Contract;
use ControleOnline\Entity\File;
use ControleOnline\Entity\Model;
use ControleOnline\Entity\Order;
use ControleOnline\Entity\People;
use ControleOnline\Service\ModelService;
use ControleOnline\Service\StatusService;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Courier pickup term of a Full shipment (api-platform-integration#145), made with the contract mechanism: the company
 * model "Termo de coleta do entregador (Full)" (Model, context contract, Twig, editable in "Modelos de contrato"; created
 * with the default text when missing) is rendered into a Contract linked to the shipment order. The PDF comes from the
 * existing GET /contracts/{id}/pdf-file. Each generation is a new version; the previous ones stay in the history.
 * The signed term (photo/PDF uploaded as a file) is attached to the shipment.
 */
class FulfillmentTermService
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly FulfillmentShipmentService $shipments,
        private readonly ModelService $modelService,
        private readonly StatusService $statusService,
    ) {
    }

    /**
     * @param array<string, mixed> $payload courier?: {name, cpf, plate}
     * @return array<string, mixed>
     */
    public function generate(People $company, int $id, array $payload, ?People $actor = null): array
    {
        $detail = $this->shipments->detail($company, $id);
        if (empty($detail['success'])) {
            return $detail;
        }
        $shipment = $detail['shipment'];
        $missing = FulfillmentTerm::missing($shipment);
        if ($missing !== null) {
            return ['success' => false, 'error' => 'term_missing_invoice', 'message' => $missing];
        }
        $courier = FulfillmentTerm::normalizeCourier($payload['courier'] ?? null);
        if (!$courier['ok']) {
            return ['success' => false, 'error' => $courier['error'], 'message' => $courier['message']];
        }
        $order = $this->entityManager->getRepository(Order::class)->find($id);
        if (!$order instanceof Order) {
            return ['success' => false, 'error' => 'shipment_not_found', 'message' => 'Envio não encontrado.'];
        }

        $info = $order->getOtherInformations(true);
        $info = is_array($info) ? $info : (array) json_decode((string) json_encode($info), true);
        $fulfillment = is_array($info[FulfillmentShipment::INFO_KEY] ?? null) ? $info[FulfillmentShipment::INFO_KEY] : [];
        $term = is_array($fulfillment['term'] ?? null) ? $fulfillment['term'] : ['versions' => []];
        $version = count($term['versions'] ?? []) + 1;
        if ($version > FulfillmentTerm::MAX_VERSIONS) {
            return ['success' => false, 'error' => 'term_too_many_versions', 'message' => 'Limite de versões do termo atingido para este envio.'];
        }

        $model = $this->model($company);
        $now = new \DateTime();
        $contract = new Contract();
        $contract->setContractModel($model);
        $contract->setProvider($company);
        $contract->setClient($company);
        $contract->setDocKey('fulfillment-term-' . $id . '-v' . $version);
        $contract->setStatus($this->statusService->discoveryStatus('open', 'open', 'contract'));
        $variables = FulfillmentTerm::variables(
            $shipment,
            $this->unitValues($shipment),
            $courier['courier'],
            (string) (method_exists($company, 'getName') ? $company->getName() : ''),
            $now->format('d/m/Y H:i'),
            $version
        );
        $html = $this->modelService->render($model, $variables + [
            'contract' => $contract,
            'provider' => $company,
            'client' => $company,
            'order' => $order,
        ]);
        $file = new File();
        $file->setFileType('text');
        $file->setExtension('html');
        $file->setContent($html);
        $file->setFileName('termo-coleta-envio-' . $id . '-v' . $version);
        $file->setPeople($company);
        $file->setContext(FulfillmentTerm::MODEL_CONTEXT);
        $this->entityManager->persist($file);
        $contract->setContractFile($file);
        $this->entityManager->persist($contract);
        $this->entityManager->flush();
        // The generic listener runs ContractService::postPersist on the new contract and re-renders the file with the
        // plain contract variables (no shipment): put the term rendered with the shipment back.
        $contractFile = $contract->getContractFile();
        if ($contractFile instanceof File) {
            $contractFile->setContent($html);
        }

        $term['versions'][] = [
            'version' => $version,
            'contract_id' => (int) $contract->getId(),
            'generated_at' => $now->format('Y-m-d H:i:s'),
            'generated_by' => $actor?->getId(),
            'courier' => $courier['courier'],
        ];
        $term['contract_id'] = (int) $contract->getId();
        $term['version'] = $version;
        $term['status'] = 'awaiting_signature';
        $term['signed_file_id'] = null;
        $fulfillment['term'] = $term;
        $order->addOtherInformations(FulfillmentShipment::INFO_KEY, $fulfillment);
        if (method_exists($order, 'setContract')) {
            $order->setContract($contract);
        }
        $order->setAlterDate($now);
        $this->entityManager->flush();

        return ['success' => true, 'term' => $term, 'pdf_path' => '/contracts/' . $contract->getId() . '/pdf-file', 'html' => $html];
    }

    /** Last generated term (HTML of the contract file) to show and print again without a new version. */
    public function show(People $company, int $id): array
    {
        $detail = $this->shipments->detail($company, $id);
        if (empty($detail['success'])) {
            return $detail;
        }
        $term = $detail['shipment']['term'] ?? null;
        $contract = !empty($term['contract_id']) ? $this->entityManager->getRepository(Contract::class)->find((int) $term['contract_id']) : null;
        $file = $contract instanceof Contract ? $contract->getContractFile() : null;
        if (!$file instanceof File || (int) $contract->getProvider()?->getId() !== (int) $company->getId()) {
            return ['success' => false, 'error' => 'term_not_generated', 'message' => 'Nenhum termo gerado para este envio.'];
        }

        return ['success' => true, 'term' => $term, 'pdf_path' => '/contracts/' . $contract->getId() . '/pdf-file', 'html' => $file->getContent(true)];
    }

    /** Signed term (photo or PDF already uploaded as a company file) attached to the shipment. */
    public function attachSigned(People $company, int $id, mixed $fileId): array
    {
        $detail = $this->shipments->detail($company, $id);
        if (empty($detail['success'])) {
            return $detail;
        }
        $fileId = is_numeric($fileId) ? (int) $fileId : 0;
        $owner = $fileId > 0 ? $this->entityManager->getConnection()->fetchOne('SELECT people_id FROM files WHERE id = ?', [$fileId]) : false;
        if ($owner === false || (int) $owner !== (int) $company->getId()) {
            return ['success' => false, 'error' => 'invalid_courier', 'message' => 'Arquivo do termo assinado não encontrado na empresa.'];
        }
        $order = $this->entityManager->getRepository(Order::class)->find($id);
        $info = $order->getOtherInformations(true);
        $info = is_array($info) ? $info : (array) json_decode((string) json_encode($info), true);
        $fulfillment = is_array($info[FulfillmentShipment::INFO_KEY] ?? null) ? $info[FulfillmentShipment::INFO_KEY] : [];
        if (empty($fulfillment['term']['contract_id'])) {
            return ['success' => false, 'error' => 'term_not_generated', 'message' => 'Gere o termo antes de anexar o assinado.'];
        }
        $fulfillment['term']['status'] = 'signed';
        $fulfillment['term']['signed_file_id'] = $fileId;
        $fulfillment['term']['signed_at'] = date('Y-m-d H:i:s');
        $order->addOtherInformations(FulfillmentShipment::INFO_KEY, $fulfillment);
        $this->entityManager->flush();

        return ['success' => true, 'term' => $fulfillment['term']];
    }

    /** Company model of the term; created with the default text (and its category) when missing. */
    private function model(People $company): Model
    {
        $repository = $this->entityManager->getRepository(Model::class);
        $model = $repository->findOneBy(['people' => $company, 'context' => FulfillmentTerm::MODEL_CONTEXT, 'model' => FulfillmentTerm::MODEL_NAME]);
        if ($model instanceof Model) {
            return $model;
        }
        $category = $this->entityManager->getRepository(Category::class)->findOneBy(['company' => $company, 'context' => FulfillmentTerm::CATEGORY_CONTEXT, 'name' => FulfillmentTerm::CATEGORY_NAME]);
        if (!$category instanceof Category) {
            $category = new Category();
            $category->setName(FulfillmentTerm::CATEGORY_NAME);
            $category->setContext(FulfillmentTerm::CATEGORY_CONTEXT);
            $category->setCompany($company);
            $this->entityManager->persist($category);
        }
        $file = new File();
        $file->setFileType('text');
        $file->setExtension('html');
        $file->setContent(FulfillmentTerm::defaultTemplate());
        $file->setFileName('termo-de-coleta-do-entregador-full.html');
        $file->setPeople($company);
        $file->setContext(FulfillmentTerm::MODEL_CONTEXT);
        $this->entityManager->persist($file);
        $model = new Model();
        $model->setPeople($company);
        $model->setCategory($category);
        $model->setContext(FulfillmentTerm::MODEL_CONTEXT);
        $model->setModel(FulfillmentTerm::MODEL_NAME);
        $model->setFile($file);
        $this->entityManager->persist($model);
        $this->entityManager->flush();

        return $model;
    }

    /** @param array<string, mixed> $shipment @return array<int, float> product_id => sale price (declared value) */
    private function unitValues(array $shipment): array
    {
        $ids = array_values(array_filter(array_map(static fn (array $i): int => (int) $i['product_id'], $shipment['items'] ?? [])));
        if ($ids === []) {
            return [];
        }
        $out = [];
        foreach ($this->entityManager->getConnection()->fetchAllAssociative('SELECT id, price FROM product WHERE id IN (' . implode(',', $ids) . ')') as $row) {
            $out[(int) $row['id']] = (float) $row['price'];
        }

        return $out;
    }
}
