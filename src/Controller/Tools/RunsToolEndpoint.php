<?php

declare(strict_types=1);

namespace ControleOnline\Controller\Tools;

use ControleOnline\Controller\Catalog\RunsCatalogEndpoint;
use ControleOnline\Service\ApiCatalog\ToolApiCatalog;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

trait RunsToolEndpoint
{
    use RunsCatalogEndpoint;

    private function tool(Request $request, ToolApiCatalog $catalog, string $endpoint): JsonResponse
    {
        try {
            return $this->run($request, $catalog, $endpoint, static function (array $in) use ($catalog, $endpoint): array {
                $result = $catalog->call($endpoint, $in);
                if (is_string($result)) {
                    // Some tools answer with JSON text, others with a sentence.
                    $decoded = json_decode($result, true);

                    return is_array($decoded) ? $decoded : ['message' => $result];
                }

                return (array) $result;
            });
        } catch (\RuntimeException $exception) {
            // The providers write these messages for the user; anything more specific is not theirs.
            if ($exception::class !== \RuntimeException::class) {
                throw $exception;
            }

            return new JsonResponse(['error' => $exception->getMessage()], JsonResponse::HTTP_BAD_GATEWAY);
        }
    }
}
