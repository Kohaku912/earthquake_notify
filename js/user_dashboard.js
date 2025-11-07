(function() {
  'use strict';

  if (typeof OC === 'undefined' || typeof OC.generateUrl !== 'function') return;

  const api = OC.generateUrl('/apps/earthquake_notify/api/getYahooWarnings');
  const info = document.getElementById('jma-warnings-info');
  const list = document.getElementById('jma-warnings-list');
  const refreshBtn = document.getElementById('jma-refresh-btn');
  const filterCheckbox = document.getElementById('show-only-warnings');
  const searchInput = document.getElementById('search-area');

  let allWarnings = [];
  let isLoading = false;

  function el(tag, txt, cls) {
    const e = document.createElement(tag);
    if (txt !== undefined && txt !== null) e.textContent = txt;
    if (cls) e.className = cls;
    return e;
  }

  function updateInfo(message, isError = false, isLoading = false) {
    if (!info) return;
    info.className = 'jma-info-bar' + (isError ? ' error' : '') + (isLoading ? ' loading' : '');
    info.innerHTML = isLoading 
      ? '<div class="loading-spinner"></div><span>' + message + '</span>'
      : '<span>' + message + '</span>';
  }

  function formatDate(dateStr) {
    if (!dateStr) return '---';
    const d = new Date(dateStr);
    return d.toLocaleString('ja-JP', { 
      month: '2-digit', 
      day: '2-digit', 
      hour: '2-digit', 
      minute: '2-digit' 
    });
  }

  function getWarningLevel(display) {
    if (!display) return 'none';
    const text = display.toLowerCase();
    if (text.includes('特別警報')) return 'special';
    if (text.includes('警報')) return 'warning';
    if (text.includes('注意報')) return 'advisory';
    return 'none';
  }

  function renderWarnings(warnings) {
    if (!list) return;
    
    if (warnings.length === 0) {
      list.innerHTML = '<div class="no-results">表示する警報・注意報がありません</div>';
      return;
    }

    const table = document.createElement('table');
    table.className = 'jma-warn-table';
    
    const thead = document.createElement('thead');
    thead.innerHTML = `
      <tr>
        <th class="col-status"></th>
        <th class="col-region">地域</th>
        <th class="col-area">エリア</th>
        <th class="col-display">警報・注意報</th>
      </tr>
    `;
    table.appendChild(thead);
    
    const tbody = document.createElement('tbody');

    warnings.forEach(item => {
      const level = getWarningLevel(item.display);
      const tr = document.createElement('tr');
      tr.className = 'warning-row level-' + level;
      
      const tdStatus = el('td');
      tdStatus.className = 'col-status';
      if (item.has_warning) {
        const badge = el('span', '', 'status-badge');
        tdStatus.appendChild(badge);
      }

      const tdRegion = el('td', item.region || '---', 'col-region');
      const tdArea = el('td', item.area || '---', 'col-area');
      const tdDisplay = el('td', item.display || '発表なし', 'col-display');

      tr.appendChild(tdStatus);
      tr.appendChild(tdRegion);
      tr.appendChild(tdArea);
      tr.appendChild(tdDisplay);
      tbody.appendChild(tr);
    });

    table.appendChild(tbody);
    list.innerHTML = '';
    list.appendChild(table);
  }

  function filterWarnings() {
    const showOnlyWarnings = filterCheckbox ? filterCheckbox.checked : false;
    const searchText = searchInput ? searchInput.value.toLowerCase() : '';

    let filtered = allWarnings;

    if (showOnlyWarnings) {
      filtered = filtered.filter(w => w.has_warning);
    }

    if (searchText) {
      filtered = filtered.filter(w => {
        const region = (w.region || '').toLowerCase();
        const area = (w.area || '').toLowerCase();
        return region.includes(searchText) || area.includes(searchText);
      });
    }

    renderWarnings(filtered);
  }

  function fetchWarnings() {
    if (isLoading) return;
    isLoading = true;

    if (refreshBtn) refreshBtn.classList.add('spinning');
    updateInfo('更新中...', false, true);

    fetch(api, { credentials: 'same-origin' })
      .then(r => {
        if (!r.ok) throw new Error('HTTP ' + r.status);
        return r.json();
      })
      .then(d => {
        isLoading = false;
        if (refreshBtn) refreshBtn.classList.remove('spinning');

        if (!d || d.error) {
          updateInfo('エラー: ' + (d && d.error ? d.error : '取得結果が空です'), true);
          allWarnings = [];
          renderWarnings([]);
          return;
        }

        const fetchedTime = formatDate(d.fetched_at);
        const warningCount = (d.warnings || []).filter(w => w.has_warning).length;
        updateInfo(
          '最終更新: ' + fetchedTime + 
          ' | ' + warningCount + '件の警報・注意報'
        );

        allWarnings = d.warnings || [];
        filterWarnings();
      })
      .catch(e => {
        isLoading = false;
        if (refreshBtn) refreshBtn.classList.remove('spinning');
        console.error(e);
        updateInfo('通信エラーが発生しました', true);
        allWarnings = [];
        renderWarnings([]);
      });
  }

  // イベントリスナー
  if (refreshBtn) {
    refreshBtn.addEventListener('click', fetchWarnings);
  }

  if (filterCheckbox) {
    filterCheckbox.addEventListener('change', filterWarnings);
  }

  if (searchInput) {
    searchInput.addEventListener('input', filterWarnings);
  }

  // 初回読み込み
  fetchWarnings();

  // 5分ごとに自動更新
  setInterval(fetchWarnings, 5 * 60 * 1000);

})();