#!/usr/bin/env bash
set -euo pipefail

# One-time root-only transition from the mutable tree to current/releases/shared.
root=/www/wwwroot/atendimento.felitalk.com.br
sha="${1:-}"
nginx_config=/www/server/panel/vhost/nginx/atendimento.felitalk.com.br.conf
nginx=/www/server/nginx/sbin/nginx
supervisor=/www/server/panel/pyenv/bin/supervisorctl
supervisor_config=/etc/supervisor/supervisord.conf
profile_dir=/www/server/panel/plugin/supervisor/profile
php=/www/server/php/83/bin/php
profiles=(felialk_automation.ini felitalk-reverb.ini felitalk-worker.ini felitalk_default.ini felitalk_payments.ini felitalk_realtime.ini felitalk_transcriptions.ini)

if [[ "$EUID" -ne 0 || ! "$sha" =~ ^[0-9a-f]{40}$ ]]; then
  echo 'Run as root with one 40-character commit SHA.' >&2
  exit 2
fi
release="$root/releases/$sha"
test -d "$release"
test -f "$release/vendor/autoload.php"
test -f "$release/public/build/manifest.json"
test -f "$root/shared/.env"
test -d "$root/shared/storage"
if [[ -L "$root/current" ]]; then
  test "$(readlink "$root/current")" = "releases/$sha"
else
  test ! -e "$root/current"
fi
grep -Fq "root $root/public;" "$nginx_config"
for profile in "${profiles[@]}"; do test -f "$profile_dir/$profile"; done
test "$(crontab -u www -l | grep -c "atendimento.felitalk.com.br.*schedule:run")" -eq 1
runuser -u www -- sh -c "cd '$release' && '$php' artisan health:ready --json >/dev/null"
"$nginx" -t

backup="/home/deploy_felitalk/felitalk-cutover-${sha}"
install -d -m 0700 "$backup/profiles"
cp -p "$nginx_config" "$backup/nginx.conf"
crontab -u www -l > "$backup/www.cron"
for profile in "${profiles[@]}"; do cp -p "$profile_dir/$profile" "$backup/profiles/$profile"; done
printf '%s\n' "$sha" > "$backup/release-sha.txt"

restore_old_site() {
  status=$?
  trap - ERR
  set +e
  echo 'Cutover gate failed. Restoring the previous Nginx root, cron and Supervisor profiles.' >&2
  cp -p "$backup/nginx.conf" "$nginx_config"
  crontab -u www "$backup/www.cron"
  for profile in "${profiles[@]}"; do cp -p "$backup/profiles/$profile" "$profile_dir/$profile"; done
  "$nginx" -t && "$nginx" -s reload
  "$supervisor" -c "$supervisor_config" reread
  "$supervisor" -c "$supervisor_config" update
  runuser -u www -- sh -c "cd '$root' && '$php' artisan queue:restart"
  echo 'Migrations were not rolled back. The current symlink remains for inspection.' >&2
  exit "$status"
}
trap restore_old_site ERR

# Merge changes since the initial copy. Old code continues to serve until reload.
rsync -a "$root/storage/" "$root/shared/storage/"
chgrp www "$root/shared/storage/app/public"
chmod 2775 "$root/shared/storage/app/public"
if [[ ! -L "$root/current" ]]; then ln -s "releases/$sha" "$root/current"; fi
sed -i "s@root $root/public;@root $root/current/public;@" "$nginx_config"
for profile in "${profiles[@]}"; do
  sed -i \
    -e "s@$root/artisan@$root/current/artisan@g" \
    -e "s@^directory=$root\$@directory=$root/current@" \
    -e "s@$root/storage/logs@$root/shared/storage/logs@g" \
    "$profile_dir/$profile"
done
crontab -u www -l > "$backup/www.new.cron"
sed -i \
  -e "s@cd $root &&@cd $root/current \&\&@" \
  -e "s@$root/storage/logs@$root/shared/storage/logs@g" \
  "$backup/www.new.cron"
crontab -u www "$backup/www.new.cron"
"$nginx" -t
"$supervisor" -c "$supervisor_config" reread
"$supervisor" -c "$supervisor_config" update
"$nginx" -s reload
runuser -u www -- sh -c "cd '$root/current' && '$php' artisan queue:restart"

# Preserve files written by the old workers during the first copy, without
# overwriting files that the new workers may already have written.
rsync -a --ignore-existing "$root/storage/" "$root/shared/storage/"

ready=0
for attempt in 1 2 3 4 5 6; do
  if curl -fsS --max-time 20 https://atendimento.felitalk.com.br/health/ready > "$backup/ready.json"; then
    ready=1
    break
  fi
  sleep 10
done
test "$ready" -eq 1
matched=0
for attempt in 1 2 3 4 5 6; do
  curl -fsS --max-time 20 https://atendimento.felitalk.com.br/health/release > "$backup/release.json"
  if "$php" -r '$j=json_decode(file_get_contents($argv[1]),true); exit(($j["commit_sha"]??null)===$argv[2]?0:1);' "$backup/release.json" "$sha"; then
    matched=1
    break
  fi
  sleep 5
done
test "$matched" -eq 1
runuser -u www -- sh -c "cd '$root/current' && '$php' artisan health:ready --json >/dev/null"
test "$(crontab -u www -l | grep -c "atendimento.felitalk.com.br.*schedule:run")" -eq 1
supervisor_ready=0
for attempt in 1 2 3 4 5 6 7 8 9 10 11 12; do
  "$supervisor" -c "$supervisor_config" status | grep -E 'felitalk|felialk' > "$backup/supervisor-status.txt"
  if ! grep -qv RUNNING "$backup/supervisor-status.txt"; then
    supervisor_ready=1
    break
  fi
  sleep 5
done
if [[ "$supervisor_ready" != 1 ]]; then
  echo 'A FeliTalk Supervisor process did not become RUNNING:' >&2
  awk '$2 != "RUNNING" { print $1, $2 }' "$backup/supervisor-status.txt" >&2
  false
fi
chgrp deploy_felitalk "$root"
chmod 775 "$root"
trap - ERR
echo "Initial cutover healthy at commit ${sha}."
