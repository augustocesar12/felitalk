#!/usr/bin/env bash

set -euo pipefail

ROOT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"

cd "$ROOT_DIR"

echo "==> Limpando caches do Laravel"
php artisan optimize:clear
php artisan cache:clear
php artisan config:clear
php artisan route:clear
php artisan view:clear

echo "==> Reiniciando workers da fila"
php artisan queue:restart

echo "==> Estado final das filas"
php artisan queue:monitor redis:default --max=100 >/dev/null 2>&1 || true

echo "Concluido."
