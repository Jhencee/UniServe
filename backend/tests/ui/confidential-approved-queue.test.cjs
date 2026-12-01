const test=require('node:test'),assert=require('node:assert/strict'),fs=require('node:fs'),vm=require('node:vm'),path=require('node:path');
test('an approved queue request unlocks its case and opens the queue',async()=>{
 const source=fs.readFileSync(path.resolve(__dirname,'../../../Admin/confidential-access.js'),'utf8');
 const calls=[];const c={window:{},accessData:{requests:[{id:'request',case_id:'queue:Q1',code:'VIS-123456'}]},requireConfUnlock:async(record,done,scope)=>{calls.push([record.id,scope]);await done();},navigate:async page=>calls.push(page),toast:message=>{throw Error(message);},escapeHtml:String};
 vm.createContext(c);vm.runInContext(source.slice(source.indexOf('  window.openRequestRecord='),source.indexOf('  window.isAssignedConfidentialRecord=')),c);
 await c.window.openRequestRecord('request','view');assert.deepEqual(calls,[['queue:Q1','view'],'queue']);
});
test('an approved appointment request unlocks and opens the exact appointment',async()=>{
 const source=fs.readFileSync(path.resolve(__dirname,'../../../Admin/confidential-access.js'),'utf8');
 const calls=[];const c={window:{},state_view:'appointments',accessData:{requests:[{id:'request',case_id:'appointment:A1',code:'VIS-123456'}]},requireConfUnlock:async(record,done,scope)=>{calls.push(['unlock',record.id,scope]);await done();},navigate:async page=>calls.push(['navigate',page]),SharedAppointments:{request:async url=>{calls.push(['fetch',url]);return {appointment:{id:'A1'}};},cache:result=>calls.push(['cache',result.appointment.id])},openApptDetail:async(...args)=>calls.push(['open',...args]),toast:message=>{throw Error(message);},escapeHtml:String};
 vm.createContext(c);vm.runInContext(source.slice(source.indexOf('  window.openRequestRecord='),source.indexOf('  window.isAssignedConfidentialRecord=')),c);
 await c.window.openRequestRecord('request','view');
 assert.deepEqual(calls,[['unlock','appointment:A1','view'],['navigate','appointments'],['fetch','/appointments/visit/A1'],['cache','A1'],['open','A1',false,true]]);
});
