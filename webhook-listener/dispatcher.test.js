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

test('a GitHub burst runs one at a time and never holds an order', async () => {
  const running = { github: 0, ifood: 0 };
  const peak = { github: 0, ifood: 0 };
  const done = [];
  const dispatcher = new Dispatcher({
    call: async ({ provider, id }) => {
      peak[provider] = Math.max(peak[provider], ++running[provider]);
      await new Promise((r) => setTimeout(r, provider === 'github' ? 15 : 2));
      running[provider]--;
      done.push(id);
      return 200;
    },
    log: () => {},
  });
  for (let i = 0; i < 6; i++) dispatcher.add('github', `g${i}`);
  for (let i = 0; i < 4; i++) dispatcher.add('ifood', `o${i}`);
  await new Promise((r) => setTimeout(r, 200));
  assert.deepEqual(peak, { github: 1, ifood: 2 });
  assert.deepEqual(done.slice(0, 4), ['o0', 'o1', 'o2', 'o3']);
  assert.equal(dispatcher.pending, 0);
});

test('an event waiting for its next try does not block the lane', async () => {
  const done = [];
  let release;
  const dispatcher = new Dispatcher({
    call: async ({ id }) => {
      if (id === 'bad' && done.length < 2) return 503;
      done.push(id);
      return 200;
    },
    limit: () => 1,
    wait: () => new Promise((r) => (release = r)),
    log: () => {},
  });
  for (const id of ['bad', 'a', 'b']) dispatcher.add('ifood', id);
  await settle();
  assert.deepEqual(done, ['a', 'b']);
  release();
  await settle();
  assert.deepEqual(done, ['a', 'b', 'bad']);
});
