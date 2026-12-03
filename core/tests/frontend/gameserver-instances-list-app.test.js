const fs = require('node:fs');
const assert = require('node:assert/strict');
const test = require('node:test');
const vm = require('node:vm');

const source = fs.readFileSync(require.resolve('../../public/js/gameserver/instances-list-app.js'), 'utf8');
assert.ok(source.includes('#gameserver-instances-list'), 'instances list must mount root');
assert.ok(source.includes('data-instance-card'), 'instances list must scan cards');
assert.ok(source.includes('backoffSteps = [baseInterval, 30000, 60000]'), 'instances list must use failure backoff');
assert.ok(source.includes('gs-instances-refresh'), 'instances list should support refresh now button');
assert.ok(source.includes('errors.showAll(inlineError, error)'), 'instances list should render errors via shared helper');
assert.ok(source.includes('request_id'), 'instances list should surface request id through shared errors helper');

function mountList(servers, rejected = [], rootData = {}) {
    const timers = [];
    const delays = [];
    const restarts = [];
    const errors = [];
    const button = (disabled = false) => ({
        disabled,
        textContent: 'Restart',
        addEventListener(event, listener) { this[event] = listener; },
    });
    const all = button();
    const selected = button();
    const status = {hidden: true, textContent: ''};
    const filters = {hidden: true};
    const search = {
        value: '',
        addEventListener(event, listener) { this[event] = listener; },
        focus() { this.focused = true; },
    };
    const statusFilter = {...button(), value: 'all'};
    const clear = button();
    const noMatches = {hidden: true};
    const visibleCount = {textContent: ''};
    const statusCounts = {
        online: {textContent: ''},
        offline: {textContent: ''},
        attention: {textContent: ''},
    };
    const content = () => ({textContent: '', replaceChildren(text) { this.textContent = text; }});
    const cards = servers.map(server => {
        const start = button(Boolean(server.running || server.blocked));
        const stop = button(!server.running || server.blocked);
        const restart = button(!server.running || server.blocked);
        const selection = {checked: server.selected, disabled: restart.disabled};
        const wrapper = {hidden: false};
        const badge = {dataset: {queryState: server.initialQueryState}, className: 'server-card__query', textContent: ''};
        const processBadge = {dataset: {state: server.initialProcessState}, textContent: server.initialProcessState};
        const players = content();
        const checked = content();
        return {
            dataset: {
                queryUrl: '/query/' + server.id,
                powerUrl: '/power/' + server.id,
                powerBlocked: server.blocked ? '1' : '0',
                processStatusLocked: server.processStatusLocked ? '1' : '0',
                serverSearch: server.search,
                serverStatus: server.status,
            },
            start, stop, restart, selection, wrapper, badge, processBadge, players, checked,
            closest(selector) { return selector === '[data-server-item]' ? wrapper : null; },
            querySelector(selector) {
                if (selector === '[data-power-action="restart"]') return restart;
                if (selector === '[data-power-action="start"]') return start;
                if (selector === '[data-power-action="stop"]') return stop;
                if (selector === '[data-bulk-select-restart]') return selection;
                if (selector === '[data-query-status]') return badge;
                if (selector === '[data-process-status]') return processBadge;
                if (selector === '[data-query-players]') return players;
                if (selector === '[data-query-checked]') return checked;
                return null;
            },
            querySelectorAll() { return [start, stop, restart]; },
        };
    });
    const ids = {
        'gs-instances-restart-all': all,
        'gs-instances-restart-selected': selected,
        'gs-instances-restart-status': status,
        'gs-instances-filters': filters,
        'gs-instances-search': search,
        'gs-instances-status-filter': statusFilter,
        'gs-instances-clear-filters': clear,
        'gs-instances-no-matches': noMatches,
        'gs-instances-visible-count': visibleCount,
        'gs-instances-status-count-online': statusCounts.online,
        'gs-instances-status-count-offline': statusCounts.offline,
        'gs-instances-status-count-attention': statusCounts.attention,
    };
    vm.runInNewContext(source, {
        document: {getElementById: id => ids[id], createTextNode: value => value},
        window: {
            EasyWiGameserver: {
                domMount: {mount: () => ({dataset: rootData, querySelectorAll: () => cards})},
                apiClient: {
                    async request(url, options) {
                        const id = url.split('/').at(-1);
                        if (options?.method !== 'POST') {
                            const server = servers.find(item => item.id === id);
                            if (server.queryError) {
                                if (typeof server.queryError === 'string') throw new Error(server.queryError);
                                throw server.queryError;
                            }
                            return {data: {query: {
                                status: server.liveStatus,
                                checked_at: new Date(Date.now() - (server.stale ? 120000 : 0)).toISOString(),
                                ...server.query,
                            }}};
                        }
                        assert.equal(JSON.parse(options.body).action, 'restart');
                        restarts.push(id);
                        if (rejected.includes(id)) throw new Error('Unavailable');
                        return {};
                    },
                },
                errors: {
                    showAll(_, error) { errors.push(error.message); },
                    clearInline() {},
                },
            },
            setTimeout(fn, delay) { timers.push(fn); delays.push(delay); },
            clearTimeout() {},
        },
    });

    return {all, selected, status, cards, timers, delays, restarts, errors, filters, search, statusFilter, clear, noMatches, visibleCount, statusCounts};
}

