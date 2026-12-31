<?php

declare(strict_types=1);

namespace ControleOnline\Integration\Tests\Service\Marketplace;

use ControleOnline\Entity\Invoice;
use ControleOnline\Entity\Order;
use ControleOnline\Entity\OrderInvoice;
use ControleOnline\Entity\PaymentType;
use ControleOnline\Entity\People;
use ControleOnline\Entity\Status;
use ControleOnline\Entity\Wallet;
use ControleOnline\Service\DefaultFoodService;
use ControleOnline\Service\InvoiceService;
use ControleOnline\Service\Marketplace\IfoodFinancialOperationsService;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use PHPUnit\Framework\TestCase;

/** Each event of an order may ask for its fees again: only the first one creates them. */
final class IfoodOrderFeeOnceTest extends TestCase
{
    public function testFirstEventCreatesTheFee(): void
    {
        self::assertInstanceOf(Invoice::class, $this->fee([], 'open', true));
    }

    public function testFeeAlreadySavedIsReused(): void
    {
        $saved = $this->invoice('delivery_fee', 'paid');
        self::assertSame($saved, $this->fee([$saved], 'open', false));
    }

    public function testDoubleEncodedMetadataIsRecognized(): void
    {
        $saved = $this->invoice('delivery_fee', 'paid', true);
        self::assertSame($saved, $this->fee([$saved], 'open', false));
    }

    public function testAnotherPurposeOrACanceledFeeDoesNotCount(): void
    {
        $others = [$this->invoice('marketplace_fee', 'paid'), $this->invoice('delivery_fee', 'canceled')];
        self::assertNotContains($this->fee($others, 'open', true), $others);
    }

    public function testCanceledOrderGetsNoNewFee(): void
    {
        self::assertNull($this->fee([], 'canceled', false));
    }

    private function fee(array $saved, string $orderStatus, bool $creates): ?Invoice
    {
        $order = new Order();
        (new \ReflectionProperty(Order::class, 'id'))->setValue($order, 10);
        $order->setStatus($this->statusOf($orderStatus));
        $order->setProvider(new People());
        $links = array_map(function (Invoice $invoice): OrderInvoice {
            $link = $this->createStub(OrderInvoice::class);
            $link->method('getInvoice')->willReturn($invoice);

            return $link;
        }, $saved);
        $repository = $this->createStub(EntityRepository::class);
        $repository->method('findBy')->willReturn($links);
        $manager = $this->createStub(EntityManagerInterface::class);
        $manager->method('getRepository')->willReturn($repository);
        $invoices = $this->createMock(InvoiceService::class);
        $invoices->method('isCanceledStatus')->willReturnCallback(static fn (mixed $status): bool => $status instanceof Status && $status->getRealStatus() === 'canceled');
        $invoices->expects($creates ? self::once() : self::never())->method('createInvoice')->willReturn(new Invoice());
        $service = (new \ReflectionClass(IfoodFinancialOperationsService::class))->newInstanceWithoutConstructor();
        foreach (['entityManager' => $manager, 'invoiceService' => $invoices] as $name => $value) {
            (new \ReflectionProperty(DefaultFoodService::class, $name))->setValue($service, $value);
        }
        (new \ReflectionProperty(DefaultFoodService::class, 'foodPeople'))->setValue(null, new People());

        return $service->createIfoodPayableInvoice($order, new PaymentType(), 3.99, $this->statusOf('paid'), new Wallet(), new Wallet(), 'delivery_fee');
    }

    private function invoice(string $purpose, string $status, bool $double = false): Invoice
    {
        $data = ['iFood' => ['invoice_purpose' => $purpose, 'marketplace' => 'iFood']];
        $invoice = (new Invoice())->setStatus($this->statusOf($status));
        $invoice->setOtherInformations($double ? json_encode($data) : $data);

        return $invoice;
    }

    private function statusOf(string $real): Status
    {
        $status = $this->createStub(Status::class);
        $status->method('getRealStatus')->willReturn($real);
        $status->method('getStatus')->willReturn($real);

        return $status;
    }
}
