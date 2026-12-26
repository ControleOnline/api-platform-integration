<?php

namespace ControleOnline\Library\Dropshipping;

/**
 * Connection data of one dropshipping supplier of one company. The token never leaves this object: it is read
 * from the company config (never logged, never returned by the API).
 */
final class SupplierConfig
{
    /**
     * @param array<string, mixed> $mapping JSON paths ("a.b.c") of the supplier response, see GenericRestSupplierConnector
     */
    public function __construct(
        public readonly string $key,
        public readonly string $baseUrl,
        public readonly string $token = '',
        public readonly string $authHeader = 'Authorization',
        public readonly string $authScheme = 'Bearer',
        public readonly array $mapping = [],
    ) {
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        return new self(
            strtolower(trim((string) ($data['key'] ?? ''))),
            rtrim(trim((string) ($data['base_url'] ?? '')), '/'),
            (string) ($data['token'] ?? ''),
            (string) ($data['auth_header'] ?? 'Authorization'),
            (string) ($data['auth_scheme'] ?? 'Bearer'),
            is_array($data['mapping'] ?? null) ? $data['mapping'] : [],
        );
    }

    public function isUsable(): bool
    {
        return $this->key !== '' && str_starts_with($this->baseUrl, 'https://') && $this->token !== '';
    }
}
