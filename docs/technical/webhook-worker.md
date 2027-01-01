# Webhooks: receptor → Firebase → worker → API (decisões do Kim, 29/12 00:10–00:44)

Issue-mãe: api-platform-integration#455 (base #486; provedores #487–#494). N8N está fora (#495).

**Fluxo definido pelo Kim em 31/12:** cada integração tem o seu projeto no Firebase. O webhook grava lá → o Firebase
avisa o worker → a linha é gravada na tabela `integration` do MySQL → o evento sai do Firebase na hora → a execução vem
depois, a partir da tabela. Nada disso usa cron.

**Onde roda:** até 10/01/2027, na DD (`webhook-listener/`, seção "Na DD"). Depois, no Google, com o mesmo contrato:
muda só quem chama o `POST /run`.

```
provedor ─POST─> webhook.controleonline.com   (Locaweb, PHP puro: webhook-receiver/)
                   └─ grava webhooks/{provedor}/events/{id} no projeto da integração ─> 200/202 na hora
                        (projeto fora? grava em disco; o próximo evento do mesmo provedor reenvia)

Firestore ─novo documento─> webhook-listener@{provedor} (DD) ou webhook-trigger/ (Google)
                                └─POST /run {provider,id}─> worker (repete até o evento sair do Firebase)

worker (webhook-worker/, sem credencial de banco)
   lê o evento ─POST /webhook/internal/v1/batch─> API   (segredo + IP de origem ou identidade do Google)
      API: handler atual → linha em `integration` gravada (commit) → consolidação no banco central → "delete"
   o worker apaga o evento do Firebase
   o Messenger executa a linha; o worker espera o fim em POST /webhook/internal/v1/execute e encerra
```

| Integração | Projeto |
|---|---|
| iFood | `controleonline-ifood` |
| 99Food | `controleonline-99food` |
| Asaas | `controleonline-asaas` |
| outras | a definir |

## Respostas que o provedor lê (no receptor)

- **iFood `KEEPALIVE`**: o iFood mantém online as lojas listadas na resposta. O receptor confere a assinatura e devolve
  `202 {"merchantIds": [...]}` igual à API; por isso `WEBHOOK_SECRET_IFOOD` é obrigatório (vários aplicativos: separe por
  vírgula). Sem o segredo responde 503. Só uma amostra a cada 5 min vai ao Firebase, para o monitor da API
  (`/webhook/health/ifood`).
