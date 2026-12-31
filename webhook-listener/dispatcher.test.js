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
  assert.equal(dispatcher.oldestMs, 0, 'nothing waiting');
});

test('never gives up: the last wait repeats until the event leaves Firebase', async () => {
  const { dispatcher, calls, waits } = make([503, 503, 503, 503, 200], { delays: [1, 7] });
  dispatcher.add('ifood', 'a');
  await settle();
  assert.equal(calls.length, 5);
  assert.deepEqual(waits, [1, 7, 7, 7]);
  assert.equal(dispatcher.pending, 0);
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
  assert.ok(dispatcher.oldestMs >= 10, 'the waiting event has an age');
  release();
  await settle();
  assert.deepEqual(done, ['a', 'b', 'bad']);
});

test('a refused event waits without counting as stuck', async () => {
  let release;
  const { dispatcher } = make([409, 200], { wait: () => new Promise((r) => (release = r)) });
  dispatcher.add('github', 'a');
  await settle();
  assert.equal(dispatcher.pending, 1);
  assert.equal(dispatcher.oldestMs, 0);
  release();
  await settle();
  assert.equal(dispatcher.pending, 0);
});