test('bulk restart includes gameservers that came online while keeping blocked and stale entries disabled', async () => {
    const list = mountList([
        {id: '1', liveStatus: 'online'},
        {id: '2', running: true, liveStatus: 'online'},
        {id: '3', blocked: true, liveStatus: 'online'},
        {id: '4', liveStatus: 'online', stale: true},
        {id: '5', liveStatus: 'offline'},
    ], ['2']);

    await Promise.all(list.timers.splice(0).map(poll => poll()));
    assert.equal(list.cards[0].selection.disabled, false);
    assert.equal(list.cards[2].restart.disabled, true);
    assert.equal(list.cards[3].restart.disabled, true);
    const queue = list.all.click();
    assert.equal(list.all.disabled, true);
    assert.equal(list.selected.disabled, true);
    list.selected.click();
    await queue;

    assert.deepEqual(list.restarts, ['1', '2']);
    assert.deepEqual(list.errors, ['Unavailable']);
    assert.equal(list.status.hidden, false);
    assert.equal(list.status.textContent, '1 restarts queued, 1 failed.');
    assert.equal(list.all.disabled, false);
});

test('restart selected leaves a rejected server selected for retry', async () => {
    const list = mountList([
        {id: '1', running: true, selected: true},
        {id: '2', running: true, selected: true},
        {id: '3', running: true, selected: false},
    ], ['2']);
    await list.selected.click();
    assert.deepEqual(list.restarts, ['1', '2']);
    assert.equal(list.cards[0].selection.checked, false);
    assert.equal(list.cards[1].selection.checked, true);
});

test('a temporary online report expires when the game query returns offline again', async () => {
    const server = {id: '1', liveStatus: 'online'};
    const list = mountList([server]);
    await list.timers.shift()();
    assert.equal(list.cards[0].restart.disabled, false);

    server.liveStatus = 'offline';
    await list.timers.shift()();
    assert.equal(list.cards[0].restart.disabled, true);
    await list.all.click();
    assert.deepEqual(list.restarts, []);
});

test('text and status filters combine, keep selection, and can be reset', async () => {
    const list = mountList([
        {id: '1', running: true, selected: true, status: 'online', search: 'My CS2 server Europe'},
        {id: '2', running: true, status: 'online', search: 'Minecraft Adventure'},
        {id: '3', status: 'offline', search: 'CS2 workshop Europe'},
    ], [], {labelFilterCount: '%visible% von %total% Spielen'});
    assert.equal(list.filters.hidden, false);
    assert.equal(list.visibleCount.textContent, '3 von 3 Spielen');

    list.search.value = '  EUROPE   cs2 ';
    list.search.input();
    assert.deepEqual(list.cards.map(card => card.wrapper.hidden), [false, true, false]);
    list.statusFilter.value = 'offline';
    list.statusFilter.change();
    assert.deepEqual(list.cards.map(card => card.wrapper.hidden), [true, true, false]);
    assert.equal(list.cards[0].selection.checked, true);
    assert.equal(list.visibleCount.textContent, '1 von 3 Spielen');

    list.search.value = 'rust';
    list.search.input();
    assert.equal(list.noMatches.hidden, false);
    await list.selected.click();
    assert.deepEqual(list.restarts, ['1']);
    await list.all.click();
    assert.deepEqual(list.restarts, ['1', '1', '2']);

    list.clear.click();
    assert.equal(list.search.focused, true);
    assert.equal(list.statusFilter.value, 'all');
    assert.equal(list.noMatches.hidden, true);
    assert.deepEqual(list.cards.map(card => card.wrapper.hidden), [false, false, false]);
});

