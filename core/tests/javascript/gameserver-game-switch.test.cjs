const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const source = fs.readFileSync(require.resolve('../../public/js/gameserver/game-switch-app.js'), 'utf8');

async function mount(data, post) {
    class Element {
        constructor() { this.listeners = {}; this.children = []; this.value = ''; this.checked = false; this.disabled = false; this.textContent = ''; }
        addEventListener(name, callback) { this.listeners[name] = callback; }
        replaceChildren() { this.children = []; this.value = ''; }
        appendChild(child) { this.children.push(child); if (this.children.length === 1) this.value = child.value; }
        fire(name) { return this.listeners[name](); }
    }
    const root = { dataset: { urlOptions: '/options', urlSwitch: '/switch', csrfToken: 'token-42' } };
    const ids = ['option', 'confirm', 'submit', 'status', 'error'];
    const elements = Object.fromEntries(ids.map((id) => [`gs-game-switch-${id}`, new Element()]));
    const calls = [];
    const errors = [];
    const context = {
        window: { EasyWiGameserver: {
            domMount: { mount: () => root, requiredDataset: () => ({ ok: true }) },
            apiClient: { request: async (url, options) => {
                calls.push({ url, options });
                if (!options) { if (data instanceof Error) throw data; return { ok: true, data }; }
                return post ? post(options) : { ok: true, data: { job_id: 'job-1' } };
            } },
            errors: { clearInline: () => {}, showAll: (_element, error) => errors.push(error) },
        } },
        document: { getElementById: (id) => elements[id], createElement: () => new Element() },
    };
    vm.runInNewContext(source, context);
    await new Promise(setImmediate);
    return { elements, calls, errors };
}
const games = [{ id: 1, name: 'Current game', current: true }, { id: 2, name: '<img src=x onerror=alert(1)>', current: false }];

test('offers other games safely, requires confirmation, sends numeric template and CSRF, prevents duplicate jobs', async () => {
    const { elements: e, calls, errors } = await mount({ available: true, games });
    assert.equal(e['gs-game-switch-option'].children.length, 1);
    assert.equal(e['gs-game-switch-option'].children[0].textContent, games[1].name);
    assert.equal(e['gs-game-switch-submit'].disabled, true);
    await e['gs-game-switch-submit'].fire('click');
    assert.equal(calls.length, 1);
    assert.equal(errors[0].error_code, 'INVALID_INPUT');
    e['gs-game-switch-confirm'].checked = true;
    e['gs-game-switch-confirm'].fire('change');
    assert.equal(e['gs-game-switch-submit'].disabled, false);
    await e['gs-game-switch-submit'].fire('click');
    assert.deepEqual(JSON.parse(calls[1].options.body), { template_id: 2, confirm: true, csrf_token: 'token-42' });
    assert.equal(calls[1].options.method, 'POST');
    assert.match(e['gs-game-switch-status'].textContent, /job-1/);
    assert.equal(e['gs-game-switch-submit'].disabled, true);
    await e['gs-game-switch-submit'].fire('click');
    assert.equal(calls.length, 2);
});

test('unavailable and empty alternatives remain disabled and explain why', async () => {
    for (const data of [{ available: false, games, message: 'Server busy' }, { available: true, games: games.slice(0, 1) }, { available: true, games: [{ id: '2', name: 'Invalid ID', current: false }] }]) {
        const { elements: e, calls } = await mount(data);
        assert.equal(e['gs-game-switch-submit'].disabled, true);
        assert.equal(e['gs-game-switch-confirm'].disabled, true);
        assert.ok(e['gs-game-switch-status'].textContent);
        await e['gs-game-switch-submit'].fire('click');
        assert.equal(calls.length, 1);
    }
});

test('selection changes require renewed consent; rejected requests keep retry available', async () => {
    const { elements: e, calls, errors } = await mount({ available: true, games }, async () => { throw { error_code: 'DISK_QUOTA_EXCEEDED', message: 'Not enough space' }; });
    e['gs-game-switch-confirm'].checked = true;
    e['gs-game-switch-option'].fire('change');
    assert.equal(e['gs-game-switch-confirm'].checked, false);
    assert.equal(e['gs-game-switch-submit'].disabled, true);
    e['gs-game-switch-confirm'].checked = true;
    e['gs-game-switch-confirm'].fire('change');
    await e['gs-game-switch-submit'].fire('click');
    assert.equal(calls.length, 2);
    assert.equal(errors[0].error_code, 'DISK_QUOTA_EXCEEDED');
    assert.equal(e['gs-game-switch-submit'].disabled, false);
});


test('loading failure blocks switching and shows the API error', async () => {
    const failure = new Error('Options unavailable');
    const { elements: e, calls, errors } = await mount(failure);
    assert.equal(errors[0], failure);
    assert.equal(e['gs-game-switch-submit'].disabled, true);
    assert.equal(e['gs-game-switch-option'].disabled, true);
    assert.match(e['gs-game-switch-option'].children[0].textContent, /Loading failed/);
    await e['gs-game-switch-submit'].fire('click');
    assert.equal(calls.length, 1);
});

test('a pending request disables controls and cannot be submitted twice', async () => {
    let finish;
    const { elements: e, calls } = await mount({ available: true, games }, () => new Promise((resolve) => { finish = resolve; }));
    e['gs-game-switch-confirm'].checked = true;
    e['gs-game-switch-confirm'].fire('change');
    const pending = e['gs-game-switch-submit'].fire('click');
    assert.equal(e['gs-game-switch-submit'].disabled, true);
    assert.equal(e['gs-game-switch-option'].disabled, true);
    await e['gs-game-switch-submit'].fire('click');
    assert.equal(calls.length, 2);
    finish({ ok: true, data: { job_id: 'job-pending' } });
    await pending;
    assert.match(e['gs-game-switch-status'].textContent, /job-pending/);
});


test('both locales explicitly acknowledge destructive switching and separate backup retention', () => {
    const translation = (locale, key) => {
        const catalogue = fs.readFileSync(require.resolve(`../../translations/portal.${locale}.yaml`), 'utf8');
        const line = catalogue.split('\n').find((entry) => entry.startsWith(`${key}: `));
        assert.ok(line, `${locale} must define ${key}`);
        return JSON.parse(line.slice(key.length + 2));
    };
    for (const locale of ['de', 'en']) {
        const confirm = translation(locale, 'customer_game_switch_confirm');
        assert.match(confirm, locale === 'de' ? /unwiderruflich/ : /irreversibl/);
        assert.match(confirm, locale === 'de' ? /Dateien.*Spielstände.*Konfigurationen.*Plugins/ : /files.*saves.*configurations.*plugins/);
        assert.match(translation(locale, 'customer_game_switch_description'), locale === 'de' ? /frisch.*Zurückwechseln/ : /fresh.*switching back/);
        assert.match(translation(locale, 'customer_game_switch_backups'), locale === 'de' ? /eigenen Aufbewahrungsregeln/ : /own retention rules/);
    }
    const template = fs.readFileSync(require.resolve('../../templates/customer/instances/tabs/reinstall.html.twig'), 'utf8');
    assert.ok(template.includes("t('customer_game_switch_backups', locale)"));
    assert.ok(template.includes("t('customer_game_switch_confirm', locale)"));
    assert.match(template, /id="gs-game-switch-confirm" disabled/);
});
