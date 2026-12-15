const test=require('node:test'),assert=require('node:assert/strict'),fs=require('node:fs'),vm=require('node:vm'),path=require('node:path');
const source=fs.readFileSync(path.resolve(__dirname,'../../../shared/appointment-api.js'),'utf8');
// A shared OSS device: the tab still holds the previous visitor's pass when the next visitor verifies a different email.
function setup(afterVerify){
 const calls=[],toasts=[],navigations=[];let verified=null,first=true;
 const c={myActiveQueueId:'previous-queue',visitStep:'ticket',visitorView:'visit',persisted:0,
  persistSession(){c.persisted++;},renderQueueTicket(){navigations.push('ticket');},showPassModalReadonly(){},loadDB:()=>({appointments:[]}),
  toast:(message,kind)=>toasts.push([message,kind]),navigateVisitor:view=>navigations.push(view),
  cache:value=>value,verify:callback=>{verified=callback;},
  request:async path=>{calls.push(path);if(first){first=false;throw Object.assign(Error('Verify your email.'),{status:401});}return afterVerify(path);}};
 vm.createContext(c);
 const start=source.indexOf('  async function visitorRequest('),end=source.indexOf('  async function ensureEmail(');
 vm.runInContext(source.slice(start,end)+'\nthis.visitorRequest=visitorRequest;',c);
 return {c,calls,toasts,navigations,runVerified:()=>verified()};
}
test('a pass that belongs to another verified email is closed instead of blocking the new visitor',async()=>{
 const {c,calls,toasts,navigations,runVerified}=setup(()=>{throw Object.assign(Error('Verify the email for this visit.'),{status:403});});
 assert.equal(await c.visitorRequest('/visits/VIS-111111'),null);
 await runVerified();
 assert.deepEqual(calls,['/visits/VIS-111111','/visits/VIS-111111']);
 assert.equal(c.myActiveQueueId,null);assert.equal(c.visitStep,'pick');assert.ok(c.persisted>0);
 assert.match(toasts[0][0],/belongs to another email/);assert.deepEqual(navigations,['visit']);
});
test('the visitor own pass still opens after verification',async()=>{
 const {c,toasts,navigations,runVerified}=setup(()=>({queue:{id:'own-queue'}}));
 await c.visitorRequest('/visits/VIS-222222');await runVerified();
 assert.equal(c.myActiveQueueId,'own-queue');assert.deepEqual(navigations,['ticket']);assert.deepEqual(toasts,[]);
});
test('other refusals are not hidden',async()=>{
 const {c,runVerified}=setup(()=>{throw Object.assign(Error('Server error'),{status:500});});
 await c.visitorRequest('/visits/VIS-333333');
 await assert.rejects(runVerified(),/Server error/);
 assert.equal(c.myActiveQueueId,'previous-queue');
});
