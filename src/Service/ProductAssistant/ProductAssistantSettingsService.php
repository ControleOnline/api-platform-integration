<?php

namespace ControleOnline\Service\ProductAssistant;

use ControleOnline\Entity\People;
use ControleOnline\Service\ConfigService;
use ControleOnline\Service\TicketAttendanceService;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Settings of the product assistant per company + app (app-community#2141): config `product-assistant`
 * (rules in ProductAssistantRules), plus the assistant's identity: the name of the company's AI person
 * (TicketAttendanceService, `ticket-attendance` › support.ai_people). The photo is that person's image,
 * resolved by the app from `people_id`. Reading never creates the AI person.
 */
class ProductAssistantSettingsService
{
    private const AI_TYPE = 'support';
    private const LEGACY_AI_NAMES = ['Assistente de Suporte IA', 'Assistente Comercial IA'];

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly ConfigService $configService,
    ) {}

    public function get(People $company, string $app): array
    {
        return ProductAssistantRules::settingsFor($this->config($company), $app) + ['ai' => $this->identity($company)];
    }

    public function save(People $company, string $app, array $input): array
    {
        $this->configService->addConfig(
            $company,
            ProductAssistantRules::CONFIG_KEY,
            (string) json_encode(ProductAssistantRules::withApp($this->config($company), $app, $input), JSON_UNESCAPED_UNICODE),
            $this->configService->discoveryModule('ui-ppc'),
            'private'
        );

        return $this->get($company, $app);
    }

    /** @return array{name: string, people_id: ?int} */
    public function identity(People $company): array
    {
        $attendance = $this->configService->getConfig($company, TicketAttendanceService::CONFIG, true);
        $peopleId = (int) (is_array($attendance) ? ($attendance[self::AI_TYPE]['ai_people'] ?? 0) : 0);
        $people = $peopleId ? $this->entityManager->getRepository(People::class)->find($peopleId) : null;

        if ($people instanceof People) {
            // AI people still carrying the old generic names show the company's name, as TicketAttendanceService
            // does when it next touches them (app-community#1771).
            $name = trim((string) $people->getName());
            if ($name === '' || in_array($name, self::LEGACY_AI_NAMES, true)) {
                $name = TicketAttendanceService::companyName($company);
            }

            return ['name' => $name, 'people_id' => (int) $people->getId()];
        }

        return ['name' => TicketAttendanceService::companyName($company), 'people_id' => null];
    }

    private function config(People $company): ?array
    {
        $config = $this->configService->getConfig($company, ProductAssistantRules::CONFIG_KEY, true);

        return is_array($config) ? $config : null;
    }
}
