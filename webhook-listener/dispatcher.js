/**
 * Calls the worker (webhook-worker/, POST /run) for each event that arrives, with the same contract as the
 * Cloud Function of webhook-trigger/: {provider, id} and the header X-Webhook-Trigger-Token.
 */
export class Dispatcher {
  #queue = [];
  #running = 0;
  #known = new Set();

  constructor({ call, concurrency = 2, delays = [2, 5, 15, 30, 60], wait = (s) => new Promise((r) => setTimeout(r, s * 1000)), log = console.log }) {
    Object.assign(this, { call, concurrency, delays, wait, log });
  }

  /** An event already in the queue or running is ignored. */
  add(provider, id) {
    const key = `${provider}/${id}`;
    if (this.#known.has(key)) return;
    this.#known.add(key);
    this.#queue.push({ key, provider, id, seen: Date.now() });
    this.#next();
  }

  get pending() {
    return this.#known.size;
  }

  #next() {
    while (this.#running < this.concurrency && this.#queue.length > 0) {
      const event = this.#queue.shift();
      this.#running++;
      this.#run(event).finally(() => {
        this.#running--;
        this.#known.delete(event.key);
        this.#next();
      });
    }
  }

  async #run({ provider, id, seen }) {
    for (let attempt = 0; ; attempt++) {
      let status = 0;
      try {
        status = await this.call({ provider, id });
      } catch {
        // Worker unreachable: same as a 5xx.
      }
      if (status >= 200 && status < 300) {
        this.log(`${provider} ${id.slice(0, 12)} ok ${Date.now() - seen}ms attempts=${attempt + 1}`);
        return;
      }
      if (attempt >= this.delays.length) {
        this.log(`${provider} ${id.slice(0, 12)} left to the sweep, last HTTP ${status}`);
        return;
      }
      await this.wait(this.delays[attempt]);
    }
  }
}
