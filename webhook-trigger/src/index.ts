import { defineSecret, defineString } from 'firebase-functions/params';
import { onDocumentCreated } from 'firebase-functions/v2/firestore';

// api-platform-integration#455: Firebase calls the worker, like a webhook, when an event arrives.
// Only the provider and the id are sent; the worker reads the document itself.
const workerUrl = defineString('WEBHOOK_WORKER_URL');
const triggerToken = defineSecret('WEBHOOK_TRIGGER_TOKEN');

/** Past this age the safety sweep of the scheduler takes over: stop retrying. */
const GIVE_UP_AFTER_MS = 60 * 60 * 1000;

export const webhookCreated = onDocumentCreated(
  {
    document: 'webhooks/{provider}/events/{id}',
    region: 'southamerica-east1',
    secrets: [triggerToken],
    retry: true,
    maxInstances: 5,
    timeoutSeconds: 120,
  },
  async (event) => {
    if (Date.now() - Date.parse(event.time) > GIVE_UP_AFTER_MS) {
      return;
    }
    const response = await fetch(`${workerUrl.value().replace(/\/+$/, '')}/run`, {
      method: 'POST',
      headers: {
        'content-type': 'application/json',
        'x-webhook-trigger-token': triggerToken.value(),
      },
      body: JSON.stringify({ provider: event.params.provider, id: event.params.id }),
      signal: AbortSignal.timeout(100_000),
    });
    if (!response.ok) {
      // Throwing makes Firebase deliver the event again, with back-off.
      throw new Error(`worker answered HTTP ${response.status}`);
    }
  },
);
