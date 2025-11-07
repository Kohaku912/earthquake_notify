#!/bin/bash

# setup_watcher.sh の置かれているディレクトリを取得
APP_DIR="$(cd "$(dirname "$0")" && pwd)"
WATCHER_SH="$APP_DIR/watcher.sh"
SERVICE_FILE="/etc/systemd/system/earthquake-watcher.service"

# --- 1. watcher.sh を作成 ---
cat << EOF > "$WATCHER_SH"
#!/bin/bash
# 5秒ごとに Nextcloud の watcher を実行
while true; do
    sudo -u www-data php $APP_DIR/../../occ earthquake:watch
    sleep 5
done
EOF

chmod +x "$WATCHER_SH"
echo "watcher.sh created at $WATCHER_SH and chmod +x done"

# --- 2. systemd ユニットを作成 ---
sudo bash -c "cat << EOF > $SERVICE_FILE
[Unit]
Description=Nextcloud Earthquake Watcher
After=network.target

[Service]
ExecStart=$WATCHER_SH
Restart=always
User=root

[Install]
WantedBy=multi-user.target
EOF"

echo "systemd service file created at $SERVICE_FILE"

# --- 3. systemd 再読み込み・有効化・起動 ---
sudo systemctl daemon-reexec
sudo systemctl enable --now earthquake-watcher.service

echo "systemd service enabled and started"
