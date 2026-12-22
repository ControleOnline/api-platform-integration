<?php

namespace ControleOnline\Service\MercadoLivre;

use ControleOnline\Service\MercadoLivre\MercadoLivreFinanceBreakdown as B;
use ControleOnline\Service\MercadoLivre\MercadoLivreOrderCosts as C;

/**
 * The single, documented profit formula of a Mercado Livre order and of each of its items
 * (ControleOnline/api-platform-integration#407). Pure: it reads the invoices already linked to the order.
 *
 *   net_marketplace = sale + credit - refund - (sale_fee + mp_fee + financing + shipping + tax + discount + full + ads + advance + other)
 *                     (what Mercado Pago reports as received, reconciles with the payment net)
 *   own_costs       = own_delivery + product_cost (CMV) + packaging
 *   profit          = net_marketplace - own_costs
 *
 * "received_net" is the same net counting only the entries already paid (money released): the Mercado Pago net is
 * NOT the profit. Profit is "realized" when every entry is paid and no cost is an estimate; otherwise "estimated"
 * and the reasons are listed. Item profit: product_cost and packaging belong to the item; every order-level amount
 * (net_marketplace, own_delivery) is split by the item share of the gross sale, the last item takes the cents
 * left, so the items always add up to the order. Charges without order link (Full storage, ads, advance of money
 * of the monthly invoice) are never split silently: they are listed in "not_allocated".
 */
final class MercadoLivreOrderProfit
{
    public const NOT_ALLOCATED = 'Armazenagem/coleta Full, publicidade e antecipação são lançadas na fatura mensal sem vínculo com pedido e não entram no lucro do pedido (sem rateio automático).';

    private const MARKETPLACE_COSTS = [
        B::CATEGORY_SALE_FEE, B::CATEGORY_MP_FEE, B::CATEGORY_FINANCING, B::CATEGORY_SHIPPING, B::CATEGORY_TAX,
        B::CATEGORY_DISCOUNT, B::CATEGORY_FULL, B::CATEGORY_ADS, B::CATEGORY_ADVANCE, B::CATEGORY_OTHER,
    ];

