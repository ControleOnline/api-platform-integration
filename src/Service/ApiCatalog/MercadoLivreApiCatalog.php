<?php

declare(strict_types=1);

namespace ControleOnline\Service\ApiCatalog;

/** Mercado Livre endpoints. company_id always goes in the query string; the body has only the fields of the operation. */
abstract class MercadoLivreApiCatalog extends CompanyApiCatalog
{
    public const BASE = '/marketplace/integrations/mercadolivre';

    protected const AREA = 'marketplaces';

    protected static function write(string $description, array $fields = [], array $required = [], array $params = []): array
    {
        return ['write' => true, 'body' => [
            'type' => 'object',
            'properties' => $fields,
            'required' => $required,
            'additionalProperties' => false,
        ]] + self::read($description, params: $params);
    }

    /** DELETE: everything goes in the query string. */
    protected static function remove(string $description, array $query = [], array $params = [], array $required = []): array
    {
        return ['write' => true] + self::read($description, $query, $params, $required);
    }
}
