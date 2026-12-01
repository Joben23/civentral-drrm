'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const source = fs.readFileSync(path.join(__dirname, '../assets/js/dashboard-analytics.js'), 'utf8');
const metrics = {
    total_incidents: 4, active_incidents: 2, resolved_incidents: 1, closed_incidents: 1,
    resolved_and_closed: 2, average_response_time_seconds: 90.5, response_recorded: 1,
    active_warnings: 3, relief_distributions: 7, open_requests: 8
};
const period = {
    start_date: '2026-08-01', end_date: '2026-08-31',
    status_as_of: '2026-08-25T01:30:00+08:00', timezone: 'Asia/Manila'
};
const breakdowns = {
    by_day: { '2026-08-01': 1, '2026-08-02': 0, '2026-08-03': 3 },
    by_type: { 'Flood': 3, 'Road accident': 1 },
    by_status: { 'UNDER_REVIEW': 2, 'RESOLVED': 1, 'CLOSED': 1 }
};

function chartPanel(key) {
    const rows = [];
    const details = {};
    const canvas = { parentElement: { hidden: true, style: {} }, getContext: () => ({}) };
    const contents = {
        tbody: {
            replaceChildren() { rows.length = 0; },
            insertRow() {
                const row = [];
                rows.push(row);
                return {
                    append(heading) { row.push(heading); },
                    insertCell() {
                        const cell = {};
                        row.push(cell);
                        return cell;
                    }
                };
            }
        },
        canvas,
        details
    };
    return { dataset: { dashboardChart: key }, rows, details, canvas, querySelector: selector => contents[selector] };
}

function boot(responses, chartAvailable = true) {
    const fields = new Map();
    const field = (name) => {
        if (!fields.has(name)) fields.set(name, { classList: { add() {} } });
        return fields.get(name);
    };
    const cards = Object.keys(metrics).map(key => ({ dataset: { dashboardValue: key } }));
    const panels = Object.keys(breakdowns).map(chartPanel);
    const reports = [{ href: 'https://example.test/pages/drrm/operational-reports.php?period=monthly' }];
    const requests = [];
    const charts = [];
    let retry;
    field('[data-dashboard-retry]').addEventListener = (event, listener) => {
        assert.equal(event, 'click');
        retry = listener;
    };
    const root = {
        dataset: { endpoint: '../api/drrm/dashboard.php' },
        querySelector: field,
        querySelectorAll: selector => selector === '[data-dashboard-chart]' ? panels : cards
    };
    vm.runInNewContext(source, {
        URL,
        document: {
            documentElement: { classList: { contains: () => false } },
            getElementById: id => id === 'drrmAnalytics' ? root : null,
            querySelectorAll: () => reports,
            createElement: () => ({})
        },
        window: {
            Chart: chartAvailable ? class {
                constructor(canvas, config) { charts.push(config); }
            } : undefined
        },
        MutationObserver: class { observe() {} },
        fetch: async (url, request) => {
            requests.push([url, request]);
            const { status, data } = responses.shift();
            return { status, ok: status === 200, json: async () => ({ success: true, data }) };
        }
    });
    return { field, cards, panels, reports, requests, charts, retry };
}

function value(ui, name) {
    return ui.cards.find(card => card.dataset.dashboardValue === name).textContent;
}

const ok = (override = {}) => ({
    status: 200, data: { period, metrics: { ...metrics, ...override }, incident_breakdowns: breakdowns }
});
const afterRender = () => new Promise(resolve => setImmediate(resolve));

(async () => {
    const full = boot([ok()]);
    assert.equal(full.field('[data-dashboard-loading]').textContent, 'Loading operational metrics…');
    await afterRender();
    assert.equal(full.requests.length, 1);
    assert.equal(full.requests[0][0], '../api/drrm/dashboard.php');
    assert.equal(full.requests[0][1].credentials, 'same-origin');
    assert.equal(full.field('[data-dashboard-results]').hidden, false);
    assert.equal(value(full, 'total_incidents'), '4');
    assert.equal(value(full, 'resolved_and_closed'), '2');
    assert.equal(value(full, 'average_response_time_seconds'), '1 min 30.5 s');
    assert.equal(value(full, 'active_warnings'), '3');
    assert.equal(value(full, 'relief_distributions'), '7');
    assert.equal(value(full, 'open_requests'), '8');
    assert.match(full.field('[data-dashboard-period]').textContent, /August 1.+August 31.*2026.*Philippine time/);
    assert.match(full.field('[data-dashboard-as-of]').textContent, /Aug 25, 2026/);
    assert.match(full.field('[data-dashboard-detail="average_response_time_seconds"]').textContent, /^1 of 4 /);
    assert.match(full.reports[0].href, /period=monthly&start_date=2026-08-01/);
    assert.equal(full.charts.length, 3);
    Object.values(breakdowns).forEach((counts, index) => {
        assert.deepEqual(Array.from(full.charts[index].data.datasets[0].data), Object.values(counts));
        assert.deepEqual(full.panels[index].rows.map(row => Number(row[1].textContent)), Object.values(counts));
    });
    assert.deepEqual(Array.from(full.charts[2].data.labels), ['Under Review', 'Resolved', 'Closed']);

    const emptyCounts = Object.fromEntries(Object.keys(metrics).map(key => [key, 0]));
    const empty = boot([ok({ ...emptyCounts, average_response_time_seconds: null })]);
    await afterRender();
    assert.equal(value(empty, 'total_incidents'), '0');
    assert.equal(value(empty, 'average_response_time_seconds'), 'No recorded response');
    assert.match(empty.field('[data-dashboard-detail="average_response_time_seconds"]').textContent, /^0 of 0 /);
    assert.equal(empty.field('[data-dashboard-empty]').hidden, false);
    assert.equal(empty.field('[data-dashboard-charts]').hidden, true);
    assert.equal(empty.charts.length, 0);

    const unavailableChart = boot([ok({ average_response_time_seconds: 0 })], false);
    await afterRender();
    assert.equal(value(unavailableChart, 'average_response_time_seconds'), '0 s');
    assert.equal(unavailableChart.field('[data-dashboard-results]').hidden, false);
    assert.ok(unavailableChart.panels.every(panel => panel.details.open && panel.canvas.parentElement.hidden));
    assert.equal(unavailableChart.charts.length, 0);

    const retried = boot([{ status: 502 }, ok()]);
    await afterRender();
    assert.equal(retried.field('[data-dashboard-results]').hidden, true);
    assert.equal(retried.field('[data-dashboard-error]').hidden, false);
    assert.match(retried.field('[data-dashboard-error-message]').textContent, /could not be loaded/);
    await retried.retry();
    assert.equal(retried.requests.length, 2);
    assert.equal(retried.field('[data-dashboard-error]').hidden, true);
    assert.equal(retried.field('[data-dashboard-results]').hidden, false);

    for (const [status, message] of [[401, /session has ended/], [403, /require DRRM reporting access/]]) {
        const denied = boot([{ status }]);
        await afterRender();
        assert.equal(denied.field('[data-dashboard-results]').hidden, true);
        assert.match(denied.field('[data-dashboard-error-message]').textContent, message);
    }
    console.log('DrrmDashboardUi=PASS');
})().catch(error => {
    console.error(error);
    process.exitCode = 1;
});
