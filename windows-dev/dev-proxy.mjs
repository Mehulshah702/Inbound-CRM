// Pilot dev proxy for Windows.
// PHP's built-in server on Windows answers one request at a time, so one slow page (an AI reply, a gateway call)
// would freeze every other tab. This small proxy listens on the main port (8030) and hands each request to the
// least-busy of several `php -S` workers. Same idea as the Windows desktop app (desktop/main.js), without Electron.
//
// Usage: node windows-dev/dev-proxy.mjs --port 8030 --workers 8040,8041,8042,8043
import http from 'node:http';

const arg = (name, def) => {
  const i = process.argv.indexOf('--' + name);
  return i > -1 ? process.argv[i + 1] : def;
};
const port = parseInt(arg('port', '8030'), 10);
const workers = String(arg('workers', '8040,8041,8042,8043')).split(',').map((p) => ({ port: parseInt(p, 10), busy: 0 }));

const pick = () => workers.reduce((a, b) => (b.busy < a.busy ? b : a));

const server = http.createServer((req, res) => {
  const w = pick();
  w.busy++;
  let done = false;
  const finish = () => { if (!done) { done = true; w.busy--; } };
  const up = http.request(
    { host: '127.0.0.1', port: w.port, method: req.method, path: req.url, headers: req.headers },
    (r) => {
      res.writeHead(r.statusCode || 502, r.headers);
      r.pipe(res);
      r.on('end', finish);
      r.on('error', finish);
    },
  );
  up.setTimeout(300000, () => up.destroy(new Error('worker timeout')));
  up.on('error', (e) => {
    finish();
    if (!res.headersSent) {
      res.writeHead(502, { 'content-type': 'text/plain; charset=utf-8' });
    }
    res.end('Pilot dev proxy: PHP worker on port ' + w.port + ' did not answer (' + e.message + '). Is start.ps1 still running?');
  });
  res.on('close', finish);
  req.pipe(up);
});

server.listen(port, '127.0.0.1', () => {
  console.log(`[dev-proxy] http://127.0.0.1:${port} -> PHP workers ${workers.map((w) => w.port).join(', ')}`);
});
