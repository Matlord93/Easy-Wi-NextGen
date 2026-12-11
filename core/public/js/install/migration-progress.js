(() => {
    const form = document.getElementById('migration-form');
    const panel = document.getElementById('migration-progress');
    if (!form || !panel || !window.ReadableStream || !window.TextDecoder) return;

    const contentType = 'application/x-ndjson';
    const status = panel.querySelector('[data-migration-status]');
    const progress = panel.querySelector('progress');
    const time = panel.querySelector('time');
    const next = panel.querySelector('[data-migration-continue]');
    const debug = panel.querySelector('[data-migration-debug]');
    const refresh = panel.querySelector('[data-migration-refresh]');
    const buttons = form.querySelectorAll('button');
    let running = false;

    form.addEventListener('submit', async (event) => {
        if (event.submitter?.value !== 'run_migrations') return;
        event.preventDefault();
        if (running) return;
        running = true;

        const fields = new FormData(form);
        fields.set('action', 'run_migrations');
        buttons.forEach((button) => { button.disabled = true; });
        panel.hidden = progress.hidden = false;
        next.hidden = debug.hidden = refresh.hidden = true;
        status.textContent = panel.dataset.starting;
        const start = performance.now();
        const updateClock = () => {
            const elapsed = Math.floor((performance.now() - start) / 1000);
            time.textContent = [Math.floor(elapsed / 60), elapsed % 60]
                .map((value) => String(value).padStart(2, '0')).join(':');
        };
        updateClock();
        const timer = setInterval(updateClock, 1000);

        let result;
        try {
            const response = await fetch(form.getAttribute('action'), {
                method: 'POST',
                headers: { Accept: contentType },
                body: fields,
            });
            if (!response.ok || !response.headers.get('Content-Type')?.startsWith(contentType) || !response.body) {
                throw new Error('Migration progress is unavailable');
            }

            const reader = response.body.getReader();
            const decoder = new TextDecoder();
            let pending = '';
            while (true) {
                const { done, value } = await reader.read();
                pending += decoder.decode(value, { stream: !done });
                const lines = pending.split('\n');
                pending = lines.pop();
                for (const line of lines) {
                    const update = JSON.parse(line);
                    switch (update.event) {
                        case 'starting':
                        case 'database':
                        case 'migrations':
                        case 'schema':
                        case 'templates':
                            status.textContent = panel.dataset[update.event];
                            break;
                        case 'version':
                            status.textContent = panel.dataset.version.replace('%version%', update.version);
                            break;
                        case 'complete':
                        case 'failed':
                        case 'busy':
                            result = update;
                            break;
                    }
                }
                if (done) break;
            }
        } catch {
            // Confirm the outcome before enabling another migration request after a disconnect.
        } finally {
            clearInterval(timer);
            updateClock();
            progress.hidden = true;
            running = false;
        }

        if (result?.event === 'complete') {
            status.textContent = panel.dataset.complete;
            next.hidden = false;
            form.remove();
        } else {
            status.textContent = result?.message ?? panel.dataset.disconnected;
            debug.hidden = !result?.debug;
            refresh.hidden = result?.event === 'failed';
            if (result?.event === 'failed') {
                buttons.forEach((button) => { button.disabled = false; });
            }
        }
    });
})();
