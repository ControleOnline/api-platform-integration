# webhook-receiver

Receptor mínimo de webhook.controleonline.com (api-platform-integration#455), para hospedagem compartilhada
(Locaweb): PHP ≥ 8.1 com curl e openssl, sem framework, sem Composer, sem banco. Só recebe e grava no
Firestore (`webhooks/{provedor}/events/{id}`). Todo o resto é do worker (`bin/console webhooks:consume`).

- `public/` é o docroot (`.htaccess` manda tudo para `index.php`). Nada além de `public/` pode ficar no docroot.
- Configuração: variáveis de ambiente ou `config.php` fora do docroot (veja `src/bootstrap.php`).
- Cron de 1 min: `php bin/drain-spool.php` (só se usar `WEBHOOK_SPOOL_DIR`).
- Passos completos e política de assinatura: `docs/technical/webhook-worker.md`.
- Testes: `tests/WebhookReceiver/ReceiverTest.php`.
