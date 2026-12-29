# Webhooks: receptor → Firebase → worker → API (decisões do Kim, 29/12 00:10–00:44)

Issue-mãe: api-platform-integration#455 (base #486; provedores #487–#494). N8N está fora (#495).

```
provedor ─POST─> webhook.controleonline.com   (Locaweb, PHP puro: webhook-receiver/)
                   └─ só grava webhooks/{provedor}/events/{id} no Firestore ─> 200/202 na hora
                        (Firestore fora? grava em disco e responde 2xx; bin/drain-spool.php reenvia)

Firestore ─onDocumentCreated─> Cloud Function (webhook-trigger/) ─POST /run {provider,id}─> worker
agendador (a cada 10 min) ──────────────────────────────────────── POST /run (sem corpo) ─> worker

worker (webhook-worker/, sem credencial de banco)
   lê o(s) evento(s) ─POST /webhook/internal/v1/batch─> API   (segredo de serviço + IP de origem)
      API: handler atual → grava a `integration` do tenant certo; consolidação no banco central
      resposta por evento: delete | retry | keep   ─> o worker aplica no Firestore
   o evento só sai do Firebase depois que a API confirmou

admin: rotina `webhook_consolidation_cleanup` (03:23) apaga processados > 7 dias e mortos > 90 dias
```

## Regras de processamento (na API)

- Idempotente por `UNIQUE(provedor, id)`: a consolidação é gravada antes da resposta `delete`. Se o worker perder a
  resposta, a próxima chamada só devolve `delete`, sem processar de novo.
- API fora (sem resposta ou não 200 no lote) → nada muda no Firebase. Handler indisponível (429/502/503/504) →
  `keep`, sem contar tentativa. 500 só conta se outro evento do mesmo lote provou a API saudável.
- Recusa do handler (4xx) → `retry` com espera 1, 4, 9… min; na 10ª vira `dead` no banco central (com o corpo) e sai
  do Firebase. Reprocessar: `bin/console webhooks:replay-dead [--provider=] [--since=] [--limit=] [--dry-run]`.
- Orçamento de tempo do lote: `WEBHOOK_BATCH_SECONDS` (25); o que não couber volta como `keep`.
- Um lote nunca roda o mesmo evento em paralelo com outro (trava por faixa de id); o ocupado volta como `keep`.
- Só as rotas públicas de webhook do próprio provedor são remontadas (`GuardedDispatcher`); outra rota vira recusa.
- O worker responde 503 quando algo ficou `keep`: a Cloud Function tenta de novo com espera (até 1 h) e a varredura
  agendada pega o resto, inclusive os `retry`.

## Endpoint interno

`POST /webhook/internal/v1/batch`, cabeçalho `X-Webhook-Worker-Token`. Sem `WEBHOOK_WORKER_TOKEN` (32+ caracteres)
ou sem `WEBHOOK_WORKER_ALLOWED_IPS`, a rota responde 404. Segredo errado 401, IP fora da lista 403. O IP é o que a
API enxerga (`TRUSTED_PROXIES` se aplica; `X-Forwarded-For` de fora é ignorado).

| Onde | Variáveis |
|---|---|
| API | `WEBHOOKS_CONSUME_ENABLED=1`, `WEBHOOK_WORKER_TOKEN`, `WEBHOOK_WORKER_ALLOWED_IPS`; opcionais `WEBHOOK_REPLAY_TARGET` (padrão: o host da própria chamada), `WEBHOOK_BATCH_SECONDS`, `WEBHOOK_CONSOLIDATION_DAYS`, `WEBHOOK_CONSOLIDATION_DEAD_DAYS` |
| Worker | `WEBHOOK_API_URL`, `WEBHOOK_WORKER_TOKEN`, `WEBHOOK_TRIGGER_TOKEN`, `FIRESTORE_PROJECT`; `FIRESTORE_CREDENTIALS` só fora do Google |
| Cloud Function | `WEBHOOK_WORKER_URL` (parâmetro), `WEBHOOK_TRIGGER_TOKEN` (secret) |

## Tempo real (WhatsApp, impressão)

Firebase → front, e o front busca o detalhe na API. A coleção `webhooks/` tem o corpo bruto (dados de clientes):
as regras continuam `allow read, write: if false`. O aviso ao front é o que a API publica ao processar (FCM /
coleção de sinais só com IDs), nunca o documento do webhook.

## Recursos do Google (projeto `controleonline-integrations`; nada disto foi criado)

1. APIs: Firestore, Cloud Functions, Cloud Run, Cloud Build, Artifact Registry, Eventarc, Pub/Sub, Secret Manager,
   Cloud Scheduler. Plano Blaze com alerta de orçamento (US$ 5).
2. **Firestore** em modo nativo, região `southamerica-east1` (não muda depois); regras `allow read, write: if false;`.
3. **Service accounts**: `webhook-writer` (receptor na Locaweb; papel com `datastore.entities.create`; chave JSON no
   TeamPass) e `webhook-worker` (`roles/datastore.user`; no Cloud Run é a identidade do serviço, sem chave; no VPS,
   chave JSON no TeamPass).
4. **Cloud Function** `webhookCreated` (2ª geração, `southamerica-east1`): `cd webhook-trigger && npm install &&
   firebase functions:secrets:set WEBHOOK_TRIGGER_TOKEN --project controleonline-integrations && firebase deploy
   --only functions:webhook-trigger --project controleonline-integrations` (pede `WEBHOOK_WORKER_URL`; aceitar a
   política de retry).
