// Firebase trigger of the separate webhook worker (api-community#1086, Luiz 29/12 00:35):
// on each event written by webhook-receiver/ in webhooks/{provider}/events/{id}, call the worker on
// the VPS (POST /run) signed like another webhook. Only the provider goes in the body: the worker
// reads the event from Firestore itself, so no webhook content leaves through this call.
// Not deployed yet (DevOps, after QA + Security): see ../README.md.
const crypto = require('node:crypto');
const { onDocumentCreated } = require('firebase-functions/v2/firestore');
const { defineSecret, defineString } = require('firebase-functions/params');

const workerUrl = defineString('WORKER_TRIGGER_URL'); // e.g. https://worker.example/run
const triggerSecret = defineSecret('WORKER_TRIGGER_SECRET');

exports.wakeWebhookWorker = onDocumentCreated(
  { document: 'webhooks/{provider}/events/{id}', secrets: [triggerSecret], retry: false, timeoutSeconds: 60 },
  async (event) => {
    const body = JSON.stringify({ provider: event.params.provider });
    const timestamp = String(Math.floor(Date.now() / 1000));
    const signature = 'sha256=' + crypto.createHmac('sha256', triggerSecret.value()).update(`${timestamp}.${body}`).digest('hex');
    try {
      const response = await fetch(workerUrl.value(), {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', 'X-Worker-Timestamp': timestamp, 'X-Worker-Signature': signature },
        body,
        signal: AbortSignal.timeout(55000),
      });
      console.log('worker', response.status, event.params.provider, event.params.id);
    } catch (error) {
      // The event stays in Firestore: the worker cron (reconciliation) picks it up.
      console.warn('worker unreachable', event.params.provider, event.params.id, String(error));
    }
  },
);
