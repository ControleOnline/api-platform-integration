<?php

namespace ControleOnline\Controller\Notification;

use ControleOnline\Entity\People;
use ControleOnline\Service\ExtraDataService;
use ControleOnline\Service\IntegrationService;
use ControleOnline\Service\NotificationPreferencesService;
use ControleOnline\Service\TicketPushService;
use ControleOnline\Service\WhatsAppService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Mailer\Transport;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface as Security;
use Symfony\Component\Security\Http\Attribute\Security as SecurityAttribute;

/**
 * Personal notification preferences and per type/channel test
 * (ui-common#243, api-platform-integration#365).
 *
 * Always about the signed-in person (users.people_id); a peopleId in the body
 * is never accepted. Preferences persist as JSON in extra_data
 * (context "notifications") on the People, one field per type plus the
 * legacy flags-only field: the full three-type JSON overflowed
 * extra_data.data_value varchar(255) in production (#365).
 * A test only succeeds after the provider accepts it: push goes to this very
 * device, e-mail/WhatsApp only to a contact registered for the person.
 */
class NotificationController extends AbstractController
{
    private const EXTRA_DATA_CONTEXT = 'notifications';
    private const EXTRA_DATA_FIELD = NotificationPreferencesService::STORAGE_FIELD;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly Security $security,
        private readonly ExtraDataService $extraDataService,
        private readonly TicketPushService $ticketPushService,
        private readonly WhatsAppService $whatsAppService,
        private readonly IntegrationService $integrationService,
    ) {}

    #[Route('/notifications/preferences', name: 'notification_preferences_get', methods: ['GET'])]
    #[SecurityAttribute("is_granted('ROLE_HUMAN')")]
    public function getPreferences(): JsonResponse
    {
        $people = $this->authenticatedPeople();
        if (!$people instanceof People) {
            return $this->error('people_not_found', 'Pessoa logada não encontrada.', Response::HTTP_UNAUTHORIZED);
        }
        [$emails, $phones] = $this->registeredContacts($people);

        return new JsonResponse([
            'preferences' => $this->loadPreferences($people, $emails, $phones),
            'contacts' => ['emails' => $emails, 'phones' => $phones],
        ]);
    }

    #[Route('/notifications/preferences', name: 'notification_preferences_put', methods: ['PUT'])]
    #[SecurityAttribute("is_granted('ROLE_HUMAN')")]
    public function putPreferences(Request $request): JsonResponse
    {
        $people = $this->authenticatedPeople();
        if (!$people instanceof People) {
            return $this->error('people_not_found', 'Pessoa logada não encontrada.', Response::HTTP_UNAUTHORIZED);
        }
        $payload = $this->parseJsonBody($request);
        $input = is_array($payload['preferences'] ?? null) ? $payload['preferences'] : $payload;
        [$emails, $phones] = $this->registeredContacts($people);

        $validationError = NotificationPreferencesService::validationError($input, $emails, $phones);
        if ($validationError !== '') {
            return $this->error('invalid_preferences', $validationError, Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $preferences = NotificationPreferencesService::normalize($input, $emails, $phones);
        $storageValues = NotificationPreferencesService::storageValues($preferences);
        if (NotificationPreferencesService::oversizedStorageField($storageValues) !== '') {
            return $this->error(
                'invalid_preferences',
                'As preferências escolhidas são longas demais para salvar. Confira os contatos cadastrados.',
                Response::HTTP_UNPROCESSABLE_ENTITY
            );
        }
        foreach ($storageValues as $field => $value) {
            $this->extraDataService->upsertExtraDataValue(
                self::EXTRA_DATA_CONTEXT,
                'People',
                (int) $people->getId(),
                $field,
                $value,
                'text',
                'notification-preferences'
            );
        }

        return new JsonResponse([
            'preferences' => $preferences,
            'contacts' => ['emails' => $emails, 'phones' => $phones],
        ]);
    }

    #[Route('/notifications/test', name: 'notification_test', methods: ['POST'])]
    #[SecurityAttribute("is_granted('ROLE_HUMAN')")]
    public function test(Request $request): JsonResponse
    {
        $people = $this->authenticatedPeople();
        if (!$people instanceof People) {
            return $this->error('people_not_found', 'Pessoa logada não encontrada.', Response::HTTP_UNAUTHORIZED);
        }
        $payload = $this->parseJsonBody($request);
        $type = trim((string) ($payload['type'] ?? ''));
        $channel = trim((string) ($payload['channel'] ?? ''));
        if (!in_array($type, NotificationPreferencesService::TYPES, true)) {
            return $this->error('invalid_type', 'Tipo de notificação desconhecido.', Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        if (!in_array($channel, NotificationPreferencesService::CHANNELS, true)) {
            return $this->error('invalid_channel', 'Canal de notificação desconhecido.', Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        // Server-side content: the client cannot turn the test into arbitrary spam.
        $content = NotificationPreferencesService::testContent($type);
        [$emails, $phones] = $this->registeredContacts($people);

        try {
            return match ($channel) {
                'push' => $this->testPush($people, $type, $content, $payload, $request),
                'email' => $this->testEmail($type, $content, $payload, $emails),
                'whatsapp' => $this->testWhatsApp($people, $type, $content, $payload, $phones),
            };
        } catch (\Throwable $e) {
            return $this->error('notification_test_failed', $e->getMessage(), Response::HTTP_BAD_GATEWAY);
        }
    }

    /** Push only to this very device; never to another device of the person. */
    private function testPush(People $people, string $type, array $content, array $payload, Request $request): JsonResponse
    {
        $deviceEntityId = (int) preg_replace('/\D+/', '', (string) ($payload['deviceEntityId'] ?? ''));
        $device = trim((string) ($payload['device'] ?? $request->headers->get('DEVICE', '')));
        if ($deviceEntityId <= 0 && $device === '') {
            return $this->error(
                'device_not_identified',
                'Aparelho atual não identificado para o teste push.',
                Response::HTTP_UNPROCESSABLE_ENTITY
            );
        }

        $tokens = [];
        foreach ($this->ticketPushService->tokenEntries([(int) $people->getId()]) as $entry) {
            // Either reference identifies this device: the local id is enough even when the
            // app never learned the device entity id (PUT /notifications/push-token, #375).
            $matches = ($deviceEntityId > 0 && $entry['deviceId'] === $deviceEntityId)
                || ($device !== '' && $entry['device'] === $device);
            if ($matches) {
                $tokens[$entry['token']] = $entry['platform'];
            }
        }
        if ($tokens === []) {
            return $this->error(
                'device_without_push_token',
                'Este aparelho ainda não tem token de push registrado. Permita as notificações e tente de novo.',
                Response::HTTP_UNPROCESSABLE_ENTITY
            );
        }

        $results = $this->ticketPushService->deliver(
            $tokens,
            $content['title'],
            $content['body'],
            ['event' => 'notification.test', 'type' => $type, 'channel' => 'push'],
            ['tag' => 'notification-test-' . $type]
        );
        $sent = array_filter($results, static fn (array $result): bool => $result['ok']);
        if ($sent === []) {
            $providerError = trim((string) ($results[0]['error'] ?? ''));
            return $this->error(
                'push_provider_error',
                'O provedor de push recusou o teste' . ($providerError !== '' ? ': ' . $providerError : '.'),
                Response::HTTP_BAD_GATEWAY
            );
        }

        return new JsonResponse([
            'sent' => true,
            'type' => $type,
            'channel' => 'push',
            'devices' => count($sent),
        ]);
    }

    private function testEmail(string $type, array $content, array $payload, array $emails): JsonResponse
    {
        $email = NotificationPreferencesService::normalizeEmail((string) ($payload['email'] ?? ''));
        if ($email === '') {
            $email = $emails[0] ?? '';
        }
        if (!in_array($email, $emails, true)) {
            return $this->error(
                'email_not_registered',
                'Escolha um e-mail cadastrado para receber o teste.',
                Response::HTTP_UNPROCESSABLE_ENTITY
            );
        }

        $dsn = trim((string) ($_ENV['MAILER_DSN'] ?? $_SERVER['MAILER_DSN'] ?? getenv('MAILER_DSN') ?: ''));
        if ($dsn === '') {
            return $this->error('mailer_not_configured', 'Envio de e-mail não configurado no servidor.', Response::HTTP_SERVICE_UNAVAILABLE);
        }
        $from = trim((string) ($_ENV['MAILER_FROM'] ?? $_SERVER['MAILER_FROM'] ?? getenv('MAILER_FROM') ?: ''));
        if (!filter_var($from, FILTER_VALIDATE_EMAIL)) {
            $from = $this->senderFromDsn($dsn);
        }
        if (!filter_var($from, FILTER_VALIDATE_EMAIL)) {
            return $this->error('mailer_not_configured', 'Remetente de e-mail não configurado no servidor.', Response::HTTP_SERVICE_UNAVAILABLE);
        }
        $fromName = trim((string) ($_ENV['MAILER_FROM_NAME'] ?? $_SERVER['MAILER_FROM_NAME'] ?? getenv('MAILER_FROM_NAME') ?: ''));

        $message = (new Email())
            ->from($fromName !== '' ? new Address($from, $fromName) : $from)
            ->to($email)
            ->subject($content['title'])
            ->text($content['body'])
            ->html(nl2br(htmlspecialchars($content['body'], ENT_QUOTES, 'UTF-8')));
        Transport::fromDsn($dsn)->send($message);

        return new JsonResponse(['sent' => true, 'type' => $type, 'channel' => 'email', 'email' => $email]);
    }

    private function testWhatsApp(People $people, string $type, array $content, array $payload, array $phones): JsonResponse
    {
        $phone = NotificationPreferencesService::normalizePhone((string) ($payload['phone'] ?? ''));
        if ($phone === '') {
            $phone = $phones[0] ?? '';
        }
        if (!NotificationPreferencesService::phoneMatchesAny($phone, $phones)) {
            return $this->error(
                'phone_not_registered',
                'Escolha um número cadastrado para receber o teste no WhatsApp.',
                Response::HTTP_UNPROCESSABLE_ENTITY
            );
        }

        $origin = $this->whatsAppOrigin($people);
        if ($origin === '') {
            return $this->error(
                'whatsapp_connection_not_found',
                'Nenhuma conexão de WhatsApp encontrada para enviar o teste.',
                Response::HTTP_UNPROCESSABLE_ENTITY
            );
        }

        $destination = NotificationPreferencesService::whatsappDestination($phone);
        $integrationPayload = json_encode([
            'action' => 'sendMessage',
            'origin' => $origin,
            'destination' => $destination,
            'message' => $content['title'] . "\n" . $content['body'],
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $integration = $this->integrationService->addIntegration(
            (string) $integrationPayload,
            'WhatsApp',
            null,
            null,
            $people
        );

        return new JsonResponse([
            'sent' => true,
            'queued' => true,
            'integrationId' => $integration->getId(),
            'type' => $type,
            'channel' => 'whatsapp',
            'phone' => $destination,
        ], Response::HTTP_ACCEPTED);
    }

    /** Origin number of a WhatsApp connection of the person or of their companies. */
    private function whatsAppOrigin(People $people): string
    {
        $candidates = [$people];
        $rows = $this->entityManager->getConnection()->fetchAllAssociative(
            'SELECT DISTINCT company_id FROM people_link WHERE people_id = ? AND enable = 1',
            [(int) $people->getId()]
        );
        foreach ($rows as $row) {
            $company = $this->entityManager->getRepository(People::class)->find((int) $row['company_id']);
            if ($company instanceof People) {
                $candidates[] = $company;
            }
        }

        foreach ($candidates as $candidate) {
            $connection = $this->whatsAppService->searchConnectionFromPeople($candidate, null, true);
            $phone = $connection?->getPhone();
            if ($phone) {
                $origin = $phone->getDdi() . $phone->getDdd() . $phone->getPhone();
                if (strlen((string) $origin) >= 12) {
                    return (string) $origin;
                }
            }
        }

        return '';
    }

    private function loadPreferences(People $people, array $emails, array $phones): array
    {
        $storedByType = [];
        foreach (NotificationPreferencesService::TYPES as $type) {
            $storedByType[$type] = $this->extraDataService->getExtraDataValue(
                self::EXTRA_DATA_CONTEXT,
                'People',
                (int) $people->getId(),
                NotificationPreferencesService::storageFieldForType($type)
            );
        }
        $legacy = $this->extraDataService->getExtraDataValue(
            self::EXTRA_DATA_CONTEXT,
            'People',
            (int) $people->getId(),
            self::EXTRA_DATA_FIELD
        );
        $decoded = NotificationPreferencesService::decodeStoredPreferences($storedByType, $legacy);

        return NotificationPreferencesService::normalize($decoded, $emails, $phones);
    }

    /**
     * E-mails/phones registered for the person (people -> email/phone), plus
     * the login username when it is an e-mail, as the profile screen shows it.
     *
     * @return array{0: list<string>, 1: list<string>}
     */
    private function registeredContacts(People $people): array
    {
        $connection = $this->entityManager->getConnection();
        $emails = array_column($connection->fetchAllAssociative(
            'SELECT email FROM email WHERE people_id = ? ORDER BY id ASC',
            [(int) $people->getId()]
        ), 'email');

        $user = $this->security->getToken()?->getUser();
        $username = is_object($user) && method_exists($user, 'getUsername') ? (string) $user->getUsername() : '';
        if (filter_var($username, FILTER_VALIDATE_EMAIL)) {
            array_unshift($emails, $username);
        }

        $phones = [];
        foreach ($connection->fetchAllAssociative(
            'SELECT ddi, ddd, phone FROM phone WHERE people_id = ? ORDER BY id ASC',
            [(int) $people->getId()]
        ) as $row) {
            $phones[] = (string) $row['ddi'] . (string) $row['ddd'] . (string) $row['phone'];
        }

        $uniqueEmails = [];
        foreach ($emails as $email) {
            $email = NotificationPreferencesService::normalizeEmail((string) $email);
            if (filter_var($email, FILTER_VALIDATE_EMAIL) && !in_array($email, $uniqueEmails, true)) {
                $uniqueEmails[] = $email;
            }
        }
        $uniquePhones = [];
        foreach ($phones as $phone) {
            $phone = NotificationPreferencesService::normalizePhone($phone);
            if (strlen($phone) >= 10 && !in_array($phone, $uniquePhones, true)) {
                $uniquePhones[] = $phone;
            }
        }
        return [$uniqueEmails, $uniquePhones];
    }

    private function authenticatedPeople(): ?People
    {
        $user = $this->security->getToken()?->getUser();
        $people = is_object($user) && method_exists($user, 'getPeople') ? $user->getPeople() : null;

        return $people instanceof People ? $people : null;
    }

    private function parseJsonBody(Request $request): array
    {
        $decoded = json_decode((string) $request->getContent(), true);

        return is_array($decoded) ? $decoded : [];
    }

    private function senderFromDsn(string $dsn): string
    {
        if (!preg_match('#^[a-z0-9+.-]+://([^:/?]+)#i', $dsn, $matches)) {
            return '';
        }
        $email = rawurldecode((string) ($matches[1] ?? ''));

        return filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : '';
    }

    private function error(string $code, string $message, int $status): JsonResponse
    {
        return new JsonResponse(['error' => $code, 'message' => $message], $status);
    }
}
