# Envios para fulfillment (ui-logistic#59)

API unificada para a tela "Envios para fulfillment" do ui-logistic: Mercado Livre Full hoje; Amazon FBA, Magalu e Shopee aparecem como "em breve" (sem integração, sem dados).

## Onde o envio é gravado (nenhuma tabela nova)

Um envio é um pedido (`orders`) com `order_type = transfer` e `app = Fulfillment`, com uma linha `order_product` por produto: `out_inventory` = local de estoque de origem da empresa (padrão do produto ou o informado) e `in_inventory` = depósito do marketplace (`inventory.type = fulfillment`, o mesmo "Full Mercado Livre" da sincronização de reposição, criado se faltar). É o mesmo formato do `create_stock_order` (transferência) do MCP.

- Etapa e dados do marketplace: `orders.other_informations.Fulfillment` (`marketplace`, `stage`, `history`, `received`).
- Número do envio no painel do marketplace: `orders.external_code`; observação: `orders.comments`.
- Status do pedido (contexto `order`, criados quando faltam): `Envio fulfillment: <etapa>`.
- Etapas: `created` → `preparing` → `in_transit` → `awaiting_receipt` → `received` | `received_with_divergence` (automático quando o recebido difere do enviado) ou `canceled`. "Em andamento" = criado a aguardando recebimento; "Processados" = recebido, com divergência e cancelado.

## Rotas (`/marketplace/integrations/fulfillment/...`, todas com `provider_id`)

| Rota | O que faz |
| --- | --- |
| `GET marketplaces` | marketplaces e se já têm integração |
| `GET shipments?marketplace=&bucket=in_progress\|processed&date_from=&date_to=&limit=&offset=` | lista os envios registrados |
| `POST shipments` `{marketplace, items:[{product_id, quantity, out_inventory_id?}], note?, external_code?}` | registra o envio |
| `GET shipments/{id}` | detalhe com SKU, `inventory_id`, `user_product_id` e anúncio de cada produto (base dos documentos impressos) |
| `PATCH shipments/{id}` `{stage?, external_code?, note?, received?:[{product_id, quantity}]}` | muda etapa, número do marketplace, recebimento |
| `GET suggestions?marketplace=mercadolivre` | sugestão de reposição do ML casada com os produtos (por SKU) |
| `GET history?marketplace=mercadolivre&date_from=&date_to=&offset=` | recebimentos que o ML já fez no Full (inclusive de antes desta tela), até 60 dias e 10 produtos por chamada; `next_offset` continua |

## Limites do Mercado Livre

- Não há API pública para criar/agendar envio de reposição: o envio é registrado aqui e agendado no painel do ML; o número dele é digitado depois (`external_code`).
- O histórico vem das operações de estoque do Full (`inbound_reception`), agrupadas pela referência do recebimento ou, sem ela, por dia. O ML não lista os envios de reposição por API.
- Etiquetas de produto/volume oficiais do ML saem do painel do ML. O sistema imprime a lista de conferência e etiquetas internas (PDF gerado no front).
- Mover estoque físico: a gravação usa o formato de transferência; o efeito nos saldos depende dos gatilhos do banco (não versionados no código), por isso o estoque do Full continua sem contar como vendável (api-platform-products#75).
