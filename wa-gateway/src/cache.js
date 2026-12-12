/**
 * Tiny bounded TTL cache. Implements the CacheStore interface Baileys expects
 * (get/set/del/flushAll) and is also used for recently sent messages.
 */
export class TtlCache {
  constructor({ ttlMs = 3_600_000, max = 5000 } = {}) {
    this.ttlMs = ttlMs;
    this.max = max;
    this.map = new Map();
  }

  get(key) {
    const e = this.map.get(key);
    if (!e) return undefined;
    if (e.exp < Date.now()) {
      this.map.delete(key);
      return undefined;
    }
    return e.v;
  }

  set(key, v) {
    this.map.delete(key);
    this.map.set(key, { v, exp: Date.now() + this.ttlMs });
    while (this.map.size > this.max) this.map.delete(this.map.keys().next().value);
    return true;
  }

  del(key) {
    this.map.delete(key);
  }

  flushAll() {
    this.map.clear();
  }
}
