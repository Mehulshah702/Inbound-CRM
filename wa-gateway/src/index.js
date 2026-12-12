import './quiet.js';
import crypto from 'node:crypto';
import fs from 'node:fs';
import path from 'node:path';
import express from 'express';
import { config, mediaDir } from './config.js';
import { acquireLock } from './lock.js';
import { logger } from './logger.js';
import { isValidSessionId, manager } from './manager.js';
import { outboxStats } from './outbox.js';
import { sessionMediaDir } from './session.js';

/**
 * Pilot WhatsApp gateway (WhatsApp Lite Connector v2 core + Pilot's routes).
 * Every route except /health needs the header X-API-Key: <GATEWAY_API_KEY>.
 */
acquireLock();

// Baileys sometimes rejects promises nobody awaits. Log them instead of crashing (a crash drops every number).
process.on('unhandledRejection', (err) => logger.error({ err: err?.message || String(err), stack: err?.stack }, 'unhandled rejection'));
process.on('uncaughtException', (err) => logger.error({ err: err?.message, stack: err?.stack }, 'uncaught exception'));

const app = express();
app.disable('x-powered-by');
app.use(express.json({ limit: `${Math.ceil(config.maxMediaMb * 1.4) + 1}mb` })); // base64 is about 1.33x the file

const startedAt = new Date().toISOString();

app.get('/health', (_req, res) => {
  const list = manager.list();
  const count = (st) => list.filter((s) => s.status === st).length;
  res.json({
    ok: true,
    version: '2.0.0-pilot',
    started_at: startedAt,
    uptime_s: Math.round(process.uptime()),
    rss_mb: Math.round(process.memoryUsage().rss / 1048576),
    wa_version: manager.waVersion?.join('.') || 'bundled',
    sessions: list.length,
    connected: count('connected'),
    reconnecting: count('reconnecting') + count('connecting'),
    logged_out: count('logged_out'),
    outbox_pending: outboxStats.pending(),
    outbox_last_ok_at: outboxStats.lastOkAt,
    outbox_last_error: outboxStats.lastError,
  });
});

// Every other route needs the shared API key.
app.use((req, res, next) => {
  const given = Buffer.from(String(req.get('X-API-Key') || ''));
  const expected = Buffer.from(config.apiKey);
  if (given.length !== expected.length || !crypto.timingSafeEqual(given, expected)) return res.status(401).json({ error: 'Unauthorized' });
  next();
});

const wrap = (fn) => (req, res) =>
  Promise.resolve(fn(req, res)).catch((err) => {
    if (!err.status || err.status >= 500) logger.error({ err: err.message, path: req.path }, 'request failed');
    res.status(err.status || 500).json({ error: err.message || 'Gateway error' });
  });

const session = (create) => (req, res, next) => {
  if (!isValidSessionId(req.params.id)) return res.status(422).json({ error: 'Invalid session id' });
  req.s = manager.get(req.params.id, create);
  if (!req.s) return res.status(404).json({ error: 'This number is not running in the gateway', status: 'idle' });
  next();
};

app.get('/sessions', (_req, res) => res.json({ sessions: manager.list() }));

app.get('/sessions/:id', (req, res) => {
  if (!isValidSessionId(req.params.id)) return res.status(422).json({ error: 'Invalid session id' });
  const s = manager.get(req.params.id);
  res.json(s ? s.info() : { id: req.params.id, status: 'idle', qr: null, phone: null, name: null, want_running: false });
});

/** Start / show the QR code. Safe to call again and again. */
app.post('/sessions/:id/start', session(true), wrap(async (req, res) => {
  await req.s.start({ fresh: true });
  // Give WhatsApp a moment to send the first QR code, so "Show QR" shows it straight away.
  for (let i = 0; i < 20 && ['connecting', 'reconnecting'].includes(req.s.status) && !req.s.qr; i++) await new Promise((r) => setTimeout(r, 400));
  res.json(req.s.info());
}));

