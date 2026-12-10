window.NexusApp = (function () {
  const esc = (s) => window.NexusUtils.esc(s);
  const badgeP = (p) => window.NexusUtils.badgeForPriority(p);
  const badgeS = (s) => window.NexusUtils.badgeForStatus(s);
  const hasPerm = (p) => window.NexusUtils.hasPerm(p);

  let sseSource = null;

  async function init() {
    try {
      const me = await window.NexusAPI.get('backend/api/auth.php?action=me');
      if (!me.authenticated) {
        window.location.replace('login.html');
        return;
      }
      window.NexusState.user = me.user;
      window.NexusState.csrfToken = me.user.csrf_token || '';

      document.getElementById('user-badge').textContent = `${me.user.full_name} (${(me.user.role_names || []).join(', ')})`;

      const meta = await window.NexusAPI.get('backend/api/incidents.php?action=meta');
      window.NexusState.categories = meta.categories || [];
      window.NexusState.departments = meta.departments || [];

      bindNavigation();
      bindTopControls();
      window.NexusVoice.init();
      startClock();
      connectSSE();
      await refreshHeaderTelemetry();
      await loadView('overview');
    } catch (err) {
      document.getElementById('view-container').innerHTML = `<div class="cmd-result-box error">Initialization failed: ${esc(err.message)}</div>`;
    }
  }

  function startClock() {
    const el = document.getElementById('system-clock');
    const tick = () => { el.textContent = new Date().toISOString().replace('T', ' ').substring(0, 19) + ' UTC'; };
    tick();
    setInterval(tick, 1000);
  }

  function connectSSE() {
    const pill = document.getElementById('sse-indicator');
    try {
      if (sseSource) sseSource.close();
      sseSource = new EventSource(`backend/api/stream.php?last_id=${window.NexusState.lastEventId}`);
      sseSource.addEventListener('connected', (e) => {
        const d = JSON.parse(e.data);
        if (d.last_id) window.NexusState.lastEventId = d.last_id;
        pill.innerHTML = '<span class="dot dot-green"></span> SSE: Live Connected';
      });
      sseSource.addEventListener('nexus_update', async (e) => {
        const ev = JSON.parse(e.data);
        if (ev.id) window.NexusState.lastEventId = ev.id;
        await refreshHeaderTelemetry();
        if (window.NexusState.currentView === 'overview' || window.NexusState.currentView === 'incidents') {
          await loadView(window.NexusState.currentView);
        } else if (window.NexusState.currentView === 'map') {
          window.NexusMap.loadLayers();
        }
      });
      sseSource.onerror = () => {
        pill.innerHTML = '<span class="dot dot-amber"></span> SSE: Reconnecting';
      };
    } catch (_) {
      pill.innerHTML = '<span class="dot dot-red"></span> SSE: Unavailable';
    }
  }

  async function refreshHeaderTelemetry() {
    try {
      const data = await window.NexusAPI.get('backend/api/analytics.php?days=30');
      const k = data.kpis;
      document.getElementById('nav-badge-incidents').textContent = k.active_incidents;
      document.getElementById('notif-unread-count').textContent = k.unread_notifications;
      const fp = document.getElementById('sources-freshness-pill');
      if (k.connected_sources > 0) {
        fp.innerHTML = `<span class="dot dot-green"></span> Feeds: ${k.connected_sources}/${k.total_sources} Connected`;
      } else {
        fp.innerHTML = `<span class="dot dot-amber"></span> Feeds: 0/${k.total_sources} Synced`;
      }
    } catch (_) {}
  }

  function bindNavigation() {
    document.querySelectorAll('.nav-item[data-view]').forEach(el => {
      el.addEventListener('click', () => loadView(el.dataset.view));
    });
  }

  function bindTopControls() {
    document.getElementById('command-form').addEventListener('submit', async (e) => {
      e.preventDefault();
      const input = document.getElementById('command-input');
      const raw = input.value.trim();
      if (!raw) return;
      await executeCommand(raw, 'text', null);
    });

    document.getElementById('btn-logout').addEventListener('click', async () => {
      await window.NexusAPI.post('backend/api/auth.php?action=logout', {});
      window.location.replace('login.html');
    });

    document.getElementById('btn-new-incident').addEventListener('click', () => openCreateIncidentModal());

    document.getElementById('btn-sync-now').addEventListener('click', async () => {
      const btn = document.getElementById('btn-sync-now');
      btn.disabled = true;
      btn.textContent = 'Syncing...';
      try {
        const res = await window.NexusAPI.post('backend/api/datasources.php?action=sync', {});
        showCommandBanner({ ok: true, status: 'executed', summary: 'External feed sync completed across ' + res.results.length + ' providers.', data_type: 'sync_results', data: res.results });
        await refreshHeaderTelemetry();
        await loadView(window.NexusState.currentView);
      } catch (err) {
        showCommandBanner({ ok: false, message: err.message });
      } finally {
        btn.disabled = false;
        btn.textContent = 'Sync External Feeds';
      }
    });

    document.getElementById('btn-notifications').addEventListener('click', openNotificationsModal);

    document.getElementById('global-search').addEventListener('keydown', async (e) => {
      if (e.key === 'Enter') {
        e.preventDefault();
        const q = e.target.value.trim();
        if (!q) return;
        const res = await window.NexusAPI.get(`backend/api/incidents.php?search=${encodeURIComponent(q)}`);
        showCommandBanner({
          ok: true,
          status: 'executed',
          summary: `Global incident search for "${q}" returned ${res.incidents.length} record(s).`,
          data_type: 'incidents',
          data: res.incidents
        });
      }
    });
  }

  async function executeCommand(rawText, sourceChannel = 'text', speechConfidence = null) {
    const context = {
      selected_lat: window.NexusState.selectedLat,
      selected_lon: window.NexusState.selectedLon,
      selected_incident_id: window.NexusState.selectedIncidentId,
      active_view: window.NexusState.currentView
    };

    try {
      const res = await window.NexusAPI.post('backend/api/commands.php?action=execute', {
        raw_text: rawText,
        source_channel: sourceChannel,
        speech_confidence: speechConfidence,
        context
      });

      if (res.spoken_summary && (sourceChannel === 'voice' || document.getElementById('voice-tts-toggle')?.checked)) {
        window.NexusVoice.speak(res.spoken_summary);
      }

      if (res.status === 'confirmation_required') {
        openCommandConfirmationModal(res);
        return;
      }

      if (res.status === 'interactive_form_required') {
        openCreateIncidentModal(res.prefill || {});
        return;
      }

      showCommandBanner(res);
      await refreshHeaderTelemetry();
      if (res.intent && ['create_incident', 'update_incident_priority', 'update_incident_status', 'verify_incident', 'sync_data_sources'].includes(res.intent)) {
        await loadView(window.NexusState.currentView);
      }
    } catch (err) {
      showCommandBanner({ ok: false, message: err.message });
      if (sourceChannel === 'voice') window.NexusVoice.speak(err.message);
    }
  }

  function openCommandConfirmationModal(res) {
    const html = `
      <div class="cmd-result-box confirm" style="margin-bottom:12px;">
        <div class="badge badge-amber" style="margin-bottom:6px;">${esc(res.risk_level)} OPERATION CONFIRMATION</div>
        <div style="font-weight:600;margin-bottom:6px;">${esc(res.preview_summary)}</div>
        <div class="muted" style="font-size:12px;">Source Channel: ${esc(res.channel.toUpperCase())} | Intent: <span class="mono">${esc(res.intent)}</span> | Expires: ${esc(res.expires_at)} UTC</div>
      </div>
      <div class="form-label">Resolved Operation Payload</div>
      <pre class="mono" style="background:var(--bg-primary);padding:10px;border-radius:5px;border:1px solid var(--border-subtle);overflow-x:auto;font-size:12px;">${esc(JSON.stringify(res.proposed_operation, null, 2))}</pre>
    `;
    window.NexusModal.open('Confirm Sensitive Operation', html, [
      {
        label: 'Cancel Operation',
        cls: 'btn',
        onClick: async () => {
          const out = await window.NexusAPI.post('backend/api/commands.php?action=confirm', {
            confirmation_token: res.confirmation_token,
            approve: false
          });
          window.NexusModal.close();
          showCommandBanner(out);
        }
      },
      {
        label: 'Confirm & Execute',
        cls: 'btn-danger',
        onClick: async () => {
          try {
            const out = await window.NexusAPI.post('backend/api/commands.php?action=confirm', {
              confirmation_token: res.confirmation_token,
              approve: true
            });
            window.NexusModal.close();
            showCommandBanner(out);
            if (out.spoken_summary) window.NexusVoice.speak(out.spoken_summary);
            await refreshHeaderTelemetry();
            await loadView(window.NexusState.currentView);
          } catch (err) {
            window.NexusModal.close();
            showCommandBanner({ ok: false, message: err.message });
          }
        }
      }
    ]);
  }

  function showCommandBanner(res) {
    const box = document.getElementById('command-result-container');
    if (!res) { box.innerHTML = ''; return; }
    const isErr = res.ok === false;
    let bodyHtml = '';
    if (!isErr && res.data) {
      if (res.data_type === 'incidents' && Array.isArray(res.data)) {
        bodyHtml = res.data.length ? renderIncidentTableHtml(res.data) : '<div class="muted" style="margin-top:8px;">0 matching incident records in database.</div>';
      } else if (res.data_type === 'command_help' && Array.isArray(res.data)) {
        bodyHtml = `<div class="table-wrap" style="margin-top:8px;"><table class="data-table"><thead><tr><th>Intent</th><th>Risk</th><th>Permitted</th><th>Examples</th></tr></thead><tbody>` +
          res.data.map(c => `<tr><td class="mono">${esc(c.intent)}</td><td>${badgeS(c.risk_level)}</td><td>${c.permitted ? 'Yes' : 'No'}</td><td>${(c.examples || []).map(x => `<code>${esc(x)}</code>`).join('<br>')}</td></tr>`).join('') +
          `</tbody></table></div>`;
      } else {
        bodyHtml = `<pre class="mono" style="margin-top:8px;max-height:240px;overflow:auto;background:var(--bg-primary);padding:8px;border-radius:4px;font-size:11.5px;">${esc(JSON.stringify(res.data, null, 2))}</pre>`;
      }
    }
    box.innerHTML = `
      <div class="cmd-result-box ${isErr ? 'error' : ''}">
        <div style="display:flex;justify-content:space-between;align-items:center;gap:8px;">
          <div>
            <span class="badge ${isErr ? 'badge-red' : 'badge-green'}">${isErr ? esc(res.status || 'ERROR') : 'COMMAND EXECUTED'}</span>
            <strong style="margin-left:8px;">${esc(res.summary || res.message || '')}</strong>
            ${res.execution_time_ms !== undefined ? `<span class="muted mono" style="margin-left:8px;font-size:11px;">(${res.execution_time_ms} ms)</span>` : ''}
          </div>
          <button class="btn btn-sm" onclick="document.getElementById('command-result-container').innerHTML=''">Dismiss</button>
        </div>
        ${bodyHtml}
      </div>
    `;
  }

  async function loadView(view) {
    window.NexusState.currentView = view;
    document.querySelectorAll('.nav-item[data-view]').forEach(el => {
      el.classList.toggle('active', el.dataset.view === view);
    });
    if (view !== 'reports') window.NexusAnalytics.destroyCharts();

    const container = document.getElementById('view-container');
    container.innerHTML = '<div class="muted">Loading module data...</div>';

    try {
      switch (view) {
        case 'overview': return await renderOverview(container);
        case 'map': return window.NexusMap.renderView(container);
        case 'incidents': return await renderIncidentsView(container);
        case 'alerts': return await renderAlertsView(container);
        case 'disasters': return await renderDisastersView(container);
        case 'medical': return await renderMedicalView(container);
        case 'fire-rescue': return await renderFireRescueView(container);
        case 'public-safety': return await renderPublicSafetyView(container);
        case 'transportation': return await renderTransportationView(container);
        case 'infrastructure': return await renderInfrastructureView(container);
        case 'evacuation': return await renderEvacuationView(container);
        case 'resources': return await renderResourcesView(container);
        case 'volunteers': return await renderVolunteersView(container);
        case 'missing-persons': return await renderMissingPersonsView(container);
        case 'cyber': return await renderCyberView(container);
        case 'reports': return await window.NexusAnalytics.renderReportsView(container, 30);
        case 'data-sources': return await renderDataSourcesView(container);
        case 'users': return await renderUsersView(container);
        case 'audit': return await renderAuditView(container);
        case 'settings': return await renderSettingsView(container);
        default: container.innerHTML = '<div class="empty-state">Unknown view.</div>';
      }
    } catch (err) {
      container.innerHTML = `<div class="cmd-result-box error"><strong>Module Access / Load Error:</strong> ${esc(err.message)}</div>`;
    }
  }

  function renderIncidentTableHtml(incidents) {
    if (!incidents.length) {
      return '<div class="empty-state">No incidents match the current query in the database. Create a verified incident report or sync external providers.</div>';
    }
    return `
      <div class="table-wrap">
        <table class="data-table">
          <thead>
            <tr>
              <th>ID</th><th>Category</th><th>Title &amp; Location</th><th>Priority</th><th>Status</th><th>Verification</th><th>Source</th><th>Reported</th><th>Actions</th>
            </tr>
          </thead>
          <tbody>
            ${incidents.map(i => `
              <tr>
                <td class="mono"><strong>${esc(i.incident_number)}</strong></td>
                <td>${esc(i.category_name)}<br><span class="muted" style="font-size:11px;">Domain ${esc(i.domain_code)}</span></td>
                <td>
                  <strong>${esc(i.title)}</strong><br>
                  <span class="muted">${esc(i.location_name || i.district_city || 'Location unspecified')}</span>
                  ${i.distance_km !== null && i.distance_km !== undefined ? `<span class="badge badge-blue" style="margin-left:4px;">${Number(i.distance_km).toFixed(1)} km</span>` : ''}
                </td>
                <td>${badgeP(i.priority)}</td>
                <td>${badgeS(i.status)}</td>
                <td>${badgeS(i.verification_status)}</td>
                <td><span class="mono" style="font-size:11px;">${esc(i.reporting_source)}</span></td>
                <td class="mono" style="font-size:11px;">${esc(i.reported_at)}</td>
                <td><button class="btn btn-sm" onclick="window.NexusApp.openIncidentDetail('${esc(i.incident_number)}')">Inspect</button></td>
              </tr>
            `).join('')}
          </tbody>
        </table>
      </div>
    `;
  }

  async function renderOverview(container) {
    const [analytics, incRes, dsRes, disRes] = await Promise.all([
      window.NexusAPI.get('backend/api/analytics.php?days=30'),
      window.NexusAPI.get('backend/api/incidents.php?active_only=1&limit=10'),
      window.NexusAPI.get('backend/api/datasources.php?action=list'),
      window.NexusAPI.get('backend/api/domains.php?domain=disasters')
    ]);
    const k = analytics.kpis;
    container.innerHTML = `
      <div class="section-header">
        <div>
          <h2 class="section-title">Central Command Overview</h2>
          <div class="section-subtitle">Live operational picture strictly backed by PostgreSQL/MySQL records &amp; connected providers. Zero fabricated figures.</div>
        </div>
        <div style="display:flex;gap:8px;">
          <button class="btn btn-sm" onclick="window.NexusApp.executeCommand('Generate an emergency situation report','text')">Generate SitRep</button>
          <button class="btn btn-primary btn-sm" onclick="window.NexusApp.openCreateIncidentModal()">+ New Incident</button>
        </div>
      </div>

      <div class="kpi-grid">
        <div class="kpi-card"><div class="kpi-label">Active Incidents</div><div class="kpi-value" style="color:${k.critical_incidents > 0 ? '#fca5a5' : 'inherit'};">${k.active_incidents}</div><div class="kpi-meta">${k.critical_incidents} Critical | ${k.unverified_incidents} Unverified</div></div>
        <div class="kpi-card"><div class="kpi-label">Response Teams Ready</div><div class="kpi-value">${k.available_teams} / ${k.total_teams}</div><div class="kpi-meta">Available operational units</div></div>
        <div class="kpi-card"><div class="kpi-label">Ambulances Ready</div><div class="kpi-value">${k.available_ambulances} / ${k.total_ambulances}</div><div class="kpi-meta">Verified fleet availability</div></div>
        <div class="kpi-card"><div class="kpi-label">Open Shelters</div><div class="kpi-value">${k.open_shelters}</div><div class="kpi-meta">Active evacuation centers</div></div>
        <div class="kpi-card"><div class="kpi-label">External Disaster Events</div><div class="kpi-value">${k.active_disaster_events}</div><div class="kpi-meta">${k.active_weather_alerts} weather alerts/obs</div></div>
        <div class="kpi-card"><div class="kpi-label">Connected Data Providers</div><div class="kpi-value">${k.connected_sources} / ${k.total_sources}</div><div class="kpi-meta">External API integration health</div></div>
      </div>

      <div class="grid-2">
        <div class="panel">
          <div class="panel-header"><h3 class="panel-title">Active Incidents</h3><button class="btn btn-sm" onclick="window.NexusApp.loadView('incidents')">View All</button></div>
          <div class="panel-body">${renderIncidentTableHtml(incRes.incidents)}</div>
        </div>
        <div class="panel">
          <div class="panel-header"><h3 class="panel-title">Data Provider Connection Status</h3><button class="btn btn-sm" onclick="window.NexusApp.loadView('data-sources')">Manage</button></div>
          <div class="panel-body table-wrap">
            <table class="data-table">
              <thead><tr><th>Provider</th><th>Status</th><th>Freshness</th><th>Latest Data</th></tr></thead>
              <tbody>
                ${(dsRes.sources || []).map(s => `
                  <tr>
                    <td><strong>${esc(s.provider_name)}</strong><br><span class="muted mono" style="font-size:11px;">${esc(s.provider_code)}</span></td>
                    <td>${badgeS(s.connection_status)}</td>
                    <td>${badgeS(s.freshness_status)}</td>
                    <td class="mono" style="font-size:11px;">${esc(s.latest_record_timestamp || 'No sync yet')}</td>
                  </tr>
                `).join('')}
              </tbody>
            </table>
          </div>
        </div>
      </div>

      <div class="panel">
        <div class="panel-header"><h3 class="panel-title">Recent Verified External Hazard Events (USGS / NASA EONET)</h3></div>
        <div class="panel-body table-wrap">
          ${(disRes.disaster_events || []).length ? `
            <table class="data-table">
              <thead><tr><th>Type</th><th>Title</th><th>Scale</th><th>Severity</th><th>Provider</th><th>Occurred (UTC)</th></tr></thead>
              <tbody>
                ${disRes.disaster_events.slice(0, 8).map(e => `
                  <tr>
                    <td>${esc(e.event_type)}</td>
                    <td>${e.source_url ? `<a href="${esc(e.source_url)}" target="_blank" rel="noopener">${esc(e.title)}</a>` : esc(e.title)}</td>
                    <td class="mono">${esc(e.magnitude_or_scale || '—')}</td>
                    <td>${badgeP(e.severity)}</td>
                    <td class="mono">${esc(e.provider_code)}</td>
                    <td class="mono">${esc(e.occurred_at)}</td>
                  </tr>
                `).join('')}
              </tbody>
            </table>
          ` : '<div class="empty-state">No external disaster events synced yet. Click "Sync External Feeds" above to pull live USGS &amp; NASA EONET data.</div>'}
        </div>
      </div>
    `;
  }

  async function renderIncidentsView(container) {
    const res = await window.NexusAPI.get('backend/api/incidents.php?limit=150');
    container.innerHTML = `
      <div class="section-header">
        <div><h2 class="section-title">Incident Management Engine</h2><div class="section-subtitle">Full lifecycle tracking (Reported &rarr; Verified &rarr; Assigned &rarr; Contained &rarr; Resolved &rarr; Closed).</div></div>
        <button class="btn btn-primary btn-sm" onclick="window.NexusApp.openCreateIncidentModal()">+ Create Incident Report</button>
      </div>
      <div class="panel"><div class="panel-body">${renderIncidentTableHtml(res.incidents)}</div></div>
    `;
  }

  async function renderAlertsView(container) {
    const res = await window.NexusAPI.get('backend/api/domains.php?domain=alerts');
    container.innerHTML = `
      <div class="section-header">
        <div><h2 class="section-title">Emergency &amp; Weather Alerts</h2><div class="section-subtitle">Meteorological observations/warnings from connected APIs and official command broadcasts.</div></div>
        ${hasPerm('alerts.broadcast') ? '<button id="btn-issue-broadcast" class="btn btn-danger btn-sm">Issue Official Alert Broadcast</button>' : ''}
      </div>
      <div class="grid-2">
        <div class="panel">
          <div class="panel-header"><h3 class="panel-title">Weather Alerts &amp; Observations</h3></div>
          <div class="panel-body table-wrap">
            ${res.weather_alerts.length ? `
              <table class="data-table">
                <thead><tr><th>Region</th><th>Severity</th><th>Headline</th><th>Provider</th><th>Observed (UTC)</th></tr></thead>
                <tbody>
                  ${res.weather_alerts.map(w => `
                    <tr>
                      <td>${esc(w.region_name)}</td>
                      <td>${badgeS(w.severity)}</td>
                      <td><strong>${esc(w.headline)}</strong><br><span class="muted" style="font-size:11px;">${esc(w.description)}</span></td>
                      <td class="mono">${esc(w.provider_code)}</td>
                      <td class="mono">${esc(w.effective_at)}</td>
                    </tr>
                  `).join('')}
                </tbody>
              </table>
            ` : '<div class="empty-state">No weather alerts/observations stored yet. Sync Open-Meteo Weather feed.</div>'}
          </div>
        </div>
        <div class="panel">
          <div class="panel-header"><h3 class="panel-title">Official Command Broadcasts</h3></div>
          <div class="panel-body">
            ${res.official_broadcasts.length ? res.official_broadcasts.map(b => `
              <div class="cmd-result-box" style="margin-bottom:10px;">
                <div style="display:flex;justify-content:space-between;">
                  <strong>${esc(b.title)}</strong>
                  <span class="mono muted" style="font-size:11px;">${esc(b.created_at)}</span>
                </div>
                <div style="margin-top:4px;">${esc(b.message)}</div>
                <div class="muted" style="font-size:11px;margin-top:4px;">Issued by: ${esc(b.issuer_name || 'Command')}</div>
              </div>
            `).join('') : '<div class="empty-state">No official alert broadcasts issued.</div>'}
          </div>
        </div>
      </div>
    `;
    const btn = document.getElementById('btn-issue-broadcast');
    if (btn) {
      btn.addEventListener('click', () => {
        openFormModal('Issue Official Alert Broadcast', 'backend/api/domains.php?domain=alerts_broadcast', [
          { name: 'title', label: 'Alert Headline', required: true },
          { name: 'severity', label: 'Severity', type: 'select', options: ['critical', 'warning', 'info'] },
          { name: 'message', label: 'Official Message', type: 'textarea', full: true, required: true }
        ], () => loadView('alerts'));
      });
    }
  }

  async function renderDisastersView(container) {
    const res = await window.NexusAPI.get('backend/api/domains.php?domain=disasters');
    container.innerHTML = `
      <div class="section-header">
        <div><h2 class="section-title">Natural Disaster &amp; Environmental Monitoring</h2><div class="section-subtitle">Real-time earthquake, wildfire, storm, and air quality telemetry from USGS, NASA EONET, and Copernicus/Open-Meteo.</div></div>
      </div>
      <div class="panel">
        <div class="panel-header"><h3 class="panel-title">Disaster Events (${res.disaster_events.length})</h3></div>
        <div class="panel-body table-wrap">
          ${res.disaster_events.length ? `
            <table class="data-table">
              <thead><tr><th>Type</th><th>Title</th><th>Magnitude/Scale</th><th>Severity</th><th>Coords</th><th>Provider</th><th>Occurred (UTC)</th></tr></thead>
              <tbody>
                ${res.disaster_events.map(e => `
                  <tr>
                    <td>${esc(e.event_type)}</td>
                    <td>${e.source_url ? `<a href="${esc(e.source_url)}" target="_blank" rel="noopener">${esc(e.title)}</a>` : esc(e.title)}</td>
                    <td class="mono">${esc(e.magnitude_or_scale || '—')}</td>
                    <td>${badgeP(e.severity)}</td>
                    <td class="mono">${esc(e.latitude)}, ${esc(e.longitude)}</td>
                    <td class="mono">${esc(e.provider_code)}</td>
                    <td class="mono">${esc(e.occurred_at)}</td>
                  </tr>
                `).join('')}
              </tbody>
            </table>
          ` : '<div class="empty-state">No disaster events synced. Trigger External Data Sync.</div>'}
        </div>
      </div>
      <div class="panel">
        <div class="panel-header"><h3 class="panel-title">Air Quality &amp; Environmental Monitoring (${res.environmental_readings.length})</h3></div>
        <div class="panel-body table-wrap">
          ${res.environmental_readings.length ? `
            <table class="data-table">
              <thead><tr><th>Station</th><th>City</th><th>US AQI</th><th>PM2.5</th><th>PM10</th><th>Hazard Level</th><th>Measured (UTC)</th></tr></thead>
              <tbody>
                ${res.environmental_readings.map(r => `
                  <tr>
                    <td>${esc(r.station_name)}</td>
                    <td>${esc(r.city)}</td>
                    <td class="mono"><strong>${esc(r.aqi_us)}</strong></td>
                    <td class="mono">${esc(r.pm25)} µg/m³</td>
                    <td class="mono">${esc(r.pm10)} µg/m³</td>
                    <td>${badgeS(r.hazard_level)}</td>
                    <td class="mono">${esc(r.measured_at)}</td>
                  </tr>
                `).join('')}
              </tbody>
            </table>
          ` : '<div class="empty-state">No environmental readings synced yet.</div>'}
        </div>
      </div>
    `;
  }

  async function renderMedicalView(container) {
    const [ambRes, hospRes] = await Promise.all([
      window.NexusAPI.get('backend/api/resources.php?action=ambulances'),
      window.NexusAPI.get('backend/api/resources.php?action=hospitals')
    ]);
    container.innerHTML = `
      <div class="section-header">
        <div><h2 class="section-title">Medical Emergency Management</h2><div class="section-subtitle">Verified hospital bed capacities and ambulance fleet operational status.</div></div>
        <div style="display:flex;gap:8px;">
          ${hasPerm('medical.manage') ? '<button id="btn-add-hosp" class="btn btn-sm">+ Register Hospital</button><button id="btn-add-amb" class="btn btn-primary btn-sm">+ Register Ambulance</button>' : ''}
        </div>
      </div>
      <div class="grid-2">
        <div class="panel">
          <div class="panel-header"><h3 class="panel-title">Ambulance Fleet (${ambRes.ambulances.length})</h3></div>
          <div class="panel-body table-wrap">
            ${ambRes.ambulances.length ? `
              <table class="data-table">
                <thead><tr><th>Unit</th><th>Type</th><th>Status</th><th>Hospital</th><th>Location Source</th></tr></thead>
                <tbody>
                  ${ambRes.ambulances.map(a => `
                    <tr>
                      <td class="mono"><strong>${esc(a.unit_code)}</strong><br><span class="muted">${esc(a.registration_number || '')}</span></td>
                      <td>${esc(a.vehicle_type)}</td>
                      <td>${badgeS(a.status)}</td>
                      <td>${esc(a.hospital_name || 'Unlinked')}</td>
                      <td class="mono" style="font-size:11px;">${esc(a.location_source || 'No GPS')}</td>
                    </tr>
                  `).join('')}
                </tbody>
              </table>
            ` : '<div class="empty-state">No ambulances registered or connected via CAD/AVL adapter.</div>'}
          </div>
        </div>
        <div class="panel">
          <div class="panel-header"><h3 class="panel-title">Hospital Directory &amp; Capacity (${hospRes.hospitals.length})</h3></div>
          <div class="panel-body table-wrap">
            ${hospRes.hospitals.length ? `
              <table class="data-table">
                <thead><tr><th>Hospital</th><th>City</th><th>Avail Beds / Total</th><th>ICU</th><th>Source</th></tr></thead>
                <tbody>
                  ${hospRes.hospitals.map(h => `
                    <tr>
                      <td><strong>${esc(h.name)}</strong><br><span class="mono muted" style="font-size:11px;">${esc(h.facility_code)}</span></td>
                      <td>${esc(h.city)}</td>
                      <td class="mono">${h.available_beds ?? '?'} / ${h.total_beds ?? '?'}</td>
                      <td class="mono">${h.icu_beds_available ?? '?'}</td>
                      <td class="mono" style="font-size:11px;">${esc(h.verification_source)}</td>
                    </tr>
                  `).join('')}
                </tbody>
              </table>
            ` : '<div class="empty-state">No verified hospitals registered yet.</div>'}
          </div>
        </div>
      </div>
    `;
    document.getElementById('btn-add-hosp')?.addEventListener('click', () => {
      openFormModal('Register / Update Hospital', 'backend/api/resources.php?action=register_hospital', [
        { name: 'facility_code', label: 'Facility Code (e.g. HOSP-AMD-01)', required: true },
        { name: 'name', label: 'Hospital Name', required: true },
        { name: 'city', label: 'City', required: true },
        { name: 'state', label: 'State' },
        { name: 'latitude', label: 'Latitude', type: 'number', step: 'any' },
        { name: 'longitude', label: 'Longitude', type: 'number', step: 'any' },
        { name: 'total_beds', label: 'Total Beds', type: 'number' },
        { name: 'available_beds', label: 'Verified Available Beds', type: 'number' },
        { name: 'icu_beds_available', label: 'Verified ICU Beds', type: 'number' },
        { name: 'phone', label: 'Emergency Phone' }
      ], () => loadView('medical'));
    });
    document.getElementById('btn-add-amb')?.addEventListener('click', () => {
      openFormModal('Register Ambulance Unit', 'backend/api/resources.php?action=register_ambulance', [
        { name: 'unit_code', label: 'Unit Code (e.g. AMB-101)', required: true },
        { name: 'registration_number', label: 'Vehicle Reg No.' },
        { name: 'vehicle_type', label: 'Type', type: 'select', options: ['ALS', 'BLS', 'Air', 'Neonatal', 'Rescue'] },
        { name: 'latitude', label: 'Station/Verified Lat', type: 'number', step: 'any' },
        { name: 'longitude', label: 'Station/Verified Lon', type: 'number', step: 'any' },
        { name: 'location_source', label: 'Location Source', value: 'verified_station_coord' }
      ], () => loadView('medical'));
    });
  }

  async function renderFireRescueView(container) {
    const [fsRes, incRes] = await Promise.all([
      window.NexusAPI.get('backend/api/resources.php?action=fire_stations'),
      window.NexusAPI.get('backend/api/incidents.php?domain_code=A')
    ]);
    container.innerHTML = `
      <div class="section-header">
        <div><h2 class="section-title">Fire &amp; Rescue Management</h2><div class="section-subtitle">Fire incidents, rescue operations, and fire station coordination.</div></div>
        ${hasPerm('fire.manage') ? '<button id="btn-add-fs" class="btn btn-primary btn-sm">+ Register Fire Station</button>' : ''}
      </div>
      <div class="panel"><div class="panel-header"><h3 class="panel-title">Fire &amp; Rescue Incidents</h3></div><div class="panel-body">${renderIncidentTableHtml(incRes.incidents)}</div></div>
      <div class="panel">
        <div class="panel-header"><h3 class="panel-title">Fire Stations (${fsRes.fire_stations.length})</h3></div>
        <div class="panel-body table-wrap">
          ${fsRes.fire_stations.length ? `
            <table class="data-table"><thead><tr><th>Code</th><th>Station Name</th><th>City</th><th>Apparatus</th><th>Personnel</th><th>Phone</th></tr></thead>
            <tbody>${fsRes.fire_stations.map(f => `<tr><td class="mono">${esc(f.station_code)}</td><td>${esc(f.name)}</td><td>${esc(f.city)}</td><td>${esc(f.apparatus_count ?? '—')}</td><td>${esc(f.personnel_count ?? '—')}</td><td>${esc(f.phone || '—')}</td></tr>`).join('')}</tbody></table>
          ` : '<div class="empty-state">No fire stations registered.</div>'}
        </div>
      </div>
    `;
    document.getElementById('btn-add-fs')?.addEventListener('click', () => {
      openFormModal('Register Fire Station', 'backend/api/resources.php?action=register_fire_station', [
        { name: 'station_code', label: 'Station Code', required: true },
        { name: 'name', label: 'Station Name', required: true },
        { name: 'city', label: 'City', required: true },
        { name: 'phone', label: 'Phone' },
        { name: 'latitude', label: 'Latitude', type: 'number', step: 'any' },
        { name: 'longitude', label: 'Longitude', type: 'number', step: 'any' },
        { name: 'apparatus_count', label: 'Apparatus Count', type: 'number' },
        { name: 'personnel_count', label: 'Personnel Count', type: 'number' }
      ], () => loadView('fire-rescue'));
    });
  }

  async function renderPublicSafetyView(container) {
    const [puRes, incRes] = await Promise.all([
      window.NexusAPI.get('backend/api/resources.php?action=police_units'),
      window.NexusAPI.get('backend/api/incidents.php?domain_code=D')
    ]);
    container.innerHTML = `
      <div class="section-header">
        <div><h2 class="section-title">Public Safety &amp; Law Enforcement Coordination</h2><div class="section-subtitle">Restricted module: accessible only to Police Liaison, Command Officers, and Super Administrators.</div></div>
        ${hasPerm('public_safety.manage') ? '<button id="btn-add-pu" class="btn btn-primary btn-sm">+ Register Police Unit</button>' : ''}
      </div>
      <div class="panel"><div class="panel-header"><h3 class="panel-title">Public Safety Incidents</h3></div><div class="panel-body">${renderIncidentTableHtml(incRes.incidents)}</div></div>
      <div class="panel">
        <div class="panel-header"><h3 class="panel-title">Police Units &amp; Stations (${puRes.police_units.length})</h3></div>
        <div class="panel-body table-wrap">
          ${puRes.police_units.length ? `<table class="data-table"><thead><tr><th>Code</th><th>Station</th><th>Jurisdiction</th><th>City</th><th>Status</th></tr></thead><tbody>${puRes.police_units.map(p => `<tr><td class="mono">${esc(p.unit_code)}</td><td>${esc(p.station_name)}</td><td>${esc(p.jurisdiction)}</td><td>${esc(p.city)}</td><td>${badgeS(p.status)}</td></tr>`).join('')}</tbody></table>` : '<div class="empty-state">No police units registered.</div>'}
        </div>
      </div>
    `;
    document.getElementById('btn-add-pu')?.addEventListener('click', () => {
      openFormModal('Register Police Unit', 'backend/api/resources.php?action=register_police_unit', [
        { name: 'unit_code', label: 'Unit Code', required: true },
        { name: 'station_name', label: 'Station / Unit Name', required: true },
        { name: 'jurisdiction', label: 'Jurisdiction' },
        { name: 'city', label: 'City' },
        { name: 'latitude', label: 'Latitude', type: 'number', step: 'any' },
        { name: 'longitude', label: 'Longitude', type: 'number', step: 'any' },
        { name: 'contact_phone', label: 'Contact Phone' }
      ], () => loadView('public-safety'));
    });
  }

  async function renderTransportationView(container) {
    const res = await window.NexusAPI.get('backend/api/domains.php?domain=transportation');
    container.innerHTML = `
      <div class="section-header">
        <div><h2 class="section-title">Transportation &amp; Road Emergency Management</h2><div class="section-subtitle">Road closures, highway accidents, transit disruptions, and rescue routing hazards.</div></div>
        ${hasPerm('transport.manage') ? '<button id="btn-add-trans" class="btn btn-primary btn-sm">+ Log Road / Transit Disruption</button>' : ''}
      </div>
      <div class="panel"><div class="panel-body table-wrap">
        ${res.disruptions.length ? `<table class="data-table"><thead><tr><th>Type</th><th>Road / Route</th><th>City</th><th>Severity</th><th>Status</th><th>Detour</th><th>Reported (UTC)</th></tr></thead><tbody>${res.disruptions.map(d => `<tr><td>${esc(d.disruption_type)}</td><td><strong>${esc(d.road_or_route_name)}</strong></td><td>${esc(d.city)}</td><td>${badgeP(d.severity)}</td><td>${badgeS(d.status)}</td><td>${esc(d.detour_notes || '—')}</td><td class="mono">${esc(d.reported_at)}</td></tr>`).join('')}</tbody></table>` : '<div class="empty-state">No active transportation disruptions reported.</div>'}
      </div></div>
    `;
    document.getElementById('btn-add-trans')?.addEventListener('click', () => {
      openFormModal('Log Road / Transit Disruption', 'backend/api/domains.php?domain=transportation', [
        { name: 'disruption_type', label: 'Disruption Type', type: 'select', options: ['Road Closure', 'Accident', 'Bridge Damage', 'Public Transit Disruption', 'Hazard Route'] },
        { name: 'road_or_route_name', label: 'Road or Route Name', required: true },
        { name: 'city', label: 'City', required: true },
        { name: 'severity', label: 'Severity', type: 'select', options: ['Critical', 'High', 'Medium', 'Low'] },
        { name: 'latitude', label: 'Latitude', type: 'number', step: 'any' },
        { name: 'longitude', label: 'Longitude', type: 'number', step: 'any' },
        { name: 'detour_notes', label: 'Detour & Rescue Route Notes', type: 'textarea', full: true }
      ], () => loadView('transportation'));
    });
  }

  async function renderInfrastructureView(container) {
    const res = await window.NexusAPI.get('backend/api/domains.php?domain=infrastructure');
    container.innerHTML = `
      <div class="section-header">
        <div><h2 class="section-title">Water &amp; Utility Infrastructure Crisis</h2><div class="section-subtitle">Water supply disruptions, electricity grid outages, gas leaks, and restoration status.</div></div>
        ${hasPerm('infrastructure.manage') ? '<button id="btn-add-infra" class="btn btn-primary btn-sm">+ Log Utility Outage / Leak</button>' : ''}
      </div>
      <div class="panel"><div class="panel-body table-wrap">
        ${res.outages.length ? `<table class="data-table"><thead><tr><th>Utility</th><th>Provider</th><th>Affected Area</th><th>Est. Customers</th><th>Severity</th><th>Status</th><th>Reported (UTC)</th></tr></thead><tbody>${res.outages.map(o => `<tr><td>${esc(o.utility_type)}</td><td>${esc(o.provider_name || '—')}</td><td><strong>${esc(o.affected_area)}</strong></td><td class="mono">${esc(o.estimated_affected_customers ?? '—')}</td><td>${badgeP(o.severity)}</td><td>${badgeS(o.status)}</td><td class="mono">${esc(o.reported_at)}</td></tr>`).join('')}</tbody></table>` : '<div class="empty-state">No infrastructure utility incidents recorded.</div>'}
      </div></div>
    `;
    document.getElementById('btn-add-infra')?.addEventListener('click', () => {
      openFormModal('Log Infrastructure / Utility Incident', 'backend/api/domains.php?domain=infrastructure', [
        { name: 'utility_type', label: 'Utility Type', type: 'select', options: ['Electricity', 'Water Supply', 'Gas Leak', 'Telecommunications', 'Sewage', 'Structural'] },
        { name: 'provider_name', label: 'Utility Provider' },
        { name: 'affected_area', label: 'Affected Area', required: true },
        { name: 'estimated_affected_customers', label: 'Est. Affected Customers', type: 'number' },
        { name: 'severity', label: 'Severity', type: 'select', options: ['Critical', 'High', 'Medium', 'Low'] },
        { name: 'latitude', label: 'Latitude', type: 'number', step: 'any' },
        { name: 'longitude', label: 'Longitude', type: 'number', step: 'any' }
      ], () => loadView('infrastructure'));
    });
  }

  async function renderEvacuationView(container) {
    const res = await window.NexusAPI.get('backend/api/resources.php?action=shelters');
    container.innerHTML = `
      <div class="section-header">
        <div><h2 class="section-title">Emergency Shelter &amp; Evacuation Management</h2><div class="section-subtitle">Verified shelter locations, remaining capacity, medical support, and accessibility.</div></div>
        ${hasPerm('shelters.manage') ? '<button id="btn-add-shelter" class="btn btn-primary btn-sm">+ Register Emergency Shelter</button>' : ''}
      </div>
      <div class="panel"><div class="panel-body table-wrap">
        ${res.shelters.length ? `<table class="data-table"><thead><tr><th>Code</th><th>Shelter Name</th><th>City</th><th>Status</th><th>Available / Total Cap</th><th>Features</th><th>Verified (UTC)</th></tr></thead><tbody>${res.shelters.map(s => `<tr><td class="mono">${esc(s.shelter_code)}</td><td><strong>${esc(s.name)}</strong><br><span class="muted">${esc(s.facility_type)}</span></td><td>${esc(s.city)}</td><td>${badgeS(s.status)}</td><td class="mono"><strong>${s.available_capacity ?? '?'}</strong> / ${s.total_capacity ?? '?'}</td><td>${s.wheelchair_accessible ? 'Accessible ' : ''}${s.medical_support ? 'Medical ' : ''}${s.food_water_available ? 'Food/Water' : ''}</td><td class="mono">${esc(s.last_verified_at || '—')}</td></tr>`).join('')}</tbody></table>` : '<div class="empty-state">No emergency shelters registered yet.</div>'}
      </div></div>
    `;
    document.getElementById('btn-add-shelter')?.addEventListener('click', () => {
      openFormModal('Register Emergency Shelter', 'backend/api/resources.php?action=register_shelter', [
        { name: 'shelter_code', label: 'Shelter Code (e.g. SHL-AMD-01)', required: true },
        { name: 'name', label: 'Shelter Name', required: true },
        { name: 'facility_type', label: 'Facility Type', type: 'select', options: ['Emergency Shelter', 'Relief Camp', 'Evacuation Center', 'Medical Camp'] },
        { name: 'city', label: 'City', required: true },
        { name: 'total_capacity', label: 'Total Capacity', type: 'number', required: true },
        { name: 'current_occupancy', label: 'Current Occupancy', type: 'number', value: '0' },
        { name: 'latitude', label: 'Latitude', type: 'number', step: 'any' },
        { name: 'longitude', label: 'Longitude', type: 'number', step: 'any' },
        { name: 'contact_person', label: 'Contact Person' },
        { name: 'contact_phone', label: 'Contact Phone' }
      ], () => loadView('evacuation'));
    });
  }

  async function renderResourcesView(container) {
    const res = await window.NexusAPI.get('backend/api/resources.php?action=overview');
    container.innerHTML = `
      <div class="section-header">
        <div><h2 class="section-title">Resources, Teams &amp; Inventory</h2><div class="section-subtitle">Real-time operational availability of response teams, rescue gear, and critical supplies.</div></div>
        <div style="display:flex;gap:8px;">
          ${hasPerm('resources.manage') ? '<button id="btn-add-team" class="btn btn-sm">+ Register Response Team</button><button id="btn-add-res" class="btn btn-primary btn-sm">+ Add Inventory Resource</button>' : ''}
        </div>
      </div>
      <div class="grid-2">
        <div class="panel">
          <div class="panel-header"><h3 class="panel-title">Response Teams (${res.teams.length})</h3></div>
          <div class="panel-body table-wrap">
            ${res.teams.length ? `<table class="data-table"><thead><tr><th>Code</th><th>Team Name</th><th>Type</th><th>Status</th><th>Assigned Incident</th></tr></thead><tbody>${res.teams.map(t => `<tr><td class="mono">${esc(t.team_code)}</td><td>${esc(t.name)}</td><td>${esc(t.team_type)}</td><td>${badgeS(t.status)}</td><td class="mono">${esc(t.assigned_incident_number || '—')}</td></tr>`).join('')}</tbody></table>` : '<div class="empty-state">No response teams registered.</div>'}
          </div>
        </div>
        <div class="panel">
          <div class="panel-header"><h3 class="panel-title">Resource Shortages (${res.shortages.length})</h3></div>
          <div class="panel-body table-wrap">
            ${res.shortages.length ? `<table class="data-table"><thead><tr><th>Resource</th><th>Available</th><th>Min Threshold</th><th>Status</th></tr></thead><tbody>${res.shortages.map(r => `<tr><td>${esc(r.name)}</td><td class="mono">${r.quantity_available} ${esc(r.unit_of_measure)}</td><td class="mono">${r.minimum_threshold}</td><td>${badgeS('Critical')}</td></tr>`).join('')}</tbody></table>` : '<div class="empty-state">No inventory shortages detected against thresholds.</div>'}
          </div>
        </div>
      </div>
      <div class="panel">
        <div class="panel-header"><h3 class="panel-title">All Registered Equipment &amp; Supplies (${res.resources.length})</h3></div>
        <div class="panel-body table-wrap">
          ${res.resources.length ? `<table class="data-table"><thead><tr><th>Code</th><th>Name</th><th>Category</th><th>Available / Total</th><th>Storage Location</th><th>Status</th></tr></thead><tbody>${res.resources.map(r => `<tr><td class="mono">${esc(r.resource_code)}</td><td>${esc(r.name)}</td><td>${esc(r.category)}</td><td class="mono">${r.quantity_available} / ${r.quantity_total} ${esc(r.unit_of_measure)}</td><td>${esc(r.storage_location || '—')}</td><td>${badgeS(r.status)}</td></tr>`).join('')}</tbody></table>` : '<div class="empty-state">No operational resources registered yet.</div>'}
        </div>
      </div>
    `;
    document.getElementById('btn-add-team')?.addEventListener('click', () => {
      openFormModal('Register Response Team', 'backend/api/resources.php?action=register_team', [
        { name: 'team_code', label: 'Team Code (e.g. FT-01)', required: true },
        { name: 'name', label: 'Team Name', required: true },
        { name: 'team_type', label: 'Team Type', type: 'select', options: ['fire_rescue', 'medical', 'police', 'disaster_rescue', 'utility', 'cyber', 'volunteer_relief'] },
        { name: 'department_id', label: 'Department', type: 'select', options: window.NexusState.departments.map(d => ({ value: d.id, label: d.name })) },
        { name: 'base_location', label: 'Base Location' },
        { name: 'contact_channel', label: 'Radio / Contact Channel' }
      ], () => loadView('resources'));
    });
    document.getElementById('btn-add-res')?.addEventListener('click', () => {
      openFormModal('Add Resource Inventory', 'backend/api/resources.php?action=register_resource', [
        { name: 'resource_code', label: 'Resource Code', required: true },
        { name: 'name', label: 'Resource Name', required: true },
        { name: 'category', label: 'Category', type: 'select', options: ['fire_vehicle', 'rescue_equipment', 'medical_equipment', 'medical_supply', 'food_supply', 'drinking_water', 'generator_utility', 'communication_gear', 'other'] },
        { name: 'unit_of_measure', label: 'Unit (e.g. liters, kits, units)', value: 'units' },
        { name: 'quantity_total', label: 'Total Quantity', type: 'number', required: true },
        { name: 'quantity_available', label: 'Available Quantity', type: 'number', required: true },
        { name: 'minimum_threshold', label: 'Minimum Threshold Alert', type: 'number', value: '5' },
        { name: 'storage_location', label: 'Storage Location' }
      ], () => loadView('resources'));
    });
  }

  async function renderVolunteersView(container) {
    const res = await window.NexusAPI.get('backend/api/domains.php?domain=volunteers');
    container.innerHTML = `
      <div class="section-header">
        <div><h2 class="section-title">Volunteers &amp; Humanitarian Relief</h2><div class="section-subtitle">Verified volunteer registry and food, water, medical supply distribution logs.</div></div>
        <div style="display:flex;gap:8px;">
          ${hasPerm('volunteers.manage') ? '<button id="btn-add-vol" class="btn btn-sm">+ Register Volunteer</button><button id="btn-add-relief" class="btn btn-primary btn-sm">+ Log Relief Distribution</button>' : ''}
        </div>
      </div>
      <div class="grid-2">
        <div class="panel"><div class="panel-header"><h3 class="panel-title">Volunteers (${res.volunteers.length})</h3></div><div class="panel-body table-wrap">
          ${res.volunteers.length ? `<table class="data-table"><thead><tr><th>Name</th><th>City</th><th>Skills</th><th>Status</th><th>Verified</th></tr></thead><tbody>${res.volunteers.map(v => `<tr><td>${esc(v.full_name)}</td><td>${esc(v.city)}</td><td>${esc(v.skills)}</td><td>${badgeS(v.availability_status)}</td><td>${badgeS(v.verification_status)}</td></tr>`).join('')}</tbody></table>` : '<div class="empty-state">No volunteers registered.</div>'}
        </div></div>
        <div class="panel"><div class="panel-header"><h3 class="panel-title">Relief Distributions (${res.relief_distributions.length})</h3></div><div class="panel-body table-wrap">
          ${res.relief_distributions.length ? `<table class="data-table"><thead><tr><th>Type</th><th>Item</th><th>Qty</th><th>Recipients</th><th>Time (UTC)</th></tr></thead><tbody>${res.relief_distributions.map(r => `<tr><td>${esc(r.distribution_type)}</td><td>${esc(r.item_description)}</td><td class="mono">${r.quantity} ${esc(r.unit)}</td><td>${esc(r.recipient_count ?? '—')}</td><td class="mono">${esc(r.distributed_at)}</td></tr>`).join('')}</tbody></table>` : '<div class="empty-state">No relief distributions logged.</div>'}
        </div></div>
      </div>
    `;
    document.getElementById('btn-add-vol')?.addEventListener('click', () => {
      openFormModal('Register Verified Volunteer', 'backend/api/domains.php?domain=volunteers', [
        { name: 'full_name', label: 'Full Name', required: true },
        { name: 'phone', label: 'Phone', required: true },
        { name: 'email', label: 'Email' },
        { name: 'city', label: 'City' },
        { name: 'skills', label: 'Skills (e.g. First Aid, Search & Rescue)', required: true, full: true }
      ], () => loadView('volunteers'));
    });
    document.getElementById('btn-add-relief')?.addEventListener('click', () => {
      openFormModal('Log Relief Supply Distribution', 'backend/api/domains.php?domain=relief_distribution', [
        { name: 'distribution_type', label: 'Supply Type', type: 'select', options: ['Food', 'Drinking Water', 'Medical Supplies', 'Hygiene Kits', 'Shelter Kits', 'Donation'] },
        { name: 'item_description', label: 'Item Description', required: true },
        { name: 'quantity', label: 'Quantity', type: 'number', required: true },
        { name: 'unit', label: 'Unit', value: 'packs' },
        { name: 'recipient_count', label: 'Estimated Recipients', type: 'number' },
        { name: 'notes', label: 'Distribution Notes', type: 'textarea', full: true }
      ], () => loadView('volunteers'));
    });
  }

  async function renderMissingPersonsView(container) {
    const res = await window.NexusAPI.get('backend/api/domains.php?domain=missing_persons');
    container.innerHTML = `
      <div class="section-header">
        <div><h2 class="section-title">Missing Persons &amp; Family Reunification</h2><div class="section-subtitle">Authorized case registry; reporter contact details masked unless authorized liaison permissions are held.</div></div>
        ${hasPerm('missing_persons.manage') ? '<button id="btn-add-mp" class="btn btn-primary btn-sm">+ Register Missing / Found Case</button>' : ''}
      </div>
      <div class="panel"><div class="panel-body table-wrap">
        ${res.cases.length ? `<table class="data-table"><thead><tr><th>Case #</th><th>Type</th><th>Person</th><th>Last Seen</th><th>Status</th><th>Reporter Contact</th></tr></thead><tbody>${res.cases.map(c => `<tr><td class="mono">${esc(c.case_number)}</td><td>${badgeS(c.case_type)}</td><td><strong>${esc(c.person_name)}</strong> (${esc(c.age ?? '?')}, ${esc(c.gender || '?')})</td><td>${esc(c.last_seen_location || '—')}</td><td>${badgeS(c.verification_status)}</td><td class="mono" style="font-size:11px;">${esc(c.reporter_contact)}</td></tr>`).join('')}</tbody></table>` : '<div class="empty-state">No missing person cases logged.</div>'}
      </div></div>
    `;
    document.getElementById('btn-add-mp')?.addEventListener('click', () => {
      openFormModal('Register Missing / Found Person Case', 'backend/api/domains.php?domain=missing_persons', [
        { name: 'case_type', label: 'Case Type', type: 'select', options: ['Missing', 'Found'] },
        { name: 'person_name', label: 'Person Full Name', required: true },
        { name: 'age', label: 'Age', type: 'number' },
        { name: 'gender', label: 'Gender' },
        { name: 'last_seen_location', label: 'Last Seen Location', full: true },
        { name: 'physical_description', label: 'Physical Description', type: 'textarea', full: true, required: true },
        { name: 'reporter_name', label: 'Reporter Name', required: true },
        { name: 'reporter_contact', label: 'Reporter Phone / Contact', required: true }
      ], () => loadView('missing-persons'));
    });
  }

  async function renderCyberView(container) {
    const res = await window.NexusAPI.get('backend/api/domains.php?domain=cyber');
    container.innerHTML = `
      <div class="section-header">
        <div><h2 class="section-title">Cybersecurity Crisis Management</h2><div class="section-subtitle">Restricted CSIRT incident tracking for critical infrastructure outages and cyber incidents.</div></div>
        ${hasPerm('cyber.manage') ? '<button id="btn-add-cyber" class="btn btn-danger btn-sm">+ Log Cyber Incident</button>' : ''}
      </div>
      <div class="panel"><div class="panel-body table-wrap">
        ${res.cyber_incidents.length ? `<table class="data-table"><thead><tr><th>Case</th><th>Title</th><th>Category</th><th>Target System</th><th>Severity</th><th>Containment</th><th>Detected (UTC)</th></tr></thead><tbody>${res.cyber_incidents.map(c => `<tr><td class="mono">${esc(c.case_code)}</td><td><strong>${esc(c.title)}</strong></td><td>${esc(c.category)}</td><td class="mono">${esc(c.target_system)}</td><td>${badgeP(c.severity)}</td><td>${badgeS(c.containment_status)}</td><td class="mono">${esc(c.detected_at)}</td></tr>`).join('')}</tbody></table>` : '<div class="empty-state">No cyber crisis incidents recorded.</div>'}
      </div></div>
    `;
    document.getElementById('btn-add-cyber')?.addEventListener('click', () => {
      openFormModal('Log Cyber Crisis Incident', 'backend/api/domains.php?domain=cyber', [
        { name: 'title', label: 'Incident Title', required: true },
        { name: 'category', label: 'Category', type: 'select', options: ['Critical System Outage', 'Ransomware', 'DDoS', 'Data Breach', 'Unauthorized Access', 'Phishing', 'Malware'] },
        { name: 'target_system', label: 'Target System / Infrastructure', required: true },
        { name: 'severity', label: 'Severity', type: 'select', options: ['Critical', 'High', 'Medium', 'Low'] },
        { name: 'affected_services', label: 'Affected Services', type: 'textarea', full: true },
        { name: 'recovery_notes', label: 'Containment & Recovery Notes', type: 'textarea', full: true }
      ], () => loadView('cyber'));
    });
  }

  async function renderDataSourcesView(container) {
    const res = await window.NexusAPI.get('backend/api/datasources.php?action=list');
    container.innerHTML = `
      <div class="section-header">
        <div><h2 class="section-title">External Data Sources &amp; Agency Adapters</h2><div class="section-subtitle">Real-time integration registry. Unavailable or unconfigured providers report true connection status and never generate replacement mock data.</div></div>
        ${hasPerm('datasources.sync') ? '<button id="btn-sync-all-ds" class="btn btn-primary btn-sm">Sync All Enabled Providers</button>' : ''}
      </div>
      <div class="panel"><div class="panel-body table-wrap">
        <table class="data-table">
          <thead><tr><th>Provider &amp; Attribution</th><th>Auth</th><th>Connection</th><th>Freshness</th><th>Last Sync (UTC)</th><th>Latest Record</th><th>Error / Adapter Status</th><th>Action</th></tr></thead>
          <tbody>
            ${res.sources.map(s => `
              <tr>
                <td><strong>${esc(s.provider_name)}</strong><br><span class="mono muted" style="font-size:11px;">${esc(s.provider_code)}</span><br><span class="muted" style="font-size:11px;">${esc(s.source_attribution)}</span></td>
                <td class="mono">${esc(s.auth_type)}</td>
                <td>${badgeS(s.connection_status)}</td>
                <td>${badgeS(s.freshness_status)}</td>
                <td class="mono" style="font-size:11px;">${esc(s.last_successful_sync_at || 'Never')}</td>
                <td class="mono" style="font-size:11px;">${esc(s.latest_record_timestamp || '—')}</td>
                <td style="max-width:250px;font-size:11.5px;color:${s.last_error_message ? '#fca5a5' : 'var(--text-muted)'};">${esc(s.last_error_message || 'Healthy')}</td>
                <td>${hasPerm('datasources.sync') ? `<button class="btn btn-sm btn-sync-one" data-code="${esc(s.provider_code)}">Sync</button>` : '—'}</td>
              </tr>
            `).join('')}
          </tbody>
        </table>
      </div></div>
    `;
    document.getElementById('btn-sync-all-ds')?.addEventListener('click', async () => {
      await window.NexusAPI.post('backend/api/datasources.php?action=sync', {});
      await refreshHeaderTelemetry();
      await loadView('data-sources');
    });
    container.querySelectorAll('.btn-sync-one').forEach(btn => {
      btn.addEventListener('click', async () => {
        btn.disabled = true;
        btn.textContent = '...';
        await window.NexusAPI.post('backend/api/datasources.php?action=sync', { provider_code: btn.dataset.code });
        await refreshHeaderTelemetry();
        await loadView('data-sources');
      });
    });
  }

  async function renderUsersView(container) {
    const res = await window.NexusAPI.get('backend/api/admin.php?section=users');
    container.innerHTML = `
      <div class="section-header">
        <div><h2 class="section-title">User &amp; Access Management (RBAC)</h2><div class="section-subtitle">Manage authorized operators and role-based permissions.</div></div>
        <button id="btn-add-user" class="btn btn-primary btn-sm">+ Create Operator Account</button>
      </div>
      <div class="panel"><div class="panel-body table-wrap">
        <table class="data-table">
          <thead><tr><th>Username</th><th>Full Name</th><th>Roles</th><th>Department</th><th>Status</th><th>Last Login (UTC)</th><th>Action</th></tr></thead>
          <tbody>
            ${res.users.map(u => `
              <tr>
                <td class="mono"><strong>${esc(u.username)}</strong><br><span class="muted">${esc(u.email)}</span></td>
                <td>${esc(u.full_name)}</td>
                <td>${esc(u.role_names)}</td>
                <td>${esc(u.department_name || '—')}</td>
                <td>${u.is_active ? badgeS('Available').replace('Available', 'Active') : badgeS('failed').replace('failed', 'Disabled')}</td>
                <td class="mono">${esc(u.last_login_at || 'Never')}</td>
                <td>${Number(u.id) !== Number(window.NexusState.user.id) ? `<button class="btn btn-sm btn-toggle-user" data-id="${u.id}" data-active="${u.is_active ? 0 : 1}">${u.is_active ? 'Disable' : 'Enable'}</button>` : '<span class="muted">Current</span>'}</td>
              </tr>
            `).join('')}
          </tbody>
        </table>
      </div></div>
    `;
    document.getElementById('btn-add-user').addEventListener('click', () => {
      openFormModal('Create Authorized Operator', 'backend/api/admin.php?section=create_user', [
        { name: 'username', label: 'Username', required: true },
        { name: 'email', label: 'Official Email', type: 'email', required: true },
        { name: 'full_name', label: 'Full Name', required: true },
        { name: 'password', label: 'Password (min 8 chars)', type: 'password', required: true },
        { name: 'role_code', label: 'Assigned Role', type: 'select', options: res.roles.map(r => ({ value: r.code, label: r.name })) },
        { name: 'department_id', label: 'Department', type: 'select', options: res.departments.map(d => ({ value: d.id, label: d.name })) }
      ], () => loadView('users'));
    });
    container.querySelectorAll('.btn-toggle-user').forEach(btn => {
      btn.addEventListener('click', async () => {
        await window.NexusAPI.post('backend/api/admin.php?section=toggle_user', { user_id: Number(btn.dataset.id), is_active: Number(btn.dataset.active) === 1 });
        await loadView('users');
      });
    });
  }

  async function renderAuditView(container) {
    const [auditRes, cmdRes] = await Promise.all([
      window.NexusAPI.get('backend/api/admin.php?section=audit_logs'),
      window.NexusAPI.get('backend/api/commands.php?action=logs')
    ]);
    container.innerHTML = `
      <div class="section-header"><div><h2 class="section-title">Immutable Security &amp; Command Audit Logs</h2><div class="section-subtitle">Complete audit trail of authentication, command executions, confirmations, and sensitive operations.</div></div></div>
      <div class="panel">
        <div class="panel-header"><h3 class="panel-title">Command Execution Logs (${cmdRes.logs.length})</h3></div>
        <div class="panel-body table-wrap">
          <table class="data-table"><thead><tr><th>Time (UTC)</th><th>Operator</th><th>Channel</th><th>Raw Command</th><th>Intent</th><th>Risk</th><th>Status</th><th>Time (ms)</th></tr></thead><tbody>
            ${cmdRes.logs.map(l => `<tr><td class="mono">${esc(l.created_at)}</td><td>${esc(l.username || '—')}</td><td>${esc(l.source_channel)}</td><td class="mono">${esc(l.raw_text)}</td><td class="mono">${esc(l.recognized_intent || '—')}</td><td>${badgeS(l.risk_level || '—')}</td><td>${badgeS(l.execution_status)}</td><td class="mono">${esc(l.execution_time_ms ?? '—')}</td></tr>`).join('')}
          </tbody></table>
        </div>
      </div>
      <div class="panel">
        <div class="panel-header"><h3 class="panel-title">System Security &amp; Action Audit Trail (${auditRes.audit_logs.length})</h3></div>
        <div class="panel-body table-wrap">
          <table class="data-table"><thead><tr><th>Time (UTC)</th><th>User</th><th>Action</th><th>Module</th><th>Target</th><th>Risk</th><th>Result</th><th>IP</th></tr></thead><tbody>
            ${auditRes.audit_logs.map(a => `<tr><td class="mono">${esc(a.created_at)}</td><td>${esc(a.username || '—')}</td><td class="mono">${esc(a.action)}</td><td>${esc(a.module)}</td><td class="mono">${esc(a.target_type || '')} ${esc(a.target_id || '')}</td><td>${badgeS(a.risk_level)}</td><td>${badgeS(a.result)}</td><td class="mono">${esc(a.ip_address)}</td></tr>`).join('')}
          </tbody></table>
        </div>
      </div>
    `;
  }

  async function renderSettingsView(container) {
    const res = await window.NexusAPI.get('backend/api/admin.php?section=settings');
    container.innerHTML = `
      <div class="section-header">
        <div><h2 class="section-title">System Settings &amp; Backup</h2><div class="section-subtitle">Configure monitored weather/AQI coordinates, API credentials (stored server-side), and database backups.</div></div>
        <button id="btn-export-backup" class="btn btn-sm">Download Full JSON Backup</button>
      </div>
      <div class="panel"><div class="panel-body table-wrap">
        <table class="data-table"><thead><tr><th>Setting Key</th><th>Value</th><th>Description</th><th>Save</th></tr></thead><tbody>
          ${res.settings.map(s => `
            <tr>
              <td class="mono"><strong>${esc(s.setting_key)}</strong></td>
              <td><input class="input mono setting-val" data-key="${esc(s.setting_key)}" type="${s.is_sensitive ? 'password' : 'text'}" value="${esc(s.setting_value || '')}"></td>
              <td class="muted">${esc(s.description)}</td>
              <td><button class="btn btn-sm btn-save-setting" data-key="${esc(s.setting_key)}">Save</button></td>
            </tr>
          `).join('')}
        </tbody></table>
      </div></div>
    `;
    container.querySelectorAll('.btn-save-setting').forEach(btn => {
      btn.addEventListener('click', async () => {
        const key = btn.dataset.key;
        const val = container.querySelector(`.setting-val[data-key="${key}"]`).value;
        await window.NexusAPI.post('backend/api/admin.php?section=update_setting', { setting_key: key, setting_value: val });
        btn.textContent = 'Saved';
        setTimeout(() => { btn.textContent = 'Save'; }, 1500);
      });
    });
    document.getElementById('btn-export-backup').addEventListener('click', async () => {
      const b = await window.NexusAPI.get('backend/api/admin.php?section=export_backup');
      const blob = new Blob([JSON.stringify(b.backup, null, 2)], { type: 'application/json' });
      const a = document.createElement('a');
      a.href = URL.createObjectURL(blob);
      a.download = `nexus-response-backup-${new Date().toISOString().slice(0, 10)}.json`;
      a.click();
    });
  }

  function openCreateIncidentModal(prefill = {}) {
    const catOpts = window.NexusState.categories.map(c => ({ value: c.code, label: `[Domain ${c.domain_code}] ${c.name}` }));
    openFormModal('Report New Emergency Incident', 'backend/api/incidents.php?action=create', [
      { name: 'category_code', label: 'Incident Category', type: 'select', options: catOpts, value: prefill.category_code || '' },
      { name: 'priority', label: 'Priority', type: 'select', options: ['Critical', 'High', 'Medium', 'Low'], value: prefill.priority || 'High' },
      { name: 'title', label: 'Incident Title', required: true, full: true, value: prefill.title || '' },
      { name: 'description', label: 'Detailed Description', type: 'textarea', required: true, full: true, value: prefill.description || '' },
      { name: 'location_name', label: 'Exact Location / Address', value: prefill.location_name || '' },
      { name: 'district_city', label: 'City / District', value: prefill.district_city || '' },
      { name: 'latitude', label: 'Latitude', type: 'number', step: 'any', value: prefill.latitude ?? window.NexusState.selectedLat ?? '' },
      { name: 'longitude', label: 'Longitude', type: 'number', step: 'any', value: prefill.longitude ?? window.NexusState.selectedLon ?? '' }
    ], () => {
      refreshHeaderTelemetry();
      loadView(window.NexusState.currentView);
    });
  }

  async function openIncidentDetail(incidentNumber) {
    const res = await window.NexusAPI.get(`backend/api/incidents.php?action=detail&id=${encodeURIComponent(incidentNumber)}`);
    const inc = res.incident;
    window.NexusState.selectedIncidentId = inc.incident_number;

    const html = `
      <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:10px;">
        <div><strong class="mono" style="font-size:16px;">${esc(inc.incident_number)}</strong> — ${esc(inc.title)}</div>
        <div>${badgeP(inc.priority)} ${badgeS(inc.status)} ${badgeS(inc.verification_status)}</div>
      </div>
      <p style="margin-top:0;color:var(--text-secondary);">${esc(inc.description)}</p>
      <div class="muted" style="font-size:12px;margin-bottom:12px;">
        Location: ${esc(inc.location_name || '—')}, ${esc(inc.district_city || '—')} | Coords: ${esc(inc.latitude ?? '—')}, ${esc(inc.longitude ?? '—')} (${esc(inc.coordinate_source || 'none')})<br>
        Origin: ${esc(inc.reporting_source)} | Reported: ${esc(inc.reported_at)} UTC
      </div>
      <div style="display:flex;gap:6px;flex-wrap:wrap;margin-bottom:14px;">
        ${hasPerm('incidents.verify') && inc.verification_status !== 'verified' ? `<button class="btn btn-success btn-sm" id="inc-act-verify">Verify Incident</button>` : ''}
        ${hasPerm('incidents.update') ? `
          <select id="inc-act-status-sel" class="select" style="width:180px;">
            ${['Reported', 'Pending Verification', 'Verified', 'Assigned', 'Response In Progress', 'Contained', 'Resolved', 'Closed'].map(s => `<option ${inc.status === s ? 'selected' : ''}>${s}</option>`).join('')}
          </select>
          <button class="btn btn-sm" id="inc-act-status-btn">Update Status</button>
        ` : ''}
      </div>
      <div class="form-label">Assigned Units</div>
      <div class="muted" style="font-size:12px;margin-bottom:10px;">
        Teams: ${(inc.assigned_teams || []).map(t => esc(t.team_code)).join(', ') || 'None'} |
        Ambulances: ${(inc.assigned_ambulances || []).map(a => esc(a.unit_code)).join(', ') || 'None'}
      </div>
      <div class="form-label">Incident Timeline (${(inc.timeline || []).length})</div>
      <div style="max-height:200px;overflow-y:auto;border:1px solid var(--border-subtle);border-radius:5px;padding:8px;">
        ${(inc.timeline || []).map(t => `<div style="padding:4px 0;border-bottom:1px solid var(--border-subtle);font-size:12px;"><span class="mono muted">${esc(t.created_at)}</span> <b>[${esc(t.update_type)}]</b> ${esc(t.note)} <span class="muted">(${esc(t.full_name || 'System')})</span></div>`).join('')}
      </div>
    `;

    window.NexusModal.open(`Incident Details: ${inc.incident_number}`, html, [
      { label: 'Close', cls: 'btn', onClick: () => window.NexusModal.close() }
    ]);

    document.getElementById('inc-act-verify')?.addEventListener('click', async () => {
      await window.NexusAPI.post('backend/api/incidents.php?action=verify', { incident_id: inc.id, decision: 'verified' });
      window.NexusModal.close();
      await loadView(window.NexusState.currentView);
    });
    document.getElementById('inc-act-status-btn')?.addEventListener('click', async () => {
      const st = document.getElementById('inc-act-status-sel').value;
      await window.NexusAPI.post('backend/api/incidents.php?action=status', { incident_id: inc.id, status: st });
      window.NexusModal.close();
      await refreshHeaderTelemetry();
      await loadView(window.NexusState.currentView);
    });
  }

  async function openNotificationsModal() {
    const res = await window.NexusAPI.get('backend/api/admin.php?section=notifications');
    const html = res.notifications.length ? res.notifications.map(n => `
      <div class="cmd-result-box" style="margin-bottom:8px;">
        <div style="display:flex;justify-content:space-between;">
          <span>${badgeS(n.severity)} <strong>${esc(n.title)}</strong></span>
          <span class="mono muted" style="font-size:11px;">${esc(n.created_at)}</span>
        </div>
        <div style="margin-top:4px;font-size:12.5px;">${esc(n.message)}</div>
      </div>
    `).join('') : '<div class="empty-state">No notifications.</div>';

    window.NexusModal.open('Notification Center', html, [
      {
        label: 'Mark All Read',
        cls: 'btn-primary',
        onClick: async () => {
          await window.NexusAPI.post('backend/api/admin.php?section=ack_notification', { notification_id: 0 });
          window.NexusModal.close();
          await refreshHeaderTelemetry();
        }
      },
      { label: 'Close', cls: 'btn', onClick: () => window.NexusModal.close() }
    ]);
  }

  function openFormModal(title, postUrl, fields, onSuccess) {
    const formHtml = `
      <form id="dynamic-modal-form" class="form-grid">
        ${fields.map(f => {
          const cls = f.full ? 'form-field full' : 'form-field';
          if (f.type === 'select') {
            const opts = (f.options || []).map(o => {
              const val = typeof o === 'object' ? o.value : o;
              const lbl = typeof o === 'object' ? o.label : o;
              const sel = String(val) === String(f.value ?? '') ? 'selected' : '';
              return `<option value="${esc(val)}" ${sel}>${esc(lbl)}</option>`;
            }).join('');
            return `<div class="${cls}"><label class="form-label">${esc(f.label)}</label><select class="select" name="${esc(f.name)}">${opts}</select></div>`;
          }
          if (f.type === 'textarea') {
            return `<div class="${cls}"><label class="form-label">${esc(f.label)}</label><textarea class="textarea" name="${esc(f.name)}" rows="3" ${f.required ? 'required' : ''}>${esc(f.value ?? '')}</textarea></div>`;
          }
          return `<div class="${cls}"><label class="form-label">${esc(f.label)}</label><input class="input" name="${esc(f.name)}" type="${esc(f.type || 'text')}" ${f.step ? `step="${esc(f.step)}"` : ''} value="${esc(f.value ?? '')}" ${f.required ? 'required' : ''}></div>`;
        }).join('')}
      </form>
      <div id="dynamic-form-err" class="cmd-result-box error hidden" style="margin-top:10px;"></div>
    `;

    window.NexusModal.open(title, formHtml, [
      { label: 'Cancel', cls: 'btn', onClick: () => window.NexusModal.close() },
      {
        label: 'Submit',
        cls: 'btn-primary',
        onClick: async () => {
          const form = document.getElementById('dynamic-modal-form');
          if (!form.reportValidity()) return;
          const payload = {};
          new FormData(form).forEach((v, k) => { payload[k] = v; });
          try {
            await window.NexusAPI.post(postUrl, payload);
            window.NexusModal.close();
            if (onSuccess) onSuccess();
          } catch (err) {
            const errBox = document.getElementById('dynamic-form-err');
            errBox.textContent = err.message;
            errBox.classList.remove('hidden');
          }
        }
      }
    ]);
  }

  document.addEventListener('DOMContentLoaded', init);

  return { executeCommand, loadView, openCreateIncidentModal, openIncidentDetail };
})();
