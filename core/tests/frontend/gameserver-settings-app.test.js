const assert = require('assert');
const fs = require('fs');
const vm = require('vm');
const source = fs.readFileSync(require.resolve('../../public/js/gameserver/settings-app.js'), 'utf8');

(() => {
    assert.ok(source.includes('#gameserver-settings'), 'settings mount selector missing');
    assert.ok(source.includes('apiClient.request'), 'settings app must use shared api client');
    assert.ok(source.includes('errors.showAll'), 'settings app must show inline+toast errors');
    assert.ok(source.includes('MOUNT_CONFIG_MISSING'), 'settings app should fail loudly on bad mount');
    assert.ok(source.includes('summary.data || {}'), 'settings app should bootstrap configs from settings payload');
    assert.ok(source.includes('gs-settings-create'), 'settings app should support creating configs');
    assert.ok(source.includes('errors.showToast'), 'settings app should show success/error feedback through shared errors helper');
    assert.ok(source.includes('gs-auto-backup-time'), 'settings app should control auto-backup time input');
    assert.ok(source.includes('gs-auto-restart-time'), 'settings app should control auto-restart time input');
    assert.ok(source.includes('gs-auto-update-time'), 'settings app should control auto-update time input');
    assert.ok(source.includes('time: autoBackupTime?.value'), 'settings app should submit automation times');
    assert.ok(source.includes('gs-access-reveal'), 'settings app should support one-time password reveal');
})();

async function testLockedServerCanSaveOtherSettingsAndClearItsLock() {
    const card = { hidden: true };
    const fields = { hidden: false };
    const checkbox = { checked: false, addEventListener() {} };
    const nodes = {
        'gs-settings-meta': {},
        'gs-version-lock-card': card,
        'gs-version-lock-fields': fields,
        'gs-version-lock-enabled': checkbox,
    };
    const requests = [];
    let enabled = true;
    let click;
    const mount = {
        dataset: {
            urlHealth: '/health', urlSettings: '/settings', urlAutomation: '/automation',
            urlConfigs: '/configs', urlConfigShow: '/configs/id', urlConfigSave: '/configs/id',
            urlConfigApply: '/configs/id/apply', urlConfigCreate: '/configs',
        },
        addEventListener(type, handler) { if (type === 'click') click = handler; },
    };
    const settings = () => ({ data: {
        capabilities: { supports_version_lock: false },
        automation: { version_lock: { enabled, version: enabled ? 'old-build' : null } },
    } });
    vm.runInNewContext(source, {
        window: { EasyWiGameserver: {
            domMount: {
                mount: () => mount,
                requiredDataset(element, fields) {
                    const missing = fields.filter(field => !element.dataset[field]);
                    return { ok: missing.length === 0, missing };
                },
            },
            apiClient: { async request(url, options) {
                if (url === '/health') return {};
                if (url === '/automation') {
                    const body = JSON.parse(options.body).automation;
                    requests.push(body);
                    if (body.version_lock?.enabled === false) enabled = false;
                }
                return settings();
            } },
            errors: { clearInline() {}, showToast() {}, showAll(_, error) { throw error; } },
        } },
        document: { getElementById: id => nodes[id] || null, addEventListener() {} },
    });
    await new Promise(resolve => setImmediate(resolve));
    assert.equal(card.hidden, false);
    assert.equal(fields.hidden, true);
    assert.equal(checkbox.checked, true);

    const save = async () => {
        await click({ target: { id: 'gs-automation-save', closest: () => null } });
        await new Promise(resolve => setImmediate(resolve));
    };
    await save();
    assert.equal(Object.hasOwn(requests[0], 'version_lock'), false);
    assert.equal(enabled, true);

    checkbox.checked = false;
    await save();
    assert.deepEqual(requests[1].version_lock, { enabled: false, version: null, build: null });
    assert.equal(card.hidden, true);
}

testLockedServerCanSaveOtherSettingsAndClearItsLock().then(() => {
    console.log('gameserver-settings-app smoke test passed');
}).catch(error => {
    console.error(error);
    process.exitCode = 1;
});
