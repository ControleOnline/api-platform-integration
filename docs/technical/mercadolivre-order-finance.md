# Financeiro completo do pedido Mercado Livre (api-platform-integration#407)

Tudo que é a pagar/receber de um pedido Mercado Livre vira linha em `invoice`, sempre vinculada ao pedido por `order_invoice`, para saber o lucro real de cada produto e de cada pedido. As linhas gerenciadas levam `other_informations.MercadoLivre.generated_by = ml_finance` e uma chave estável `ml_finance_key`; reexecutar a sincronização atualiza as mesmas linhas, remove as gerenciadas que ficaram obsoletas e nunca toca em lançamentos manuais.

## O que é lançado por pedido

| Categoria | Origem | Caixa |
| --- | --- | --- |
| venda, bonificação, tarifa de venda, tarifa Mercado Pago, parcelamento, frete Mercado Envios, imposto, desconto/cupom, estorno, outras tarifas | pagamento Mercado Pago (`MercadoLivreFinanceBreakdown`) | sim (carteira Mercado Pago) |
| `own_delivery` — Entrega própria (motoboy/Flex) | config `mercado-livre-flex-cost` (por região do CEP); pedido Flex (`self_service`); a pagar, pendente, `value_origin = configured` | sim |
| `product_cost` — Custo da mercadoria vendida (CMV), um por item | custo do fornecedor (`product_people.cost_price`), senão `product.cost_price`, senão 50% do preço (estimado) | não |
| `packaging` — Embalagem, um por item | override por produto, senão padrão da empresa (`product-packaging-*`) | não |

Chaves: `own_delivery`, `cogs:{order_product_id}`, `packaging:{order_product_id}`.

## Regra contábil (sem dupla contagem)

A compra do estoque é lançada pelo fluxo de compras. O CMV e a embalagem são lançamentos de **competência**: vinculados ao pedido, sem carteira, com `payment type = Custo apropriado (sem caixa)` e `cash_effect = false` na meta. O **lucro** os usa; o **fluxo de caixa** deve ignorar `cash_effect = false`. O motoboy é despesa real de caixa.

Pedido cancelado: nenhum custo próprio. Venda totalmente estornada: sem CMV/embalagem (mercadoria considerada de volta ao estoque), mantém o motoboy (já gasto). Estorno parcial: mantém o CMV e reduz a receita.

Custos mensais sem vínculo com pedido (armazenagem/coleta Full, publicidade, antecipação) **não** são rateados ao pedido; a conferência devolve o aviso em `not_allocated`.

## Fórmula única de lucro

```
líquido Mercado Pago = venda + bonificação − estorno − (tarifa de venda + tarifa MP + parcelamento + frete + imposto + desconto + outras)
custos próprios      = entrega própria + CMV + embalagem
lucro                = líquido Mercado Pago − custos próprios
```

`received_net` conta só o já liberado (pago); o líquido do Mercado Pago não é o lucro. O lucro é `realized` quando tudo foi liberado e nenhum custo é estimado; senão `estimated`, com `estimated_components`. Lucro por item: CMV e embalagem são do item; líquido e motoboy são divididos pela participação do item na venda bruta (o último item fica com os centavos restantes), então a soma dos itens fecha com o pedido (`checks.items_profit_equals_order_profit`).

## Conferência

- API: `GET /marketplace/integrations/mercadolivre/orders/{id}/finance?provider_id=…` (`{id}` = id local ou id Mercado Livre): invoices vinculadas, custo por produto, lucro por item e do pedido, checagens.
- MCP: `mercadolivre_get_order_finance` (`company_id`, `order_id`).
- Tela: aba Financeiro do pedido (ui-orders).

## Backfill e idempotência

`MercadoLivreOrderFinanceService::FINANCE_VERSION = 2`: pedidos já sincronizados com versão menor entram de novo na rotina `mercadolivre_finance_sync` (ou `mercadolivre:finance:sync`) e recebem os novos lançamentos; mudar custo, região ou pagamento atualiza as mesmas linhas.
