<?php

declare(strict_types=1);

namespace ControleOnline\Service\ApiCatalog;

/** Mercado Livre shipping labels (ShippingLabelController, which checks ROLE_HUMAN and the company). */
final class MercadoLivreLabelsApiCatalog implements ApiCatalogContributorInterface
{
    public function endpoints(): array
    {
        return [
            'GET /marketplace/integrations/mercadolivre/shipments/pending' => [
                'area' => 'marketplaces',
                'keywords' => 'mercado livre etiqueta envio',
                'resource' => 'MercadoLivreShipments',
                'description' => 'Pending Mercado Livre shipments of a company for label printing: totals and shipments grouped as printable (ready, not printed), unprinted and waiting. Read-only; call before printing labels.',
                'required' => ['provider_id'],
                'query' => [
                    'provider_id' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Company (provider) id, e.g. from GET /my-companies.'],
                    'refresh' => ['type' => 'boolean', 'description' => 'Refresh shipment status from Mercado Livre first (default true).'],
                ],
            ],
            'POST /marketplace/integrations/mercadolivre/shipments/labels' => [
                'area' => 'marketplaces',
                'keywords' => 'mercado livre etiqueta envio',
                'resource' => 'MercadoLivreShipments',
                'write' => true,
                'description' => 'Prints Mercado Livre shipping labels of a company and marks them printed: returns documents (base64 content per shipment/order) and failures. Call once with only_unprinted=true after GET /marketplace/integrations/mercadolivre/shipments/pending; repeating reprints.',
                'body' => [
                    'type' => 'object',
                    'additionalProperties' => false,
                    'required' => ['provider_id'],
                    'properties' => [
                        'provider_id' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Company (provider) id, e.g. from GET /my-companies.'],
                        'company_id' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Alias of provider_id accepted by the endpoint.'],
                        'order_ids' => [
                            'type' => 'array',
                            'items' => ['type' => 'integer', 'minimum' => 1],
                            'description' => 'Optional local order ids to print; omit for all pending.',
                        ],
                        'only_unprinted' => ['type' => 'boolean', 'description' => 'Print only labels not printed yet (default true).'],
                        'format' => ['type' => 'string', 'enum' => ['pdf', 'zpl2'], 'description' => 'Label format (default pdf).'],
                    ],
                ],
            ],
            'GET /marketplace/integrations/mercadolivre/shipments/scan' => [
                'area' => 'marketplaces',
                'keywords' => 'mercado livre etiqueta envio',
                'resource' => 'MercadoLivreShipments',
                'description' => 'Resolves a scanned Mercado Livre label code to its local order/shipment for a company. Read-only.',
                'required' => ['provider_id', 'code'],
                'query' => [
                    'provider_id' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Company (provider) id.'],
                    'code' => ['type' => 'string', 'description' => 'Scanned label/tracking code.'],
                ],
            ],
            'GET /marketplace/integrations/mercadolivre/labels/settings' => [
                'area' => 'marketplaces',
                'keywords' => 'mercado livre etiqueta envio',
                'resource' => 'MercadoLivreShipments',
                'description' => 'Mercado Livre label options of a company (e.g. print_danfe). Read-only.',
                'required' => ['provider_id'],
                'query' => ['provider_id' => [
    'type' => 'integer',
    'minimum' => 1,
    'description' => 'Company (provider) id.',
]],
            ],
        ];
    }
}
