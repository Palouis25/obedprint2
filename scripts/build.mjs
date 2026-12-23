// Builds the static frontend for Vercel (or any static host): copies frontend/ to dist/, writes dist/config.js from
// the API_BASE_URL environment variable and injects a Content-Security-Policy that allows exactly that API origin.
//
//   API_BASE_URL=/api                                   -> same-origin; Vercel rewrites /api/* to the PHP backend (see vercel.json)
//   API_BASE_URL=https://api.example.com/api            -> direct cross-origin calls (backend needs ALLOWED_ORIGINS + SESSION_SAMESITE=None)
import { cpSync, rmSync, mkdirSync, readFileSync, writeFileSync, existsSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';

const root = join(dirname(fileURLToPath(import.meta.url)), '..');
const out = join(root, process.env.BUILD_OUT_DIR || 'dist');
const apiBase = (process.env.API_BASE_URL || '/api').trim().replace(/\/+$/, '');

function fail(msg) { console.error('Build failed: ' + msg); process.exit(1); }
if (process.env.VERCEL && apiBase !== '/api') fail('Vercel deployments must use API_BASE_URL=/api so the PHP API and Blob upload function stay same-origin.');
let apiOrigin = null;
if (/^https?:\/\//i.test(apiBase)) {
  let u; try { u = new URL(apiBase); } catch { fail(`API_BASE_URL is not a valid URL: ${apiBase}`); }
  const local = ['localhost', '127.0.0.1', '[::1]'].includes(u.hostname);
  if (u.protocol !== 'https:' && !local) fail('API_BASE_URL must use https:// outside localhost.');
  if (process.env.VERCEL && local) fail('API_BASE_URL must not point at localhost in a production (Vercel) build.');
  apiOrigin = u.origin;
} else if (!apiBase.startsWith('/')) fail('API_BASE_URL must be a path such as /api or a full https:// URL.');

rmSync(out, { recursive: true, force: true });
mkdirSync(out, { recursive: true });
cpSync(join(root, 'frontend'), out, { recursive: true });

// config.js: JSON.stringify output is safe inside a JS file; also escape "</" defensively.
const blobUploads = Boolean(process.env.VERCEL);
writeFileSync(join(out, 'config.js'), `window.OBEDPRINT_CONFIG = ${JSON.stringify({ apiBase, blobUploads }).replace(/</g, '\\u003c')};\n`);

if (blobUploads) {
  await build({
    entryPoints: [join(root, 'frontend/assets/js/blob-upload.client.js')],
    outfile: join(out, 'assets/js/blob-upload.client.js'),
    bundle: true,
    format: 'esm',
    platform: 'browser',
    target: 'es2020',
  });
}

const blobOrigin = blobUploads ? ' https://*.blob.vercel-storage.com' : '';
const csp = ["default-src 'self'", "script-src 'self'", "style-src 'self'", "img-src 'self' data: https:", "font-src 'self'",
  `connect-src 'self'${apiOrigin ? ' ' + apiOrigin : ''}${blobOrigin}`, "base-uri 'self'", "form-action 'self'", "object-src 'none'"].join('; ');
const indexPath = join(out, 'index.html');
let index = readFileSync(indexPath, 'utf8');
if (!index.includes('<meta charset="utf-8">')) fail('index.html is missing the charset meta tag.');
index = index.replace('<meta charset="utf-8">', `<meta charset="utf-8">\n  <meta http-equiv="Content-Security-Policy" content="${csp}">`);
writeFileSync(indexPath, index);

if (!existsSync(join(out, 'assets/js/main.js'))) fail('main.js missing from output.');
console.log(`Frontend built into ${out}`);
console.log(`  API base : ${apiBase}${apiOrigin ? ' (cross-origin)' : ' (same-origin path)'}`);
