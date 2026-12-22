<?php

namespace ControleOnline\Service\MercadoLivre;

/**
 * Pure rules that turn a Mercado Livre sale (order + Mercado Pago payments) and the monthly billing details into
 * financial entries (ControleOnline/api-platform-integration#173). No I/O here: MercadoLivreOrderFinanceService
 * fetches the payloads and persists the entries as invoices.
 *
 * Entry shape: key (stable, used for idempotency), kind (receivable|payable), category (one of CATEGORY_*),
 * counterparty (buyer|mercadolivre|mercadopago), amount (> 0), date (Y-m-d), paid (bool), description, meta.
 */
final class MercadoLivreFinanceBreakdown
{
    public const CATEGORY_SALE = 'sale';
    public const CATEGORY_CREDIT = 'credit';
    public const CATEGORY_SALE_FEE = 'sale_fee';
    public const CATEGORY_MP_FEE = 'mp_fee';
    public const CATEGORY_FINANCING = 'financing';
    public const CATEGORY_SHIPPING = 'shipping';
    public const CATEGORY_TAX = 'tax';
    public const CATEGORY_DISCOUNT = 'discount';
    public const CATEGORY_REFUND = 'refund';
    public const CATEGORY_FULL = 'full';
    public const CATEGORY_ADS = 'ads';
    public const CATEGORY_ADVANCE = 'advance';
    public const CATEGORY_OTHER = 'other';

    /** Category names created in the tenant (context receive = revenue, payer = expense). */
    public const CATEGORIES = [
        self::CATEGORY_SALE => ['name' => 'Vendas Mercado Livre', 'context' => 'receive'],
        self::CATEGORY_CREDIT => ['name' => 'Bonificações Mercado Livre', 'context' => 'receive'],
        self::CATEGORY_SALE_FEE => ['name' => 'Tarifa de venda Mercado Livre', 'context' => 'payer'],
        self::CATEGORY_MP_FEE => ['name' => 'Tarifa Mercado Pago', 'context' => 'payer'],
        self::CATEGORY_FINANCING => ['name' => 'Taxa de parcelamento', 'context' => 'payer'],
        self::CATEGORY_SHIPPING => ['name' => 'Frete Mercado Envios', 'context' => 'payer'],
        self::CATEGORY_TAX => ['name' => 'Impostos retidos', 'context' => 'payer'],
        self::CATEGORY_DISCOUNT => ['name' => 'Descontos e cupons', 'context' => 'payer'],
        self::CATEGORY_REFUND => ['name' => 'Estornos e devoluções', 'context' => 'payer'],
        self::CATEGORY_FULL => ['name' => 'Armazenagem e coleta Full', 'context' => 'payer'],
        self::CATEGORY_ADS => ['name' => 'Publicidade Mercado Livre', 'context' => 'payer'],
        self::CATEGORY_ADVANCE => ['name' => 'Antecipação Mercado Pago', 'context' => 'payer'],
        self::CATEGORY_OTHER => ['name' => 'Outras tarifas Mercado Livre', 'context' => 'payer'],
        // Own costs of the sale (api-platform-integration#407), see MercadoLivreOrderCosts.
        MercadoLivreOrderCosts::CATEGORY_OWN_DELIVERY => ['name' => 'Entrega própria (motoboy/Flex)', 'context' => 'payer'],
        MercadoLivreOrderCosts::CATEGORY_PRODUCT_COST => ['name' => 'Custo da mercadoria vendida (CMV)', 'context' => 'payer'],
        MercadoLivreOrderCosts::CATEGORY_PACKAGING => ['name' => 'Embalagem', 'context' => 'payer'],
    ];

    public const PARENT_CATEGORY_NAME = 'Mercado Livre';

    /** Payment statuses that moved money (a refunded or charged back payment was approved first). */
    private const BOOKED_PAYMENT_STATUSES = ['approved', 'refunded', 'charged_back', 'in_mediation', 'partially_refunded'];

    /** Billing sub types charged on the monthly invoice that belong to Full (collect, storage, withdrawal, aging). */
    private const FULL_SUB_TYPES = ['CFCBE', 'CFCB', 'CFWA', 'CFRS', 'CFAG', 'CFIP', 'CFSP'];

