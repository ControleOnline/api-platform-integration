/**
 * Calls the worker (webhook-worker/, POST /run) for each event that arrives, with the same contract as the
 * Cloud Function of webhook-trigger/: {provider, id} and the header X-Webhook-Trigger-Token.
 *
 * Each provider has its own lane: a burst of GitHub events (thousands a day, slow to deduplicate) never
 * makes an order wait. An event waiting for its next try does not hold a place in the lane.
 */
export class Dispatcher {
  #lanes = new Map();
  #known = new Map();

  constructor({ call, limit = (provider) => (provider === 'github' ? 1 : 2), delays = [2, 5, 15, 30, 60, 60, 120, 300], wait = (s) => new Promise((r) => setTimeout(r, s * 1000)), log = console.log }) {
    Object.assign(this, { call, limit, delays, wait, log });
  }

  /** An event already queued, running or waiting for its next try is ignored. */
  add(provider, id) {
    const key = `${provider}/${id}`;
    if (this.#known.has(key)) return;
    const seen = Date.now();
    this.#known.set(key, { seen, refused: false });
    this.#push({ key, provider, id, seen, tries: 0 });
  }

  get pending() {
    return this.#known.size;
  }

  /** Age of the oldest event that should be gone by now (a refused one waits for its back-off); 0 = none. */
  get oldestMs() {
    const seen = [...this.#known.values()].filter((e) => !e.refused).map((e) => e.seen);
    return seen.length === 0 ? 0 : Date.now() - Math.min(...seen);
  }

  #push(event) {
    if (!this.#lanes.has(event.provider)) this.#lanes.set(event.provider, { queue: [], running: 0 });
    this.#lanes.get(event.provider).queue.push(event);
    this.#next(event.provider);
  }

  #next(provider) {
    const lane = this.#lanes.get(provider);
    while (lane.running < this.limit(provider) && lane.queue.length > 0) {
      const event = lane.queue.shift();
      lane.running++;
      this.#run(event).finally(() => {
        lane.running--;
        this.#next(provider);
      });
    }
  }

  async #run(event) {
    let status = 0;
    try {
      status = await this.call({ provider: event.provider, id: event.id });
    } catch {
      // Worker unreachable: same as a 5xx.
    }
    const name = `${event.provider} ${event.id.slice(0, 12)}`;
    event.tries++;
    if (status >= 200 && status < 300) {
      this.log(`${name} ok ${Date.now() - event.seen}ms attempts=${event.tries}`);
      this.#known.delete(event.key);
    } else {
      this.#known.get(event.key).refused = status === 409;
      // Until it leaves Firebase: API out, deploy or a refusal waiting for its back-off (the API counts the attempts).
      if (event.tries === this.delays.length) this.log(`${name} still waiting, last HTTP ${status}`);
      this.wait(this.delays[Math.min(event.tries, this.delays.length) - 1]).then(() => this.#push(event));
    }
  }
}
