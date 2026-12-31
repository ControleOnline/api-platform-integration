<?php

declare(strict_types=1);

namespace ControleOnline\Service\ApiCatalog;

use ControleOnline\Service\McpToolProviderInterface;

/**
 * Declares as endpoints what an existing tool provider offers (GitHub, Paperclip, Trello), with the provider's own
 * schemas. The provider lists only what the current user may use and what is configured on the server, so the
 * catalog hides the rest, and it checks permission again on the call.
 */
abstract class ToolApiCatalog implements ApiCatalogContributorInterface
{
    protected const RESOURCE = '';
    protected const KEYWORDS = '';

    /** "METHOD /path" => tool. A method other than GET is a write. */
    public const ENDPOINTS = [];

    public function __construct(private readonly McpToolProviderInterface $tools)
    {
    }

    public function endpoints(): array
    {
        $offered = array_column($this->tools->definitions(true), null, 'name');
        $endpoints = [];
        foreach (static::ENDPOINTS as $endpoint => $tool) {
            if (isset($offered[$tool])) {
                $endpoints[$endpoint] = self::endpoint($endpoint, $offered[$tool]);
            }
        }

        return $endpoints;
    }

    /** @param array<string, mixed> $arguments validated by EndpointInput */
    public function call(string $endpoint, array $arguments): mixed
    {
        return $this->tools->call(static::ENDPOINTS[$endpoint], $arguments, !str_starts_with($endpoint, 'GET '));
    }

    private static function endpoint(string $endpoint, array $tool): array
    {
        $properties = (array) $tool['inputSchema']['properties'];
        $required = $tool['inputSchema']['required'] ?? [];
        preg_match_all('/\{(\w+)\}/', $endpoint, $matches);
        $params = array_intersect_key($properties, array_flip($matches[1]));
        $fields = array_diff_key($properties, $params);
        $required = array_values(array_diff($required, $matches[1]));

        // Texts of the tools refer to each other by tool name.
        $names = array_flip(static::ENDPOINTS) + ['list_my_companies' => 'GET /my-companies'];
        $declaration = [
            'area' => 'integration',
            'resource' => static::RESOURCE,
            'keywords' => static::KEYWORDS,
            'description' => strtr($tool['description'], $names),
            'params' => $params,
        ];

        return $declaration + (str_starts_with($endpoint, 'GET ')
            ? ['query' => $fields, 'required' => $required]
            : ['write' => true, 'body' => ['type' => 'object', 'properties' => $fields, 'required' => $required, 'additionalProperties' => false]]);
    }
}
