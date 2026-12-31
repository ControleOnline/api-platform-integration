<?php

declare(strict_types=1);

namespace ControleOnline\Controller\Tools;

use ControleOnline\Service\ApiCatalog\GithubApiCatalog;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** GitHub issues and pull requests, for the platform super admin (api-community#1144). */
#[IsGranted('ROLE_SUPER')]
final class GithubController
{
    use RunsToolEndpoint;

    public function __construct(private readonly GithubApiCatalog $catalog)
    {
    }

    #[Route('/integrations/github/issues', name: 'integrations_github_issues', methods: ['GET'])]
    public function issues(Request $request): JsonResponse
    {
        return $this->tool($request, $this->catalog, 'GET /integrations/github/issues');
    }

    #[Route('/integrations/github/issue', name: 'integrations_github_issue', methods: ['GET'])]
    public function issue(Request $request): JsonResponse
    {
        return $this->tool($request, $this->catalog, 'GET /integrations/github/issue');
    }

    #[Route('/integrations/github/pull-requests', name: 'integrations_github_pull_requests', methods: ['GET'])]
    public function pullRequests(Request $request): JsonResponse
    {
        return $this->tool($request, $this->catalog, 'GET /integrations/github/pull-requests');
    }

    #[Route('/integrations/github/issues', name: 'integrations_github_create_issue', methods: ['POST'])]
    public function createIssue(Request $request): JsonResponse
    {
        return $this->tool($request, $this->catalog, 'POST /integrations/github/issues');
    }

    #[Route('/integrations/github/comments', name: 'integrations_github_comment', methods: ['POST'])]
    public function comment(Request $request): JsonResponse
    {
        return $this->tool($request, $this->catalog, 'POST /integrations/github/comments');
    }

    #[Route('/integrations/ticket-manager/tasks', name: 'integrations_github_create_task', methods: ['POST'])]
    public function createTask(Request $request): JsonResponse
    {
        return $this->tool($request, $this->catalog, 'POST /integrations/ticket-manager/tasks');
    }
}
