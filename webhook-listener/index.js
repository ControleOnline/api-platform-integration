/**
 * Provisional caller of the webhook worker outside Google (api-platform-integration#455). One process per
 * integration, each with its own Firebase project (webhook-listener@ifood, @food99, @asaas...): it listens to
 * webhooks/{provider}/events and calls the local worker. If one stops, the others do not notice. On Google the
 * same call is made by webhook-trigger/; to switch, stop these services.
 *
 * A listener is billed 1 read per event, not per poll: the free plan (50 thousand reads a day, per project)
 * stops answering when it runs out. Nothing is scheduled: an event is tried again until it leaves Firebase, and
 * when the listener fails the process ends, systemd starts it again and the first snapshot brings everything
 * that is still queued.
 */
import { readFileSync, writeFileSync } from 'node:fs';
import { Firestore } from '@google-cloud/firestore';
import { Dispatcher } from './dispatcher.js';

const need = (name) => {
  const value = (process.env[name] ?? '').trim();
  if (value === '') throw new Error(`${name} is not set`);
  return value;
};
/** "" = the project of the providers without one of their own. */
const provider = (process.env.WEBHOOK_LISTEN_PROVIDER ?? '').trim();
const suffix = provider === '' ? '' : `_${provider.toUpperCase()}`;
const keyFilename = need(`FIRESTORE_CREDENTIALS${suffix}`);
const projectId = need(`FIRESTORE_PROJECT${suffix}`);
if (JSON.parse(readFileSync(keyFilename, 'utf8')).project_id !== projectId) {
  throw new Error(`FIRESTORE_CREDENTIALS${suffix} is not of the project ${projectId}`);
}
const url = `${need('WEBHOOK_WORKER_URL').replace(/\/+$/, '')}/run`;
const token = need('WEBHOOK_TRIGGER_TOKEN');
const stateFile = process.env.WEBHOOK_STATE_FILE ?? '';

const post = async (event, timeout) => {
  const response = await fetch(url, {
    method: 'POST',
    headers: { 'content-type': 'application/json', 'x-webhook-trigger-token': token },
    body: JSON.stringify(event),
    signal: AbortSignal.timeout(timeout),
  });
  await response.arrayBuffer();
  return response.status;
};

const dispatcher = new Dispatcher({ call: (event) => post(event, 110_000) });
const firestore = new Firestore({ projectId, keyFilename });

/** Read by the watchdog (deploy/watch.sh): when it last worked and how old the oldest waiting event is. */
const writeState = () => {
  if (stateFile === '') return;
  writeFileSync(stateFile, JSON.stringify({ project: projectId, at: Date.now(), pending: dispatcher.pending, oldestMs: dispatcher.oldestMs }));
};

firestore.collectionGroup('events').onSnapshot(
  (snapshot) => {
    for (const change of snapshot.docChanges()) {
      const [root, from, , id] = change.doc.ref.path.split('/');
      if (change.type === 'added' && root === 'webhooks') dispatcher.add(from, id);
    }
    writeState();
  },
  (error) => {
    console.error(`listener stopped: ${error.code ?? ''} ${error.message}`);
    process.exit(1);
  },
);

setInterval(writeState, 60_000);
console.log(`listening ${projectId}`);
