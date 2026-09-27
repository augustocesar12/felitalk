#!/usr/bin/env bash
set -euo pipefail

root=/www/wwwroot/atendimento.felitalk.com.br
php=/www/server/php/83/bin/php
sha="${1:-}"
artifact="${2:-}"
mode="${3:-deploy}"
runtime=/usr/local/sbin/felitalk-release-runtime

if [[ ! "$sha" =~ ^[0-9a-f]{40}$ ]] || [[ ! -f "$artifact" ]] || [[ "$mode" != deploy && "$mode" != prepare-only ]]; then
  echo 'Usage: deploy-release.sh COMMIT_SHA ARTIFACT_TAR_GZ [deploy|prepare-only]' >&2
  exit 2
fi
if [[ ! -d "$root/releases" || ! -d "$root/shared/storage" || ! -f "$root/shared/.env" ]]; then
  echo 'Release layout is not bootstrapped.' >&2
  exit 2
fi
if [[ "$mode" == deploy && ! -L "$root/current" ]]; then
  echo 'Initial cutover requires the documented bootstrap procedure.' >&2
  exit 2
fi

if ! sudo -n "$runtime" preflight; then
  echo 'Runtime executor not ready. Follow docs/operations/attachments-hotfix-consolidation.md; current was not changed.' >&2
  exit 77
fi

exec 9>"$root/shared/deploy.lock"
flock -n 9 || { echo 'Another deployment holds the lock.' >&2; exit 75; }

log="$root/shared/deploy-logs/deploy-${sha}.log"
mkdir -p "$(dirname "$log")"
exec > >(tee -a "$log") 2>&1
echo "Deploy started for ${sha} at $(date -u +%FT%TZ)"

release="$root/releases/$sha"
if [[ -e "$release" ]]; then
  if [[ "$mode" == deploy && "$(readlink "$root/current")" == "releases/$sha" ]]; then
    curl -fsS --max-time 20 https://atendimento.felitalk.com.br/health/ready > "$root/shared/last-ready.json"
    curl -fsS --max-time 20 https://atendimento.felitalk.com.br/health/release > "$root/shared/last-release.json"
    "$php" -r '$j=json_decode(file_get_contents($argv[1]),true); exit(($j["commit_sha"]??null)===$argv[2]?0:1);' "$root/shared/last-release.json" "$sha"
    echo "Release ${sha} is already active and healthy."
    exit 0
  fi
  test -f "$release/release.json"
  test -f "$release/vendor/autoload.php"
  test -f "$release/public/build/manifest.json"
  test -L "$release/.env"
  test -L "$release/storage"
  "$php" -r '$j=json_decode(file_get_contents($argv[1]),true); exit(($j["commit_sha"]??null)===$argv[2]?0:1);' "$release/release.json" "$sha"
  test "$(readlink "$release/.env")" = "$root/shared/.env"
  test "$(readlink "$release/storage")" = "$root/shared/storage"
  echo "Resuming prepared release ${sha}."
else
stage="$(mktemp -d "$root/releases/.${sha}.XXXXXX")"
cleanup() { if [[ -n "${stage:-}" && -d "$stage" ]]; then rm -rf -- "$stage"; fi; }
trap cleanup EXIT

if tar -tzf "$artifact" | grep -Eq '(^/|(^|/)\.\.(/|$))'; then
  echo 'Artifact contains an unsafe path.' >&2
  exit 2
fi
if tar -tzf "$artifact" | grep -Eq '^\./(storage/|\.env$|felitalk-.*\.tar\.gz$)'; then
  echo 'Artifact contains private or obsolete archive paths.' >&2
  exit 2
fi
tar -xzf "$artifact" -C "$stage"
test -f "$stage/artisan"
test -f "$stage/composer.lock"
test -f "$stage/public/build/manifest.json"
test ! -e "$stage/.env"
test ! -e "$stage/storage"

ln -s "$root/shared/.env" "$stage/.env"
ln -s "$root/shared/storage" "$stage/storage"
mkdir -p "$root/shared/storage/app/public"
ln -s ../storage/app/public "$stage/public/storage"
printf '%s\n' "$sha" > "$stage/public/deploy-revision.txt"
printf '{"commit_sha":"%s","built_at":"%s"}\n' "$sha" "$(date -u +%FT%TZ)" > "$stage/release.json"

cd "$stage"
"$php" /usr/bin/composer install --no-dev --no-interaction --prefer-dist --optimize-autoloader
mv -- "$stage" "$release"
stage=''
cd "$release"
fi

# Runs migrations/cache writes as www and repairs only this application's
# runtime directories. Privileged operations use the root-owned fixed executor.
sudo -n "$runtime" prepare "$sha"

if [[ "$mode" == prepare-only ]]; then
  echo "Release prepared at $release; current and Nginx were not changed."
  exit 0
fi

previous=''
if [[ -L "$root/current" ]]; then previous="$(readlink "$root/current")"; fi
ln -s "releases/$sha" "$root/.current-next-$sha"
mv -Tf "$root/.current-next-$sha" "$root/current"
echo "Current symlink after swap: $(readlink "$root/current")"

rollback() {
  echo 'Post-swap gate failed; reverting the code symlink.' >&2
  if [[ -n "$previous" ]]; then
    ln -s "$previous" "$root/.current-rollback-$sha"
    mv -Tf "$root/.current-rollback-$sha" "$root/current"
    cd "$root/current"
    sudo -n "$runtime" activate "${previous##*/}" || true
  fi
  echo 'Database migrations were not rolled back.' >&2
}

cd "$root/current"
if ! sudo -n "$runtime" activate "$sha"; then rollback; exit 1; fi
ready=0
for attempt in 1 2 3 4 5 6; do
  if curl -fsS --max-time 20 https://atendimento.felitalk.com.br/health/ready > "$root/shared/last-ready.json"; then
    ready=1
    break
  fi
  sleep 10
done
if [[ "$ready" != 1 ]]; then rollback; exit 1; fi
matched=0
for attempt in 1 2 3 4 5 6; do
  if curl -fsS --max-time 20 https://atendimento.felitalk.com.br/health/release > "$root/shared/last-release.json" \
    && "$php" -r '$j=json_decode(file_get_contents($argv[1]),true); exit(($j["commit_sha"]??null)===$argv[2]?0:1);' "$root/shared/last-release.json" "$sha"; then
    matched=1
    break
  fi
  echo "Release SHA gate attempt ${attempt} did not match; static marker: $(curl -fsS --max-time 10 https://atendimento.felitalk.com.br/deploy-revision.txt || echo unavailable)"
  sleep 5
done
if [[ "$matched" != 1 ]]; then rollback; exit 1; fi
if [[ "$(curl -fsS --max-time 20 https://atendimento.felitalk.com.br/deploy-revision.txt | tr -d '\r\n')" != "$sha" ]]; then rollback; exit 1; fi
if [[ "$(readlink "$root/current")" != "releases/$sha" ]]; then rollback; exit 1; fi
echo "Deploy healthy for ${sha} at $(date -u +%FT%TZ)"
