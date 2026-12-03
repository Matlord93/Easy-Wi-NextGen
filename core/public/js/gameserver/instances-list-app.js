(function () {
    const ns = window.EasyWiGameserver || {};
    const domMount = ns.domMount;
    const apiClient = ns.apiClient;
    const errors = ns.errors;
    if (!domMount || !apiClient || !errors) {
        return;
    }

    const root = domMount.mount('#gameserver-instances-list');
    if (!root) {
        return;
    }

    const inlineError = document.getElementById('gs-instances-list-error');
    const refreshButton = document.getElementById('gs-instances-refresh');
    const restartSelectedButton = document.getElementById('gs-instances-restart-selected');
    const restartAllButton = document.getElementById('gs-instances-restart-all');
    const restartStatus = document.getElementById('gs-instances-restart-status');
    const filters = document.getElementById('gs-instances-filters');
    const searchField = document.getElementById('gs-instances-search');
    const statusFilter = document.getElementById('gs-instances-status-filter');
    const visibleCount = document.getElementById('gs-instances-visible-count');
    const noMatches = document.getElementById('gs-instances-no-matches');
    const clearFilters = document.getElementById('gs-instances-clear-filters');
    const statusCounts = {
        online: document.getElementById('gs-instances-status-count-online'),
        offline: document.getElementById('gs-instances-status-count-offline'),
        attention: document.getElementById('gs-instances-status-count-attention'),
    };
    const bulkButtons = [restartSelectedButton, restartAllButton].filter(Boolean);
    const baseInterval = Number(root.dataset.pollBaseMs || 12000);
    const backoffSteps = [baseInterval, 30000, 60000];

    const labels = {
        queryPlayerUnknown: root.dataset.labelQueryPlayerUnknown || 'Unknown',
        powerWorking: root.dataset.labelPowerWorking || 'Working…',
        powerQueued: root.dataset.labelPowerQueued || 'Power action queued',
        restartNoneSelected: root.dataset.labelRestartNoneSelected || 'No server selected.',
        restartNoneAvailable: root.dataset.labelRestartNoneAvailable || 'No running server available.',
        restartBulkQueued: root.dataset.labelRestartBulkQueued || 'Bulk restart started.',
        restartBulkFinished: root.dataset.labelRestartBulkFinished || 'Restarts queued for %queued% gameservers.',
        restartBulkFailed: root.dataset.labelRestartBulkFailed || '%queued% restarts queued, %failed% failed.',
        filterCount: root.dataset.labelFilterCount || '%visible% of %total% gameservers',
    };
    const defaultQueryStatusLabels = {
        online: 'Online',
        offline: 'Offline',
        unreachable: 'No query response',
        lan: 'LAN mode',
        crashed: 'Crashed',
    };
    const processStatusLabels = {
        running: root.dataset.labelProcessRunning || 'Running',
        stopped: root.dataset.labelProcessStopped || 'Stopped',
        crashed: root.dataset.labelProcessCrashed || 'Crashed',
    };
    let queryStatusLabels = {};
    try {
        queryStatusLabels = JSON.parse(root.dataset.queryStatusLabels || '{}') ?? {};
    } catch (_) {
        // Use the default labels if the mount data cannot be decoded.
    }

    const normalizeSearch = (value) => String(value || '').trim().toLowerCase();

    const getRestartButton = (card) => card.querySelector('[data-power-action="restart"]');
    const cards = Array.from(root.querySelectorAll('[data-instance-card]')).map((card) => ({
        el: card,
        item: card.closest?.('[data-server-item]') || card,
        searchText: normalizeSearch(card.dataset.serverSearch),
        filterStatus: Object.hasOwn(statusCounts, card.dataset.serverStatus) ? card.dataset.serverStatus : 'attention',
        id: card.dataset.instanceId,
        queryUrl: card.dataset.queryUrl,
        queryHealthUrl: card.dataset.queryHealthUrl,
        powerUrl: card.dataset.powerUrl,
        powerBlocked: card.dataset.powerBlocked === '1',
        powerPending: false,
        restartAllowedAtLoad: getRestartButton(card)?.disabled === false,
        runtimeStatus: null,
        failCount: 0,
        nextDelay: backoffSteps[0],
        running: false,
        timer: null,
        healthLoaded: false,
    }));

    if (cards.length === 0) {
        return;
    }

    const filterCards = () => {
        const terms = normalizeSearch(searchField?.value).split(/\s+/).filter(Boolean);
        const status = statusFilter?.value || 'all';
        const counts = {online: 0, offline: 0, attention: 0};
        let shown = 0;
        for (const card of cards) {
            const matches = (status === 'all' || status === card.filterStatus)
                && terms.every((term) => card.searchText.includes(term));
            card.item.hidden = !matches;
            counts[card.filterStatus] += 1;
            if (matches) shown += 1;
        }
        for (const [group, target] of Object.entries(statusCounts)) {
            if (target) target.textContent = String(counts[group]);
        }
        if (visibleCount) {
            visibleCount.textContent = labels.filterCount.replace('%visible%', shown).replace('%total%', cards.length);
        }
        if (noMatches) noMatches.hidden = shown !== 0;
    };

    searchField?.addEventListener('input', filterCards);
    statusFilter?.addEventListener('change', filterCards);
    clearFilters?.addEventListener('click', () => {
        if (searchField) searchField.value = '';
        if (statusFilter) statusFilter.value = 'all';
        filterCards();
        searchField?.focus();
    });
    filterCards();
    if (filters && searchField && statusFilter) filters.hidden = false;

    let bulkRunning = false;

    const getRestartSelection = (cardState) => cardState.el.querySelector('[data-bulk-select-restart]');

    const reportBulkRestart = (message) => {
        if (restartStatus) {
            restartStatus.textContent = message;
            restartStatus.hidden = false;
        }
    };

    const isFreshQuery = (checkedAt) => {
        const lastCheck = Date.parse(checkedAt);
        return Number.isFinite(lastCheck) && Date.now() - lastCheck <= 90000;
    };

    const isRuntimeRunning = (runtimeStatus) => {
        if (['running', 'lan'].includes(runtimeStatus)) return true;
        if (['offline', 'crashed'].includes(runtimeStatus)) return false;
        return null;
    };

    const updateProcessStatus = (cardState) => {
        const runtimeRunning = isRuntimeRunning(cardState.runtimeStatus);
        if (runtimeRunning === null || cardState.el.dataset.processStatusLocked === '1') return;

        const processBadge = cardState.el.querySelector('[data-process-status]');
        if (!processBadge) return;
        const crashed = cardState.runtimeStatus === 'crashed';
        const processState = runtimeRunning ? 'running' : (crashed ? 'crashed' : 'stopped');
        const filterStatus = runtimeRunning ? 'online' : (crashed ? 'attention' : 'offline');
        if (processBadge.dataset.state !== processState) {
            processBadge.dataset.state = processState;
            processBadge.textContent = processStatusLabels[processState];
        }
        if (cardState.filterStatus !== filterStatus) {
            cardState.filterStatus = filterStatus;
            cardState.el.dataset.serverStatus = filterStatus;
            filterCards();
        }
    };

    const updatePowerAvailability = (cardState, status, checkedAt) => {
        if (cardState.powerBlocked || cardState.powerPending) {
            return;
        }
        const runtimeRunning = isRuntimeRunning(cardState.runtimeStatus);
        const freshOnline = ['online', 'running'].includes(status) && isFreshQuery(checkedAt);
        const disabled = !(runtimeRunning ?? (cardState.restartAllowedAtLoad || freshOnline));
        const restart = getRestartButton(cardState.el);
        const selection = getRestartSelection(cardState);
        if (restart) restart.disabled = disabled;
        if (selection) selection.disabled = disabled;

        if (runtimeRunning !== null) {
            const start = cardState.el.querySelector('[data-power-action="start"]');
            const stop = cardState.el.querySelector('[data-power-action="stop"]');
            if (start) start.disabled = runtimeRunning;
            if (stop) stop.disabled = !runtimeRunning;
        }
    };

    const fmtDate = (value) => {
        if (!value) return '—';
        const parsed = new Date(value);
        return Number.isNaN(parsed.getTime()) ? '—' : parsed.toISOString().slice(0, 16).replace('T', ' ');
    };

    const getQueryCheckedAt = (query) => query.last_query_at || query.checked_at || query.debug?.last_query_at;

    const setQueryCheckedAt = (cardState, checkedAt) => {
        cardState.el.querySelector('[data-query-checked]')?.replaceChildren(document.createTextNode(fmtDate(checkedAt)));
    };

    const setStatusBadge = (cardState, status) => {
        const badge = cardState.el.querySelector('[data-query-status]');
        if (!badge || !Object.hasOwn(defaultQueryStatusLabels, status)) return;
        const localized = Object.hasOwn(queryStatusLabels, status) ? queryStatusLabels[status] : null;
        badge.textContent = localized || defaultQueryStatusLabels[status];
        badge.dataset.queryState = status;
    };

    const getQueryDisplayStatus = (query, status, lastQuery) => {
        if (Object.hasOwn(query, 'display_status')) return query.display_status;
        if (!isFreshQuery(lastQuery)) return null;

        if (['online', 'running', 'up'].includes(status)) return 'online';
        if (['offline', 'stopped', 'down'].includes(status)) return 'offline';
        if (['lan', 'lan_mode'].includes(status)) return 'lan';
        if (status === 'crashed') return 'crashed';
        return null;
    };

    const numericPlayerCount = (value) => {
        if (typeof value === 'number' || (typeof value === 'string' && value.trim() !== '')) {
            return Number(value);
        }
        return NaN;
    };

    const updateDebug = (cardState, debug = {}) => {
        const map = {
            '[data-debug-host]': debug.resolved_host,
            '[data-debug-port]': debug.resolved_port,
            '[data-debug-protocol]': debug.resolved_protocol,
            '[data-debug-host-source]': debug.resolved_host_source,
            '[data-debug-port-source]': debug.port_source,
            '[data-debug-timeout]': debug.timeout_ms,
            '[data-debug-error]': debug.last_error_code,
        };
        Object.entries(map).forEach(([selector, value]) => {
            const target = cardState.el.querySelector(selector);
            if (target) target.textContent = value ?? '—';
        });
    };

    const applyQuery = (cardState, query = {}, clientLatencyMs = null) => {
        const supported = query.supported !== false;
        const status = String(query.status || 'unknown').trim().toLowerCase();
        const lastQuery = getQueryCheckedAt(query);
        cardState.runtimeStatus = query.runtime_status ?? null;
        updateProcessStatus(cardState);
        updatePowerAvailability(cardState, supported ? status : 'unknown', lastQuery);
        setStatusBadge(cardState, getQueryDisplayStatus(query, status, lastQuery));
        setQueryCheckedAt(cardState, lastQuery);
        cardState.el.querySelector('[data-query-unsupported]')?.classList.toggle('hidden', supported);
        if (!supported) return;

        const players = numericPlayerCount(query.players?.online ?? query.players);
        const maxPlayers = numericPlayerCount(query.players?.max ?? query.max_players);

        cardState.el.querySelector('[data-query-players]')?.replaceChildren(document.createTextNode(Number.isFinite(players) && Number.isFinite(maxPlayers) && maxPlayers > 0 ? `${players} / ${maxPlayers}` : labels.queryPlayerUnknown));
        cardState.el.querySelector('[data-query-map]')?.replaceChildren(document.createTextNode(query.map || '—'));
        const latencyDisplay = Number.isFinite(clientLatencyMs) ? `${Math.round(clientLatencyMs)} ms` : (query.latency_ms != null ? `${query.latency_ms} ms` : '—');
        cardState.el.querySelector('[data-query-latency]')?.replaceChildren(document.createTextNode(latencyDisplay));

        updateDebug(cardState, query.debug || {});

        const error = cardState.el.querySelector('[data-query-error]');
        if (error) {
            const message = query.debug?.last_error_message || query.error || '';
            error.textContent = message ? `[${query.debug?.last_error_code || 'QUERY_ERROR'}] ${message}` : '';
            error.classList.toggle('hidden', !message);
        }
    };

    const applyFailureBackoff = (cardState, error) => {
        const query = error?.context?.query;
        const hasRuntimeStatus = isRuntimeRunning(query?.runtime_status) !== null;
        if (hasRuntimeStatus) cardState.runtimeStatus = query.runtime_status;
        if (query && (hasRuntimeStatus || Object.hasOwn(defaultQueryStatusLabels, query.display_status))) {
            setStatusBadge(cardState, query.display_status);
            const checkedAt = getQueryCheckedAt(query);
            if (checkedAt) setQueryCheckedAt(cardState, checkedAt);
        }

        cardState.failCount += 1;
        if (hasRuntimeStatus) updateProcessStatus(cardState);
        if (hasRuntimeStatus || cardState.failCount >= 3) {
            updatePowerAvailability(cardState, 'unknown');
        }
        if (cardState.failCount >= 3) {
            cardState.nextDelay = cardState.failCount >= 5 ? backoffSteps[2] : backoffSteps[1];
        }
        errors.showAll(inlineError, error);
    };

    const pollCard = async (cardState) => {
        if (cardState.running) return;
        cardState.running = true;
        try {
            const startedAt = window.performance?.now ? window.performance.now() : Date.now();
            const payload = await apiClient.request(cardState.queryUrl);
            const finishedAt = window.performance?.now ? window.performance.now() : Date.now();
            const clientLatencyMs = Number(finishedAt - startedAt);
            applyQuery(cardState, payload.data?.query || {}, clientLatencyMs);
            cardState.failCount = 0;
            cardState.nextDelay = backoffSteps[0];
            errors.clearInline(inlineError);
        } catch (error) {
            applyFailureBackoff(cardState, error);
        } finally {
            cardState.running = false;
            cardState.timer = window.setTimeout(() => pollCard(cardState), cardState.nextDelay);
        }
    };

    const loadHealthDebug = async (cardState) => {
        if (!cardState.queryHealthUrl || cardState.healthLoaded) return;
        try {
            const payload = await apiClient.request(cardState.queryHealthUrl);
            updateDebug(cardState, payload.data?.query?.debug || {});
            cardState.healthLoaded = true;
        } catch (error) {
            errors.showAll(inlineError, error);
        }
    };

    const sendPower = async (cardState, action, button, announce = true) => {
        if (cardState.powerPending || button.disabled) return false;

        const oldLabel = button.textContent;
        cardState.powerPending = true;
        button.disabled = true;
        button.textContent = labels.powerWorking;
        try {
            const payload = await apiClient.request(cardState.powerUrl, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ action }),
            });
            if (announce) {
                errors.showToast({ message: `${labels.powerQueued}: ${action}`, error_code: 'OK', request_id: payload.request_id || '' }, 2000);
            }
            cardState.failCount = 0;
            cardState.nextDelay = backoffSteps[0];
            window.clearTimeout(cardState.timer);
            pollCard(cardState);
            return true;
        } catch (error) {
            errors.showAll(inlineError, error);
            return false;
        } finally {
            cardState.powerPending = false;
            button.disabled = false;
            button.textContent = oldLabel;
            if (isRuntimeRunning(cardState.runtimeStatus) !== null) {
                updatePowerAvailability(cardState, 'unknown');
            }
        }
    };

    const getRestartTargets = (selectedOnly) => cards.filter((cardState) => {
        const restartButton = getRestartButton(cardState.el);
        if (!restartButton || restartButton.disabled || cardState.powerPending) {
            return false;
        }
        if (!selectedOnly) {
            return true;
        }
        return Boolean(getRestartSelection(cardState)?.checked);
    });

    const sendBulkRestart = async (selectedOnly) => {
        if (bulkRunning) return;

        const targets = getRestartTargets(selectedOnly);
        if (targets.length === 0) {
            reportBulkRestart(selectedOnly ? labels.restartNoneSelected : labels.restartNoneAvailable);
            return;
        }

        bulkRunning = true;
        bulkButtons.forEach(button => { button.disabled = true; });
        reportBulkRestart(`${labels.restartBulkQueued} (${targets.length})`);
        let queued = 0;
        try {
            for (const cardState of targets) {
                const restartButton = getRestartButton(cardState.el);
                if (!restartButton || !await sendPower(cardState, 'restart', restartButton, false)) continue;
                queued++;
                const selector = getRestartSelection(cardState);
                if (selector) selector.checked = false;
            }
        } finally {
            bulkRunning = false;
            bulkButtons.forEach(button => { button.disabled = false; });
        }

        const failed = targets.length - queued;
        reportBulkRestart((failed ? labels.restartBulkFailed : labels.restartBulkFinished)
            .replace('%queued%', queued).replace('%failed%', failed));
    };

    cards.forEach((cardState, index) => {
        cardState.el.querySelectorAll('[data-power-action]').forEach((button) => {
            button.addEventListener('click', () => {
                if (!bulkRunning) sendPower(cardState, button.dataset.powerAction, button);
            });
        });

        const details = cardState.el.querySelector('[data-query-details]');
        if (details) {
            details.addEventListener('toggle', () => {
                if (details.open) {
                    loadHealthDebug(cardState);
                }
            });
        }

        const jitter = Math.floor(Math.random() * 1200) + (index * 150);
        cardState.timer = window.setTimeout(() => pollCard(cardState), jitter);
    });

    if (refreshButton) {
        refreshButton.addEventListener('click', () => {
            cards.forEach((cardState) => {
                cardState.failCount = 0;
                cardState.nextDelay = backoffSteps[0];
                window.clearTimeout(cardState.timer);
                pollCard(cardState);
            });
        });
    }

    if (restartSelectedButton) {
        restartSelectedButton.addEventListener('click', () => sendBulkRestart(true));
    }

    if (restartAllButton) {
        restartAllButton.addEventListener('click', () => sendBulkRestart(false));
    }
})();
