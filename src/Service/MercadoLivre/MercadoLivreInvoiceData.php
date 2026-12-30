<?php

namespace ControleOnline\Service\MercadoLivre;

/**
 * Pure helpers that turn Mercado Livre payloads (order, billing info, item fiscal data, shipment) into the sale
 * block of a NF-e (see ControleOnline\Service\Fiscal\NFeSaleXmlBuilder). No database, no network.
 */
final class MercadoLivreInvoiceData
{
    /** Logistics whose label waits for the invoice (ready_to_ship / invoice_pending). */
    public const INVOICE_PENDING_LOGISTICS = ['drop_off', 'xd_drop_off', 'cross_docking', 'xd_same_day'];

    private const STATES = [
        'acre' => 'AC', 'alagoas' => 'AL', 'amapa' => 'AP', 'amazonas' => 'AM', 'bahia' => 'BA', 'ceara' => 'CE',
        'distritofederal' => 'DF', 'espiritosanto' => 'ES', 'goias' => 'GO', 'maranhao' => 'MA', 'matogrosso' => 'MT',
        'matogrossodosul' => 'MS', 'minasgerais' => 'MG', 'para' => 'PA', 'paraiba' => 'PB', 'parana' => 'PR',
        'pernambuco' => 'PE', 'piaui' => 'PI', 'riodejaneiro' => 'RJ', 'riograndedonorte' => 'RN',
        'riograndedosul' => 'RS', 'rondonia' => 'RO', 'roraima' => 'RR', 'santacatarina' => 'SC', 'saopaulo' => 'SP',
        'sergipe' => 'SE', 'tocantins' => 'TO',
    ];

    /** UF from "SP", "BR-SP" or "São Paulo". */
    public static function uf(mixed $state): string
    {
        if (is_array($state)) {
            foreach (['id', 'code', 'name'] as $field) {
                $uf = self::uf($state[$field] ?? '');
                if ($uf !== '') {
                    return $uf;
                }
            }

            return '';
        }
        $value = trim((string) $state);
        if (preg_match('/^(?:BR-)?([A-Za-z]{2})$/', $value, $match)) {
            $uf = strtoupper($match[1]);

            return in_array($uf, self::STATES, true) ? $uf : '';
        }

        return self::STATES[self::key($value)] ?? '';
    }

    /** True when the shipment waits for the sale invoice to release the label. */
    public static function waitsForInvoice(array $shipment): bool
    {
        $logistic = (string) ($shipment['logistic']['type'] ?? $shipment['logistic_type'] ?? '');

        return in_array($logistic, self::INVOICE_PENDING_LOGISTICS, true)
            && ($shipment['status'] ?? '') === 'ready_to_ship'
            && ($shipment['substatus'] ?? '') === 'invoice_pending';
    }

