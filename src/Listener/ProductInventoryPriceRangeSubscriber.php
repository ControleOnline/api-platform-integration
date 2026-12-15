<?php

namespace ControleOnline\Listener;

use ControleOnline\Entity\People;
use ControleOnline\Event\ProductInventoryPriceRangeChangedEvent;
use ControleOnline\Service\MercadoLivre\MercadoLivrePricingAutomationService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * When the ERP stores a new price range on stocks with auto price on (api-platform-products#27), send it to the
 * Mercado Livre pricing automation right away (api-platform-integration#167). Bounded per call; the routine
 * mercadolivre_full_replenishment_sync reconciles the rest.
 */
class ProductInventoryPriceRangeSubscriber implements EventSubscriberInterface
{
    private const MAX_PER_EVENT = 30;

    public function __construct(
        private readonly MercadoLivrePricingAutomationService $pricing,
        private readonly EntityManagerInterface $entityManager,
    ) {}

    public static function getSubscribedEvents(): array
    {
        return [ProductInventoryPriceRangeChangedEvent::class => 'onPriceRangeChanged'];
    }

    public function onPriceRangeChanged(ProductInventoryPriceRangeChangedEvent $event): void
    {
        try {
            $company = $this->entityManager->getRepository(People::class)->find($event->companyId);
            if ($company instanceof People) {
                $this->pricing->syncCompany($company, $event->productInventoryIds, self::MAX_PER_EVENT);
            }
        } catch (\Throwable) {
            // Never break the recalculation; the routine retries and the result is kept in the extra data.
        }
    }
}
