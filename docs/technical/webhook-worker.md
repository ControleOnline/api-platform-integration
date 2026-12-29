# Webhooks: receptor mínimo → Firebase → worker (arquitetura do Kim, 28/12)

Issue-mãe: api-platform-integration#455. **Receptor único** (decisão do Manager, CON-1755): o receptor-dentro-da-API
de #486/#487–#494 (`WEBHOOK_RECEIVER_MODE`, `webhook:inbox:replay`, `Service/WebhookInbox`, `WebhookReceiverSubscriber`)
foi removido do código; só existe `webhook-receiver/`.

```
provedor ─POST─> webhook.controleonline.com            (Locaweb, PHP puro: webhook-receiver/)
                   └─ grava webhooks/{provedor}/events/{id} no Firestore ─> 200/202 na hora
                        (Firestore fora? grava em disco local e responde 2xx; bin/drain-spool.php reenvia)

worker (sem endereço público)                          (webhooks:consume, a cada minuto)
   lê a fila (1 query em todos os provedores) ─> handler atual (mesmo código, em processo)
      ├─ 2xx  ─> grava webhook_consolidation (banco central) ─> APAGA do Firestore   (fila sempre zerada)
      ├─ API fora (sem resposta, 429, 502/503/504) ─> para a rodada; NÃO conta tentativa (fica na fila)
      ├─ 500 ─> só conta tentativa se a mesma rodada provou a API saudável (outro evento 2xx/4xx)
      └─ recusa do handler (4xx) ─> tentativa+1, espera 1,4,9… min; na 10ª vira `dead`
                  no banco central (com o corpo) e sai do Firestore também
   webhooks:replay-dead [--provider=] [--since=] ─> reprocessa os `dead` a partir do banco central

admin: rotina de manutenção `webhook_consolidation_cleanup` (diária, 03:23)
   apaga a consolidação: processados > 7 dias, mortos > 90 dias

tempo real (WhatsApp oficial, impressão…): webhook → Firestore → o front lê na hora do Firebase
   (o front só avisa/atualiza; o back segue pelo worker, que é a fonte da verdade)
```

## O que existe (flag desligada)

