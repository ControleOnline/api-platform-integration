# webhook-worker

Serviço separado do worker de webhooks (api-community#1086, mãe api-platform-integration#455). Roda no
VPS Locaweb atual. Lê a fila do Firestore gravada por `webhook-receiver/`, manda os eventos completos em
lote para a API e aplica no Firestore o que a API responder. **Não conecta em banco nenhum** e não tem
credencial de banco de tenant (decisão do Luiz, 29/12 00:44): quem grava no banco certo é a API.

```
receptor ─> Firestore webhooks/{provedor}/events/{id}
              │  (função do Firebase no documento criado: firebase-trigger/)
              └─POST /run assinado─> webhook-worker (VPS)          ← também cron espaçado de conferência
                                       lê a fila (1 query), pula quem está em back-off
                                       └─POST /webhook/internal/v1/events (lote ≤ 50, HMAC)─> API
                                                                    WebhookConsumer de sempre (handler,
                                                                    consolidação, dead), devolve operações
                                       <─ {result, operations: delete | markFailed}
                                       aplica no Firestore (apaga / conta tentativa)
```

## O "fork enxuto": o que entrou e por quê

A api-community carrega ~30 módulos `controleonline/*`, Doctrine, API Platform, Messenger, Twig, NF-e etc.
O worker não precisa de nada disso porque a regra de negócio fica na API. Entrou só o seguinte:

| Entrou | De onde | Por quê |
|---|---|---|
| `WebhookQueue` + `FirestoreWebhookQueue` + `FirestoreFields` | `controleonline/integration` (`src/Service/WebhookWorker`) | ler a fila, apagar e contar tentativa no Firestore (o mesmo código de `webhooks:consume`) |
| `WebhookConsumer::isDue` | idem | não mandar para a API evento que ainda está esperando o back-off (1, 4, 9… min) |
| `DispatchOutcome` | idem | mesma regra de "API fora não é tentativa" (0/429/502/503/504) |
| `WorkerSignature` | idem | HMAC worker → API e gatilho do Firebase → worker |
| `WebhookBatchProcessor` (só as constantes do contrato) | idem | versão e tamanho máximo do lote |
| `WorkerEnv` | idem | ler o ambiente como o resto do worker |
| `guzzlehttp/guzzle` | Composer | HTTP para Firestore e API |
| `google/auth` | Composer | token da service account `webhook-worker` do Firestore |

Ficou de fora (e por quê): Symfony/kernel, Doctrine/DBAL e qualquer driver de banco, `DbalConsolidationStore`,
`KernelWebhookDispatcher`, handlers dos provedores, Messenger, os demais módulos. As classes vêm direto de
`../src/Service/WebhookWorker` pelo autoload do `composer.json` desta pasta, sem cópia: uma correção no
consumo vale para os dois lados. O CI falha se aparecer `Doctrine`, `PDO`, `mysqli`, `DATABASE_URL` ou
`EntityManager` aqui dentro.

## Do lado da API

`POST /webhook/internal/v1/events` (`Controller/Webhook/WorkerBatchController` → `WebhookBatchProcessor`):
roda o **mesmo** `WebhookConsumer` de `webhooks:consume` sobre o lote (`BatchWebhookQueue`), com o handler
atual, a consolidação no banco central (UNIQUE provedor+id) e os `dead`. Contrato v1 no docblock de
`WebhookBatchProcessor`; mudança incompatível vira `/v2`. Sem `WEBHOOK_WORKER_API_SECRET` (≥ 32 caracteres)
a rota responde 404. O receptor nunca grava essa rota (rota desconhecida = 404 lá).

## Garantias

- **Uma execução por evento**: a API consolida antes de mandar apagar; resposta perdida no caminho → no
  próximo lote a API acha a consolidação e só manda apagar (teste `testSecondDeliveryOfTheSameEventIsNeverProcessedTwice`).
- **Falha reabre a mesma**: recusa do handler vira `markFailed` (tentativa+1, back-off); na 10ª vira `dead`
  no banco central (reprocessável com `webhooks:replay-dead` na API).
- **API fora não mata evento**: sem resposta/5xx/429 no lote, ou handler fora dentro da API, a rodada para e
  nada é tocado.
- Uma rodada por vez no host (`flock`); cron e gatilho dividem a mesma trava. Se o gatilho chega com uma
  rodada em andamento, responde `busy` e o evento sai na próxima rodada (gatilho seguinte ou cron).

## Configuração

Ambiente ou `config.php` **fora do docroot** (`webhook-worker/config.php`, modo 0600; ver `src/bootstrap.php`):

| Variável | Valor |
|---|---|
| `WEBHOOKS_CONSUME_ENABLED` | `1` para rodar |
| `WORKER_API_URL` | `https://api.controleonline.com` |
| `WEBHOOK_WORKER_API_SECRET` | igual ao da API, ≥ 32 caracteres (TeamPass) |
| `WORKER_TRIGGER_SECRET` | segredo do gatilho do Firebase, ≥ 32 caracteres (TeamPass + secret da função) |
| `WEBHOOK_FIRESTORE_PROJECT` / `WEBHOOK_FIRESTORE_CREDENTIALS` / `WEBHOOK_FIRESTORE_DATABASE` | projeto, caminho do JSON da service account `webhook-worker` (fora do docroot), banco (opcional) |
| `WORKER_BATCH_SIZE` | eventos por chamada (20; máx. 50) |
| `WORKER_API_TIMEOUT` | segundos por chamada (240) |
| `WORKER_METRICS_LOG` | arquivo JSONL com o consumo de cada rodada |

Na API: `WEBHOOK_WORKER_API_SECRET` (mesmo valor) e, se o host dos handlers for outro, `WEBHOOK_REPLAY_TARGET`.
`WEBHOOK_CONSUME_MODE=http` faz a API chamar os handlers por HTTP em vez de no mesmo processo.

## Pôr no ar no VPS (DevOps, depois de QA + Security)

1. Checkout deste repositório; `cd webhook-worker && composer install --no-dev`.
2. `config.php` (0600) e a chave do Firestore fora de `public/`.
3. Site/vhost com docroot `webhook-worker/public` (HTTPS) só para o gatilho; `GET /health` → 200.
4. Cron de conferência: `*/10 * * * * php /caminho/webhook-worker/bin/consume.php >> /var/log/webhook-worker.log 2>&1`.
5. Função do Firebase: `firebase-trigger/` (`WORKER_TRIGGER_URL=https://<host>/run`, secret `WORKER_TRIGGER_SECRET`).
6. Primeira rodada: `php bin/consume.php --dry-run`, depois `--provider=github --limit=5`.
7. Com o webhooks:consume da API desligado (`WEBHOOKS_CONSUME_ENABLED` vazio no host da API), ligar aqui.

## Medir o consumo

Cada rodada grava uma linha em `WORKER_METRICS_LOG`: tempo de parede, CPU user/sys, memória de pico, eventos
(lidos, enviados, processados, falhas, mortos, em back-off) e tráfego por destino (`firestore`, `api`:
requisições, bytes e tempo). O relatório para a issue:

```
php bin/metrics-report.php /var/log/webhook-worker/metrics.jsonl --since=2026-12-30T00:00:00Z
```

sai em Markdown: rodadas por gatilho, eventos/hora (média e pico) e /dia, tempo/CPU/memória (média, p95, pico),
custo por evento e tráfego projetado por dia. O processamento pesado (handler + banco) é medido do lado da API
(tempo do destino `api` = lotes processados na API, handler + banco).
