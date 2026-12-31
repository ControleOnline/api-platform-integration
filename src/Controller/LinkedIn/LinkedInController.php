<?php

declare(strict_types=1);

namespace ControleOnline\Controller\LinkedIn;

use ControleOnline\Controller\Catalog\RunsCatalogEndpoint;
use ControleOnline\Service\ApiCatalog\LinkedInApiCatalog;
use ControleOnline\Service\McpLinkedInProviderInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** LinkedIn of the company; the provider checks the company (api-community#1144). */
#[IsGranted('ROLE_HUMAN')]
#[Route(LinkedInApiCatalog::BASE)]
final class LinkedInController
{
    use RunsCatalogEndpoint;

    public function __construct(
        private readonly McpLinkedInProviderInterface $linkedIn,
        private readonly LinkedInApiCatalog $catalog,
    ) {
    }

    #[Route('/connection', name: 'marketing_linkedin_connection', methods: ['GET'])]
    public function connection(Request $request): JsonResponse
    {
        return $this->run($request, $this->catalog, 'GET ' . LinkedInApiCatalog::BASE . '/connection', fn (array $in): array => $this->linkedIn->getStatus($in['company_id']));
    }

    #[Route('/capabilities', name: 'marketing_linkedin_capabilities', methods: ['GET'])]
    public function capabilities(Request $request): JsonResponse
    {
        return $this->run($request, $this->catalog, 'GET ' . LinkedInApiCatalog::BASE . '/capabilities', fn (array $in): array => $this->linkedIn->getCapabilities($in['company_id']));
    }

    #[Route('/profile', name: 'marketing_linkedin_profile', methods: ['GET'])]
    public function profile(Request $request): JsonResponse
    {
        return $this->run($request, $this->catalog, 'GET ' . LinkedInApiCatalog::BASE . '/profile', fn (array $in): array => $this->linkedIn->getProfile($in['company_id']));
    }

    #[Route('/organizations', name: 'marketing_linkedin_organizations', methods: ['GET'])]
    public function organizations(Request $request): JsonResponse
    {
        return $this->run($request, $this->catalog, 'GET ' . LinkedInApiCatalog::BASE . '/organizations', fn (array $in): array => $this->linkedIn->listOrganizations($in['company_id']));
    }

    #[Route('/posts', name: 'marketing_linkedin_posts', methods: ['POST'])]
    public function post(Request $request): JsonResponse
    {
        return $this->run($request, $this->catalog, 'POST ' . LinkedInApiCatalog::BASE . '/posts', fn (array $in): array => $this->linkedIn->createPost($in['company_id'], $in['text']));
    }

    #[Route('/organization-posts', name: 'marketing_linkedin_organization_posts', methods: ['POST'])]
    public function organizationPost(Request $request): JsonResponse
    {
        return $this->run($request, $this->catalog, 'POST ' . LinkedInApiCatalog::BASE . '/organization-posts', fn (array $in): array => $this->linkedIn->createOrganizationPost($in['company_id'], $in['organization_urn'], $in['text']));
    }
}
