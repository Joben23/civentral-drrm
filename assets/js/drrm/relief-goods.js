(function () {
  'use strict';
  const config = window.CiventralReliefGoodsConfig || {};
  const state = { inventory: [], destinations: { barangays: [], evacuation_centers: [] }, distributions: [], beneficiaries: [] };
  let releaseRequestToken;
  let releaseInProgress = false;
  let historyFilters = new URLSearchParams();
  let historyPage = 1;
  let historyRows = [];
  let historyRequest = 0;
  let allocatedByDistributionItem = new Map();
  let receiptInProgress = false;
  const timestamps = new Intl.DateTimeFormat('en-PH', { dateStyle: 'medium', timeStyle: 'medium', timeZone: 'Asia/Manila' });
  const quantities = new Intl.NumberFormat('en-PH', { maximumFractionDigits: 3 });
  const quantityThousandths = (value) => Math.round(Number(value || 0) * 1000);
  const $ = (selector) => document.querySelector(selector);
  const escapeHtml = (value) => String(value ?? '').replace(/[&<>"']/g, (character) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#039;' }[character]));
  const message = (text, error) => { const node = $('#reliefStatus'); if (node) { node.textContent = text; node.className = `text-xs font-bold ${error ? 'text-rose-600' : 'text-slate-500'}`; } };
  async function request(method, body, params) {
    const options = { method, cache: method === 'GET' ? 'no-store' : 'default', headers: { Accept: 'application/json' } };
    if (body) {
      options.headers['Content-Type'] = 'application/json';
      options.headers['X-CSRF-Token'] = config.csrfToken || '';
      options.body = JSON.stringify(body);
    }
    const url = new URL(config.endpoint, document.baseURI);
    if (params) url.search = params;
    let response;
    let payload;
    try {
      response = await fetch(url, options);
      payload = await response.json();
    } catch {
      throw new Error('Request could not be completed. Try again.');
    }
    if (!response.ok || !payload?.success) throw new Error(payload?.message || 'Request could not be completed.');
    return payload.data;
  }

  function populateReleaseItems(select) {
    const selected = select.value;
    select.innerHTML = '<option value="">Select relief item</option>' + state.inventory.map((item) =>
      `<option value="${escapeHtml(item.id)}">${escapeHtml(item.item_name)} (${escapeHtml(item.unit)})</option>`
    ).join('');
    select.value = selected;
  }

  function renderHistoryFilters(items) {
    const filters = $('#distributionFilters');
    const choices = [
      ['barangay_id', 'All barangays', state.destinations.barangays || [], 'barangay_id', 'name'],
      ['relief_item_id', 'All relief items', items, 'id', 'item_name']
    ];
    for (const [name, prompt, rows, id, label] of choices) {
      const select = filters.elements.namedItem(name);
      const selected = select.value;
      select.innerHTML = `<option value="">${prompt}</option>` + rows.map((entry) =>
        `<option value="${escapeHtml(entry[id])}">${escapeHtml(entry[label])}</option>`
      ).join('');
      select.value = selected;
    }
  }

  function formatTimestamp(value) {
    if (!value) return 'Not recorded';
    const date = new Date(value);
    return Number.isNaN(date.getTime()) ? 'Not recorded' : timestamps.format(date);
  }

  function destinationName(record) {
    return record.destination_type === 'BARANGAY'
      ? record.barangay?.name || 'Barangay'
      : record.center?.name || 'Evacuation center';
  }

  function statusBadge(status) {
    const styles = {
      PREPARED: ['Prepared', 'bg-slate-100 text-slate-700'],
      RELEASED: ['Released', 'bg-blue-50 text-blue-800'],
      RECEIVED: ['Received', 'bg-emerald-50 text-emerald-800'],
      CANCELLED: ['Cancelled', 'bg-rose-50 text-rose-800']
    };
    const [label, color] = styles[status] || ['Unknown', 'bg-slate-100 text-slate-700'];
    return `<span class="rounded-md px-2 py-1 text-[10px] font-black ${color}">${label}</span>`;
  }

  function itemTotals(lines) {
    const totals = new Map();
    for (const line of lines) {
      const unit = line.relief_items?.unit || 'unit unspecified';
      totals.set(unit, (totals.get(unit) || 0) + quantityThousandths(line.quantity));
    }
    return [...totals].map(([unit, amount]) => `${quantities.format(amount / 1000)} ${unit}`).join(' · ');
  }

  function renderHistory(data) {
    historyRows = data.rows;
    historyPage = data.page;
    const historyStatus = $('#distributionHistoryStatus');
    historyStatus.className = 'text-xs font-bold text-slate-500';
    historyStatus.textContent = historyRows.length ? `Page ${historyPage}` : 'No distributions match these filters.';
    $('#previousDistributionPage').disabled = historyPage === 1;
    $('#nextDistributionPage').disabled = !data.has_next;
    $('#distributionBody').innerHTML = historyRows.map((record) => {
      const count = record.recorded_servings;
      return `<tr>
        <th scope="row" class="px-2 py-3 font-bold text-slate-800 break-all">${escapeHtml(record.distribution_number)}</th>
        <td class="px-2 py-3 text-slate-600">${escapeHtml(formatTimestamp(record.distributed_at))}</td>
        <td class="px-2 py-3"><span class="font-bold text-slate-800">${escapeHtml(destinationName(record))}</span>
          ${record.location ? `<span class="block text-slate-600">${escapeHtml(record.location)}</span>` : ''}</td>
        <td class="px-2 py-3 text-slate-600">${escapeHtml(itemTotals(record.relief_distribution_items || []) || '—')}</td>
        <td class="px-2 py-3 text-slate-600">${count == null ? '—' : `${count} / ${count}`}</td>
        <td class="px-2 py-3">${statusBadge(record.status)}</td>
        <td class="px-2 py-3"><button type="button" data-distribution-details="${escapeHtml(record.id)}"
          class="relief-secondary-button rounded-lg border border-slate-200 px-2 py-1 font-bold text-slate-600">Details</button></td>
      </tr>`;
    }).join('');
  }

  async function loadHistory() {
    const requestId = ++historyRequest;
    const params = new URLSearchParams(historyFilters);
    params.set('view', 'history');
    params.set('page', String(historyPage));
    const status = $('#distributionHistoryStatus');
    status.className = 'text-xs font-bold text-slate-500';
    status.textContent = 'Loading distribution records…';
    $('#distributionBody').innerHTML = '';
    $('#previousDistributionPage').disabled = true;
    $('#nextDistributionPage').disabled = true;
    try {
      const data = await request('GET', null, params);
      if (requestId === historyRequest) renderHistory(data);
    } catch (error) {
      if (requestId !== historyRequest) return;
      status.className = 'text-xs font-bold text-rose-600';
      status.textContent = error.message;
    }
  }

  function showDistributionDetails(record) {
    const dialog = $('#distributionDetails');
    const lines = record.relief_distribution_items || [];
    const count = record.recorded_servings;
    const completed = count != null;
    const releasedBy = record.released_by_name || record.responsible_user_reference;
    const confirmedBy = record.received_by_name || record.received_by_reference;
    const milestones = [
      ['Created', record.created_at, completed ? releasedBy : null],
      ['Released', completed ? record.distributed_at : null, completed ? releasedBy : null],
      ['Receipt confirmed', record.received_at, confirmedBy]
    ];
    if (record.status === 'CANCELLED') milestones.push(['Cancelled', null, null]);
    $('#distributionDetailsBody').innerHTML = `
      <div class="flex flex-wrap items-center gap-2"><strong class="break-all">${escapeHtml(record.distribution_number)}</strong>${statusBadge(record.status)}</div>
      <dl class="grid grid-cols-2 gap-3">
        <div><dt class="font-bold">Destination</dt><dd>${escapeHtml(destinationName(record))}</dd></div>
        <div><dt class="font-bold">Street or distribution site</dt><dd class="break-words">${escapeHtml(record.location || 'Not recorded')}</dd></div>
        <div><dt class="font-bold">Recorded households / servings</dt><dd>${completed ? `${count} / ${count}` : '—'}</dd></div>
        <div><dt class="font-bold">Received by / receiving organization</dt><dd class="break-words">${escapeHtml(record.receiving_entity || 'Not recorded')}</dd></div>
      </dl>
      <div><h3 class="font-black">Items</h3>
        <table class="mt-1 w-full text-left"><thead><tr><th scope="col">Item</th><th scope="col">Quantity</th><th scope="col">Unit</th></tr></thead>
          <tbody>${lines.map((line) => `<tr class="border-t border-slate-100"><td class="py-1">${escapeHtml(line.relief_items?.item_name || 'Item')}</td>
          <td>${quantities.format(line.quantity)}</td><td>${escapeHtml(line.relief_items?.unit || '—')}</td></tr>`).join('')}</tbody></table>
        <p class="mt-1">Total by unit · ${escapeHtml(itemTotals(lines) || '—')}</p>
      </div>
      <div><h3 class="font-black">History · Asia/Manila</h3>
        <dl class="mt-1 space-y-1">${milestones.map(([label, time, actor]) => `<div><dt class="inline font-bold">${label}</dt>
          <dd class="inline">${escapeHtml(formatTimestamp(time))}${actor ? ` · by ${escapeHtml(actor)}` : ''}</dd></div>`).join('')}</dl>
      </div>
      ${record.notes ? `<div><h3 class="font-black">Notes</h3><p class="whitespace-pre-wrap break-words">${escapeHtml(record.notes)}</p></div>` : ''}`;
    const form = $('#distributionReceiptForm');
    if (form) {
      form.hidden = record.status !== 'RELEASED';
      form.reset();
      form.dataset.distributionId = record.id;
    }
    $('#distributionDetailStatus').textContent = '';
    dialog.showModal();
  }

  const filtersForm = $('#distributionFilters');
  filtersForm.addEventListener('submit', (event) => {
    event.preventDefault();
    historyFilters = new URLSearchParams(new FormData(filtersForm));
    historyPage = 1;
    loadHistory();
  });
  filtersForm.addEventListener('reset', () => {
    historyFilters = new URLSearchParams();
    historyPage = 1;
    loadHistory();
  });
  $('#previousDistributionPage').addEventListener('click', () => {
    historyPage--;
    loadHistory();
  });
  $('#nextDistributionPage').addEventListener('click', () => {
    historyPage++;
    loadHistory();
  });
  $('#distributionBody').addEventListener('click', (event) => {
    const action = event.target.closest('[data-distribution-details]');
    if (!action) return;
    const record = historyRows.find((row) => row.id === action.dataset.distributionDetails);
    if (record) showDistributionDetails(record);
  });
  $('#distributionDetails').addEventListener('cancel', (event) => {
    if (receiptInProgress) event.preventDefault();
  });
  $('#distributionReceiptForm')?.addEventListener('submit', async (event) => {
    event.preventDefault();
    if (receiptInProgress) return;
    const form = event.currentTarget;
    const receivingEntity = form.elements.namedItem('receiving_entity').value;
    const status = $('#distributionDetailStatus');
    const dialog = $('#distributionDetails');
    const close = dialog.querySelector('form[method="dialog"] button');
    const restore = setBusy(event.submitter, 'Confirming…');
    receiptInProgress = true;
    close.disabled = true;
    status.textContent = '';
    try {
      await request('POST', {
        action: 'confirm_receipt',
        distribution_id: form.dataset.distributionId,
        receiving_entity: receivingEntity
      });
      dialog.close();
      await load();
      message('Distribution receipt confirmed.');
    } catch (error) {
      status.className = 'mt-2 text-xs font-bold text-rose-600';
      status.textContent = error.message;
    } finally {
      receiptInProgress = false;
      close.disabled = false;
      restore();
    }
  });

  function render(data) {
    state.inventory = Array.isArray(data.inventory) ? data.inventory : []; state.destinations = data.destinations || state.destinations;
    Object.entries(data.summary || {}).forEach(([key, value]) => { const node = $(`#summary-${key}`); if (node) node.textContent = value; });
    $('#inventoryBody').innerHTML = state.inventory.length ? state.inventory.map((item) => { const stock = Number(item.current_stock || 0); const reorderLevel = Number(item.reorder_level || 0); const out = stock === 0; const low = stock > 0 && stock <= reorderLevel; const status = out ? 'OUT OF STOCK' : (low ? 'LOW STOCK' : 'AVAILABLE'); const badge = out ? 'bg-slate-100 text-slate-700' : (low ? 'bg-amber-50 text-amber-700' : 'bg-emerald-50 text-emerald-700'); return `<tr><td class="px-2 py-3 font-black text-slate-700">${escapeHtml(item.item_name)}</td><td class="px-2 py-3 text-slate-500">${escapeHtml(item.category)}</td><td class="px-2 py-3 text-slate-500">${escapeHtml(item.unit)}</td><td class="px-2 py-3 text-right font-black text-slate-700">${stock}</td><td class="px-2 py-3 text-right text-slate-500">${reorderLevel}</td><td class="px-2 py-3"><span class="rounded-md px-2 py-1 text-[9px] font-black ${badge}">${status}</span></td></tr>`; }).join('') : '<tr><td colspan="6" class="px-2 py-8 text-center font-bold text-slate-400">No relief items recorded.</td></tr>';
    document.querySelectorAll('#receiveForm select[name="item_id"], .distribution-item select').forEach(populateReleaseItems);
    const history = Array.isArray(data.distributions) ? data.distributions : [];
    state.distributions = history;
    releaseRequestToken ||= data.release_request_token;
    renderHistoryFilters(data.history_items || []);
    const beneficiaryDestinations = Array.isArray(state.destinations.barangays) ? state.destinations.barangays : []; const beneficiarySelect = $('#beneficiaryBarangay'); if (beneficiarySelect) { beneficiarySelect.innerHTML = beneficiaryDestinations.length ? '<option value="">Select barangay</option>' + beneficiaryDestinations.map((entry) => `<option value="${escapeHtml(entry.barangay_id)}">${escapeHtml(entry.name)}</option>`).join('') : '<option value="" disabled>No barangays available</option>'; beneficiarySelect.disabled = beneficiaryDestinations.length === 0; }
    const beneficiarySummary = data.beneficiary_summary || {}; Object.entries(beneficiarySummary).forEach(([key, value]) => { const node = $(`#beneficiary-summary-${key}`); if (node) node.textContent = value; });
    const beneficiaries = Array.isArray(data.beneficiaries) ? data.beneficiaries : []; state.beneficiaries = beneficiaries;
    allocatedByDistributionItem = new Map();
    for (const beneficiary of beneficiaries) {
      for (const record of beneficiary.relief_distribution_beneficiaries || []) {
        for (const item of record.relief_distribution_beneficiary_items || []) {
          const id = item.distribution_item_id;
          const allocated = allocatedByDistributionItem.get(id) || 0;
          allocatedByDistributionItem.set(id, allocated + quantityThousandths(item.quantity_received));
        }
      }
    }
    $('#beneficiaryBody').innerHTML = beneficiaries.length ? beneficiaries.map((beneficiary) => { const barangay = beneficiaryDestinations.find((entry) => entry.barangay_id === beneficiary.barangay_id); const assistance = beneficiary.relief_distribution_beneficiaries || []; const usedDistributionIds = new Set(assistance.map((record) => record.distribution_id)); const served = assistance.some((record) => (record.relief_distribution_beneficiary_items || []).length > 0); const last = served ? assistance[0].served_at : null; const actualItems = served ? (assistance[0].relief_distribution_beneficiary_items || []).map((item) => `${item.relief_distribution_items?.relief_items?.item_name || 'Item'} x ${item.quantity_received}`).join(', ') : ''; const eligibleDistributions = history.filter((distribution) => ['RELEASED', 'RECEIVED'].includes(distribution.status) && !usedDistributionIds.has(distribution.id) && (distribution.relief_distribution_items || []).some((item) => quantityThousandths(item.quantity) - (allocatedByDistributionItem.get(item.id) || 0) > 0)); const eligibleOptions = eligibleDistributions.map((distribution) => { const destination = distribution.destination_type === 'BARANGAY' ? beneficiaryDestinations.find((entry) => entry.barangay_id === distribution.barangay_id) : (state.destinations.evacuation_centers || []).find((entry) => entry.evacuation_center_id === distribution.evacuation_center_id); return `<option value="${escapeHtml(distribution.id)}">${escapeHtml(destination?.name || 'Destination')} - ${escapeHtml(formatTimestamp(distribution.distributed_at))}</option>`; }).join(''); const action = config.canCreate && eligibleDistributions.length ? `<form class="assistance-form mt-1 min-w-[300px]" data-beneficiary-id="${escapeHtml(beneficiary.id)}"><select name="distribution_id" required class="w-full rounded border border-slate-200 px-2 py-1 text-[10px]"><option value="">Select distribution</option>${eligibleOptions}</select><div class="assistance-items mt-2 space-y-1"></div><button class="relief-action-button mt-2 rounded bg-brand-dark px-2 py-1 text-[9px] font-black text-white" type="submit">Record Assistance</button></form>` : (config.canCreate ? '<span class="text-[10px] font-bold text-slate-400">No eligible distribution</span>' : ''); return `<tr><td class="px-2 py-3 font-black text-slate-700">${escapeHtml(beneficiary.household_head_name)}</td><td class="px-2 py-3 text-slate-500">${escapeHtml(barangay?.name || 'Barangay')}</td><td class="px-2 py-3 text-slate-500">${escapeHtml(beneficiary.household_size)}</td><td class="px-2 py-3"><span class="rounded-md px-2 py-1 text-[9px] font-black ${served ? 'bg-emerald-50 text-emerald-700' : 'bg-slate-100 text-slate-700'}">${served ? 'SERVED' : 'NOT YET SERVED'}</span></td><td class="px-2 py-3 text-slate-500">${last ? `${escapeHtml(formatTimestamp(last))}<br>${escapeHtml(actualItems)}` : 'Not served'}</td><td class="px-2 py-3">${action}</td></tr>`; }).join('') : '<tr><td colspan="6" class="px-2 py-8 text-center font-bold text-slate-400">No beneficiary households registered.</td></tr>';
  }
  async function load() {
    message('Loading relief records…');
    await Promise.all([loadHistory(), loadOperations()]);
  }

  async function loadOperations() {
    try {
      render(await request('GET'));
      message('Relief records are current.');
    } catch (error) {
      message(error.message, true);
    }
  }
  function addItem() { const row = document.createElement('div'); row.className = 'distribution-item flex gap-2'; row.innerHTML = `<select required class="min-w-0 flex-1 rounded-lg border border-slate-200 px-3 py-2 text-xs"><option value="">Select relief item</option></select><input required type="number" min="0.001" step="0.001" placeholder="Qty" class="w-24 rounded-lg border border-slate-200 px-3 py-2 text-xs"><button type="button" class="relief-secondary-button remove-item rounded-lg border border-slate-200 px-3 text-slate-500" aria-label="Remove item"><i class="fa-solid fa-xmark"></i></button>`; row.querySelector('.remove-item').addEventListener('click', () => row.remove()); $('#distributionItems').appendChild(row); populateReleaseItems(row.querySelector('select')); }
  function renderAssistanceItems(form, distributionId) {
    const distribution = state.distributions.find((entry) => entry.id === distributionId);
    const container = form.querySelector('.assistance-items');
    if (!container) return;

    container.innerHTML = (distribution?.relief_distribution_items || []).map((item) => {
      const released = quantityThousandths(item.quantity);
      const remaining = Math.max(0, released - (allocatedByDistributionItem.get(item.id) || 0)) / 1000;
      return `<label class="assistance-item-row block rounded border border-slate-100 px-2 py-1 text-[10px] text-slate-600" data-distribution-item-id="${escapeHtml(item.id)}">
        <span class="font-bold">${escapeHtml(item.relief_items?.item_name || 'Item')}</span> <span>Released: ${released / 1000} | Remaining: ${remaining}</span>
        <input name="quantity_received" type="number" min="0" max="${remaining}" step="0.001" placeholder="0" class="mt-1 w-full rounded border border-slate-200 px-2 py-1 text-[10px]">
      </label>`;
    }).join('');
  }
  function setBusy(button, busyText) { if (!button) return () => {}; const original = button.innerHTML; button.disabled = true; button.setAttribute('aria-busy', 'true'); button.textContent = busyText; return () => { button.disabled = false; button.removeAttribute('aria-busy'); button.innerHTML = original; }; }
  $('#refreshRelief')?.addEventListener('click', async (event) => { const restore = setBusy(event.currentTarget, 'REFRESHING...'); try { await load(); } finally { restore(); } }); $('#addDistributionItem')?.addEventListener('click', addItem); if (config.canCreate) addItem();
  if (config.canCreate && $('#receiveForm')) { $('#receiveForm').insertAdjacentHTML('beforebegin', '<section class="rounded-2xl border border-slate-200/80 bg-white p-5 shadow-xs"><h2 class="text-sm font-black text-slate-800">Add Relief Item</h2><form id="itemForm" class="mt-4 grid grid-cols-1 gap-3 sm:grid-cols-2"><input name="item_name" maxlength="180" required placeholder="Item name" class="rounded-lg border border-slate-200 px-3 py-2 text-xs"><input name="category" maxlength="100" required placeholder="Category" class="rounded-lg border border-slate-200 px-3 py-2 text-xs"><input name="unit" maxlength="40" required placeholder="Unit" class="rounded-lg border border-slate-200 px-3 py-2 text-xs"><label class="text-[10px] font-bold text-slate-500">Minimum Stock Level<input name="reorder_level" type="number" min="0" step="0.001" value="0" required placeholder="Minimum stock level" class="mt-1 w-full rounded-lg border border-slate-200 px-3 py-2 text-xs"></label><button class="relief-action-button sm:col-span-2 w-full rounded-lg bg-slate-900 px-3 py-2.5 text-[10px] font-black uppercase tracking-wider text-white" type="submit"><i class="fa-solid fa-plus" aria-hidden="true"></i> Add item</button></form></section>'); }
  $('#receiveForm')?.addEventListener('submit', async (event) => { event.preventDefault(); const formElement = event.currentTarget; const form = new FormData(formElement); const restore = setBusy(event.submitter, 'RECEIVING...'); try { await request('POST', { action: 'receive', item_id: form.get('item_id'), quantity: form.get('quantity'), source: form.get('source'), reference_note: form.get('reference_note') }); formElement.reset(); await load(); message('Stock received.'); } catch (error) { message(error.message, true); } finally { restore(); } });
  $('#itemForm')?.addEventListener('submit', async (event) => { event.preventDefault(); const formElement = event.currentTarget; const form = new FormData(formElement); const restore = setBusy(event.submitter, 'ADDING...'); try { await request('POST', { action: 'create_item', item_name: form.get('item_name'), category: form.get('category'), unit: form.get('unit'), reorder_level: form.get('reorder_level') }); formElement.reset(); await load(); message('Relief item added.'); } catch (error) { message(error.message, true); } finally { restore(); } });
  $('#distributionForm')?.addEventListener('submit', async (event) => {
    event.preventDefault();
    if (releaseInProgress) return;
    if (!releaseRequestToken) {
      message('Refresh relief records before releasing goods.', true);
      return;
    }
    const formElement = event.currentTarget;
    const form = new FormData(formElement);
    const items = [...formElement.querySelectorAll('.distribution-item')].map((row) => ({
      item_id: row.querySelector('select').value,
      quantity: row.querySelector('input').value
    }));
    releaseInProgress = true;
    const restore = setBusy(event.submitter, 'RELEASING...');
    try {
      const result = await request('POST', {
        action: 'release', client_reference: releaseRequestToken,
        destination_type: form.get('destination_type'), destination_id: form.get('destination_id'),
        location: form.get('location'), notes: form.get('notes'), items
      });
      releaseRequestToken = null;
      formElement.reset();
      $('#distributionItems').innerHTML = '';
      addItem();
      await load();
      message(`Goods released. ${result.distribution_number}`);
    } catch (error) {
      message(error.message, true);
    } finally {
      releaseInProgress = false;
      restore();
    }
  });
  $('#distributionForm select[name="destination_type"]')?.addEventListener('change', (event) => { const entries = event.target.value === 'BARANGAY' ? state.destinations.barangays : state.destinations.evacuation_centers; $('#distributionForm select[name="destination_id"]').innerHTML = '<option value="">Destination</option>' + (entries || []).map((entry) => `<option value="${escapeHtml(entry.barangay_id || entry.evacuation_center_id)}">${escapeHtml(entry.name)}</option>`).join(''); });
  $('#beneficiaryForm')?.addEventListener('submit', async (event) => { event.preventDefault(); const formElement = event.currentTarget; const form = new FormData(formElement); const restore = setBusy(event.submitter, 'REGISTERING...'); try { await request('POST', { action: 'register_beneficiary', household_head_name: form.get('household_head_name'), barangay_id: form.get('barangay_id'), household_size: form.get('household_size'), contact_number: form.get('contact_number'), location_notes: form.get('location_notes'), registration_notes: form.get('registration_notes') }); formElement.reset(); await load(); message('Beneficiary registered.'); } catch (error) { message(error.message, true); } finally { restore(); } });
  $('#beneficiaryBody')?.addEventListener('change', (event) => { if (event.target.matches('select[name="distribution_id"]')) renderAssistanceItems(event.target.closest('.assistance-form'), event.target.value); });
  $('#beneficiaryBody')?.addEventListener('submit', async (event) => { const formElement = event.target.closest('.assistance-form'); if (!formElement) return; event.preventDefault(); const form = new FormData(formElement); const items = [...formElement.querySelectorAll('.assistance-item-row')].map((row) => ({ distribution_item_id: row.dataset.distributionItemId, quantity_received: row.querySelector('input').value })).filter((item) => Number(item.quantity_received) > 0); const restore = setBusy(event.submitter, 'RECORDING...'); try { await request('POST', { action: 'record_assistance', beneficiary_id: formElement.dataset.beneficiaryId, distribution_id: form.get('distribution_id'), items }); await load(); message('Assistance recorded.'); } catch (error) { message(error.message, true); } finally { restore(); } });
  load();
}());
