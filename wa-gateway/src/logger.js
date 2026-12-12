import pino from 'pino';
import { config } from './config.js';

export const logger = pino({ level: config.logLevel, base: undefined, timestamp: pino.stdTimeFunctions.isoTime });

// Baileys is very chatty; keep its own logs quieter than ours.
export const baileysLogger = logger.child(
  { module: 'baileys' },
  { level: config.logLevel === 'debug' || config.logLevel === 'trace' ? config.logLevel : 'warn' },
);
