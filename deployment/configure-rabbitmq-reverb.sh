#!/usr/bin/env bash

set -euo pipefail

: "${RABBIT_ADMIN_PASSWORD:?RABBIT_ADMIN_PASSWORD is required}"

app_dir="/www/wwwroot/atendimento.felitalk.com.br/current"
script_dir="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd)"
env_file="/www/wwwroot/atendimento.felitalk.com.br/shared/.env"
test -L /www/wwwroot/atendimento.felitalk.com.br/current
test -f "${env_file}"
/bin/bash "${script_dir}/php83-exec.sh" -v >/dev/null
rabbit_password="$(openssl rand -base64 48 | tr -d '\n' | tr '/+' '_-')"
reverb_secret="$(openssl rand -base64 48 | tr -d '\n' | tr '/+' '_-')"

user_status="$(curl --silent --show-error --output /dev/null --write-out '%{http_code}' \
  --user "admin_evo_go:${RABBIT_ADMIN_PASSWORD}" \
  --request PUT \
  --header 'content-type: application/json' \
  --data "{\"password\":\"${rabbit_password}\",\"tags\":\"\"}" \
  'http://127.0.0.1:15673/api/users/felitalk')"

permission_status="$(curl --silent --show-error --output /dev/null --write-out '%{http_code}' \
  --user "admin_evo_go:${RABBIT_ADMIN_PASSWORD}" \
  --request PUT \
  --header 'content-type: application/json' \
  --data '{"configure":".*","write":".*","read":".*"}' \
  'http://127.0.0.1:15673/api/permissions/felitalk/felitalk')"

if [[ "${user_status}" != "204" || "${permission_status}" != "204" ]]; then
  echo "RabbitMQ API rejected configuration (user=${user_status}, permissions=${permission_status})." >&2
  exit 1
fi

set_env() {
  /bin/bash "${script_dir}/php83-exec.sh" -r '
    [$script, $path, $key, $value] = $argv;
    $contents = file_get_contents($path);
    $line = $key."=".$value;
    $pattern = "/^".preg_quote($key, "/")."=.*$/m";
    if (preg_match($pattern, $contents)) {
        $contents = preg_replace($pattern, $line, $contents, 1);
    } else {
        $contents = rtrim($contents).PHP_EOL.$line.PHP_EOL;
    }
    $temporary = $path.".codex-tmp";
    file_put_contents($temporary, $contents, LOCK_EX);
    chmod($temporary, 0640);
    rename($temporary, $path);
  ' "${env_file}" "$1" "$2"
}

set_env QUEUE_CONNECTION rabbitmq
set_env EVENT_ENGINE_CONNECTION rabbitmq
set_env RABBITMQ_HOST 127.0.0.1
set_env RABBITMQ_PORT 5673
set_env RABBITMQ_USER felitalk
set_env RABBITMQ_PASSWORD "${rabbit_password}"
set_env RABBITMQ_VHOST felitalk
set_env RABBITMQ_QUEUE default
set_env BROADCAST_CONNECTION reverb
set_env REVERB_APP_ID felitalk-production
set_env REVERB_APP_KEY felitalk-production
set_env REVERB_APP_SECRET "${reverb_secret}"
set_env REVERB_HOST atendimento.felitalk.com.br
set_env REVERB_PORT 443
set_env REVERB_SCHEME https
set_env REVERB_SERVER_HOST 127.0.0.1
set_env REVERB_SERVER_PORT 8081
set_env REVERB_ALLOWED_ORIGINS atendimento.felitalk.com.br
set_env VITE_REVERB_APP_KEY felitalk-production
set_env VITE_REVERB_HOST atendimento.felitalk.com.br
set_env VITE_REVERB_PORT 443
set_env VITE_REVERB_SCHEME https

echo CONFIGURATION_OK
