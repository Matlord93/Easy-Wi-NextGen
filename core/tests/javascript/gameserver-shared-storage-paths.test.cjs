const assert = require('node:assert/strict');
const fs = require('node:fs');
const test = require('node:test');
const vm = require('node:vm');

const source = fs.readFileSync(require.resolve('../../templates/admin/instances/_shared_storage_paths.js.twig'), 'utf8');
const supported = vm.runInNewContext(`${source}\nsupportsSharedStoragePath;`);

test('the most specific reported pool decides whether Shared Storage is available', () => {
    const directories = {
        verified: ['/srv/games', '/srv/games/ext4/verified', '/srv/games/conflict'],
        rejected: ['/srv/games/ext4', '/srv/games/conflict'],
        exact: false,
    };

    assert.equal(supported('/srv/games//instance/', directories), true);
    assert.equal(supported('/srv/games/ext4', directories), false);
    assert.equal(supported('/srv/games/ext4/instance', directories), false);
    assert.equal(supported('/srv/games/ext4/verified/instance', directories), true);
    assert.equal(supported('/srv/games/ext4-other', directories), true);
    assert.equal(supported('/srv/games/conflict/subdirectory', directories), false);
    assert.equal(supported('/srv/games/ext4/../instance', directories), false);
});

test('registered archives can only be used on their registered pool', () => {
    const directories = {verified: ['/srv/games'], rejected: [], exact: true};

    assert.equal(supported('/srv/games', directories), true);
    assert.equal(supported('/srv/games/subdirectory', directories), false);
    assert.equal(supported('/srv/games', undefined), false);
});
