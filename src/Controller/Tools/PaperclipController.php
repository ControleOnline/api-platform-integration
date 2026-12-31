<?php

declare(strict_types=1);

namespace ControleOnline\Controller\Tools;

use ControleOnline\Service\ApiCatalog\PaperclipApiCatalog;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** Paperclip issues, runs and agents, for the platform super admin (api-community#1144). */
#[IsGranted('ROLE_SUPER')]
final class PaperclipController
{
    use RunsToolEndpoint;

    public function __construct(private readonly PaperclipApiCatalog $catalog)
    {
    }

    #[Route('/integrations/paperclip/issues', name: 'integrations_paperclip_issues', methods: ['GET'])]
    public function issues(Request $request): JsonResponse
    {
        return $this->tool($request, $this->catalog, 'GET /integrations/paperclip/issues');
    }

    #[Route('/integrations/paperclip/issues/{issue}', name: 'integrations_paperclip_issue', methods: ['GET'])]
    public function issue(Request $request): JsonResponse
    {
        return $this->tool($request, $this->catalog, 'GET /integrations/paperclip/issues/{issue}');
    }

    #[Route('/integrations/paperclip/runs', name: 'integrations_paperclip_runs', methods: ['GET'])]
    public function runs(Request $request): JsonResponse
    {
        return $this->tool($request, $this->catalog, 'GET /integrations/paperclip/runs');
    }

    #[Route('/integrations/paperclip/agents', name: 'integrations_paperclip_agents', methods: ['GET'])]
    public function agents(Request $request): JsonResponse
    {
        return $this->tool($request, $this->catalog, 'GET /integrations/paperclip/agents');
    }

    #[Route('/integrations/paperclip/issues', name: 'integrations_paperclip_create_issue', methods: ['POST'])]
    public function createIssue(Request $request): JsonResponse
    {
        return $this->tool($request, $this->catalog, 'POST /integrations/paperclip/issues');
    }

    #[Route('/integrations/paperclip/issues/{issue}', name: 'integrations_paperclip_update_issue', methods: ['PATCH'])]
    public function updateIssue(Request $request): JsonResponse
    {
        return $this->tool($request, $this->catalog, 'PATCH /integrations/paperclip/issues/{issue}');
    }

    #[Route('/integrations/paperclip/issues/{issue}/comments', name: 'integrations_paperclip_comment', methods: ['POST'])]
    public function comment(Request $request): JsonResponse
    {
        return $this->tool($request, $this->catalog, 'POST /integrations/paperclip/issues/{issue}/comments');
    }
}
