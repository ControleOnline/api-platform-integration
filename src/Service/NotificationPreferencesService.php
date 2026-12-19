<?php

namespace ControleOnline\Service;

/**
 * Personal (pessoa fisica) notification preferences, ui-common#243 /
 * api-platform-integration#365.
 *
 * One entry per notification type (order, ticket, ticket escalation); each
 * type can be turned off as a whole or per channel (push, e-mail, WhatsApp).
 * Everything defaults to enabled: the person only turns off what they do not
 * want. The chosen e-mail/WhatsApp destination must be one of the contacts
 * already registered for the person. Pure rules, no framework: the HTTP layer
 * (NotificationController) loads/saves and sends.
 */
class NotificationPreferencesService
{
    public const TYPES = ['order', 'ticket', 'ticketEscalation'];
    public const CHANNELS = ['push', 'email', 'whatsapp'];

    /** extra_data.data_value is varchar(255); nothing stored may exceed it. */
    public const STORAGE_VALUE_MAX_LENGTH = 255;

    /** Legacy single field, kept as flags only for existing readers. */
    public const STORAGE_FIELD = 'notificationPreferences';

    public const TYPE_LABELS = [
        'order' => 'Pedidos',
        'ticket' => 'Chamados',
        'ticketEscalation' => 'Escalação de chamado',
    ];

    /** @return array<string, array{enabled: bool, channels: array<string, bool>, email: string, whatsapp: string}> */
    public static function defaults(array $emails = [], array $phones = []): array
    {
        return self::normalize(null, $emails, $phones);
    }

    /**
     * Fills defaults (everything on), drops unknown types/channels and keeps
     * the chosen destination only when it is a registered contact (falling
     * back to the first registered one, so a test always has a target).
     *
     * @param list<string> $emails registered e-mails of the person
     * @param list<string> $phones registered phones of the person (digits)
     */
    public static function normalize(mixed $input, array $emails = [], array $phones = []): array
    {
        $source = is_array($input) ? $input : [];
        $emails = self::uniqueEmails($emails);
        $phones = self::uniquePhones($phones);

        $preferences = [];
        foreach (self::TYPES as $type) {
            $stored = is_array($source[$type] ?? null) ? $source[$type] : [];
            $storedChannels = is_array($stored['channels'] ?? null) ? $stored['channels'] : [];
            $chosenEmail = self::normalizeEmail((string) ($stored['email'] ?? ''));
            $chosenPhone = self::normalizePhone((string) ($stored['whatsapp'] ?? ''));

            $preferences[$type] = [
                'enabled' => self::normalizeBoolean($stored['enabled'] ?? null),
                'channels' => [
                    'push' => self::normalizeBoolean($storedChannels['push'] ?? null),
                    'email' => self::normalizeBoolean($storedChannels['email'] ?? null),
                    'whatsapp' => self::normalizeBoolean($storedChannels['whatsapp'] ?? null),
                ],
                'email' => $chosenEmail !== '' && ($emails === [] || in_array($chosenEmail, $emails, true))
                    ? $chosenEmail
                    : ($emails[0] ?? ''),
                'whatsapp' => $chosenPhone !== '' && ($phones === [] || self::phoneMatchesAny($chosenPhone, $phones))
                    ? $chosenPhone
                    : ($phones[0] ?? ''),
            ];
        }

        return $preferences;
    }

    /**
     * Why a PUT payload cannot be stored ('' when it can). Unknown types or
     * channels and destinations that are not registered contacts are refused
     * instead of silently rewritten, so the screen never lies about saving.
     *
     * @param list<string> $emails
     * @param list<string> $phones
     */
    public static function validationError(mixed $input, array $emails = [], array $phones = []): string
    {
        if (!is_array($input)) {
            return 'preferences deve ser um objeto por tipo de notificação.';
        }
        $emails = self::uniqueEmails($emails);
        $phones = self::uniquePhones($phones);

        foreach ($input as $type => $stored) {
            if (!in_array($type, self::TYPES, true)) {
                return sprintf('Tipo de notificação desconhecido: %s.', (string) $type);
            }
            if (!is_array($stored)) {
                return sprintf('Preferências de %s devem ser um objeto.', (string) $type);
            }
            $channels = $stored['channels'] ?? [];
            if (!is_array($channels)) {
                return sprintf('Canais de %s devem ser um objeto.', (string) $type);
            }
            foreach (array_keys($channels) as $channel) {
                if (!in_array($channel, self::CHANNELS, true)) {
                    return sprintf('Canal de notificação desconhecido: %s.', (string) $channel);
                }
            }
            $email = self::normalizeEmail((string) ($stored['email'] ?? ''));
            if ($email !== '' && !in_array($email, $emails, true)) {
                return 'O e-mail escolhido precisa ser um e-mail cadastrado da pessoa.';
            }
            $phone = self::normalizePhone((string) ($stored['whatsapp'] ?? ''));
            if ($phone !== '' && !self::phoneMatchesAny($phone, $phones)) {
                return 'O WhatsApp escolhido precisa ser um número cadastrado da pessoa.';
            }
        }

        return '';
    }

    /** Per-type extra_data field holding the full preferences of one type. */
    public static function storageFieldForType(string $type): string
    {
        return self::STORAGE_FIELD . '.' . $type;
    }

