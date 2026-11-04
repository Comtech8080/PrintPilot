const fs=require('node:fs'),vm=require('node:vm'),assert=require('node:assert/strict');
const s=fs.readFileSync(__dirname+'/../app/public/assets/app.js','utf8');
const context={};vm.createContext(context);vm.runInContext(s.slice(s.indexOf('function formatStorageCapacity('),s.indexOf('function renderSystemDashboard(')),context);
for(const [value,expected] of [[0,'0 B'],[1000,'1 KB'],[1e6,'1 MB'],[1e9,'1 GB'],[1e12,'1 TB'],[1e15,'1 PB'],[3242363822080,'3.24 TB'],[null,'Unavailable'],[-1,'Unavailable'],[Infinity,'Unavailable']]) assert.equal(context.formatStorageCapacity(value),expected);
console.log('Storage capacity units and unavailable-value tests passed.');
