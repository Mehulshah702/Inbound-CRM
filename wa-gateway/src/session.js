import fs from 'node:fs';
import path from 'node:path';
import QRCode from 'qrcode';
import makeWASocket, { Browsers, DisconnectReason, downloadMediaMessage, makeCacheableSignalKeyStore, proto } from 'baileys';
import { hasSavedLogin, useSafeAuthState, wipeAuth } from './auth-state.js';
import { TtlCache } from './cache.js';
import { config, mediaDir, sessionsDir } from './config.js';
import { baileysLogger, logger } from './logger.js';
import { sendEvent } from './outbox.js';

/**
 * One linked WhatsApp number (a "linked device", like WhatsApp Web).
 *
 * Connection core from the WhatsApp Lite Connector v2 (numbers stay connected):
 *   - connects as a macOS desktop: WhatsApp refuses new links from plain web clients (405 "Connection Failure")
 *   - crash-safe saved login with backup, cached signal keys, keep-alive every 25 s
 *   - reconnect policy by WhatsApp's own reason:
 *       401 logged out / 411 mismatch  -> stop, ask for a new QR
 *       403 forbidden                  -> number blocked by WhatsApp: stop
 *       440 replaced                   -> another program uses this login: back off, stop after 3 tries
 *       515 restart required           -> normal after scanning the QR: reconnect at once
 *       anything else                  -> reconnect forever, 2 s, 4 s … max 5 min
 *   - a watchdog (manager.js) repairs sockets that look stuck
 *
 * Messages and actions are Pilot's (same events and routes as before, so Pilot needs no change):
 *   status    { status, phone, name, code, reason, hint }
 *   messages  { messages: [{ id, jid, phone, from_me, type, body, push_name, timestamp, media?, location?, contacts?, reply_to?, ad? }] }
 *             media: { file, mimetype, fileName, size, seconds, ptt, kind } — fetch with GET /sessions/:id/media/:file
 *   statuses  { statuses: [{ id, status }] }   sent | delivered | read | played | failed
 *   reactions { reactions: [{ id, jid, phone, emoji, from_me }] }
 *   revoked   { revoked: [{ id, jid }] }
 *   messages  { messages: [...], history: true }  older chats from the phone (after linking, "append", or POST /history)
 *   contacts  { contacts: [{ phone, name, notify, verified }] }  name = saved in the phone's contacts, notify = their WhatsApp name
 * Statuses: idle, connecting, qr, qr_timeout, connected, reconnecting, stopped, logged_out, replaced, banned.
 */
// WhatsApp refuses linked devices that say they are the "WEB" platform (405 "Connection Failure", since Feb 2026).
// Baileys 7.0.0-rc14 always sends WEB in the login message, whatever `browser` says, so declare macOS instead.
// (Baileys reads this value only when it builds that message.) WA_PLATFORM=WEB in .env restores the old behaviour.
{
  const UA = proto.ClientPayload.UserAgent.Platform;
  const want = UA[String(process.env.WA_PLATFORM || 'MACOS').toUpperCase()];
  if (typeof want === 'number') UA.WEB = want;
}

const MAX_QR = 6; // about two minutes of QR codes, then stop until "Show QR" is pressed again
const ACK = { 0: 'failed', 1: 'pending', 2: 'sent', 3: 'delivered', 4: 'read', 5: 'played' };
const httpError = (status, message) => Object.assign(new Error(message), { status });
const withTimeout = (p, ms, what) => Promise.race([p, new Promise((_, rej) => setTimeout(() => rej(httpError(504, `${what} timed out`)), ms))]);
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
const digits = (jid) => String(jid || '').replace(/[:@].*$/, '').replace(/\D/g, '');
const isPerson = (jid) => typeof jid === 'string' && jid.endsWith('@s.whatsapp.net');
const isOneToOne = (jid) => typeof jid === 'string' && !(jid.endsWith('@g.us') || jid.includes('broadcast') || jid.endsWith('@newsletter'));
const EXT = { 'image/jpeg': 'jpg', 'image/png': 'png', 'image/webp': 'webp', 'image/gif': 'gif', 'video/mp4': 'mp4', 'video/3gpp': '3gp', 'audio/ogg': 'ogg',
  'audio/mpeg': 'mp3', 'audio/mp4': 'm4a', 'audio/aac': 'aac', 'audio/amr': 'amr', 'application/pdf': 'pdf' };