    /**
     * @param list<array{id?: int, category: string, amount: float, paid: bool, cash?: bool, meta?: array, description?: string, due_date?: ?string}> $invoices
     * @param list<array{order_product_id: int, product_id: int, name: string, quantity: float, unit_price: float}> $items
     * @param float|null $reportedNet net reported by Mercado Pago for the order payments (reconciliation), when known
     * @return array<string, mixed>
     */
    public static function compute(array $invoices, array $items, ?float $reportedNet = null): array
    {
        $cents = static fn (float $value): int => (int) round($value * 100);
        $sum = static function (array $rows) use ($cents): int {
            return array_sum(array_map(static fn (array $row): int => $cents((float) $row['amount']), $rows));
        };
        $byCategory = static fn (string ...$categories): array => array_values(array_filter($invoices, static fn (array $row): bool => in_array($row['category'], $categories, true)));

        $sale = $sum($byCategory(B::CATEGORY_SALE));
        $credit = $sum($byCategory(B::CATEGORY_CREDIT));
        $refund = $sum($byCategory(B::CATEGORY_REFUND));
        $marketplace = $sum($byCategory(...self::MARKETPLACE_COSTS));
        $net = $sale + $credit - $refund - $marketplace;
        $delivery = $sum($byCategory(C::CATEGORY_OWN_DELIVERY));
        $cmv = $sum($byCategory(C::CATEGORY_PRODUCT_COST));
        $packaging = $sum($byCategory(C::CATEGORY_PACKAGING));
        $profit = $net - $delivery - $cmv - $packaging;

        $paid = array_values(array_filter($invoices, static fn (array $row): bool => !empty($row['paid'])));
        $paidSum = static fn (string ...$categories): int => array_sum(array_map(static fn (array $row): int => $cents((float) $row['amount']),
            array_filter($paid, static fn (array $row): bool => in_array($row['category'], $categories, true))));
        $receivedNet = $paidSum(B::CATEGORY_SALE) + $paidSum(B::CATEGORY_CREDIT) - $paidSum(B::CATEGORY_REFUND) - $paidSum(...self::MARKETPLACE_COSTS);

        $estimated = [];
        foreach ($invoices as $row) {
            $meta = is_array($row['meta'] ?? null) ? $row['meta'] : [];
            if (in_array($row['category'], [C::CATEGORY_OWN_DELIVERY, C::CATEGORY_PRODUCT_COST, C::CATEGORY_PACKAGING], true) && !empty($meta['cost_estimated'])) {
                $estimated[] = $row['category'] . (isset($meta['order_product_id']) ? ':' . $meta['order_product_id'] : '');
            }
        }
        $unpaidMarketplace = count(array_filter($invoices, static fn (array $row): bool => empty($row['paid']) && !in_array($row['category'], [C::CATEGORY_OWN_DELIVERY], true)));
        $realized = $estimated === [] && $unpaidMarketplace === 0;

        $totalWeight = array_sum(array_map(static fn (array $item): int => $cents((float) $item['quantity'] * (float) $item['unit_price']), $items));
        $rows = [];
        $remaining = ['net' => $net, 'delivery' => $delivery];
        $last = count($items) - 1;
        foreach (array_values($items) as $index => $item) {
            $weight = $cents((float) $item['quantity'] * (float) $item['unit_price']);
            $share = $index === $last ? null : ($totalWeight > 0 ? $weight / $totalWeight : 1 / max(1, count($items)));
            $itemNet = $share === null ? $remaining['net'] : (int) round($net * $share);
            $itemDelivery = $share === null ? $remaining['delivery'] : (int) round($delivery * $share);
            $remaining['net'] -= $itemNet;
            $remaining['delivery'] -= $itemDelivery;
            $itemCmv = $sum(array_values(array_filter($invoices, static fn (array $row): bool => $row['category'] === C::CATEGORY_PRODUCT_COST && (int) ($row['meta']['order_product_id'] ?? 0) === (int) $item['order_product_id'])));
            $itemPackaging = $sum(array_values(array_filter($invoices, static fn (array $row): bool => $row['category'] === C::CATEGORY_PACKAGING && (int) ($row['meta']['order_product_id'] ?? 0) === (int) $item['order_product_id'])));
            $rows[] = [
                'order_product_id' => (int) $item['order_product_id'],
                'product_id' => (int) $item['product_id'],
                'product' => $item['name'],
                'quantity' => (float) $item['quantity'],
                'unit_price' => round((float) $item['unit_price'], 2),
                'gross' => $weight / 100.0,
                'net_marketplace' => $itemNet / 100.0,
                'own_delivery' => $itemDelivery / 100.0,
                'product_cost' => $itemCmv / 100.0,
                'packaging' => $itemPackaging / 100.0,
                'profit' => ($itemNet - $itemDelivery - $itemCmv - $itemPackaging) / 100.0,
                'unit_profit' => (float) $item['quantity'] > 0 ? round(($itemNet - $itemDelivery - $itemCmv - $itemPackaging) / 100.0 / (float) $item['quantity'], 4) : null,
            ];
        }
        $itemsProfit = array_sum(array_map(static fn (array $row): int => $cents($row['profit']), $rows));

        return [
            'formula' => 'lucro = (venda + bonificação - estorno - tarifas Mercado Livre/Pago) - (entrega própria + custo da mercadoria + embalagem)',
            'order' => [
                'sale' => $sale / 100.0,
                'credit' => $credit / 100.0,
                'refund' => $refund / 100.0,
                'marketplace_costs' => $marketplace / 100.0,
                'net_marketplace' => $net / 100.0,
                'received_net' => $receivedNet / 100.0,
                'own_delivery' => $delivery / 100.0,
                'product_cost' => $cmv / 100.0,
                'packaging' => $packaging / 100.0,
                'own_costs' => ($delivery + $cmv + $packaging) / 100.0,
                'profit' => $profit / 100.0,
                'profit_kind' => $realized ? 'realized' : 'estimated',
                'estimated_components' => array_values(array_unique($estimated)),
                'pending_entries' => $unpaidMarketplace,
            ],
            'items' => $rows,
            'checks' => [
                'items_profit_equals_order_profit' => $items === [] ? null : $itemsProfit === $profit,
                'reported_net' => $reportedNet,
                'net_difference' => $reportedNet === null ? null : round($net / 100.0 - $reportedNet, 2),
            ],
            'not_allocated' => self::NOT_ALLOCATED,
        ];
    }
}
