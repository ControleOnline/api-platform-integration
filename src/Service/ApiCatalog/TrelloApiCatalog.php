<?php

declare(strict_types=1);

namespace ControleOnline\Service\ApiCatalog;

use ControleOnline\Entity\People;
use ControleOnline\Service\McpTrelloTools;
use ControleOnline\Service\PeopleRoleService;

/** Trello of a company; McpTrelloTools checks the company and uses only its token. */
final class TrelloApiCatalog extends ToolApiCatalog
{
    protected const RESOURCE = 'Trello';
    protected const KEYWORDS = 'quadro lista cartão etiqueta checklist';

    public const ENDPOINTS = [
        'GET /integrations/trello/connection' => 'trello_status',
        // Both change the company connection, so they need the write scope.
        'POST /integrations/trello/connection/link' => 'trello_connect_url',
        'POST /integrations/trello/connection/confirm' => 'trello_confirm_connection',
        'GET /integrations/trello/boards' => 'trello_boards',
        'GET /integrations/trello/boards/{board_id}' => 'trello_board',
        'GET /integrations/trello/cards' => 'trello_cards',
        'GET /integrations/trello/cards/{card_id}' => 'trello_card',
        'POST /integrations/trello/cards' => 'trello_create_card',
        'PATCH /integrations/trello/cards/{card_id}' => 'trello_update_card',
        'POST /integrations/trello/cards/{card_id}/move' => 'trello_move_card',
        'POST /integrations/trello/cards/{card_id}/comments' => 'trello_comment',
        'POST /integrations/trello/cards/{card_id}/checklists' => 'trello_add_checklist',
        'PUT /integrations/trello/cards/{card_id}/check-items/{check_item_id}' => 'trello_set_check_item',
        'POST /integrations/trello/cards/{card_id}/labels' => 'trello_add_label',
        'POST /integrations/trello/boards/{board_id}/labels' => 'trello_create_label',
        'POST /integrations/trello/boards/{board_id}/webhook' => 'trello_register_webhook',
    ];

    public function __construct(McpTrelloTools $tools, private readonly PeopleRoleService $roles)
    {
        parent::__construct($tools);
    }

    /** McpTrelloTools also accepts companies of the commercial chain; the MCP never did (api-platform-mcp#284). */
    public function call(string $endpoint, array $arguments): mixed
    {
        foreach ($this->roles->getAccessibleCompaniesForPeople() as $company) {
            if ($company instanceof People && (int) $company->getId() === $arguments['company_id']) {
                return parent::call($endpoint, $arguments);
            }
        }

        throw new \InvalidArgumentException('Company is not accessible to the current user');
    }
}
