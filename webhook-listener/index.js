/**
 * Provisional caller of the webhook worker outside Google (api-platform-integration#455): listens to
 * webhooks/{provider}/events in Firestore and calls the local worker. On Google the same call is made by
 * webhook-trigger/; to switch, stop this service.
 *
 * A listener is billed 1 read per event, not per poll: the free plan (50 thousand reads a day) stops
 * answering when it runs out. Any failure of the listener ends the process and systemd starts it again;
 * the first snapshot brings everything that is still queued.
 */
import { Firestore } from '@google-cloud/firestore';
import { Dispatcher } from './dispatcher.js';

const need = (name) => {
  const value = (process.env[name] ?? '').trim();
  if (value === '') throw new Error(`${name} is not set`);
  return value;
};
const url = `${need('WEBHOOK_WORKER_URL').replace(/\/+$/, '')}/run`;
const token = need('WEBHOOK_TRIGGER_TOKEN');
const sweepMs = Number(process.env.WEBHOOK_SWEEP_SECONDS || 600) * 1000;

const post = async (event) => {
  const response = await fetch(url, {
    method: 'POST',
    headers: { 'content-type': 'application/json', 'x-webhook-trigger-token': token },
    body: event ? JSON.stringify(event) : '',
    signal: AbortSignal.timeout(event ? 110_000 : 290_000),
  });
  await response.arrayBuffer();
  return response.status;
};

const dispatcher = new Dispatcher({ call: post });
const firestore = new Firestore({ projectId: need('FIRESTORE_PROJECT'), keyFilename: need('FIRESTORE_CREDENTIALS') });

firestore.collectionGroup('events').select('attempts').onSnapshot(
  (snapshot) => {
    for (const change of snapshot.docChanges()) {
      const [root, provider, , id] = change.doc.ref.path.split('/');
      // An event that already failed waits for its back-off: the sweep takes it.
      if (change.type === 'added' && root === 'webhooks' && !(change.doc.get('attempts') > 0)) {
        dispatcher.add(provider, id);
      }
    }
  },
  (error) => {
    console.error(`listener stopped: ${error.code ?? ''} ${error.message}`);
    process.exit(1);
  },
);

const sweep = async () => {
  try {
    const status = await post(null);
    if (status !== 200) console.error(`sweep HTTP ${status}`);
  } catch (error) {
    console.error(`sweep failed: ${error.message}`);
  }
  setTimeout(sweep, sweepMs);
};
setTimeout(sweep, sweepMs);
console.log('listening');