5. **Worker no Cloud Run**: `gcloud run deploy webhook-worker --source webhook-worker --region southamerica-east1
   --service-account webhook-worker@controleonline-integrations.iam.gserviceaccount.com --allow-unauthenticated
   --max-instances 2 --concurrency 4 --memory 256Mi --timeout 300 --set-env-vars
   WEBHOOK_API_URL=https://api.controleonline.com,FIRESTORE_PROJECT=controleonline-integrations --set-secrets
   WEBHOOK_WORKER_TOKEN=…,WEBHOOK_TRIGGER_TOKEN=…` (`/run` é protegido pelo token).
6. **IP de saída fixo** (só Cloud Run; a API filtra por IP): VPC (Direct VPC egress com `--vpc-egress all-traffic`)
   + Cloud Router + Cloud NAT + IP estático; esse IP vai em `WEBHOOK_WORKER_ALLOWED_IPS`. Custo de lista
   aproximado US$ 4–5/mês (conferir). O banco não precisa de IP novo: o worker não fala com banco.
7. **Cloud Scheduler**: 1 job `*/10 * * * *`, `POST {worker}/run` com o cabeçalho `X-Webhook-Trigger-Token`.

Cota gratuita do Firestore com ~5,3 mil eventos/dia: ~5,3 mil gravações e exclusões (27% de 20 mil) e ~11 mil
leituras (22% de 50 mil). Cloud Function (~160 mil chamadas/mês) e Cloud Run ficam dentro do gratuito.

### Sem Cloud Run (máquina atual, VPS Locaweb)

Copiar `webhook-worker/` para fora do repositório web, `config.php` (600) ao lado, docroot em `webhook-worker/public`
num host HTTPS próprio (ex.: `worker.controleonline.com`), e no cron `*/10 * * * * php webhook-worker/bin/consume.php`.
`WEBHOOK_WORKER_ALLOWED_IPS` = IP de saída do VPS (conferir com `curl https://ifconfig.me` nele). Sem custo novo.

## Inventário do que roda por agenda hoje (conferido em 29/12)

Crontab do servidor da API: `* * * * * app:cron:run` e, no dia 1, `cob/fatura.php` e `cob/prov.php` (legado).
`cron_jobs` do banco central:

| Job | Comando | Agenda | Natureza | Acordável por Firebase/Scheduler? |
|---|---|---|---|---|
| 1 | `tenant:install:pending` (master) | 1 min | instalação pendente | sim, por evento, mas precisa de endpoint na API |
| 2 | `tenant:messenger:consume` | 1 min (processo longo) | fila Messenger no banco do tenant | por evento (a API avisa ao enfileirar), com endpoint na API; hoje não |
| 4 | `import:start` | 1 min | fila de importações no banco | idem |
| 5 | `app:maintenance:run` | 1 min | rotinas com data/hora | Cloud Scheduler chamando endpoint na API (ainda não existe) |
| 6 | `app:cron:logs:cleanup` (master) | 03:17 | limpeza diária | Scheduler + endpoint |
| 7 | `websocket:start` | 1 min (processo longo) | daemon | não; sai quando o tempo real for todo Firebase |
| 8 | `tenant:integration:start` | 1 min | fila `integration` do tenant | por evento (o lote do webhook já sabe quando há item), com endpoint; hoje não |

`api-community/src/Schedule.php` (Symfony Scheduler): `healthcheck:metrics` a cada minuto (métrica do próprio
servidor, fica nele) e os mesmos `cron_jobs`. `MaintenanceScheduleProvider` está vazio.

Rotinas de `app:maintenance:run` (agenda por tenant em `config.maintenance-routines`; padrões do código):
limpeza de logs, integrações efêmeras (`23 * * * *`), oportunidades vencidas, tabelas antigas (`47 4 * * *`),
IA em chamado pendente (`* * * * *`), ML pedidos (1 min, se limita a 10 min), ML taxas, ML financeiro, ML
concorrência, ML Full, ML custo de compra, ML cache de etiquetas (`*/15`), limpeza do cache (`35 3`), impressão
automática (`*/2`), limpeza de notificações ML, Amazon pedidos, Shopee sync, consolidação dos webhooks (`23 3`).
Sincronização com marketplace e limpeza são por horário (Scheduler); impressão automática e IA podem virar evento.

**Conclusão:** o worker de webhooks é todo acordável (Firebase + 1 varredura) e está pronto para Cloud Run. O resto
ainda **não**: são filas e rotinas que leem banco e precisam primeiro de endpoints internos na API. Pela regra de
29/12 (tudo acordável → Cloud Run; senão, máquina atual), hoje o conjunto fica onde está; levar só o worker de
webhooks ao Cloud Run custa o IP fixo (item 6).

## Redis ou memcache

Não agora: ~0,06 evento/s. O amortecedor é o spool em arquivo do receptor mais o 503 + `Retry-After`.

## Testes

`tests/WebhookReceiver/ReceiverTest.php` (rotas, HMAC por provedor, handshake Meta `GET hub.challenge`),
`ProvidersEndToEndTest.php` (cada provedor: receptor → Firestore → worker → lote da API → handler),
`tests/Service/WebhookWorker/WorkerApiTest.php` (autenticação segredo+IP, lote, API fora, rota não permitida),
`WebhookConsumerTest.php`, `DeadLetterReplayerTest.php`, `DbalConsolidationStoreTest.php`.
Firestore e handlers nos testes são falsos: **falta a primeira rodada contra o Firestore e a API reais**.
