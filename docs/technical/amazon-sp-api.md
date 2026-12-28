# Amazon SP-API (app-community#1209)

Integração multi-tenant com a Amazon Selling Partner API: conexão por empresa,
leitura de pedidos/listings/catálogo/estoque FBA, escrita de estoque/preço,
feeds assíncronos e importação de pedidos. Exposta como tools MCP
(`api-platform-mcp`, `McpAmazonTools`).

## Pré-requisitos (aprovação Amazon)

1. Conta de desenvolvedor no Solution Provider Portal / Seller Central e app SP-API registrado.
2. Roles do app: **Product Listing**, **Inventory and Order Tracking**, **Amazon Fulfillment** (FBA inventory).
   Roles restritas (PII do comprador, endereço, faturamento) **não** são usadas; exigiriam aprovação
   extra e Restricted Data Token (RDT). Nenhuma chamada desta integração pede dados restritos.
3. OAuth Redirect URI cadastrado no app: `https://<api>/oauth/amazon/return` (URL fixa; a empresa e o
   domínio do app viajam no `state` assinado).
4. Enquanto o app estiver em rascunho, definir `OAUTH_AMAZON_BETA=1` (adiciona `version=beta`).

Desde 2023-10-02 a SP-API **não exige assinatura AWS SigV4 nem IAM role**: basta o access token LWA no
header `x-amz-access-token`.

## Configuração

| Chave | Onde | Descrição |
| --- | --- | --- |
| `OAUTH_AMAZON_APPLICATION_ID` | config da empresa, empresa principal ou env | App ID (amzn1.sp.solution...) |
| `OAUTH_AMAZON_CLIENT_ID` / `OAUTH_AMAZON_CLIENT_SECRET` | config privada ou env | Credenciais LWA do app |
| `OAUTH_AMAZON_STATE_SECRET` | env (fallback `APP_SECRET`) | HMAC do `state` OAuth |
| `OAUTH_AMAZON_AUTH_HOST` | env | Seller Central (padrão `https://sellercentral.amazon.com.br`) |
| `amazon-sp-region` | config da empresa | `na` (padrão, inclui Brasil), `eu`, `fe` |
| `amazon-sp-marketplace-ids` | config da empresa | Lista separada por vírgula (padrão `A2Q3Y263D00KWC`, Brasil) |

Gravados pela conexão (config `private` da própria empresa): `amazon-sp-refresh-token`,
`amazon-sp-access-token`, `amazon-sp-access-token-expires-at`, `amazon-sp-seller-id`.

## Fluxo de autenticação

1. `POST /integrations/amazon/authorization-page` (`ROLE_HUMAN`, empresa acessível ao usuário) →
   URL de consentimento com `state` HMAC (empresa, app-domain, retorno; validade 15 min).
2. Seller Central redireciona para `GET /oauth/amazon/return?state&selling_partner_id&spapi_oauth_code`.
3. `state` é validado (assinatura e validade), o banco do tenant é selecionado pelo app-domain,
   e o código é trocado no LWA (`https://api.amazon.com/auth/o2/token`) por refresh token.
4. Um seller só pode estar ligado a **uma** empresa (`seller_already_linked`).
5. Access token (1h) é renovado automaticamente pelo refresh token e mais uma vez em `401/403 Unauthorized`.
6. `GET|POST /integrations/amazon/status` e `POST /integrations/amazon/disconnect` (limpa tokens).

## Tools MCP

Leitura: `amazon_status`, `amazon_list_orders`, `amazon_get_order`, `amazon_search_listings`,
`amazon_get_listing`, `amazon_search_catalog`, `amazon_get_inventory`, `amazon_get_feed`.

Escrita (só com servidor MCP gravável; nunca oferecidas ao chat da IA):
`amazon_import_orders`, `amazon_update_listing_quantity`, `amazon_update_listing_price`, `amazon_sync_stock`.

Toda tool exige `company_id`; o provider confirma que o usuário acessa a empresa e que **a própria
empresa** tem conexão Amazon antes de qualquer chamada.

## Comportamentos

- **Throttling/quotas:** 429 e 5xx são repetidos até 3 tentativas, respeitando `Retry-After`,
  `x-amzn-RateLimit-Limit` ou backoff exponencial (máx. 10s).
- **Paginação:** `next_token` (orders, inventory), `page_token` (listings); itens do pedido são paginados internamente.
- **Feeds assíncronos:** `amazon_sync_stock` gera um `JSON_LISTINGS_FEED` (PATCH `fulfillment_availability`)
  com o saldo disponível (soma de `ProductInventory.available`) dos produtos com SKU da empresa;
  `amazon_get_feed` devolve status e, quando `DONE`, resumo e issues do relatório.
- **Idempotência:** importação de pedidos ignora pedidos já importados (`app=Amazon`, `externalCode`, `provider`).
  Itens são ligados a produtos locais pelo SKU da mesma empresa; SKUs sem produto ficam em `unmatched_skus`.
  Sem PII, os pedidos usam um cliente "Cliente Amazon" por empresa.
- **Auditoria:** toda escrita registra empresa, usuário, operação, alvo e resultado no log `Amazon`.
- **Segredos:** tokens nunca são retornados nem logados; logs de erro trazem só operação, status e código Amazon.

## Estoque único, publicação e pedidos (api-platform-integration#613)

- **Origem do estoque:** um único depósito próprio por empresa, config `amazon-stock-inventories` (`{"own": id}`);
  sem ela, o `own` de `mercado-livre-stock-inventories` (Jagunços: inventory 18). O Full nunca entra na soma e produto sem
  linha no depósito é ignorado (nunca vai como zero). `amazon_sync_stock` e o envio automático usam só esse depósito.
- **Envio automático** só com `marketplace-stock-master = erp` (mesma chave do Mercado Livre).
- **Pedidos:** a importação baixa cada item do depósito próprio uma vez (`stock_out_inventory` em extra_data do
  OrderProduct), estorna uma vez se a Amazon cancelar (`stock_restored`) e só mexe em pedidos criados depois da conexão
  (`connected_at`). Rotina de manutenção `amazon_orders_sync` (a cada 10 min por empresa).
- **Reenvio entre canais:** depois de cada movimento, a quantidade vai para a Amazon e, pelo
  `MarketplaceStockBroadcaster`, para todo serviço que implemente `MarketplaceStockChannelInterface` (Mercado Livre e
  Shopee já têm adaptador).
- **Publicação:** `amazon:listings:publish --domain=<tenant> --company=<id> [--sku=..] [--limit=N] [--dry-run|--apply]`.
  Padrão é dry-run: monta o JSON da Listings Items API por produto ativo (preço, quantidade do depósito, GTIN de
  `product_barcode`, imagens públicas) e lista o que falta. Conectado, resolve ASIN e `productType` pelo GTIN no catálogo:
  achou ASIN → oferta (`LISTING_OFFER_ONLY`); não achou → listing novo, validado contra os atributos obrigatórios do
  Product Type Definition. Configs: `amazon-default-product-type`, `amazon-default-brand`. `--apply` publica **um** produto
  piloto (antes `mode=VALIDATION_PREVIEW`; qualquer ERROR aborta) e para.

## Limitações conhecidas

- Fulfillment/envio (MFN shipping, confirmShipment) não implementados nesta entrega.
- Orders API v0; dados de comprador exigem RDT e aprovação de role restrita.
- Validação real depende das credenciais do app Amazon em produção.
