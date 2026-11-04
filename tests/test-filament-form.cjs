const fs=require('node:fs'), vm=require('node:vm'), assert=require('node:assert/strict');
const source=fs.readFileSync(__dirname+'/../app/public/assets/app.js','utf8');
const code=source.slice(source.indexOf("document.querySelectorAll('[data-filament-usage-form]')"),source.indexOf('// Load only visible rows,'));
async function run(ok){
 let handler, sent; const button={disabled:false},status={},label={textContent:'Automatic'};
 const form={action:'filament-usage.php?id=12',addEventListener:(_,fn)=>handler=fn,querySelector:s=>s==='[type="submit"]'?button:status,closest:()=>({querySelector:()=>label})};
 vm.runInNewContext(code,{document:{querySelectorAll:s=>s==='[data-filament-usage-form]'?[form]:[]},FormData:class{constructor(f){assert.equal(f,form)}},fetch:async(url,options)=>{sent={url,options};return{ok,json:async()=>ok?{status:'ok',label:'25.00 g — Manual estimate'}:{status:'error',message:'Enter a valid weight'}}}});
 await handler({preventDefault(){}});
 assert.equal(sent.url,form.action);assert.equal(sent.options.method,'POST');assert.equal(button.disabled,false);
 if(ok){assert.equal(label.textContent,'25.00 g — Manual estimate');assert.equal(status.textContent,'Filament estimate saved.')}
 else{assert.equal(label.textContent,'Automatic');assert.equal(status.textContent,'Enter a valid weight')}
}
(async()=>{await run(true);await run(false);console.log('Filament form save and error tests passed.');})().catch(e=>{console.error(e);process.exit(1)});
