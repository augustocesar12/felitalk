#!/usr/bin/env bash
set -euo pipefail

# Install this reviewed file as root:root 0755 OUTSIDE the deploy user's tree.
# sudo permits only this executor, never an arbitrary shell/runuser/kill.
root=/www/wwwroot/atendimento.felitalk.com.br
php=/www/server/php/83/bin/php
fpm_config=/www/server/php/83/etc/php-fpm.conf
action="${1:-}"
sha="${2:-}"

if [[ "$EUID" != 0 ]]; then
  echo 'This runtime executor requires the documented restricted sudo rule.' >&2
  exit 77
fi
if [[ "$action" != preflight && "$action" != prepare && "$action" != activate ]]; then
  echo 'Usage: felitalk-release-runtime preflight|prepare SHA|activate SHA' >&2
  exit 2
fi
if [[ "$action" == preflight ]]; then
  [[ "$#" == 1 ]]
else
  [[ "$#" == 2 && "$sha" =~ ^[0-9a-f]{40}$ ]]
fi
[[ -x "$php" && -f "$fpm_config" && -d "$root/shared/storage" ]]
[[ "$(realpath -e "$root/shared/storage")" == "$root/shared/storage" ]]
id www >/dev/null
[[ -f /usr/local/libexec/felitalk/runtime-permissions.py ]]

fpm_pid() {
  local pids
  pids="$(pgrep -f '^php-fpm: master process \(/www/server/php/83/etc/php-fpm.conf\)$')"
  [[ "$pids" =~ ^[0-9]+$ ]] || { echo 'Expected exactly one PHP 8.3 FPM master.' >&2; return 1; }
  printf '%s' "$pids"
}
fpm_pid >/dev/null
if [[ "$action" == preflight ]]; then exit 0; fi

release="$root/releases/$sha"
[[ -d "$release" && ! -L "$release" && "$(realpath -e "$release")" == "$release" ]]
[[ -f "$release/artisan" && -f "$release/release.json" ]]
[[ -L "$release/storage" && "$(readlink "$release/storage")" == "$root/shared/storage" ]]
[[ -L "$release/.env" && "$(readlink "$release/.env")" == "$root/shared/.env" ]]
[[ -d "$release/bootstrap/cache" && ! -L "$release/bootstrap" && ! -L "$release/bootstrap/cache" ]]

if [[ "$action" == prepare ]]; then
  # Runtime owns persistent files. Repair through directory/file descriptors
  # so a symlink substitution cannot redirect a privileged chmod/chown.
  for subtree in app/private app/public framework logs; do
    path="$root/shared/storage/$subtree"
    [[ "$(realpath -e "$path")" == "$path" ]]
  done
  /usr/bin/python3 /usr/local/libexec/felitalk/runtime-permissions.py "$release" "$root/shared/storage" "$(id -u www)" "$(id -g www)"
  cd "$release"
  runuser -u www -- env HOME=/tmp "$php" artisan migrate --force
  runuser -u www -- env HOME=/tmp "$php" artisan optimize
else
  [[ "$(realpath -e "$root/current")" == "$release" ]]
  cd "$release"
  # Preserve shared locks, heartbeats and idempotency entries across releases.
  runuser -u www -- env HOME=/tmp "$php" artisan optimize:clear --except=cache
  runuser -u www -- env HOME=/tmp "$php" artisan optimize
  runuser -u www -- env HOME=/tmp "$php" artisan queue:restart
  /www/server/php/83/sbin/php-fpm -t --fpm-config "$fpm_config"
  kill -USR2 "$(fpm_pid)"
fi
