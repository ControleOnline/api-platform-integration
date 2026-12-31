<?php

declare(strict_types=1);

namespace ControleOnline\Controller\MercadoLivre;

use ControleOnline\Controller\Catalog\RunsCatalogEndpoint;
use ControleOnline\Service\ApiCatalog\MercadoLivreItemsApiCatalog;
use ControleOnline\Service\McpBusinessTools;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** Listings, categories and account of the company's Mercado Livre seller (api-community#1144). */
#[IsGranted('ROLE_HUMAN')]
#[Route(MercadoLivreItemsApiCatalog::BASE)]
final class ItemsController
{
    use RunsCatalogEndpoint;

    public function __construct(
        private readonly McpBusinessTools $tools,
        private readonly MercadoLivreItemsApiCatalog $catalog,
    ) {
    }

    #[Route('/connection', name: 'mercadolivre_items_status', methods: ['GET'])]
    public function status(Request $request): JsonResponse
    {
        return $this->tool($request, 'GET /connection');
    }

    #[Route('/seller', name: 'mercadolivre_items_get_current_user', methods: ['GET'])]
    public function getCurrentUser(Request $request): JsonResponse
    {
        return $this->tool($request, 'GET /seller');
    }

    #[Route('/items', name: 'mercadolivre_items_search_items', methods: ['GET'])]
    public function searchItems(Request $request): JsonResponse
    {
        return $this->tool($request, 'GET /items');
    }

    #[Route('/items/{item_id}/description', name: 'mercadolivre_items_get_item_description', methods: ['GET'])]
    public function getItemDescription(Request $request): JsonResponse
    {
        return $this->tool($request, 'GET /items/{item_id}/description');
    }

    #[Route('/items/{item_id}/clips', name: 'mercadolivre_items_get_item_clips', methods: ['GET'])]
    public function getItemClips(Request $request): JsonResponse
    {
        return $this->tool($request, 'GET /items/{item_id}/clips');
    }

    #[Route('/categories/{category_id}', name: 'mercadolivre_items_get_category', methods: ['GET'])]
    public function getCategory(Request $request): JsonResponse
    {
        return $this->tool($request, 'GET /categories/{category_id}');
    }

    #[Route('/categories/{category_id}/attributes', name: 'mercadolivre_items_get_category_attributes', methods: ['GET'])]
    public function getCategoryAttributes(Request $request): JsonResponse
    {
        return $this->tool($request, 'GET /categories/{category_id}/attributes');
    }

    #[Route('/seller-orders', name: 'mercadolivre_items_search_orders', methods: ['GET'])]
    public function searchOrders(Request $request): JsonResponse
    {
        return $this->tool($request, 'GET /seller-orders');
    }

    #[Route('/seller-orders/import', name: 'mercadolivre_items_import_orders', methods: ['POST'])]
    public function importOrders(Request $request): JsonResponse
    {
        return $this->tool($request, 'POST /seller-orders/import');
    }

    #[Route('/items/import', name: 'mercadolivre_items_import_products', methods: ['POST'])]
    public function importProducts(Request $request): JsonResponse
    {
        return $this->tool($request, 'POST /items/import');
    }

    #[Route('/items', name: 'mercadolivre_items_create_item', methods: ['POST'])]
    public function createItem(Request $request): JsonResponse
    {
        return $this->tool($request, 'POST /items');
    }

    #[Route('/items/{item_id}', name: 'mercadolivre_items_update_item', methods: ['PATCH'])]
    public function updateItem(Request $request): JsonResponse
    {
        return $this->tool($request, 'PATCH /items/{item_id}');
    }

    #[Route('/items/{item_id}/description', name: 'mercadolivre_items_update_item_description', methods: ['PUT'])]
    public function updateItemDescription(Request $request): JsonResponse
    {
        return $this->tool($request, 'PUT /items/{item_id}/description');
    }

    #[Route('/items/{item_id}/status', name: 'mercadolivre_items_update_item_status', methods: ['PUT'])]
    public function updateItemStatus(Request $request): JsonResponse
    {
        return $this->tool($request, 'PUT /items/{item_id}/status');
    }

    #[Route('/items/{item_id}/sync', name: 'mercadolivre_items_sync_item', methods: ['POST'])]
    public function syncItem(Request $request): JsonResponse
    {
        return $this->tool($request, 'POST /items/{item_id}/sync');
    }

    #[Route('/items/{item_id}/clips', name: 'mercadolivre_items_upload_item_clip', methods: ['POST'])]
    public function uploadItemClip(Request $request): JsonResponse
    {
        return $this->tool($request, 'POST /items/{item_id}/clips');
    }

    private function tool(Request $request, string $endpoint): JsonResponse
    {
        [$method, $path] = explode(' ', $endpoint, 2);

        return $this->run(
            $request,
            $this->catalog,
            $method . ' ' . MercadoLivreItemsApiCatalog::BASE . $path,
            fn (array $in): array => $this->tools->call(MercadoLivreItemsApiCatalog::TOOLS[$endpoint], $in)
        );
    }
}
