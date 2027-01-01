<?php

namespace ControleOnline\Listener;

use ControleOnline\Entity\People;
use ControleOnline\Event\ProductInventoryPriceRangeChangedEvent;
use ControleOnline\Service\MercadoLivre\MercadoLivrePricingAutomationService;
use ControleOnline\Service\MercadoLivre\MercadoLivrePricingQueue;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Trigger of the single Mercado Livre price routine (api-platform-integration#664): when the ERP stores a new price
 * range on stocks with auto price on (api-platform-products#27: price, cost or pricing rule changed), only those
 * stocks go to the Firebase processing queue and the worker "mercadolivre_pricing_queue" applies them. Without
 * Firebase (or when the write fails) the same stocks are applied right away, bounded per call.
 */
class ProductInventoryPriceRangeSubscriber implements EventSubscriberInterface
{
    private const MAX_PER_EVENT = 30;
    public const REASON = 'erp_price_range_changed';

    public function __construct(
        private readonly MercadoLivrePricingAutomationService $pricing,
        private readonly EntityManagerInterface $entityManager,
        private readonly MercadoLivrePricingQueue $queue,
    ) {}

    public static function getSubscribedEvents(): array
    {
        return [ProductInventoryPriceRangeChangedEvent::class => 'onPriceRangeChanged'];
    }

    public function onPriceRangeChanged(ProductInventoryPriceRangeChangedEvent $event): void
    {
        try {
            if ($this->queue->enqueue((int) $event->companyId, array_values((array) $event->productInventoryIds), self::REASON)) {
                return;
            }
            $company = $this->entityManager->getRepository(People::class)->find($event->companyId);
            if ($company instanceof People) {
                $this->pricing->syncCompany($company, $event->productInventoryIds, self::MAX_PER_EVENT);
            }
        } catch (\Throwable) {
            // Never break the recalculation; the result of each stock is kept in the extra data.
        }
    }
}
