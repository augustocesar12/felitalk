'use strict';

const fs = require('node:fs');
const path = require('node:path');
const { execFileSync, spawnSync } = require('node:child_process');

function parseTree(raw) {
    const entries = new Map();
    for (const record of raw.split('\0')) {
        if (!record) continue;
        const match = /^([0-7]{6}) (blob|tree|commit) ([0-9a-f]{40})\t([\s\S]+)$/.exec(record);
        if (!match) throw new Error('Invalid Git tree record');
        const [, mode, type, hash, name] = match;
        if (!name.endsWith('.php')) continue;
        if (type !== 'blob' || !['100644', '100755'].includes(mode) ||
            name.startsWith('-') || name.includes('\\') || name.split('/').includes('..') ||
            /[\x00-\x1f]/.test(name)) {
            throw new Error('Unsupported tracked PHP path');
        }
        if (entries.has(name)) throw new Error('Duplicate PHP path');
        entries.set(name, hash);
    }
    return entries;
}

function changedPhp(current, baseline) {
    if (!baseline || baseline.schema_version !== 1 || baseline.git_object_format !== 'sha1' ||
        !baseline.files || Array.isArray(baseline.files) || typeof baseline.files !== 'object' ||
        Object.keys(baseline.files).length === 0 ||
        Object.values(baseline.files).some(hash => typeof hash !== 'string' || !/^[0-9a-f]{40}$/.test(hash))) {
        throw new Error('Invalid PHP formatting baseline');
    }
    return [...current].filter(([name, hash]) =>
        !Object.hasOwn(baseline.files, name) || baseline.files[name] !== hash
    ).map(([name]) => name).sort();
}

function main() {
    const root = path.resolve(__dirname, '../..');
    const git = args => execFileSync('git', args, { cwd: root, encoding: 'utf8', maxBuffer: 32 * 1024 * 1024 });
    if (git(['rev-parse', '--show-object-format']).trim() !== 'sha1') {
        throw new Error('Unexpected Git object format');
    }
    // Pint must inspect the same tracked contents as the tested commit.
    git(['diff', '--quiet', 'HEAD', '--', '*.php']);
    const baseline = JSON.parse(fs.readFileSync(path.join(__dirname, 'pint-baseline.json'), 'utf8'));
    const files = changedPhp(parseTree(git(['ls-tree', '-r', '-z', 'HEAD'])), baseline);
    console.log('PHP formatting: ' + files.length + ' changed tracked files');
    for (let i = 0; i < files.length; i += 40) {
        const result = spawnSync('php', ['vendor/bin/pint', '--test', '--', ...files.slice(i, i + 40)], {
            cwd: root, stdio: 'inherit', shell: false
        });
        if (result.error) throw result.error;
        if (result.status !== 0) process.exit(result.status || 1);
    }
}

module.exports = { parseTree, changedPhp };
if (require.main === module) main();
