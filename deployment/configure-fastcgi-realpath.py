#!/usr/bin/env python3
from pathlib import Path
import shutil
import subprocess
import sys

site = Path('/www/server/panel/vhost/nginx/atendimento.felitalk.com.br.conf')
base = Path('/www/server/nginx/conf')
custom = Path('/www/server/panel/vhost/felitalk-fastcgi')
custom.mkdir(exist_ok=True)
for name in ('felitalk-fastcgi.conf', 'felitalk-pathinfo.conf', 'felitalk-enable-php-83.conf'):
    old = Path('/www/server/panel/vhost/nginx') / name
    if old.exists():
        old.rename(custom / name)
backup = Path('/home/deploy_felitalk/felitalk-cutover-60e6f2f33e085eac6cc4f1602f51c575390117d7/nginx-before-realpath.conf')
text = site.read_text()
old_include = 'include enable-php-83.conf;'
if text.count(old_include) != 1:
    sys.exit('Expected PHP include absent or duplicated')

for name in ('fastcgi.conf', 'pathinfo.conf'):
    source = (base / name).read_text()
    old = '$document_root$fastcgi_script_name' if name == 'fastcgi.conf' else '$document_root$real_script_name'
    if source.count(old) != 1:
        sys.exit('Expected SCRIPT_FILENAME absent or duplicated in '+name)
    destination = custom / ('felitalk-'+name)
    destination.write_text(source.replace(old, '$realpath_root'+old[len('$document_root'):], 1))
    destination.chmod(0o644)

php = (base / 'enable-php-83.conf').read_text()
if php.count('include fastcgi.conf;') != 1 or php.count('include pathinfo.conf;') != 1:
    sys.exit('Expected PHP include structure changed')
(custom / 'felitalk-enable-php-83.conf').write_text(
    php.replace('include fastcgi.conf;', 'include /www/server/panel/vhost/felitalk-fastcgi/felitalk-fastcgi.conf;')
       .replace('include pathinfo.conf;', 'include /www/server/panel/vhost/felitalk-fastcgi/felitalk-pathinfo.conf;')
)
(custom / 'felitalk-enable-php-83.conf').chmod(0o644)

shutil.copy2(site, backup)
site.write_text(text.replace(old_include, 'include /www/server/panel/vhost/felitalk-fastcgi/felitalk-enable-php-83.conf;', 1))
nginx = '/www/server/nginx/sbin/nginx'
if subprocess.run([nginx, '-t']).returncode or subprocess.run([nginx, '-s', 'reload']).returncode:
    shutil.copy2(backup, site)
    subprocess.run([nginx, '-s', 'reload'])
    sys.exit('Nginx include failed; previous config restored')
print('FeliTalk FastCGI now uses the resolved release path; backup:', backup)
