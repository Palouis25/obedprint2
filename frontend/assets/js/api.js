// Thin fetch wrapper: CSRF token handling, same-origin or cross-origin (credentials) modes, typed errors.
const cfg = window.OBEDPRINT_CONFIG || {};
export const API_BASE = String(cfg.apiBase ?? '/api').replace(/\/+$/, '');
const CROSS_ORIGIN = /^https?:\/\//i.test(API_BASE) && new URL(API_BASE).origin !== location.origin;
let csrf = null;

export class ApiError extends Error {
  constructor(status, message, fields = {}) { super(message); this.status = status; this.fields = fields; }
}
export const setCsrf = (t) => { if (t) csrf = t; };

async function send(method, path, { json, form, query } = {}, retried = false) {
  const url = API_BASE + path + (query ? '?' + new URLSearchParams(Object.entries(query).filter(([, v]) => v !== '' && v != null)) : '');
  const opts = { method, credentials: CROSS_ORIGIN ? 'include' : 'same-origin', headers: {} };
  if (method !== 'GET') {
    if (!csrf) { const r = await send('GET', '/csrf'); csrf = r.csrf; }
    opts.headers['X-CSRF-Token'] = csrf;
  }
  if (json !== undefined) { opts.headers['Content-Type'] = 'application/json'; opts.body = JSON.stringify(json); }
  if (form) opts.body = form;
  let res;
  try { res = await fetch(url, opts); } catch { throw new ApiError(0, 'Could not reach the server. Check your connection and try again.'); }
  if (res.status === 204) return null;
  let payload = null;
  try { payload = await res.json(); } catch { /* non-JSON */ }
  if (!res.ok || !payload || payload.ok === false) {
    const msg = payload?.error?.message || 'The server returned an unexpected response.';
    if (res.status === 403 && !retried && /security token/i.test(msg)) { csrf = null; return send(method, path, { json, form, query }, true); }
    throw new ApiError(res.status, msg, payload?.error?.fields || {});
  }
  if (payload.data?.csrf) csrf = payload.data.csrf;
  return payload.data;
}
export const api = {
  get: (p, query) => send('GET', p, { query }),
  post: (p, json) => send('POST', p, { json }),
  put: (p, json) => send('PUT', p, { json }),
  upload: (p, form) => send('POST', p, { form }),
  csrfToken: async () => {
    if (!csrf) csrf = (await send('GET', '/csrf')).csrf;
    return csrf;
  },
};

/** Downloads a protected file with the session cookie and saves it (links cannot carry the cookie header-free in all setups). */
export async function downloadFile(path, filename) {
  const res = await fetch(API_BASE + path, { credentials: CROSS_ORIGIN ? 'include' : 'same-origin' });
  if (!res.ok) { let m = 'Download failed.'; try { m = (await res.json()).error.message; } catch { /* ignore */ } throw new ApiError(res.status, m); }
  if (res.headers.get('content-type')?.includes('application/json')) {
    let payload;
    try { payload = await res.json(); } catch { throw new ApiError(res.status, 'The server returned an unexpected response.'); }
    const url = payload?.data?.download_url;
    try {
      const parsed = new URL(url);
      if (!payload?.ok || parsed.protocol !== 'https:' || !/^[a-z0-9-]+\.private\.blob\.vercel-storage\.com$/i.test(parsed.hostname)) {
        throw new Error();
      }
    } catch { throw new ApiError(res.status, 'The server returned an invalid download link.'); }
    window.location.assign(url);
    return;
  }
  const blob = await res.blob();
  const a = document.createElement('a');
  a.href = URL.createObjectURL(blob); a.download = filename || 'document'; document.body.appendChild(a); a.click(); a.remove();
  setTimeout(() => URL.revokeObjectURL(a.href), 2000);
}