    /**
     * Entries of one sale. $payments are Mercado Pago payments (/v1/payments/{id}); when one could not be read,
     * pass the order payment instead and the order fees/shipping are used (flag meta.source = order).
     *
     * @param array $order     GET /orders/{id}
     * @param list<array> $payments
     * @param array|null $shipmentCosts GET /shipments/{id}/costs, used only for the order fallback
     * @return array{entries: list<array>, reconciliation: list<array>}
     */
    public static function forSale(array $order, array $payments, ?array $shipmentCosts = null): array
    {
        $entries = [];
        $reconciliation = [];
        $orderId = (string) ($order['id'] ?? '');
        $sellerId = (string) ($order['seller']['id'] ?? '');

        foreach ($payments as $payment) {
            if (!is_array($payment)) {
                continue;
            }
            $status = strtolower((string) ($payment['status'] ?? ''));
            if (!in_array($status, self::BOOKED_PAYMENT_STATUSES, true)) {
                continue;
            }

            $fromMercadoPago = array_key_exists('charges_details', $payment) || array_key_exists('transaction_details', $payment);
            $result = $fromMercadoPago
                ? self::fromMercadoPagoPayment($orderId, $payment)
                : self::fromOrderPayment($order, $payment, $shipmentCosts, $sellerId);

            array_push($entries, ...$result['entries']);
            $reconciliation[] = $result['reconciliation'];
        }

        return ['entries' => $entries, 'reconciliation' => $reconciliation];
    }

    /** @return array{entries: list<array>, reconciliation: array} */
    private static function fromMercadoPagoPayment(string $orderId, array $payment): array
    {
        $paymentId = (string) ($payment['id'] ?? '');
        $details = is_array($payment['transaction_details'] ?? null) ? $payment['transaction_details'] : [];
        $gross = self::money((float) ($payment['transaction_amount'] ?? 0) + (float) ($payment['shipping_amount'] ?? 0));
        $refunded = self::money((float) ($payment['transaction_amount_refunded'] ?? 0));
        $released = strtolower((string) ($payment['money_release_status'] ?? '')) === 'released';
        $date = self::date($payment['money_release_date'] ?? null)
            ?? self::date($payment['date_approved'] ?? null)
            ?? self::date($payment['date_created'] ?? null)
            ?? date('Y-m-d');

        $entries = [];
        $entries[] = self::entry(
            $paymentId . ':sale',
            'receivable',
            self::CATEGORY_SALE,
            'buyer',
            $gross,
            $date,
            $released,
            sprintf('Venda Mercado Livre #%s (pagamento %s)', $orderId, $paymentId),
            ['payment_id' => $paymentId, 'source' => 'mercadopago', 'money_release_status' => $payment['money_release_status'] ?? null]
        );

        $chargesTotal = 0.0;
        $creditsTotal = 0.0;
        $chargesOriginal = 0.0;
        $chargesRefunded = 0.0;
        $byCategory = [];
        foreach ((array) ($payment['charges_details'] ?? []) as $charge) {
            if (!is_array($charge)) {
                continue;
            }
            $accounts = is_array($charge['accounts'] ?? null) ? $charge['accounts'] : [];
            $original = (float) ($charge['amounts']['original'] ?? 0);
            $chargeRefunded = (float) ($charge['amounts']['refunded'] ?? 0);
            $net = self::money($original - $chargeRefunded);
            $from = strtolower((string) ($accounts['from'] ?? ''));
            $to = strtolower((string) ($accounts['to'] ?? ''));

            if ($from === 'collector') {
                $chargesOriginal += $original;
                $chargesRefunded += $chargeRefunded;
                $chargesTotal += $net;
                $category = self::chargeCategory((string) ($charge['name'] ?? ''), (string) ($charge['type'] ?? ''));
                $byCategory[$category]['amount'] = ($byCategory[$category]['amount'] ?? 0) + $net;
                $byCategory[$category]['names'][] = (string) ($charge['name'] ?? '');
                $byCategory[$category]['counterparty'] = str_starts_with($to, 'mp') ? 'mercadopago' : 'mercadolivre';
            } elseif ($to === 'collector') {
                $creditsTotal += $net;
            }
        }

        foreach ($byCategory as $category => $row) {
            $amount = self::money($row['amount']);
            if ($amount <= 0) {
                continue;
            }
            $entries[] = self::entry(
                $paymentId . ':' . $category,
                'payable',
                $category,
                $row['counterparty'],
                $amount,
                $date,
                $released,
                sprintf('%s - venda Mercado Livre #%s', self::CATEGORIES[$category]['name'], $orderId),
                ['payment_id' => $paymentId, 'source' => 'mercadopago', 'charges' => array_values(array_unique($row['names']))]
            );
        }

        if (self::money($creditsTotal) > 0) {
            $entries[] = self::entry(
                $paymentId . ':credit',
                'receivable',
                self::CATEGORY_CREDIT,
                'mercadolivre',
                self::money($creditsTotal),
                $date,
                $released,
                sprintf('Bonificação Mercado Livre - venda #%s', $orderId),
                ['payment_id' => $paymentId, 'source' => 'mercadopago']
            );
        }

        if ($refunded > 0) {
            $entries[] = self::entry(
                $paymentId . ':refund',
                'payable',
                self::CATEGORY_REFUND,
                'buyer',
                $refunded,
                self::lastRefundDate($payment) ?? $date,
                true,
                sprintf('Estorno/devolução da venda Mercado Livre #%s', $orderId),
                ['payment_id' => $paymentId, 'source' => 'mercadopago', 'status' => $payment['status'] ?? null, 'status_detail' => $payment['status_detail'] ?? null]
            );
        }

        $computed = self::money($gross - $refunded - $chargesTotal + $creditsTotal);
        // net_received_amount is the net before refunds; refunds and the fees given back change it afterwards.
        $reported = isset($details['net_received_amount'])
            ? self::money((float) $details['net_received_amount'] - $refunded + $chargesRefunded)
            : null;

        return [
            'entries' => $entries,
            'reconciliation' => [
                'payment_id' => $paymentId,
                'source' => 'mercadopago',
                'gross' => $gross,
                'charges' => self::money($chargesTotal),
                'credits' => self::money($creditsTotal),
                'refunded' => $refunded,
                'computed_net' => $computed,
                'reported_net' => $reported,
                'difference' => $reported === null ? null : self::money($computed - $reported),
                'charges_original' => self::money($chargesOriginal),
            ],
        ];
    }

