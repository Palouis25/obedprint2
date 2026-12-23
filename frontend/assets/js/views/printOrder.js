import { api, ApiError, API_BASE } from '../api.js';
import { state } from '../store.js';
import { html, money, esc, field, choice, checkbox, busy, showErrors, clearErrors, toast, debounce, fmtBytes, $, $$ } from '../lib.js';
import { navigate } from '../main.js';
import { colourLabel, sidesLabel, chargeLabel } from './shared.js';

export const title = 'New print order';

export async function render(root, { query }) {
  const data = await api.get('/services');
  const cfg = state.config;
  const exts = cfg.allowed_extensions;
  if (!data.services.length) { root.innerHTML = html`<div class="container section"><div class="alert info">Printing services have not been set up yet. Please check back soon.</div></div>`.s; return; }
  const initial = data.services.find((s) => String(s.service_id) === String(query.service)) || data.services[0];

  root.innerHTML = html`<div class="container section"><div class="section-head"><p class="eyebrow">Printing</p><h1>New print order</h1>
    <p>Upload your document, choose your options and submit. You pay at the shop when you collect.</p></div>
    <div class="split"><form id="po" class="card" novalidate enctype="multipart/form-data">
      <div class="field"><label for="f-service_id">Service</label><select id="f-service_id" name="service_id" aria-describedby="err-f-service_id">${data.services.map((s) => html`<option value="${s.service_id}"${s.service_id === initial.service_id ? ' selected' : ''}>${s.service_name}</option>`)}</select><p class="field-error" id="err-f-service_id" role="alert"></p></div>
      <fieldset><legend>Paper size</legend><div class="choice-row" id="g-paper"></div><p class="field-error" id="err-f-paper_size_id" role="alert"></p></fieldset>
      <div class="two-col">
        <fieldset><legend>Colour</legend><div class="choice-row" id="g-colour"></div><p class="field-error" id="err-f-colour_mode" role="alert"></p></fieldset>
        <fieldset><legend>Sides</legend><div class="choice-row" id="g-sides"></div><p class="field-error" id="err-f-sides" role="alert"></p></fieldset>
      </div>
      <div class="two-col">${field({ name: 'pages', label: 'Number of pages', type: 'number', value: '1', required: true, hint: 'Pages in your document. The shop will verify this.', attrs: 'min="1" max="10000" inputmode="numeric"' })}
        ${field({ name: 'copies', label: 'Copies', type: 'number', value: '1', required: true, attrs: 'min="1" max="1000" inputmode="numeric"' })}</div>
      ${data.finishing.length ? html`<fieldset><legend>Finishing (optional)</legend><div class="stack">${data.finishing.map((f) => html`<label class="checkbox-card"><input type="checkbox" name="finishing_ids[]" value="${f.finishing_id}"><span><strong>${f.name}</strong> <span class="muted">${money(f.charge)} ${chargeLabel(f.charge_type)}</span>${f.description ? html`<br><span class="muted small">${f.description}</span>` : ''}</span></label>`)}</div><p class="field-error" id="err-f-finishing_ids" role="alert"></p></fieldset>` : ''}
      <div class="field"><span class="label" id="file-label">Document</span>
        <div class="file-drop" id="drop"><input type="file" id="f-file" name="file" aria-labelledby="file-label" aria-describedby="file-hint err-f-file" accept="${exts.map((e) => '.' + e).join(',')}">
          <p class="small muted" id="file-hint">Accepted: ${exts.map((e) => e.toUpperCase()).join(', ')}. Maximum ${fmtBytes(cfg.max_upload_bytes)}.</p><p id="file-name" class="small"></p></div>
        <p class="field-error" id="err-f-file" role="alert"></p></div>
      ${field({ name: 'contact_phone', label: 'Contact phone', type: 'tel', value: state.user.phone || '', autocomplete: 'tel' })}
      ${field({ name: 'customer_note', label: 'Notes for the shop (optional)', textarea: true, attrs: 'maxlength="1000"' })}
      <button class="btn btn-primary" type="submit" id="submit-btn">Submit order</button>
    </form>
    <aside class="estimate sticky" aria-live="polite"><h3>Price estimate</h3><div id="est"><p class="note">Choose your options to see the estimate.</p></div></aside></div></div>`.s;

  const form = $('#po', root);
  const rulesFor = () => data.services.find((s) => String(s.service_id) === form.elements.service_id.value)?.rules || [];
  const cur = (n) => form.querySelector(`input[name="${n}"]:checked`)?.value;

  function syncOptions() {
    const rules = rulesFor();
    const sel = { paper_size_id: cur('paper_size_id'), colour_mode: cur('colour_mode'), sides: cur('sides') };
    const ok = (k, v) => rules.some((r) => String(r[k]) === String(v) && Object.entries(sel).every(([k2, v2]) => k2 === k || !v2 || String(r[k2]) === String(v2)));
    const paperSizes = [...new Map(rules.map((r) => [r.paper_size_id, r.paper_size])).entries()];
    const draw = (id, name, items, selected) => { $(id, root).innerHTML = items.map(([v, l]) => choice(name, v, l, String(v) === String(selected), !ok(name, v)).s).join(''); };
    // if the current selection is impossible, fall back to the first available rule
    if (rules.length && !rules.some((r) => String(r.paper_size_id) === String(sel.paper_size_id) && r.colour_mode === sel.colour_mode && r.sides === sel.sides)) {
      const f = rules[0]; sel.paper_size_id = f.paper_size_id; sel.colour_mode = f.colour_mode; sel.sides = f.sides;
    }
    draw('#g-paper', 'paper_size_id', paperSizes, sel.paper_size_id);
    draw('#g-colour', 'colour_mode', [['bw', colourLabel('bw')], ['colour', colourLabel('colour')]], sel.colour_mode);
    draw('#g-sides', 'sides', [['single', sidesLabel('single')], ['double', sidesLabel('double')]], sel.sides);
    if (!rules.length) $('#g-paper', root).innerHTML = '<p class="alert warn">No prices are published for this service yet.</p>';
  }

  const est = $('#est', root);
  function body() {
    const o = { service_id: form.elements.service_id.value, paper_size_id: cur('paper_size_id'), colour_mode: cur('colour_mode'), sides: cur('sides'),
      pages: form.elements.pages.value, copies: form.elements.copies.value, finishing_ids: $$('input[name="finishing_ids[]"]:checked', form).map((c) => c.value) };
    return o;
  }
  let seq = 0;
  const updateEstimate = debounce(async () => {
    const my = ++seq; const o = body();
    if (!o.paper_size_id || !/^\d+$/.test(o.pages) || !/^\d+$/.test(o.copies) || +o.pages < 1 || +o.copies < 1) { est.innerHTML = '<p class="note">Enter the number of pages and copies.</p>'; return; }
    try {
      const r = await api.post('/estimate', o); if (my !== seq) return; const c = r.calc;
      est.innerHTML = html`<p class="total">${money(c.total)}</p><dl>
        <dt>${c.billable_units} ${c.unit_basis}${c.billable_units === 1 ? '' : 's'} &times; ${r.spec.copies} cop${r.spec.copies === 1 ? 'y' : 'ies'} @ ${money(c.unit_price)}</dt><dd>${money(c.printing_subtotal)}</dd>
        ${c.finishing_lines.map((l) => html`<dt>${l.label}</dt><dd>${money(l.amount)}</dd>`)}</dl>
        ${c.minimum_charge_applied ? html`<p class="note">A minimum charge applies to this job.</p>` : ''}
        <p class="note">This is an estimate. The shop confirms the final price after reviewing your document. You pay at the shop.</p>`.s;
    } catch (e) { if (my !== seq) return; est.innerHTML = `<p class="note">${esc(e.fields?.colour_mode || e.message)}</p>`; }
  }, 250);

  syncOptions(); updateEstimate();
  form.addEventListener('change', (e) => { if (e.target.name === 'service_id') { $$('input[type=radio]', form).forEach((r) => { r.checked = false; }); } if (['service_id', 'paper_size_id', 'colour_mode', 'sides'].includes(e.target.name)) syncOptions(); if (e.target.type !== 'file') updateEstimate(); });
  form.addEventListener('input', (e) => { if (['pages', 'copies'].includes(e.target.name)) updateEstimate(); });

  const fileInput = $('#f-file', root);
  fileInput.addEventListener('change', () => {
    const f = fileInput.files[0]; const slot = $('#err-f-file', root); slot.textContent = '';
    $('#file-name', root).textContent = f ? `${f.name} (${fmtBytes(f.size)})` : '';
    if (!f) return;
    const ext = f.name.split('.').pop().toLowerCase();
    if (!exts.includes(ext)) slot.textContent = `This file type is not accepted. Allowed: ${exts.join(', ').toUpperCase()}.`;
    else if (f.size > cfg.max_upload_bytes) slot.textContent = `This file is larger than ${fmtBytes(cfg.max_upload_bytes)}.`;
  });

  form.addEventListener('submit', async (e) => {
    e.preventDefault(); clearErrors(form);
    const f = fileInput.files[0];
    if (!f) { showErrors(form, { fields: { file: 'Please choose a document to upload.' } }); return; }
    const btn = $('#submit-btn', root); busy(btn, true, 'Uploading and submitting');
    try {
      let r;
      if (window.OBEDPRINT_CONFIG?.blobUploads) {
        const { upload } = await import('../blob-upload.client.js');
        const csrf = await api.csrfToken();
        const ext = f.name.split('.').pop().toLowerCase();
        const pathname = `uploads/${state.user.id}/${crypto.randomUUID()}/${encodeURIComponent(f.name)}`;
        const blob = await upload(pathname, f, {
          access: 'private',
          handleUploadUrl: `${API_BASE}/blob-upload`,
          contentType: f.type || 'application/octet-stream',
          clientPayload: JSON.stringify({ original_name: f.name }),
          headers: { 'X-CSRF-Token': csrf },
        });
        let registered = false;
        try {
          await api.post('/blob-upload', { action: 'register', url: blob.url, original_name: f.name });
          registered = true;
          r = await api.post('/orders/print', {
            ...body(),
            contact_phone: form.elements.contact_phone.value,
            customer_note: form.elements.customer_note.value,
            blob_url: blob.url,
          });
        } catch (err) {
          if (!registered || (err instanceof ApiError && err.status >= 400 && err.status < 500)) {
            try { await api.post('/blob-upload', { action: 'discard', url: blob.url }); }
            catch (cleanupError) { console.error('Could not clean up failed document upload:', cleanupError); }
          }
          throw err;
        }
      } else {
        const o = body(); const fd = new FormData();
        Object.entries(o).forEach(([k, v]) => fd.append(k, Array.isArray(v) ? v.join(',') : v));
        fd.append('contact_phone', form.elements.contact_phone.value); fd.append('customer_note', form.elements.customer_note.value); fd.append('file', f);
        r = await api.upload('/orders/print', fd);
      }
      toast(`Order ${r.order_ref} submitted.`, 'ok'); navigate('/orders/' + encodeURIComponent(r.order_ref));
    }
    catch (err) { if (err instanceof ApiError) showErrors(form, err); else throw err; } finally { busy(btn, false); }
  });
}
