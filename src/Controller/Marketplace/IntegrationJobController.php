<?php

namespace ControleOnline\Controller\Marketplace;

use ControleOnline\Entity\People;
use ControleOnline\Service\Marketplace\Jobs\MarketplaceJobService;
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
 * Queued integration jobs (api-platform-integration#176): the screen asks for a job, the imports worker runs
 * it and the screen follows its state (queued, processing, done, error) and result.
 */
class IntegrationJobController extends AbstractController
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly Security $security,
        private readonly PeopleService $peopleService,
        private readonly RequestPayloadService $requestPayloadService,
        private readonly MarketplaceJobService $jobService,
    ) {}

    #[Route('/marketplace/integrations/{provider}/jobs', name: 'marketplace_integrations_jobs_list', methods: ['GET'], requirements: ['provider' => '[a-z0-9]+'])]
    #[SecurityAttribute("is_granted('ROLE_HUMAN')")]
    public function list(string $provider, Request $request): JsonResponse
    {
        $company = $this->resolveCompany($request, []);
        if (!$company instanceof People) {
            return new JsonResponse(['error' => 'provider_not_found'], Response::HTTP_BAD_REQUEST);
        }

        $types = MarketplaceJobService::TYPES[$provider] ?? [];
        $type = trim((string) $request->query->get('type', ''));
        if ($type !== '') {
            $types = in_array($type, $types, true) ? [$type] : [];
        }

        return new JsonResponse(['jobs' => $this->jobService->list($company, $types, (int) $request->query->get('limit', 20))]);
    }

    #[Route('/marketplace/integrations/{provider}/jobs/{id}', name: 'marketplace_integrations_jobs_get', methods: ['GET'], requirements: ['provider' => '[a-z0-9]+', 'id' => '\d+'])]
    #[SecurityAttribute("is_granted('ROLE_HUMAN')")]
    public function get(string $provider, int $id, Request $request): JsonResponse
    {
        $company = $this->resolveCompany($request, []);
        $job = $company instanceof People ? $this->jobService->find($company, $id) : null;
        if ($job === null || $job['provider'] !== $provider) {
            return new JsonResponse(['error' => 'job_not_found'], Response::HTTP_NOT_FOUND);
        }

        return new JsonResponse($job);
    }

    #[Route('/marketplace/integrations/{provider}/jobs', name: 'marketplace_integrations_jobs_enqueue', methods: ['POST'], requirements: ['provider' => '[a-z0-9]+'])]
    #[SecurityAttribute("is_granted('ROLE_HUMAN')")]
    public function enqueue(string $provider, Request $request): JsonResponse
    {
        $content = trim((string) $request->getContent());
        $payload = $content === '' ? [] : $this->requestPayloadService->decodeJsonContent($content);
        $company = $this->resolveCompany($request, $payload);
        if (!$company instanceof People) {
            return new JsonResponse(['error' => 'provider_not_found'], Response::HTTP_BAD_REQUEST);
        }

        $type = trim((string) ($payload['type'] ?? ''));
        if (MarketplaceJobService::providerOf($type) !== $provider) {
            return new JsonResponse(['error' => 'unknown_job_type'], Response::HTTP_BAD_REQUEST);
        }

        $params = is_array($payload['params'] ?? null) ? $payload['params'] : [];

        return new JsonResponse($this->jobService->enqueue($company, $type, $params, $this->getAuthenticatedPeople()), Response::HTTP_ACCEPTED);
    }

    private function resolveCompany(Request $request, array $payload): ?People
    {
        $companyId = $this->requestPayloadService->normalizeOptionalNumericId(
            $payload['provider_id'] ?? $payload['company_id'] ?? $request->query->get('provider_id') ?? $request->query->get('company_id')
        );
        if (!$companyId) {
            return null;
        }

        $company = $this->entityManager->getRepository(People::class)->find($companyId);
        $userPeople = $this->getAuthenticatedPeople();
        if (!$company instanceof People || !$userPeople instanceof People) {
            return null;
        }

        return $userPeople->getId() === $company->getId() || $this->peopleService->canAccessCompany($company, $userPeople)
            ? $company
            : null;
    }

    private function getAuthenticatedPeople(): ?People
    {
        $user = $this->security->getToken()?->getUser();
        $people = is_object($user) && method_exists($user, 'getPeople') ? $user->getPeople() : null;

        return $people instanceof People ? $people : null;
    }
}
