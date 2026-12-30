<?php

declare(strict_types=1);

namespace ControleOnline\Controller\SupplierAutomation;

use ControleOnline\Entity\People;
use ControleOnline\Service\PeopleService;
use ControleOnline\Service\SupplierAutomation\SupplierAutomationRules;
use ControleOnline\Service\SupplierAutomation\SupplierAutomationService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface as Security;
use Symfony\Component\Security\Http\Attribute\Security as SecurityAttribute;

/** Supplier price automation (ui-providers#14): status, activate and deactivate a source for one supplier. */
class SupplierAutomationController extends AbstractController
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly Security $security,
        private readonly PeopleService $peopleService,
        private readonly SupplierAutomationService $automation,
    ) {
    }

    #[Route('/integrations/supplier-automation/status', name: 'integrations_supplier_automation_status', methods: ['GET'])]
    #[SecurityAttribute("is_granted('ROLE_HUMAN')")]
    public function status(Request $request): JsonResponse
    {
        $company = $this->resolveCompany((int) $request->query->get('provider_id'));
        $supplierId = (int) $request->query->get('supplier_id');
        if (!$company instanceof People || $supplierId < 1) {
            return new JsonResponse(['error' => 'provider_or_supplier_not_found'], Response::HTTP_BAD_REQUEST);
        }

        return new JsonResponse(['supplier_id' => $supplierId, 'sources' => $this->automation->status($company, $supplierId)]);
    }

    #[Route('/integrations/supplier-automation/{source}/activate', name: 'integrations_supplier_automation_activate', methods: ['POST'])]
    #[SecurityAttribute("is_granted('ROLE_HUMAN')")]
    public function activate(string $source, Request $request): JsonResponse
    {
        return $this->change($source, $request, true);
    }

    #[Route('/integrations/supplier-automation/{source}/deactivate', name: 'integrations_supplier_automation_deactivate', methods: ['POST'])]
    #[SecurityAttribute("is_granted('ROLE_HUMAN')")]
    public function deactivate(string $source, Request $request): JsonResponse
    {
        return $this->change($source, $request, false);
    }

    private function change(string $source, Request $request, bool $enabled): JsonResponse
    {
        $payload = json_decode($request->getContent() ?: '[]', true);
        if (!is_array($payload)) {
            return new JsonResponse(['error' => 'Invalid JSON'], Response::HTTP_BAD_REQUEST);
        }
        if (!SupplierAutomationRules::isSource($source)) {
            return new JsonResponse(['error' => 'unknown_source'], Response::HTTP_NOT_FOUND);
        }
        $company = $this->resolveCompany((int) ($payload['provider_id'] ?? 0));
        $supplierId = (int) ($payload['supplier_id'] ?? 0);
        if (!$company instanceof People || $supplierId < 1) {
            return new JsonResponse(['error' => 'provider_or_supplier_not_found'], Response::HTTP_BAD_REQUEST);
        }
        try {
            $result = $this->automation->setEnabled(
                $company,
                $supplierId,
                $source,
                $enabled,
                isset($payload['whatsapp_number']) ? (string) $payload['whatsapp_number'] : null,
                isset($payload['session']) ? (string) $payload['session'] : null
            );
        } catch (\InvalidArgumentException $exception) {
            return new JsonResponse(['error' => $exception->getMessage()], Response::HTTP_BAD_REQUEST);
        }

        return $result === null
            ? new JsonResponse(['error' => 'supplier_not_linked_to_company'], Response::HTTP_BAD_REQUEST)
            : new JsonResponse($result);
    }

    private function resolveCompany(int $providerId): ?People
    {
        $user = $this->security->getToken()?->getUser();
        $userPeople = is_object($user) && method_exists($user, 'getPeople') ? $user->getPeople() : null;
        if (!$userPeople instanceof People || $providerId < 1) {
            return null;
        }
        $company = $this->entityManager->getRepository(People::class)->find($providerId);
        if (!$company instanceof People) {
            return null;
        }

        return $userPeople->getId() === $company->getId() || $this->peopleService->canAccessCompany($company, $userPeople) ? $company : null;
    }
}