test('live query preserves the card style and distinguishes unknown counts from zero', async () => {
    const server = {id: '1', liveStatus: 'online', query: {players: {online: null, max: 24}}};
    const list = mountList([server], [], {queryStatusLabels: '{"online":"Erreichbar"}', labelQueryPlayerUnknown: 'Unbekannt'});
    await list.timers.shift()();
    const {badge, players, checked} = list.cards[0];
    assert.equal(badge.textContent, 'Erreichbar');
    assert.equal(badge.dataset.queryState, 'online');
    assert.equal(badge.className, 'server-card__query');
    assert.match(checked.textContent, /^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$/);
    assert.equal(players.textContent, 'Unbekannt');

    server.query.players.online = 0;
    await list.timers.shift()();
    assert.equal(players.textContent, '0 / 24');

    server.query = {players: 0, max_players: 16};
    await list.timers.shift()();
    assert.equal(players.textContent, '0 / 16');
});

test('query badge preserves the last verified status through queues, stale results, and API failures', async () => {
    const server = {id: '1', initialQueryState: 'offline', liveStatus: 'queued'};
    const list = mountList([server], [], {queryStatusLabels: '{"lan":"LAN-Modus","crashed":"Abgestürzt"}'});
    const {badge} = list.cards[0];
    await list.timers.shift()();
    assert.equal(badge.dataset.queryState, 'offline');

    server.liveStatus = 'online';
    server.query = {display_status: 'lan'};
    await list.timers.shift()();
    assert.equal(badge.dataset.queryState, 'lan');
    assert.equal(badge.textContent, 'LAN-Modus');

    for (const status of ['queued', 'starting', 'error', 'unknown']) {
        server.liveStatus = status;
        server.query = {display_status: 'unknown'};
        await list.timers.shift()();
        assert.equal(badge.dataset.queryState, 'lan');
    }

    server.liveStatus = 'offline';
    server.query = {};
    server.stale = true;
    await list.timers.shift()();
    assert.equal(badge.dataset.queryState, 'lan');

    server.queryError = 'Query unavailable';
    for (let attempt = 0; attempt < 3; attempt += 1) {
        await list.timers.shift()();
        assert.equal(badge.dataset.queryState, 'lan');
    }
    assert.equal(list.delays.at(-1), 30000);
    assert.deepEqual(list.errors, Array(3).fill('Query unavailable'));

    server.queryError = null;
    server.query = {display_status: 'crashed', supported: false, checked_at: null};
    await list.timers.shift()();
    assert.equal(badge.dataset.queryState, 'crashed');
    assert.equal(badge.textContent, 'Abgestürzt');
    assert.equal(list.delays.at(-1), 12000);

    server.query = {display_status: 'offline', checked_at: null};
    await list.timers.shift()();
    assert.equal(badge.dataset.queryState, 'offline');
    assert.equal(badge.textContent, 'Offline');
});

test('confirmed runtime states govern restart eligibility even with stale or unsupported queries', async () => {
    const server = {id: '1', running: true, selected: true, liveStatus: 'online'};
    const list = mountList([
        server,
        {id: '2', query: {supported: false, runtime_status: 'lan', checked_at: '2026-11-29T15:08:00Z'}},
        {id: '3', blocked: true, query: {runtime_status: 'running'}},
    ]);
    const [{start, stop, restart, selection}, lanServer, blockedServer] = list.cards;
    await Promise.all(list.timers.splice(0).map(poll => poll()));
    assert.equal(restart.disabled, false);
    assert.equal(lanServer.restart.disabled, false);
    assert.equal(lanServer.checked.textContent, '2026-11-29 15:08');
    assert.equal(lanServer.start.disabled, true);
    assert.equal(lanServer.stop.disabled, false);
    assert.equal(blockedServer.start.disabled, true);
    assert.equal(blockedServer.stop.disabled, true);
    assert.equal(blockedServer.restart.disabled, true);

    server.query = {display_status: 'unreachable', status: 'offline', runtime_status: 'running'};
    await Promise.all(list.timers.splice(0).map(poll => poll()));
    assert.equal(list.cards[0].badge.dataset.queryState, 'unreachable');
    assert.equal(restart.disabled, false);

    server.query = {display_status: 'crashed', runtime_status: 'crashed'};
    await Promise.all(list.timers.splice(0).map(poll => poll()));
    assert.equal(restart.disabled, true);
    assert.equal(start.disabled, false);
    assert.equal(stop.disabled, true);
    assert.equal(selection.disabled, true);
    assert.equal(selection.checked, true);
    await list.all.click();
    assert.deepEqual(list.restarts, ['2']);

    server.queryError = 'Agent unavailable';
    for (let attempt = 0; attempt < 3; attempt += 1) {
        await Promise.all(list.timers.splice(0).map(poll => poll()));
    }
    assert.equal(restart.disabled, true);

    server.queryError = null;
    server.query = {display_status: 'offline', runtime_status: 'offline', supported: false};
    await Promise.all(list.timers.splice(0).map(poll => poll()));
    assert.equal(restart.disabled, true);

    server.query = {display_status: 'lan', runtime_status: 'lan', supported: false};
    await Promise.all(list.timers.splice(0).map(poll => poll()));
    assert.equal(restart.disabled, false);
    assert.equal(start.disabled, true);
    assert.equal(stop.disabled, false);
    assert.equal(selection.disabled, false);
});

