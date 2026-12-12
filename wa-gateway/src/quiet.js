// The Signal library inside Baileys prints whole session objects (including private keys) with console.*
// whenever a chat session opens or closes. Keep those out of the logs: they are secret and they flood the file.
const NOISY = /^(Closing session|Closing open session|Opening session|Removing old closed session|Session already (closed|open)|Decrypted message with closed session|Migrating session to)/i;
for (const level of ['log', 'info', 'warn', 'error', 'debug']) {
  const original = console[level].bind(console);
  console[level] = (...args) => {
    if (typeof args[0] === 'string' && NOISY.test(args[0].trim())) return;
    original(...args);
  };
}
