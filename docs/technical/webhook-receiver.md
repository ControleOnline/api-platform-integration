# Receptor de webhooks — webhook.controleonline.com

Issue base: api-platform-integration#486 (mãe #455). Filhas por integração: #487 iFood, #488 Mercado Livre,
#489 99Food, #490 Uber, #491 WhatsApp, #492 GitHub, #493 Asaas, #494 Clicksign. N8N/transcrição fora do
escopo (ordem do dono, 28/12): continuam só na API e o receptor não intercepta essas rotas.

## Como funciona

```
provedor ──POST──> webhook.controleonline.com (WEBHOOK_RECEIVER_MODE=1)
                     └─ grava o evento bruto no Firestore da integração ──> 2xx na hora
worker (cron) ──GET /webhook-inbox/{integração}/events──> lista pendentes
              ──POST mesmo caminho na API (corpo e cabeçalhos originais)──> handler atual processa
              ──2xx: POST .../consolidate (expireAt) | recusa do handler: POST .../failure (tenta de novo)
              ──API fora (sem resposta, 429, 502/503/504): para a rodada, nada é gravado, evento segue pendente
cron do admin ──POST /webhook-inbox/{integração}/purge──> apaga só o que passou do expireAt
```

- O receptor roda **antes** do roteamento, do firewall e de qualquer acesso a banco/tenant
  (`WebhookReceiverSubscriber`, prioridade 256). Depende só do Firestore: deploy da API ou banco fora não
  param o recebimento.
- Não falha calado: se o Firestore não gravar, a resposta é **503 + Retry-After** e o provedor reenvia.
- Mesmo evento reenviado pelo provedor (corpo idêntico) vira um só documento (id = sha256 do evento).
- **Assinatura preservada:** o receptor guarda o corpo byte a byte e os cabeçalhos (`X-IFood-Signature`,
  `X-Hub-Signature-256`, `X-Uber-Signature`, `asaas-access-token`...). O replay entrega exatamente isso ao
  handler atual, que valida como hoje. Evento com assinatura inválida é recusado pelo handler, nunca é
  consolidado e vira `dead` após 10 tentativas (fica guardado para inspeção, não expira).
