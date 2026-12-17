(() => {
  if (typeof window === 'undefined' || !window.settings) return;

  const basePath = '/' + String(window.settings.secure_path || 'admin').replace(/^\/+|\/+$/g, '');
  const getToken = () => {
    try {
      const raw = localStorage.getItem('Xboard_access_token');
      if (!raw) return '';
      const parsed = JSON.parse(raw);
      return parsed && parsed.value ? String(parsed.value) : '';
    } catch (_) {
      return '';
    }
  };

  const api = async (path, method = 'GET', body = null) => {
    const token = getToken();
    if (!token) throw new Error('Please sign in to admin first');
    const headers = {
      'Authorization': token,
      'Accept': 'application/json',
      'Content-Language': localStorage.getItem('i18nextLng') || 'en-US',
    };
    const opts = { method, headers };
    if (body !== null) {
      headers['Content-Type'] = 'application/json';
      opts.body = JSON.stringify(body);
    }
    const res = await fetch('/api/v2' + basePath + path, opts);
    const json = await res.json().catch(() => ({}));
    if (!res.ok) {
      throw new Error(json.message || ('HTTP ' + res.status));
    }
    return json;
  };

  const esc = (v) => String(v ?? '').replace(/[&<>"']/g, (c) => ({
    '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'
  }[c]));

  const fmtTime = (ts) => {
    if (!ts) return 'Never';
    try {
      return new Date(Number(ts) * 1000).toLocaleString();
    } catch (_) {
      return String(ts);
    }
  };

  const mount = () => {
    if (document.getElementById('xboardplus-ops-launcher')) return;

    const style = document.createElement('style');
    style.textContent = `
      #xboardplus-ops-launcher { position: fixed; right: 18px; bottom: 18px; z-index: 9998; background: #18181b; color: #fff; border: 1px solid #3f3f46; border-radius: 9999px; padding: 8px 14px; font-size: 12px; font-weight: 600; cursor: pointer; box-shadow: 0 6px 20px rgba(0,0,0,0.22); }
      #xboardplus-ops-launcher:hover { background: #27272a; }
      #xboardplus-ops-drawer { position: fixed; inset: 0; z-index: 9999; background: rgba(0,0,0,0.45); display: none; justify-content: flex-end; }
      #xboardplus-ops-drawer.open { display: flex; }
      #xboardplus-ops-panel { width: min(680px, 96vw); height: 100%; background: #ffffff; color: #18181b; overflow-y: auto; padding: 20px; box-sizing: border-box; font-family: system-ui, -apple-system, sans-serif; }
      .dark #xboardplus-ops-panel { background: #09090b; color: #fafafa; }
      .xp-tabs { display: flex; gap: 6px; flex-wrap: wrap; border-bottom: 1px solid #e4e4e7; padding-bottom: 10px; margin-bottom: 16px; }
      .xp-tab { border: 1px solid #d4d4d8; background: transparent; color: inherit; padding: 6px 10px; border-radius: 6px; cursor: pointer; font-size: 12px; font-weight: 600; }
      .xp-tab.active { background: #18181b; color: #fff; border-color: #18181b; }
      .xp-card { border: 1px solid #e4e4e7; border-radius: 8px; padding: 14px; margin-bottom: 12px; }
      .xp-row { display: flex; align-items: center; justify-content: space-between; gap: 10px; margin: 8px 0; font-size: 13px; }
      .xp-btn { background: #18181b; color: #fff; border: none; padding: 6px 12px; border-radius: 6px; cursor: pointer; font-size: 12px; font-weight: 600; }
      .xp-btn.sec { background: #e4e4e7; color: #18181b; }
      .xp-input { border: 1px solid #d4d4d8; border-radius: 6px; padding: 5px 8px; font-size: 12px; background: transparent; color: inherit; }
      .xp-table { width: 100%; border-collapse: collapse; font-size: 12px; margin-top: 8px; }
      .xp-table th, .xp-table td { border-bottom: 1px solid #e4e4e7; padding: 6px 8px; text-align: left; }
      .xp-badge { display: inline-block; padding: 2px 6px; border-radius: 4px; font-size: 11px; font-weight: 600; }
      .xp-ok { background: #dcfce7; color: #166534; }
      .xp-warn { background: #fef3c7; color: #92400e; }
    `;
    document.head.appendChild(style);

    const btn = document.createElement('button');
    btn.id = 'xboardplus-ops-launcher';
    btn.type = 'button';
    btn.textContent = 'Plus Operations';
    document.body.appendChild(btn);

    const drawer = document.createElement('div');
    drawer.id = 'xboardplus-ops-drawer';
    drawer.innerHTML = `
      <div id="xboardplus-ops-panel">
        <div class="xp-row">
          <h2 style="margin:0;font-size:16px;font-weight:700;">XboardPlus Operations</h2>
          <button id="xp-close" class="xp-btn sec" type="button">Close</button>
        </div>
        <div class="xp-tabs">
          <button class="xp-tab active" data-tab="smart-reminders" type="button">Email Settings → Smart Reminders</button>
          <button class="xp-tab" data-tab="sync" type="button">User Resync & Delivery</button>
          <button class="xp-tab" data-tab="health" type="button">Data Health & Sessions</button>
          <button class="xp-tab" data-tab="compat" type="button">Node Compatibility</button>
        </div>
        <div id="xp-body" style="font-size:13px;">Loading...</div>
      </div>
    `;
    document.body.appendChild(drawer);

    let currentTab = 'smart-reminders';
    const bodyEl = drawer.querySelector('#xp-body');

    const renderSmartReminders = async () => {
      bodyEl.innerHTML = 'Loading Smart Reminders...';
      const cfg = (await api('/config/fetch?key=email')).data?.email || {};
      const rules = [
        ['smart_reminder_expire_7d', '7 days before expiry', 'smartExpire7d'],
        ['smart_reminder_expire_3d', '3 days before expiry', 'smartExpire3d'],
        ['smart_reminder_expire_24h', '24 hours before expiry', 'smartExpire24h'],
        ['smart_reminder_traffic_80', '80% traffic usage', 'smartTraffic80'],
        ['smart_reminder_traffic_95', '95% traffic usage', 'smartTraffic95'],
        ['smart_reminder_traffic_exhausted', 'Traffic exhausted (100%)', 'smartTrafficExhausted'],
        ['smart_reminder_expired', 'Subscription expired', 'smartExpired'],
      ];
      bodyEl.innerHTML = `
        <div class="xp-card">
          <div class="xp-row">
            <strong>Smart Reminders Master Switch</strong>
            <input type="checkbox" id="xp-sr-enable" ${cfg.smart_reminder_enable ? 'checked' : ''} />
          </div>
          ${rules.map(([key, label, tpl]) => `
            <div class="xp-row">
              <span>${esc(label)} <small style="opacity:.7">(${esc(tpl)})</small></span>
              <input type="checkbox" data-sr-key="${esc(key)}" ${cfg[key] ? 'checked' : ''} />
            </div>
          `).join('')}
          <div class="xp-row">
            <span>Max reminders per run</span>
            <input class="xp-input" type="number" id="xp-sr-max" value="${esc(cfg.smart_reminder_max_per_run ?? 200)}" />
          </div>
          <div class="xp-row">
            <span>Reserved auth email slots</span>
            <input class="xp-input" type="number" id="xp-sr-auth" value="${esc(cfg.smart_reminder_reserved_auth_slots ?? 20)}" />
          </div>
          <div class="xp-row">
            <span>Support URL fallback</span>
            <input class="xp-input" type="text" id="xp-sr-support" style="width:260px" value="${esc(cfg.smart_reminder_support_url ?? '')}" />
          </div>
          <div style="display:flex;gap:8px;margin-top:12px;">
            <button id="xp-sr-save" class="xp-btn" type="button">Save Smart Reminders</button>
            <button id="xp-sr-preview" class="xp-btn sec" type="button">Preview Candidates</button>
          </div>
          <div id="xp-sr-out" style="margin-top:10px;"></div>
        </div>
      `;
      bodyEl.querySelector('#xp-sr-save').onclick = async () => {
        const payload = {
          smart_reminder_enable: bodyEl.querySelector('#xp-sr-enable').checked ? 1 : 0,
          smart_reminder_max_per_run: Number(bodyEl.querySelector('#xp-sr-max').value || 200),
          smart_reminder_reserved_auth_slots: Number(bodyEl.querySelector('#xp-sr-auth').value || 20),
          smart_reminder_support_url: bodyEl.querySelector('#xp-sr-support').value || '',
        };
        bodyEl.querySelectorAll('[data-sr-key]').forEach((el) => {
          payload[el.getAttribute('data-sr-key')] = el.checked ? 1 : 0;
        });
        await api('/config/save', 'POST', payload);
        bodyEl.querySelector('#xp-sr-out').innerHTML = '<span class="xp-badge xp-ok">Saved</span>';
      };
      bodyEl.querySelector('#xp-sr-preview').onclick = async () => {
        const res = (await api('/mail/smart-reminders/preview', 'POST', { limit: 25 })).data || {};
        bodyEl.querySelector('#xp-sr-out').innerHTML = `
          <div>Eligible: <strong>${esc(res.queued)}</strong> · Deferred: <strong>${esc(res.deferred)}</strong> · Budget: <strong>${esc(res.budget)}</strong> (Reserved Auth: ${esc(res.reserved_auth_slots)})</div>
          ${(res.preview || []).length ? `<table class="xp-table"><thead><tr><th>User</th><th>Rule</th><th>Delay</th><th>Next Reset</th></tr></thead><tbody>${res.preview.map((p) => `<tr><td>${esc(p.email)}</td><td>${esc(p.rule)}</td><td>${esc(p.delay_seconds)}s</td><td>${esc(p.vars?.next_reset_at || '-')}</td></tr>`).join('')}</tbody></table>` : '<div>No matching candidates right now.</div>'}
        `;
      };
    };

    const renderSync = async () => {
      bodyEl.innerHTML = 'Loading sync status...';
      const status = (await api('/user/syncStatus')).data || {};
      bodyEl.innerHTML = `
        <div class="xp-card">
          <div class="xp-row"><span>Last confirmed sync:</span><strong>${esc(fmtTime(status.last_sync_success_at))}</strong></div>
          <div class="xp-row"><span>Oldest pending change:</span><strong>${esc(fmtTime(status.oldest_pending_change_at))}</strong></div>
          <div class="xp-row"><span>Counts:</span><code>pending=${esc(status.counts?.pending)} published=${esc(status.counts?.published)} socket_accepted=${esc(status.counts?.socket_accepted)} failed=${esc(status.counts?.failed)} confirmed=${esc(status.counts?.confirmed)}</code></div>
          <div class="xp-row" style="margin-top:12px;">
            <input id="xp-resync-uid" class="xp-input" type="number" placeholder="User ID" />
            <button id="xp-resync-btn" class="xp-btn" type="button">Resync User</button>
          </div>
          <div id="xp-resync-out" style="margin-top:8px;"></div>
        </div>
      `;
      bodyEl.querySelector('#xp-resync-btn').onclick = async () => {
        const id = Number(bodyEl.querySelector('#xp-resync-uid').value || 0);
        if (!id) return;
        const r = (await api('/user/resync', 'POST', { id })).data || {};
        bodyEl.querySelector('#xp-resync-out').innerHTML = `<span class="xp-badge xp-ok">Queued ${esc(r.queued)} deliveries · Published ${esc(r.summary?.published)}</span>`;
      };
    };

    const renderHealth = async () => {
      bodyEl.innerHTML = 'Loading data health...';
      const res = (await api('/system/dataHealth')).data || {};
      const c = res.counts || {};
      bodyEl.innerHTML = `
        <div class="xp-card">
          <div class="xp-row"><span>Orphan ticket messages</span><strong>${esc(c.orphan_ticket_messages)}</strong></div>
          <div class="xp-row"><span>Orphan reset logs</span><strong>${esc(c.orphan_reset_logs)}</strong></div>
          <div class="xp-row"><span>Missing inviters</span><strong>${esc(c.missing_inviters)}</strong></div>
          <div class="xp-row"><span>Inactive-node retries</span><strong>${esc(c.inactive_node_retries)}</strong></div>
          <div class="xp-row"><span>Aging sessions (${esc(res.session_retention_days)}d)</span><strong>${esc(c.aging_sessions)}</strong></div>
          <div class="xp-row" style="margin-top:12px;">
            <input id="xp-days" class="xp-input" type="number" min="1" value="${esc(res.session_retention_days || 90)}" />
            <div style="display:flex;gap:8px;">
              <button id="xp-dry" class="xp-btn sec" type="button">Dry Run</button>
              <button id="xp-prune" class="xp-btn" type="button">Prune Aging Sessions</button>
            </div>
          </div>
          <div id="xp-health-out" style="margin-top:8px;"></div>
        </div>
      `;
      const runPrune = async (dry) => {
        const days = Number(bodyEl.querySelector('#xp-days').value || 90);
        const r = (await api('/system/dataHealth/pruneSessions', 'POST', { days, dry_run: dry })).data || {};
        bodyEl.querySelector('#xp-health-out').innerHTML = `<span class="xp-badge xp-ok">${dry ? 'Dry-run' : 'Executed'}: matched=${esc(r.matched)}, deleted=${esc(r.deleted)} (audited)</span>`;
      };
      bodyEl.querySelector('#xp-dry').onclick = () => runPrune(true);
      bodyEl.querySelector('#xp-prune').onclick = () => runPrune(false);
    };

    const renderCompat = async () => {
      bodyEl.innerHTML = 'Loading node compatibility...';
      const data = (await api('/system/nodeCompatibility')).data || {};
      const nodes = data.nodes || [];
      bodyEl.innerHTML = `
        <div class="xp-card">
          <strong>Serving Nodes (${esc(nodes.length)})</strong>
          <table class="xp-table">
            <thead><tr><th>Node</th><th>Version</th><th>Report ID</th><th>Sync ACK</th><th>Last Confirmed</th><th>Pending</th></tr></thead>
            <tbody>
              ${nodes.map((n) => `
                <tr>
                  <td>#${esc(n.id)} ${esc(n.name)}</td>
                  <td>${esc(n.agent_version || 'legacy')}</td>
                  <td><span class="xp-badge ${n.supports_report_id ? 'xp-ok' : 'xp-warn'}">${n.supports_report_id ? 'Yes' : 'Legacy'}</span></td>
                  <td><span class="xp-badge ${n.supports_sync_ack ? 'xp-ok' : 'xp-warn'}">${n.supports_sync_ack ? 'Yes' : 'Legacy'}</span></td>
                  <td>${esc(fmtTime(n.last_sync_success_at))}</td>
                  <td>${esc(n.pending_deliveries)}</td>
                </tr>
              `).join('')}
            </tbody>
          </table>
        </div>
      `;
    };

    const loadTab = async (tab) => {
      currentTab = tab;
      drawer.querySelectorAll('.xp-tab').forEach((t) => {
        t.classList.toggle('active', t.getAttribute('data-tab') === tab);
      });
      try {
        if (tab === 'smart-reminders') await renderSmartReminders();
        else if (tab === 'sync') await renderSync();
        else if (tab === 'health') await renderHealth();
        else if (tab === 'compat') await renderCompat();
      } catch (e) {
        bodyEl.innerHTML = `<div class="xp-badge xp-warn">${esc(e.message || 'Failed')}</div>`;
      }
    };

    drawer.querySelector('#xp-close').onclick = () => drawer.classList.remove('open');
    drawer.onclick = (e) => { if (e.target === drawer) drawer.classList.remove('open'); };
    drawer.querySelectorAll('.xp-tab').forEach((t) => {
      t.onclick = () => loadTab(t.getAttribute('data-tab'));
    });
    btn.onclick = () => {
      drawer.classList.add('open');
      loadTab(currentTab);
    };
  };

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', mount);
  } else {
    mount();
  }
})();
