#!/usr/bin/env bash

set -Eeuo pipefail

if [[ $# -ne 2 ]]; then
    echo "Uso: sudo $0 /caminho/provisioning-public.pem /caminho/aplicacao-laravel" >&2
    exit 64
fi

source_public="$1"
target_root="${2%/}"

if [[ ! -f "$source_public" ]]; then
    echo "Chave publica de origem nao encontrada: $source_public" >&2
    exit 66
fi

if [[ ! -f "$target_root/artisan" || ! -f "$target_root/.env" ]]; then
    echo "Destino Laravel invalido ou sem .env: $target_root" >&2
    exit 66
fi

if ! openssl pkey -pubin -in "$source_public" -noout >/dev/null 2>&1; then
    echo "O arquivo de origem nao e uma chave publica valida." >&2
    exit 65
fi

timestamp="$(date -u +%Y%m%dT%H%M%SZ)"
target_directory="$target_root/storage/app/keys"
target_public="$target_directory/erpro-provisioning-public.pem"
env_file="$target_root/.env"

install -d -m 0755 "$target_directory"

if [[ -f "$target_public" ]]; then
    cp -p "$target_public" "$target_public.backup-$timestamp"
fi

cp -p "$env_file" "$env_file.backup-$timestamp"
install -m 0644 "$source_public" "$target_public"

env_temp="$(mktemp "$target_root/.env.provisioning.XXXXXX")"
awk -v value="$target_public" '
    BEGIN { updated = 0 }
    /^ERPRO_PROVISIONING_PUBLIC_KEY_PATH=/ {
        if (! updated) {
            print "ERPRO_PROVISIONING_PUBLIC_KEY_PATH=" value
            updated = 1
        }
        next
    }
    { print }
    END {
        if (! updated) {
            print "ERPRO_PROVISIONING_PUBLIC_KEY_PATH=" value
        }
    }
' "$env_file" > "$env_temp"

chmod --reference="$env_file" "$env_temp"
chown --reference="$env_file" "$env_temp"
mv -f "$env_temp" "$env_file"

(
    cd "$target_root"
    php artisan optimize:clear
    php artisan config:cache
)

fingerprint="$(openssl pkey -pubin -in "$target_public" -outform DER 2>/dev/null | sha256sum | awk '{print $1}')"

echo "Chave publica instalada em: $target_public"
echo "Fingerprint SHA-256: $fingerprint"
echo "Backup do .env: $env_file.backup-$timestamp"