const extFor = (mime, name) => {
  const fromName = String(name || '').match(/\.([A-Za-z0-9]{1,8})$/);
  if (fromName) return fromName[1].toLowerCase();
  const m = String(mime || '').split(';')[0].trim();
  return EXT[m] || (m.split('/')[1] || 'bin').replace(/[^a-z0-9]/gi, '').slice(0, 8) || 'bin';
};
export const sessionMediaDir = (id) => path.join(mediaDir, id);

export class Session {
  constructor(id, manager) {
    this.id = id;
    this.manager = manager;
    this.dir = path.join(sessionsDir, id);
    this.sock = null;
    this.auth = null;
    this.status = 'idle';
    this.qr = null;
    this.qrAttempts = 0;
    this.phone = null;
    this.name = null;
    this.connectedAt = null;
    this.statusSince = Date.now();
    this.lastActivityAt = null;
    this.lastDisconnect = null;
    this.reconnectAttempts = 0;
    this.replacedCount = 0;
    this.timer = null;
    this.connecting = false;
    this.wantRunning = false;
    this.sentCache = new TtlCache({ ttlMs: 24 * 3_600_000, max: 5000 }); // our sent messages: WhatsApp may ask for a resend
    this.retryCache = new TtlCache({ ttlMs: 3_600_000, max: 10000 });
    this.sentIds = new TtlCache({ ttlMs: 6 * 3_600_000, max: 5000 }); // echoes of what Pilot sent: Pilot already has them
    this.loadContacts();                   // names saved on the phone (kept across restarts)
  }

  get log() {
    return logger.child({ session: this.id });
  }

  info() {
    return {
      id: this.id,
      status: this.status,
      qr: this.status === 'qr' ? this.qr : null,
      phone: this.phone,
      name: this.name,
      connected_at: this.connectedAt,
      status_since: new Date(this.statusSince).toISOString(),
      last_activity_at: this.lastActivityAt ? new Date(this.lastActivityAt).toISOString() : null,
      last_disconnect: this.lastDisconnect,
      reconnect_attempts: this.reconnectAttempts,
      want_running: this.wantRunning,
      has_login: hasSavedLogin(this.dir),
    };
  }

  setStatus(status, extra = {}) {
    const changed = status !== this.status;
    this.status = status;
    if (changed) this.statusSince = Date.now();
    if (changed || extra.force) {
      this.log.info({ status, hint: extra.hint || undefined }, 'status');
      sendEvent(this.id, 'status', {
        status, phone: this.phone, name: this.name,
        code: this.lastDisconnect?.code ?? null, reason: this.lastDisconnect?.reason ?? null, hint: extra.hint || null,
      });
    }
  }

  // ------------------------------------------------------------------ lifecycle

  async start({ fresh = false } = {}) {
    this.wantRunning = true;
    this.manager.saveDesired();
    if (fresh) {
      this.qrAttempts = 0;
      this.replacedCount = 0;
    }
    if (this.sock && ['connecting', 'connected', 'qr'].includes(this.status)) return;
    clearTimeout(this.timer);
    this.timer = null;
    await this.connect();
  }

  async connect() {
    if (this.connecting) return;
    this.connecting = true;
    clearTimeout(this.timer);
    this.timer = null;
    try {
      await this.closeSocket();
      this.setStatus(this.status === 'reconnecting' ? 'reconnecting' : 'connecting');
      this.auth = await useSafeAuthState(this.dir);
      const { state, saveCreds } = this.auth;
      if (this.manager.waVersion) this.log.info({ waVersion: this.manager.waVersion.join('.') }, 'connecting');

      const sock = makeWASocket({
        version: this.manager.waVersion,
        auth: { creds: state.creds, keys: makeCacheableSignalKeyStore(state.keys, baileysLogger) },
        logger: baileysLogger,
        browser: Browsers.macOS(config.browserName),
        markOnlineOnConnect: false, // the phone keeps getting notifications
        // Older chats: after a QR link the phone sends recent history (and more with full sync). Pilot stores it
        // as history, so no AI replies or leads come from it. WA_SYNC_HISTORY=false turns it off.
        syncFullHistory: config.syncHistory,
        shouldSyncHistoryMessage: () => config.syncHistory,
        connectTimeoutMs: 60_000,
        keepAliveIntervalMs: 25_000,
        defaultQueryTimeoutMs: 60_000,
        generateHighQualityLinkPreview: false,
        msgRetryCounterCache: this.retryCache,
        shouldIgnoreJid: (jid) => !isOneToOne(jid),
        getMessage: async (key) => this.sentCache.get(key.id),
      });
      this.sock = sock;
      this.lastActivityAt = Date.now();

      sock.ev.process(async (events) => {
        if (this.sock !== sock) return; // events from an older socket
        this.lastActivityAt = Date.now();
        try {
          if (events['creds.update']) await saveCreds();
          if (events['connection.update']) await this.onConnection(sock, events['connection.update']);
          if (events['messaging-history.set']) await this.onHistory(events['messaging-history.set']);
          if (events['contacts.upsert']) await this.onContacts(events['contacts.upsert']);
          if (events['contacts.update']) await this.onContacts(events['contacts.update']);
          if (events['messages.upsert']) await this.onUpsert(events['messages.upsert']);
          if (events['messages.update']) this.onUpdates(events['messages.update']);
          if (events['message-receipt.update']) this.onReceipts(events['message-receipt.update']);
        } catch (err) {
          this.log.error({ err: err.message, stack: err.stack }, 'event handler failed');
        }
      });
    } catch (err) {
      this.log.error({ err: err.message }, 'connect failed');
      this.scheduleReconnect('connect_error');
    } finally {
      this.connecting = false;
    }
  }

