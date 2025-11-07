// js/admin_dashboard.js  — updated
document.addEventListener('DOMContentLoaded', () => {
  /* -------------------- DOM 要素 -------------------- */
  const searchInput = document.getElementById('searchUser');
  const filterToggle = document.getElementById('filterToggle');
  const filterPanel = document.getElementById('filterPanel');
  const filterSafety = document.getElementById('filterSafety');
  const filterGroup = document.getElementById('filterGroup');
  const chartGroups = document.getElementById('chartGroups');
  const updateChartsBtn = document.getElementById('updateCharts');
  const clearChartsBtn = document.getElementById('clearCharts');
  const userTableBody = document.querySelector('#userTable tbody');
  const chartsContainer = document.getElementById('chartsContainer');
  const startTrainingBtn = document.getElementById('startTraining');

  const selectAllCheckbox = document.getElementById('selectAllUsers');
  const bulkStatusSelect = document.getElementById('bulkStatusSelect');
  const applyBulkBtn = document.getElementById('applyBulk');

  // stats grid container (dynamic now)
  const statsGrid = document.querySelector('.stats-grid');

  /* -------------------- 設定 -------------------- */
  const APP_PREFIX = '/apps/earthquake_notify/api';
  const APP_PREFIX_ADMIN = '/apps/earthquake_notify/admin';
  const chartJsCdn = 'https://cdn.jsdelivr.net/npm/chart.js@2.9.4/dist/Chart.min.js';

  let _users = [];
  let _groups = [];
  let _statuses = null; // 管理画面で定義されたラベル配列
  let _regions = null;

  let selectedUids = new Set();
  let chartInstances = {};
  let ChartLibLoaded = false;

  /* --- カラー設定: 優先順で色を返す --- */
  const PRIORITY_COLORS = ['#4CAF50', '#F44336', '#FFEB3B', '#2196F3', '#9E9E9E']; // 緑, 赤, 黄, 青, 灰

  function getColorForIndex(i) {
    if (i < PRIORITY_COLORS.length) return PRIORITY_COLORS[i];
    // それ以外は HSL で生成（目立ちすぎない彩度/明度）
    const hue = (i * 47) % 360;
    return `hsl(${hue} 65% 50%)`;
  }

  /* -------------------- ヘルパー: API fetch -------------------- */
  function apiFetch(path, opts = {}) {
    const headers = opts.headers || {};
    headers['requesttoken'] = (typeof OC !== 'undefined' && OC.requestToken) ? OC.requestToken : '';
    headers['Accept'] = 'application/json';
    if (opts.body && typeof opts.body === 'object') {
      headers['Content-Type'] = 'application/json';
      opts.body = JSON.stringify(opts.body);
    }
    return fetch(path, {
      credentials: 'same-origin',
      ...opts,
      headers
    }).then(resp => {
      if (!resp.ok) {
        return resp.text().then(text => { throw { status: resp.status, text }; });
      }
      return resp.json();
    });
  }

  /* -------------------- 設定読み込み -------------------- */
  function loadSettings() {
    return apiFetch(`${APP_PREFIX_ADMIN}/get`)
      .then(data => {
        _regions = Array.isArray(data.regions) ? data.regions : [];
        _statuses = Array.isArray(data.statuses) ? data.statuses : [];
        if (!_statuses || _statuses.length === 0) {
          _statuses = ['安全','危険','出勤不可','不明'];
        }
        populateBulkStatusSelect();
        return data;
      })
      .catch(err => {
        console.error('failed to load settings', err);
        _statuses = ['安全','危険','出勤不可','不明'];
        _regions = [];
        populateBulkStatusSelect();
      });
  }

  function populateBulkStatusSelect() {
    if (!bulkStatusSelect) return;
    bulkStatusSelect.innerHTML = '<option value="">状態を選択</option>';
    const statusesForOptions = Array.isArray(_statuses) && _statuses.length ? _statuses : ['安全','危険','出勤不可','不明'];
    statusesForOptions.forEach(s => {
      const opt = document.createElement('option');
      opt.value = s;
      opt.textContent = s;
      bulkStatusSelect.appendChild(opt);
    });
  }

  /* -------------------- ユーザー読み込み -------------------- */
  function loadUsers(silent = false) {
    return apiFetch(`${APP_PREFIX}/users`)
      .then(data => {
        _users = data.users || [];
        _groups = data.groups || [];
        updateSelectOptionsPreserve(filterGroup, _groups, true);
        updateSelectOptionsPreserve(chartGroups, _groups, false);
        renderTable();
        renderChartsFromSelection();
        updateStats();
      })
      .catch(err => {
        console.error('failed to load users', err);
        if (!silent) {
          alert('ユーザー一覧の取得に失敗しました。コンソールを確認してください。');
        }
      });
  }

  function updateSelectOptionsPreserve(selectEl, items, includeAllOption = false) {
    if (!selectEl) return;
    const prevSelected = Array.from(selectEl.selectedOptions).map(o => o.value);
    selectEl.innerHTML = '';
    if (includeAllOption) {
      const allOpt = document.createElement('option');
      allOpt.value = 'all';
      allOpt.textContent = 'All Groups';
      selectEl.appendChild(allOpt);
    }
    (items || []).forEach(g => {
      const opt = document.createElement('option');
      opt.value = g;
      opt.textContent = g;
      if (prevSelected.includes(g)) opt.selected = true;
      selectEl.appendChild(opt);
    });
    if (includeAllOption && selectEl.selectedOptions.length === 0) {
      selectEl.value = 'all';
    }
  }

  /* -------------------- テーブル描画 -------------------- */
  function createStatusSelectForUser(u) {
    const select = document.createElement('select');
    select.className = 'status-select';
    const statusesForOptions = Array.isArray(_statuses) && _statuses.length ? _statuses.slice() : ['安全','危険','出勤不可','不明'];

    if (u.status && !statusesForOptions.includes(u.status)) {
      statusesForOptions.push(u.status);
    }

    statusesForOptions.forEach(s => {
      const option = document.createElement('option');
      option.value = s;
      option.textContent = s;
      if (u.status === s) option.selected = true;
      select.appendChild(option);
    });

    return select;
  }

  function renderTable() {
    if (!userTableBody) return;
    const search = (searchInput.value || '').toLowerCase();
    const group = filterGroup.value || 'all';
    const statusFilter = filterSafety.value || 'all';
    userTableBody.innerHTML = '';

    (_users || [])
      .filter(u => {
        const uidMatch = u.uid && u.uid.toLowerCase().includes(search);
        const nameMatch = u.displayName && u.displayName.toLowerCase().includes(search);
        return !search || uidMatch || nameMatch;
      })
      .filter(u => (group === 'all' || (u.groups && u.groups.includes(group))))
      .filter(u => (statusFilter === 'all' || u.status === statusFilter))
      .forEach(u => {
        const tr = document.createElement('tr');

        // checkbox
        const tdCheck = document.createElement('td');
        tdCheck.style.textAlign = 'center';
        const cb = document.createElement('input');
        cb.type = 'checkbox';
        cb.className = 'user-select-checkbox';
        cb.dataset.uid = u.uid;
        cb.checked = selectedUids.has(u.uid);
        cb.addEventListener('change', (ev) => {
          if (ev.target.checked) selectedUids.add(u.uid);
          else selectedUids.delete(u.uid);
          if (!ev.target.checked && selectAllCheckbox) selectAllCheckbox.checked = false;
        });
        tdCheck.appendChild(cb);

        // name
        const tdName = document.createElement('td');
        tdName.textContent = u.displayName || u.uid || '';

        // groups
        const tdGroup = document.createElement('td');
        tdGroup.textContent = (u.groups || []).join(', ');

        // status (select)
        const tdStatus = document.createElement('td');
        const select = createStatusSelectForUser(u);
        select.addEventListener('change', () => {
          const newStatus = select.value;
          fetch(`${APP_PREFIX}/users/${encodeURIComponent(u.uid)}/status`, {
            method: 'POST',
            headers: {
              'Content-Type': 'application/json',
              'requesttoken': (typeof OC !== 'undefined' && OC.requestToken) ? OC.requestToken : ''
            },
            body: JSON.stringify({ status: newStatus }),
            credentials: 'same-origin'
          }).then(resp => {
            if (!resp.ok) return resp.text().then(t=>{throw {status:resp.status,text:t}});
            u.status = newStatus;
            updateStats();
            renderChartsFromSelection();
          }).catch(err => {
            console.error('failed to update status', err);
            alert('状態の保存に失敗しました。ページをリロードしてください。');
            select.value = u.status || '';
          });
        });
        tdStatus.appendChild(select);

        // last update (if available)
        const tdUpdated = document.createElement('td');
        tdUpdated.textContent = (u.updatedAt || u.lastUpdate || '-') ;

        tr.appendChild(tdCheck);
        tr.appendChild(tdName);
        tr.appendChild(tdGroup);
        tr.appendChild(tdStatus);

        userTableBody.appendChild(tr);
      });

    // selectAll がチェックされていたらフィルタ後の行すべて選択
    if (selectAllCheckbox && selectAllCheckbox.checked) {
      document.querySelectorAll('input.user-select-checkbox').forEach(cb => {
        cb.checked = true;
        selectedUids.add(cb.dataset.uid);
      });
    }
  }

  /* -------------------- 統計更新（動的） -------------------- */
  function updateStats() {
    // statsGrid がないなら終了
    if (!statsGrid) return;

    const usedStatuses = Array.isArray(_statuses) && _statuses.length ? _statuses.slice() : ['安全','危険','出勤不可','不明'];
    const counts = {};
    usedStatuses.forEach(s => counts[s] = 0);
    counts._other = 0;

    (_users || []).forEach(u => {
      const s = (u.status !== undefined && u.status !== null) ? u.status : '_unknown';
      if (usedStatuses.includes(s)) counts[s]++; else counts._other++;
    });

    // statsGrid をクリアして再構築（設定された状態のみ表示）
    statsGrid.innerHTML = '';
    usedStatuses.forEach((label, idx) => {
      const card = document.createElement('div');
      card.className = 'stat-card';
      // 色は数値部分に付ける
      const num = document.createElement('div');
      num.className = 'stat-number';
      num.textContent = counts[label] ?? 0;
      num.style.color = getColorForIndex(idx);
      const lbl = document.createElement('div');
      lbl.className = 'stat-label';
      lbl.textContent = label;
      card.appendChild(num);
      card.appendChild(lbl);
      statsGrid.appendChild(card);
    });

    // もしその他（未マッチ）があれば灰色のカードで表示
    if (counts._other > 0) {
      const card = document.createElement('div');
      card.className = 'stat-card unknown';
      const num = document.createElement('div');
      num.className = 'stat-number';
      num.textContent = counts._other;
      num.style.color = getColorForIndex(usedStatuses.length); // next color
      const lbl = document.createElement('div');
      lbl.className = 'stat-label';
      lbl.textContent = 'その他';
      card.appendChild(num);
      card.appendChild(lbl);
      statsGrid.appendChild(card);
    }
  }

  /* -------------------- チャート描画 -------------------- */
  function loadChartJsIfNeeded() {
    return new Promise((resolve, reject) => {
      if (ChartLibLoaded || typeof window.Chart !== 'undefined') {
        ChartLibLoaded = true;
        return resolve();
      }
      const s = document.createElement('script');
      s.src = chartJsCdn;
      s.onload = () => { ChartLibLoaded = true; resolve(); };
      s.onerror = () => reject(new Error('Failed to load Chart.js'));
      document.head.appendChild(s);
    });
  }

  function clearAllCharts() {
    Object.values(chartInstances).forEach(ch => { try { ch.destroy(); } catch(e) {} });
    chartInstances = {};
    if (chartsContainer) chartsContainer.innerHTML = '';
  }

  function renderChartsForGroups(groupsToRender) {
    clearAllCharts();
    if (!groupsToRender || groupsToRender.length === 0) return;

    const usedStatuses = Array.isArray(_statuses) && _statuses.length ? _statuses.slice() : ['安全','危険','出勤不可','不明'];

    groupsToRender.forEach(groupName => {
      const usersInGroup = _users.filter(u => Array.isArray(u.groups) && u.groups.includes(groupName));
      const counts = {};
      usedStatuses.forEach(s => counts[s] = 0);
      counts['_other'] = 0;

      usersInGroup.forEach(u => {
        const s = (u.status !== undefined && u.status !== null) ? u.status : '_unknown';
        if (usedStatuses.includes(s)) counts[s]++; 
        else if (s === '_unknown' || s === '') counts[usedStatuses[usedStatuses.length - 1]]++;
        else counts['_other']++;
      });

      // build card
      const card = document.createElement('div');
      card.className = 'chart-card';
      card.style.display = 'inline-block';
      card.style.width = '320px';
      card.style.margin = '8px';
      card.style.verticalAlign = 'top';
      card.style.padding = '8px';
      card.style.borderRadius = '6px';
      card.style.background = '#fff';

      const title = document.createElement('div');
      const total = Object.keys(counts).reduce((s,k) => s + (k === '_other' ? 0 : counts[k]), 0);
      title.textContent = `${groupName} （合計 ${total}）`;
      title.style.fontWeight = '600';
      title.style.marginBottom = '6px';
      card.appendChild(title);

      const canvas = document.createElement('canvas');
      canvas.width = 300; canvas.height = 200;
      card.appendChild(canvas);

      const details = document.createElement('div');
      details.style.marginTop = '6px';
      usedStatuses.forEach(lbl => {
        const span = document.createElement('div');
        span.textContent = `${lbl}: ${counts[lbl]}`;
        details.appendChild(span);
      });
      if (counts['_other'] > 0) {
        const span = document.createElement('div');
        span.textContent = `その他: ${counts['_other']}`;
        details.appendChild(span);
      }
      card.appendChild(details);
      chartsContainer.appendChild(card);

      // prepare chart data & colors
      const data = usedStatuses.map(lbl => counts[lbl] || 0);
      const colors = usedStatuses.map((_, idx) => getColorForIndex(idx));
      if (counts['_other'] > 0) {
        data.push(counts['_other']);
        colors.push(getColorForIndex(usedStatuses.length));
      }
      const labels = usedStatuses.slice();
      if (counts['_other'] > 0) labels.push('その他');

      // draw chart
      loadChartJsIfNeeded().then(() => {
        const ctx = canvas.getContext('2d');
        const chart = new Chart(ctx, {
          type: 'pie',
          data: {
            datasets: [{ data, backgroundColor: colors }],
            labels
          },
          options: { responsive: false, legend: { position: 'bottom' } }
        });
        chartInstances[groupName] = chart;
      }).catch(err => console.error('Chart.js load failed', err));
    });
  }

  function getSelectedChartGroups() {
    return Array.from(chartGroups.selectedOptions).map(o => o.value);
  }

  function renderChartsFromSelection() {
    const sel = getSelectedChartGroups();
    renderChartsForGroups(sel);
  }
  function ensureLogsPanel() {
    // 既にパネルがあればそれを返す
    const existing = document.getElementById('notificationLogsPanel');
    if (existing) return existing;

    // パネル要素を作って chartsContainer の前に差し込む（なければ body の末尾）
    const panel = document.createElement('section');
    panel.id = 'notificationLogsPanel';
    panel.style.margin = '12px 0';
    panel.style.padding = '10px';
    panel.style.background = '#fff';
    panel.style.borderRadius = '6px';
    panel.style.boxShadow = '0 1px 3px rgba(0,0,0,0.06)';

    const header = document.createElement('div');
    header.style.display = 'flex';
    header.style.justifyContent = 'space-between';
    header.style.alignItems = 'center';
    header.style.marginBottom = '8px';

    const h = document.createElement('h3');
    h.textContent = '通知ログ（イベント単位）';
    h.style.margin = '0';
    h.style.fontSize = '1.05rem';
    header.appendChild(h);

    const note = document.createElement('div');
    note.style.fontSize = '0.85rem';
    note.style.color = '#666';
    note.textContent = '※ ページ表示時に1回だけ取得します';
    header.appendChild(note);

    panel.appendChild(header);

    const body = document.createElement('div');
    body.id = 'notificationLogsBody';
    panel.appendChild(body);

    if (chartsContainer && chartsContainer.parentNode) {
      chartsContainer.parentNode.insertBefore(panel, chartsContainer);
    } else {
      document.body.appendChild(panel);
    }
    return panel;
  }

  function truncate(str, max = 200) {
    if (!str) return '';
    if (typeof str !== 'string') str = JSON.stringify(str);
    if (str.length <= max) return str;
    return str.slice(0, max) + '…';
  }

  function formatTimestampToLocal(ts) {
    try {
      const d = new Date(ts);
      if (isNaN(d.getTime())) return ts;
      return d.toLocaleString();
    } catch (e) {
      return ts;
    }
  }

  function renderLogs(entries) {
    const panel = ensureLogsPanel();
    const body = panel.querySelector('#notificationLogsBody');
    body.innerHTML = '';

    if (!Array.isArray(entries) || entries.length === 0) {
      const p = document.createElement('p');
      p.textContent = 'ログは存在しません。';
      p.style.color = '#666';
      body.appendChild(p);
      return;
    }

    // 枠で囲むコンテナを作成
    const container = document.createElement('div');
    container.style.border = '1px solid #ddd';
    container.style.borderRadius = '6px';
    container.style.overflowX = 'auto';
    container.style.overflowY = 'visible';
    container.style.marginBottom = '12px';

    // table
    const table = document.createElement('table');
    table.style.width = '100%';
    table.style.borderCollapse = 'collapse';
    table.style.fontSize = '0.92rem';

    const thead = document.createElement('thead');
    const headRow = document.createElement('tr');
    ['日時', 'タイプ', 'eventId', '送信', 'スキップ', '失敗'].forEach(h => {
      const th = document.createElement('th');
      th.textContent = h;
      th.style.textAlign = 'left';
      th.style.padding = '6px 8px';
      th.style.borderBottom = '1px solid #eee';
      th.style.fontWeight = '600';
      th.style.fontSize = '0.9rem';
      th.style.backgroundColor = '#f9f9f9';
      headRow.appendChild(th);
    });
    thead.appendChild(headRow);
    table.appendChild(thead);

    const tbody = document.createElement('tbody');

    // entries はサーバー側で降順（最新→古い）にしている想定だが、念のため最初の N 件だけ表示
    const maxShow = 200;
    const show = entries.slice(0, maxShow);

    show.forEach(e => {
      const tr = document.createElement('tr');
      tr.style.borderBottom = '1px solid #f6f6f6';

      const tdTime = document.createElement('td');
      tdTime.textContent = e.timestamp ? formatTimestampToLocal(e.timestamp) : '-';
      tdTime.style.padding = '6px 8px';
      tr.appendChild(tdTime);

      const tdType = document.createElement('td');
      tdType.textContent = e.type || '-';
      tdType.style.padding = '6px 8px';
      tr.appendChild(tdType);

      const tdEvent = document.createElement('td');
      tdEvent.textContent = e.eventId || '-';
      tdEvent.style.padding = '6px 8px';
      tr.appendChild(tdEvent);

      const tdSent = document.createElement('td');
      tdSent.textContent = (typeof e.sent !== 'undefined') ? String(e.sent) : (e.meta && e.meta.sent ? String(e.meta.sent) : '-');
      tdSent.style.padding = '6px 8px';
      tr.appendChild(tdSent);

      const tdSkipped = document.createElement('td');
      tdSkipped.textContent = (typeof e.skipped !== 'undefined') ? String(e.skipped) : (e.meta && e.meta.skipped ? String(e.meta.skipped) : '-');
      tdSkipped.style.padding = '6px 8px';
      tr.appendChild(tdSkipped);

      const tdFailed = document.createElement('td');
      tdFailed.textContent = (typeof e.failed !== 'undefined') ? String(e.failed) : (e.meta && e.meta.failed ? String(e.meta.failed) : '-');
      tdFailed.style.padding = '6px 8px';
      tr.appendChild(tdFailed);

      tbody.appendChild(tr);
    });

    table.appendChild(tbody);
    container.appendChild(table);
    body.appendChild(container);

    if (entries.length > maxShow) {
      const more = document.createElement('div');
      more.style.marginTop = '8px';
      more.style.color = '#666';
      more.textContent = `表示: ${Math.min(entries.length, maxShow)} / ${entries.length} 件（最新 ${maxShow} 件を表示）`;
      body.appendChild(more);
    }
  }

  function loadLogs() {
    // only called on initial load
    const panel = ensureLogsPanel();
    const body = panel.querySelector('#notificationLogsBody');
    body.innerHTML = 'ログを取得中...';

    // fetch latest 200 entries
    apiFetch(`${APP_PREFIX}/logs?limit=5&offset=0`)
      .then(data => {
        const entries = Array.isArray(data.entries) ? data.entries : (data || []);
        // entries may be in newest-first order from server; keep as-is
        renderLogs(entries);
      })
      .catch(err => {
        console.error('failed to load logs', err);
        body.innerHTML = '';
        const p = document.createElement('p');
        p.style.color = '#a00';
        p.textContent = 'ログの取得に失敗しました。コンソールを確認してください。';
        panel.querySelector('#notificationLogsBody').appendChild(p);
      });
  }
  /* -------------------- 一括更新 -------------------- */
  function applyBulkUpdate() {
    const uids = Array.from(selectedUids);
    const status = (bulkStatusSelect && bulkStatusSelect.value) ? bulkStatusSelect.value : '';
    if (!uids.length) { alert('ユーザーを選択してください。'); return; }
    if (!status) { alert('状態を選択してください。'); return; }

    applyBulkBtn.disabled = true;
    applyBulkBtn.textContent = '更新中...';

    apiFetch(`${APP_PREFIX}/users/status`, {
      method: 'POST',
      body: { uids, status }
    }).then(resp => {
      if (resp.updated && Array.isArray(resp.updated)) {
        resp.updated.forEach(uid => {
          const user = _users.find(x => x.uid === uid);
          if (user) user.status = status;
        });
      }
      let msg = '';
      msg += (resp.updated && resp.updated.length) ? `更新: ${resp.updated.length} 件\n` : '';
      if (resp.failed && Object.keys(resp.failed).length) {
        msg += `失敗: ${Object.keys(resp.failed).length} 件\n`;
      }
      if (resp.skipped && resp.skipped.length) {
        msg += `スキップ: ${resp.skipped.length} 件\n`;
      }
      if (!msg) msg = '完了';
      alert(msg);
      renderTable();
      renderChartsFromSelection();
      updateStats();
    }).catch(err => {
      console.error('bulk update failed', err);
      alert('一括更新に失敗しました。コンソールを確認してください。');
    }).finally(() => {
      applyBulkBtn.disabled = false;
      applyBulkBtn.textContent = '適用';
    });
  }

  /* -------------------- イベント バインド -------------------- */
  if (filterToggle && filterPanel) filterToggle.addEventListener('click', () => filterPanel.classList.toggle('hidden'));
  if (searchInput) searchInput.addEventListener('input', renderTable);
  if (filterSafety) filterSafety.addEventListener('change', renderTable);
  if (filterGroup) filterGroup.addEventListener('change', renderTable);
  if (updateChartsBtn) updateChartsBtn.addEventListener('click', renderChartsFromSelection);
  if (clearChartsBtn) clearChartsBtn.addEventListener('click', () => { chartGroups.selectedIndex = -1; clearAllCharts(); });
  if (selectAllCheckbox) selectAllCheckbox.addEventListener('change', (e) => {
    const checked = e.target.checked;
    document.querySelectorAll('input.user-select-checkbox').forEach(cb => {
      cb.checked = checked;
      const uid = cb.dataset.uid;
      if (checked) selectedUids.add(uid);
      else selectedUids.delete(uid);
    });
  });
  if (applyBulkBtn) applyBulkBtn.addEventListener('click', applyBulkUpdate);
  if (startTrainingBtn) {
    startTrainingBtn.addEventListener('click', () => {
      if (!confirm('緊急訓練を開始しますか？全ユーザーに通知が送信されます。')) return;
      fetch(`${APP_PREFIX}/training`, { method: 'POST', headers: {'requesttoken': OC.requestToken}, credentials: 'same-origin' })
        .then(r => r.json()).then(res => alert('訓練通知を送信しました')).catch(err => { console.error(err); alert('訓練通知の送信に失敗しました'); });
    });
  }

  /* -------------------- 初回ロード -------------------- */
  Promise.resolve()
    .then(() => loadSettings())
    .then(() => loadUsers())
    .then(() => loadLogs())
    .catch(err => console.error(err));

  // 自動更新（必要なら間隔調整）
  setInterval(() => { loadUsers(true); }, 5000);
});
