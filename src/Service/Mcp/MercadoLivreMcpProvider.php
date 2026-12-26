<?php

declare(strict_types=1);

namespace ControleOnline\Service\Mcp;

use ControleOnline\Entity\People;
use ControleOnline\Service\McpMercadoLivreProviderInterface;
use ControleOnline\Service\MercadoLivre\MercadoLivreCatalogEligibilityApi;
use ControleOnline\Service\MercadoLivre\MercadoLivreCompetitionService;
use ControleOnline\Service\MercadoLivre\MercadoLivreOrderFinanceService;
use ControleOnline\Service\MercadoLivre\MercadoLivreAdsApi;
use ControleOnline\Service\MercadoLivre\MercadoLivreFullApi;
use ControleOnline\Service\MercadoLivre\MercadoLivreFullSyncApi;
use ControleOnline\Service\MercadoLivre\MercadoLivreClaimsApi;
use ControleOnline\Service\MercadoLivre\MercadoLivreListingsApi;
use ControleOnline\Service\MercadoLivre\MercadoLivreNotificationsApi;
use ControleOnline\Service\MercadoLivre\MercadoLivreSalesApi;
use ControleOnline\Service\MercadoLivre\MercadoLivreShippingService;
use ControleOnline\Service\MercadoLivre\MercadoLivreMessagingApi;
use ControleOnline\Service\MercadoLivre\MercadoLivrePromotionsApi;
use ControleOnline\Service\MercadoLivreService;
use ControleOnline\Service\PeopleRoleService;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Exposes the existing Mercado Livre integration through tenant-scoped MCP tools.
 * OAuth and token persistence remain owned by MercadoLivreService.
 */
