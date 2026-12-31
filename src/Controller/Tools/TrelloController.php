<?php

declare(strict_types=1);

namespace ControleOnline\Controller\Tools;

use ControleOnline\Service\ApiCatalog\TrelloApiCatalog;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** Trello boards and cards of a company the user has access to (api-community#1144). */
#[IsGranted('ROLE_HUMAN')]
final class TrelloController
{
    use RunsToolEndpoint;

    public function __construct(private readonly TrelloApiCatalog $catalog)
    {
    }

    #[Route('/integrations/trello/connection', name: 'integrations_trello_status', methods: ['GET'])]
    public function status(Request $request): JsonResponse
    {
        return $this->tool($request, $this->catalog, 'GET /integrations/trello/connection');
    }

    #[Route('/integrations/trello/connection/link', name: 'integrations_trello_connect_url', methods: ['POST'])]
    public function connectUrl(Request $request): JsonResponse
    {
        return $this->tool($request, $this->catalog, 'POST /integrations/trello/connection/link');
    }

    #[Route('/integrations/trello/connection/confirm', name: 'integrations_trello_confirm_connection', methods: ['POST'])]
    public function confirmConnection(Request $request): JsonResponse
    {
        return $this->tool($request, $this->catalog, 'POST /integrations/trello/connection/confirm');
    }

    #[Route('/integrations/trello/boards', name: 'integrations_trello_boards', methods: ['GET'])]
    public function boards(Request $request): JsonResponse
    {
        return $this->tool($request, $this->catalog, 'GET /integrations/trello/boards');
    }

    #[Route('/integrations/trello/boards/{board_id}', name: 'integrations_trello_board', methods: ['GET'])]
    public function board(Request $request): JsonResponse
    {
        return $this->tool($request, $this->catalog, 'GET /integrations/trello/boards/{board_id}');
    }

    #[Route('/integrations/trello/cards', name: 'integrations_trello_cards', methods: ['GET'])]
    public function cards(Request $request): JsonResponse
    {
        return $this->tool($request, $this->catalog, 'GET /integrations/trello/cards');
    }

    #[Route('/integrations/trello/cards/{card_id}', name: 'integrations_trello_card', methods: ['GET'])]
    public function card(Request $request): JsonResponse
    {
        return $this->tool($request, $this->catalog, 'GET /integrations/trello/cards/{card_id}');
    }

    #[Route('/integrations/trello/cards', name: 'integrations_trello_create_card', methods: ['POST'])]
    public function createCard(Request $request): JsonResponse
    {
        return $this->tool($request, $this->catalog, 'POST /integrations/trello/cards');
    }

    #[Route('/integrations/trello/cards/{card_id}', name: 'integrations_trello_update_card', methods: ['PATCH'])]
    public function updateCard(Request $request): JsonResponse
    {
        return $this->tool($request, $this->catalog, 'PATCH /integrations/trello/cards/{card_id}');
    }

    #[Route('/integrations/trello/cards/{card_id}/move', name: 'integrations_trello_move_card', methods: ['POST'])]
    public function moveCard(Request $request): JsonResponse
    {
        return $this->tool($request, $this->catalog, 'POST /integrations/trello/cards/{card_id}/move');
    }

    #[Route('/integrations/trello/cards/{card_id}/comments', name: 'integrations_trello_comment', methods: ['POST'])]
    public function comment(Request $request): JsonResponse
    {
        return $this->tool($request, $this->catalog, 'POST /integrations/trello/cards/{card_id}/comments');
    }

    #[Route('/integrations/trello/cards/{card_id}/checklists', name: 'integrations_trello_add_checklist', methods: ['POST'])]
    public function addChecklist(Request $request): JsonResponse
    {
        return $this->tool($request, $this->catalog, 'POST /integrations/trello/cards/{card_id}/checklists');
    }

    #[Route('/integrations/trello/cards/{card_id}/check-items/{check_item_id}', name: 'integrations_trello_set_check_item', methods: ['PUT'])]
    public function setCheckItem(Request $request): JsonResponse
    {
        return $this->tool($request, $this->catalog, 'PUT /integrations/trello/cards/{card_id}/check-items/{check_item_id}');
    }

    #[Route('/integrations/trello/cards/{card_id}/labels', name: 'integrations_trello_add_label', methods: ['POST'])]
    public function addLabel(Request $request): JsonResponse
    {
        return $this->tool($request, $this->catalog, 'POST /integrations/trello/cards/{card_id}/labels');
    }

    #[Route('/integrations/trello/boards/{board_id}/labels', name: 'integrations_trello_create_label', methods: ['POST'])]
    public function createLabel(Request $request): JsonResponse
    {
        return $this->tool($request, $this->catalog, 'POST /integrations/trello/boards/{board_id}/labels');
    }

    #[Route('/integrations/trello/boards/{board_id}/webhook', name: 'integrations_trello_register_webhook', methods: ['POST'])]
    public function registerWebhook(Request $request): JsonResponse
    {
        return $this->tool($request, $this->catalog, 'POST /integrations/trello/boards/{board_id}/webhook');
    }
}
