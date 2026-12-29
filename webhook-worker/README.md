# webhook-worker

Worker dos webhooks (api-platform-integration#455). PHP puro, sem Composer e **sem credencial de banco**: lê o
Firestore, manda os eventos em lote para `POST {API}/webhook/internal/v1/batch` e apaga do Firebase o que a API
confirmou. Roda no Cloud Run (`Dockerfile`) ou em qualquer host com PHP 8.1+ (curl, openssl, mbstring).

- `POST /run` (cabeçalho `X-Webhook-Trigger-Token`): chamado pela Cloud Function (`webhook-trigger/`) com
  `{"provider","id"}`, ou pelo agendador sem corpo (esvazia a fila).
- `php bin/consume.php [--dry-run]`: o mesmo, por linha de comando.
- Variáveis em `src/bootstrap.php`. Publicação e recursos: `docs/technical/webhook-worker.md`.
