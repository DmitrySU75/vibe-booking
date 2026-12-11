#!/bin/sh
# Точка входа PHP-приложения за платформой VibeCode.
set -e

PORT="${PORT:-3000}"
export PHP_CLI_SERVER_WORKERS=8

# Прогрев схемы: если база доступна — применим миграции до первого запроса.
php bin/migrate.php >/dev/null 2>&1 || true

exec php -d display_errors=0 -d log_errors=1 -d error_log=/dev/stderr \
    -S "0.0.0.0:${PORT}" -t public public/index.php