  async onConnection(sock, { connection, lastDisconnect, qr }) {
    if (qr) {
      if (hasSavedLogin(this.dir) && this.status !== 'qr') this.log.warn('saved login rejected, QR required');
      this.qrAttempts++;
      if (this.qrAttempts > MAX_QR) {
        this.wantRunning = false;
        this.manager.saveDesired();
        this.qr = null;
        this.setStatus('qr_timeout', { hint: 'The QR code was not scanned in time. Press "Show QR" again.' });
        await this.closeSocket();
        return;
      }
      this.qr = await QRCode.toDataURL(qr, { margin: 1, width: 320 });
      this.setStatus('qr', { force: true });
      return;
    }

    if (connection === 'open') {
      this.qr = null;
      this.qrAttempts = 0;
      this.reconnectAttempts = 0;
      this.replacedCount = 0;
      this.connectedAt = new Date().toISOString();
      const me = sock.user || {};
      this.phone = digits(me.id) || this.phone;
      this.name = me.name || me.verifiedName || this.name;
      this.log.info({ phone: this.phone }, 'connected');
      this.setStatus('connected', { force: true });
      return;
    }

    if (connection !== 'close' || this.sock !== sock) return;
    this.sock = null;
    const code = lastDisconnect?.error?.output?.statusCode ?? null;
    const reason = lastDisconnect?.error?.message || null;
    this.lastDisconnect = { code, reason, at: new Date().toISOString() };
    this.log.warn({ code, reason, attempt: this.reconnectAttempts + 1 }, 'connection closed');
    if (!this.wantRunning) return this.setStatus(this.status === 'qr_timeout' ? 'qr_timeout' : 'stopped');

    switch (code) {
      case DisconnectReason.loggedOut: // 401
      case DisconnectReason.multideviceMismatch: // 411
        await this.auth?.flush().catch(() => {});
        await wipeAuth(this.dir);
        this.wantRunning = false;
        this.manager.saveDesired();
        return this.setStatus('logged_out', {
          hint: 'This number was logged out on the phone (Linked devices removed, or the phone was offline for 14+ days). Scan a new QR code.',
        });

      case DisconnectReason.forbidden: // 403
        this.wantRunning = false;
        this.manager.saveDesired();
        return this.setStatus('banned', { hint: 'WhatsApp blocked this number from linked devices. Check WhatsApp on the phone.' });

      case DisconnectReason.connectionReplaced: // 440
        this.replacedCount++;
        if (this.replacedCount > 3) {
          this.wantRunning = false;
          this.manager.saveDesired();
          return this.setStatus('replaced', {
            hint: 'Another program is using this WhatsApp login (a second gateway or a copied session folder). Close it, then press Reconnect.',
          });
        }
        this.setStatus('reconnecting', { hint: 'The login was used elsewhere; trying again.' });
        return this.scheduleReconnect('replaced', 60_000 * this.replacedCount);

      case DisconnectReason.restartRequired: // 515
        return this.scheduleReconnect('restart', 500);

      default:
        if (!hasSavedLogin(this.dir) && this.status === 'qr') {
          this.wantRunning = false;
          this.manager.saveDesired();
          return this.setStatus('qr_timeout', { hint: 'The QR code was not scanned in time. Press "Show QR" again.' });
        }
        this.setStatus('reconnecting');
        return this.scheduleReconnect(String(code));
    }
  }