    /** Fallback when the Mercado Pago payment is not readable: order sale_fee per item and the seller shipping cost. */
    private static function fromOrderPayment(array $order, array $payment, ?array $shipmentCosts, string $sellerId): array
    {
        $orderId = (string) ($order['id'] ?? '');
        $paymentId = (string) ($payment['id'] ?? '');
        $gross = self::money((float) ($payment['transaction_amount'] ?? 0) + (float) ($payment['shipping_cost'] ?? 0));
        $refunded = self::money((float) ($payment['transaction_amount_refunded'] ?? 0));
        $date = self::date($payment['date_approved'] ?? null) ?? self::date($order['date_created'] ?? null) ?? date('Y-m-d');

        $saleFee = 0.0;
        foreach ((array) ($order['order_items'] ?? []) as $item) {
            $saleFee += (float) ($item['sale_fee'] ?? 0) * (float) ($item['quantity'] ?? 1);
        }
        $shipping = 0.0;
        foreach ((array) ($shipmentCosts['senders'] ?? []) as $sender) {
            if ($sellerId === '' || (string) ($sender['user_id'] ?? '') === $sellerId) {
                $shipping += (float) ($sender['cost'] ?? 0);
            }
        }
        $fullyRefunded = $refunded > 0 && $refunded >= $gross;

        $entries = [self::entry($paymentId . ':sale', 'receivable', self::CATEGORY_SALE, 'buyer', $gross, $date, false,
            sprintf('Venda Mercado Livre #%s (pagamento %s)', $orderId, $paymentId), ['payment_id' => $paymentId, 'source' => 'order'])];
        if (!$fullyRefunded && self::money($saleFee) > 0) {
            $entries[] = self::entry($paymentId . ':' . self::CATEGORY_SALE_FEE, 'payable', self::CATEGORY_SALE_FEE, 'mercadolivre', self::money($saleFee), $date, false,
                sprintf('%s - venda Mercado Livre #%s', self::CATEGORIES[self::CATEGORY_SALE_FEE]['name'], $orderId), ['payment_id' => $paymentId, 'source' => 'order']);
        }
        if (!$fullyRefunded && self::money($shipping) > 0) {
            $entries[] = self::entry($paymentId . ':' . self::CATEGORY_SHIPPING, 'payable', self::CATEGORY_SHIPPING, 'mercadolivre', self::money($shipping), $date, false,
                sprintf('%s - venda Mercado Livre #%s', self::CATEGORIES[self::CATEGORY_SHIPPING]['name'], $orderId), ['payment_id' => $paymentId, 'source' => 'order']);
        }
        if ($refunded > 0) {
            $entries[] = self::entry($paymentId . ':refund', 'payable', self::CATEGORY_REFUND, 'buyer', $refunded, $date, true,
                sprintf('Estorno/devolução da venda Mercado Livre #%s', $orderId), ['payment_id' => $paymentId, 'source' => 'order']);
        }

        $charges = $fullyRefunded ? 0.0 : self::money($saleFee + $shipping);

        return [
            'entries' => $entries,
            'reconciliation' => [
                'payment_id' => $paymentId,
                'source' => 'order',
                'gross' => $gross,
                'charges' => $charges,
                'credits' => 0.0,
                'refunded' => $refunded,
                'computed_net' => self::money($gross - $refunded - $charges),
                'reported_net' => null,
                'difference' => null,
            ],
        ];
    }