| Peça | Onde |
|---|---|
| (a) Receptor | `webhook-receiver/` — `public/index.php`, `src/Receiver.php`, `Firestore.php` (REST + service account, sem Composer), `Spool.php`. Ligado só com `WEBHOOK_RECEIVER_ENABLED=1`. |
| (b) Consumo | `bin/console webhooks:consume [--provider=] [--limit=] [--dry-run]` → `Service/WebhookWorker/*`. Só roda com `WEBHOOKS_CONSUME_ENABLED=1`. |
| (b') Reprocessar mortos | `bin/console webhooks:replay-dead [--provider=] [--since="2026-12-29 08:00"] [--limit=] [--dry-run]` → `DeadLetterReplayer`. Mesma flag e mesma trava do consumo. |
| (c) Limpeza | `WebhookConsolidationCleanupRoutine` (`MaintenanceRoutineInterface`) + migration que a agenda em `maintenance-routines`. |
| (d) Worker no Google | este documento. |
| (e) Worker separado (VPS, sem banco) | `webhook-worker/` + `POST /webhook/internal/v1/events` (api-community#1086). |

### Receptor
- Provedores/rotas: ifood, food99 (`/webhook/99food`), uber, whatsapp, whatsapp_cloud, github, asaas, clicksign, mercadolivre (mesmas rotas de hoje na API; só o host muda). Qualquer outra rota: 404 sem gravar.
- Assinatura **onde o segredo é global** (`WEBHOOK_SECRET_GITHUB|WHATSAPP|IFOOD|UBER|CLICKSIGN`; o de WhatsApp vale só para `/webhook/whatsapp-cloud`): HMAC-SHA256 do corpo; inválida → 401 e **não grava**. Onde o segredo é por tenant (token do Asaas, chaves de iFood/Uber no banco do tenant) e no Mercado Livre/99Food o receptor não tem como validar: grava `signature=unchecked` e o handler real valida no worker (evento inválido falha, vira `dead`, nunca é processado).
- Mesmo corpo reenviado = mesmo documento (id = sha256 de provedor+método+rota+query+corpo).
- Se o Firestore não gravar: com `WEBHOOK_SPOOL_DIR` grava em arquivo (2xx); sem ele, 503 + `Retry-After` (o provedor reenvia).
- Handshake da Meta (`GET /webhook/whatsapp` ou `/webhook/whatsapp-cloud` `?hub.mode=subscribe&hub.verify_token=…&hub.challenge=…`) devolve o `hub.challenge` quando o token confere com `WHATSAPP_CLOUD_VERIFY_TOKEN` (o mesmo valor da API hoje; `WHATSAPP_VERIFY_TOKEN` também aceito), 403 se não confere, 404 sem token configurado.

Rotas (iguais à tabela da virada nos consoles, CON-1757; só o host muda):

| Provedor | Rota | Resposta | Assinatura no receptor |
|---|---|---|---|
| iFood | `POST /webhook/ifood` | 202 | `X-IFood-Signature` (hex) com `WEBHOOK_SECRET_IFOOD` |
| 99Food | `POST /webhook/99food` | 200 | no handler (worker) |
| Mercado Livre | `POST /oauth/mercadolivre/notifications` e `/{appDomain}/oauth/mercadolivre/notifications` | 200 | no handler |
| Uber | `POST /webhook/uber` | 200 | `X-Uber-Signature` (hex) com `WEBHOOK_SECRET_UBER` |
| WhatsApp (gateway autenticado) | `POST /webhook/whatsapp` → provedor `whatsapp` (+ `GET` handshake) | 200 | no handler (rota autenticada, sem assinatura da Meta) |
| WhatsApp Cloud / Meta | `POST /webhook/whatsapp-cloud` → provedor `whatsapp_cloud` (+ `GET` handshake) | 200 | `X-Hub-Signature-256` (`sha256=`) com `WEBHOOK_SECRET_WHATSAPP` (app secret da Meta) |
| GitHub | `POST /webhook/github`, `/github/webhook`, `/oauth/github/notifications` | 200 | `X-Hub-Signature-256` (`sha256=`) com `WEBHOOK_SECRET_GITHUB` |
| Asaas | `POST /webhook/asaas/return/{id}` | 202 | `asaas-access-token` validado no handler |
| Clicksign | `POST /webhook/clicksign` | 200 | `Content-Hmac` (`sha256=`) com `WEBHOOK_SECRET_CLICKSIGN` |

### Worker (`webhooks:consume`)
- **Queda da API não mata evento** (recusa do QA na #486): sem resposta/429/502/503/504 interrompe a rodada sem contar tentativa; 500 só conta quando outro evento da mesma rodada respondeu (API saudável). API fora por qualquer tempo → eventos continuam na fila com `attempts` intacto e são processados quando ela volta (teste `testApiDownForMoreRoundsThanTheLimitKeepsEventsQueued`).
- Idempotente: grava a consolidação **antes** de apagar do Firestore, com UNIQUE(provedor, id do evento). Queda entre os dois passos só repete o `delete`; o evento nunca é processado duas vezes.
- Processa com o handler de hoje, em processo (`KernelWebhookDispatcher`: remonta a requisição com corpo e cabeçalhos originais, assinatura inclusa, no host de `WEBHOOK_REPLAY_TARGET`). Quem captura (Mercado Livre, GitHub) grava a linha `integration` do tenant como `WebhookCaptureService::capture` faz hoje, e o Messenger chama `integrate`. `WEBHOOK_CONSUME_MODE=http` faz o mesmo por HTTP para a API.
- Entre eventos volta ao banco central (`switchBackToOriginalDatabase`) e limpa o EntityManager.
- Trava de arquivo (um por vez no host); em mais de um host, a idempotência cobre.
- Variáveis: `WEBHOOKS_CONSUME_ENABLED`, `WEBHOOK_FIRESTORE_PROJECT`, `WEBHOOK_FIRESTORE_CREDENTIALS`, `WEBHOOK_FIRESTORE_DATABASE` (opcional), `WEBHOOK_REPLAY_TARGET`, `WEBHOOK_CONSOLIDATION_DAYS` (7), `WEBHOOK_CONSOLIDATION_DEAD_DAYS` (90).
- A tabela `webhook_consolidation` (banco central) é criada no primeiro uso.
- `webhooks:replay-dead`: lê `status='dead'` (filtro `--provider` e `--since` pela hora de recebimento, UTC), envia ao handler atual; 2xx → `done` (payload apagado); API fora → para sem tocar; outra falha → continua `dead` com tentativa+1 e o novo erro. Sai com código 1 se a API estava fora.
- Testes: `tests/WebhookReceiver/ReceiverTest.php` (rotas da CON-1757, HMAC por provedor, handshake Meta), `tests/WebhookReceiver/ProvidersEndToEndTest.php` (receptor → fila → `webhooks:consume` → handler por provedor, com assinatura conferida byte a byte no handler), `tests/Service/WebhookWorker/WebhookConsumerTest.php`, `DeadLetterReplayerTest.php`, `DbalConsolidationStoreTest.php` (SQLite).
- **Ainda não exercitado contra Firestore real nem contra os handlers reais**: os testes usam filas/stores em memória, SQLite e um kernel falso que reproduz o contrato de cada handler. Primeira rodada em dev: `--dry-run`, depois `--provider=github --limit=5`.

## Worker separado (api-community#1086, Luiz 29/12 00:16–00:44)

`webhook-worker/` é o serviço separado do worker: roda no VPS Locaweb, **sem credencial de banco**, e chama a
API em lote. Mesmo `WebhookConsumer`, um só caminho de código:

```
Firestore ──gatilho do Firebase (POST /run assinado) / cron de conferência──> webhook-worker (VPS)
   webhook-worker: lê a fila, pula back-off ──POST /webhook/internal/v1/events (lote ≤ 50, HMAC)──> API
   API: WebhookBatchProcessor = WebhookConsumer(BatchWebhookQueue) → handler, consolidação, dead
   <── {result, operations: delete | markFailed} ── webhook-worker aplica no Firestore
```

- Contrato v1: docblock de `WebhookBatchProcessor`. Assinatura: `WorkerSignature` (`X-Worker-Timestamp` +
  `X-Worker-Signature: sha256=hmac(segredo, "ts.corpo")`, janela de 5 min). Rota 404 sem
  `WEBHOOK_WORKER_API_SECRET` (≥ 32 caracteres).
- `webhooks:consume` (na API) e o worker separado **não rodam juntos**: liga um, desliga o outro
  (`WEBHOOKS_CONSUME_ENABLED`).
- O que entrou no serviço e por quê, configuração, passos no VPS e medição de consumo:
  `webhook-worker/README.md`. Relatório: `php webhook-worker/bin/metrics-report.php <metrics.jsonl>`.

## Passos para pôr no ar (credenciais e recursos — nada disto foi criado)

1. **Firebase/GCP (CTO ou Kim)** — projeto `controleonline-integrations`: ativar Firestore em modo nativo (a **região não muda depois**: preferir `southamerica-east1` se o worker ficar no Brasil), regras `allow read, write: if false;`, conta de cobrança (plano Blaze com alerta de orçamento de US$ 5; a cota gratuita diária continua valendo).
2. **Duas service accounts** no projeto, chaves JSON no TeamPass:
   - `webhook-writer` (receptor): papel customizado só com `datastore.entities.create` (não consegue ler nem apagar);
   - `webhook-worker` (worker): `Cloud Datastore User`.
3. **Locaweb** (site webhook.controleonline.com): docroot = `webhook-receiver/public`; PHP ≥ 8.1 com curl e openssl; colocar a chave do `webhook-writer` e um `config.php` (ver `src/bootstrap.php`) **fora** do docroot, modo 0600; `WEBHOOK_SPOOL_DIR` fora do docroot; cron de 1 min `php bin/drain-spool.php`; por último `WEBHOOK_RECEIVER_ENABLED=1`. Teste: `curl -i -X POST https://webhook.controleonline.com/webhook/uber -d '{}'` → 200 + `id`, e o documento aparece em `webhooks/uber/events`.
4. **Worker**: variáveis acima + `WEBHOOKS_CONSUME_ENABLED=1`; agendar `bin/console webhooks:consume` a cada minuto (cron do host ou Cloud Scheduler).
5. **Em paralelo** (sem perder evento): provedor com URL antiga e nova; `--dry-run` compara a fila; conferir `webhook_consolidation`.
6. **Virada** (CTO): DNS do `webhook.` para a Locaweb, URLs nos consoles (tabela da #455), `WEBHOOK_SECRET_*`.

## Worker no Google: desenho e custo

Premissa: o mesmo código roda em qualquer lugar; Luiz decidiu (29/12 00:16, api-community#1086) medir primeiro no VPS Locaweb. Volume de 23/12: ~5,3 mil eventos/dia (iFood ~4 mil, GitHub ~950, Mercado Livre ~390, Asaas 1) = 0,06/s médio. Valores abaixo são estimativas de lista; conferir na calculadora do Google antes de contratar.

**Firestore.** Por evento: 1 gravação (receptor) + 1 leitura + 1 exclusão; sondagem vazia = 1 leitura/min (1.440/dia) porque uma query de *collection group* cobre todos os provedores. Hoje: ~5,3 mil gravações (27% de 20 mil), ~5,3 mil exclusões (27% de 20 mil), ~6,8 mil leituras (14% de 50 mil). A cota grátis acaba em ~3,7× o volume atual (gravações). Acima disso, preço de lista aproximado US$ 0,18/100 mil gravações, 0,06/100 mil leituras, 0,02/100 mil exclusões: 10× o volume atual custa ~US$ 2/mês.

| Opção | Custo mensal estimado | Observações |
|---|---|---|
| **A. Cloud Run Job + Cloud Scheduler** (1/min) | Computação ~US$ 0 (≈43 mil execuções × ~6 s × 0,5 vCPU ≈ 130 mil vCPU-s, abaixo dos 240 mil grátis); Scheduler: 3 jobs grátis, US$ 0,10 por job extra (≈ US$ 1 com as 13 rotinas); Artifact Registry ~US$ 0,1. **Mas** o banco (Locaweb) exige IP fixo de saída: VPC + Cloud NAT + IP estático ≈ **US$ 5–20**. | Sem servidor para cuidar. Só vale se os bancos aceitarem conexão sem IP fixo (ex.: tenants em Supabase/Cloud SQL). |
| **B. VM Compute Engine** `e2-small` (2 GB), cron/systemd | ~US$ 13–20 (São Paulo mais caro); `e2-micro` (1 GB) é grátis só nas regiões dos EUA, com latência alta até o banco no Brasil. IP estático grátis enquanto anexado. | Mais simples para o banco (IP fixo), roda as 13 rotinas e o `webhooks:consume`. Precisa de patch/monitor. |
| **C. VPS Locaweb atual** (ordem de 29/12) | US$ 0 extra | Medir CPU/memória/tempo por rodada; decidir depois. |

Recomendação: C agora, B se for ao Google (A só com banco acessível sem IP fixo). Região: onde estiver o banco, para não pagar latência por consulta.

## Redis ou memcache? (opinião)

**Não agora; o Firebase basta.**
- **Carga:** 0,06 evento/s médio. Um pico de 100× (6/s) é trivial para o Firestore (milhares de gravações/s por banco; cada evento é um documento novo, sem contenção) e para a Locaweb (a chamada ao Firestore leva ~100–200 ms). O limite que importa é a cota grátis (20 mil gravações/dia ≈ 3,7× hoje), resolvida com Blaze + alerta de orçamento (centavos), não com cache.
- **Hospedagem compartilhada:** a Locaweb compartilhada não roda daemon de Redis/memcached que o site alcance (confirmar com o painel); teria de ser outro servidor — outro ponto de falha no único componente que não pode cair.
- **Memcache perde dado** ao reiniciar; como amortecedor de webhook é pior que nada. **Redis** só amortece sem perder com persistência (AOF) e alguém para cuidar dele: mais um servidor para ganhar nada que o Firestore (replicado, durável) já dá.
- **O amortecedor que faltava** é local e de graça: o spool em arquivo do receptor (Firestore ou rede fora → grava em disco, responde 2xx, `drain-spool` reenvia) e o 503 + `Retry-After` quando nem o disco grava (iFood, Meta, ML reenviam).
- **Quando reavaliar:** > ~50 eventos/s sustentados, ou latência do worker por rodada acima de ~30 s por falta de CPU. Mesmo então o primeiro passo é mais workers/`--limit`, não cache. Redis tem lugar no lado da API (cache de segredos, trava distribuída entre vários workers), não no webhook.