- **iFood, pedido com assinatura que o receptor não reconhece**: é guardado e a API decide; nunca é perdido.
- **GitHub** (`/webhook/github`, `/github/webhook`, `/oauth/github/notifications`): `WEBHOOK_SECRET_GITHUB` é
  obrigatório no receptor e na API, com o mesmo valor. Sem o segredo o receptor responde 503 e não grava nada;
  assinatura `X-Hub-Signature-256` ausente ou errada, 401. O handler da API (`CaptureController::github`) confere o
  HMAC de novo antes de gravar a `integration` (#492).
- **Clicksign** (`/webhook/clicksign`): `WEBHOOK_SECRET_CLICKSIGN` é obrigatório no receptor e na API, com o mesmo
  valor (vírgula para mais de uma conta). Sem o segredo o receptor responde 503 e não grava nada; `Content-Hmac`
  (`sha256=` + HMAC-SHA256 do corpo bruto) ausente ou errado, 401. A rota da API é pública (a Clicksign não manda
  token de usuário) e o `ClickSignController` confere o HMAC de novo: 503 sem segredo, 401 sem assinatura válida,
  202 quando grava a `integration` `ClickSign` (#494). A query (`company=`) é preservada até a API, mas não é lida:
  a linha vai para o tenant do host da API. Hoje não existe `ClickSignService::integrate`; a linha fecha como
  `not implemented` e fica como registro do evento até existir um consumidor.
- **99Food**: `{"errno": 0, "errmsg": "ok"}`. **Meta**: `hub.challenge` respondido pelo próprio receptor.

## Regras de processamento (na API)

- `delete` só depois do commit da linha. Resposta perdida: o evento volta e encontra a mesma linha.
- **Execução**: sempre pelo Messenger, em linha de comando, no banco do tenant. O worker chama
  `POST /webhook/internal/v1/execute` só para esperar o fim: nada é executado por HTTP, porque há serviços que mudam de
  comportamento quando existe uma requisição (o `OrderProductService` recalcula o pedido).
- **Linhas paradas**: `POST /webhook/internal/v1/stopped` conta, por tenant, as linhas de webhook abertas ou em
  `processing` há mais de N minutos. O vigia avisa; linha velha nunca é executada sozinha.
- **Reserva sem cron**: junto com a linha saem mensagens atrasadas do Messenger (3 min, 20 min e 2 h). Linha já
  terminada ignora; linha perdida num deploy ou presa em `processing` por um processo que morreu é retomada sem gastar
  tentativa; na última, se continuar derrubando o processo, vira `error`.
- Erro de arquivo ou classe faltando durante um deploy não gasta tentativa. Falha definitiva fica em `error`, com o
  corpo na linha.
- O processo do Messenger é mantido vivo por `app:cron:run`: é supervisão de processo, não agenda de webhook.
- Idempotente por `UNIQUE(provedor, id)`: a consolidação é gravada antes da resposta `delete`. Se o worker perder a
  resposta, a próxima chamada só devolve `delete`, sem processar de novo.
- API fora (sem resposta ou não 200 no lote) → nada muda no Firebase. Handler indisponível (429/502/503/504) →
  `keep`, sem contar tentativa. 500 só conta se outro evento do mesmo lote provou a API saudável.
- Recusa do handler (4xx) → `retry` com espera 1, 4, 9… min; na 10ª vira `dead` no banco central (com o corpo) e sai
  do Firebase. Reprocessar: `bin/console webhooks:replay-dead [--provider=] [--since=] [--limit=] [--dry-run]`.
- Orçamento de tempo do lote: `WEBHOOK_BATCH_SECONDS` (25); o que não couber volta como `keep`.
- Um lote nunca roda o mesmo evento em paralelo com outro (trava por faixa de id); o ocupado volta como `keep`.
- Só as rotas públicas de webhook do próprio provedor são remontadas (`GuardedDispatcher`); outra rota vira recusa.
- O worker responde 503 quando algo ficou `keep` e 409 quando o handler recusou: quem chamou repete, com espera
  crescente, até o evento sair do Firebase. Não há varredura.

## Endpoint interno

`POST /webhook/internal/v1/batch`: segredo (`X-Webhook-Worker-Token`) **e** prova de origem. A origem é o IP
(`WEBHOOK_WORKER_ALLOWED_IPS`) ou a identidade do Google (`WEBHOOK_WORKER_SERVICE_ACCOUNT` + `WEBHOOK_WORKER_AUDIENCE`,
cabeçalho `X-Webhook-Worker-Identity`), que dispensa IP fixo. Se os dois estiverem configurados, os dois são exigidos.
Sem o segredo (32+ caracteres) ou sem nenhuma prova de origem, 404. Segredo errado 401, origem errada 403. O IP é o
que a API enxerga (`TRUSTED_PROXIES` se aplica; `X-Forwarded-For` de fora é ignorado).

| Onde | Variáveis |
|---|---|
| API | `WEBHOOKS_CONSUME_ENABLED=1`, `WEBHOOK_WORKER_TOKEN`, `WEBHOOK_WORKER_ALLOWED_IPS` ou `WEBHOOK_WORKER_SERVICE_ACCOUNT` + `WEBHOOK_WORKER_AUDIENCE`; opcionais `WEBHOOK_REPLAY_TARGET` (padrão: o host da própria chamada), `WEBHOOK_BATCH_SECONDS`, `WEBHOOK_CONSOLIDATION_DAYS`, `WEBHOOK_CONSOLIDATION_DEAD_DAYS` |
| Worker | `WEBHOOK_API_URL`, `WEBHOOK_WORKER_TOKEN`, `WEBHOOK_TRIGGER_TOKEN`, `FIRESTORE_PROJECT_<PROVEDOR>` (ou `FIRESTORE_PROJECT`); `FIRESTORE_CREDENTIALS_<PROVEDOR>` só fora do Google; `WEBHOOK_API_AUDIENCE` só no Google |
| Listener (DD) | as do worker e `WEBHOOK_WORKER_URL`; `WEBHOOK_LISTEN_PROVIDER` vem da unidade |
| Cloud Function | `WEBHOOK_WORKER_URL` (parâmetro), `WEBHOOK_TRIGGER_TOKEN` (secret) |

## Tempo real (WhatsApp, impressão)

Firebase → front, e o front busca o detalhe na API. A coleção `webhooks/` tem o corpo bruto (dados de clientes):
as regras continuam `allow read, write: if false`. O aviso ao front é o que a API publica ao processar (FCM /
coleção de sinais só com IDs), nunca o documento do webhook.

## Recursos do Google (um conjunto por projeto de integração)

1. **Firestore** `(default)`, modo nativo, `southamerica-east1` (não muda depois), regras que negam tudo aos clientes.
2. **Duas contas de serviço por projeto**, com papéis próprios: a que grava (`webhookQueueWriter`: só
   `datastore.entities.create`, usada pelo receptor) e a do worker (`webhookQueueWorker`: ler, listar, atualizar e apagar).
   O Google recebe só a parte pública da chave; a privada nasce no destino.
3. **A partir de 10/01/2027**, com faturamento: um worker no Cloud Run (instância mínima zero, sem IP fixo:
   `WEBHOOK_API_AUDIENCE` no worker e `WEBHOOK_WORKER_SERVICE_ACCOUNT` + `WEBHOOK_WORKER_AUDIENCE` na API) e a função
   `webhookCreated` (`webhook-trigger/`) em cada projeto, com nova tentativa ligada.

### Na DD (provisório, até 10/01/2027)

`/opt/webhook-worker/` com `webhook-worker/` e `webhook-listener/` (`npm ci --omit=dev`); usuário `webhook-worker`, sem
shell; unidades em `webhook-listener/deploy/`; `/etc/webhook-worker/env` e a credencial do Firestore com permissão 600.
O worker só atende em `127.0.0.1:8095`.

Uma unidade por integração (`webhook-listener@ifood`, `@food99`, `@asaas`): credencial, fila, vigia (`deploy/watch.sh`) e
falha próprios. O listener **escuta** o Firestore em vez de consultar: cada evento custa cerca de 2 leituras, contra 1
por consulta vazia. O plano gratuito é por projeto (50 mil leituras/dia) e para de responder quando estoura; o receptor
guarda em disco.

Virada para o Google: publicar worker e funções, parar `webhook-listener@*` e `webhook-worker` na DD, trocar a prova de
origem na API.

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

**Conclusão:** o worker de webhooks é todo acordável (Firebase). O resto ainda **não**: são filas e
rotinas que leem banco e precisam primeiro de endpoints internos na API.

## Redis ou memcache

Não agora: ~0,06 evento/s. O amortecedor é o spool em arquivo do receptor mais o 503 + `Retry-After`.

## Testes

`tests/WebhookReceiver/ReceiverTest.php` (rotas, HMAC por provedor, handshake Meta `GET hub.challenge`),
`ProvidersEndToEndTest.php` (cada provedor: receptor → Firestore → worker → lote da API → handler),
`tests/Service/WebhookWorker/WorkerApiTest.php` (autenticação, lote, API fora, rota não permitida),
`StoredThenExecutedTest.php` (gravar → apagar → executar, retomada, deploy, falha), `ProjectPerIntegrationTest.php`, `webhook-listener/dispatcher.test.js`,
`WebhookConsumerTest.php`, `DeadLetterReplayerTest.php`, `DbalConsolidationStoreTest.php`.
Firestore e handlers nos testes são falsos: **falta a primeira rodada contra o Firestore e a API reais**.