/** A fresh connection that keeps the login. */
app.post('/sessions/:id/restart', session(false), wrap(async (req, res) => {
  req.s.wantRunning = true;
  req.s.reconnectAttempts = 0;
  req.s.replacedCount = 0;
  manager.saveDesired();
  await req.s.connect();
  res.json(req.s.info());
}));

/** Disconnect without logging out (the number stays linked on the phone). */
app.post('/sessions/:id/stop', session(false), wrap(async (req, res) => {
  await req.s.stop();
  res.json(req.s.info());
}));

/** Log out on WhatsApp and delete the login. */
app.post('/sessions/:id/logout', session(true), wrap(async (req, res) => {
  await req.s.logout();
  res.json(req.s.info());
}));

app.post('/sessions/:id/send', session(false), wrap(async (req, res) => res.json(await req.s.send(req.body || {}))));
app.post('/sessions/:id/read', session(false), wrap(async (req, res) => res.json(await req.s.read(String(req.body?.jid || ''), req.body?.ids))));
app.post('/sessions/:id/chat', session(false), wrap(async (req, res) => res.json(await req.s.chat(String(req.body?.jid || ''), String(req.body?.action || ''), req.body?.last))));
app.post('/sessions/:id/react', session(false), wrap(async (req, res) => res.json(await req.s.react(String(req.body?.jid || ''), req.body?.id, req.body?.from_me, req.body?.emoji))));
app.post('/sessions/:id/revoke', session(false), wrap(async (req, res) => res.json(await req.s.revoke(String(req.body?.jid || ''), req.body?.id))));
app.post('/sessions/:id/history', session(false), wrap(async (req, res) => res.json(await req.s.history(String(req.body?.jid || ''), req.body?.oldest, req.body?.count))));
app.get('/sessions/:id/contacts', session(false), (req, res) => res.json({ contacts: req.s.contactList() }));
app.post('/sessions/:id/contacts/refresh', session(false), wrap(async (req, res) => res.json(await req.s.refreshContacts())));
app.get('/sessions/:id/check/:phone', session(false), wrap(async (req, res) => res.json(await req.s.check(req.params.phone))));
app.get('/sessions/:id/check', session(false), wrap(async (req, res) => res.json(await req.s.check(String(req.query.phone || '')))));
app.get('/sessions/:id/avatar', session(false), wrap(async (req, res) => res.json({ url: await req.s.avatar(String(req.query.jid || '')) })));

/** A file a customer sent. ?remove=1 deletes it here once Pilot has its own copy. */
const sendMedia = (id, file, remove, res) => {
  if (!isValidSessionId(id) || !/^[A-Za-z0-9_-]+\.[A-Za-z0-9]{1,8}$/.test(file)) return res.status(422).json({ error: 'Invalid file name' });
  const full = path.join(sessionMediaDir(id), file);
  if (!full.startsWith(path.resolve(mediaDir)) || !fs.existsSync(full)) return res.status(404).json({ error: 'File not found (it may have been fetched already)' });
  res.sendFile(full, (err) => {
    if (!err && remove) fs.rm(full, { force: true }, () => {});
  });
};
app.get('/sessions/:id/media/:file', (req, res) => sendMedia(req.params.id, req.params.file, req.query.remove === '1', res));
app.get('/media/:id/:file', (req, res) => sendMedia(req.params.id, req.params.file, req.query.remove === '1', res));

const server = app.listen(config.port, config.host, async () => {
  logger.info(`Pilot WhatsApp gateway listening on http://${config.host}:${config.port} (data: ${config.dataDir})`);
  await manager.refreshVersion();
  manager.startTimers();
  manager.restore();
});

server.on('error', (err) => {
  logger.error({ err: err.message }, `could not open port ${config.port} (is another gateway or program using it?)`);
  process.exit(1);
});

let stopping = false;
const shutdown = async (signal) => {
  if (stopping) return;
  stopping = true;
  logger.info({ signal }, 'shutting down (logins are kept)');
  setTimeout(() => process.exit(0), 10_000).unref();
  await manager.stopAll();
  server.close(() => process.exit(0));
};
process.on('SIGINT', () => shutdown('SIGINT'));
process.on('SIGTERM', () => shutdown('SIGTERM'));
