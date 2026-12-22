<?php

namespace ControleOnline\Controller\MercadoLivre;

use ControleOnline\Entity\People;
use ControleOnline\Service\MercadoLivre\MercadoLivreMessagingApi;
use ControleOnline\Service\MercadoLivreService;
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
 * Pre-sale questions and post-sale messages of Mercado Livre (api-platform-integration#432):
 * - GET    .../questions?status=&item_id=&from_user_id=&limit=&offset=&sort=   questions received by the seller;
 * - GET    .../questions/{questionId}                                          one question;
 * - POST   .../questions/{questionId}/answer {text}                            answers; replies before/after;
 * - GET    .../question-blocklist                                              buyers blocked from asking;
 * - POST   .../question-blocklist {user_id}                                    blocks a buyer; replies before/after;
 * - DELETE .../question-blocklist/{userId}                                     unblocks; replies before/after;
 * - GET    .../messages/unread                                                 conversations with unread buyer messages;
 * - GET    .../messages/packs/{packId}                                         messages of a pack/order (does not mark as read);
 * - POST   .../messages/packs/{packId} {text}                                  answers the buyer; replies before/after.
 */
class MessagingController extends AbstractController
{
    private const BAD_REQUEST = [
        'invalid_status', 'invalid_item_id', 'invalid_user_id', 'invalid_question_id', 'invalid_pack_id', 'invalid_text',
        'seller_not_configured', 'cannot_block_self',
    ];
    private const CONFLICT = ['not_unanswered', 'already_blocked', 'not_blocked', 'no_buyer_message', 'conversation_blocked'];

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly Security $security,
        private readonly PeopleService $peopleService,
        private readonly RequestPayloadService $requestPayloadService,
        private readonly MercadoLivreService $mercadoLivreService,
        private readonly MercadoLivreMessagingApi $messaging,
    ) {}

    #[Route('/marketplace/integrations/mercadolivre/questions', name: 'marketplace_integrations_mercadolivre_questions', methods: ['GET'])]
    #[SecurityAttribute("is_granted('ROLE_HUMAN')")]
    public function questions(Request $request): JsonResponse
    {
        $q = $request->query;

        return $this->run($request, [], fn (People $c, string $seller): array => $this->messaging->listQuestions(
            $c,
            $seller,
            $q->has('status') ? (string) $q->get('status') : null,
            $q->has('item_id') ? (string) $q->get('item_id') : null,
            $q->has('from_user_id') ? (string) $q->get('from_user_id') : null,
            (int) $q->get('limit', 50),
            (int) $q->get('offset', 0),
            (string) $q->get('sort', 'DESC'),
        ));
    }

    #[Route('/marketplace/integrations/mercadolivre/questions/{questionId}', name: 'marketplace_integrations_mercadolivre_question', methods: ['GET'], requirements: ['questionId' => '\d{1,20}'])]
    #[SecurityAttribute("is_granted('ROLE_HUMAN')")]
    public function question(string $questionId, Request $request): JsonResponse
    {
        return $this->run($request, [], fn (People $c): array => $this->messaging->getQuestion($c, $questionId));
    }

    #[Route('/marketplace/integrations/mercadolivre/questions/{questionId}/answer', name: 'marketplace_integrations_mercadolivre_question_answer', methods: ['POST'], requirements: ['questionId' => '\d{1,20}'])]
    #[SecurityAttribute("is_granted('ROLE_HUMAN')")]
    public function answer(string $questionId, Request $request): JsonResponse
    {
        $payload = $this->payload($request);

        return $this->run($request, $payload, fn (People $c): array => $this->messaging->answerQuestion($c, $questionId, $payload['text'] ?? null));
    }

    #[Route('/marketplace/integrations/mercadolivre/question-blocklist', name: 'marketplace_integrations_mercadolivre_question_blocklist', methods: ['GET'])]
    #[SecurityAttribute("is_granted('ROLE_HUMAN')")]
    public function blocklist(Request $request): JsonResponse
    {
        $q = $request->query;

        return $this->run($request, [], fn (People $c, string $seller): array => $this->messaging->listBlockedBuyers($c, $seller, (int) $q->get('limit', 50), (int) $q->get('offset', 0)));
    }

    #[Route('/marketplace/integrations/mercadolivre/question-blocklist', name: 'marketplace_integrations_mercadolivre_question_block', methods: ['POST'])]
    #[SecurityAttribute("is_granted('ROLE_HUMAN')")]
    public function block(Request $request): JsonResponse
    {
        $payload = $this->payload($request);
        $buyer = $payload['user_id'] ?? '';

        return $this->run($request, $payload, fn (People $c, string $seller): array => $this->messaging->blockBuyer($c, $seller, is_scalar($buyer) ? (string) $buyer : ''));
    }

    #[Route('/marketplace/integrations/mercadolivre/question-blocklist/{userId}', name: 'marketplace_integrations_mercadolivre_question_unblock', methods: ['DELETE'], requirements: ['userId' => '\d{1,20}'])]
    #[SecurityAttribute("is_granted('ROLE_HUMAN')")]
    public function unblock(string $userId, Request $request): JsonResponse
    {
        return $this->run($request, $this->payload($request), fn (People $c, string $seller): array => $this->messaging->unblockBuyer($c, $seller, $userId));
    }

    #[Route('/marketplace/integrations/mercadolivre/messages/unread', name: 'marketplace_integrations_mercadolivre_messages_unread', methods: ['GET'])]
    #[SecurityAttribute("is_granted('ROLE_HUMAN')")]
    public function unread(Request $request): JsonResponse
    {
        return $this->run($request, [], fn (People $c): array => $this->messaging->listUnreadMessages($c));
    }

    #[Route('/marketplace/integrations/mercadolivre/messages/packs/{packId}', name: 'marketplace_integrations_mercadolivre_pack_messages', methods: ['GET'], requirements: ['packId' => '\d{1,20}'])]
    #[SecurityAttribute("is_granted('ROLE_HUMAN')")]
    public function packMessages(string $packId, Request $request): JsonResponse
    {
        $q = $request->query;

        return $this->run($request, [], fn (People $c, string $seller): array => $this->messaging->getPackMessages($c, $seller, $packId, (int) $q->get('limit', 50), (int) $q->get('offset', 0)));
    }

    #[Route('/marketplace/integrations/mercadolivre/messages/packs/{packId}', name: 'marketplace_integrations_mercadolivre_pack_message_send', methods: ['POST'], requirements: ['packId' => '\d{1,20}'])]
    #[SecurityAttribute("is_granted('ROLE_HUMAN')")]
    public function sendMessage(string $packId, Request $request): JsonResponse
    {
        $payload = $this->payload($request);

        return $this->run($request, $payload, fn (People $c, string $seller): array => $this->messaging->sendPackMessage($c, $seller, $packId, $payload['text'] ?? null));
    }

    /** @param array<string, mixed> $payload */
    private function run(Request $request, array $payload, callable $action): JsonResponse
    {
        $company = $this->resolveCompany($request, $payload);
        if (!$company instanceof People) {
            return new JsonResponse(['error' => 'provider_not_found'], Response::HTTP_BAD_REQUEST);
        }
        $state = $this->mercadoLivreService->getStoredIntegrationState($company);
        if (empty($state['connected'])) {
            return new JsonResponse(['success' => false, 'error' => 'mercadolivre_not_connected'], Response::HTTP_CONFLICT);
        }
        $result = $action($company, (string) ($state['user_id'] ?? ''));

        return new JsonResponse($result, $this->status($result));
    }

    private function status(array $result): int
    {
        if (!empty($result['success'])) {
            return Response::HTTP_OK;
        }
        $error = $result['error'] ?? '';

        return in_array($error, self::BAD_REQUEST, true)
            ? Response::HTTP_BAD_REQUEST
            : (in_array($error, self::CONFLICT, true) ? Response::HTTP_CONFLICT : Response::HTTP_BAD_GATEWAY);
    }

    /** @return array<string, mixed> */
    private function payload(Request $request): array
    {
        $content = trim((string) $request->getContent());

        return $content === '' ? [] : $this->requestPayloadService->decodeJsonContent($content);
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
