<?php

declare(strict_types=1);

namespace ControleOnline\Service\Fulfillment;

/**
 * Pure rules of the courier pickup term of a Full shipment (api-platform-integration#145): courier data (only name,
 * CPF and plate, owner's correction of 11/12), the Twig variables the contract model receives and the default model.
 * The term is a normal contract model (Model, context "contract", editable in "Modelos de contrato"); nothing here
 * renders PDF or touches the database.
 */
final class FulfillmentTerm
{
    public const MODEL_NAME = 'Termo de coleta do entregador (Full)';
    public const MODEL_CONTEXT = 'contract';
    public const CATEGORY_NAME = 'Termo de coleta';
    public const CATEGORY_CONTEXT = 'contract-category';
    public const MAX_VERSIONS = 20;

    /**
     * Courier filled in at the pickup (all optional: blank = lines to fill by hand).
     *
     * @return array{ok: true, courier: array{name: ?string, cpf: ?string, plate: ?string}}|array{ok: false, error: string, message: string}
     */
    public static function normalizeCourier(mixed $raw): array
    {
        $raw = is_array($raw) ? $raw : [];
        $name = is_scalar($raw['name'] ?? null) ? trim(preg_replace('/\s+/', ' ', (string) $raw['name']) ?? '') : '';
        $cpf = is_scalar($raw['cpf'] ?? null) ? preg_replace('/\D/', '', (string) $raw['cpf']) ?? '' : '';
        $plate = is_scalar($raw['plate'] ?? null) ? strtoupper(preg_replace('/[\s-]/', '', (string) $raw['plate']) ?? '') : '';
        if ($cpf !== '' && !self::validCpf($cpf)) {
            return ['ok' => false, 'error' => 'invalid_courier', 'message' => 'CPF do entregador inválido.'];
        }
        if ($plate !== '' && preg_match('/^[A-Z]{3}\d[A-Z0-9]\d{2}$/', $plate) !== 1) {
            return ['ok' => false, 'error' => 'invalid_courier', 'message' => 'Placa inválida (ex.: ABC1D23 ou ABC1234).'];
        }

        return ['ok' => true, 'courier' => [
            'name' => $name === '' ? null : mb_substr($name, 0, 80),
            'cpf' => $cpf === '' ? null : $cpf,
            'plate' => $plate === '' ? null : $plate,
        ]];
    }

    public static function validCpf(string $cpf): bool
    {
        if (preg_match('/^\d{11}$/', $cpf) !== 1 || preg_match('/^(\d)\1{10}$/', $cpf) === 1) {
            return false;
        }
        for ($t = 9; $t < 11; $t++) {
            $sum = 0;
            for ($i = 0; $i < $t; $i++) {
                $sum += (int) $cpf[$i] * ($t + 1 - $i);
            }
            $digit = ((10 * $sum) % 11) % 10;
            if ((int) $cpf[$t] !== $digit) {
                return false;
            }
        }

        return true;
    }

    public static function formatCpf(?string $cpf): ?string
    {
        return $cpf !== null && strlen($cpf) === 11
            ? substr($cpf, 0, 3) . '.' . substr($cpf, 3, 3) . '.' . substr($cpf, 6, 3) . '-' . substr($cpf, 9, 2)
            : $cpf;
    }

    /**
     * Blocking reason before generating: the NF-e of the shipment must be linked (prototype state "Falta a NF do Full").
     */
    public static function missing(array $shipment): ?string
    {
        if (empty($shipment['invoice']['number']) && empty($shipment['invoice']['key'])) {
            return 'Falta a NF-e de transferência do envio: vincule a nota antes de gerar o termo.';
        }
        if (($shipment['items'] ?? []) === []) {
            return 'O envio não tem produtos.';
        }

        return null;
    }

    /**
     * Twig variables of the term, from the shipment detail (FulfillmentShipmentService::detail) and the unit values.
     *
     * @param array<string, mixed> $shipment
     * @param array<int, float> $unitValues product_id => declared unit value
     * @param array{name: ?string, cpf: ?string, plate: ?string} $courier
     * @return array<string, mixed>
     */
    public static function variables(array $shipment, array $unitValues, array $courier, string $companyName, string $generatedAt, int $version): array
    {
        $items = [];
        $declared = 0.0;
        foreach ($shipment['items'] ?? [] as $item) {
            $unit = (float) ($unitValues[(int) $item['product_id']] ?? 0);
            $total = round($unit * (int) $item['quantity'], 2);
            $declared += $total;
            $items[] = [
                'title' => (string) ($item['title'] ?? ''),
                'sku' => (string) ($item['sku'] ?? ''),
                'quantity' => (int) $item['quantity'],
                'unit_value_formatted' => self::money($unit),
                'total_formatted' => self::money($total),
            ];
        }
        $logistics = is_array($shipment['logistics'] ?? null) ? $shipment['logistics'] : [];
        $invoice = is_array($shipment['invoice'] ?? null) ? $shipment['invoice'] : [];
        $pickup = (string) ($logistics['pickup_date'] ?? '');

        return [
            'company_name' => $companyName,
            'shipment' => [
                'id' => (int) ($shipment['id'] ?? 0),
                'number' => $shipment['external_code'] ?? null,
                'marketplace' => $shipment['marketplace_name'] ?? null,
                'origin' => $logistics['origin'] ?? null,
                'destination_center' => $logistics['destination_center'] ?? ($shipment['destination'] ?? null),
                'pickup_date' => $pickup !== '' ? implode('/', array_reverse(explode('-', $pickup))) : null,
                'pickup_window' => $logistics['pickup_window'] ?? null,
                'transport' => $shipment['transport_label'] ?? null,
                'volumes' => $logistics['volumes'] ?? null,
                'units' => (int) ($shipment['units'] ?? 0),
                'invoice_number' => $invoice['number'] ?? null,
                'invoice_series' => $invoice['series'] ?? null,
                'invoice_key' => $invoice['key'] ?? null,
                'declared_value' => round($declared, 2),
                'declared_value_formatted' => self::money($declared),
                'items' => $items,
            ],
            'courier' => [
                'name' => $courier['name'] ?? null,
                'cpf' => self::formatCpf($courier['cpf'] ?? null),
                'plate' => $courier['plate'] ?? null,
            ],
            'generated_at' => $generatedAt,
            'version' => $version,
        ];
    }

