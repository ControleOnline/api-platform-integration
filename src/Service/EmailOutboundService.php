<?php

namespace ControleOnline\Service;

use ControleOnline\Entity\Connection;
use ControleOnline\Entity\Integration;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Mailer\Transport;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

/**
 * Integration queue handler (queueName=EmailOutbound): replies to customers through the
 * SMTP of the e-mail connection the conversation came in (queued by TaskInterationService::notifyClient).
 */
class EmailOutboundService
{
    public function __construct(private EntityManagerInterface $manager)
    {
    }

    public function integrate(Integration $integration): array
    {
        $data = json_decode((string) $integration->getBody(), true);
        $connection = is_array($data) ? $this->manager->getRepository(Connection::class)->find((int) ($data['connection_id'] ?? 0)) : null;
        if (!$connection instanceof Connection) {
            throw new \RuntimeException('EmailOutbound: connection not found');
        }
        $config = $connection->getChannelConfigArray();
        $from = (string) ($config['from_address'] ?? $config['username'] ?? '');
        $to = (string) ($data['to'] ?? '');
        if (!filter_var($from, FILTER_VALIDATE_EMAIL) || !filter_var($to, FILTER_VALIDATE_EMAIL)) {
            throw new \RuntimeException('EmailOutbound: invalid from/to address');
        }

        $text = (string) ($data['message'] ?? '');
        $email = (new Email())
            ->from(new Address($from, (string) ($config['from_name'] ?? '')))
            ->to($to)
            ->subject((string) ($data['subject'] ?? ''))
            ->text($text)
            ->html(nl2br(htmlspecialchars($text, ENT_QUOTES, 'UTF-8')));
        // Everyone of the conversation and the same thread in the customer's mailbox (app-community#1799).
        $cc = self::validCc((array) ($data['cc'] ?? []), [$from, $to]);
        if ($cc !== []) {
            $email->cc(...$cc);
        }
        self::thread($email, $data);

        Transport::fromDsn(self::smtpDsn($config))->send($email);

        return ['sent' => true, 'to' => $to, 'cc' => $cc];
    }

    /** @return list<string> valid addresses, without the sender and the main recipient (max 20) */
    public static function validCc(array $cc, array $exclude): array
    {
        $exclude = array_map('strtolower', $exclude);
        $out = [];
        foreach ($cc as $address) {
            $address = strtolower(trim((string) $address));
            if (filter_var($address, FILTER_VALIDATE_EMAIL) && !in_array($address, $exclude, true) && !in_array($address, $out, true)) {
                $out[] = $address;
            }
        }

        return array_slice($out, 0, 20);
    }

    /** Message-ID of this answer and In-Reply-To / References of the e-mails it answers. */
    public static function thread(Email $email, array $data): void
    {
        $strip = static fn ($id): string => trim((string) $id, " \t\r\n<>");
        $valid = static fn (string $id): bool => $id !== '' && str_contains($id, '@') && !preg_match('/[\s<>]/', $id);
        $headers = $email->getHeaders();
        $own = $strip($data['message_id'] ?? '');
        if ($valid($own)) {
            $headers->addIdHeader('Message-ID', $own);
        }
        $reply = $strip($data['in_reply_to'] ?? '');
        if ($valid($reply)) {
            $headers->addIdHeader('In-Reply-To', $reply);
        }
        $references = array_values(array_filter(array_map($strip, (array) ($data['references'] ?? [])), $valid));
        if ($references !== []) {
            $headers->addIdHeader('References', array_slice($references, -10));
        }
    }

    public static function smtpDsn(array $config): string
    {
        if (!empty($config['smtp_dsn'])) {
            return (string) $config['smtp_dsn'];
        }
        $scheme = ($config['smtp_encryption'] ?? 'tls') === 'ssl' ? 'smtps' : 'smtp';

        return sprintf(
            '%s://%s:%s@%s:%d',
            $scheme,
            rawurlencode((string) ($config['smtp_username'] ?? $config['username'] ?? '')),
            rawurlencode((string) ($config['smtp_password'] ?? $config['password'] ?? '')),
            (string) ($config['smtp_host'] ?? ''),
            (int) ($config['smtp_port'] ?? ($scheme === 'smtps' ? 465 : 587)),
        );
    }
}
