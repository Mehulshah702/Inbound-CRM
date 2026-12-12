import fs from 'node:fs';
import { lockFile } from './config.js';

/**
 * Only ONE gateway process may hold the WhatsApp logins.
 * Two processes with the same session files kick each other off
 * (disconnect reason 440 "connectionReplaced") and every number drops.
 */
const alive = (pid) => {
  try {
    process.kill(pid, 0);
    return true;
  } catch (e) {
    return e.code === 'EPERM';
  }
};

export function acquireLock() {
  try {
    const pid = parseInt(fs.readFileSync(lockFile, 'utf8'), 10);
    if (pid && pid !== process.pid && alive(pid)) {
      console.error(`[lock] Another gateway (pid ${pid}) is already running with this DATA_DIR. Exiting.`);
      console.error(`[lock] If that is wrong, delete ${lockFile} and start again.`);
      process.exit(2);
    }
  } catch {
    /* no lock file */
  }
  fs.writeFileSync(lockFile, String(process.pid));
  const release = () => {
    try {
      if (parseInt(fs.readFileSync(lockFile, 'utf8'), 10) === process.pid) fs.unlinkSync(lockFile);
    } catch {
      /* ignore */
    }
  };
  process.on('exit', release);
  return release;
}