    /**
     * Values to persist in extra_data, keyed by field name
     * (api-platform-integration#365).
     *
     * The full JSON of the three types (flags plus chosen e-mail/WhatsApp
     * repeated per type, ~436 chars) does not fit extra_data.data_value
     * varchar(255) and the PUT died with SQLSTATE 1406 in production. Each
     * type is stored in its own field (full JSON of one type), and the
     * legacy single field keeps only the enabled/channel flags as 0/1
     * (214 chars; boolean flags alone would reach 262 with everything off),
     * so existing readers of that field keep seeing the right switches.
     *
     * @param array<string, array{enabled: bool, channels: array<string, bool>, email: string, whatsapp: string}> $preferences normalized
     * @return array<string, string> field name => JSON value
     */
    public static function storageValues(array $preferences): array
    {
        $normalized = self::normalize($preferences);
        $values = [];
        $flags = [];
        foreach (self::TYPES as $type) {
            $values[self::storageFieldForType($type)] = self::encodeJson($normalized[$type]);
            $flags[$type] = [
                'enabled' => $normalized[$type]['enabled'] ? 1 : 0,
                'channels' => [
                    'push' => $normalized[$type]['channels']['push'] ? 1 : 0,
                    'email' => $normalized[$type]['channels']['email'] ? 1 : 0,
                    'whatsapp' => $normalized[$type]['channels']['whatsapp'] ? 1 : 0,
                ],
            ];
        }
        $values[self::STORAGE_FIELD] = self::encodeJson($flags);

        return $values;
    }

    /** First field whose value would overflow data_value, '' when all fit. */
    public static function oversizedStorageField(array $storageValues): string
    {
        foreach ($storageValues as $field => $value) {
            if (mb_strlen((string) $value) > self::STORAGE_VALUE_MAX_LENGTH) {
                return (string) $field;
            }
        }

        return '';
    }

    /**
     * Rebuilds the stored preferences input from the per-type fields,
     * falling back to the legacy single field when no per-type value
     * exists (rows written before #365, or flags written by storageValues).
     *
     * @param array<string, ?string> $storedByType type => stored JSON
     */
    public static function decodeStoredPreferences(array $storedByType, ?string $legacy): ?array
    {
        $decoded = [];
        foreach (self::TYPES as $type) {
            $value = $storedByType[$type] ?? null;
            $typePreferences = $value !== null ? json_decode($value, true) : null;
            if (is_array($typePreferences)) {
                $decoded[$type] = $typePreferences;
            }
        }
        if ($decoded !== []) {
            return $decoded;
        }

        $legacyDecoded = $legacy !== null ? json_decode($legacy, true) : null;

        return is_array($legacyDecoded) ? $legacyDecoded : null;
    }

    private static function encodeJson(array $value): string
    {
        return (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    public static function isChannelEnabled(array $preferences, string $type, string $channel): bool
    {
        $normalized = self::normalize($preferences);

        return (bool) (($normalized[$type]['enabled'] ?? false) && ($normalized[$type]['channels'][$channel] ?? false));
    }

    /** @return array{title: string, body: string} same [TESTE] content on every channel */
    public static function testContent(string $type): array
    {
        $label = self::TYPE_LABELS[$type] ?? $type;

        return [
            'title' => '[TESTE] ' . $label,
            'body' => sprintf(
                'Teste de notificação de %s: se você está vendo isto, este canal chega até você.',
                mb_strtolower($label)
            ),
        ];
    }

    public static function normalizeEmail(string $value): string
    {
        return mb_strtolower(trim($value));
    }

    public static function normalizePhone(string $value): string
    {
        return (string) preg_replace('/\D+/', '', $value);
    }

    /** Brazilian numbers compare equal with or without the 55 country code. */
    public static function phoneMatchesAny(string $phone, array $phones): bool
    {
        $phone = self::normalizePhone($phone);
        foreach ($phones as $registered) {
            $registered = self::normalizePhone((string) $registered);
            if ($registered === '') {
                continue;
            }
            if ($phone === $registered
                || $phone === '55' . $registered
                || '55' . $phone === $registered) {
                return true;
            }
        }

        return false;
    }

    /** Destination with country code, as WhatsApp transports expect it. */
    public static function whatsappDestination(string $phone): string
    {
        $phone = self::normalizePhone($phone);
        if ((strlen($phone) === 10 || strlen($phone) === 11) && !str_starts_with($phone, '55')) {
            return '55' . $phone;
        }

        return $phone;
    }

    private static function normalizeBoolean(mixed $value): bool
    {
        if ($value === null || $value === '') {
            return true;
        }

        return $value === true || $value === 1 || $value === '1'
            || mb_strtolower(trim((string) $value)) === 'true';
    }

    /** @return list<string> */
    private static function uniqueEmails(array $emails): array
    {
        $out = [];
        foreach ($emails as $email) {
            $email = self::normalizeEmail((string) $email);
            if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) && !in_array($email, $out, true)) {
                $out[] = $email;
            }
        }

        return $out;
    }

    /** @return list<string> */
    private static function uniquePhones(array $phones): array
    {
        $out = [];
        foreach ($phones as $phone) {
            $phone = self::normalizePhone((string) $phone);
            if (strlen($phone) >= 10 && !in_array($phone, $out, true)) {
                $out[] = $phone;
            }
        }

        return $out;
    }
}
