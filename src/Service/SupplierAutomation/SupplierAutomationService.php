<?php

namespace ControleOnline\Service\SupplierAutomation;

use ControleOnline\Entity\People;
use ControleOnline\Service\ComprasParaguai\ComprasParaguaiSettings;
use ControleOnline\Service\ConfigService;
use Doctrine\ORM\EntityManagerInterface;

/** Saves the per-supplier activation of the price sources and drives the collectors (ui-providers#14). */
class SupplierAutomationService
{
    public function __construct(
        private readonly ConfigService $configService,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    /** @return list<array<string, mixed>> */
    public function status(People $company, int $supplierId): array
    {
        return SupplierAutomationRules::status($this->read($company, SupplierAutomationRules::CONFIG), $supplierId);
    }

    /** @return array<string, mixed>|null null when the people is not a supplier linked to the company */
    public function setEnabled(People $company, int $supplierId, string $source, bool $enabled, ?string $whatsappNumber = null, ?string $session = null): ?array
    {
        if (!$this->isLinkedSupplier($company, $supplierId)) {
            return null;
        }
        $map = $this->read($company, SupplierAutomationRules::CONFIG);
        $map = $enabled
            ? SupplierAutomationRules::activate($map, $supplierId, $source, $whatsappNumber, $session)
            : SupplierAutomationRules::deactivate($map, $supplierId, $source);
        $this->write($company, SupplierAutomationRules::CONFIG, $map);

        if ($source === SupplierAutomationRules::COMPRAS_PARAGUAI) {
            $anyActive = SupplierAutomationRules::activeSuppliers($map, $source) !== [];
            $this->write($company, ComprasParaguaiSettings::CONFIG, SupplierAutomationRules::comprasParaguaiSettings(
                $this->read($company, ComprasParaguaiSettings::CONFIG),
                $anyActive
            ));
        }

        return ['supplier_id' => $supplierId, 'sources' => SupplierAutomationRules::status($map, $supplierId)];
    }

    private function isLinkedSupplier(People $company, int $supplierId): bool
    {
        $found = $this->entityManager->getConnection()->fetchOne(
            'SELECT 1 FROM people_link WHERE company_id = ? AND people_id = ? LIMIT 1',
            [(int) $company->getId(), $supplierId]
        );

        return $found !== false && $found !== null;
    }

    /** @return array<string, mixed> */
    private function read(People $company, string $key): array
    {
        $value = $this->configService->getConfig($company, $key, true);

        return is_array($value) ? $value : [];
    }

    /** @param array<string, mixed> $value */
    private function write(People $company, string $key, array $value): void
    {
        $config = $this->configService->discoveryConfig($company, $key);
        $config->setConfigValue(json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $config->setVisibility(ConfigService::safeVisibility($key, 'private'));
        $this->entityManager->persist($config);
        $this->entityManager->flush();
    }
}