    /**
     * Monthly billing charges that are NOT taken from a sale payment (debited_from_operation = NO), plus every Full
     * charge (full/details) and the Mercado Pago charges (advance of money), grouped per category and month of the
     * charge. Bonuses that cancel one of those charges are subtracted.
     *
     * @param list<array> $mlDetails   /billing/integration/periods/key/{key}/group/ML/details results
     * @param list<array> $fullDetails /billing/integration/periods/key/{key}/group/ML/full/details results
     * @param list<array> $mpDetails   /billing/integration/periods/key/{key}/group/MP/details results
     * @return list<array> entries keyed billing:{periodKey}:{category}:{Y-m}
     */
    public static function forBillingPeriod(string $periodKey, array $mlDetails, array $fullDetails, array $mpDetails, bool $periodClosed): array
    {
        $groups = [];
        $add = static function (string $category, float $amount, ?string $date, string $subType, string $label) use (&$groups): void {
            $date ??= date('Y-m-d');
            $month = substr($date, 0, 7);
            $key = $category . ':' . $month;
            $groups[$key]['category'] = $category;
            $groups[$key]['month'] = $month;
            $groups[$key]['amount'] = ($groups[$key]['amount'] ?? 0) + $amount;
            $groups[$key]['date'] = max($groups[$key]['date'] ?? $date, $date);
            $groups[$key]['sub_types'][$subType] = $label;
            $groups[$key]['count'] = ($groups[$key]['count'] ?? 0) + 1;
        };

        $offBill = [];
        foreach ($mlDetails as $row) {
            $info = is_array($row['charge_info'] ?? null) ? $row['charge_info'] : [];
            $subType = (string) ($info['detail_sub_type'] ?? '');
            if (in_array($subType, self::FULL_SUB_TYPES, true)) {
                continue; // taken from full/details, which is complete for Full
            }
            if (strtoupper((string) ($info['detail_type'] ?? '')) === 'CHARGE' && strtoupper((string) ($info['debited_from_operation'] ?? '')) === 'NO') {
                $offBill[(string) ($info['detail_id'] ?? '')] = true;
                $add(self::billingCategory($subType, (string) ($row['marketplace_info']['marketplace'] ?? '')), (float) ($info['detail_amount'] ?? 0),
                    self::date($info['creation_date_time'] ?? null), $subType, (string) ($info['transaction_detail'] ?? ''));
            }
        }
        foreach ($mlDetails as $row) {
            $info = is_array($row['charge_info'] ?? null) ? $row['charge_info'] : [];
            $bonified = (string) ($info['charge_bonified_id'] ?? '');
            if (strtoupper((string) ($info['detail_type'] ?? '')) === 'BONUS' && $bonified !== '' && isset($offBill[$bonified])) {
                $subType = (string) ($info['detail_sub_type'] ?? '');
                $add(self::billingCategory('C' . substr($subType, 1), (string) ($row['marketplace_info']['marketplace'] ?? '')), -(float) ($info['detail_amount'] ?? 0),
                    self::date($info['creation_date_time'] ?? null), $subType, (string) ($info['transaction_detail'] ?? ''));
            }
        }
        foreach ($fullDetails as $row) {
            $info = is_array($row['charge_info'] ?? null) ? $row['charge_info'] : [];
            $sign = strtoupper((string) ($info['detail_type'] ?? 'CHARGE')) === 'BONUS' ? -1 : 1;
            $add(self::CATEGORY_FULL, $sign * (float) ($info['detail_amount'] ?? 0), self::date($info['creation_date_time'] ?? null),
                (string) ($info['detail_sub_type'] ?? ''), (string) ($info['transaction_detail'] ?? ''));
        }
        foreach ($mpDetails as $row) {
            $info = is_array($row['charge_info'] ?? null) ? $row['charge_info'] : [];
            $sign = strtoupper((string) ($info['detail_type'] ?? 'CHARGE')) === 'BONUS' ? -1 : 1;
            $subType = (string) ($info['detail_sub_type'] ?? '');
            $add($subType === 'CSHIA' ? self::CATEGORY_ADVANCE : self::CATEGORY_MP_FEE, $sign * (float) ($info['detail_amount'] ?? 0),
                self::date($info['creation_date_time'] ?? null), $subType, (string) ($info['transaction_detail'] ?? ''));
        }

        $entries = [];
        foreach ($groups as $group) {
            $amount = self::money($group['amount']);
            if ($amount <= 0) {
                continue;
            }
            $category = $group['category'];
            $entries[] = self::entry(
                sprintf('billing:%s:%s:%s', $periodKey, $category, $group['month']),
                'payable',
                $category,
                $category === self::CATEGORY_ADVANCE || $category === self::CATEGORY_MP_FEE ? 'mercadopago' : 'mercadolivre',
                $amount,
                $group['date'],
                $periodClosed,
                sprintf('%s - fatura Mercado Livre %s (%s)', self::CATEGORIES[$category]['name'], $periodKey, $group['month']),
                ['billing_period' => $periodKey, 'month' => $group['month'], 'count' => $group['count'], 'sub_types' => $group['sub_types']]
            );
        }

        return $entries;
    }