  scheduleReconnect(why, ms) {
    clearTimeout(this.timer);
    if (!this.wantRunning) return;
    const n = this.reconnectAttempts++;
    const delay = ms ?? Math.min(300_000, 2000 * 2 ** Math.min(n, 8)) + Math.floor(Math.random() * 1000);
    this.log.info({ why, inMs: delay, attempt: n + 1 }, 'reconnect scheduled');
    this.timer = setTimeout(() => {
      this.timer = null;
      this.connect().catch((err) => this.log.error({ err: err.message }, 'reconnect failed'));
    }, delay);
  }

  /** Called every minute by the manager. Repairs sessions that look stuck. */
  async watchdog() {
    if (!this.wantRunning || this.connecting) return;
    const age = Date.now() - this.statusSince;
    if (!this.sock && !this.timer) {
      this.log.warn('watchdog: should run but has no connection, starting');
      return this.connect();
    }
    if (this.status === 'connected') {
      let open = true;
      try {
        open = this.sock?.ws?.isOpen !== false;
      } catch {
        /* ignore */
      }
      if (!open) {
        this.log.warn('watchdog: connection not open while "connected", reconnecting');
        this.setStatus('reconnecting');
        return this.connect();
      }
    }
    if (this.status === 'connecting' && age > 120_000) {
      this.log.warn('watchdog: stuck connecting for 2 min, reconnecting');
      return this.connect();
    }
  }

  async closeSocket() {
    const sock = this.sock;
    this.sock = null;
    if (!sock) return;
    try {
      sock.ev.removeAllListeners();
    } catch {
      /* ignore */
    }
    try {
      sock.end(undefined);
    } catch {
      /* ignore */
    }
    await this.auth?.flush().catch(() => {});
  }

  /** Disconnect without logging out (keeps the login; used on shutdown and "stop"). */
  async stop({ keepDesired = false } = {}) {
    clearTimeout(this.timer);
    this.timer = null;
    if (!keepDesired) {
      this.wantRunning = false;
      this.manager.saveDesired();
    }
    const wanted = this.wantRunning;
    this.wantRunning = false; // so the close event does not reconnect
    await this.closeSocket();
    this.wantRunning = wanted;
    if (!keepDesired) this.setStatus('stopped');
  }

  /** Log out on WhatsApp (removes Pilot from Linked devices) and delete the saved login. */
  async logout() {
    clearTimeout(this.timer);
    this.wantRunning = false;
    this.manager.saveDesired();
    try {
      if (this.sock && this.status === 'connected') await withTimeout(this.sock.logout(), 15_000, 'logout');
    } catch (err) {
      this.log.warn({ err: err.message }, 'logout call failed, deleting the login anyway');
    }
    await this.closeSocket();
    await wipeAuth(this.dir);
    this.qr = null;
    this.phone = null;
    this.name = null;
    this.setStatus('logged_out', { force: true });
  }

  // ------------------------------------------------------------------ incoming

  async onUpsert({ messages, type }) {
    // "notify" = new messages. "append" = messages the phone adds itself (sent or received while this
    // device was away): stored as history, so the AI does not answer old messages.
    if (type !== 'notify' && type !== 'append') return;
    const history = type === 'append';
    const out = [];
    const reactions = [];
    const revoked = [];
    for (const m of messages || []) {
      const p = this.toPayload(m, reactions, revoked);
      if (!p) continue;
      await this.resolvePhone(p);
      if (p._media) {
        const recent = Date.now() / 1000 - p.timestamp < 2 * 86400;
        if (!history || recent) {
          // Photos, videos, voice notes, documents and stickers are downloaded now (WhatsApp links expire).
          p.media = await this.saveMedia(m, p._media).catch((err) => {
            this.log.warn({ err: err.message }, 'media download failed');
            return { failed: true, mimetype: p._media.mimetype || null, fileName: p._media.fileName || null };
          });
        } else p.media = { old: true, failed: true, mimetype: p._media.mimetype || null, fileName: p._media.fileName || null, size: p._media.size || null };
      }
      delete p._media;
      if (history) p.history = true;
      out.push(p);
    }
    if (out.length) sendEvent(this.id, 'messages', { messages: out, ...(history ? { history: true } : {}) });
    if (reactions.length) sendEvent(this.id, 'reactions', { reactions });
    if (revoked.length) sendEvent(this.id, 'revoked', { revoked });
  }

