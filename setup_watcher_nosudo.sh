#!/bin/bash

APP_DIR="$(cd "$(dirname "$0")" && pwd)"
WATCHER_SH="$APP_DIR/watcher.sh"

# watcher.sh を作成
cat << 'EOF' > "$WATCHER_SH"
#!/bin/bash
# 5秒ごとに Nextcloud の watcher を実行
while true; do
    php /var/www/html/occ earthquake:watch
    sleep 5
done
EOF

chmod +x "$WATCHER_SH"
echo "watcher.sh created at $WATCHER_SH and chmod +x done"

# Docker用メッセージ
echo "Docker起動時に watcher.sh を自動実行するには、DockerfileのCMDまたはENTRYPOINTで"
echo "$WATCHER_SH を起動するように設定してください。例:"
echo 'CMD ["/bin/bash", "-c", "/var/www/html/custom_apps/earthquake_notify/watcher.sh & php-fpm"]'
