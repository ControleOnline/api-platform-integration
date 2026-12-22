<?php

namespace ControleOnline\Controller\MercadoLivre;

use ControleOnline\Entity\People;
use ControleOnline\Service\MercadoLivre\MercadoLivreOrderFinanceService;
use ControleOnline\Service\PeopleService;
use ControleOnline\Service\RequestPayloadService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface as Security;
use Symfony\Component\Security\Http\Attribute\Security as SecurityAttribute;

/**
 * Conference of the financial result of a Mercado Livre order (api-platform-integration#407):
 * order -> invoices linked to it -> cost per product -> profit, with the checks that the items add up to the order.
 */
class OrderFinanceController extends AbstractController
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly Security $security,
        private readonly PeopleService $peopleService,
        private readonly RequestPayloadService $requestPayloadService,
        private readonly MercadoLivreOrderFinanceService $financeService,
    ) {}

    #[Route('/marketplace/integrations/mercadolivre/orders/{id}/finance', name: 'marketplace_integrations_mercadolivre_order_finance', methods: ['GET'], requirements: ['id' => '[A-Za-z0-9_-]+'])]
    #[SecurityAttribute("is_granted('ROLE_HUMAN')")]
    public function finance(string $id, Request $request): JsonResponse
    {
        $company = $this->resolveCompany($request);
        if (!$company instanceof People) {
            return new JsonResponse(['error' => 'provider_not_found'], Response::HTTP_BAD_REQUEST);
        }
        $order = $this->financeService->findCompanyOrder($company, $id);
        if ($order === null) {
            return new JsonResponse(['error' => 'order_not_found'], Response::HTTP_NOT_FOUND);
        }

        return new JsonResponse(['success' => true] + $this->financeService->orderFinance($company, $order));
    }

    private function resolveCompany(Request $request): ?People
    {
        $companyId = $this->requestPayloadService->normalizeOptionalNumericId(
            $request->query->get('provider_id') ?? $request->query->get('company_id')
        );
        if (!$companyId) {
            return null;
        }

        $company = $this->entityManager->getRepository(People::class)->find($companyId);
        $user = $this->security->getToken()?->getUser();
        $userPeople = is_object($user) && method_exists($user, 'getPeople') ? $user->getPeople() : null;
        if (!$company instanceof People || !$userPeople instanceof People) {
            return null;
        }

        return $userPeople->getId() === $company->getId() || $this->peopleService->canAccessCompany($company, $userPeople)
            ? $company
            : null;
    }
}
