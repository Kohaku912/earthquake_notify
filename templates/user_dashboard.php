<?php
script('earthquake_notify', 'user_dashboard');
style('earthquake_notify', 'user_dashboard');
?>

<div id="jma-warnings-app" class="section">
  <div class="jma-warnings-header">
    <h2>
      <span class="jma-icon">⚠️</span>
      気象警報・注意報（全国）
    </h2>
    <button id="jma-refresh-btn" class="jma-refresh-btn" title="更新">
      <span class="refresh-icon">↻</span>
    </button>
  </div>
  
  <div id="jma-warnings-info" class="jma-info-bar">
    <div class="loading-spinner"></div>
    <span>読み込み中...</span>
  </div>
  
  <div class="jma-filters">
    <label class="filter-toggle">
      <input type="checkbox" id="show-only-warnings" />
      <span>警報・注意報のみ表示</span>
    </label>
    <input type="text" id="search-area" class="search-input" placeholder="地域・エリアで検索..." />
  </div>
  
  <div id="jma-warnings-list" class="jma-warnings-container"></div>
</div>