  /** Older chats sent by the phone after linking (or on request): messages and the names saved on the phone. */
  async onHistory({ messages = [], contacts = [], syncType, progress }) {
    const kind = proto.HistorySync.HistorySyncType[syncType] || String(syncType);
    if (contacts.length) await this.onContacts(contacts);
    const out = [];
    for (const m of messages) {
      const p = this.toPayload(m, [], []);
      if (!p) continue;
      await this.resolvePhone(p);
      if (!p.phone) continue;                 // a hidden-number chat Pilot cannot match to a person
      if (p._media) p.media = { old: true, failed: true, mimetype: p._media.mimetype || null, fileName: p._media.fileName || null, size: p._media.size || null };
      delete p._media;
      p.history = true;
      out.push(p);
    }
    // Pilot stores history in batches; the outbox keeps them safe if Pilot is busy or closed.
    for (let i = 0; i < out.length; i += 200) sendEvent(this.id, 'messages', { messages: out.slice(i, i + 200), history: true, sync_type: kind });
    this.log.info({ syncType: kind, messages: out.length, contacts: contacts.length, progress }, 'history received');
    this.historyCount = (this.historyCount || 0) + out.length;
  }

  /** Names from the phone: "name" is the name saved in the phone's contacts, "notify" the person's own WhatsApp name. */
  async onContacts(list) {
    const changed = [];
    for (const c of list || []) {
      const ids = [c.id, c.phoneNumber, c.lid].filter(Boolean);
      let phone = ids.find(isPerson);
      if (!phone) {
        const lid = ids.find((x) => String(x).endsWith('@lid'));
        if (lid) phone = await this.pnForLid(lid);
      }
      if (!phone) continue;
      const key = digits(phone);
      const cur = this.contacts.get(key) || {};
      const next = { ...cur };
      if (c.name) next.name = String(c.name).slice(0, 120);
      if (c.notify) next.notify = String(c.notify).slice(0, 120);
      if (c.verifiedName) next.verified = String(c.verifiedName).slice(0, 120);
      if (next.name === cur.name && next.notify === cur.notify && next.verified === cur.verified) continue;
      this.contacts.set(key, next);
      changed.push({ phone: key, name: next.name || null, notify: next.notify || null, verified: next.verified || null });
    }
    if (!changed.length) return;
    this.saveContacts();
    for (let i = 0; i < changed.length; i += 500) sendEvent(this.id, 'contacts', { contacts: changed.slice(i, i + 500) });
  }

  loadContacts() {
    try {
      this.contacts = new Map(Object.entries(JSON.parse(fs.readFileSync(path.join(this.dir, 'contacts.json'), 'utf8'))));
    } catch {
      this.contacts = new Map();
    }
  }

  saveContacts() {
    clearTimeout(this.contactsTimer);
    this.contactsTimer = setTimeout(() => {
      try {
        fs.writeFileSync(path.join(this.dir, 'contacts.json'), JSON.stringify(Object.fromEntries(this.contacts)));
      } catch (err) {
        this.log.warn({ err: err.message }, 'could not save contacts');
      }
    }, 2000);
  }

  async pnForLid(lid) {
    try {
      const pn = await this.sock?.signalRepository?.lidMapping?.getPNForLID(lid);
      return pn ? String(pn).replace(/:\d+@/, '@') : null;
    } catch {
      return null;
    }
  }

  async resolvePhone(p) {
    if (!p.phone && String(p.jid).endsWith('@lid')) {
      const pn = await this.pnForLid(p.jid);
      if (pn) p.phone = digits(pn);
    }
  }

  onUpdates(updates) {
    const statuses = (updates || [])
      .filter((x) => isOneToOne(x.key?.remoteJid))
      .map((x) => ({ id: x.key?.id, status: ACK[x.update?.status] }))
      .filter((s) => s.id && s.status && s.status !== 'pending');
    if (statuses.length) sendEvent(this.id, 'statuses', { statuses });
  }

  onReceipts(receipts) {
    const statuses = [];
    for (const { key, receipt } of receipts || []) {
      if (!key?.id || !isOneToOne(key.remoteJid)) continue;
      if (receipt?.playedTimestamp) statuses.push({ id: key.id, status: 'played' });
      else if (receipt?.readTimestamp) statuses.push({ id: key.id, status: 'read' });
      else if (receipt?.receiptTimestamp) statuses.push({ id: key.id, status: 'delivered' });
    }
    if (statuses.length) sendEvent(this.id, 'statuses', { statuses });
  }

