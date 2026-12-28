# Shopee Open Platform (app-community#1208)

Integração multi-tenant com a Shopee Open Platform v2: autorização de loja por empresa,
leitura de produtos/variações/estoque/preço, pedidos e rastreio, escrita de estoque/preço/dados
do anúncio, sincronização de estoque local e importação de pedidos para o núcleo de pedidos.
Exposta como tools MCP (`api-platform-mcp`, `McpShopeeTools`).

## Pré-requisitos (aprovação Shopee)

1. Conta no [Shopee Open Platform](https://open.shopee.com/) e app do tipo **ERP System / Seller In House System**
   aprovado (o app recebe `partner_id` e `partner_key`; em teste, usar as credenciais de sandbox).
2. Permissões de API do app: **Product**, **Order** e **Logistics** (somente leitura de rastreio).
3. Domínio de redirecionamento cadastrado no app: o host da API (`https://<api>`); o callback é
   `https://<api>/oauth/shopee/return`.
4. O vendedor autoriza a **loja** (shop authorization). Autorização de conta principal
   (`main_account_id`, várias lojas) **não** é suportada e retorna `main_account_not_supported`.

## Configuração

| Chave | Onde | Descrição |
| --- | --- | --- |
| `OAUTH_SHOPEE_PARTNER_ID` / `OAUTH_SHOPEE_PARTNER_KEY` | config privada da empresa, empresa principal ou env | Credenciais do app |
| `OAUTH_SHOPEE_STATE_SECRET` | env (fallback `APP_SECRET`) | HMAC do `state` OAuth |
| `OAUTH_SHOPEE_API_HOST` | env | Host da API (padrão `https://partner.shopeemobile.com`; sandbox `https://partner.test-stable.shopeemobile.com`) |

Gravados pela conexão (config `private` da própria empresa): `shopee-shop-id`, `shopee-access-token`,
`shopee-access-token-expires-at`, `shopee-refresh-token`.

## Fluxo de autenticação

1. `POST /integrations/shopee/authorization-page` (`ROLE_HUMAN`, empresa acessível ao usuário) → URL
   `/api/v2/shop/auth_partner` assinada. A Shopee não tem parâmetro `state`: o `state` HMAC (empresa,
   app-domain, retorno; validade 15 min) vai dentro da URL de `redirect`.
2. A Shopee redireciona para `GET /oauth/shopee/return?state&code&shop_id`.
3. `state` é validado (assinatura e validade), o banco do tenant é selecionado pelo app-domain e o código
   é trocado em `/api/v2/auth/token/get`.
4. Uma loja só pode estar ligada a **uma** empresa (`shop_already_linked`).
5. Access token (4h) é renovado em `/api/v2/auth/access_token/get` quando faltam menos de 5 min ou se a
   Shopee responder `invalid_access_token`. O refresh token (30 dias) **é rotativo**: cada renovação grava
   o novo par. Refresh expirado → `token_refresh_failed` e `last_error_code` no status; o vendedor precisa
   autorizar de novo.
6. `GET|POST /integrations/shopee/status` e `POST /integrations/shopee/disconnect` (limpa tokens e loja).

## Assinatura

`sign = HMAC-SHA256(partner_key, base)`, hex minúsculo, com `timestamp` (±5 min do relógio da Shopee):

- API pública (auth): `partner_id + path + timestamp`
- API de loja: `partner_id + path + timestamp + access_token + shop_id`

## Tools MCP

Leitura: `shopee_status`, `shopee_list_items`, `shopee_get_item`, `shopee_list_orders`, `shopee_get_order`,
`shopee_get_tracking_number`.

Escrita (só com servidor MCP gravável; nunca oferecidas ao chat da IA):
`shopee_import_orders`, `shopee_update_stock`, `shopee_update_price`, `shopee_update_item`, `shopee_sync_stock`.

Toda tool exige `company_id`; os schemas são estritos (`additionalProperties: false`, tipos, limites e enums).
O provider confirma em toda chamada que o usuário acessa a empresa e que **a própria empresa** tem loja
conectada; o `company_id` enviado pelo cliente nunca é prova de autorização.

## Comportamentos

- **Rate limit:** HTTP 429/5xx e `error_too_many_request`/`error_server`/`error_busy` são repetidos até 3
  tentativas com `Retry-After` ou backoff exponencial (máx. 10s); cada tentativa é reassinada.
- **Erros:** a Shopee responde HTTP 200 com `error` preenchido; isso vira falha com o código da Shopee.
- **Paginação:** `offset`/`next_offset` (produtos), `cursor`/`next_cursor` (pedidos). Pedidos aceitam no
  máximo 15 dias entre `created_from` e `created_to`; janelas maiores são limitadas aos 15 dias finais.
- **Sincronização de estoque:** `shopee_sync_stock` soma `ProductInventory.available` dos produtos da empresa
  e casa o SKU local com `item_sku` (sem variação) ou `model_sku` (variação). Quantidades iguais são puladas;
  SKUs locais sem anúncio voltam em `unmatched_skus`. Varredura limitada a 2000 anúncios por execução.
- **Importação de pedidos:** idempotente por `order_sn` (`app=Shopee`, `externalCode`, `provider`). Itens são
  ligados a produtos locais pelo SKU da mesma empresa; não encontrados ficam em `unmatched_skus`.
  Os pedidos usam um cliente "Cliente Shopee" por empresa (dados do comprador não são solicitados).
- **Idempotência das escritas:** estoque e preço são valores absolutos, então repetir uma escrita é seguro.
  Falha parcial por variação retorna `partial_failure` com `failures`.
- **Auditoria:** toda escrita registra empresa, usuário, operação, alvo e resultado no log `Shopee`.
- **Segredos:** tokens nunca são retornados nem logados; logs de erro trazem só path, status, código e `request_id`.

## Autorização da loja pelo console (#352)

Sem tela ainda (ui-common#242), o link sai pelo console, do servidor:

```
SHOPEE_PARTNER_ID=... SHOPEE_PARTNER_KEY=... php bin/console shopee:partner:set --domain=<tenant> --company=<id>   # grava, nunca imprime
php bin/console shopee:partner:set --domain=<tenant> --company=<id> --check                                         # só diz se existe
php bin/console shopee:oauth:link  --domain=<tenant> --company=<id>                                                 # imprime o link (vale ~5 min)
```

O dono da loja abre o link logado na conta Shopee e autoriza; a Shopee volta em `/oauth/shopee/return` e os tokens
ficam na config privada da empresa. O host do retorno (`--api-base`, padrão `https://api.controleonline.com`) precisa ser o
domínio de redirect cadastrado no app.

## Publicação de produtos (#352)

`shopee:publish --domain=<tenant> --company=<id> [--dry-run] [--limit=N] [--sku=...] [--markup=%] [--category=ID] [--allow-below-cost]`

- Candidatos: produtos ativos da empresa com anúncio no Mercado Livre (fora duplicados mesclados), sem vínculo Shopee e
  com saldo no depósito de origem. Título, descrição, fotos, peso/medidas (atributos `SELLER_PACKAGE_*`), marca e demais
  atributos vêm do anúncio do ML; preço (+ `--markup`) e estoque vêm do ERP.
- `--dry-run` monta e valida tudo sem escrever (sem loja conectada só roda as checagens locais). Com a loja conectada,
  também resolve categoria (`category_recommend`), atributos obrigatórios, marca e canais logísticos, e lista o que bloqueia
  (`missing_attribute:<nome>`, `missing_brand`, `net_below_cost`, `variations_not_supported_yet`...).
- Sem `--dry-run` publica (padrão `--limit=1`, piloto): sobe as fotos, `add_item`, e grava o vínculo
  (extra data `Shopee`/`Product`/`item_id`). O líquido depois das taxas CNPJ (`ShopeeFees`) precisa cobrir o custo.
- Fora desta entrega: variações (`init_tier_variation`) e `tax_info` completo (só o NCM quando o ML traz).

## Estoque único entre canais (#352)

- Fonte: depósito de venda da empresa (`ShopeeStockPolicy`): config `shopee-stock-inventories` (`{"source": id}`), senão o
  depósito "own" da tela do Mercado Livre, senão o primeiro depósito do tipo `sales`. Nunca o Full (`fulfillment`).
- Pedido Shopee (`ShopeeOrderImporter::sync`): importa ou atualiza, baixa o estoque uma vez ao ficar pronto para envio e
  devolve uma vez no cancelamento confirmado (`CANCELLED`; `IN_CANCEL` é só pedido). Devolução física nunca é automática.
- Depois da baixa, `MarketplaceStockBroadcaster` envia a nova quantidade aos outros canais
  (`MarketplaceStockChannelInterface`, tag `app.marketplace_stock_channel`): Mercado Livre (só com
  `marketplace-stock-master` = `erp`, nunca no Full) e Shopee. **Amazon entra implementando a interface**.
- Venda no Mercado Livre baixa o depósito como hoje; a rotina `shopee_sync` (a cada 10 min) envia o saldo à Shopee.
- `shopee:sync --domain=<tenant> --company=<id> [--dry-run] [--stock-only|--orders-only]` roda o mesmo ciclo.

## Não suportado nesta entrega (não anunciado nas tools)

- Variações em anúncios criados pelo ERP.
- Ações de expedição (`ship_order`), cancelamento, devoluções, chat/atendimento e promoções.
- Estoque por armazém (`location_id`) para vendedores multi-armazém.
- Autorização de conta principal (várias lojas por consentimento).
- Validação real depende das credenciais do app Shopee aprovado (sandbox ou produção).
