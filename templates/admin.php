<?php
/** @var $l \OCP\IL10N */
/** @var $_ array */
script('earthquake_notify', 'admin_settings');
style('earthquake_notify', 'admin_settings');
?>
<div id="earthquake_notify_admin" class="section">
  <h2><?php p($l->t('地震通知設定')); ?></h2>

  <form id="earthquake-settings-form" action="#" method="post" novalidate>
    <h3>受信地域（都道府県）</h3>
    <div id="regionsList"></div>
    <button id="addRegion" type="button" class="btn">地域を追加</button>

    <h3>安全状態</h3>
    <div id="statusesList"></div>
    <button id="addStatus" type="button" class="btn">状態を追加</button>

    <h3 style="margin-top:16px;">Bot 設定</h3>
    <div class="bot-settings">
      <label for="botUserInput">Bot ユーザー名（UID）</label><br>
      <input id="botUserInput" name="earthquake_notify_bot_user" autocomplete="off"
             autocorrect="off" autocapitalize="off" spellcheck="false"
             type="text" value="" style="width:60%;" placeholder="例: bot" /><br><br>

      <label for="botAppPassInput">Bot アプリパスワード（App Password）</label><br>
      <div class="password-wrapper" style="position:relative; display:inline-block; width:60%;">
        <input id="botAppPassInput" type="password" value="" style="width:100%; box-sizing:border-box; padding-right:56px;" placeholder="アプリパスワードを入力" />
        <button id="botPassToggle" type="button"
                aria-pressed="false"
                aria-label="パスワード表示切替"
                style="all: unset; cursor: pointer; position:absolute; right:6px; top:50%; transform:translateY(-50%); height:28px; padding:0 8px; line-height:1;">
          <svg class="icon-show" xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
            <path d="M1 12s4-7 11-7 11 7 11 7-4 7-11 7S1 12 1 12z"/>
            <circle cx="12" cy="12" r="3"/>
          </svg>
          <svg class="icon-hide" xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="display:none;">
            <path d="M17.94 17.94A10.94 10.94 0 0 1 12 19c-7 0-11-7-11-7"/>
            <path d="M1 1l22 22"/>
            <path d="M9.88 9.88A3 3 0 0 0 14.12 14.12"/>
          </svg>
        </button>
      </div>
      <br>
    </div>
    <h3>フィルタ方式</h3>
    <div id="listModeBlock" style="margin-bottom:12px;">
      <button id="listModeBtn" type="button" class="btn" aria-pressed="false" title="クリックでブラックリスト／ホワイトリストを切替">
        ブラックリスト
      </button>
    </div>
    <h3 id="userSectionTitle">除外ユーザー</h3>
    <p id="userSectionDesc">通知対象から除外するユーザーを選択します。検索して候補から追加してください。</p>
    <div class="selector-block">
      <input id="excludeUserSearch" type="search" placeholder="ユーザー検索（UID / 表示名）" style="width:60%;" />
      <div id="excludeUserResults" class="search-results"></div>
      <div id="excludeUsersSelected" class="selected-list" style="margin-top:8px;"></div>
    </div>

    <h3 id="groupSectionTitle" style="margin-top:16px;">除外グループ</h3>
    <p id="groupSectionDesc">通知対象から除外するグループを選択します。検索して候補から追加してください。</p>
    <div class="selector-block">
      <input id="excludeGroupSearch" type="search" placeholder="グループ検索（グループ名）" style="width:60%;" />
      <div id="excludeGroupResults" class="search-results"></div>
      <div id="excludeGroupsSelected" class="selected-list" style="margin-top:8px;"></div>
    </div>

    <div style="margin-top:12px;">
      <button id="saveSettings" class="btn" type="button">保存</button>
      <span id="saveResult" style="margin-left:12px; display:none;"></span>
    </div>
  </form>
</div>