    /**
     * Recipient (dest) from the buyer billing info, with the address of the billing info or, when its zip code
     * differs from the delivery one (Mercado Livre checks the receiver zip code), the delivery address.
     */
    public static function recipient(array $billing, array $shipment): array
    {
        $info = is_array($billing['buyer']['billing_info'] ?? null) ? $billing['buyer']['billing_info'] : $billing;
        $name = trim(trim((string) ($info['name'] ?? '')) . ' ' . trim((string) ($info['last_name'] ?? '')));
        $identification = is_array($info['identification'] ?? null) ? $info['identification'] : [];
        $document = (string) preg_replace('/\D+/', '', (string) ($identification['number'] ?? ''));
        $taxes = is_array($info['taxes'] ?? null) ? $info['taxes'] : [];
        $ie = (string) preg_replace('/\D+/', '', (string) ($taxes['inscriptions']['state_registration'] ?? ''));
        $contributor = $ie !== '' && self::key((string) ($taxes['taxpayer_type']['description'] ?? '')) === 'contribuinte';

        $delivery = self::deliveryAddress($shipment);
        $billingAddress = is_array($info['address'] ?? null) ? $info['address'] : [];
        $billingZip = (string) preg_replace('/\D+/', '', (string) ($billingAddress['zip_code'] ?? ''));
        $useBilling = $billingZip !== '' && ($delivery['CEP'] === '' || $billingZip === $delivery['CEP']);
        $address = $useBilling ? [
            'xLgr' => (string) ($billingAddress['street_name'] ?? ''),
            'nro' => (string) ($billingAddress['street_number'] ?? ''),
            'xCpl' => (string) ($billingAddress['comment'] ?? ''),
            'xBairro' => (string) (is_array($billingAddress['neighborhood'] ?? null) ? ($billingAddress['neighborhood']['name'] ?? '') : ($billingAddress['neighborhood'] ?? '')),
            'xMun' => (string) ($billingAddress['city_name'] ?? $billingAddress['city'] ?? ''),
            'UF' => self::uf($billingAddress['state'] ?? ''),
            'CEP' => $billingZip,
        ] : $delivery;
        if (strtoupper((string) $address['nro']) === 'SN') {
            $address['nro'] = 'S/N';
        }

        return [
            'xNome' => $name !== '' ? $name : (string) ($shipment['destination']['receiver_name'] ?? 'CONSUMIDOR'),
            'document' => $document,
            'IE' => $contributor ? $ie : null,
            'address' => $address,
        ];
    }

    public static function deliveryAddress(array $shipment): array
    {
        $address = is_array($shipment['destination']['shipping_address'] ?? null)
            ? $shipment['destination']['shipping_address']
            : (is_array($shipment['receiver_address'] ?? null) ? $shipment['receiver_address'] : []);

        $name = static fn (mixed $value): string => is_array($value) ? (string) ($value['name'] ?? '') : (string) $value;

        return [
            'xLgr' => (string) ($address['street_name'] ?? $address['address_line'] ?? ''),
            'nro' => (string) ($address['street_number'] ?? ''),
            'xCpl' => (string) ($address['comment'] ?? ''),
            'xBairro' => $name($address['neighborhood'] ?? ''),
            'xMun' => $name($address['city'] ?? ''),
            'UF' => self::uf($address['state'] ?? ''),
            'CEP' => (string) preg_replace('/\D+/', '', (string) ($address['zip_code'] ?? '')),
        ];
    }

    /**
     * The fiscal entry (sku, type, tax_information...) inside what /items/{id}/fiscal_information/detail
     * or /items/fiscal_information/{sku} return: the object itself, a list of entries (one per variation),
     * or the entry wrapped in another key. Prefers the entry of the variation when there is one.
     */
    public static function fiscalEntry(mixed $data, string $variationId = '', int $depth = 0): ?array
    {
        if (!is_array($data) || $depth > 3) {
            return null;
        }
        if (is_array($data['tax_information'] ?? null)) {
            return $data;
        }
        $candidates = [];
        if (array_is_list($data)) {
            $candidates = $data;
        } else {
            foreach (['fiscal_information', 'detail', 'sku', 'data', 'results', 'variations', 'items', 'skus'] as $key) {
                if (is_array($data[$key] ?? null)) {
                    $candidates[] = $data[$key];
                }
            }
        }
        $first = null;
        foreach ($candidates as $candidate) {
            $entry = self::fiscalEntry($candidate, $variationId, $depth + 1);
            if ($entry === null) {
                continue;
            }
            if ($variationId !== '' && (string) ($entry['variation_id'] ?? $candidate['variation_id'] ?? '') === $variationId) {
                return $entry;
            }
            $first ??= $entry;
        }

        return $first;
    }

    /**
     * CFOP of a sale: 5102/5101 inside the state; interstate 6102/6101 to an ICMS contributor and
     * 6108/6107 to a non-contributor (final consumer), as the Mercado Livre Faturador does. The company
     * configs override the internal or the interstate CFOP.
     */
    public static function cfop(string $emitUf, string $destUf, bool $ownProduction, bool $contributor, array $defaults = []): string
    {
        if (strtoupper(trim($emitUf)) === strtoupper(trim($destUf))) {
            return (string) (($defaults['cfop_internal'] ?? null) ?: ($ownProduction ? '5101' : '5102'));
        }
        if (!empty($defaults['cfop_interstate'])) {
            return (string) $defaults['cfop_interstate'];
        }
        if ($contributor) {
            return $ownProduction ? '6101' : '6102';
        }

        return $ownProduction ? '6107' : '6108';
    }

