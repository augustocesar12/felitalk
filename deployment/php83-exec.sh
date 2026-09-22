#!/usr/bin/env bash
set -euo pipefail

# Use the same interpreter for scheduler, workers, Composer and manual Artisan.
# Override only after validating the path on the target host.
php_bin="${FELITALK_PHP_BIN:-/www/server/php/83/bin/php}"
if [[ ! -x "${php_bin}" ]]; then
  echo "Configured PHP binary is not executable." >&2
  exit 78
fi

version="$("${php_bin}" -r 'echo PHP_VERSION_ID;')"
if [[ ! "${version}" =~ ^[0-9]+$ ]] || (( version < 80300 )); then
  echo "FeliTalk requires PHP >= 8.3 for CLI, scheduler and workers." >&2
  exit 78
fi

exec "${php_bin}" "$@"
