const assert = require('assert');
const fs = require('fs');
const vm = require('vm');
const source = fs.readFileSync(require.resolve('../../public/js/gameserver-files-app.js'), 'utf8');

(() => {
    assert.ok(source.includes('#gameserver-files-app'), 'files mount selector missing');
    assert.ok(source.includes('apiClient.request'), 'files app must use shared api client');
    assert.ok(source.includes('errors.showAll'), 'files app must show inline+toast errors');
    assert.ok(source.includes('MOUNT_CONFIG_MISSING'), 'files app should fail loudly on bad mount');
    assert.ok(source.includes("data-action=\"edit\""), 'files app should render edit action for editable files');
    assert.ok(source.includes('filesContentUrl'), 'files app should use content endpoint');
    assert.ok(source.includes('errors.showAll(editorErrorEl'), 'files app should show editor error UI on failed save');
})();

async function testFileListingWithOptionalSftp(useSftp) {
    const node = () => ({ addEventListener() {} });
    const widgets = {
        'gf-list': node(),
        'gf-cwd': node(),
        'gf-breadcrumbs': node(),
    };
    const dataset = {
        filesHealthUrl: '/files/health', filesListUrl: '/files/list', filesUploadUrl: '/files/upload',
        filesDownloadUrl: '/files/download', filesMkdirUrl: '/files/mkdir', filesRenameUrl: '/files/rename',
        filesDeleteUrl: '/files/delete', filesContentUrl: '/files/content',
    };
    if (useSftp) {
        Object.assign(dataset, { urlAccessHealth: '/sftp', urlAccessReveal: '/sftp/reveal', urlAccessReset: '/sftp/reset' });
        widgets['gf-access-meta'] = node();
    }

    const requests = [];
    vm.runInNewContext(source, {
        URLSearchParams,
        document: { getElementById: id => widgets[id] || null, querySelectorAll: () => [] },
        window: { location: { search: '' }, EasyWiGameserver: {
            domMount: {
                mount: () => ({ dataset }),
                requiredDataset(element, fields) {
                    return { missing: fields.filter(field => !element.dataset[field]) };
                },
            },
            apiClient: { async request(url) {
                requests.push(url);
                if (url.startsWith('/files/list?')) return { data: { files: [{ name: 'server.cfg' }] } };
                if (url === '/sftp') return { data: { credential: { host: 'game.example.test' } } };
                return { ok: true };
            } },
            errors: { clearInline() {}, showAll(_, error) { throw error; } },
        } },
    });

    await new Promise(resolve => setImmediate(resolve));
    assert.match(widgets['gf-list'].innerHTML, /server\.cfg/);
    assert.deepEqual(requests, ['/files/health', '/files/list?path=&limit=1000&offset=0', ...(useSftp ? ['/sftp'] : [])]);
    if (useSftp) assert.match(widgets['gf-access-meta'].innerHTML, /game\.example\.test/);
}

Promise.all([testFileListingWithOptionalSftp(false), testFileListingWithOptionalSftp(true)]).then(() => {
    console.log('gameserver-files-app smoke test passed');
}).catch(error => {
    console.error(error);
    process.exitCode = 1;
});