- **API fora não mata evento** (QA da #486): sem resposta, 429, 502, 503 e 504 não contam tentativa. Na
  primeira dessas respostas a rodada da integração para (não espera `connect_timeout` por evento nem
  sobrepõe o cron seguinte) e nada é gravado no Firestore. Quando a API volta, a próxima rodada reprocessa
  tudo, mesmo após horas fora. HTTP 500 é ambíguo (banco fora ou erro do handler naquele evento): só conta
  tentativa quando, na mesma rodada, outro evento provou a API saudável (2xx/4xx); senão fica adiado.
- Se o `consolidate`/`failure` não gravar no inbox, o comando conta em `erros_inbox` e sai com erro; o evento
  continua pendente e é reenviado na rodada seguinte (handlers idempotentes por id do provedor).
- Retenção (Kim, 23/12): nada apaga na leitura nem na consolidação; consolidar grava `expireAt`
  (`WEBHOOK_INBOX_RETENTION_DAYS`, padrão 7) e o cron de manutenção do admin apaga depois.
- GET de verificação da Meta (`/webhook/whatsapp-cloud?hub.mode=subscribe…`, #491): com
  `WHATSAPP_CLOUD_VERIFY_TOKEN` no receptor, ele responde o `hub.challenge` (token errado = 403); sem a env,
  segue para o handler.
- Saúde: `GET /webhook/health/ifood` e `/webhook/health/99food` refletem a última gravação no receptor.

## Rotas interceptadas (POST)

| Integração | Caminhos |
|---|---|
| ifood | `/webhook/ifood` |
| 99food | `/webhook/99food` |
| uber | `/webhook/uber` |
| whatsapp | `/webhook/whatsapp`, `/webhook/whatsapp-cloud` |
| github | `/webhook/github`, `/github/webhook`, `/oauth/github/notifications` |
| asaas | `/webhook/asaas/return/{id}` |
| clicksign | `/webhook/clicksign` |
| mercadolivre | `/oauth/mercadolivre/notifications`, `/{appDomain}/oauth/mercadolivre/notifications` |

iFood e Asaas recebem 202 (igual ao handler atual); os demais, 200. Corpo: `{"accepted":true,"id":"<sha256>"}`.

## API de leitura (só no receptor; `Authorization: Bearer $WEBHOOK_INBOX_TOKEN`, mínimo 32 caracteres)

| Método | Caminho | Efeito |
|---|---|---|
| GET | `/webhook-inbox/{integração}/events?limit=50` | pendentes, mais antigos primeiro |
| POST | `/webhook-inbox/{integração}/events/{id}/consolidate` | `status=consolidated` + `expireAt` |
| POST | `/webhook-inbox/{integração}/events/{id}/failure` | corpo `{"status":401,"error":"..."}`; `dead` na 10ª recusa (status 0/429/502/503/504 não contam) |
| POST | `/webhook-inbox/{integração}/purge?limit=200` | apaga consolidados com `expireAt` vencido |

Sem token configurado (ou curto) a API responde 401 para tudo.

## Firestore (um projeto Firebase por integração, plano Spark)

Para cada integração em uso: criar o projeto Firebase, ativar o Firestore (modo nativo, banco `(default)`),
criar uma service account com o papel **Cloud Datastore User** e guardar o JSON no TeamPass.

- Regras de segurança do Firestore: negar todo acesso de cliente (`allow read, write: if false;`). O receptor
  usa a service account pela API REST, que ignora as regras.
- Índice composto da coleção `integration`: `status` ASC + `receivedAt` ASC. Sem ele a listagem funciona
  (cai para o índice automático e ordena no código), mas pode não pegar os mais antigos primeiro.
  `gcloud firestore indexes composite create --project=<projeto> --collection-group=integration --field-config=field-path=status,order=ascending --field-config=field-path=receivedAt,order=ascending`
- Conferir o limite de projetos da conta Google antes; se faltar, é impedimento a registrar (Kim, 23/12).
- Cota por projeto/dia: 20 mil gravações, 50 mil leituras, 20 mil exclusões, 1 GiB. Custo por evento:
  1 gravação ao receber + 1 leitura no replay + 1 gravação ao consolidar + 1 exclusão no purge. Volume medido
  em 23/12: iFood ~4 mil/dia (~8 mil gravações, 40% da cota), GitHub ~950, Mercado Livre ~390, Asaas 1.
  O iFood é o único a acompanhar de perto; retry com falha soma 1 leitura + 1 gravação por tentativa.

## Variáveis de ambiente

Receptor (host webhook.controleonline.com, hospedagem Locaweb, fora do deploy da API):

| Variável | Valor |
|---|---|
| `WEBHOOK_RECEIVER_MODE` | `1` |
| `WEBHOOK_FIRESTORE_<SLUG>_PROJECT` | id do projeto Firebase da integração |
| `WEBHOOK_FIRESTORE_<SLUG>_CREDENTIALS` | JSON da service account (texto) ou caminho do arquivo fora do docroot |
| `WEBHOOK_FIRESTORE_<SLUG>_DATABASE` | opcional, padrão `(default)` |
| `WEBHOOK_INBOX_TOKEN` | token forte (TeamPass), o mesmo do worker |
| `WEBHOOK_INBOX_RETENTION_DAYS` | opcional, padrão 7 |
| `WEBHOOK_RECEIPT_DIR` | opcional, diretório gravável do health |

`<SLUG>`: `IFOOD`, `99FOOD`, `UBER`, `WHATSAPP`, `GITHUB`, `ASAAS`, `CLICKSIGN`, `MERCADOLIVRE`.

Worker (API ou job agendado no Google):

| Variável | Valor |
|---|---|
| `WEBHOOK_INBOX_BASE_URL` | `https://webhook.controleonline.com` |
| `WEBHOOK_INBOX_TOKEN` | mesmo token |
| `WEBHOOK_REPLAY_TARGET` | `https://api.controleonline.com` (nunca o próprio receptor: o comando recusa) |

## Crons

- Worker, a cada minuto: `bin/console webhook:inbox:replay` (ou `--integration=ifood --limit=200`).
  Saída por integração: `lidos consolidados falhas adiados erros_inbox`.
- Manutenção do admin, diária: `curl -X POST -H "Authorization: Bearer $WEBHOOK_INBOX_TOKEN" https://webhook.controleonline.com/webhook-inbox/<integração>/purge`.

## Virada por integração (sem perder evento)

1. Configurar o Firestore e as variáveis da integração no receptor.
2. Teste: `curl -X POST https://webhook.controleonline.com/webhook/<provedor> -d '{}'` → 2xx com `id`;
   o replay leva ao handler (que recusa a assinatura do teste: o evento fica `failure`, esperado).
3. Cadastrar o URL novo no console do provedor **mantendo o antigo** onde o console aceita dois
   (tabela na #455, comentário do CTO de 28/12 22:36). Os dois endereços recebem em paralelo; um evento que
   chegue pelos dois é tratado pelo handler como um reenvio do provedor (mesmo caminho de hoje).
4. Confirmar eventos reais consolidados (`GET .../events` vazio e health 200) e só então remover o antigo.

## Por integração (filhas da #455)

Todas usam a mesma base; a filha é a configuração do Firestore da integração + a troca no console (CON-1757).
"Assinatura" = cabeçalho guardado e reenviado ao handler, que valida como hoje.

| Issue | Integração (`<SLUG>`) | Console: URL novo (manter o antigo até confirmar) | Assinatura | Conferência |
|---|---|---|---|---|
| #487 | iFood (`IFOOD`) | `https://webhook.controleonline.com/webhook/ifood` | `X-IFood-Signature` | `/webhook/health/ifood` 200 no receptor e pedidos entrando |
| #488 | Mercado Livre (`MERCADOLIVRE`) | `https://webhook.controleonline.com/oauth/mercadolivre/notifications` (ou `/{appDomain}/…`) | — (handler consulta o recurso na API do ML) | notificações em Integrações > Mercado Livre |
| #489 | 99Food (`99FOOD`) | `https://webhook.controleonline.com/webhook/99food` | cabeçalho de assinatura da 99Food | `/webhook/health/99food` 200 |
| #490 | Uber (`UBER`) | `https://webhook.controleonline.com/webhook/uber` | `X-Uber-Signature` | pedido de teste Uber |
| #491 | WhatsApp (`WHATSAPP`) | `https://webhook.controleonline.com/webhook/whatsapp-cloud` (Meta) e `…/webhook/whatsapp` | `X-Hub-Signature-256` | verificação da Meta 200 (`WHATSAPP_CLOUD_VERIFY_TOKEN`) e mensagem recebida |
| #492 | GitHub (`GITHUB`) | `https://webhook.controleonline.com/webhook/github` | `X-Hub-Signature-256`, `X-GitHub-Delivery` | "Recent Deliveries" 200 no GitHub |
| #493 | Asaas (`ASAAS`) | `https://webhook.controleonline.com/webhook/asaas/return/{id}` | `asaas-access-token` | log de webhooks do Asaas 202 |
| #494 | Clicksign (`CLICKSIGN`) | `https://webhook.controleonline.com/webhook/clicksign` | `Content-Hmac` | assinatura de teste |

Teste automatizado: `tests/Service/WebhookInbox/WebhookProvidersEndToEndTest.php` (um caso por integração:
recebe, grava, lê pela API de leitura, reenvia ao mesmo caminho da API com corpo e assinatura intactos e consolida).
