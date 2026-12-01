const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

const script = fs.readFileSync(path.join(__dirname, '../assets/js/drrm-operational-report-export.js'), 'utf8');
const selections = {
  period: 'custom', start_date: '2026-12-01', end_date: '2026-12-07',
  barangay_id: '00000000-0000-4000-8000-000000001001',
  incident_type: 'FLOOD', incident_status: 'RESOLVED', incident_severity: 'HIGH',
  relief_item_id: '00000000-0000-4000-8000-000000002001',
  warning_type: 'FLOOD', warning_status: 'EXPIRED', coordination_status: 'IN_PROGRESS',
};

function setup(response) {
  const status = { textContent: '', hidden: true };
  const requests = [];
  const downloads = [];
  const link = { click() { downloads.push(this.download); }, remove() {} };
  const controls = ['pdf', 'xlsx'].map(format => ({
    dataset: { exportFormat: format },
    disabled: false,
    addEventListener(_, callback) { this.click = callback; },
  }));
  const form = {
    dataset: { reportExport: '../../api/drrm/operational-report-export.php' },
    querySelector: () => status,
    querySelectorAll: () => controls,
    reportValidity: () => true,
    filters: { ...selections },
  };
  class TestUrl extends URL {
    static createObjectURL() { return 'blob:test'; }
    static revokeObjectURL() {}
  }
  vm.runInNewContext(script, {
    document: {
      querySelector: () => form,
      createElement: () => link,
      body: { appendChild() {} },
    },
    window: { location: { href: 'https://test.example/pages/drrm/operational-reports.php' }, setTimeout() {} },
    URL: TestUrl,
    URLSearchParams,
    FormData: function (source) { return Object.entries(source.filters); },
    fetch: async url => { requests.push(url); return response; },
  });
  return { status, requests, downloads, controls, form };
}

test('exports the currently selected P3 filters and uses the validated attachment filename', async () => {
  const name = 'drrm-operational-report-2026-12-01-to-2026-12-07.xlsx';
  const page = setup({
    ok: true,
    headers: new Headers({
      'Content-Type': 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
      'Content-Disposition': 'attachment; filename="' + name + '"',
    }),
    blob: async () => new Blob(['fixture']),
  });
  page.controls[1].click();
  assert.ok(page.controls.every(button => button.disabled));
  await new Promise(setImmediate);
  assert.deepEqual(Object.fromEntries(page.requests[0].searchParams), { ...selections, format: 'xlsx' });
  assert.equal(page.requests[0].pathname, '/api/drrm/operational-report-export.php');
  assert.deepEqual(page.downloads, [name]);
  assert.ok(page.controls.every(button => !button.disabled));
  assert.deepEqual(page.form.filters, selections);
});

test('shows the safe server error and restores the controls without downloading', async () => {
  const message = 'This report is too large. Use a shorter period or narrower filters.';
  const page = setup({ ok: false, json: async () => ({ success: false, message }) });
  page.controls[0].click();
  await new Promise(setImmediate);
  assert.equal(page.requests[0].searchParams.get('format'), 'pdf');
  assert.equal(page.status.textContent, message);
  assert.deepEqual(page.downloads, []);
  assert.ok(page.controls.every(button => !button.disabled));
});

test('rejects an unexpected response or an unsafe attachment name', async () => {
  const page = setup({
    ok: true,
    headers: new Headers({
      'Content-Type': 'application/pdf', 'Content-Disposition': 'attachment; filename="../incident.pdf"',
    }),
  });
  page.controls[0].click();
  await new Promise(setImmediate);
  assert.equal(page.status.textContent, 'The operational report could not be exported. Try again.');
  assert.deepEqual(page.downloads, []);
});
