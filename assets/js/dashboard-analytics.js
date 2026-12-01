(() => {
    const dashboard = document.getElementById('drrmAnalytics');
    if (!dashboard) return;

    const find = (selector) => dashboard.querySelector(selector);
    const results = find('[data-dashboard-results]');
    const loading = find('[data-dashboard-loading]');
    const errorPanel = find('[data-dashboard-error]');
    const errorMessage = find('[data-dashboard-error-message]');
    const retry = find('[data-dashboard-retry]');
    const asOf = find('[data-dashboard-as-of]');
    const number = new Intl.NumberFormat('en-PH');
    const seconds = new Intl.NumberFormat('en-PH', { maximumFractionDigits: 2 });
    const calendarDate = new Intl.DateTimeFormat('en-PH', {
        month: 'short', day: 'numeric', timeZone: 'UTC'
    });
    const chartPanels = dashboard.querySelectorAll('[data-dashboard-chart]');
    const charts = [];

    function formatDuration(value) {
        if (value === null) return 'No recorded response';
        const minutes = Math.floor(value / 60);
        const remainder = Math.round((value - minutes * 60) * 100) / 100;
        return minutes > 0 ? minutes + ' min ' + seconds.format(remainder) + ' s' : seconds.format(value) + ' s';
    }

    function formatStatus(code) {
        return code.toLowerCase().split('_').map(word => word.charAt(0).toUpperCase() + word.slice(1)).join(' ');
    }

    function chartTheme() {
        return document.documentElement.classList.contains('dark')
            ? { text: '#cbd5e1', grid: '#334155', accent: '#86b6f6' }
            : { text: '#475569', grid: '#e2e8f0', accent: '#176b87' };
    }

    function renderChart(panel, rows) {
        const key = panel.dataset.dashboardChart;
        const daily = key === 'by_day';
        const label = daily
            ? date => calendarDate.format(new Date(date + 'T00:00:00Z'))
            : key === 'by_status' ? formatStatus : value => value;

        const table = panel.querySelector('tbody');
        table.replaceChildren();
        for (const [category, count] of rows) {
            const row = table.insertRow();
            const heading = document.createElement('th');
            heading.scope = 'row';
            heading.className = 'py-1 font-normal';
            heading.textContent = label(category);
            row.append(heading);
            const cell = row.insertCell();
            cell.className = 'py-1 text-right tabular-nums';
            cell.textContent = number.format(count);
        }

        const details = panel.querySelector('details');
        const canvas = panel.querySelector('canvas');
        const container = canvas.parentElement;
        try {
            if (typeof window.Chart !== 'function' || !canvas.getContext('2d')) {
                details.open = true;
                return;
            }
            if (!daily) container.style.height = Math.max(224, rows.length * 27 + 44) + 'px';
            container.hidden = false;
            const theme = chartTheme();
            const chart = new window.Chart(canvas, {
                type: daily ? 'line' : 'bar',
                data: {
                    labels: rows.map(([category]) => label(category)),
                    datasets: [{
                        label: 'Incidents',
                        data: rows.map(([, count]) => count),
                        borderColor: theme.accent,
                        backgroundColor: theme.accent,
                        borderRadius: 4,
                        pointRadius: 2
                    }]
                },
                options: {
                    animation: false,
                    indexAxis: daily ? 'x' : 'y',
                    maintainAspectRatio: false,
                    plugins: { legend: { display: false } },
                    scales: {
                        [daily ? 'x' : 'y']: {
                            grid: { display: false },
                            ticks: { color: theme.text, autoSkip: daily, maxRotation: 0 }
                        },
                        [daily ? 'y' : 'x']: {
                            beginAtZero: true,
                            grid: { color: theme.grid },
                            ticks: { color: theme.text, precision: 0 }
                        }
                    }
                }
            });
            charts.push(chart);
        } catch {
            container.hidden = true;
            details.open = true;
        }
    }

    function render(data) {
        const { period, metrics, incident_breakdowns: breakdowns } = data;
        const formatDate = (date, options) => new Intl.DateTimeFormat('en-PH', options).format(new Date(date));
        const first = formatDate(period.start_date + 'T00:00:00Z', { month: 'long', day: 'numeric', timeZone: 'UTC' });
        const last = formatDate(period.end_date + 'T00:00:00Z', { month: 'long', day: 'numeric', year: 'numeric', timeZone: 'UTC' });
        find('[data-dashboard-period]').textContent = 'Current calendar month · ' + first + ' – ' + last + ' · Philippine time';
        const checkedAt = formatDate(period.status_as_of, { dateStyle: 'medium', timeStyle: 'short', timeZone: period.timezone });
        asOf.textContent = 'Statuses checked ' + checkedAt + ' (Philippine time)';
        asOf.hidden = false;

        for (const link of document.querySelectorAll('[data-dashboard-report]')) {
            const url = new URL(link.href);
            url.searchParams.set('start_date', period.start_date);
            link.href = url.href;
        }
        for (const value of dashboard.querySelectorAll('[data-dashboard-value]')) {
            const key = value.dataset.dashboardValue;
            value.textContent = key === 'average_response_time_seconds'
                ? formatDuration(metrics[key])
                : number.format(metrics[key]);
        }
        const resolved = number.format(metrics.resolved_incidents);
        const closed = number.format(metrics.closed_incidents);
        find('[data-dashboard-detail="resolved_and_closed"]').textContent =
            resolved + ' resolved · ' + closed + ' closed among incidents reported this month';
        const recorded = number.format(metrics.response_recorded);
        const total = number.format(metrics.total_incidents);
        find('[data-dashboard-detail="average_response_time_seconds"]').textContent =
            recorded + ' of ' + total + ' incidents with recorded first response';

        const hasIncidents = metrics.total_incidents > 0;
        find('[data-dashboard-empty]').hidden = hasIncidents;
        find('[data-dashboard-charts]').hidden = !hasIncidents;
        results.hidden = false;
        if (hasIncidents) {
            for (const panel of chartPanels) {
                renderChart(panel, Object.entries(breakdowns[panel.dataset.dashboardChart]));
            }
        }
    }

    async function load() {
        retry.disabled = true;
        errorPanel.hidden = true;
        loading.textContent = 'Loading operational metrics…';
        results.hidden = true;
        let failure = 'The DRRM dashboard could not be loaded. Try again.';
        try {
            const response = await fetch(dashboard.dataset.endpoint, {
                headers: { Accept: 'application/json' }, credentials: 'same-origin', cache: 'no-store'
            });
            if (response.status === 401) failure = 'Your session has ended. Sign in to view operational metrics.';
            if (response.status === 403) failure = 'Citywide operational metrics require DRRM reporting access.';
            if (!response.ok) throw new Error('Dashboard request failed');
            const payload = await response.json();
            if (payload.success !== true) throw new Error('Dashboard data unavailable');
            render(payload.data);
            loading.textContent = 'Operational metrics loaded.';
            loading.classList.add('sr-only');
        } catch {
            results.hidden = true;
            asOf.hidden = true;
            loading.textContent = '';
            errorMessage.textContent = failure;
            errorPanel.hidden = false;
        } finally {
            retry.disabled = false;
        }
    }

    retry.addEventListener('click', load);
    new MutationObserver(() => {
        const theme = chartTheme();
        for (const chart of charts) {
            for (const axis of Object.values(chart.options.scales)) {
                axis.ticks.color = theme.text;
                if (axis.grid.display !== false) axis.grid.color = theme.grid;
            }
            for (const dataset of chart.data.datasets) {
                dataset.borderColor = theme.accent;
                dataset.backgroundColor = theme.accent;
            }
            chart.update('none');
        }
    }).observe(document.documentElement, { attributes: true, attributeFilter: ['class'] });

    load();
})();
