#!/usr/bin/env python3
from pathlib import Path
import shutil
import subprocess
import sys

config = Path('/www/server/panel/vhost/nginx/atendimento.felitalk.com.br.conf')
backup = Path('/home/deploy_felitalk/felitalk-cutover-60e6f2f33e085eac6cc4f1602f51c575390117d7/nginx-before-hardening.conf')
source = config.read_text()
old_listen = '    listen 80;\n'
old_protocols = 'ssl_protocols TLSv1.1 TLSv1.2 TLSv1.3;'
old_ciphers = 'ssl_ciphers EECDH+CHACHA20:EECDH+CHACHA20-draft:EECDH+AES128:RSA+AES128:EECDH+AES256:RSA+AES256:EECDH+3DES:RSA+3DES:!MD5;'
for fragment in (old_listen, old_protocols, old_ciphers):
    if source.count(fragment) != 1:
        sys.exit('Expected nginx fragment absent or duplicated; no changes made')
if 'listen 443 ssl http2' not in source:
    sys.exit('HTTPS listener not found; no changes made')
http_block = '''server
{
    listen 80;
    server_name atendimento.felitalk.com.br;
    root /www/wwwroot/atendimento.felitalk.com.br/current/public;
    include /www/server/panel/vhost/nginx/well-known/atendimento.felitalk.com.br.conf;
    location / { return 301 https://$host$request_uri; }
}

'''
target = http_block + source.replace(old_listen, '', 1).replace(old_protocols, 'ssl_protocols TLSv1.2 TLSv1.3;', 1).replace(old_ciphers, 'ssl_ciphers ECDHE-ECDSA-AES128-GCM-SHA256:ECDHE-RSA-AES128-GCM-SHA256:ECDHE-ECDSA-AES256-GCM-SHA384:ECDHE-RSA-AES256-GCM-SHA384:ECDHE-ECDSA-CHACHA20-POLY1305:ECDHE-RSA-CHACHA20-POLY1305;', 1)
backup.parent.mkdir(parents=True, exist_ok=True)
shutil.copy2(config, backup)
config.write_text(target)
test = subprocess.run(['/www/server/nginx/sbin/nginx', '-t'])
if test.returncode:
    shutil.copy2(backup, config)
    sys.exit('nginx -t failed; previous config restored')
reload = subprocess.run(['/www/server/nginx/sbin/nginx', '-s', 'reload'])
if reload.returncode:
    shutil.copy2(backup, config)
    subprocess.run(['/www/server/nginx/sbin/nginx', '-s', 'reload'])
    sys.exit('nginx reload failed; previous config restored')
print('Nginx hardening applied; backup:', backup)
