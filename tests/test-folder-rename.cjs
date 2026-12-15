const fs = require('node:fs');
const vm = require('node:vm');
const assert = require('node:assert/strict');
const source = fs.readFileSync(__dirname + '/../app/public/assets/app.js', 'utf8');
const start = source.indexOf("    renameForm?.addEventListener('submit'");
const end = source.indexOf("    fileManager.querySelectorAll('[data-toolbar-cut]')", start);
async function run(kind, response) {
    let handler, reloads = 0, closes = 0, message = '';
    const button = {disabled: false};
    const errorBox = {hidden: true, set textContent(value) {message = value;}};
    const item = {dataset: {itemKind: kind, itemName: 'Old'}, querySelector: () => null};
    const form = {elements: {new_name: {value: 'Hexagon Bins'}}, querySelector: () => button, addEventListener: (_, fn) => {handler = fn;}};
    vm.runInNewContext(source.slice(start, end), {
        renameForm: form, selectedItems: () => [item],
        renameDialog: {close: () => {closes++;}, querySelector: () => errorBox},
        FormData: class {constructor(value) {assert.equal(value, form);}},
        fetch: async (url, options) => {assert.equal(url, 'http://localhost/?page=browser'); assert.equal(options.headers.Accept, 'application/json'); return response;},
        inspectorTitle: null, activeItem: null, document: {createTextNode: value => value},
        persistNavigationState: () => {}, Error,
        window: {location: {href: 'http://localhost/?page=browser', reload: () => {reloads++;}}, alert: value => {message = value;}},
    });
    await handler({preventDefault() {}});
    assert.equal(button.disabled, false);
    return {item, reloads, closes, message};
}
(async () => {
    for (const kind of ['category', 'model', 'file']) {
        const result = await run(kind, {ok: true, json: async () => ({status: 'ok', name: 'Hexagon Bins'})});
        assert.equal(result.item.dataset.itemName, 'Hexagon Bins');
        assert.equal(result.reloads, kind === 'file' ? 0 : 1);
        assert.equal(result.closes, 1);
    }
    for (const message of ['Your session expired.', 'This folder already exists.']) {
        const result = await run('category', {ok: false, status: 422, json: async () => ({status: 'error', message})});
        assert.equal(result.message, message); assert.equal(result.closes, 0); assert.equal(result.reloads, 0);
        assert.equal(result.item.dataset.itemName, 'Old');
    }
    const html = await run('category', {ok: true, json: async () => {throw new SyntaxError('Unexpected token <');}});
    assert.match(html.message, /unexpected response.*check the folder name/); assert.equal(html.closes, 0);
    console.log('Rename tests passed: folders, model folders, files, server errors, and HTML responses.');
})().catch(error => {console.error(error); process.exit(1);});
