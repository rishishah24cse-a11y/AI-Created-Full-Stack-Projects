window.NexusAnalytics = (function () {
  let charts = [];

  function destroyCharts() {
    charts.forEach(c => { try { c.destroy(); } catch (_) {} });
    charts = [];
  }

  async function renderReportsView(container, days = 30) {
    destroyCharts();
    container.innerHTML = `<div class="muted">Loading real-data analytics for last ${days} days...</div>`;
    const data = await window.NexusAPI.get(`backend/api/analytics.php?days=${days}`);
    const esc = window.NexusUtils.esc;

    container.innerHTML = `
      <div class="section-header">
        <div>
          <h2 class="section-title">Reports &amp; Analytics</h2>
          <div class="section-subtitle">
            Reporting Period: Last ${data.reporting_period_days} days | Generated: ${esc(data.generated_at_utc)} UTC | Coverage: ${esc(data.data_coverage_note)}
          </div>
        </div>
        <div style="display:flex;gap:8px;align-items:center;">
          <select id="analytics-days" class="select" style="width:130px;">
            <option value="7" ${days === 7 ? 'selected' : ''}>Last 7 Days</option>
            <option value="30" ${days === 30 ? 'selected' : ''}>Last 30 Days</option>
            <option value="90" ${days === 90 ? 'selected' : ''}>Last 90 Days</option>
          </select>
          <button id="btn-export-analytics-json" class="btn btn-sm">Export JSON</button>
          <button id="btn-export-analytics-csv" class="btn btn-sm">Export CSV</button>
        </div>
      </div>

      <div class="kpi-grid">
        <div class="kpi-card"><div class="kpi-label">Incidents (${days}d)</div><div class="kpi-value">${data.kpis.total_incidents_period}</div><div class="kpi-meta">${data.kpis.active_incidents} currently active</div></div>
        <div class="kpi-card"><div class="kpi-label">Avg Resolution Time</div><div class="kpi-value">${data.avg_resolution_minutes !== null ? data.avg_resolution_minutes + 'm' : 'N/A'}</div><div class="kpi-meta">From resolved database records</div></div>
        <div class="kpi-card"><div class="kpi-label">Verified vs Unverified</div><div class="kpi-value">${data.kpis.verified_incidents} / ${data.kpis.unverified_incidents}</div><div class="kpi-meta">Verification audit ratio</div></div>
        <div class="kpi-card"><div class="kpi-label">Connected Feeds</div><div class="kpi-value">${data.kpis.connected_sources} / ${data.kpis.total_sources}</div><div class="kpi-meta">Live external providers</div></div>
      </div>

      <div class="grid-2">
        <div class="panel">
          <div class="panel-header"><h3 class="panel-title">Incidents by Category</h3></div>
          <div class="panel-body">${data.by_category.length ? '<canvas id="chart-cat" height="220"></canvas>' : '<div class="empty-state">No incidents recorded in this period.</div>'}</div>
        </div>
        <div class="panel">
          <div class="panel-header"><h3 class="panel-title">Incidents by Geographical Region</h3></div>
          <div class="panel-body">${data.by_region.length ? '<canvas id="chart-reg" height="220"></canvas>' : '<div class="empty-state">No regional incident records in this period.</div>'}</div>
        </div>
        <div class="panel">
          <div class="panel-header"><h3 class="panel-title">Incident Priority Distribution</h3></div>
          <div class="panel-body">${data.by_priority.length ? '<canvas id="chart-prio" height="220"></canvas>' : '<div class="empty-state">No incidents recorded in this period.</div>'}</div>
        </div>
        <div class="panel">
          <div class="panel-header"><h3 class="panel-title">Daily Incident Trend</h3></div>
          <div class="panel-body">${data.trend_daily.length ? '<canvas id="chart-trend" height="220"></canvas>' : '<div class="empty-state">No daily trend data in this period.</div>'}</div>
        </div>
      </div>

      <div class="grid-2">
        <div class="panel">
          <div class="panel-header"><h3 class="panel-title">Department &amp; Response Team Workload</h3></div>
          <div class="panel-body table-wrap">
            <table class="data-table">
              <thead><tr><th>Department</th><th>Total Teams</th><th>Available</th><th>Assigned / Deployed</th></tr></thead>
              <tbody>
                ${data.team_workload.map(w => `<tr><td>${esc(w.department)}</td><td>${w.total_teams}</td><td>${w.available_teams || 0}</td><td>${w.busy_teams || 0}</td></tr>`).join('')}
              </tbody>
            </table>
          </div>
        </div>
        <div class="panel">
          <div class="panel-header"><h3 class="panel-title">Data Source Reliability</h3></div>
          <div class="panel-body table-wrap">
            <table class="data-table">
              <thead><tr><th>Provider</th><th>Status</th><th>Success / Total Syncs</th><th>Latest Record</th></tr></thead>
              <tbody>
                ${data.source_reliability.map(s => `
                  <tr>
                    <td>${esc(s.provider_name)}</td>
                    <td>${window.NexusUtils.badgeForStatus(s.connection_status)}</td>
                    <td class="mono">${s.successful_syncs || 0} / ${s.total_syncs || 0}</td>
                    <td class="mono">${esc(s.latest_record_timestamp || '—')}</td>
                  </tr>
                `).join('')}
              </tbody>
            </table>
          </div>
        </div>
      </div>
    `;

    document.getElementById('analytics-days').addEventListener('change', (e) => {
      renderReportsView(container, Number(e.target.value));
    });

    document.getElementById('btn-export-analytics-json').addEventListener('click', () => {
      const blob = new Blob([JSON.stringify(data, null, 2)], { type: 'application/json' });
      const a = document.createElement('a');
      a.href = URL.createObjectURL(blob);
      a.download = `nexus-analytics-${days}d.json`;
      a.click();
    });

    document.getElementById('btn-export-analytics-csv').addEventListener('click', () => {
      const lines = ['Category,Count'];
      data.by_category.forEach(r => lines.push(`"${r.label.replace(/"/g, '""')}",${r.count}`));
      const blob = new Blob([lines.join('\n')], { type: 'text/csv' });
      const a = document.createElement('a');
      a.href = URL.createObjectURL(blob);
      a.download = `nexus-analytics-${days}d.csv`;
      a.click();
    });

    if (typeof Chart === 'undefined') return;
    Chart.defaults.color = '#cbd5e1';
    Chart.defaults.borderColor = '#253654';

    if (data.by_category.length) {
      charts.push(new Chart(document.getElementById('chart-cat'), {
        type: 'bar',
        data: { labels: data.by_category.map(x => x.label), datasets: [{ label: 'Incidents', data: data.by_category.map(x => x.count), backgroundColor: '#2563eb' }] },
        options: { plugins: { legend: { display: false } } }
      }));
    }
    if (data.by_region.length) {
      charts.push(new Chart(document.getElementById('chart-reg'), {
        type: 'bar',
        data: { labels: data.by_region.map(x => x.label), datasets: [{ label: 'Incidents', data: data.by_region.map(x => x.count), backgroundColor: '#0ea5e9' }] },
        options: { indexAxis: 'y', plugins: { legend: { display: false } } }
      }));
    }
    if (data.by_priority.length) {
      charts.push(new Chart(document.getElementById('chart-prio'), {
        type: 'doughnut',
        data: {
          labels: data.by_priority.map(x => x.label),
          datasets: [{ data: data.by_priority.map(x => x.count), backgroundColor: ['#dc2626', '#d97706', '#2563eb', '#16a34a'] }]
        }
      }));
    }
    if (data.trend_daily.length) {
      charts.push(new Chart(document.getElementById('chart-trend'), {
        type: 'line',
        data: { labels: data.trend_daily.map(x => x.day), datasets: [{ label: 'Daily Incidents', data: data.trend_daily.map(x => x.count), borderColor: '#38bdf8', tension: 0.2 }] }
      }));
    }
  }

  return { renderReportsView, destroyCharts };
})();
