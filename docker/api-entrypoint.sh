#!/bin/sh
set -e
cd /var/www/html

mkdir -p logs uploads/qrcodes uploads/labels uploads/reports uploads/order_zips
chown -R www-data:www-data logs uploads 2>/dev/null || true

if [ "${RUN_MIGRATIONS:-true}" = "true" ]; then
  echo "[fems] Waiting for database ${DB_HOST}:${DB_PORT:-3306}..."
  i=0
  until php -r 'try { new PDO("mysql:host=".getenv("DB_HOST").";port=".(getenv("DB_PORT")?:3306), getenv("DB_USER"), getenv("DB_PASS")); } catch (Exception $e) { exit(1); }' 2>/dev/null; do
    i=$((i+1)); [ "$i" -gt 60 ] && echo "[fems] Database not reachable, giving up." && exit 1
    sleep 2
  done
  if [ "${SEED_DEMO:-false}" = "true" ]; then
    php database/migrate.php --seed
  else
    php database/migrate.php
  fi
fi

exec docker-php-entrypoint "$@"
