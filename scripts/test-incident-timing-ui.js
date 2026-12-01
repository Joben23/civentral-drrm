'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

class Element {
  constructor() {
    this.handlers = {};
    this.dataset = {};
    this.hidden = true;
    this.style = {};
  }

  addEventListener(event, handler) {
    this.handlers[event] = handler;
  }

  append() {}
  appendChild() {}
  replaceChildren() {}
}

const fields = [
  'reported_at', 'reviewed_at', 'verified_at', 'assigned_at', 'first_response_at',
  'response_time_seconds', 'resolved_at', 'resolution_time_seconds', 'closed_at',
];
const elements = new Map([
  ...fields.map(field => ['[data-detail-field="' + field + '"]', new Element()]),
  ...[
    'incident-table-body', 'incident-details-modal', 'detail-content', 'detail-status',
    'detail-load-status', 'refresh-incident-details',
  ].map(id => ['[data-' + id + ']', new Element()]),
]);

const document = {
  readyState: 'complete',
  body: new Element(),
  querySelector: selector => elements.get(selector) || null,
  querySelectorAll: selector => selector === '.incident-modal' ? [elements.get('[data-incident-details-modal]')] : [],
  createElement: () => new Element(),
  addEventListener() {},
};

const incidentId = '11111111-1111-4111-8111-111111111111';
let incident = {
  id: incidentId,
  incident_number: 'INC-2026-000001',
  status: 'RESPONDING',
  incident_type: { label: 'Flood' },
  severity: { label: 'Moderate' },
  reported_at: '2026-08-24T00:00:00Z',
  first_response_at: '2026-08-24T00:08:00Z',
  response_time_seconds: 480,
  resolved_at: null,
  resolution_time_seconds: null,
  status_history: [],
  response_logs: [],
  assignments: [],
};

const requests = [];
const window = {
  CiventralIncidentConfig: { detailsEndpoint: '/details', listEndpoint: '/list', summaryEndpoint: '/summary' },
  async fetch(url, options) {
    requests.push({ url, options });
    let data = incident;
    if (url === '/list') data = { incidents: [] };
    if (url === '/summary') data = { submitted: 0, under_review: 0, active_response: 0, resolved_today: 0, total: 0 };
    return { ok: true, json: async () => ({ success: true, data }) };
  },
};

const source = fs.readFileSync(path.join(__dirname, '../assets/js/incident-response.js'), 'utf8');
vm.runInNewContext(source, { document, window, URLSearchParams });

const fieldText = field => elements.get('[data-detail-field="' + field + '"]').textContent;
const flush = () => new Promise(resolve => setImmediate(resolve));

async function testTimingDetails() {
  await flush();
  const rowLink = { dataset: { viewIncident: incidentId } };
  const table = elements.get('[data-incident-table-body]');
  const content = elements.get('[data-detail-content]');
  const refresh = elements.get('[data-refresh-incident-details]');
  table.handlers.click({ target: { closest: () => rowLink } });

  assert.equal(content.hidden, true, 'Details are hidden while a fresh response is pending.');
  await flush();
  assert.equal(content.hidden, false);
  assert.equal(fieldText('response_time_seconds'), '8 minutes');
  assert.match(fieldText('first_response_at'), /\b8:08:00\b/);
  assert.equal(fieldText('resolved_at'), 'Not recorded');
  assert.equal(fieldText('resolution_time_seconds'), 'Not recorded');

  incident = {
    ...incident,
    status: 'RESOLVED',
    resolved_at: '2026-08-24T01:12:00Z',
    resolution_time_seconds: 4320,
  };
  refresh.handlers.click();
  assert.equal(refresh.disabled, true);
  await flush();
  assert.equal(refresh.disabled, false);
  assert.equal(fieldText('response_time_seconds'), '8 minutes');
  assert.equal(fieldText('resolution_time_seconds'), '1 hour 12 minutes');
  assert.equal(fieldText('closed_at'), 'Not recorded');
  assert.equal(requests.filter(request => request.url === '/details?id=' + incidentId).length, 2);
  assert.ok(requests.every(request => request.options.cache === 'no-store' && !request.options.method));

  incident = { ...incident, response_time_seconds: 39, resolution_time_seconds: '4320' };
  refresh.handlers.click();
  await flush();
  assert.equal(fieldText('response_time_seconds'), 'Less than 1 minute');
  assert.equal(fieldText('resolution_time_seconds'), 'Not recorded');
  console.log('IncidentTimingUi=PASS');
}

testTimingDetails().catch(error => {
  console.error(error);
  process.exitCode = 1;
});
