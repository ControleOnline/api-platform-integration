<?php

namespace ControleOnline\Service\MercadoLivre;

/**
 * Own costs of a Mercado Livre sale that the marketplace never reports (ControleOnline/api-platform-integration#407):
 * the courier of an own (Flex) delivery, the cost of the goods sold (CMV/COGS) and the packaging of each item. Pure
 * rules (no I/O); MercadoLivreOrderFinanceService turns the entries into invoices linked to the order, with the same
 * entry shape as MercadoLivreFinanceBreakdown plus "cash" (false = competence cost: counts for the profit, moves no money).
 *
 * Accounting rule (no double counting): the purchase of the stock is paid and booked by the purchase flow, so the
 * CMV and packaging entries are COMPETENCE entries: linked to the order, cash = false, no wallet, meta.cash_effect =
 * false. Cash-flow views must ignore cash_effect = false; the profit uses them. The courier is a real payable (cash).
 *
 * Rules: a cancelled order books no own cost. A fully refunded sale books no CMV/packaging (the goods are assumed
 * back in stock) but keeps the courier, which was spent. Monthly charges that cannot be tied to an order (Full
 * storage, ads, advance of money) are NOT allocated to orders: see MercadoLivreOrderProfit.
 */
final class MercadoLivreOrderCosts
{
    public const CATEGORY_OWN_DELIVERY = 'own_delivery';
    public const CATEGORY_PRODUCT_COST = 'product_cost';
    public const CATEGORY_PACKAGING = 'packaging';

    /**
     * @param list<array{order_product_id: int, product_id: int, name: string, quantity: float, unit_price: float, unit_cost: ?float, cost_source: ?string, cost_estimated: bool, supplier_id: ?int, packaging_unit: float, packaging_source: ?string}> $items
     * @param array{date: string, cancelled?: bool, fully_refunded?: bool, order_remote_id?: string, own_delivery_cost?: ?float, own_delivery_source?: ?string} $context
     * @return list<array>
     */
    public static function forOrder(array $items, array $context): array
    {
        if (!empty($context['cancelled'])) {
            return [];
        }
        $date = (string) $context['date'];
        $remote = (string) ($context['order_remote_id'] ?? '');
        $entries = [];

        $delivery = self::money((float) ($context['own_delivery_cost'] ?? 0));
        if ($delivery > 0) {
            $entries[] = self::entry('own_delivery', self::CATEGORY_OWN_DELIVERY, 'courier', $delivery, $date, false, true,
                sprintf('Entrega própria (motoboy/Flex) - venda Mercado Livre #%s', $remote),
                ['value_origin' => $context['own_delivery_source'] ?? 'configured', 'courier_known' => false, 'cost_estimated' => true,
                    'rule' => 'Config mercado-livre-flex-cost (por região do CEP do comprador); a contraparte passa a ser o motoboy quando cadastrado.']);
        }

        if (!empty($context['fully_refunded'])) {
            return $entries;
        }
        foreach ($items as $item) {
            $quantity = (float) $item['quantity'];
            $id = (int) $item['order_product_id'];
            $unitCost = $item['unit_cost'];
            if ($unitCost !== null && $unitCost > 0 && $quantity > 0) {
                $entries[] = self::entry('cogs:' . $id, self::CATEGORY_PRODUCT_COST, ($item['supplier_id'] ?? null) ? 'supplier:' . $item['supplier_id'] : 'self',
                    self::money($unitCost * $quantity), $date, true, false,
                    sprintf('CMV %s x%s - venda Mercado Livre #%s', $item['name'], rtrim(rtrim(number_format($quantity, 3, '.', ''), '0'), '.'), $remote),
                    self::itemMeta($item) + ['unit_cost' => round($unitCost, 4), 'total_cost' => self::money($unitCost * $quantity), 'cost_source' => $item['cost_source'],
                        'cost_estimated' => (bool) $item['cost_estimated'], 'cash_effect' => false,
                        'rule' => 'Custo da mercadoria vendida (competência): a compra do estoque é lançada pelo fluxo de compras; aqui só entra no lucro.']);
            }
            if ((float) $item['packaging_unit'] > 0 && $quantity > 0) {
                $entries[] = self::entry('packaging:' . $id, self::CATEGORY_PACKAGING, 'self', self::money((float) $item['packaging_unit'] * $quantity), $date, true, false,
                    sprintf('Embalagem %s - venda Mercado Livre #%s', $item['name'], $remote),
                    self::itemMeta($item) + ['unit_cost' => round((float) $item['packaging_unit'], 4), 'cost_source' => $item['packaging_source'], 'cost_estimated' => false,
                        'cash_effect' => false, 'rule' => 'Embalagem do produto ou padrão da empresa (competência), sem movimentar caixa.']);
            }
        }

        return $entries;
    }

    /** @return array<string, mixed> */
    private static function itemMeta(array $item): array
    {
        return ['order_product_id' => (int) $item['order_product_id'], 'product_id' => (int) $item['product_id'], 'product_name' => $item['name'],
            'quantity' => (float) $item['quantity'], 'supplier_id' => $item['supplier_id'] ?? null];
    }

    private static function entry(string $key, string $category, string $counterparty, float $amount, string $date, bool $paid, bool $cash, string $description, array $meta): array
    {
        return ['key' => $key, 'kind' => 'payable', 'category' => $category, 'counterparty' => $counterparty, 'amount' => self::money($amount), 'date' => $date,
            'paid' => $paid, 'cash' => $cash, 'description' => mb_substr($description, 0, 255), 'meta' => $meta];
    }

    private static function money(float $value): float
    {
        return round($value, 2);
    }
}
