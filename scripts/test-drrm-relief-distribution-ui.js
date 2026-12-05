'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

const script = fs.readFileSync(path.join(__dirname, '../assets/js/drrm/relief-goods.js'), 'utf8');
const id = '00000000-0000-4000-8000-000000000301';
const record = {
  id, distribution_number: 'REL-' + id, destination_type: 'BARANGAY', status: 'RELEASED',
  barangay: { name: 'Barangay fixture' }, location: '<em>Covered court</em>',
  distributed_at: '2026-08-23T16:00:00Z', created_at: '2026-08-23T16:00:00Z',
  released_by_name: 'Test Officer', recorded_servings: 1,
  relief_distribution_items: [
    { relief_items: { item_name: 'Rice', unit: 'kg' }, quantity: '1.125' },
    { relief_items: { item_name: 'Rice', unit: 'kg' }, quantity: '0.875' },
    { relief_items: { item_name: 'Water', unit: 'bottles' }, quantity: 3 }
  ]
};

async function reliefUi(override = () => undefined) {
  const nodes = new Map();
  const requests = [];
  let token = 0;

  function element() {
    const listeners = new Map();
    const children = new Map();
    return {
      listeners, dataset: {}, values: {}, rows: [], value: '', innerHTML: '', textContent: '',
      elements: { namedItem(name) { return this[name] ||= element(); } },
      addEventListener(type, listener) { listeners.set(type, listener); },
      appendChild() {}, setAttribute() {}, removeAttribute() {}, reset() { this.values = {}; },
      showModal() { this.open = true; }, close() { this.open = false; },
      querySelectorAll() { return this.rows; },
      querySelector(selector) {
        if (!children.has(selector)) children.set(selector, element());
        return children.get(selector);
      }
    };
  }

  function node(selector) {
    if (!nodes.has(selector)) nodes.set(selector, element());
    return nodes.get(selector);
  }

  vm.runInNewContext(script, {
    window: { CiventralReliefGoodsConfig: { endpoint: '/api/relief-goods.php', csrfToken: 'fixture-csrf' } },
    document: {
      baseURI: 'http://localhost/civentral/', querySelector: node, querySelectorAll: () => [], createElement: element,
    },
    URL, URLSearchParams, Intl,
    FormData: class extends Map { constructor(form) { super(Object.entries(form.values)); } },
    fetch: async (url, options) => {
      const body = options.body ? JSON.parse(options.body) : null;
      requests.push({ url, options, body });
      const custom = override(url, body);
      if (custom) return custom;
      const data = body ? { distribution_number: record.distribution_number }
        : url.searchParams.get('view') === 'history' ? {
          rows: [record], page: Number(url.searchParams.get('page')), has_next: true,
        } : { release_request_token: 'server-token-' + ++token };
      return { ok: true, json: async () => ({ success: true, data }) };
    },
  });
  await new Promise(setImmediate);

  function dispatch(selector, type, event = {}) {
    const currentTarget = node(selector);
    return currentTarget.listeners.get(type)({
      preventDefault() {}, currentTarget, target: currentTarget, submitter: element(), ...event,
    });
  }

  function openDetails() {
    dispatch('#distributionBody', 'click', {
      target: { closest: () => ({ dataset: { distributionDetails: id } }) },
    });
  }

  return { node, dispatch, requests, openDetails };
}

test('shows Philippine time, quantities by unit, and escaped detail content', async () => {
  const ui = await reliefUi();
  const table = ui.node('#distributionBody').innerHTML;
  const expectedDate = new Intl.DateTimeFormat('en-PH', {
    dateStyle: 'medium', timeStyle: 'medium', timeZone: 'Asia/Manila',
  }).format(new Date(record.distributed_at));
  assert.ok(table.includes(expectedDate));
  assert.ok(table.includes('2 kg · 3 bottles'));
  assert.ok(table.includes('1 / 1'));
  ui.openDetails();
  assert.equal(ui.node('#distributionDetails').open, true);
  const details = ui.node('#distributionDetailsBody').innerHTML;
  assert.ok(details.includes('Test Officer'));
  assert.ok(details.includes('&lt;em&gt;Covered court&lt;/em&gt;'));
  assert.ok(details.includes('Receipt confirmed'));
});

