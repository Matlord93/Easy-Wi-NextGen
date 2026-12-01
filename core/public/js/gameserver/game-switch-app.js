(function () {
    const ns = window.EasyWiGameserver || {};
    if (!ns.domMount || !ns.apiClient || !ns.errors) return;
    const root = ns.domMount.mount('#gameserver-game-switch');
    if (!root) return;

    const select = document.getElementById('gs-game-switch-option');
    const confirm = document.getElementById('gs-game-switch-confirm');
    const button = document.getElementById('gs-game-switch-submit');
    const status = document.getElementById('gs-game-switch-status');
    const errorBox = document.getElementById('gs-game-switch-error');
    if (!select || !confirm || !button || !status || !errorBox) return;
    const label = (key, fallback) => root.dataset[key] || fallback;
    const required = ns.domMount.requiredDataset(root, ['urlOptions', 'urlSwitch', 'csrfToken']);
    if (!required.ok) {
        ns.errors.showAll(errorBox, { message: `Game switch mount misconfigured: missing ${required.missing.join(', ')}`, error_code: 'MOUNT_CONFIG_MISSING' });
        return;
    }

    let games = [];
    let available = false;
    let busy = false;
    let queued = false;
    const selectedGame = () => games.find((game) => String(game.id) === select.value);
    const updateControls = () => {
        select.disabled = busy || queued || !available || games.length === 0;
        confirm.disabled = select.disabled;
        button.disabled = select.disabled || !selectedGame() || !confirm.checked;
        button.textContent = busy ? label('labelStarting', 'Starting…') : label('labelStart', 'Switch game');
    };
    const showPlaceholder = (text) => {
        select.replaceChildren();
        const option = document.createElement('option');
        option.value = '';
        option.textContent = text;
        select.appendChild(option);
    };
    const load = async () => {
        try {
            const payload = await ns.apiClient.request(root.dataset.urlOptions);
            const data = payload.data || {};
            available = data.available === true;
            games = Array.isArray(data.games) ? data.games.filter((game) => game && Number.isSafeInteger(game.id) && game.id > 0 && typeof game.name === 'string' && game.current === false) : [];
            showPlaceholder(label('labelNoOptions', 'No other games available.'));
            if (available && games.length) {
                select.replaceChildren();
                games.forEach((game) => {
                    const option = document.createElement('option');
                    option.value = String(game.id);
                    option.textContent = game.name;
                    select.appendChild(option);
                });
            }
            status.textContent = typeof data.message === 'string' && data.message ? data.message : (!available ? label('labelUnavailable', 'Game switching is unavailable.') : (!games.length ? label('labelNoOptions', 'No other games available.') : ''));
            updateControls();
        } catch (error) {
            available = false;
            showPlaceholder(label('labelLoadingFailed', 'Loading failed'));
            ns.errors.showAll(errorBox, error);
            updateControls();
        }
    };
    const submit = async () => {
        const game = selectedGame();
        if (busy || queued || !available || !game) return;
        if (!confirm.checked) {
            ns.errors.showAll(errorBox, { message: label('labelConfirmRequired', 'Please explicitly acknowledge the irreversible deletion of all game files, saves, configurations and plugins, and the downtime.'), error_code: 'INVALID_INPUT' });
            return;
        }
        busy = true;
        ns.errors.clearInline(errorBox);
        updateControls();
        try {
            const payload = await ns.apiClient.request(root.dataset.urlSwitch, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ template_id: game.id, confirm: true, csrf_token: root.dataset.csrfToken }),
            });
            queued = true;
            const jobId = payload.data?.job_id;
            status.textContent = typeof jobId === 'string' && jobId ? label('labelJobQueued', 'Job #%id% queued').replace('%id%', jobId) : label('labelQueued', 'Game switch queued.');
        } catch (error) {
            ns.errors.showAll(errorBox, error);
        } finally {
            busy = false;
            updateControls();
        }
    };
    select.addEventListener('change', () => {
        confirm.checked = false;
        ns.errors.clearInline(errorBox);
        updateControls();
    });
    confirm.addEventListener('change', updateControls);
    button.addEventListener('click', submit);
    updateControls();
    load();
})();
