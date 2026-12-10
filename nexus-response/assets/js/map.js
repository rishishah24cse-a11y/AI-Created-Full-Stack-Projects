window.NexusMap = (function () {
  let map = null;
  let clusterGroup = null;
  let layerGroups = {};
  let selectedPin = null;
  let routeLine = null;
  let lastPayload = null;

  const LAYER_DEFS = [
    { key: 'incidents', label: 'Incidents (DB)', color: '#dc2626', checked: true },
    { key: 'disasters', label: 'Disasters / USGS / NASA', color: '#ea580c', checked: true },
    { key: 'weather', label: 'Weather Observations / Alerts', color: '#eab308', checked: true },
    { key: 'hospitals', label: 'Hospitals', color: '#16a34a', checked: true },
    { key: 'fire_stations', label: 'Fire Stations', color: '#f97316', checked: true },
    { key: 'ambulances', label: 'Ambulances', color: '#22d3ee', checked: true },
    { key: 'teams', label: 'Response Teams', color: '#3b82f6', checked: true },
    { key: 'shelters', label: 'Emergency Shelters', color: '#a855f7', checked: true },
    { key: 'road_closures', label: 'Road Closures', color: '#f43f5e', checked: true },
    { key: 'police_units', label: 'Police Units (Restricted)', color: '#64748b', checked: false }
  ];

  function makeCircleMarker(lat, lon, color, radius = 8) {
    return L.circleMarker([lat, lon], {
      radius,
      fillColor: color,
      color: '#ffffff',
      weight: 1.5,
      opacity: 1,
      fillOpacity: 0.88
    });
  }

  function renderView(container) {
    container.innerHTML = `
      <div class="section-header">
        <div>
          <h2 class="section-title">Live GIS Command Center</h2>
          <div class="section-subtitle">All markers originate from verified database records or connected external APIs with explicit origin and timestamp. Click the map to set a spatial command reference point.</div>
        </div>
        <div style="display:flex;gap:8px;">
          <button id="btn-map-refresh" class="btn btn-sm">Refresh Map Layers</button>
        </div>
      </div>
      <div class="map-layout">
        <div class="map-sidebar">
          <div>
            <div class="form-label" style="margin-bottom:4px;">Location Search (OSM Nominatim)</div>
            <div style="display:flex;gap:6px;">
              <input id="map-geo-input" class="input" placeholder="Search city, area, landmark...">
              <button id="btn-map-geo" class="btn btn-primary btn-sm">Find</button>
            </div>
            <div id="map-geo-results" style="margin-top:6px;font-size:12px;"></div>
          </div>
          <div>
            <div class="form-label" style="margin-bottom:4px;">Map Layers</div>
            <div id="map-layer-list"></div>
          </div>
          <div id="map-stats-box" style="border-top:1px solid var(--border-subtle);padding-top:10px;font-size:12px;"></div>
        </div>
        <div id="nexus-map"></div>
      </div>
    `;

    const layerList = document.getElementById('map-layer-list');
    LAYER_DEFS.forEach(def => {
      const row = document.createElement('label');
      row.className = 'layer-toggle';
      row.innerHTML = `
        <span><span class="dot" style="background:${def.color};margin-right:6px;"></span>${def.label}</span>
        <input type="checkbox" data-layer="${def.key}" ${def.checked ? 'checked' : ''}>
      `;
      row.querySelector('input').addEventListener('change', (e) => {
        if (!lastPayload) return;
        def.checked = e.target.checked;
        drawLayers(lastPayload);
      });
      layerList.appendChild(row);
    });

    if (typeof L === 'undefined') {
      document.getElementById('nexus-map').innerHTML = '<div class="empty-state">Leaflet.js failed to load from CDN. Check internet connectivity.</div>';
      return;
    }

    map = L.map('nexus-map').setView([23.0225, 72.5714], 5);
    L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
      maxZoom: 19,
      attribution: '&copy; OpenStreetMap contributors'
    }).addTo(map);

    clusterGroup = typeof L.markerClusterGroup === 'function' ? L.markerClusterGroup() : L.layerGroup();
    map.addLayer(clusterGroup);

    map.on('click', (e) => {
      const lat = Number(e.latlng.lat.toFixed(6));
      const lon = Number(e.latlng.lng.toFixed(6));
      window.NexusState.selectedLat = lat;
      window.NexusState.selectedLon = lon;
      document.getElementById('selected-coords-pill').textContent = `Map Ref: ${lat}, ${lon}`;
      if (selectedPin) map.removeLayer(selectedPin);
      selectedPin = L.circleMarker([lat, lon], { radius: 9, color: '#60a5fa', fillColor: '#2563eb', fillOpacity: 0.4, weight: 2 })
        .addTo(map)
        .bindPopup(`<strong>Selected Spatial Reference</strong><br>${lat}, ${lon}<br><span class="muted">Used by "near my selected location" &amp; shelter commands</span>`)
        .openPopup();
    });

    document.getElementById('btn-map-refresh').addEventListener('click', loadLayers);
    document.getElementById('btn-map-geo').addEventListener('click', geocodeSearch);
    document.getElementById('map-geo-input').addEventListener('keydown', (e) => {
      if (e.key === 'Enter') {
        e.preventDefault();
        geocodeSearch();
      }
    });

    loadLayers();
  }

  async function geocodeSearch() {
    const q = document.getElementById('map-geo-input').value.trim();
    const out = document.getElementById('map-geo-results');
    if (!q) return;
    out.innerHTML = '<span class="muted">Querying OpenStreetMap Nominatim...</span>';
    try {
      const res = await window.NexusAPI.get(`backend/api/datasources.php?action=geocode&q=${encodeURIComponent(q)}`);
      if (!res.ok || !res.results.length) {
        out.innerHTML = `<span class="muted">${window.NexusUtils.esc(res.error || 'No matching places found.')}</span>`;
        return;
      }
      out.innerHTML = res.results.map((r, idx) => `
        <div style="padding:4px 0;border-bottom:1px solid var(--border-subtle);cursor:pointer;" data-idx="${idx}">
          <div>${window.NexusUtils.esc(r.display_name)}</div>
          <div class="mono muted" style="font-size:10px;">${r.lat.toFixed(4)}, ${r.lon.toFixed(4)} (${window.NexusUtils.esc(r.source)})</div>
        </div>
      `).join('');
      out.querySelectorAll('[data-idx]').forEach(el => {
        el.addEventListener('click', () => {
          const item = res.results[Number(el.dataset.idx)];
          if (map) {
            map.setView([item.lat, item.lon], 13);
            window.NexusState.selectedLat = Number(item.lat.toFixed(6));
            window.NexusState.selectedLon = Number(item.lon.toFixed(6));
            document.getElementById('selected-coords-pill').textContent = `Map Ref: ${window.NexusState.selectedLat}, ${window.NexusState.selectedLon}`;
          }
        });
      });
    } catch (err) {
      out.innerHTML = `<span style="color:#fca5a5;">${window.NexusUtils.esc(err.message)}</span>`;
    }
  }

  async function loadLayers() {
    if (!map) return;
    try {
      const data = await window.NexusAPI.get('backend/api/map.php');
      lastPayload = data.layers;
      drawLayers(data.layers);
    } catch (err) {
      const stats = document.getElementById('map-stats-box');
      if (stats) stats.innerHTML = `<span style="color:#fca5a5;">Failed to load layers: ${window.NexusUtils.esc(err.message)}</span>`;
    }
  }

  function drawLayers(layers) {
    if (!map || !clusterGroup) return;
    clusterGroup.clearLayers();
    Object.values(layerGroups).forEach(g => map.removeLayer(g));
    layerGroups = {};

    const esc = window.NexusUtils.esc;
    const enabled = {};
    LAYER_DEFS.forEach(d => { enabled[d.key] = d.checked; });

    let totalMarkers = 0;

    if (enabled.incidents) {
      (layers.incidents || []).forEach(inc => {
        const m = makeCircleMarker(Number(inc.latitude), Number(inc.longitude), inc.priority === 'Critical' ? '#dc2626' : '#ef4444', 9);
        m.bindPopup(`
          <strong>${esc(inc.incident_number)}: ${esc(inc.title)}</strong><br>
          Priority: <b>${esc(inc.priority)}</b> | Status: <b>${esc(inc.status)}</b><br>
          Verification: <b>${esc(inc.verification_status)}</b><br>
          Origin: ${esc(inc.reporting_source)} (${esc(inc.coordinate_source || 'verified')})<br>
          Reported: ${esc(inc.reported_at)} UTC
        `);
        clusterGroup.addLayer(m);
        totalMarkers++;
      });
    }

    if (enabled.disasters) {
      (layers.disasters || []).forEach(ev => {
        const m = makeCircleMarker(Number(ev.latitude), Number(ev.longitude), '#ea580c', 8);
        m.bindPopup(`
          <strong>[${esc(ev.event_type)}] ${esc(ev.title)}</strong><br>
          Severity: <b>${esc(ev.severity)}</b> ${ev.magnitude_or_scale ? '| Scale: ' + esc(ev.magnitude_or_scale) : ''}<br>
          Provider: <b>${esc(ev.provider_code)}</b><br>
          Occurred: ${esc(ev.occurred_at)} UTC<br>
          Fetched: ${esc(ev.fetched_at)} UTC
          ${ev.source_url ? `<br><a href="${esc(ev.source_url)}" target="_blank" rel="noopener">Official Source Link</a>` : ''}
        `);
        clusterGroup.addLayer(m);
        totalMarkers++;
      });
    }

    if (enabled.weather) {
      (layers.weather || []).forEach(w => {
        const m = makeCircleMarker(Number(w.latitude), Number(w.longitude), '#eab308', 7);
        m.bindPopup(`
          <strong>Weather (${esc(w.severity)}): ${esc(w.headline)}</strong><br>
          ${esc(w.description)}<br>
          Provider: ${esc(w.provider_code)}<br>
          Effective: ${esc(w.effective_at)} UTC | Fetched: ${esc(w.fetched_at)} UTC
        `);
        clusterGroup.addLayer(m);
        totalMarkers++;
      });
    }

    if (enabled.hospitals) {
      (layers.hospitals || []).forEach(h => {
        const m = makeCircleMarker(Number(h.latitude), Number(h.longitude), '#16a34a', 7);
        m.bindPopup(`
          <strong>Hospital: ${esc(h.name)}</strong><br>
          Available Beds: ${h.available_beds ?? 'Unverified'} | ICU: ${h.icu_beds_available ?? 'Unverified'}<br>
          Source: ${esc(h.verification_source)} | Updated: ${esc(h.source_updated_at || h.updated_at)} UTC
        `);
        clusterGroup.addLayer(m);
        totalMarkers++;
      });
    }

    if (enabled.fire_stations) {
      (layers.fire_stations || []).forEach(fs => {
        const m = makeCircleMarker(Number(fs.latitude), Number(fs.longitude), '#f97316', 7);
        m.bindPopup(`<strong>Fire Station: ${esc(fs.name)}</strong><br>Code: ${esc(fs.station_code)}<br>Source: ${esc(fs.source)}`);
        clusterGroup.addLayer(m);
        totalMarkers++;
      });
    }

    if (enabled.ambulances) {
      (layers.ambulances || []).forEach(a => {
        const m = makeCircleMarker(Number(a.current_latitude), Number(a.current_longitude), '#22d3ee', 7);
        m.bindPopup(`
          <strong>Ambulance ${esc(a.unit_code)} (${esc(a.vehicle_type)})</strong><br>
          Status: <b>${esc(a.status)}</b><br>
          Location Source: ${esc(a.location_source || 'Unknown')}<br>
          Timestamp: ${esc(a.location_timestamp || a.updated_at)} UTC
        `);
        clusterGroup.addLayer(m);
        totalMarkers++;
      });
    }

    if (enabled.teams) {
      (layers.teams || []).forEach(t => {
        const m = makeCircleMarker(Number(t.current_latitude), Number(t.current_longitude), '#3b82f6', 7);
        m.bindPopup(`
          <strong>Team ${esc(t.team_code)}: ${esc(t.name)}</strong><br>
          Status: <b>${esc(t.status)}</b> | Type: ${esc(t.team_type)}<br>
          Location Source: ${esc(t.location_source || 'Base')} (${esc(t.location_timestamp || t.updated_at)} UTC)
        `);
        clusterGroup.addLayer(m);
        totalMarkers++;
      });
    }

    if (enabled.shelters) {
      (layers.shelters || []).forEach(s => {
        const m = makeCircleMarker(Number(s.latitude), Number(s.longitude), '#a855f7', 7);
        m.bindPopup(`
          <strong>Shelter: ${esc(s.name)}</strong><br>
          Status: <b>${esc(s.status)}</b> | Available Capacity: ${s.available_capacity ?? 'Unknown'}<br>
          Source: ${esc(s.source)} | Verified: ${esc(s.last_verified_at || s.updated_at)} UTC
        `);
        clusterGroup.addLayer(m);
        totalMarkers++;
      });
    }

    if (enabled.road_closures) {
      (layers.road_closures || []).forEach(rc => {
        const m = makeCircleMarker(Number(rc.latitude), Number(rc.longitude), '#f43f5e', 7);
        m.bindPopup(`<strong>${esc(rc.disruption_type)}: ${esc(rc.road_or_route_name)}</strong><br>Severity: ${esc(rc.severity)}<br>Source: ${esc(rc.source)} | ${esc(rc.reported_at)} UTC`);
        clusterGroup.addLayer(m);
        totalMarkers++;
      });
    }

    if (enabled.police_units) {
      (layers.police_units || []).forEach(pu => {
        const m = makeCircleMarker(Number(pu.latitude), Number(pu.longitude), '#64748b', 7);
        m.bindPopup(`<strong>Police Unit: ${esc(pu.station_name)}</strong><br>Code: ${esc(pu.unit_code)} | Status: ${esc(pu.status)}`);
        clusterGroup.addLayer(m);
        totalMarkers++;
      });
    }

    const stats = document.getElementById('map-stats-box');
    if (stats) {
      stats.innerHTML = `
        <strong>Geographical Layer Counts</strong><br>
        Rendered Markers: <b>${totalMarkers}</b><br>
        Incidents: ${(layers.incidents || []).length} | Disasters: ${(layers.disasters || []).length}<br>
        Weather: ${(layers.weather || []).length} | Hospitals: ${(layers.hospitals || []).length}<br>
        Shelters: ${(layers.shelters || []).length} | Ambulances: ${(layers.ambulances || []).length}
      `;
    }
  }

  function drawRoute(fromLat, fromLon, toLat, toLon) {
    if (!map) return;
    if (routeLine) map.removeLayer(routeLine);
    routeLine = L.polyline([[fromLat, fromLon], [toLat, toLon]], { color: '#38bdf8', weight: 3, dashArray: '6, 6' }).addTo(map);
    map.fitBounds(routeLine.getBounds(), { padding: [40, 40] });
  }

  return { renderView, loadLayers, drawRoute };
})();
