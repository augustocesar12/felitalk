'use strict';
const test = require('node:test');
const assert = require('node:assert/strict');
const { parseTree, changedPhp } = require('../../scripts/ci/validate-php-format.cjs');

const old = 'a'.repeat(40);
const newer = 'b'.repeat(40);
const record = (hash, name) => '100644 blob ' + hash + '\t' + name + '\0';

test('stable content survives history rewrites; new and modified PHP stay in scope', () => {
    const current = parseTree(record(old, 'app/Unchanged.php') +
        record(newer, 'app/Changed.php') + record(newer, 'tests/New Test.php') +
        record(old, 'README.md'));
    const baseline = { schema_version: 1, git_object_format: 'sha1', files: {
        'app/Unchanged.php': old, 'app/Changed.php': old, 'app/Deleted.php': old
    } };
    assert.deepEqual(changedPhp(current, baseline), ['app/Changed.php', 'tests/New Test.php']);
});

test('invalid baseline and unusual PHP entries fail closed', () => {
    assert.throws(() => changedPhp(new Map(), {files: {}}), /Invalid PHP formatting baseline/);
    assert.throws(() => parseTree('120000 blob ' + old + '\tapp/link.php\0'), /Unsupported/);
    assert.throws(() => parseTree(record(old, '-option.php')), /Unsupported/);
});
