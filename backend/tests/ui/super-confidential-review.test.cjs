const test=require('node:test'),assert=require('node:assert/strict'),fs=require('node:fs'),vm=require('node:vm'),path=require('node:path');
const source=fs.readFileSync(path.resolve(__dirname,'../../../Super Admin/admin-management.js'),'utf8');
function setup(selected){
 const calls=[],messages=[];const c={document:{querySelectorAll:()=>selected},confidentialRequest:async(...args)=>calls.push(args),toast:message=>messages.push(message),escapeHtml:String,openConfidentialRequests:async()=>{}};vm.createContext(c);
 vm.runInContext(source.slice(source.indexOf('async function reviewConfidentialRequests('),source.indexOf('async function openConfidentialAssignment(')),c);return {c,calls,messages};
}
test('Super Admin can approve and deny pending requests or revoke active approvals',async()=>{
 for(const [decision,status] of [['Approved','Pending'],['Denied','Pending'],['Revoked','Approved']]){const {c,calls}=setup([{value:'request-1',dataset:{status}}]);await c.reviewConfidentialRequests(decision);assert.equal(calls.length,1);assert.equal(calls[0][2].decision,decision);}
});
test('mixed request statuses are rejected before making changes',async()=>{
 const {c,calls,messages}=setup([{value:'one',dataset:{status:'Pending'}},{value:'two',dataset:{status:'Approved'}}]);await c.reviewConfidentialRequests('Approved');assert.equal(calls.length,0);assert.match(messages[0],/only pending/);
});
test('approval sends the selected duration',async()=>{
 const {c,calls}=setup([{value:'request-1',dataset:{status:'Pending'}}]);
 c.document.getElementById=()=>({value:'45'});
 await c.reviewConfidentialRequests('Approved');
 assert.equal(calls[0][2].minutes,45);
});
test('invalid approval duration is rejected before making changes',async()=>{
 const {c,calls,messages}=setup([{value:'request-1',dataset:{status:'Pending'}}]);
 c.document.getElementById=id=>({value:id==='confApprovalMinutes'?'121':''});
 await c.reviewConfidentialRequests('Approved');assert.equal(calls.length,0);assert.match(messages[0],/between 5 and 120/);
});
test('a blocked approval shows one clear message and keeps the request open',async()=>{
 const {c,messages}=setup([{value:'request-1',dataset:{status:'Pending'}}]);let refreshed=false;
 c.confidentialRequest=async()=>{throw Error('This Admin has other existing case assignments. Review those assignments before restoring access.');};
 c.openConfidentialRequests=async()=>{refreshed=true;};
 await c.reviewConfidentialRequests('Approved');assert.equal(messages.length,1);assert.match(messages[0],/review.*existing case assignments/i);assert.equal(refreshed,false);
});
