import { del, head, issueSignedToken, presignUrl } from '@vercel/blob';
import { handleUpload } from '@vercel/blob/client';
import { timingSafeEqual } from 'node:crypto';

const TYPES = {
  pdf: ['application/pdf', 'application/octet-stream'],
  docx: ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'application/zip', 'application/octet-stream'],
  xlsx: ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'application/zip', 'application/octet-stream'],
  pptx: ['application/vnd.openxmlformats-officedocument.presentationml.presentation', 'application/zip', 'application/octet-stream'],
  doc: ['application/msword', 'application/x-ole-storage', 'application/vnd.ms-office', 'application/octet-stream', 'application/CDFV2'],
  jpg: ['image/jpeg'],
  jpeg: ['image/jpeg'],
  png: ['image/png'],
};

function appOrigin() {
  if (!process.env.VERCEL_URL) throw new Error('VERCEL_URL is not configured.');
  return `https://${process.env.VERCEL_URL}`;
}

async function readBody(req) {
  if (req.body && typeof req.body === 'object') return req.body;
  let raw = '';
  for await (const chunk of req) raw += chunk;
  return JSON.parse(raw);
}

async function sessionFor(req) {
  const cookie = req.headers.cookie;
  if (!cookie) return null;
  const response = await fetch(`${appOrigin()}/api/auth/me`, {
    headers: { cookie },
    cache: 'no-store',
  });
  if (!response.ok) return null;
  const payload = await response.json();
  return payload?.ok ? payload.data : null;
}

function validCsrf(req, expected) {
  const sent = req.headers['x-csrf-token'];
  if (typeof sent !== 'string' || typeof expected !== 'string') return false;
  const a = Buffer.from(sent);
  const b = Buffer.from(expected);
  return a.length === b.length && timingSafeEqual(a, b);
}

async function appConfig() {
  const response = await fetch(`${appOrigin()}/api/config`, { cache: 'no-store' });
  const payload = await response.json();
  if (!response.ok || !payload?.ok) throw new Error('Could not read upload settings.');
  return payload.data;
}

function safeOriginalName(name) {
  return typeof name === 'string'
    && name.length > 0
    && name.length <= 255
    && name !== '.'
    && name !== '..'
    && !/[\/\\\x00-\x1f\x7f]/.test(name)
    && !/\.(php\d?|phtml|phar|exe|js|sh|bat|cmd|html?|svg)(\.|$)/i.test(name);
}

function validUploadPathname(pathname, customerId, originalName) {
  const parts = pathname.split('/');
  if (parts.length !== 4
      || parts[0] !== 'uploads'
      || parts[1] !== String(customerId)
      || !/^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/i.test(parts[2])) {
    return false;
  }
  try {
    return parts[3] === originalName || decodeURIComponent(parts[3]) === originalName;
  } catch {
    return false;
  }
}

function isPrivateBlobUrl(value) {
  try {
    const url = new URL(value);
    return url.protocol === 'https:'
      && !url.port
      && !url.username
      && !url.password
      && !url.hash
      && /^[a-z0-9-]+\.private\.blob\.vercel-storage\.com$/i.test(url.hostname);
  } catch {
    return false;
  }
}

function validInternalToken(req) {
  const expected = process.env.OBEDPRINT_INTERNAL_TOKEN;
  const sent = req.headers['x-internal-token'];
  if (typeof expected !== 'string' || !expected || typeof sent !== 'string') return false;
  const a = Buffer.from(sent);
  const b = Buffer.from(expected);
  return a.length === b.length && timingSafeEqual(a, b);
}

async function presignBlobDownload(req, body) {
  if (!validInternalToken(req)) {
    return { status: 403, body: { ok: false, error: { message: 'Not authorized.' } } };
  }
  if (typeof body.url !== 'string' || typeof body.pathname !== 'string' || !isPrivateBlobUrl(body.url)) {
    return { status: 422, body: { ok: false, error: { message: 'Invalid document details.' } } };
  }
  const token = process.env.BLOB_READ_WRITE_TOKEN;
  if (!token) throw new Error('BLOB_READ_WRITE_TOKEN is not configured.');
  const blob = await head(body.url, { token });
  const urlPathname = decodeURIComponent(new URL(blob.url).pathname.slice(1));
  if (!isPrivateBlobUrl(blob.url) || urlPathname !== body.pathname) {
    return { status: 404, body: { ok: false, error: { message: 'Document not found.' } } };
  }

  const validUntil = Date.now() + 60_000;
  const signedToken = await issueSignedToken({
    token,
    pathname: body.pathname,
    operations: ['get'],
    validUntil,
  });
  const { presignedUrl } = await presignUrl(signedToken, {
    access: 'private',
    operation: 'get',
    pathname: body.pathname,
    validUntil,
    useCache: false,
  });
  const downloadUrl = new URL(presignedUrl);
  downloadUrl.searchParams.set('download', '1');
  return { status: 200, body: { ok: true, data: { download_url: downloadUrl.toString() } } };
}

