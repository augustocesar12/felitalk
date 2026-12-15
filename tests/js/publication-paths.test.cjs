'use strict';
const test = require('node:test');
const assert = require('node:assert/strict');
const { blockedPath, rejectedPaths } = require('../../scripts/ci/check-publication-paths.cjs');

test('blocks backups, credentials, dumps and historical package classes', () => {
    for (const path of ['storage/browser.sqlite', 'archive/backup.tar.gz', 'nested/.env.production',
        'nested/credentials.json', 'db/production.sql', 'backups/readme.md', 'private/a.PFX',
        'nested/data.xlsx', 'storage/test.sqlite-wal', 'security-scan-final.json', 'foo\\secret.pem']) {
        assert.equal(blockedPath(path), true, path);
    }
});

test('allows documented examples, reviewed read-only SQL and source', () => {
    for (const path of ['.env.example', 'deployment/production-ajax.env.example',
        'scripts/load/mysql-sync-audit.sql', 'app/Models/User.php', 'public/logo.png', 'README.md']) {
        assert.equal(blockedPath(path), false, path);
    }
    assert.deepEqual(rejectedPaths(['README.md', 'foo.zip']), ['foo.zip']);
});
