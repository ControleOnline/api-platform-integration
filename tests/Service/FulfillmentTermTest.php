<?php

declare(strict_types=1);

namespace ControleOnline\Integration\Tests\Service;

use ControleOnline\Service\Fulfillment\FulfillmentTerm as T;
use PHPUnit\Framework\TestCase;

/** Courier pickup term of a Full shipment (api-platform-integration#145): courier, blocking reasons and variables. */
final class FulfillmentTermTest extends TestCase
{
    public function testCourierIsOnlyNameCpfAndPlateAndAllOptional(): void
    {
        $r = T::normalizeCourier(['name' => '  João   da Silva ', 'cpf' => '529.982.247-25', 'plate' => 'abc-1d23', 'rg' => '123', 'phone' => '11999']);
        self::assertTrue($r['ok']);
        self::assertSame(['name' => 'João da Silva', 'cpf' => '52998224725', 'plate' => 'ABC1D23'], $r['courier']);
        self::assertSame(['name' => null, 'cpf' => null, 'plate' => null], T::normalizeCourier(null)['courier']);
        self::assertSame('invalid_courier', T::normalizeCourier(['cpf' => '111.111.111-11'])['error']);
        self::assertSame('invalid_courier', T::normalizeCourier(['cpf' => '529.982.247-24'])['error']);
        self::assertSame('invalid_courier', T::normalizeCourier(['plate' => 'AB12345'])['error']);
        self::assertTrue(T::normalizeCourier(['plate' => 'ABC1234'])['ok']);
        self::assertSame('529.982.247-25', T::formatCpf('52998224725'));
    }

    public function testNeedsTheTransferInvoiceAndProducts(): void
    {
        self::assertStringContainsString('NF-e', (string) T::missing(['items' => [['product_id' => 1]]]));
        self::assertNull(T::missing(['invoice' => ['number' => '123'], 'items' => [['product_id' => 1]]]));
        self::assertNotNull(T::missing(['invoice' => ['number' => '123'], 'items' => []]));
    }

    public function testVariablesOfTheRealShipment(): void
    {
        $shipment = [
            'id' => 90001, 'external_code' => '85049851', 'marketplace_name' => 'Mercado Livre Full', 'units' => 8,
            'transport_label' => 'Coleta do marketplace',
            'logistics' => ['pickup_date' => '2026-12-29', 'origin' => 'Guarulhos', 'destination_center' => 'Centro logístico Perus', 'volumes' => 2],
            'invoice' => ['number' => '123', 'series' => '1'],
            'items' => [['product_id' => 7, 'title' => 'Morsa', 'sku' => 'MOR-1', 'quantity' => 8]],
        ];
        $v = T::variables($shipment, [7 => 49.9], ['name' => null, 'cpf' => '52998224725', 'plate' => null], 'Empório', '26/12/2026 20:00', 2);
        self::assertSame('29/12/2026', $v['shipment']['pickup_date']);
        self::assertSame('Centro logístico Perus', $v['shipment']['destination_center']);
        self::assertSame(399.2, $v['shipment']['declared_value']);
        self::assertSame('R$ 399,20', $v['shipment']['declared_value_formatted']);
        self::assertSame('R$ 399,20', $v['shipment']['items'][0]['total_formatted']);
        self::assertSame('529.982.247-25', $v['courier']['cpf']);
        self::assertSame(2, $v['version']);
    }

    public function testDefaultModelHasNoWitnessesAndTheCourierFields(): void
    {
        $html = T::defaultTemplate();
        self::assertStringNotContainsStringIgnoringCase('testemunha', $html);
        self::assertStringNotContainsString('RG', $html);
        foreach (['c.name', 'c.cpf', 'c.plate', 's.declared_value_formatted', 's.invoice_number', 's.destination_center', 'Entregador', 'Remetente'] as $needle) {
            self::assertStringContainsString($needle, $html);
        }
    }
}