final class MercadoLivreMcpProvider implements McpMercadoLivreProviderInterface
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly MercadoLivreService $mercadoLivreService,
        private readonly PeopleRoleService $peopleRoleService,
        private readonly MercadoLivreOrderFinanceService $orderFinanceService,
        private readonly MercadoLivreCompetitionService $competitionService,
        private readonly MercadoLivreCatalogEligibilityApi $catalogEligibilityApi,
        private readonly MercadoLivrePromotionsApi $promotionsApi,
        private readonly MercadoLivreAdsApi $adsApi,
        private readonly MercadoLivreFullApi $fullApi,
        private readonly MercadoLivreFullSyncApi $fullSyncApi,
        private readonly MercadoLivreMessagingApi $messagingApi,
        private readonly MercadoLivreClaimsApi $claimsApi,
        private readonly MercadoLivreSalesApi $salesApi,
        private readonly MercadoLivreListingsApi $listingsApi,
        private readonly MercadoLivreNotificationsApi $notificationsApi,
        private readonly MercadoLivreShippingService $shippingService,
    ) {
    }

    public function getStatus(int $companyId): array
    {
        $company = $this->resolveAccessibleCompany($companyId);
        $state = $this->mercadoLivreService->getStoredIntegrationState($company);

        return [
            'company_id' => $companyId,
            'marketplace' => 'mercadolivre',
            'connected' => (bool) ($state['connected'] ?? false),
            'seller_id' => $state['seller_id'] ?? null,
            'imported_product_count' => (int) ($state['imported_product_count'] ?? 0),
            'last_sync_at' => $state['last_sync_at'] ?? null,
            'last_error_code' => $state['last_error_code'] ?? null,
        ];
    }

    public function getCurrentUser(int $companyId): array
    {
        return $this->mercadoLivreService->mcpGetCurrentUser($this->resolveConnectedCompany($companyId));
    }

    public function searchItems(int $companyId, int $offset = 0, int $limit = 50): array
    {
        return $this->mercadoLivreService->mcpSearchItems($this->resolveConnectedCompany($companyId), $offset, $limit);
    }

    public function getItem(int $companyId, string $itemId): array
    {
        return $this->mercadoLivreService->mcpGetItem($this->resolveConnectedCompany($companyId), $itemId);
    }

    public function getItemDescription(int $companyId, string $itemId): array
    {
        return $this->mercadoLivreService->mcpGetItemDescription($this->resolveConnectedCompany($companyId), $itemId);
    }

    public function getCategory(int $companyId, string $categoryId): array
    {
        return $this->mercadoLivreService->mcpGetCategory($this->resolveConnectedCompany($companyId), $categoryId);
    }

    public function getOrder(int $companyId, string $orderId): array
    {
        return $this->mercadoLivreService->mcpGetOrder($this->resolveConnectedCompany($companyId), $orderId);
    }


    public function getOrderFinance(int $companyId, string $orderId): array
    {
        $company = $this->resolveAccessibleCompany($companyId);
        $order = $this->orderFinanceService->findCompanyOrder($company, $orderId);
        if ($order === null) {
            throw new \InvalidArgumentException('Order not found for this company');
        }

        return $this->orderFinanceService->orderFinance($company, $order);
    }

    public function searchOrders(int $companyId, int $offset = 0, int $limit = 50, ?string $status = null): array
    {
        return $this->mercadoLivreService->searchOrders(
            $this->resolveConnectedCompany($companyId),
            $offset,
            $limit,
            $status
        );
    }

    public function importOrders(int $companyId, int $limit = 20, ?string $status = null): array
    {
        return $this->mercadoLivreService->importRecentOrders(
            $this->resolveConnectedCompany($companyId),
            $limit,
            $status
        );
    }

    public function importProducts(int $companyId, int $showcaseId, int $limit = 50): array
    {
        return $this->mercadoLivreService->importProducts(
            $this->resolveConnectedCompany($companyId),
            $limit,
            $showcaseId
        );
    }

    public function getCategoryAttributes(int $companyId, string $categoryId): array
    {
        return $this->mercadoLivreService->mcpGetCategoryAttributes($this->resolveConnectedCompany($companyId), $categoryId);
    }

    public function createItem(int $companyId, array $item, bool $validateOnly = false, bool $pauseAfterCreate = true): array
    {
        return $this->mercadoLivreService->mcpCreateItem($this->resolveConnectedCompany($companyId), $item, $validateOnly, $pauseAfterCreate);
    }

    public function updateItem(int $companyId, string $itemId, array $fields): array
    {
        return $this->mercadoLivreService->mcpUpdateItem($this->resolveConnectedCompany($companyId), $itemId, $fields);
    }

    public function updateItemDescription(int $companyId, string $itemId, string $plainText): array
    {
        return $this->mercadoLivreService->mcpUpdateItemDescription($this->resolveConnectedCompany($companyId), $itemId, $plainText);
    }

    public function updateItemStatus(int $companyId, string $itemId, string $status): array
    {
        return $this->mercadoLivreService->mcpUpdateItemStatus($this->resolveConnectedCompany($companyId), $itemId, $status);
    }

    public function syncItem(int $companyId, string $itemId): array
    {
        return $this->mercadoLivreService->mcpSyncItem($this->resolveConnectedCompany($companyId), $itemId);
    }

    public function getItemClips(int $companyId, string $itemId): array
    {
        return $this->mercadoLivreService->mcpGetItemClips($this->resolveConnectedCompany($companyId), $itemId);
    }

    public function uploadItemClip(int $companyId, string $itemId, string $filename, string $content, ?string $siteId = null): array
    {
        return $this->mercadoLivreService->mcpUploadItemClip($this->resolveConnectedCompany($companyId), $itemId, $filename, $content, $siteId);
    }

    public function getPricingAutomation(int $companyId, string $itemId): array
    {
        return $this->mercadoLivreService->mcpGetPricingAutomation($this->resolveConnectedCompany($companyId), $itemId);
    }

    public function setPricingAutomation(int $companyId, string $itemId, float $minPrice, ?float $maxPrice = null, ?string $ruleId = null): array
    {
        return $this->mercadoLivreService->mcpSetPricingAutomation($this->resolveConnectedCompany($companyId), $itemId, $minPrice, $maxPrice, $ruleId);
    }

    public function removePricingAutomation(int $companyId, string $itemId): array
    {
        return $this->mercadoLivreService->mcpRemovePricingAutomation($this->resolveConnectedCompany($companyId), $itemId);
    }

    public function getPriceToWin(int $companyId, string $itemId, bool $withOffers = false): array
    {
        return $this->competitionService->readItem($this->resolveConnectedCompany($companyId), $itemId, $withOffers);
    }

    public function listCompetition(int $companyId, ?string $status = losing, bool $refresh = false, int $limit = 100): array
    {
        $company = $this->resolveConnectedCompany($companyId);
        $refreshed = $refresh ? $this->competitionService->syncCompany($company, 60, time() + 40) : null;
        $report = $this->competitionService->report($company, $status);
        $report[items] = array_slice($report[items], 0, max(1, min(500, $limit)));
        $report[shown] = count($report[items]);
        if ($refreshed !== null) {
            $report[refresh] = [read => $refreshed[read], failed => $refreshed[failed], stopped => $refreshed[stopped], pending => $refreshed[pending]];
        }

        return $report;
    }

    /** @param list<string> $itemIds */
    public function getCatalogEligibility(int $companyId, array $itemIds): array
    {
        return $this->catalogEligibilityApi->read($this->resolveConnectedCompany($companyId), $itemIds);
    }

    public function optInCatalogListing(int $companyId, string $itemId, string $catalogProductId, ?int $variationId = null): array
    {
        return $this->catalogEligibilityApi->optIn($this->resolveConnectedCompany($companyId), $itemId, $catalogProductId, $variationId);
    }

    public function listPromotions(int $companyId): array
    {
        $company = $this->resolveConnectedCompany($companyId);

        return $this->promotionsApi->listPromotions($company, $this->sellerId($company));
    }

    public function getPromotion(int $companyId, string $promotionId, string $promotionType, bool $includeItems = true, ?string $status = null, ?string $itemId = null, int $limit = 50, ?string $searchAfter = null): array
    {
        return $this->promotionsApi->getPromotion($this->resolveConnectedCompany($companyId), $promotionId, $promotionType, $includeItems, $status, $itemId, $limit, $searchAfter);
    }

    public function getItemPromotions(int $companyId, string $itemId): array
    {
        return $this->promotionsApi->getItemPromotions($this->resolveConnectedCompany($companyId), $itemId);
    }

    public function joinPromotion(int $companyId, string $itemId, array $input): array
    {
        return $this->promotionsApi->join($this->resolveConnectedCompany($companyId), $itemId, $input);
    }

    public function leavePromotion(int $companyId, string $itemId, string $promotionType, ?string $promotionId = null): array
    {
        return $this->promotionsApi->leave($this->resolveConnectedCompany($companyId), $itemId, $promotionType, $promotionId);
    }

    public function createSellerCampaign(int $companyId, string $name, string $startDate, string $finishDate): array
    {
        $company = $this->resolveConnectedCompany($companyId);

        return $this->promotionsApi->createCampaign($company, $this->sellerId($company), $name, $startDate, $finishDate);
    }

    public function listAdsAdvertisers(int $companyId): array
    {
        return $this->adsApi->listAdvertisers($this->resolveConnectedCompany($companyId));
    }

    public function listAdsCampaigns(int $companyId, ?string $advertiserId = null, ?string $status = null, ?string $dateFrom = null, ?string $dateTo = null, ?array $metrics = null, int $limit = 50, int $offset = 0, bool $summary = false): array
    {
        return $this->adsApi->listCampaigns($this->resolveConnectedCompany($companyId), $advertiserId, $status, $dateFrom, $dateTo, $metrics, $limit, $offset, $summary);
    }

    public function getAdsCampaign(int $companyId, string $campaignId, ?string $advertiserId = null, ?string $dateFrom = null, ?string $dateTo = null, ?array $metrics = null): array
    {
        return $this->adsApi->getCampaign($this->resolveConnectedCompany($companyId), $campaignId, $advertiserId, $dateFrom, $dateTo, $metrics);
    }

    public function listAdsCampaignAds(int $companyId, string $campaignId, ?string $advertiserId = null, ?string $dateFrom = null, ?string $dateTo = null, ?array $metrics = null, ?string $status = null, int $limit = 50, int $offset = 0): array
    {
        return $this->adsApi->listCampaignAds($this->resolveConnectedCompany($companyId), $campaignId, $advertiserId, $dateFrom, $dateTo, $metrics, $status, $limit, $offset);
    }

    public function updateAdsCampaign(int $companyId, string $campaignId, ?string $status = null, ?float $budget = null, ?string $advertiserId = null): array
    {
        return $this->adsApi->updateCampaign(
            $this->resolveConnectedCompany($companyId),
            $campaignId,
            array_filter(['status' => $status, 'budget' => $budget], static fn (mixed $v): bool => $v !== null),
            $advertiserId
        );
    }

    public function getFullStock(int $companyId, ?string $itemId = null, ?string $inventoryId = null, bool $conditions = true): array
    {
        return $this->fullApi->getStock($this->resolveConnectedCompany($companyId), $itemId, $inventoryId, $conditions);
    }

    public function listFullOperations(int $companyId, string $inventoryId, ?string $dateFrom = null, ?string $dateTo = null, ?string $type = null, int $limit = 100, ?string $scroll = null): array
    {
        $company = $this->resolveConnectedCompany($companyId);

        return $this->fullApi->listOperations($company, $this->sellerId($company), $inventoryId, $dateFrom, $dateTo, $type, $limit, $scroll);
    }

    public function getFullOperation(int $companyId, string $operationId): array
    {
        return $this->fullApi->getOperation($this->resolveConnectedCompany($companyId), $operationId);
    }

    public function getFullReplenishment(int $companyId, ?string $userProductId = null, string $country = 'BR', ?string $shippingUrgency = null, ?string $productTags = null, int $limit = 20, int $offset = 0): array
    {
        $company = $this->resolveConnectedCompany($companyId);
        if ($userProductId !== null && $userProductId !== '') {
            return $this->fullApi->getReplenishment($company, $userProductId, $country);
        }

        return $this->fullApi->listReplenishment($company, $this->sellerId($company), $country, $shippingUrgency, $productTags, $limit, $offset);
    }

    public function getFullReport(int $companyId, string $country = 'BR', ?string $shippingUrgency = null, ?string $productTags = null, int $limit = 20, int $offset = 0): array
    {
        $company = $this->resolveConnectedCompany($companyId);

        return $this->fullApi->report($company, $this->sellerId($company), $country, $shippingUrgency, $productTags, $limit, $offset);
    }

    public function getFullStockAge(int $companyId, string $inventoryId, mixed $rates = null): array
    {
        $company = $this->resolveConnectedCompany($companyId);

        return $this->fullApi->stockAge($company, $this->sellerId($company), $inventoryId, $rates);
    }

    public function syncFullReplenishment(int $companyId, string $country = 'BR'): array
    {
        return $this->fullSyncApi->sync($this->resolveConnectedCompany($companyId), $country);
    }

    public function listQuestions(int $companyId, ?string $status = null, ?string $itemId = null, ?string $fromUserId = null, int $limit = 50, int $offset = 0, string $sort = 'DESC'): array
    {
        $company = $this->resolveConnectedCompany($companyId);

        return $this->messagingApi->listQuestions($company, $this->sellerId($company), $status, $itemId, $fromUserId, $limit, $offset, $sort);
    }

    public function getQuestion(int $companyId, string $questionId): array
    {
        return $this->messagingApi->getQuestion($this->resolveConnectedCompany($companyId), $questionId);
    }

    public function answerQuestion(int $companyId, string $questionId, string $text): array
    {
        return $this->messagingApi->answerQuestion($this->resolveConnectedCompany($companyId), $questionId, $text);
    }

    public function listQuestionBlocklist(int $companyId, int $limit = 50, int $offset = 0): array
    {
        $company = $this->resolveConnectedCompany($companyId);

        return $this->messagingApi->listBlockedBuyers($company, $this->sellerId($company), $limit, $offset);
    }

    public function blockQuestionBuyer(int $companyId, string $buyerId): array
    {
        $company = $this->resolveConnectedCompany($companyId);

        return $this->messagingApi->blockBuyer($company, $this->sellerId($company), $buyerId);
    }

    public function unblockQuestionBuyer(int $companyId, string $buyerId): array
    {
        $company = $this->resolveConnectedCompany($companyId);

        return $this->messagingApi->unblockBuyer($company, $this->sellerId($company), $buyerId);
    }

    public function listUnreadMessages(int $companyId): array
    {
        return $this->messagingApi->listUnreadMessages($this->resolveConnectedCompany($companyId));
    }

    public function getPackMessages(int $companyId, string $packId, int $limit = 50, int $offset = 0): array
    {
        $company = $this->resolveConnectedCompany($companyId);

        return $this->messagingApi->getPackMessages($company, $this->sellerId($company), $packId, $limit, $offset);
    }

    public function sendPackMessage(int $companyId, string $packId, string $text): array
    {
        $company = $this->resolveConnectedCompany($companyId);

        return $this->messagingApi->sendPackMessage($company, $this->sellerId($company), $packId, $text);
    }

    public function listClaims(int $companyId, ?string $status = null, ?string $type = null, ?string $stage = null, ?string $orderId = null, ?string $packId = null, int $limit = 30, int $offset = 0): array
    {
        $company = $this->resolveConnectedCompany($companyId);

        return $this->claimsApi->listClaims($company, $this->sellerId($company), $status, $type, $stage, $orderId, $packId, $limit, $offset);
    }

    public function getClaim(int $companyId, string $claimId): array
    {
        $company = $this->resolveConnectedCompany($companyId);

        return $this->claimsApi->getClaim($company, $this->sellerId($company), $claimId);
    }

    public function getClaimMessages(int $companyId, string $claimId): array
    {
        $company = $this->resolveConnectedCompany($companyId);

        return $this->claimsApi->getClaimMessages($company, $this->sellerId($company), $claimId);
    }

    public function getClaimEvidences(int $companyId, string $claimId): array
    {
        $company = $this->resolveConnectedCompany($companyId);

        return $this->claimsApi->getClaimEvidences($company, $this->sellerId($company), $claimId);
    }

    public function getClaimHistory(int $companyId, string $claimId): array
    {
        $company = $this->resolveConnectedCompany($companyId);

        return $this->claimsApi->getClaimHistory($company, $this->sellerId($company), $claimId);
    }

    public function getClaimResolutions(int $companyId, string $claimId): array
    {
        $company = $this->resolveConnectedCompany($companyId);

        return $this->claimsApi->getClaimResolutions($company, $this->sellerId($company), $claimId);
    }

    public function getClaimReturn(int $companyId, string $claimId): array
    {
        $company = $this->resolveConnectedCompany($companyId);

        return $this->claimsApi->getClaimReturn($company, $this->sellerId($company), $claimId);
    }

    public function listReturnReasons(int $companyId, string $claimId): array
    {
        $company = $this->resolveConnectedCompany($companyId);

        return $this->claimsApi->listReturnReasons($company, $this->sellerId($company), $claimId);
    }

    public function sendClaimMessage(int $companyId, string $claimId, string $receiverRole, string $text): array
    {
        $company = $this->resolveConnectedCompany($companyId);

        return $this->claimsApi->sendClaimMessage($company, $this->sellerId($company), $claimId, $receiverRole, $text);
    }

    public function openClaimDispute(int $companyId, string $claimId): array
    {
        $company = $this->resolveConnectedCompany($companyId);

        return $this->claimsApi->openDispute($company, $this->sellerId($company), $claimId);
    }

    public function refundClaim(int $companyId, string $claimId, bool $confirm): array
    {
        $company = $this->resolveConnectedCompany($companyId);

        return $this->claimsApi->refund($company, $this->sellerId($company), $claimId, $confirm);
    }

    public function partialRefundClaim(int $companyId, string $claimId, float $percentage, bool $confirm): array
    {
        $company = $this->resolveConnectedCompany($companyId);

        return $this->claimsApi->partialRefund($company, $this->sellerId($company), $claimId, $percentage, $confirm);
    }

    public function allowClaimReturn(int $companyId, string $claimId): array
    {
        $company = $this->resolveConnectedCompany($companyId);

        return $this->claimsApi->allowReturn($company, $this->sellerId($company), $claimId);
    }

    public function addClaimShippingEvidence(int $companyId, string $claimId, array $evidence, bool $confirm): array
    {
        $company = $this->resolveConnectedCompany($companyId);

        return $this->claimsApi->addShippingEvidence($company, $this->sellerId($company), $claimId, $evidence, $confirm);
    }

    public function reviewClaimReturn(int $companyId, string $claimId, array $review, bool $confirm): array
    {
        $company = $this->resolveConnectedCompany($companyId);

        return $this->claimsApi->reviewReturn($company, $this->sellerId($company), $claimId, $review, $confirm);
    }

    public function getListingsBatch(int $companyId, array $itemIds, array $include = []): array
    {
        $company = $this->resolveConnectedCompany($companyId);

        return $this->listingsApi->getBatch($company, $this->sellerId($company), $itemIds, $include);
    }

    public function getListingVariations(int $companyId, string $itemId): array
    {
        $company = $this->resolveConnectedCompany($companyId);

        return $this->listingsApi->getVariations($company, $this->sellerId($company), $itemId);
    }

    public function getListingPictures(int $companyId, string $itemId): array
    {
        $company = $this->resolveConnectedCompany($companyId);

        return $this->listingsApi->getPictures($company, $this->sellerId($company), $itemId);
    }

    public function getListingAttributes(int $companyId, string $itemId): array
    {
        $company = $this->resolveConnectedCompany($companyId);

        return $this->listingsApi->getAttributes($company, $this->sellerId($company), $itemId);
    }

    public function getListingQuality(int $companyId, string $itemId): array
    {
        $company = $this->resolveConnectedCompany($companyId);

        return $this->listingsApi->getQuality($company, $this->sellerId($company), $itemId);
    }

    public function getListingModeration(int $companyId, string $itemId): array
    {
        $company = $this->resolveConnectedCompany($companyId);

        return $this->listingsApi->getModeration($company, $this->sellerId($company), $itemId);
    }

    public function getListingTypes(int $companyId, string $itemId): array
    {
        $company = $this->resolveConnectedCompany($companyId);

        return $this->listingsApi->getListingTypes($company, $this->sellerId($company), $itemId);
    }

    public function getListingInfractions(int $companyId, ?string $itemId = null, ?string $since = null, ?string $until = null, int $limit = 20, int $offset = 0): array
    {
        $company = $this->resolveConnectedCompany($companyId);

        return $this->listingsApi->getInfractions($company, $this->sellerId($company), $itemId, $since, $until, $limit, $offset);
    }

    public function getListingVisits(int $companyId, string $itemId, int $last = 30, ?string $ending = null): array
    {
        $company = $this->resolveConnectedCompany($companyId);

        return $this->listingsApi->getVisits($company, $this->sellerId($company), $itemId, $last, $ending);
    }

    public function addListingPicture(int $companyId, string $itemId, ?string $source = null, ?string $pictureId = null): array
    {
        $company = $this->resolveConnectedCompany($companyId);

        return $this->listingsApi->addPicture($company, $this->sellerId($company), $itemId, $source, $pictureId);
    }

    public function removeListingPicture(int $companyId, string $itemId, string $pictureId): array
    {
        $company = $this->resolveConnectedCompany($companyId);

        return $this->listingsApi->removePicture($company, $this->sellerId($company), $itemId, $pictureId);
    }

    public function reorderListingPictures(int $companyId, string $itemId, array $pictureIds): array
    {
        $company = $this->resolveConnectedCompany($companyId);

        return $this->listingsApi->reorderPictures($company, $this->sellerId($company), $itemId, $pictureIds);
    }

    public function addListingVariation(int $companyId, string $itemId, array $variation): array
    {
        $company = $this->resolveConnectedCompany($companyId);

        return $this->listingsApi->addVariation($company, $this->sellerId($company), $itemId, $variation);
    }

    public function updateListingVariation(int $companyId, string $itemId, string $variationId, array $changes, bool $confirm = false): array
    {
        $company = $this->resolveConnectedCompany($companyId);

        return $this->listingsApi->updateVariation($company, $this->sellerId($company), $itemId, $variationId, $changes, $confirm);
    }

    public function removeListingVariation(int $companyId, string $itemId, string $variationId, bool $confirm = false): array
    {
        $company = $this->resolveConnectedCompany($companyId);

        return $this->listingsApi->removeVariation($company, $this->sellerId($company), $itemId, $variationId, $confirm);
    }

    public function setListingAttributes(int $companyId, string $itemId, array $attributes, bool $confirm = false): array
    {
        $company = $this->resolveConnectedCompany($companyId);

        return $this->listingsApi->setAttributes($company, $this->sellerId($company), $itemId, $attributes, $confirm);
    }

    public function changeListingType(int $companyId, string $itemId, string $listingTypeId, bool $confirm = false): array
    {
        $company = $this->resolveConnectedCompany($companyId);

        return $this->listingsApi->changeListingType($company, $this->sellerId($company), $itemId, $listingTypeId, $confirm);
    }

    public function getNotificationTopics(int $companyId, int $days = 7): array
    {
        $company = $this->resolveConnectedCompany($companyId);

        return $this->notificationsApi->getTopics($this->sellerId($company), $days);
    }

    public function listNotifications(int $companyId, ?string $topic = null, ?string $status = null, bool $attentionOnly = false, ?string $since = null, int $limit = 30, int $offset = 0): array
    {
        $company = $this->resolveConnectedCompany($companyId);

        return $this->notificationsApi->listEvents($this->sellerId($company), $topic, $status, $attentionOnly, $since, $limit, $offset);
    }

    public function getNotification(int $companyId, string $eventId): array
    {
        $company = $this->resolveConnectedCompany($companyId);

        return $this->notificationsApi->getEvent($this->sellerId($company), $eventId);
    }

    public function retryNotification(int $companyId, string $eventId): array
    {
        $company = $this->resolveConnectedCompany($companyId);

        return $this->notificationsApi->retryEvent($this->sellerId($company), $eventId);
    }

    public function getMissedFeeds(int $companyId, ?string $topic = null, int $limit = 50, int $offset = 0): array
    {
        $company = $this->resolveConnectedCompany($companyId);

        return $this->notificationsApi->getMissedFeeds($company, $this->sellerId($company), $this->mercadoLivreService->getApplicationId($company), $topic, $limit, $offset);
    }

    public function reprocessMissedFeeds(int $companyId, ?string $topic = null): array
    {
        $company = $this->resolveConnectedCompany($companyId);

        return $this->notificationsApi->reprocessMissedFeeds($company, $this->sellerId($company), $this->mercadoLivreService->getApplicationId($company), $topic);
    }

    private function sellerId(People $company): string
    {
        return (string) ($this->mercadoLivreService->getStoredIntegrationState($company)['user_id'] ?? '');
    }

    private function resolveConnectedCompany(int $companyId): People
    {
        $company = $this->resolveAccessibleCompany($companyId);
        $state = $this->mercadoLivreService->getStoredIntegrationState($company);
        if (empty($state['connected'])) {
            throw new \InvalidArgumentException('Mercado Livre is not connected for this company');
        }
        return $company;
    }

    public function getOrderPayments(int $companyId, string $orderId): array
    {
        $company = $this->resolveConnectedCompany($companyId);

        return $this->salesApi->getOrderPayments($company, $this->sellerId($company), $orderId);
    }

    public function getOrderDiscounts(int $companyId, string $orderId): array
    {
        $company = $this->resolveConnectedCompany($companyId);

        return $this->salesApi->getOrderDiscounts($company, $this->sellerId($company), $orderId);
    }

    public function getOrderShipments(int $companyId, string $orderId): array
    {
        $company = $this->resolveConnectedCompany($companyId);

        return $this->salesApi->getOrderShipments($company, $this->sellerId($company), $orderId);
    }

    public function getOrderFeedback(int $companyId, string $orderId): array
    {
        $company = $this->resolveConnectedCompany($companyId);

        return $this->salesApi->getOrderFeedback($company, $this->sellerId($company), $orderId);
    }

    public function getPack(int $companyId, string $packId): array
    {
        $company = $this->resolveConnectedCompany($companyId);

        return $this->salesApi->getPack($company, $this->sellerId($company), $packId);
    }

    public function listPackNotes(int $companyId, string $packId): array
    {
        $company = $this->resolveConnectedCompany($companyId);

        return $this->salesApi->listPackNotes($company, $this->sellerId($company), $packId);
    }

    public function addPackNote(int $companyId, string $packId, string $note): array
    {
        $company = $this->resolveConnectedCompany($companyId);

        return $this->salesApi->addPackNote($company, $this->sellerId($company), $packId, $note);
    }

    public function getShipment(int $companyId, string $shipmentId): array
    {
        $company = $this->resolveConnectedCompany($companyId);

        return $this->salesApi->getShipment($company, $this->sellerId($company), $shipmentId);
    }

    public function getShipmentLabel(int $companyId, string $shipmentId, string $responseType = 'pdf'): array
    {
        $company = $this->resolveConnectedCompany($companyId);

        return $this->salesApi->getShipmentLabel($company, $this->sellerId($company), $shipmentId, $responseType);
    }

    public function sendOrderFeedback(int $companyId, string $orderId, bool $fulfilled, string $rating, ?string $message, ?string $reason, ?bool $restockItem, bool $confirm): array
    {
        $company = $this->resolveConnectedCompany($companyId);

        return $this->salesApi->sendOrderFeedback($company, $this->sellerId($company), $orderId, $fulfilled, $rating, $message, $reason, $restockItem, $confirm);
    }

    public function replyOrderFeedback(int $companyId, string $orderId, string $reply): array
    {
        $company = $this->resolveConnectedCompany($companyId);

        return $this->salesApi->replyOrderFeedback($company, $this->sellerId($company), $orderId, $reply);
    }

    public function listBillingPeriods(int $companyId, int $limit = 12, int $offset = 0): array
    {
        $company = $this->resolveConnectedCompany($companyId);

        return $this->salesApi->listBillingPeriods($company, $limit, $offset);
    }

    public function getBillingPayments(int $companyId, string $periodKey, int $limit = 50, int $offset = 0): array
    {
        $company = $this->resolveConnectedCompany($companyId);

        return $this->salesApi->getBillingPayments($company, $periodKey, $limit, $offset);
    }

    public function getBillingPaymentCharges(int $companyId, string $paymentId, int $limit = 100, int $offset = 0): array
    {
        $company = $this->resolveConnectedCompany($companyId);

        return $this->salesApi->getBillingPaymentCharges($company, $paymentId, $limit, $offset);
    }

    public function listPendingShipments(int $companyId, bool $refresh = false): array
    {
        $company = $this->resolveConnectedCompany($companyId);

        return ['success' => true] + $this->shippingService->summarize($this->shippingService->collectShipments($company, $refresh));
    }

    private function resolveAccessibleCompany(int $companyId): People
    {
        $company = $this->entityManager->getRepository(People::class)->find($companyId);
        if (!$company instanceof People) {
            throw new \InvalidArgumentException('Company not found');
        }

        foreach ($this->peopleRoleService->getAccessibleCompaniesForPeople() as $accessibleCompany) {
            if ($accessibleCompany instanceof People && (int) $accessibleCompany->getId() === $companyId) {
                return $company;
            }
        }

        throw new \InvalidArgumentException('Company is not accessible to the current user');
    }
}
