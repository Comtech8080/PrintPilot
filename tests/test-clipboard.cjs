const fs = require('node:fs');
const vm = require('node:vm');
const assert = require('node:assert/strict');
const source = fs.readFileSync(__dirname + '/../app/public/assets/app.js', 'utf8');
async function scenario({blocked = false, failure = false, partial = false, operation = 'move'} = {}) {
    const map = new Map();
    const storage = {getItem: k => map.get(k), setItem: (k,v) => map.set(k,v), removeItem: k => map.delete(k)};
    let toast, refresh, request, status;
    const button = {};
    const context = {
        window: {localStorage: blocked ? {getItem(){throw Error('blocked')},setItem(){throw Error('blocked')},removeItem(){throw Error('blocked')}} : storage, sessionStorage: storage, addEventListener(){}, confirm:()=>true, location:{href:'http://test/'}},
        document: {querySelectorAll: () => [button]},
        clipboardKey:'clipboard', clipboardStatus:{}, libraryId:1, writable:true,
        currentPath:'Destination!', currentModelId:7, bulkForm:{},
        selectedValues:()=>['file:1','file:2'], closeContextMenus(){},
        showToast:(message)=>{toast=message;return {_dismissTimer:0,remove(){},classList:{contains:()=>true}}}, refreshCurrentFolder: value=>refresh=value,
        FormData: class {constructor(){this.values={}} set(k,v){this.values[k]=v}},
        fetch: async (_, options)=>{
            request=options.body.values;
            return {ok:!failure,json:async()=>({status:failure?'error':'ok',message:failure?'Paste failed':'Moved',errors:failure?['Permission denied']:partial?['file:2 failed']:[],successful_items:partial?['file:1']:['file:1','file:2']})};
        },
    };
    // Copy and Cut close open desktop menus.
    button.removeAttribute=()=>{};
    context.window.clearTimeout = () => {};
    vm.createContext(context);
    vm.runInContext(source.slice(source.indexOf('    const readClipboard ='),source.indexOf('    const refreshSelection =')) + source.slice(source.indexOf('    const writeClipboard ='),source.indexOf('    const showFolderProperties =')) + '\nthis.write=writeClipboard;this.paste=pasteClipboard;this.read=readClipboard;',context);
    context.write(operation);
    assert.match(toast,/Open the destination folder/);
    assert.equal(context.read().items.length,2);
    assert.equal(button.disabled,false);
    await context.paste();
    assert.equal(request.destination_path,'Destination!');
    assert.equal(request.destination_model_id,'7');
    assert.equal(request.operation,operation);
    if(failure){assert.match(toast,/Permission denied/);assert.equal(context.read().items.length,2);assert.equal(refresh,undefined)}
    else if(partial){assert.deepEqual(Array.from(context.read().items),['file:2']);assert.match(refresh.toast.message,/failed/)}
    else if(operation==='move') assert.equal(context.read(),null);
    else assert.equal(context.read().items.length,2);
}
(async()=>{
    await scenario(); await scenario({blocked:true}); await scenario({failure:true}); await scenario({partial:true}); await scenario({operation:'copy'});
    console.log('Clipboard tests passed: copy, move, storage fallback, failure retry, partial move, destination payload.');
})().catch(error=>{console.error(error);process.exit(1)});