async function registerBlob(req, body) {
  const session = await sessionFor(req);
  if (session?.user?.type !== 'customer') {
    return { status: 401, body: { ok: false, error: { message: 'Please sign in again.' } } };
  }
  if (!validCsrf(req, session.csrf)) {
    return { status: 403, body: { ok: false, error: { message: 'Security token missing or expired. Refresh and try again.' } } };
  }
  if (typeof body.url !== 'string' || !safeOriginalName(body.original_name)) {
    return { status: 422, body: { ok: false, error: { message: 'The uploaded document details are invalid.' } } };
  }

  const token = process.env.BLOB_READ_WRITE_TOKEN;
  if (!token) throw new Error('BLOB_READ_WRITE_TOKEN is not configured.');
  const blob = await head(body.url, { token });
  if (!isPrivateBlobUrl(blob.url)) {
    if (new URL(blob.url).hostname.endsWith('.public.blob.vercel-storage.com')) {
      await del(blob.url, { token });
    }
    return { status: 422, body: { ok: false, error: { message: 'Document storage must be private.' } } };
  }
  const config = await appConfig();
  const ext = body.original_name.split('.').pop().toLowerCase();
  const allowed = config.allowed_extensions || [];
  if (!allowed.includes(ext)
      || !validUploadPathname(blob.pathname, session.user.id, body.original_name)
      || blob.size < 1
      || blob.size > Number(config.max_upload_bytes)
      || !TYPES[ext]?.includes(blob.contentType)) {
    return { status: 422, body: { ok: false, error: { message: 'The uploaded document is invalid or exceeds the allowed size.' } } };
  }

  const response = await fetch(`${appOrigin()}/api/internal/blob-upload`, {
    method: 'POST',
    headers: {
      'content-type': 'application/json',
      'x-internal-token': process.env.OBEDPRINT_INTERNAL_TOKEN || '',
    },
    body: JSON.stringify({
      customer_id: session.user.id,
      url: blob.url,
      pathname: blob.pathname,
      original_name: body.original_name,
      mime_type: blob.contentType,
      file_size: blob.size,
    }),
  });
  const payload = await response.json();
  if (!response.ok || !payload?.ok) {
    throw new Error(payload?.error?.message || 'Could not register the uploaded document.');
  }
  return { status: 200, body: { ok: true, data: { uploaded: true } } };
}

async function discardBlob(req, body) {
  const session = await sessionFor(req);
  if (session?.user?.type !== 'customer') {
    return { status: 401, body: { ok: false, error: { message: 'Please sign in again.' } } };
  }
  if (!validCsrf(req, session.csrf)) {
    return { status: 403, body: { ok: false, error: { message: 'Security token missing or expired. Refresh and try again.' } } };
  }
  if (typeof body.url !== 'string') {
    return { status: 422, body: { ok: false, error: { message: 'The uploaded document is invalid.' } } };
  }
  const token = process.env.BLOB_READ_WRITE_TOKEN;
  const blob = await head(body.url, { token });
  if (!blob.pathname.startsWith(`uploads/${session.user.id}/`) || !isPrivateBlobUrl(blob.url)) {
    return { status: 404, body: { ok: false, error: { message: 'Uploaded document not found.' } } };
  }
  await del(blob.url, { token });
  const response = await fetch(`${appOrigin()}/api/internal/blob-upload`, {
    method: 'POST',
    headers: {
      'content-type': 'application/json',
      'x-internal-token': process.env.OBEDPRINT_INTERNAL_TOKEN || '',
    },
    body: JSON.stringify({ action: 'discard', customer_id: session.user.id, url: blob.url }),
  });
  const payload = await response.json();
  if (!response.ok || !payload?.ok) {
    throw new Error(payload?.error?.message || 'Could not discard the uploaded document.');
  }
  return { status: 200, body: { ok: true, data: { discarded: true } } };
}

export default async function handler(req, res) {
  if (req.method !== 'POST') {
    res.setHeader('Allow', 'POST');
    return res.status(405).json({ ok: false, error: { message: 'Method not allowed.' } });
  }

  try {
    const body = await readBody(req);
    if (body.action === 'presign-download') {
      const result = await presignBlobDownload(req, body);
      return res.status(result.status).json(result.body);
    }
    if (body.action === 'register') {
      const result = await registerBlob(req, body);
      return res.status(result.status).json(result.body);
    }
    if (body.action === 'discard') {
      const result = await discardBlob(req, body);
      return res.status(result.status).json(result.body);
    }

    if (body.type !== 'blob.generate-client-token') {
      return res.status(400).json({ ok: false, error: { message: 'Invalid upload request.' } });
    }

    const session = await sessionFor(req);
    if (session?.user?.type !== 'customer') {
      return res.status(401).json({ ok: false, error: { message: 'Please sign in before uploading.' } });
    }
    if (!validCsrf(req, session.csrf)) {
      return res.status(403).json({ ok: false, error: { message: 'Security token missing or expired. Refresh and try again.' } });
    }

    const result = await handleUpload({
      request: req,
      body,
      onBeforeGenerateToken: async (pathname, clientPayload) => {
        let metadata;
        try { metadata = JSON.parse(clientPayload || ''); } catch { metadata = null; }
        const name = metadata?.original_name;
        const config = await appConfig();
        const ext = typeof name === 'string' ? name.split('.').pop().toLowerCase() : '';
        const allowed = config.allowed_extensions || [];
        if (!safeOriginalName(name)
            || !allowed.includes(ext)
              || !validUploadPathname(pathname, session.user.id, name)) {
          throw new Error('The requested document upload is invalid.');
        }
        return {
          allowedContentTypes: TYPES[ext],
          maximumSizeInBytes: Number(config.max_upload_bytes),
            addRandomSuffix: false,
        };
      },
    });
    return res.status(200).json(result);
  } catch (error) {
    console.error('Blob upload request failed:', error);
    const message = error instanceof Error ? error.message : 'Upload failed.';
    return res.status(400).json({ ok: false, error: { message } });
  }
}
