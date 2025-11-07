<?php
script('earthquake_notify', 'admin_dashboard'); // JSを読み込む
style('earthquake_notify', 'admin_dashboard');  // CSSを読み込む
?>

<body>
    <div id="earthquake-admin-dashboard" class="section">
        <!-- ヘッダー -->
        <div class="dashboard-header">
            <h2>地震安否確認システム</h2>
            <button id="startTraining" class="emergency-button">
                📢 緊急訓練開始
            </button>
        </div>
        <section id="notificationLogsPanel" class="earthquake-logs-panel">
            <div class="panel-header">
                <h3>通知ログ</h3>
            </div>

            <div id="notificationLogsBody" class="panel-body">
                <!-- JS がここにテーブル等を描画します。デフォルトはローディング表示 -->
                <p style="color:#666">ログを取得中...</p>
            </div>
        </section>
        <!-- 統計カード -->
        <div class="stats-grid">
            <div class="stat-card safe">
                <div class="stat-number" style="color: #2ed573;" id="safeStat">0</div>
                <div class="stat-label">安全</div>
            </div>
            <div class="stat-card danger">
                <div class="stat-number" style="color: #ff4757;" id="dangerStat">0</div>
                <div class="stat-label">危険</div>
            </div>
            <div class="stat-card unavailable">
                <div class="stat-number" style="color: #ffa502;" id="unavailableStat">0</div>
                <div class="stat-label">出勤不可</div>
            </div>
            <div class="stat-card unknown">
                <div class="stat-number" style="color: #747d8c;" id="unknownStat">0</div>
                <div class="stat-label">不明</div>
            </div>
        </div>

        <!-- ツールバー -->
        <div class="toolbar">
            <div class="toolbar-section">
                <div class="search-box">
                    <input type="text" id="searchUser" placeholder="名前で検索...">
                </div>
            </div>

            <div class="toolbar-section">
                <label class="toolbar-section">
                    <input type="checkbox" id="selectAllUsers" class="custom-checkbox"> 
                    全選択
                </label>
            </div>

            <div class="toolbar-section">
                <label>一括変更:</label>
                <select id="bulkStatusSelect" class="status-select">
                    <option value="">状態を選択</option>
                </select>
                <button id="applyBulk" class="btn primary">適用</button>
            </div>

            <div class="toolbar-section">
                <button id="filterToggle" class="btn">フィルター設定</button>
            </div>
        </div>

        <!-- フィルターパネル -->
        <div id="filterPanel" class="filter-panel hidden">
            <div class="filter-grid">
                <div class="form-group">
                    <label>状態でフィルター</label>
                    <select id="filterSafety">
                        <option value="all">すべて</option>
                        <option value="安全">安全</option>
                        <option value="危険">危険</option>
                        <option value="出勤不可">出勤不可</option>
                        <option value="不明">不明</option>
                    </select>
                </div>

                <div class="form-group">
                    <label>グループでフィルター</label>
                    <select id="filterGroup">
                        <option value="all">すべてのグループ</option>
                    </select>
                </div>

                <div class="form-group">
                    <label>チャート表示グループ（複数選択可）</label>
                    <select id="chartGroups" multiple size="4"></select>
                </div>
            </div>

            <div class="toolbar-section">
                <button id="updateCharts" class="btn primary">グラフ更新</button>
                <button id="clearCharts" class="btn">グラフクリア</button>
            </div>
        </div>

        <!-- テーブル -->
        <div class="table-container">
            <table id="userTable" class="grid">
                <thead>
                    <tr>
                        <th style="width: 50px; text-align: center;">選択</th>
                        <th>名前</th>
                        <th>グループ</th>
                        <th>安全度</th>
                    </tr>
                </thead>
                <tbody>
                    <!-- サンプルデータ -->
                    <tr>
                        <td class="checkbox-container">
                            <input type="checkbox" class="custom-checkbox user-select-checkbox" data-uid="user1">
                        </td>
                        <td>田中 太郎</td>
                        <td>開発部</td>
                        <td>
                            <select class="status-select">
                                <option value="安全" selected>安全</option>
                                <option value="危険">危険</option>
                                <option value="出勤不可">出勤不可</option>
                                <option value="不明">不明</option>
                            </select>
                        </td>
                    </tr>
                    <tr>
                        <td class="checkbox-container">
                            <input type="checkbox" class="custom-checkbox user-select-checkbox" data-uid="user2">
                        </td>
                        <td>佐藤 花子</td>
                        <td>営業部</td>
                        <td>
                            <select class="status-select">
                                <option value="安全">安全</option>
                                <option value="危険" selected>危険</option>
                                <option value="出勤不可">出勤不可</option>
                                <option value="不明">不明</option>
                            </select>
                        </td>
                    </tr>
                    <tr>
                        <td class="checkbox-container">
                            <input type="checkbox" class="custom-checkbox user-select-checkbox" data-uid="user3">
                        </td>
                        <td>山田 次郎</td>
                        <td>総務部</td>
                        <td>
                            <select class="status-select">
                                <option value="安全">安全</option>
                                <option value="危険">危険</option>
                                <option value="出勤不可" selected>出勤不可</option>
                                <option value="不明">不明</option>
                            </select>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>

        <!-- チャート表示領域 -->
        <div class="charts-section">
            <div id="chartsContainer" class="charts-container">
                <!-- サンプルチャートカード -->
                <div class="chart-card">
                    <div class="chart-header">
                        <div class="chart-title">開発部</div>
                        <div class="chart-total">合計 15名</div>
                    </div>
                    <canvas width="300" height="200" style="background: #f8f9fa; border-radius: 6px; display: block; margin: 0 auto;"></canvas>
                    <div style="margin-top: 12px; font-size: 14px; color: #666;">
                        <div>✅ 安全: 10名</div>
                        <div>⚠️ 危険: 2名</div>
                        <div>🚫 出勤不可: 1名</div>
                        <div>❓ 不明: 2名</div>
                    </div>
                </div>

                <div class="chart-card">
                    <div class="chart-header">
                        <div class="chart-title">営業部</div>
                        <div class="chart-total">合計 12名</div>
                    </div>
                    <canvas width="300" height="200" style="background: #f8f9fa; border-radius: 6px; display: block; margin: 0 auto;"></canvas>
                    <div style="margin-top: 12px; font-size: 14px; color: #666;">
                        <div>✅ 安全: 8名</div>
                        <div>⚠️ 危険: 1名</div>
                        <div>🚫 出勤不可: 2名</div>
                        <div>❓ 不明: 1名</div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</body>