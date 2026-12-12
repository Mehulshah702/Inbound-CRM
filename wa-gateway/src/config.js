import 'dotenv/config';
import path from 'node:path';

// The .env file is written for you by Pilot (php artisan pilot:gateway-env) every time Pilot starts.
const required = (name) => {
  const v = (process.env[name] || '').trim();
  if (!v || v.startsWith('change-me')) {
    console.error(`[config] Missing ${name}. Start Pilot with ./start.sh, or run "php artisan pilot:gateway-env > wa-gateway/.env".`);
    process.exit(1);
  }
  return v;
};
const int = (name, def) => {
  const n = parseInt(process.env[name] ?? '', 10);
  return Number.isFinite(n) ? n : def;
};

export const config = {
  port: int('PORT', 3101),
  host: process.env.HOST || '127.0.0.1',
  apiKey: required('GATEWAY_API_KEY'),
  webhookUrl: required('CRM_WEBHOOK_URL'),
  webhookSecret: required('WEBHOOK_SECRET'),
  dataDir: path.resolve(process.env.DATA_DIR || './data'),
  maxMediaMb: int('MAX_MEDIA_MB', 64),              // bigger files stay on the phone
  syncHistory: !['0', 'false', 'no', 'off'].includes(String(process.env.WA_SYNC_HISTORY ?? 'true').toLowerCase()), // older chats after linking
  mediaRetentionDays: int('MEDIA_RETENTION_DAYS', 7), // Pilot keeps its own copy of every file
  restoreStaggerMs: int('RESTORE_STAGGER_SECONDS', 3) * 1000,
  maxRssMb: int('MAX_RSS_MB', 900),
  logLevel: process.env.LOG_LEVEL || 'info',
  browserName: process.env.BROWSER_NAME || 'Pilot Business Suite',
};

export const sessionsDir = path.join(config.dataDir, 'sessions');
export const mediaDir = path.join(config.dataDir, 'media');
export const outboxDir = path.join(config.dataDir, 'outbox');
export const stateFile = path.join(config.dataDir, 'sessions.json');
export const lockFile = path.join(config.dataDir, 'gateway.lock');
