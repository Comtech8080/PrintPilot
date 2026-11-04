const fs=require('node:fs'),vm=require('node:vm'),assert=require('node:assert/strict');
class Element {
 constructor(){this.children=[];this.style={setProperty(){}};this.classList={toggle(){}};}
 append(...nodes){this.children.push(...nodes);}
 setAttribute(){}
}
const context={document:{createElement:()=>new Element()}};vm.createContext(context);
const s=fs.readFileSync(__dirname+'/../app/public/assets/app.js','utf8');
vm.runInContext(s.slice(s.indexOf('function formatStorageCapacity('),s.indexOf('function renderSystemDashboard(')),context);
function text(n){return [n.textContent||'',...n.children.map(text)].join(' ');}
const properties={files:5,folders:2,size:1000,direct_size:250,direct_files:2,allocated:4096,disk_total:10000,disk_used:4000,disk_free:6000};
let folder=text(context.renderFolderStorageProperties({library:'Test',path:'Parent/Child',properties}));
for(const label of ['This folder · 2 files','Subfolders · 3 files','250 B','750 B','5 files','2 subfolders'])assert.ok(folder.includes(label),label);
assert.ok(!folder.includes('Drive storage')&&!folder.includes('Free'));
const root=text(context.renderFolderStorageProperties({library:'Test',path:'/',properties}));
assert.ok(root.includes('Library storage')&&root.includes('Free')&&root.includes('6 KB'));
folder=text(context.renderFolderStorageProperties({path:'Empty',properties:{files:0,folders:0,size:0,direct_size:0,direct_files:0}}));
assert.ok(!folder.includes('NaN')&&folder.includes('0 B'));
console.log('Folder charts: direct/nested counts and bytes, root-only drive space, empty folder passed.');

assert.ok(!root.includes('4 KB'));
const system=text(context.renderFolderStorageProperties({scope:'system',path:'',properties}));
assert.ok(system.includes('Drive storage') && system.includes('4 KB'));
const example=text(context.renderFolderStorageProperties({path:'/',properties:{...properties,size:1840000,disk_used:176430000000,disk_total:3240000000000,disk_free:3070000000000}}));
assert.ok(example.includes('1.84 MB') && !example.includes('176.43 GB') && example.includes('<0.1%'));
