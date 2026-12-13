const test=require('node:test'),assert=require('node:assert/strict'),fs=require('node:fs'),vm=require('node:vm'),path=require('node:path');
// Real UniServeUX helpers; tests replace only network calls, modals and the page's local record cache.
const {realUniServeUX,realUiGlobals}=require('./support/ux.cjs');
const source=fs.readFileSync(path.resolve(__dirname,'../../../Admin/admin.js'),'utf8');
test('receipt evidence uses the actual Philippine time, record revision and supporting reference',async()=>{
 let buttons,html,body;const fields={artaReceiptKind:{value:'payment'},artaReceiptTime:{value:'2026-10-13T10:30'},artaReceiptEvidence:{value:'Receipt number 12345'}};const r={id:'t',artaEvidenceRevision:2,artaSnapshot:{paymentRequirement:'required'},artaEvidenceHistory:[],transferRevision:0};
 const c={UniServeUX:realUniServeUX(),loadDB:()=>({transactions:[r]}),openModal:(title,content,actions)=>{html=content;buttons=actions},document:{getElementById:id=>fields[id]},SharedAppointments:{request:async(path,method,data)=>{body=data},reloadRecords:async()=>{}},closeModal(){},renderTxnTable(){},toast(){},escapeHtml:String,Date};vm.createContext(c);vm.runInContext(source.slice(source.indexOf('function recordArtaReceipt('),source.indexOf('function editServiceRequestStatus(')),c);c.recordArtaReceipt('t');assert.match(html,/Payment received/);await buttons[1].action();assert.equal(body.eventAt,'2026-10-13T02:30:00.000Z');assert.equal(body.revision,2);assert.equal(body.evidence,'Receipt number 12345');
 r.artaSnapshot.paymentRequirement='not_required';c.recordArtaReceipt('t');assert.doesNotMatch(html,/Payment received/);
});
test('pre-record receipt action loads canonical evidence and submits its revision',async()=>{
 let buttons,posted;const fields={canonicalReceiptKind:{value:'requirements'},canonicalReceiptTime:{value:'2026-10-13T10:30'},canonicalReceiptEvidence:{value:'Counter ledger reference 123'}};
 const c={get window(){return c;},...realUiGlobals(),loadDB:()=>({services:[],transactions:[]}),SharedAppointments:{request:async(path,method,data)=>{if(!method)return {history:[],revision:4,paymentRequirement:'unverified'};posted={path,method,data};}},openModal:(title,html,actions)=>{buttons=actions},document:{getElementById:id=>fields[id],querySelector:()=>null,querySelectorAll:()=>[]},toast(){},escapeHtml:String,fmtDateTime:String,closeModal(){},Date};
 vm.createContext(c);vm.runInContext(source.slice(source.indexOf('async function recordCanonicalReceipt('),source.indexOf('function editServiceRequestStatus(')),c);
 await c.recordCanonicalReceipt('queue','Q123');await buttons[1].action();assert.equal(posted.path,'/receipt-evidence/queue/Q123');assert.equal(posted.data.revision,4);assert.equal(posted.data.eventAt,'2026-10-13T02:30:00.000Z');
});
test('legacy receipt reconciliation is explicit and retains the current revision',async()=>{
 let buttons,body,reads=0;const c={UniServeUX:realUniServeUX(),loadDB:()=>({services:[],transactions:[]}),SharedAppointments:{request:async(path,method,data)=>{if(method==='POST'){body={path,data};return {};}return {legacyPending:reads++===0,history:[],revision:5,paymentRequirement:'unverified'};}},openModal:(title,html,actions)=>{buttons=actions},toast(){},escapeHtml:String,fmtDateTime:String,closeModal(){},Date};
 vm.createContext(c);vm.runInContext(source.slice(source.indexOf('async function recordCanonicalReceipt('),source.indexOf('function editServiceRequestStatus(')),c);
 await c.recordCanonicalReceipt('transaction','T1');await buttons[1].action();assert.equal(body.path,'/receipt-evidence/transaction/T1/reconcile');assert.equal(body.data.revision,5);
});
