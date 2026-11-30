const test=require('node:test'),assert=require('node:assert/strict'),fs=require('node:fs'),vm=require('node:vm'),path=require('node:path');
const source=fs.readFileSync(path.resolve(__dirname,'../../../Admin/confidential-access.js'),'utf8');
test('queue unlock does not offer an access request when permission is missing',async()=>{
 let requested=false,message='';
 const c={window:{},api:async()=>{const error=Error('Forbidden');error.status=403;throw error;},requestConfidentialAccess:()=>{requested=true;},toast:value=>{message=value;},escapeHtml:String};
 vm.createContext(c);vm.runInContext(source.slice(source.indexOf('  window.requireConfUnlock ='),source.indexOf('  api().then(data=>')),c);
 await c.window.requireConfUnlock({id:'queue:Q1',code:'VIS-1'},()=>{},'view',false);
 assert.equal(requested,false);assert.match(message,/Super Admin to assign/);
 await c.window.requireConfUnlock({id:'appointment:A1',code:'APT-1'},()=>{},'view');assert.equal(requested,true);
});
