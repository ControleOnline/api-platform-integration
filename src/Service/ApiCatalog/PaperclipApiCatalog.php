<?php

declare(strict_types=1);

namespace ControleOnline\Service\ApiCatalog;

use ControleOnline\Service\McpPaperclipTools;

/** Super admin only, as decided by McpPaperclipTools. */
final class PaperclipApiCatalog extends ToolApiCatalog
{
    protected const RESOURCE = 'Paperclip';
    protected const KEYWORDS = 'agente de IA execução issue';

    public const ENDPOINTS = [
        'GET /integrations/paperclip/issues' => McpPaperclipTools::ISSUES,
        'GET /integrations/paperclip/issues/{issue}' => McpPaperclipTools::ISSUE,
        'GET /integrations/paperclip/runs' => McpPaperclipTools::RUNS,
        'GET /integrations/paperclip/agents' => McpPaperclipTools::AGENTS,
        'POST /integrations/paperclip/issues' => McpPaperclipTools::CREATE,
        'PATCH /integrations/paperclip/issues/{issue}' => McpPaperclipTools::UPDATE,
        'POST /integrations/paperclip/issues/{issue}/comments' => McpPaperclipTools::COMMENT,
    ];

    public function __construct(McpPaperclipTools $tools)
    {
        parent::__construct($tools);
    }
}
