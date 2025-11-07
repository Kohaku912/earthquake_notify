document.addEventListener('DOMContentLoaded', () => {
  const APP_PREFIX = '/apps/earthquake_notify';
  const container = document.getElementById('earthquake_notify_admin');

  // elements
  const regionsList = document.getElementById('regionsList');
  const statusesList = document.getElementById('statusesList');
  const saveResult = document.getElementById('saveResult');
  const botUserInput = document.getElementById('botUserInput');
  const botPassToggle = document.getElementById('botPassToggle');
  const botAppPassInput = document.getElementById('botAppPassInput');

  const excludeUserSearch = document.getElementById('excludeUserSearch');
  const excludeUserResults = document.getElementById('excludeUserResults');
  const excludeUsersSelected = document.getElementById('excludeUsersSelected');

  const excludeGroupSearch = document.getElementById('excludeGroupSearch');
  const excludeGroupResults = document.getElementById('excludeGroupResults');
  const excludeGroupsSelected = document.getElementById('excludeGroupsSelected');

  // cached lists from GET /api/users
  let allUsers = [];   // [{uid, displayName, groups, status}, ...]
  let allGroups = [];  // ['group1','group2',...]

  // prefectures (same as before)
  const PREFS = [
    "北海道","青森県","岩手県","宮城県","秋田県","山形県","福島県",
    "茨城県","栃木県","群馬県","埼玉県","千葉県","東京都","神奈川県",
    "新潟県","富山県","石川県","福井県","山梨県","長野県",
    "岐阜県","静岡県","愛知県","三重県",
    "滋賀県","京都府","大阪府","兵庫県","奈良県","和歌山県",
    "鳥取県","島根県","岡山県","広島県","山口県",
    "徳島県","香川県","愛媛県","高知県",
    "福岡県","佐賀県","長崎県","熊本県","大分県","宮崎県","鹿児島県","沖縄県"
  ];

  
  const userSectionTitle = document.getElementById('userSectionTitle');
  const userSectionDesc  = document.getElementById('userSectionDesc');
  const groupSectionTitle = document.getElementById('groupSectionTitle');
  const groupSectionDesc  = document.getElementById('groupSectionDesc');
  const listModeBtn = document.getElementById('listModeBtn');

  let listMode = 'blacklist'; // default
  
  function updateModeUI() {
    if (!userSectionTitle || !groupSectionTitle) return;
    if (listMode === 'blacklist') {
      userSectionTitle.textContent = '除外ユーザー';
      userSectionDesc.textContent  = '通知対象から除外するユーザーを選択します。検索して候補から追加してください。';
      groupSectionTitle.textContent = '除外グループ';
      groupSectionDesc.textContent  = '通知対象から除外するグループを選択します。検索して候補から追加してください。';
      // placeholder changes (任意)
      excludeUserSearch.placeholder = 'ユーザー検索（UID / 表示名）';
      excludeGroupSearch.placeholder = 'グループ検索（グループ名）';
    } else {
      userSectionTitle.textContent = '許可ユーザー';
      userSectionDesc.textContent  = '通知を許可するユーザーを選択します。検索して候補から追加してください。';
      groupSectionTitle.textContent = '許可グループ';
      groupSectionDesc.textContent  = '通知を許可するグループを選択します。検索して候補から追加してください。';
      excludeUserSearch.placeholder = '許可するユーザーを検索（UID / 表示名）';
      excludeGroupSearch.placeholder = '許可するグループを検索（グループ名）';
    }
  }

  function setListMode(mode) {
    listMode = (mode === 'whitelist') ? 'whitelist' : 'blacklist';
    // ボタンラベルと aria を更新
    if (listModeBtn) {
      listModeBtn.textContent = (listMode === 'blacklist') ? 'ブラックリスト' : 'ホワイトリスト';
      listModeBtn.setAttribute('aria-pressed', listMode === 'whitelist' ? 'true' : 'false');
    }
    // UI（見出し・説明・placeholder）を更新する既存関数を呼ぶ
    updateModeUI();
  }

  // クリックで切替
  if (listModeBtn) {
    listModeBtn.addEventListener('click', () => {
      setListMode(listMode === 'blacklist' ? 'whitelist' : 'blacklist');
    });
    // キーボード対応（Enter / Space）
    listModeBtn.addEventListener('keydown', (ev) => {
      if (ev.key === 'Enter' || ev.key === ' ' || ev.key === 'Spacebar') {
        ev.preventDefault();
        setListMode(listMode === 'blacklist' ? 'whitelist' : 'blacklist');
      }
    });
  }

  function makeRow(value, type) {
    const div = document.createElement('div');
    div.className = (type === 'region') ? 'region-row' : 'status-row';

    let input;
    if (type === 'region') {
      input = document.createElement('select');
      input.className = 'region-input';
      PREFS.forEach(pref => {
        const opt = document.createElement('option');
        opt.value = pref;
        opt.textContent = pref;
        if (value === pref) opt.selected = true;
        input.appendChild(opt);
      });
    } else {
      input = document.createElement('input');
      input.type = 'text';
      input.value = value || '';
      input.className = 'status-input';
      input.style.width = '60%';
    }

    const btn = document.createElement('button');
    btn.type = 'button';
    btn.className = 'btn ' + ((type === 'region') ? 'remove-region' : 'remove-status');
    btn.textContent = '削除';
    btn.addEventListener('click', () => div.remove());

    div.appendChild(input);
    div.appendChild(btn);
    return div;
  }

  function renderLists(regions = [], statuses = []) {
    if (regionsList) {
      regionsList.innerHTML = '';
      if (Array.isArray(regions) && regions.length > 0) {
        regions.forEach(r => regionsList.appendChild(makeRow(r, 'region')));
      } else {
        regionsList.appendChild(makeRow('', 'region'));
      }
    }

    if (statusesList) {
      statusesList.innerHTML = '';
      if (Array.isArray(statuses) && statuses.length > 0) {
        statuses.forEach(s => statusesList.appendChild(makeRow(s, 'status')));
      } else {
        statusesList.appendChild(makeRow('', 'status'));
      }
    }
  }

  // --------------------------
  // Exclude selections helpers
  // --------------------------
  const selectedExcludeUsers = new Map(); // uid -> {uid, displayName}
  const selectedExcludeGroups = new Map(); // gid -> {gid}

  function renderSelectedUsers() {
    excludeUsersSelected.innerHTML = '';
    selectedExcludeUsers.forEach(u => {
      const chip = document.createElement('span');
      chip.className = 'chip';
      chip.textContent = u.displayName ? `${u.displayName} (${u.uid})` : u.uid;
      const btn = document.createElement('button');
      btn.type = 'button';
      btn.className = 'chip-remove';
      btn.textContent = '×';
      btn.addEventListener('click', () => {
        selectedExcludeUsers.delete(u.uid);
        renderSelectedUsers();
      });
      chip.appendChild(btn);
      excludeUsersSelected.appendChild(chip);
    });
  }

  function renderSelectedGroups() {
    excludeGroupsSelected.innerHTML = '';
    selectedExcludeGroups.forEach(g => {
      const chip = document.createElement('span');
      chip.className = 'chip';
      chip.textContent = g.gid;
      const btn = document.createElement('button');
      btn.type = 'button';
      btn.className = 'chip-remove';
      btn.textContent = '×';
      btn.addEventListener('click', () => {
        selectedExcludeGroups.delete(g.gid);
        renderSelectedGroups();
      });
      chip.appendChild(btn);
      excludeGroupsSelected.appendChild(chip);
    });
  }

  // --------------------------
  // Search (debounced) helpers - client-side using cached allUsers/allGroups
  // --------------------------
  function debounce(fn, wait = 250) {
    let t;
    return (...args) => {
      clearTimeout(t);
      t = setTimeout(() => fn(...args), wait);
    };
  }

  function matchesUser(u, q) {
    const ql = q.toLowerCase();
    return (u.uid && u.uid.toLowerCase().indexOf(ql) !== -1) ||
           (u.displayName && u.displayName.toLowerCase().indexOf(ql) !== -1);
  }

  function searchUsersClient(q) {
    if (!q || q.trim() === '') {
      excludeUserResults.innerHTML = '';
      return;
    }
    const qtrim = q.trim().toLowerCase();
    const results = [];
    for (let i = 0; i < allUsers.length && results.length < 50; i++) {
      const u = allUsers[i];
      if (matchesUser(u, qtrim)) results.push(u);
    }
    // render
    excludeUserResults.innerHTML = '';
    const list = document.createElement('div');
    list.className = 'search-list';
    results.forEach(u => {
      const row = document.createElement('div');
      row.className = 'search-item';
      row.textContent = u.displayName ? `${u.displayName} (${u.uid})` : u.uid;
      row.addEventListener('click', () => {
        if (!selectedExcludeUsers.has(u.uid)) {
          selectedExcludeUsers.set(u.uid, { uid: u.uid, displayName: u.displayName || '' });
          renderSelectedUsers();
        }
        excludeUserResults.innerHTML = '';
        excludeUserSearch.value = '';
      });
      list.appendChild(row);
    });
    excludeUserResults.appendChild(list);
  }

  function searchGroupsClient(q) {
    if (!q || q.trim() === '') {
      excludeGroupResults.innerHTML = '';
      return;
    }
    const ql = q.trim().toLowerCase();
    const results = allGroups.filter(g => g.toLowerCase().indexOf(ql) !== -1).slice(0, 50);
    excludeGroupResults.innerHTML = '';
    const list = document.createElement('div');
    list.className = 'search-list';
    results.forEach(g => {
      const row = document.createElement('div');
      row.className = 'search-item';
      row.textContent = g;
      row.addEventListener('click', () => {
        if (!selectedExcludeGroups.has(g)) {
          selectedExcludeGroups.set(g, { gid: g });
          renderSelectedGroups();
        }
        excludeGroupResults.innerHTML = '';
        excludeGroupSearch.value = '';
      });
      list.appendChild(row);
    });
    excludeGroupResults.appendChild(list);
  }

  const debouncedUserSearch = debounce(searchUsersClient, 200);
  const debouncedGroupSearch = debounce(searchGroupsClient, 200);

  excludeUserSearch.addEventListener('input', (e) => debouncedUserSearch(e.target.value));
  excludeGroupSearch.addEventListener('input', (e) => debouncedGroupSearch(e.target.value));

  // --------------------------
  // fetch users/groups from existing API (unchanged) and get admin settings
  // --------------------------
  async function fetchUsersAndSettings() {
    try {
      // 1) fetch users+groups from app API
      const respUsers = await fetch(`${APP_PREFIX}/api/users`, {
        method: 'GET',
        credentials: 'same-origin',
        headers: { 'Accept': 'application/json' }
      });
      if (!respUsers.ok) throw new Error('users API failed');
      const jUsers = await respUsers.json();
      allUsers = Array.isArray(jUsers.users) ? jUsers.users : [];
      allGroups = Array.isArray(jUsers.groups) ? jUsers.groups : [];

      // 2) fetch admin settings for regions/statuses/excludes/bot_user
      const respSettings = await fetch(`${APP_PREFIX}/admin/get`, {
        method: 'GET',
        credentials: 'same-origin',
        headers: { 'Accept': 'application/json' }
      });
      if (!respSettings.ok) throw new Error('settings API failed');
      const j = await respSettings.json();

      const regions = Array.isArray(j.regions) ? j.regions : [];
      const statuses = Array.isArray(j.statuses) ? j.statuses : [];
      const botUser = typeof j.bot_user === 'string' ? j.bot_user : '';
      const botPass = typeof j.bot_app_password === 'string' ? j.bot_app_password : '';
      const excludeUsers = Array.isArray(j.exclude_users) ? j.exclude_users : [];
      const excludeGroups = Array.isArray(j.exclude_groups) ? j.exclude_groups : [];
      
      if (typeof j.list_mode === 'string' && (j.list_mode === 'whitelist' || j.list_mode === 'blacklist')) {
        setListMode(j.list_mode);
      } else {
        setListMode('blacklist');
      }
      updateModeUI();

      renderLists(regions, statuses);
      if (botUserInput && botUser) {
        botUserInput.value = botUser;
        botAppPassInput.value = botPass;
      }

      // initialize selected excludes, enrich display names from allUsers cache
      excludeUsers.forEach(uid => {
        const found = allUsers.find(u => u.uid === uid);
        selectedExcludeUsers.set(uid, { uid: uid, displayName: found ? (found.displayName || '') : '' });
      });
      excludeGroups.forEach(gid => selectedExcludeGroups.set(gid, { gid: gid }));

      renderSelectedUsers();
      renderSelectedGroups();
      return;
    } catch (e) {
      console.error('fetchUsersAndSettings failed', e);
      renderLists([], []);
    }
  }

  // --------------------------
  // collect helper & save
  // --------------------------
  function collectList(selector) {
    const root = container || document;
    return Array.from(root.querySelectorAll(selector))
      .map(i => i.value.trim())
      .filter(v => v !== '')
      .filter((v, idx, arr) => arr.indexOf(v) === idx);
  }

  const saveBtn = document.getElementById('saveSettings');
  if (saveBtn) {
    saveBtn.addEventListener('click', async () => {
      const newRegions = collectList('.region-input');
      const newStatuses = collectList('.status-input');

      const botUser = (botUserInput && botUserInput.value) ? botUserInput.value.trim() : '';
      const botAppPass = (botAppPassInput && botAppPassInput.value) ? botAppPassInput.value : null;

      if (newStatuses.length === 0) {
        if (!confirm('状態が未設定です。このまま保存しますか？')) {
          return;
        }
      }

      const payload = {
        regions: newRegions,
        statuses: newStatuses,
        bot_user: botUser,
        exclude_users: Array.from(selectedExcludeUsers.keys()),
        exclude_groups: Array.from(selectedExcludeGroups.keys()),
        list_mode: listMode   // 追加
      };
      if (botAppPass !== null && botAppPass !== '') {
        payload.bot_app_password = botAppPass;
      }

      try {
        const resp = await fetch(APP_PREFIX + '/admin/save', {
          method: 'POST',
          credentials: 'same-origin',
          headers: {
            'Content-Type': 'application/json',
            'requesttoken': (typeof OC !== 'undefined' && OC.requestToken) ? OC.requestToken : ''
          },
          body: JSON.stringify(payload)
        });
        if (!resp.ok) throw resp;
        const j = await resp.json();

        saveResult.style.display = 'inline';
        saveResult.textContent = '保存しました';

        setTimeout(() => saveResult.style.display = 'none', 2000);
      } catch (err) {
        console.error(err);
        alert('保存に失敗しました（ログ / CSRFトークンを確認してください）');
      }
    });
  }

  // additional helpers: protect bot user input from unwanted autofill / overwrite
  botUserInput.setAttribute('autocomplete', 'off');

  // wire add buttons
  const addRegionBtn = document.getElementById('addRegion');
  const addStatusBtn = document.getElementById('addStatus');
  if (addRegionBtn) addRegionBtn.addEventListener('click', () => regionsList.appendChild(makeRow('', 'region')));
  if (addStatusBtn) addStatusBtn.addEventListener('click', () => statusesList.appendChild(makeRow('', 'status')));

  // password toggle
  if (botPassToggle && botAppPassInput) {
    botPassToggle.addEventListener('click', () => {
      const isHidden = botAppPassInput.type === 'password';
      const iconShow = botPassToggle.querySelector('.icon-show');
      const iconHide = botPassToggle.querySelector('.icon-hide');

      if (isHidden) {
        botAppPassInput.type = 'text';
        botPassToggle.setAttribute('aria-pressed', 'true');
        if (iconShow) iconShow.style.display = 'none';
        if (iconHide) iconHide.style.display = '';
      } else {
        botAppPassInput.type = 'password';
        botPassToggle.setAttribute('aria-pressed', 'false');
        if (iconShow) iconShow.style.display = '';
        if (iconHide) iconHide.style.display = 'none';
      }
      botAppPassInput.focus();
    });
  }

  // initial fetch
  fetchUsersAndSettings();
});
