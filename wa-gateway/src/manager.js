import fs from 'node:fs';
import path from 'node:path';
import { fetchLatestBaileysVersion } from 'baileys';
import { hasSavedLogin } from './auth-state.js';
import { config, mediaDir, sessionsDir, stateFile } from './config.js';
import { logger } from './logger.js';
import { Session } from './session.js';

const ID_RE = /^[A-Za-z0-9_-]{1,64}$/;
export const isValidSessionId = (id) => ID_RE.test(String(id || ''));

class Manager {
  constructor() {
    this.sessions = new Map();
    this.waVersion = undefined; // undefined = Baileys' bundled version
    this.versionCheckedAt = null;
    this.shuttingDown = false;
    fs.mkdirSync(sessionsDir, { recursive: true });
    fs.mkdirSync(mediaDir, { recursive: true });
  }

  get(id, create = false) {
    let s = this.sessions.get(id);
    if (!s && create) {
      s = new Session(id, this);
      this.sessions.set(id, s);
    }
    return s || null;
  }

  list() {
    return [...this.sessions.values()].map((s) => s.info());
  }

  /** Remember which sessions should be running, so a restart brings them back. */
  saveDesired() {
    if (this.shuttingDown) return;
    const ids = [...this.sessions.values()].filter((s) => s.wantRunning).map((s) => s.id);
    try {
      fs.writeFileSync(`${stateFile}.tmp`, JSON.stringify({ running: ids, saved_at: new Date().toISOString() }));
      fs.renameSync(`${stateFile}.tmp`, stateFile);
    } catch (err) {
      logger.error({ err: err.message }, 'could not save sessions.json');
    }
  }

  readDesired() {
    try {
      return JSON.parse(fs.readFileSync(stateFile, 'utf8')).running || [];
    } catch {
      return null; // first run of v2: fall back to "every folder with a login"
    }
  }

  async refreshVersion() {
    try {
      const { version, isLatest } = await fetchLatestBaileysVersion();
      if (Array.isArray(version) && version.length === 3) {
        const changed = String(version) !== String(this.waVersion);
        this.waVersion = version;
        this.versionCheckedAt = new Date().toISOString();
        if (changed) logger.info({ version: version.join('.'), isLatest }, 'using WhatsApp Web version');
      }
    } catch (err) {
      logger.warn({ err: err.message }, 'could not fetch latest WhatsApp Web version, keeping current');
    }
  }

  /** Bring back every session that was running before the restart, a few seconds apart. */
  async restore() {
    const dirs = fs.readdirSync(sessionsDir).filter((d) => isValidSessionId(d) && hasSavedLogin(path.join(sessionsDir, d)));
    const desired = this.readDesired();
    const ids = desired === null ? dirs : desired.filter((id) => dirs.includes(id));
    logger.info({ count: ids.length }, 'restoring sessions');
    for (const id of ids) {
      if (this.shuttingDown) return;
      this.get(id, true)
        .start()
        .catch((err) => logger.error({ session: id, err: err.message }, 'restore failed'));
      await new Promise((r) => setTimeout(r, config.restoreStaggerMs));
    }
    this.saveDesired();
  }

  startTimers() {
    // Session watchdog
    setInterval(() => {
      for (const s of this.sessions.values()) s.watchdog().catch((err) => logger.error({ session: s.id, err: err.message }, 'watchdog failed'));
    }, 60_000).unref();

    // WhatsApp Web version: an outdated version is a common reason for ALL numbers dropping at once.
    setInterval(() => this.refreshVersion(), 6 * 3_600_000).unref();

    // Memory guard: restart cleanly (logins are kept) instead of being killed by the OS.
    if (config.maxRssMb > 0) {
      setInterval(() => {
        const rss = Math.round(process.memoryUsage().rss / 1048576);
        if (rss > config.maxRssMb) {
          logger.error({ rssMb: rss, limitMb: config.maxRssMb }, 'memory limit reached, restarting gracefully');
          process.emit('SIGTERM');
        }
      }, 60_000).unref();
    }

    // Media cleanup (Pilot keeps its own copy of every file)
    const cleanup = () => {
      const cutoff = Date.now() - config.mediaRetentionDays * 86400_000;
      for (const dir of fs.readdirSync(mediaDir)) {
        const full = path.join(mediaDir, dir);
        if (!fs.statSync(full).isDirectory()) continue;
        for (const f of fs.readdirSync(full, { withFileTypes: true })) {
          if (!f.isFile()) continue;
          const p = path.join(full, f.name);
          try {
            if (fs.statSync(p).mtimeMs < cutoff) fs.rmSync(p);
          } catch {
            /* ignore */
          }
        }
      }
    };
    setInterval(() => { try { cleanup(); } catch (err) { logger.warn({ err: err.message }, 'media cleanup failed'); } }, 6 * 3_600_000).unref();
  }

  async stopAll() {
    this.shuttingDown = true;
    await Promise.allSettled([...this.sessions.values()].map((s) => s.stop({ keepDesired: true })));
  }
}

export const manager = new Manager();
