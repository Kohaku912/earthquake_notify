# 地震情報管理 (earthquake_notify)

> **Nextcloud 用の地震情報配信アプリ。** P2PQuake の地震履歴を常時監視し、設定した都道府県に
> 影響する地震を検知すると、Nextcloud Talk のルームへ一斉通知します。ユーザーは通知から
> **安否状況（無事／要救助など）をワンクリックで回答**でき、管理者は回答状況をダッシュボードで
> 集計できます。

![Nextcloud](https://img.shields.io/badge/Nextcloud-%3E%3D%2031-0082C9?logo=nextcloud&logoColor=white)
[![PHP](https://img.shields.io/badge/PHP-%3E%3D%207.4-777BB4?logo=php&logoColor=white)](https://www.php.net/)
[![License](https://img.shields.io/badge/license-AGPL--3.0-blue)](https://www.gnu.org/licenses/agpl-3.0.html)
[![Routes](https://img.shields.io/badge/route%20integrity-12%2F12%20resolve-brightgreen)](#開発者向けツール)
[![Talk](https://img.shields.io/badge/integration-Nextcloud%20Talk-0082C9)](#nextcloud-talk-連携)

**English summary** — A Nextcloud app that continuously watches the P2PQuake earthquake feed,
notifies Nextcloud Talk rooms when a quake affects configured prefectures, collects per-user
safety status through one-click confirmation links, and aggregates responses on an admin
dashboard. Built as a proper Nextcloud app: DI-wired controllers, an `occ` command driven by
systemd, a settings API, i18n, and a route-integrity test tool.

---

## 主な機能

| 機能 | 内容 |
|------|------|
| **地震の常時監視** | `occ earthquake:watch` が P2PQuake の `/history` をポーリング（既定 5 秒間隔） |
| **都道府県フィルタ** | 47 都道府県すべてを ID 管理。設定した地域に影響する地震のみ通知 |
| **Talk 一斉通知** | Nextcloud Talk の全ルーム／指定ルームへチャットメッセージを配信 |
| **安否確認リンク** | 通知にワンクリック回答リンクを添付。トークン付きで改ざんを防止 |
| **安否状況の集計** | 無事・要救助などの状況をユーザー単位で記録し、ダッシュボードで可視化 |
| **通知ログ** | 送信履歴を保持し、管理画面から確認 |
| **Yahoo! 避難情報の取得** | Yahoo の避難情報ページをスクレイピングして通知に反映 |
| **訓練通知** | 任意のタイミングで訓練用の一斉通知を送信 |
| **管理設定** | 対象ユーザー・グループ、監視地域、通知先を管理画面から設定 |

---

## アーキテクチャ

```
appinfo/
  info.xml            アプリ定義（Nextcloud >= 31, AGPL）
  routes.php          12 ルート定義
lib/
  AppInfo/Application.php    DI コンテナ登録
  Command/WatchCommand.php   occ earthquake:watch（監視ループの本体）
  Controller/
    PageController.php      管理ダッシュボードの描画
    ApiController.php       API + Talk 配信 + 安否状況 + スクレイピング
    AdminController.php     設定の取得／保存、ユーザー・グループ検索
    WarningsController.php  Yahoo 警報情報の取得
  Settings/                管理画面の設定セクション
templates/                admin / user ダッシュボード、回答完了画面
js/  css/                 ダッシュボードのフロントエンド
l10n/ja.json              日本語翻訳
data/                     警報情報のキャッシュ（JSON）
tools/check_routes.php    ルート整合性チェック
watcher.sh                systemd から呼ばれる監視ループ
setup_watcher.sh          systemd ユニットの自動セットアップ
```

**規模:** PHP 14 ファイル / 約 2,750 行、ルート 12 本、コントローラ 4 つ。

---

## セットアップ

### 1. アプリの配置

```bash
cd /var/www/html/custom_apps
git clone https://github.com/Kohaku912/earthquake_notify.git
sudo -u www-data php /var/www/html/occ app:enable earthquake_notify
```

### 2. 監視デーモンの登録

`setup_watcher.sh` が systemd ユニット（`earthquake-watcher.service`）を作成し、
有効化まで行います。

```bash
sudo bash setup_watcher.sh
```

これにより 5 秒ごとに `occ earthquake:watch` が実行されます。
sudo なしの環境向けに `setup_watcher_nosudo.sh` も用意しています。

### 3. 手動実行（確認用）

```bash
sudo -u www-data php /var/www/html/occ earthquake:watch
```

### 4. 設定

管理画面 →「地震情報」から、監視対象の都道府県・通知先のユーザー／グループを設定します。
設定は `AdminController` 経由で保存されます。

---

## Nextcloud Talk 連携

Talk の OCS API を直接利用しています。

| 用途 | エンドポイント |
|------|----------------|
| ルーム一覧の取得 | `ocs/v2.php/apps/spreed/api/v4/room` |
| チャットメッセージ送信 | `ocs/v2.php/apps/spreed/api/v1/chat/{token}` |

ルーム一覧はネスト構造で返ることがあるため、レスポンスを正規化してから
トークンを取り出す処理を入れています。ルーム未参加のユーザーはスキップされ、
送信結果（送信数／スキップ数）がログに記録されます。

---

## 実装上のポイント

**都道府県名の正規化** — P2PQuake 側の表記ゆれ（「東京」/「東京都」、全角スペース混入など）に
対応するため、`normalizePref()` で空白除去と接尾辞（県・府・都・道）の除去を行ったうえで
47 都道府県の ID テーブルと照合しています。

**HTTP 取得のフォールバック** — Guzzle が利用可能ならそれを使い、失敗時は
`file_get_contents` + ストリームコンテキストにフォールバックします。独自の User-Agent を付与し、
タイムアウトも設定しています。

**HTML スクレイピング** — Yahoo の避難情報ページから `DOMDocument` + `DOMXPath` で
`.msgEvac` 要素を抽出します。`libxml_use_internal_errors(true)` で不正な HTML による
警告を抑止し、抽出した内部 HTML とテキストの両方を保持します。

**キャッシュ** — 警報情報は `data/jma_warnings_cache.json` と
`data/yahoo_warn_cache.json` にキャッシュし、外部サイトへの過剰なリクエストを避けています。

---

## 開発者向けツール

### ルート整合性チェック

Nextcloud はルートの `name` だけからコントローラとアクションを解決します
（`OC\AppFramework\Routing\RouteConfig::processRoute` が `name` を `#` で分割し、
ルート配列内の `controller` / `action` キーは**参照しません**）。
つまり `name` が実在しないメソッドを指していると、登録時ではなく**実行時に**失敗します。

`tools/check_routes.php` は `appinfo/routes.php` を解析し、Nextcloud と同じ変換規則を適用して
解決できないルートを検出します。

```bash
php tools/check_routes.php
```

```
route name                             resolves to                                    status
------------------------------------------------------------------------------------------------
page#adminDashboard                    PageController::adminDashboard                 ok
api#listUsers                          ApiController::listUsers                       ok
api#notify                             ApiController::notify                          ok
...
total routes: 12   broken: 0
```

CI に組み込む場合は終了コード（`0` = 正常、`1` = 解決できないルートあり）を利用できます。

---

## 既知の課題

- **配信系エンドポイントの権限** — `sendEarthquakeNotification` / `notify` /
  `sendTrainingNotification` は `@NoAdminRequired` + `@NoCSRFRequired` で公開されています。
  外部の監視プロセスから叩くため CSRF 無効は妥当ですが、**認証済みの一般ユーザーであれば
  誰でも一斉通知を発火できてしまいます**。管理者限定にするか、共有トークンによる認可を
  追加するのが望ましい状態です。
- **ポーリング間隔が固定** — `watcher.sh` は 5 秒固定です。`WatchCommand` 自体が
  レート制御を持たないため、外部 API への負荷はラッパースクリプト側の責務になっています。
- **スクレイピングへの依存** — Yahoo 側の DOM 構造が変わると `.msgEvac` の抽出が
  失敗します。失敗時は警告ログのみで、通知は継続します。
- **`data/` のロック** — キャッシュ JSON への同時書き込みは排他制御していません。
- **テストが未整備** — `tools/check_routes.php` 以外の自動テストはまだありません。

---

## 動作要件

| 項目 | 要件 |
|------|------|
| Nextcloud | 31 以上 |
| PHP | 7.4 以上（推奨 8.x） |
| 推奨拡張 | Guzzle（HTTP クライアント）、`mbstring`、`dom` |
| 連携アプリ | Nextcloud Talk（`spreed`） |

---

## ライセンス

AGPL-3.0 — `appinfo/info.xml` の `<licence>AGPL</licence>` に準拠します。

作者: Kohaku912