test('query errors can carry a verified state while retaining diagnostics and backoff', async () => {
    const server = {id: '1', running: true, initialQueryState: 'online'};
    const list = mountList([server]);
    const {badge, checked, restart} = list.cards[0];

    server.queryError = {message: 'Old error envelope', context: {query: {status: 'crashed'}}};
    await list.timers.shift()();
    assert.equal(badge.dataset.queryState, 'online');
    assert.equal(restart.disabled, false);

    server.queryError = {
        message: 'Protocol error',
        context: {query: {
            status: 'error', display_status: 'crashed', runtime_status: 'crashed', checked_at: '2026-11-29T16:49:00Z',
        }},
    };
    await list.timers.shift()();
    assert.equal(badge.dataset.queryState, 'crashed');
    assert.equal(checked.textContent, '2026-11-29 16:49');
    assert.equal(restart.disabled, true);

    server.queryError = 'Agent unavailable';
    await list.timers.shift()();
    assert.equal(badge.dataset.queryState, 'crashed');
    assert.equal(restart.disabled, true);
    assert.equal(list.delays.at(-1), 30000);
    assert.deepEqual(list.errors, ['Old error envelope', 'Protocol error', 'Agent unavailable']);
});

test('verified process changes update filter counts while preserving protected lifecycle states', async () => {
    const first = {id: '1', running: true, status: 'online', initialProcessState: 'running'};
    const second = {id: '2', status: 'offline', initialProcessState: 'stopped'};
    const protectedServer = {
        id: '3', status: 'attention', initialProcessState: 'provisioning', processStatusLocked: true,
        query: {runtime_status: 'running'},
    };
    const list = mountList([first, second, protectedServer], [], {
        labelProcessRunning: 'Läuft', labelProcessStopped: 'Gestoppt', labelProcessCrashed: 'Abgestürzt',
    });
    const [firstCard, secondCard, protectedCard] = list.cards;
    const counts = () => Object.values(list.statusCounts).map(count => count.textContent);
    list.statusFilter.value = 'online';
    list.statusFilter.change();
    assert.deepEqual(counts(), ['1', '1', '1']);
    assert.deepEqual(list.cards.map(card => card.wrapper.hidden), [false, true, true]);

    first.query = {runtime_status: 'crashed'};
    second.query = {runtime_status: 'lan'};
    await Promise.all(list.timers.splice(0).map(poll => poll()));
    assert.deepEqual(counts(), ['1', '0', '2']);
    assert.deepEqual(list.cards.map(card => card.wrapper.hidden), [true, false, true]);
    assert.equal(firstCard.processBadge.dataset.state, 'crashed');
    assert.equal(firstCard.processBadge.textContent, 'Abgestürzt');
    assert.equal(secondCard.processBadge.dataset.state, 'running');
    assert.equal(secondCard.processBadge.textContent, 'Läuft');
    assert.equal(protectedCard.processBadge.dataset.state, 'provisioning');

    first.query = {runtime_status: 'starting'};
    second.query = {runtime_status: 'offline'};
    await Promise.all(list.timers.splice(0).map(poll => poll()));
    assert.deepEqual(counts(), ['0', '1', '2']);
    assert.equal(firstCard.processBadge.dataset.state, 'crashed');
    assert.equal(secondCard.processBadge.textContent, 'Gestoppt');
    assert.equal(list.noMatches.hidden, false);
});