    /**
     * Fiscal data of the listing completed with the NCM kept in the ERP (product NCM, then purchase NF-e) when
     * Mercado Livre has none: a listing without "dados fiscais" in Mercado Livre must not block the sale NF-e
     * when the ERP knows the product's NCM. The NCM registered in Mercado Livre always wins.
     *
     * @param list<mixed> $erpCandidates NCMs from the ERP, in order of preference
     */
    public static function withErpNcm(?array $fiscal, array $erpCandidates): ?array
    {
        $tax = is_array($fiscal['tax_information'] ?? null) ? $fiscal['tax_information'] : [];
        if (strlen((string) preg_replace('/\D+/', '', (string) ($tax['ncm'] ?? ''))) === 8) {
            return $fiscal;
        }
        foreach ($erpCandidates as $candidate) {
            $ncm = (string) preg_replace('/\D+/', '', is_scalar($candidate) ? (string) $candidate : '');
            if (strlen($ncm) === 8 && $ncm !== '00000000') {
                $fiscal = is_array($fiscal) ? $fiscal : ['type' => 'single'];
                $fiscal['tax_information'] = ['ncm' => $ncm] + $tax;
                $fiscal['ncm_source'] = 'erp';

                return $fiscal;
            }
        }

        return $fiscal;
    }

    /**
     * Item of the invoice from an order item and the fiscal data registered for it in Mercado Livre
     * (GET /items/{id}/fiscal_information/detail), completed with the ERP NCM. Throws when the NCM is missing.
     */
    public static function item(array $orderItem, ?array $fiscal, string $orderId, string $emitUf, string $destUf, array $defaults = []): array
    {
        $item = is_array($orderItem['item'] ?? null) ? $orderItem['item'] : [];
        $tax = is_array($fiscal['tax_information'] ?? null) ? $fiscal['tax_information'] : [];
        $title = trim((string) ($item['title'] ?? $fiscal['title'] ?? 'Produto'));
        $ncm = (string) preg_replace('/\D+/', '', (string) ($tax['ncm'] ?? ''));
        if (strlen($ncm) !== 8) {
            throw new \RuntimeException(sprintf('Anúncio %s sem NCM nos dados fiscais do Mercado Livre nem no produto do ERP (NCM do produto ou NF-e de compra).', (string) ($item['id'] ?? '?')));
        }
        if (($fiscal['type'] ?? 'single') === 'bundle') {
            throw new \RuntimeException(sprintf('Anúncio %s é um kit nos dados fiscais do ML: emita esta nota no Faturador.', (string) ($item['id'] ?? '?')));
        }
        $quantity = (float) ($orderItem['quantity'] ?? 1);
        $unitPrice = (float) ($orderItem['unit_price'] ?? $orderItem['full_unit_price'] ?? 0);
        $ownProduction = ($tax['origin_type'] ?? '') === 'manufacturer';
        $sku = trim((string) ($fiscal['sku'] ?? $item['seller_sku'] ?? $item['seller_custom_field'] ?? ''));
        $variation = trim((string) ($item['variation_id'] ?? ''));

        return [
            'cProd' => $sku !== '' ? $sku : (string) ($item['id'] ?? '') . ($variation !== '' ? '-' . $variation : ''),
            'ean' => (string) ($tax['ean'] ?? ''),
            'xProd' => $title,
            'NCM' => $ncm,
            'CEST' => !empty($tax['cest']) ? (string) $tax['cest'] : null,
            'CFOP' => self::cfop($emitUf, $destUf, $ownProduction, !empty($defaults['dest_contributor']), $defaults),
            'unit' => (string) (($fiscal['measurement_unit'] ?? null) ?: ($tax['measurement_unit'] ?? 'UN')),
            'qCom' => $quantity,
            'vUnCom' => $unitPrice,
            'vProd' => round($quantity * $unitPrice, 2),
            'orig' => (int) ($tax['origin_detail'] ?? 0),
            'CSOSN' => (string) (($defaults['csosn_override'] ?? null) ?: (($tax['csosn'] ?? null) ?: ($defaults['csosn'] ?? '102'))),
            'PIS_CST' => (string) ($defaults['pis_cst'] ?? '07'),
            'COFINS_CST' => (string) ($defaults['cofins_cst'] ?? '07'),
            'ownProduction' => $ownProduction,
            'xPed' => $orderId,
        ];
    }

