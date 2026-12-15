'use strict';

const { execFileSync } = require('node:child_process');

const allowedSql = new Set(['scripts/load/mysql-sync-audit.sql']);
const sensitiveBasenames = new Set([
    'auth.json', 'credentials.json', 'secrets.json', 'service-account.json',
    '.netrc', '.npmrc.local', 'id_rsa', 'id_ed25519',
]);

function blockedPath(path) {
    const normalized = path.replace(/\\/g, '/').toLowerCase();
    const name = normalized.split('/').pop();
    if (normalized.split('/').includes('backups')) return true;
    if (sensitiveBasenames.has(name)) return true;
    if (/(^|\.)env(?:\.|$)/.test(name) && !/(^|\.)env\.example$/.test(name)) return true;
    if (/\.(?:sqlite3?(?:[-.].*)?|db(?:-wal|-shm)?|dump|bak|backup|key|pem|pfx|p12|jks|keystore|log|zip|rar|7z|tar|tgz|gz|bz2|xz|pdf|docx|xlsx|rtf|sarif)$/i.test(name)) return true;
    if (/\.sql$/.test(name) && !allowedSql.has(normalized)) return true;
    if (/^security-scan.*\.json$/.test(name)) return true;
    return false;
}

function rejectedPaths(paths) {
    return paths.filter(blockedPath);
}

if (require.main === module) {
    const paths = execFileSync('git', ['ls-files', '-z'], { encoding: 'utf8', maxBuffer: 16 * 1024 * 1024 }).split('\0').filter(Boolean);
    const rejected = rejectedPaths(paths);
    if (rejected.length > 0) {
        // Do not print filenames or contents: either may itself contain private data.
        console.error('Publication path gate rejected ' + rejected.length + ' tracked path(s). Review privately.');
        process.exitCode = 1;
    } else {
        console.log('Publication path gate passed.');
    }
}

module.exports = { blockedPath, rejectedPaths };
