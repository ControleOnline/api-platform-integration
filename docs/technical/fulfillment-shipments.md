# Envios para fulfillment (ui-logistic#59)

API unificada para a tela "Envios para fulfillment" do ui-logistic: Mercado Livre Full hoje; Amazon FBA, Magalu e Shopee aparecem como "em breve" (sem integração, sem dados).

## Onde o envio é gravado (nenhuma tabela nova)

Um envio é um pedido (`orders`) com `order_type = transfer` e `app = Fulfillment`, com uma linha `order_product` por produto: `out_inventory` = local de estoque de origem da empresa (padrão do produto ou o informado) e `in_inventory` = depósito do marketplace (`inventory.type = fulfillment`, o mesmo "Full Mercado Livre" da sincronização de reposição, criado se faltar). É o mesmo formato do `create_stock_order` (transferência) do MCP.

- Etapa e dados do marketplace: `orders.other_informations.Fulfillment` (`marketplace`, `stage`, `history`, `received`).
- Número do envio no painel do marketplace: `orders.external_code`; observação: `orders.comments`.
- Status do pedido (contexto `order`, criados quando faltam): `Envio fulfillment: <etapa>`.
- Etapas: `created` (planejado) → `preparing` → `awaiting_pickup` (aguardando coleta) → `in_transit` → `awaiting_receipt` → `received` | `received_with_divergence` (automático quando o recebido difere do enviado) ou `canceled`. "Em andamento" = criado a aguardando recebimento; "Processados" = recebido, com divergência e cancelado.

## Rotas (`/marketplace/integrations/fulfillment/...`, todas com `provider_id`)

| Rota | O que faz |
| --- | --- |
| `GET marketplaces` | marketplaces e se já têm integração |
| `GET shipments?marketplace=&bucket=in_progress\|processed&date_from=&date_to=&limit=&offset=` | lista os envios registrados |
| `POST shipments` `{marketplace, items:[{product_id, quantity, out_inventory_id?}], note?, external_code?}` | registra o envio |
| `GET shipments/{id}` | detalhe com SKU, `inventory_id`, `user_product_id` e anúncio de cada produto (base dos documentos impressos) |
| `PATCH shipments/{id}` `{stage?, external_code?, note?, received?:[{product_id, quantity}]}` | muda etapa, número do marketplace, recebimento |
| `GET suggestions?marketplace=mercadolivre` | sugestão de reposição do ML casada com os produtos (por SKU) |
| `GET scan?code=FULL-<envio>-<n>-<total>` | etiqueta de caixa bipada: envio, "n de total", produtos e NF-e de transferência para imprimir |
| `GET history?marketplace=mercadolivre&date_from=&date_to=&offset=` | recebimentos que o ML já fez no Full (inclusive de antes desta tela), até 60 dias e 10 produtos por chamada; `next_offset` continua |

## Limites do Mercado Livre

- Não há API pública para criar/agendar envio de reposição: o envio é registrado aqui e agendado no painel do ML; o número dele é digitado depois (`external_code`).
- O histórico vem das operações de estoque do Full (`inbound_reception`), agrupadas pela referência do recebimento ou, sem ela, por dia. O ML não lista os envios de reposição por API.
- Etiquetas de produto/volume oficiais do ML saem do painel do ML. O sistema imprime a lista de conferência e etiquetas internas (PDF gerado no front).
- Mover estoque físico: a gravação usa o formato de transferência; o efeito nos saldos depende dos gatilhos do banco (não versionados no código), por isso o estoque do Full continua sem contar como vendável (api-platform-products#75).

## Logística, NF-e de transferência e volumes (api-platform-integration#534)

`POST`/`PATCH shipments` aceitam também:

- `logistics`: `pickup_date` (AAAA-MM-DD), `pickup_window`, `origin` (de onde sai, ex.: Guarulhos), `destination_center` (centro logístico, ex.: Perus), `transport` (`marketplace_pickup` = coleta do ML, `own_delivery` = envio próprio até o centro), `volumes` (1–500).
- `invoice` (NF-e de transferência que acompanha a coleta): `number`, `series`, `key` (44 dígitos, dígito verificador conferido), `protocol`, `issued_at`, `xml_file_id`, `pdf_file_id`, `entry_authorization`, `entry_authorization_file_id`. Os arquivos precisam ser da empresa. O sistema vincula a nota; a emissão da NF-e de transferência fica fora desta rota.
- Valor vazio/`null` apaga o campo; campos ausentes ficam como estão. Tudo vai em `other_informations.Fulfillment.logistics` / `.invoice`.

O detalhe devolve `logistics`, `transport_label`, `invoice` e `volume_labels` (`FULL-<envio>-<n>-<total>`, "n de total"), que são as etiquetas de caixa impressas e bipadas no display. Se o número de volumes mudar depois da impressão, a etiqueta antiga responde `volume_outdated` (reimprimir).

Saldo: a linha de transferência aberta conta como reservada no estoque de origem (`sales`, api-platform-products#25) desde o planejamento; no Full entra como `transit` até o recebimento.

## Termo de coleta do entregador (api-platform-integration#145)

- `POST shipments/{id}/term` `{courier?: {name, cpf, plate}}`: gera uma nova versão do termo (PDF A4 de uma página). Exige a NF-e de transferência vinculada (`term_missing_invoice`). O entregador é opcional: em branco, o PDF sai com linhas para preencher à mão. O CPF passa pela conferência do dígito e a placa aceita o formato antigo ou o Mercosul.
- O termo usa o **mecanismo de contratos**. O modelo da empresa "Termo de coleta do entregador (Full)" (`Model`, contexto `contract`, categoria "Termo de coleta") é criado com o texto padrão (`FulfillmentTerm::defaultTemplate`) na primeira geração e depois se edita em *Modelos de contrato*. Cada versão é um `Contract` com o HTML renderizado. O pedido do envio aponta para o último contrato, e o PDF sai em `GET /contracts/{id}/pdf-file`.
- Variáveis do modelo: `company_name`, `shipment.{id, number, marketplace, origin, destination_center, pickup_date, pickup_window, transport, volumes, units, invoice_number, invoice_series, invoice_key, declared_value, declared_value_formatted, items[{title, sku, quantity, unit_value_formatted, total_formatted}]}`, `courier.{name, cpf, plate}`, `generated_at`, `version`, além de `contract`, `provider`, `client` e `order`. O valor declarado é o preço de venda × a quantidade.
- `GET shipments/{id}/term`: HTML do último termo, para ver e imprimir de novo sem criar versão.
- `POST shipments/{id}/term/signed` `{file_id}`: anexa o termo assinado (foto ou PDF já enviado como arquivo da empresa) e marca o termo como `signed`.
- O detalhe do envio devolve `term`: `contract_id`, `version`, `status` (`awaiting_signature`/`signed`), `signed_file_id` e `versions[]`.
