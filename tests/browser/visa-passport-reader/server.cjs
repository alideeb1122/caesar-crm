'use strict';

/*
 * VISA-PASSPORT-READER regression test support: a plain localhost-only static file server with two mounts, the real
 * `public/` tree at `/` (so the shipped reader script and the pinned PDF.js/Tesseract.js assets are served exactly as
 * production serves them) and this test's own harness page under `/_harness/`. No other path is served, and the server
 * never leaves this host. Dev/test tool only; not part of the shipped application or any build.
 */

const http = require('node:http');
const { createReadStream, statSync } = require('node:fs');
const { extname, join, resolve, sep } = require('node:path');

const ROOT = resolve(__dirname, '../../..');
const MOUNTS = { '/_harness/': __dirname, '/': join(ROOT, 'public') };

const TYPES = {
    '.html': 'text/html; charset=utf-8', '.js': 'text/javascript; charset=utf-8', '.mjs': 'text/javascript; charset=utf-8',
    '.css': 'text/css; charset=utf-8', '.json': 'application/json', '.wasm': 'application/wasm', '.map': 'application/json',
    '.pdf': 'application/pdf', '.png': 'image/png', '.jpg': 'image/jpeg', '.jpeg': 'image/jpeg', '.gz': 'application/gzip',
};

function resolveFile(url) {
    const path = decodeURIComponent(url.split('?')[0]);
    const mountPrefix = Object.keys(MOUNTS).sort((a, b) => b.length - a.length).find(prefix => path.startsWith(prefix));
    if (!mountPrefix) {
        return null;
    }
    const base = MOUNTS[mountPrefix];
    const relative = path.slice(mountPrefix.length) || 'harness.html';
    const full = resolve(base, relative);
    // Refuse traversal outside the chosen mount; this only ever serves files already committed to this worktree.
    if (full !== base && !full.startsWith(base + sep)) {
        return null;
    }
    return full;
}

function start(port) {
    return new Promise((done, fail) => {
        const server = http.createServer((request, response) => {
            const file = resolveFile(request.url || '/');
            let stat;
            try {
                stat = file ? statSync(file) : null;
            } catch {
                stat = null;
            }
            if (!stat || !stat.isFile()) {
                response.writeHead(404).end('Not found');
                return;
            }
            response.writeHead(200, { 'Content-Type': TYPES[extname(file).toLowerCase()] || 'application/octet-stream', 'Content-Length': stat.size });
            createReadStream(file).pipe(response);
        });
        server.on('error', fail);
        // 127.0.0.1 only: this server is never reachable from outside this machine.
        server.listen(port, '127.0.0.1', () => done(server));
    });
}

module.exports = { start };