  toPayload(m, reactions, revoked) {
    const key = m.key || {};
    const jid = key.remoteJid || '';
    if (!key.id || this.sentIds.get(key.id) || !isOneToOne(jid)) return null;

    // Newer WhatsApp accounts hide the number behind an "@lid" id; the real number travels in an alternate field.
    const pn = [jid, key.remoteJidAlt, key.senderPn, key.participantAlt, key.participantPn].find(isPerson);
    let c = m.message;
    if (!c) return null;
    c = c.ephemeralMessage?.message || c.viewOnceMessage?.message || c.viewOnceMessageV2?.message || c.documentWithCaptionMessage?.message || c;
    if (c.reactionMessage) {
      const r = c.reactionMessage;
      if (r.key?.id) reactions.push({ id: r.key.id, jid, phone: pn ? digits(pn) : null, emoji: r.text || '', from_me: !!key.fromMe });
      return null;
    }
    if (c.protocolMessage) {
      if (c.protocolMessage.type === 0 && c.protocolMessage.key?.id) revoked.push({ id: c.protocolMessage.key.id, jid });
      return null;
    }
    if (c.senderKeyDistributionMessage && Object.keys(c).length === 1) return null;

    const kinds = { imageMessage: 'image', videoMessage: 'video', audioMessage: 'audio', documentMessage: 'document', stickerMessage: 'sticker', locationMessage: 'location', contactMessage: 'contact', contactsArrayMessage: 'contact' };
    if (c.liveLocationMessage && !c.locationMessage) c.locationMessage = c.liveLocationMessage;
    const kind = Object.keys(kinds).find((k) => c[k]);
    let body = c.conversation || c.extendedTextMessage?.text || c.imageMessage?.caption || c.videoMessage?.caption || c.documentMessage?.caption
      || c.buttonsResponseMessage?.selectedDisplayText || c.listResponseMessage?.title || c.templateButtonReplyMessage?.selectedDisplayText || '';
    if (!body && !kind) return null;

    const extra = {};
    if (['imageMessage', 'videoMessage', 'audioMessage', 'documentMessage', 'stickerMessage'].includes(kind)) {
      const n = c[kind];
      extra._media = { kind, mimetype: n.mimetype || null, fileName: n.fileName || null, size: Number(n.fileLength || 0), seconds: n.seconds || null, ptt: !!n.ptt };
    } else if (kind === 'locationMessage') {
      const l = c.locationMessage;
      extra.location = { lat: l.degreesLatitude, lng: l.degreesLongitude, name: l.name || null, address: l.address || null };
      body = body || ['📍', l.name, l.address].filter(Boolean).join(' ') || '📍 Location';
    } else if (kind === 'contactMessage' || kind === 'contactsArrayMessage') {
      const list = c.contactMessage ? [c.contactMessage] : (c.contactsArrayMessage.contacts || []);
      extra.contacts = list.slice(0, 10).map((x) => ({ name: x.displayName || null, phones: [...String(x.vcard || '').matchAll(/TEL[^:]*:([+\d\s()-]+)/g)].map((t) => t[1].trim()) }));
      body = body || extra.contacts.map((x) => `👤 ${x.name || ''} ${x.phones.join(', ')}`.trim()).join('\n');
    }

    const ctxInfo = c.extendedTextMessage?.contextInfo || c.imageMessage?.contextInfo || c.videoMessage?.contextInfo || c.documentMessage?.contextInfo || c.audioMessage?.contextInfo || {};
    const ad = ctxInfo.externalAdReply;
    if (ctxInfo.stanzaId) {
      const q = ctxInfo.quotedMessage || {};
      extra.reply_to = { id: ctxInfo.stanzaId, text: (q.conversation || q.extendedTextMessage?.text || q.imageMessage?.caption || q.documentMessage?.fileName || '').slice(0, 300) };
    }
    return {
      id: key.id,
      jid,
      phone: pn ? digits(pn) : null,
      from_me: !!key.fromMe,
      type: kind ? kinds[kind] : 'text',
      body,
      push_name: m.pushName || null,
      timestamp: Number(m.messageTimestamp?.toNumber?.() ?? m.messageTimestamp) || Math.floor(Date.now() / 1000),
      ...(ad ? { ad: { title: ad.title || null, source_id: ad.sourceId || null, source_url: ad.sourceUrl || null } } : {}),
      ...extra,
    };
  }

