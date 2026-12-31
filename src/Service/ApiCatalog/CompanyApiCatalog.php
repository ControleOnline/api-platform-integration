<?php

declare(strict_types=1);

namespace ControleOnline\Service\ApiCatalog;

/** Helpers to declare endpoints that always act for one company (company_id). */
abstract class CompanyApiCatalog implements ApiCatalogContributorInterface
{
    protected const AREA = 'integration';
    protected const RESOURCE = '';
    protected const KEYWORDS = '';

    private const COMPANY = ['company_id' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Company id from GET /my-companies.']];

    protected static function read(string $description, array $query = [], array $params = [], array $required = []): array
    {
        return self::common($description) + [
            'params' => $params,
            'query' => self::COMPANY + $query,
            'required' => ['company_id', ...$required],
        ];
    }

    protected static function write(string $description, array $fields = [], array $required = [], array $params = []): array
    {
        return self::common($description) + [
            'write' => true,
            'params' => $params,
            'body' => [
                'type' => 'object',
                'properties' => self::COMPANY + $fields,
                'required' => ['company_id', ...$required],
                'additionalProperties' => false,
            ],
        ];
    }

    private static function common(string $description): array
    {
        return ['area' => static::AREA, 'resource' => static::RESOURCE, 'keywords' => static::KEYWORDS, 'description' => $description];
    }
}
