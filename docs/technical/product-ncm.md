# NCM dos produtos (#611)

O produto não tem coluna de NCM. O NCM fica em `extra_data` (contexto `Fiscal`, entidade `Product`):

| Campo | Conteúdo |
| --- | --- |
| `ncm` | NCM do ERP (8 dígitos). A fonte fica no `source` da linha: `nfe`, `mercadolivre` ou `operator` |
| `ncm_review` | `nfe:<ncm>;ml:<ncm>` quando a NF-e de compra e o anúncio do ML divergem (o NCM não é gravado) |
| `ncm_pushed_<canal>` | Último NCM enviado ao canal |

## Fontes e regras

1. **Publicar exige NCM.** `createItem` do Mercado Livre recusa sem NCM (`ncm_required`), inclusive com `validateOnly`.
2. **NF-e de compra é a fonte principal.** O item é ligado ao produto pelo código do fornecedor (`product_people.supplier_sku`) ou pelo GTIN (`product_barcode`). O NCM do anúncio no ML serve só de apoio. Se os dois divergirem, o produto vai para a revisão.
3. **A NF-e de saída do ML** usa o NCM do ML e, se ele não existir, usa o do ERP e depois o das NF-e de compra.

## Comandos

```
products:ncm:sync      --domain=<tenant> --company=<id> [--source=purchase|ml|all] [--apply] [--propagate]
products:ncm:review    --domain=<tenant> --company=<id>                                  # lista a revisão
products:ncm:review    --domain=<tenant> --company=<id> --product=<id> --accept=nfe|ml [--apply]
products:ncm:review    --domain=<tenant> --company=<id> --product=<id> --ncm=<8 dígitos> [--apply]
products:ncm:propagate --domain=<tenant> --company=<id> [--channel=mercadolivre] [--apply]
```

Todos simulam, a menos que `--apply`. Aprovar na revisão grava o NCM com a fonte `operator` e tira o produto da lista, e então a propagação passa a enviá-lo.

## Propagação automática aos canais

Pedido do dono (28/12): quando o NCM muda no ERP, ele vai sozinho para todos os canais. Isso não contradiz a outra regra, de que o ML só muda com a lista aprovada:

- só é enviado o NCM que está no ERP, porque ele já foi aprovado: veio da NF-e de compra, veio do ML sem divergência ou foi aprovado pelo operador;
- produto em revisão nunca é enviado.

A rotina de manutenção `products_ncm_propagate` roda `propagate --apply` em todas as empresas conectadas ao ML. Ela vem **desligada**. Antes de ligar a rotina em `maintenance-routines` (por exemplo, a cada hora), valide o PUT/POST de `/items/fiscal_information` com 1 SKU usando `products:ncm:propagate --apply`, porque esse formato ainda não foi testado contra a API real.