  /** Downloads a message's file into data/media/<session>/ and describes it for Pilot. */
  async saveMedia(m, info) {
    if (info.size > config.maxMediaMb * 1024 * 1024) return { too_big: true, mimetype: info.mimetype, fileName: info.fileName, size: info.size };
    const buffer = await downloadMediaMessage(m, 'buffer', {}, { logger: baileysLogger, reuploadRequest: this.sock?.updateMediaMessage });
    const dir = sessionMediaDir(this.id);
    fs.mkdirSync(dir, { recursive: true });
    const file = `${String(m.key.id).replace(/[^A-Za-z0-9_-]/g, '').slice(0, 64)}.${extFor(info.mimetype, info.fileName)}`;
    fs.writeFileSync(path.join(dir, file), buffer);
    return { file, mimetype: info.mimetype, fileName: info.fileName, size: buffer.length, seconds: info.seconds, ptt: info.ptt, kind: info.kind.replace('Message', '') };
  }

  // ------------------------------------------------------------------ actions

  needSock() {
    if (!this.sock || this.status !== 'connected') throw httpError(409, `This WhatsApp number is not connected (status: ${this.status})`);
  }

  async send(body) {
    this.needSock();
    const text = String(body.text || body.caption || '').trim();
    const to = String(body.to || '');
    // Pilot sends media.data; the v2 API calls it media.base64. Both are accepted.
    const raw = body.media ? (body.media.data || body.media.base64) : null;
    const media = raw ? body.media : null;
    if (!to || (!text && !media)) throw httpError(422, '"to" and "text" (or "media") are required');
    const jid = to.includes('@') ? to : `${digits(to)}@s.whatsapp.net`;
    let content = { text };
    if (media) {
      const buffer = Buffer.from(String(raw), 'base64');
      if (buffer.length > config.maxMediaMb * 1024 * 1024) throw httpError(413, `The file is larger than ${config.maxMediaMb} MB`);
      const mimetype = String(media.mimetype || 'application/octet-stream');
      const caption = text || undefined;
      const kind = media.kind || (mimetype.startsWith('image/') && !mimetype.includes('svg') ? 'image' : mimetype.startsWith('video/') ? 'video' : mimetype.startsWith('audio/') ? 'audio' : 'document');
      if (kind === 'image') content = { image: buffer, mimetype, caption };
      else if (kind === 'video') content = { video: buffer, mimetype, caption };
      else if (kind === 'audio') content = { audio: buffer, mimetype, ptt: !!media.voice };
      else content = { document: buffer, mimetype, fileName: String(media.fileName || media.filename || 'file'), caption };
    }
    if (body.typing && !media) {
      // Show "typing…" for a moment, like a person writing the reply.
      try {
        await this.sock.sendPresenceUpdate('composing', jid);
        await sleep(Math.min(2500, 500 + text.length * 25));
        await this.sock.sendPresenceUpdate('paused', jid);
      } catch { /* presence is optional */ }
    }
    // Replying to a particular message: WhatsApp shows the quoted message above the reply.
    const opts = body.quoted?.id ? { quoted: { key: { remoteJid: jid, id: String(body.quoted.id), fromMe: !!body.quoted.from_me }, message: { conversation: String(body.quoted.text || '') } } } : {};
    const sent = await withTimeout(this.sock.sendMessage(jid, content, opts), 90_000, 'send');
    if (sent?.key?.id) {
      this.sentIds.set(sent.key.id, true);
      if (sent.message) this.sentCache.set(sent.key.id, sent.message);
    }
    return { id: sent?.key?.id || null, to: jid, jid, phone: digits(jid), status: 'sent', timestamp: Math.floor(Date.now() / 1000) };
  }

  /** Blue ticks: tells the customer their messages were read. */
  async read(jid, ids) {
    this.needSock();
    const keys = (ids || []).filter(Boolean).slice(0, 100).map((id) => ({ remoteJid: jid, id: String(id), fromMe: false }));
    if (keys.length) await this.sock.readMessages(keys);
    return { ok: true, read: keys.length };
  }

