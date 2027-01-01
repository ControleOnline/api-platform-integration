# Publicação do receptor na Locaweb (webhook.controleonline.com)

O receptor só recebe e grava no Firebase. Não tem banco, não chama a API, não usa Composer.

## 1. Pacote

```sh
sh scripts/package-webhook-receiver.sh /tmp/webhook-receiver.tar.gz
```

| No pacote | Vai para | Docroot? |
|---|---|---|
| `public_html/index.php` (chama o receptor) e `public_html/.htaccess` | docroot do site (`public_html/`) | sim |
| `webhook-receiver/` (`src/`, `bin/`, `public/`) | pasta irmã do docroot | **não** |
| `config.example.php` | copiar para `config.php`, ao lado de `webhook-receiver/` | **não** |

```
<home do site>/
├── public_html/            ← docroot: só index.php e .htaccess
├── webhook-receiver/
├── config.php              ← chmod 600
├── secrets/{ifood,food99,asaas,webhook-writer}.json   ← chmod 600 (pasta 700), um por projeto
└── spool/                  ← chmod 700 (criada sozinha se o PHP puder)
```

Se o painel não deixar gravar acima do docroot, **parar**: chave e `config.php` não podem ficar em `public_html`.

## 2. Requisitos do site

PHP 8.1 ou mais novo com `curl`, `openssl` e `mbstring`; Apache com `mod_rewrite` e `AllowOverride` (o `.htaccess`
manda toda rota para o `index.php` e repassa o cabeçalho `Authorization`); saída HTTPS para `googleapis.com`;
certificado TLS válido para o host; cron de 1 minuto.

## 3. Config

Preencher `config.php` (chaves em `webhook-receiver/src/bootstrap.php`). `WHATSAPP_CLOUD_VERIFY_TOKEN` = o mesmo da
API (senão o console da Meta recusa o handshake). Começar com `WEBHOOK_RECEIVER_ENABLED = '0'` (responde 503).

## 4. Cron de drenagem

```
* * * * * php <home do site>/webhook-receiver/bin/drain-spool.php
```

Reenvia ao Firestore o que foi para o disco quando o Firestore não respondeu. Sem pendência, não faz nada. Se o
painel usa outro `config.php`, exportar `WEBHOOK_RECEIVER_CONFIG` no cron.

## 5. Teste antes da virada (pelo IP/URL temporária do site, sem mudar DNS)

1. `WEBHOOK_RECEIVER_ENABLED = '1'`.
2. `GET /health` → 200 `{"ok":true}`.
3. `GET /webhook/whatsapp-cloud?hub.mode=subscribe&hub.verify_token=<token>&hub.challenge=123` → 200 `123`.
4. `POST /webhook/github` com corpo `{"zen":"teste"}` **sem** `X-Hub-Signature-256` → 401 (com `WEBHOOK_SECRET_GITHUB`
   definido) ou 503 (sem ele); nos dois casos nada aparece em `webhooks/github/events` (#492).
5. `POST /webhook/github` com o mesmo corpo e `X-Hub-Signature-256: sha256=<HMAC-SHA256 do corpo com WEBHOOK_SECRET_GITHUB>`
   → 200 + `id`, **sem** `"spooled": true`; o documento aparece em `webhooks/github/events`. `spooled` = o Firestore
   não aceitou. O mesmo valor de `WEBHOOK_SECRET_GITHUB` tem de estar na API (o handler confere de novo).
6. `ls spool/` vazio.

## 6. Ordem da virada

1. API publicada com o endpoint interno e as variáveis (`docs/technical/webhook-worker.md`), incluindo
   `WEBHOOK_SECRET_GITHUB` (sem ele a API responde 503 ao GitHub; assinatura errada, 401).
2. Firestore, contas de serviço, worker e listener de cada integração no ar; testar com o documento assinado do
   passo 5 da seção anterior: o handler confere o HMAC de novo, aceita, e o evento é apagado do Firebase e consolidado.
   Se o segredo da API for diferente do receptor, o handler responde 401: vira `retry` e depois `dead`.
3. Só então o DNS de `webhook.` passa para a Locaweb (hoje é proxy da API no VPS; TTL baixo antes).
4. Acompanhar `webhooks/*/events` (tem de ficar perto de zero) e a tabela `webhook_consolidation`.

**Voltar atrás:** apontar o DNS de volta para o VPS (proxy). O que já está no Firebase continua sendo processado.

**Atenção:** o receptor não serve `/webhook/health/ifood` nem `/webhook/health/99food` (são da API). Antes da
virada, o monitor (C3PO) que usar esse endereço no host `webhook.` precisa apontar para `api.controleonline.com`.
Também só existem no receptor as rotas dos provedores do bloco; `/webhook/N8N` e
`/integrations/trello/webhook` passam a responder 404 nesse host: conferir se alguém os usa por ele.

## Base das URLs geradas pela API (#648)

No host de webhook o padrão é `https://webhook.controleonline.com/{provedor}` (o fork webhook-community aceita a URL
curta e a grava como `/webhook/...`). Em outro host (API de dev/staging) a URL gerada continua `/webhook/...`.

Notificação do Mercado Livre, registro do Asaas e callback de transcrição usam `WEBHOOK_BASE_URL`; sem a variável,
a API de produção usa `https://webhook.controleonline.com` e os demais ambientes o próprio host.
`/webhook/transcription` (api-whisper) é aceito pelo receptor; com `WHISPER_CALLBACK_TOKEN` no `config.php` o token é
conferido na entrada.
