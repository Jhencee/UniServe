const test=require('node:test'),assert=require('node:assert/strict'),fs=require('node:fs'),vm=require('node:vm'),path=require('node:path');
const source=fs.readFileSync(path.resolve(__dirname,'../../../Admin/admin.js'),'utf8');
// The Admin transaction dialog must collect the immediate supervisor's written approval for a disapproval (IRR Rule VII §4).
function setup(){
 const requests=[],toasts=[];let modal=null;
 const el=(value='')=>({value,innerHTML:'',hidden:false,checked:false,placeholder:'',disabled:false,listeners:{},addEventListener(type,fn){this.listeners[type]=fn;}});
 const elements={requestStatusChoice:el('Under Review'),requestStatusReason:el(''),requestFulfillmentField:el(),requestFulfillmentConfirm:el(),requestSupervisorApprovalFields:el(),requestSupervisorId:el(''),requestSupervisorApprovalReference:el(''),modalBtn1:el()};
 const c={window:{UniServeLifecycleIntegration:true},escapeHtml:String,toast:(m,k)=>toasts.push([m,k]),closeModal(){},renderTxnTable(){},openTxnDetail(){},
  loadDB:()=>({transactions:[{id:'T1',requestStatusRevision:3}]}),document:{getElementById:id=>elements[id]||null},
  openModal:(title,html,buttons)=>{modal={title,html,buttons};},
  SharedAppointments:{request:async(url,method,body)=>{requests.push([url,method,body]);if(url==='/arta-authorities/immediate-supervisors')return {supervisors:[{id:'sup-1',full_name:'Head of OSS',arta_authority_designation:'OSS Head'}]};return {};},reloadRecords:async()=>{}}};
 vm.createContext(c);
 vm.runInContext(source.slice(source.indexOf('function editServiceRequestStatus('),source.indexOf('function reconcileDigitalDelivery(')),c);
 return {c,elements,requests,toasts,get modal(){return modal;}};
}
test('supervisor approval fields appear only for a disapproval and list designated supervisors',async()=>{
 const s=setup();await s.c.editServiceRequestStatus('T1');
 assert.match(s.modal.html,/Immediate supervisor/);await new Promise(resolve=>setImmediate(resolve));
 assert.match(s.elements.requestSupervisorId.innerHTML,/Head of OSS \(OSS Head\)/);assert.ok(s.requests.some(r=>r[0]==='/arta-authorities/immediate-supervisors'));
 assert.equal(s.elements.requestSupervisorApprovalFields.hidden,true);
 s.elements.requestStatusChoice.value='Declined';s.elements.requestStatusChoice.listeners.change();
 assert.equal(s.elements.requestSupervisorApprovalFields.hidden,false);
});
test('a disapproval is not sent without the supervisor and the written approval reference',async()=>{
 const s=setup();await s.c.editServiceRequestStatus('T1');
 s.elements.requestStatusChoice.value='Declined';s.elements.requestStatusReason.value='Not enrolled this term';
 const save=s.modal.buttons.find(b=>b.label==='Save');
 await save.action();
 assert.equal(s.requests.filter(r=>r[0].includes('/request-status')).length,0);assert.match(s.toasts.at(-1)[0],/immediate supervisor/);
 s.elements.requestSupervisorId.value='sup-1';s.elements.requestSupervisorApprovalReference.value='Memo 2026-118';
 await save.action();
 const sent=s.requests.find(r=>r[0]==='/service-records/T1/request-status');
 assert.deepEqual(JSON.parse(JSON.stringify(sent[2])),{status:'Declined',reason:'Not enrolled this term',revision:3,supervisorId:'sup-1',supervisorApprovalReference:'Memo 2026-118'});
});
test('other status changes do not send supervisor fields',async()=>{
 const s=setup();await s.c.editServiceRequestStatus('T1');
 s.elements.requestStatusChoice.value='Under Review';
 await s.modal.buttons.find(b=>b.label==='Save').action();
 const sent=s.requests.find(r=>r[0]==='/service-records/T1/request-status');
 assert.deepEqual(JSON.parse(JSON.stringify(sent[2])),{status:'Under Review',reason:'',revision:3});
});