test('search sends governed filters and pagination, and clear resets the form query', async () => {
  const ui = await reliefUi();
  const filters = {
    reference: record.distribution_number, barangay_id: id, status: 'RELEASED',
    relief_item_id: id, date_from: '2026-08-24', date_to: '2026-08-24',
  };
  ui.node('#distributionFilters').values = filters;
  ui.dispatch('#distributionFilters', 'submit');
  await new Promise(setImmediate);
  assert.deepEqual(Object.fromEntries(ui.requests.at(-1).url.searchParams), { ...filters, view: 'history', page: '1' });
  ui.dispatch('#nextDistributionPage', 'click');
  await new Promise(setImmediate);
  assert.equal(ui.requests.at(-1).url.searchParams.get('page'), '2');
  ui.dispatch('#distributionFilters', 'reset');
  await new Promise(setImmediate);
  assert.deepEqual(Object.fromEntries(ui.requests.at(-1).url.searchParams), { view: 'history', page: '1' });
});

test('reuses the server request token after an ambiguous release failure', async () => {
  let attempts = 0;
  const ui = await reliefUi((url, body) => {
    if (body?.action === 'release' && ++attempts === 1) return Promise.reject(new Error('Internal transport failure'));
  });
  const form = ui.node('#distributionForm');
  form.values = { destination_type: 'BARANGAY', destination_id: id, location: 'Covered court', notes: '' };
  form.rows = [{ querySelector: (selector) => ({ value: selector === 'select' ? id : '1' }) }];
  await ui.dispatch('#distributionForm', 'submit');
  assert.equal(ui.node('#reliefStatus').textContent, 'Request could not be completed. Try again.');
  await ui.dispatch('#distributionForm', 'submit');
  const releases = ui.requests.filter(({ body }) => body?.action === 'release');
  assert.equal(releases.length, 2);
  assert.equal(releases[0].body.client_reference, 'server-token-1');
  assert.deepEqual(releases[0].body, releases[1].body);
  assert.equal(releases[1].options.headers['X-CSRF-Token'], 'fixture-csrf');
  assert.ok(ui.node('#reliefStatus').textContent.includes(record.distribution_number));
});

test('submits only receipt identity of the destination and refreshes the record list', async () => {
  const ui = await reliefUi();
  ui.openDetails();
  const form = ui.node('#distributionReceiptForm');
  form.elements.namedItem('receiving_entity').value = 'Barangay response team';
  await ui.dispatch('#distributionReceiptForm', 'submit');
  const confirmation = ui.requests.find(({ body }) => body?.action === 'confirm_receipt');
  assert.deepEqual(confirmation.body, {
    action: 'confirm_receipt', distribution_id: id, receiving_entity: 'Barangay response team',
  });
  assert.equal(confirmation.options.headers['X-CSRF-Token'], 'fixture-csrf');
  assert.equal(ui.node('#distributionDetails').open, false);
  assert.equal(ui.requests.filter(({ url }) => url.searchParams.get('view') === 'history').length, 2);
});

test('allows the exact remaining decimal quantity after another household receives assistance', async () => {
  const distributionItemId = '00000000-0000-4000-8000-000000000401';
  const ui = await reliefUi((url, body) => {
    if (body || url.searchParams.has('view')) return;
    return {
      ok: true,
      json: async () => ({
        success: true,
        data: {
          distributions: [{
            ...record,
            status: 'RECEIVED',
            relief_distribution_items: [{ ...record.relief_distribution_items[0], id: distributionItemId, quantity: '0.300' }],
          }],
          beneficiaries: [{
            relief_distribution_beneficiaries: [{
              distribution_id: id,
              relief_distribution_beneficiary_items: [{ distribution_item_id: distributionItemId, quantity_received: '0.100' }],
            }],
          }],
        },
      }),
    };
  });
  const form = ui.node('#fixtureAssistanceForm');
  ui.dispatch('#beneficiaryBody', 'change', {
    target: { matches: () => true, closest: () => form, value: id },
  });
  assert.match(form.querySelector('.assistance-items').innerHTML, /Remaining: 0\.2<\/span>/);
  assert.match(form.querySelector('.assistance-items').innerHTML, /max="0\.2"/);
});