    /**
     * Freight, additions (installment interest), coupons and the payment groups of the approved payments.
     * Total of the invoice = items + freight + additions; coupons enter as a payment group ("cupom"), so the
     * payments always cover the invoice and the change (vTroco) covers what was paid over it.
     *
     * @param list<array> $orders Mercado Livre order payloads of the shipment
     * @return array{freight: float, other: float, payments: list<array>, vTroco: float, items_total: float}
     */
    public static function values(array $orders, float $itemsTotal): array
    {
        $freight = 0.0;
        $other = 0.0;
        $coupon = 0.0;
        $payments = [];
        foreach ($orders as $order) {
            foreach (is_array($order['payments'] ?? null) ? $order['payments'] : [] as $payment) {
                if (($payment['status'] ?? '') !== 'approved') {
                    continue;
                }
                $paid = (float) ($payment['total_paid_amount'] ?? 0);
                $transaction = (float) ($payment['transaction_amount'] ?? 0);
                $shipping = (float) ($payment['shipping_cost'] ?? 0);
                $couponAmount = (float) ($payment['coupon_amount'] ?? 0);
                $taxes = (float) ($payment['taxes_amount'] ?? 0);
                $freight += $shipping;
                $coupon += $couponAmount;
                $addition = round($paid + $couponAmount - $transaction - $taxes - $shipping, 2);
                if ($addition > 0.009) {
                    $other += $addition;
                }
                $tPag = \ControleOnline\Service\Fiscal\NFeSaleXmlBuilder::paymentType($payment['payment_type'] ?? null, $payment['payment_method_id'] ?? null);
                $payments[] = [
                    'tPag' => $tPag,
                    'vPag' => round($paid, 2),
                    'xPag' => 'Mercado Pago',
                    'tBand' => \ControleOnline\Service\Fiscal\NFeSaleXmlBuilder::cardBrand($payment['payment_method_id'] ?? null),
                    'cAut' => trim((string) ($payment['authorization_code'] ?? '')) ?: null,
                ];
            }
        }

        $freight = round($freight, 2);
        $other = round($other, 2);
        $total = round($itemsTotal + $freight + $other, 2);
        if ($coupon > 0.009) {
            $payments[] = ['tPag' => '99', 'vPag' => round($coupon, 2), 'xPag' => 'Cupom de desconto Mercado Livre'];
        }
        $covered = round(array_sum(array_map(static fn (array $p): float => (float) $p['vPag'], $payments)), 2);
        $vTroco = 0.0;
        if ($covered < $total - 0.009) {
            $payments[] = ['tPag' => '99', 'vPag' => round($total - $covered, 2), 'xPag' => 'Mercado Pago'];
        } elseif ($covered > $total + 0.009) {
            $vTroco = round($covered - $total, 2);
        }
        if ($payments === []) {
            $payments[] = ['tPag' => '99', 'vPag' => $total, 'xPag' => 'Mercado Pago'];
        }

        return ['freight' => $freight, 'other' => $other, 'payments' => $payments, 'vTroco' => $vTroco, 'items_total' => round($itemsTotal, 2)];
    }

    private static function key(string $value): string
    {
        $value = mb_strtolower(trim($value));
        $ascii = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $value);

        return (string) preg_replace('/[^a-z]+/', '', is_string($ascii) ? $ascii : $value);
    }
}