  /** Whether a phone number has WhatsApp. */
  /**
   * Asks the phone for older messages of one chat (WhatsApp "on-demand history"). The phone must be online.
   * They arrive a few seconds later as a normal history batch. `oldest` is the oldest message Pilot has.
   */
  async history(jid, oldest, count = 50) {
    this.needSock();
    if (!jid || !oldest?.id) throw httpError(422, 'jid and the oldest message (id, from_me, timestamp) are required');
    const ts = Number(oldest.timestamp) || Math.floor(Date.now() / 1000);
    await withTimeout(this.sock.fetchMessageHistory(Math.max(1, Math.min(100, Number(count) || 50)),
      { remoteJid: jid, id: String(oldest.id), fromMe: !!oldest.from_me }, ts > 2e10 ? ts : ts * 1000), 20_000, 'history request');
    return { requested: true };
  }

  /** Names saved on the phone that this gateway knows. */
  contactList() {
    return [...this.contacts].map(([phone, c]) => ({ phone, name: c.name || null, notify: c.notify || null, verified: c.verified || null }));
  }

  /**
   * Reads the phone's contact names again: forgets the synced contact-list versions and downloads the full list
   * (the same thing WhatsApp does right after linking). Every known name is also re-sent to Pilot.
   */
  async refreshContacts() {
    this.needSock();
    const names = ['critical_block', 'critical_unblock_low', 'regular_high', 'regular_low', 'regular'];
    try {
      await this.auth.state.keys.set({ 'app-state-sync-version': Object.fromEntries(names.map((n) => [n, null])) });
      await withTimeout(this.sock.resyncAppState(names, true), 120_000, 'contact sync');
    } catch (err) {
      this.log.warn({ err: err.message }, 'contact resync failed; sending the names already known');
    }
    const all = this.contactList();
    for (let i = 0; i < all.length; i += 500) sendEvent(this.id, 'contacts', { contacts: all.slice(i, i + 500) });
    return { contacts: all.length };
  }

  async check(phone) {
    this.needSock();
    const [r] = (await withTimeout(this.sock.onWhatsApp(`${digits(phone)}@s.whatsapp.net`), 20_000, 'number check')) || [];
    return { phone: digits(phone), exists: !!r?.exists, jid: r?.jid || null };
  }

  /** Pin, archive, delete, mark unread, mute or block a chat on the phone too. */
  async chat(jid, action, last) {
    this.needSock();
    const lastMessages = last?.id ? [{ key: { remoteJid: jid, id: String(last.id), fromMe: !!last.from_me }, messageTimestamp: Number(last.timestamp) || Math.floor(Date.now() / 1000) }] : [];
    switch (action) {
      case 'pin': await this.sock.chatModify({ pin: true }, jid); break;
      case 'unpin': await this.sock.chatModify({ pin: false }, jid); break;
      case 'archive': await this.sock.chatModify({ archive: true, lastMessages }, jid); break;
      case 'unarchive': await this.sock.chatModify({ archive: false, lastMessages }, jid); break;
      case 'unread': await this.sock.chatModify({ markRead: false, lastMessages }, jid); break;
      case 'read': await this.sock.chatModify({ markRead: true, lastMessages }, jid); break;
      case 'mute': await this.sock.chatModify({ mute: 8 * 3600 * 1000 }, jid); break;
      case 'unmute': await this.sock.chatModify({ mute: null }, jid); break;
      case 'delete': await this.sock.chatModify({ delete: true, lastMessages }, jid); break;
      case 'clear': await this.sock.chatModify({ clear: { messages: lastMessages.map((x) => ({ id: x.key.id, fromMe: x.key.fromMe, timestamp: x.messageTimestamp })) } }, jid); break;
      case 'block': await this.sock.updateBlockStatus(jid, 'block'); break;
      case 'unblock': await this.sock.updateBlockStatus(jid, 'unblock'); break;
      default: throw httpError(422, 'Unknown chat action');
    }
    return { ok: true, action };
  }

  /** React to a message with an emoji (empty emoji removes the reaction). */
  async react(jid, id, fromMe, emoji) {
    this.needSock();
    await this.sock.sendMessage(jid, { react: { text: String(emoji || ''), key: { remoteJid: jid, id: String(id), fromMe: !!fromMe } } });
    return { ok: true };
  }

  /** Delete one of our messages for everyone. */
  async revoke(jid, id) {
    this.needSock();
    await this.sock.sendMessage(jid, { delete: { remoteJid: jid, id: String(id), fromMe: true } });
    return { ok: true };
  }

  async avatar(jid) {
    this.needSock();
    try {
      return await withTimeout(this.sock.profilePictureUrl(jid, 'image'), 15_000, 'avatar');
    } catch {
      return null;
    }
  }
}
