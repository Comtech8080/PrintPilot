const fs = require('node:fs');
const vm = require('node:vm');
const assert = require('node:assert/strict');
const source = fs.readFileSync(__dirname + '/../app/public/assets/app.js', 'utf8');
const start = source.indexOf('    const newFolderForm =');
const end = source.indexOf('    const backgroundContextMenu =', start);
async function run(ok, message) {
    let handler, focused = false, saved = false, reloaded = false;
    const input = { value: '! To Print', removeAttribute() {}, setAttribute() {}, focus() { focused = true; } };
    const error = {hidden: true};
    const button = {disabled: false};
    const form = {elements: {namedItem: () => input}, querySelector: s => s === '#new-folder-error' ? error : button, addEventListener: (_, fn) => handler = fn};
    vm.runInNewContext(source.slice(start, end), {
        newFolderDialog: {querySelector: () => form},
        FormData: class {}, fetch: async () => ({ok, json: async () => ({status: ok ? 'ok' : 'error', message})}),
        persistNavigationState: () => { saved = true; },
        window: {location: {href: 'http://localhost/', reload: () => { reloaded = true; }}},
    });
    await handler({preventDefault() {}});
    assert.equal(button.disabled, false);
    assert.equal(input.value, '! To Print');
    assert.equal(reloaded, ok);
    assert.equal(saved, ok);
    if (!ok) { assert.equal(error.hidden, false); assert.equal(error.textContent, message); assert.equal(focused, true); }
}
(async () => {
    for (const message of ['Please enter a folder name.', 'A folder with this name already exists.', 'This folder name is reserved and cannot be used.']) await run(false, message);
    await run(true);
    console.log('Folder dialog tests passed.');
})().catch(e => { console.error(e); process.exit(1); });
