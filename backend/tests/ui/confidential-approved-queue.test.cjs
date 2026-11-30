const test=require('node:test'),assert=require('node:assert/strict'),fs=require('node:fs'),vm=require('node:vm'),path=require('node:path');
test('an approved queue request unlocks its case and opens the queue',async()=>{
 const source=fs.readFileSync(path.resolve(__dirname,'../../../Admin/confidential-access.js'),'utf8');
 const calls=[];const c={window:{},accessData:{requests:[{id:'request',case_id:'queue:Q1',code:'VIS-123456'}]},requireConfUnlock:async(record,done,scope)=>{calls.push([record.id,scope]);await done();},navigate:async page=>calls.push(page),toast:message=>{throw Error(message);},escapeHtml:String};
 vm.createContext(c);vm.runInContext(source.slice(source.indexOf('  window.openRequestRecord='),source.indexOf('  window.isAssignedConfidentialRecord=')),c);
 await c.window.openRequestRecord('request','view');assert.deepEqual(calls,[['queue:Q1','view'],'queue']);
});
