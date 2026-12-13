const test=require('node:test'),assert=require('node:assert/strict'),fs=require('node:fs'),path=require('node:path'),vm=require('node:vm');
const source=fs.readFileSync(path.resolve(__dirname,'../../../Admin/confidential-access.js'),'utf8');

function setup(){
 const calls=[],messages=[],c={window:{},escapeHtml:String,toast:message=>messages.push(message),openFilePickerForRecord:record=>calls.push(record)};
 vm.createContext(c);
 vm.runInContext(source.slice(source.indexOf('  window.requestConfidentialFileAccess ='),source.indexOf('  window.isAssignedConfidentialRecord =')),c);
 return {c,calls,messages};
}

test('file approval does not grant confidential queue edit or transaction actions',async()=>{
 const {c,calls,messages}=setup();
 await c.window.requestConfidentialFileAccess({id:'queue:Q1'},()=>assert.fail('No transaction action may run'),'edit',true);
 assert.equal(calls.length,0);assert.match(messages[0],/does not grant access to transaction actions/);
});

test('a visitor file access request opens the file picker without unlocking a queue record',async()=>{
 const {c,calls}=setup();await c.window.requestConfidentialFileAccess({id:'queue:Q1'},()=>assert.fail('No case detail callback is permitted'),'view',true);
 assert.deepEqual(calls,[{id:'queue:Q1'}]);
 assert.doesNotMatch(source,/window\.requireConfUnlock\s*=/);
});
