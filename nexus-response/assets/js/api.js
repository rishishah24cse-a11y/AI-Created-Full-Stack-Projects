window.NexusState = {
  user: null,
  csrfToken: '',
  currentView: 'overview',
  selectedLat: null,
  selectedLon: null,
  selectedIncidentId: null,
  categories: [],
  departments: [],
  lastEventId: 0
};

window.NexusUtils = {
  esc(str) {
    if (str === null || str === undefined) return '';
    return String(str)
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;')
      .replace(/'/g, '&#39;');
  },

  badgeForPriority(p) {
    const map = { Critical: 'badge-critical', High: 'badge-high', Medium: 'badge-medium', Low: 'badge-low' };
    return `<span class="badge ${map[p] || 'badge-neutral'}">${this.esc(p)}</span>`;
  },

  badgeForStatus(s) {
    if (['Connected', 'connected', 'Available', 'Open', 'Verified', 'verified', 'fresh', 'success', 'Resolved', 'Closed'].includes(s)) {
      return `<span class="badge badge-green">${this.esc(s)}</span>`;
    }
    if (['Critical', 'unavailable', 'failed', 'denied', 'Full', 'Rejected', 'rejected'].includes(s)) {
      return `<span class="badge badge-red">${this.esc(s)}</span>`;
    }
    if (['Pending Verification', 'pending_verification', 'unverified', 'Assigned', 'Deployed', 'stale', 'unconfigured', 'Reported', 'Response In Progress'].includes(s)) {
      return `<span class="badge badge-amber">${this.esc(s)}</span>`;
    }
    return `<span class="badge badge-neutral">${this.esc(s)}</span>`;
  },

  fmtTime(ts) {
    if (!ts) return '—';
    return `${this.esc(ts)} UTC`;
  },

  hasPerm(perm) {
    const u = window.NexusState.user;
    if (!u) return false;
    if ((u.roles || []).includes('super_admin')) return true;
    return (u.permissions || []).includes(perm);
  }
};

window.NexusAPI = {
  async request(url, options = {}) {
    const method = (options.method || 'GET').toUpperCase();
    const headers = Object.assign({}, options.headers || {});
    if (method !== 'GET' && method !== 'HEAD') {
      if (window.NexusState.csrfToken) {
        headers['X-CSRF-Token'] = window.NexusState.csrfToken;
      }
      if (!(options.body instanceof FormData) && !headers['Content-Type']) {
        headers['Content-Type'] = 'application/json';
      }
    }
    const res = await fetch(url, Object.assign({}, options, { headers, credentials: 'same-origin' }));
    if (res.status === 401 && !url.includes('auth.php')) {
      window.location.replace('login.html');
      throw new Error('Session expired.');
    }
    const data = await res.json().catch(() => ({ ok: false, error: { message: 'Invalid JSON response from server' } }));
    if (!res.ok && data.ok === false && data.error) {
      const err = new Error(data.error.message || 'Request failed');
      err.code = data.error.code || 'API_ERROR';
      err.payload = data;
      throw err;
    }
    return data;
  },

  get(url) {
    return this.request(url, { method: 'GET' });
  },

  post(url, body = {}) {
    return this.request(url, {
      method: 'POST',
      body: body instanceof FormData ? body : JSON.stringify(body)
    });
  }
};

window.NexusModal = {
  open(title, bodyHtml, buttons = []) {
    const root = document.getElementById('modal-root');
    document.getElementById('modal-title').textContent = title;
    document.getElementById('modal-body').innerHTML = bodyHtml;
    const footer = document.getElementById('modal-footer');
    footer.innerHTML = '';
    buttons.forEach(btn => {
      const el = document.createElement('button');
      el.type = 'button';
      el.className = `btn ${btn.cls || ''}`;
      el.textContent = btn.label;
      el.onclick = () => btn.onClick && btn.onClick();
      footer.appendChild(el);
    });
    root.classList.remove('hidden');
  },
  close() {
    document.getElementById('modal-root').classList.add('hidden');
  }
};

document.addEventListener('DOMContentLoaded', () => {
  const closeBtn = document.getElementById('modal-close');
  if (closeBtn) closeBtn.addEventListener('click', () => window.NexusModal.close());
});
