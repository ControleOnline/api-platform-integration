<?php

declare(strict_types=1);

namespace ControleOnline\Controller\Catalog;

use ControleOnline\Service\ApiCatalog\ApiCatalogContributorInterface;
use ControleOnline\Service\ApiCatalog\EndpointInput;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/** Runs an endpoint declared in the API catalog: validates the input against its declaration and shapes the errors. */
trait RunsCatalogEndpoint
{
    /** @param \Closure(array<string, mixed>): mixed $action */
    private function run(Request $request, ApiCatalogContributorInterface $catalog, string $endpoint, \Closure $action): JsonResponse
    {
        $declaration = $catalog->endpoints()[$endpoint] ?? null;
        if ($declaration === null) {
            // Declarations depend on the user and on the server configuration.
            return new JsonResponse(['error' => 'Not available to the current user'], JsonResponse::HTTP_FORBIDDEN);
        }

        try {
            return new JsonResponse($action(EndpointInput::read($request, $declaration)));
        } catch (\InvalidArgumentException $exception) {
            $denied = str_contains($exception->getMessage(), 'not accessible');

            return new JsonResponse(['error' => $exception->getMessage()], $denied ? JsonResponse::HTTP_FORBIDDEN : JsonResponse::HTTP_BAD_REQUEST);
        }
    }
}