    public static function chargeCategory(string $name, string $type): string
    {
        $name = strtolower($name);
        $type = strtolower($type);

        return match (true) {
            $type === 'shipping' || str_starts_with($name, 'shp_') => self::CATEGORY_SHIPPING,
            $type === 'tax' || str_contains($name, 'tax') => self::CATEGORY_TAX,
            str_contains($name, 'financing') => self::CATEGORY_FINANCING,
            str_contains($name, 'sale_fee') => self::CATEGORY_SALE_FEE,
            str_starts_with($name, 'mp_') => self::CATEGORY_MP_FEE,
            $type === 'coupon' || $type === 'discount' || str_contains($name, 'coupon') || str_contains($name, 'discount') => self::CATEGORY_DISCOUNT,
            default => self::CATEGORY_OTHER,
        };
    }

    public static function billingCategory(string $subType, string $marketplace): string
    {
        $subType = strtoupper($subType);

        return match (true) {
            $subType === 'PADS' || strtoupper($marketplace) === 'MCLICS' => self::CATEGORY_ADS,
            in_array($subType, self::FULL_SUB_TYPES, true) => self::CATEGORY_FULL,
            str_starts_with($subType, 'CVVFN'), str_starts_with($subType, 'CFON') => self::CATEGORY_FINANCING,
            $subType === 'CVVPRC' => self::CATEGORY_MP_FEE,
            $subType === 'CV' || str_starts_with($subType, 'CVV') => self::CATEGORY_SALE_FEE,
            strtoupper($marketplace) === 'SHIPPING' || str_starts_with($subType, 'CX') || str_starts_with($subType, 'CFF') => self::CATEGORY_SHIPPING,
            default => self::CATEGORY_OTHER,
        };
    }

    private static function entry(string $key, string $kind, string $category, string $counterparty, float $amount, string $date, bool $paid, string $description, array $meta): array
    {
        return [
            'key' => $key,
            'kind' => $kind,
            'category' => $category,
            'counterparty' => $counterparty,
            'amount' => self::money($amount),
            'date' => $date,
            'paid' => $paid,
            'description' => mb_substr($description, 0, 255),
            'meta' => $meta,
        ];
    }

    private static function lastRefundDate(array $payment): ?string
    {
        $dates = [];
        foreach ((array) ($payment['refunds'] ?? []) as $refund) {
            $date = self::date(is_array($refund) ? ($refund['date_created'] ?? null) : null);
            if ($date !== null) {
                $dates[] = $date;
            }
        }

        return $dates === [] ? self::date($payment['date_last_updated'] ?? null) : max($dates);
    }

    public static function date(mixed $value): ?string
    {
        if (!is_string($value) || trim($value) === '') {
            return null;
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}(T\d{2}:\d{2}(:\d{2}(\.\d+)?)?)?$/', trim($value)) === 1) {
            return substr(trim($value), 0, 10); // billing dates come without offset, already local
        }
        try {
            // Local (Brazil) calendar day of the event.
            return (new \DateTimeImmutable($value))->setTimezone(new \DateTimeZone('America/Sao_Paulo'))->format('Y-m-d');
        } catch (\Throwable) {
            return null;
        }
    }

    public static function money(float $value): float
    {
        return round($value, 2);
    }
}
