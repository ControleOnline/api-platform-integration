<?php

declare(strict_types=1);

namespace ControleOnline\Service\ApiCatalog;

use ControleOnline\Service\McpGithubTools;

/** Super admin only, as decided by McpGithubTools. */
final class GithubApiCatalog extends ToolApiCatalog
{
    protected const RESOURCE = 'GitHub';
    protected const KEYWORDS = 'issue tarefa de desenvolvimento pull request';

    public const ENDPOINTS = [
        'GET /integrations/github/issues' => McpGithubTools::ISSUES,
        'GET /integrations/github/issue' => McpGithubTools::ISSUE,
        'GET /integrations/github/pull-requests' => McpGithubTools::PULLS,
        'POST /integrations/github/issues' => McpGithubTools::CREATE,
        'POST /integrations/github/comments' => McpGithubTools::COMMENT,
        'POST /integrations/ticket-manager/tasks' => McpGithubTools::MANAGER_CREATE,
    ];

    public function __construct(McpGithubTools $tools)
    {
        parent::__construct($tools);
    }
}
