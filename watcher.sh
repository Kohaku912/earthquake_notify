#!/bin/bash
# 5秒ごとに Nextcloud の watcher を実行
while true; do
    php /var/www/html/occ earthquake:watch
    sleep 5
done