    public static function money(float $value): string
    {
        return 'R$ ' . number_format($value, 2, ',', '.');
    }

    /** Default model (Twig): one A4 page, no witnesses, courier only name/CPF/plate. Editable afterwards like any model. */
    public static function defaultTemplate(): string
    {
        return <<<'TWIG'
<html><head><meta charset="utf-8"><style>
@page { size: A4; margin: 14mm; }
body { font-family: DejaVu Sans, Arial, sans-serif; font-size: 10.5px; color: #111; }
h1 { font-size: 15px; text-align: center; margin: 0 0 8px; }
h2 { font-size: 11.5px; margin: 10px 0 4px; border-bottom: 1px solid #999; }
table { width: 100%; border-collapse: collapse; }
td, th { border: 1px solid #bbb; padding: 3px 5px; text-align: left; }
.line { display: inline-block; min-width: 200px; border-bottom: 1px solid #111; }
.sign { width: 45%; display: inline-block; text-align: center; margin-top: 34px; border-top: 1px solid #111; padding-top: 3px; }
</style></head><body>
{% set s = shipment|default({}) %}{% set c = courier|default({}) %}{% set company = company_name|default('') %}
<h1>TERMO DE RECEBIMENTO E ENTREGA — {{ s.marketplace|default('Mercado Livre Full') }}</h1>
<h2>1. Envio</h2>
<table>
<tr><td>Remetente</td><td>{{ company }}{% if s.origin|default(false) %} — {{ s.origin|default('') }}{% endif %}</td></tr>
<tr><td>Destino</td><td>{{ s.destination_center|default('Centro logístico do marketplace') }}</td></tr>
<tr><td>Envio</td><td>{{ s.number|default('—') }} (interno {{ s.id|default('') }})</td></tr>
<tr><td>NF-e</td><td>{{ s.invoice_number|default('—') }}{% if s.invoice_series|default(false) %} série {{ s.invoice_series|default('') }}{% endif %}{% if s.invoice_key|default(false) %}<br>Chave {{ s.invoice_key|default('') }}{% endif %}</td></tr>
<tr><td>Coleta</td><td>{{ s.pickup_date|default('____/____/______') }} {{ s.pickup_window|default('') }} — hora: ____:____</td></tr>
<tr><td>Volumes / unidades</td><td>{{ s.volumes|default('____') }} volume(s) / {{ s.units|default('') }} unidade(s)</td></tr>
<tr><td>Valor total declarado</td><td><strong>{{ s.declared_value_formatted|default('') }}</strong></td></tr>
</table>
<h2>2. Produtos</h2>
<table><tr><th>Produto</th><th>SKU</th><th>Qtd</th><th>Valor</th></tr>
{% for item in s.items|default([]) %}<tr><td>{{ item.title }}</td><td>{{ item.sku }}</td><td>{{ item.quantity }}</td><td>{{ item.total_formatted }}</td></tr>{% endfor %}
</table>
<h2>3. Entregador</h2>
<p>Nome: <span class="line">{{ c.name|default('') }}</span> &nbsp; CPF: <span class="line" style="min-width:120px">{{ c.cpf|default('') }}</span> &nbsp; Placa: <span class="line" style="min-width:80px">{{ c.plate|default('') }}</span></p>
<h2>4. Declaração</h2>
<p>Declaro que recebi os volumes acima lacrados e em perfeito estado e que vou entregá-los no destino indicado sem abri-los. Respondo por extravio, roubo ou dano da mercadoria até o valor total declarado. Autorizo a foto do meu documento, do veículo e dos volumes no momento da coleta.</p>
<p>Local e data: ______________________, ____/____/______</p>
<div class="sign">Entregador</div> <div class="sign" style="float:right">Remetente — {{ company }}</div>
<p style="clear:both;font-size:8px;color:#666;margin-top:14px">Gerado pelo sistema em {{ generated_at|default('') }} · versão {{ version|default(1) }} do termo do envio {{ s.id|default('') }}.</p>
</body></html>
TWIG;
    }
}
