# OAuth no host auth (auth.controleonline.com)

Todos os retornos OAuth (Mercado Livre, Shopee, Amazon, LinkedIn, Google, Uber) passam a voltar em
`https://auth.controleonline.com/oauth/<provedor>/return`.

## Desenho (relay por 302, o token nunca é gravado no host auth)

1. O tenant monta o link de autorização com `redirect_uri = ${OAUTH_REDIRECT_BASE}/oauth/<provedor>/return`
   (padrão: o host da API que montou o link, até a virada). O `state` já é assinado (HMAC) e carrega
   `app_domain`, `provider_id` e `redirect_uri`.
2. O provedor devolve o navegador para o host auth. Com `OAUTH_FORWARD_BASE=https://api.controleonline.com`
   (só no auth), `OAuthCallbackForwardSubscriber` responde 302 para o mesmo caminho e a mesma query na API.
3. A API valida o `state`, troca para o banco do tenant (`app_domain`), troca o `code` por token
   usando o `redirect_uri` do state (igual ao registrado) e grava no banco do tenant.

Por que 302 e não chamada servidor a servidor: o `code` e o `state` já passam pelo navegador, o auth não
precisa de segredo nem de banco do tenant, e o destino é fixo por env (sem open redirect).

## Env

| Variável | Onde | Efeito |
|---|---|---|
| `OAUTH_REDIRECT_BASE` | API (tenants) | base do redirect nos links novos. Vazio = comportamento antigo |
| `OAUTH_FORWARD_BASE` | só no host auth | destino do relay. Vazio = trata localmente. Se o host for o próprio, não faz loop |

Estados já emitidos continuam válidos: o `redirect_uri` da troca vem do state.

## Caminhos
`/oauth/shopee/return`, `/oauth/amazon/return`, `/oauth/mercadolivre/return`, `/oauth/linkedin/return`,
`/oauth/uber/return`, `/oauth/google/return` (novo; o antigo `/integrations/google-marketing/callback` segue valendo).
