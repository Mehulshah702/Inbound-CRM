import crypto from 'node:crypto';
import fs from 'node:fs';
import path from 'node:path';
import { config, outboxDir } from './config.js';
import { logger } from './logger.js';

/**
 * Disk-backed webhook outbox.
 *
 * Every event is written to DATA_DIR/outbox before it is sent, and only
 * deleted after Pilot answers 2xx. If Pilot is down, restarting, or another program
 * answers on its port, events wait on disk (in order) and are retried forever with
 * backoff. Nothing is lost on a gateway restart, and a slow Pilot never blocks the
 * WhatsApp connections.
 */
fs.mkdirSync(outboxDir, { recursive: true });

let queue = fs.readdirSync(outboxDir).filter((f) => f.endsWith('.json')).sort();
let seq = 0;
let running = false;
let wake = null;

export const outboxStats = { pending: () => queue.length, lastOkAt: null, lastError: null, lastErrorAt: null, dropped: 0 };

const sign = (body) => crypto.createHmac('sha256', config.webhookSecret).update(body).digest('hex');
const sleep = (ms) =>
  new Promise((r) => {
    const t = setTimeout(r, ms);
    wake = () => {
      clearTimeout(t);
      r();
    };
  });

export function sendEvent(session, event, data) {
  const payload = { event, session, sent_at: new Date().toISOString(), data };
  const name = `${Date.now()}-${String(seq++ % 1e6).padStart(6, '0')}-${crypto.randomBytes(3).toString('hex')}.json`;
  try {
    fs.writeFileSync(path.join(outboxDir, name), JSON.stringify(payload));
    queue.push(name);
  } catch (err) {
    logger.error({ err: err.message }, 'outbox write failed (disk full?) - sending without saving');
    post(JSON.stringify(payload)).catch(() => {});
    return;
  }
  if (wake) wake();
  run();
}

async function post(body) {
  const res = await fetch(config.webhookUrl, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-WaLite-Signature': sign(body) },
    body,
    signal: AbortSignal.timeout(60_000),
  });
  if (!res.ok) {
    const err = new Error(`Pilot responded ${res.status}: ${(await res.text().catch(() => '')).slice(0, 300)}`);
    err.status = res.status;
    throw err;
  }
}

async function run() {
  if (running) return;
  running = true;
  let delay = 1000;
  try {
    while (queue.length) {
      const name = queue[0];
      const file = path.join(outboxDir, name);
      let body;
      try {
        body = fs.readFileSync(file, 'utf8');
      } catch {
        queue.shift();
        continue;
      }
      try {
        await post(body);
        fs.rmSync(file, { force: true });
        queue.shift();
        outboxStats.lastOkAt = new Date().toISOString();
        delay = 1000;
      } catch (err) {
        // 400/413/422 = this event will never be accepted: park it, move on. (404 is retried: it means
        // Pilot is not the program answering on that port yet, e.g. while it restarts or after a port change.)
        if ([400, 413, 422].includes(err.status)) {
          fs.mkdirSync(path.join(outboxDir, 'failed'), { recursive: true });
          fs.renameSync(file, path.join(outboxDir, 'failed', name));
          queue.shift();
          outboxStats.dropped++;
          logger.error({ err: err.message, name }, 'webhook rejected permanently, moved to outbox/failed');
          continue;
        }
        outboxStats.lastError = err.message;
        outboxStats.lastErrorAt = new Date().toISOString();
        const hint = err.status === 401 ? ' (webhook secret differs: restart Pilot so it rewrites wa-gateway/.env)'
          : err.status === 404 ? ' (another program answers on Pilot\'s address? check CRM_WEBHOOK_URL in wa-gateway/.env)' : '';
        logger.warn({ err: err.message + hint, pending: queue.length, retryInMs: delay }, 'webhook failed, will retry');
        await sleep(delay);
        wake = null;
        delay = Math.min(60_000, delay * 2);
      }
    }
  } finally {
    running = false;
  }
}

run();
