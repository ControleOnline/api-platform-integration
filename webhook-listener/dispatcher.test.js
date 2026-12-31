import assert from 'node:assert/strict';
import { test } from 'node:test';
import { Dispatcher } from './dispatcher.js';

const settle = () => new Promise((r) => setTimeout(r, 20));
const make = (answers, extra = {}) => {
  const calls = [];
  const waits = [];
  const dispatcher = new Dispatcher({
    call: async (event) => {
      calls.push(event);
      const answer = answers.shift() ?? 200;
      if (answer === 'down') throw new Error('ECONNREFUSED');
      return answer;
    },
    wait: async (s) => void waits.push(s),
    log: () => {},
    ...extra,
  });
  return { dispatcher, calls, waits };
};

test('announces provider and id only, once', async () => {
  const { dispatcher, calls } = make([]);
  dispatcher.add('ifood', 'a');
  dispatcher.add('ifood', 'a');
  await settle();
  assert.deepEqual(calls, [{ provider: 'ifood', id: 'a' }]);
  assert.equal(dispatcher.pending, 0);
});

test('worker or API down: tries again with growing waits', async () => {
  const { dispatcher, calls, waits } = make(['down', 503, 200]);
  dispatcher.add('ifood', 'a');
  await settle();
  assert.equal(calls.length, 3);
  assert.deepEqual(waits, [2, 5]);
});

test('gives up after the last wait and accepts the event again later', async () => {
  const { dispatcher, calls } = make([503, 503, 200], { delays: [1] });
  dispatcher.add('ifood', 'a');
  await settle();
  assert.equal(calls.length, 2);
  dispatcher.add('ifood', 'a');
  await settle();
  assert.equal(calls.length, 3);
});

test('respects the concurrency', async () => {
  let now = 0;
  let peak = 0;
  const dispatcher = new Dispatcher({
    call: async () => {
      peak = Math.max(peak, ++now);
      await new Promise((r) => setTimeout(r, 2));
      now--;
      return 200;
    },
    log: () => {},
  });
  for (let i = 0; i < 6; i++) dispatcher.add('github', `e${i}`);
  await new Promise((r) => setTimeout(r, 60));
  assert.equal(peak, 2);
  assert.equal(dispatcher.pending, 0);
});
