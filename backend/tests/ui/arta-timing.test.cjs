const test=require('node:test'),assert=require('node:assert/strict'),fs=require('node:fs'),vm=require('node:vm'),path=require('node:path');
// Real UniServeUX helpers and real app helper functions; tests replace only network calls and modals.
const {realUniServeUX,functionSource}=require('./support/ux.cjs');
const source=fs.readFileSync(path.resolve(__dirname,'../../../shared/arta-timing.js'),'utf8');
function timing(){const c={window:{},Date};vm.createContext(c);vm.runInContext(source,c);return c.window.ArtaTiming;}
test('timing display keeps original overdue visible alongside a corrected deadline',()=>{
 const html=timing().render({status:'calculated',classification:'Simple',processingTime:1,processingUnit:'Working Days',originalDeadline:'2026-10-13T09:00:00Z',correctedDeadline:'2026-10-14T09:00:00Z',originalOverdue:true,originalOverdueWorkingSeconds:3600,overdue:false,elapsedWorkingSeconds:3600,remainingWorkingSeconds:7200,overdueWorkingSeconds:0});
 assert.match(html,/Within Deadline/);assert.match(html,/Original deadline/);assert.match(html,/Corrected deadline/);assert.match(html,/Original deadline overdue/);assert.match(html,/1h 0m/);
});
test('timing display reports completion and review without presenting them as visit status',()=>{
 const t=timing();assert.match(t.render({status:'calculated',completedAt:'2026-10-14T09:00:00Z',overdue:true}),/Completed Beyond Deadline/);assert.match(t.render({status:'review_required',reason:'Evidence <disputed>'}),/For Verification/);assert.match(t.render({status:'review_required',reason:'Evidence <disputed>'}),/Evidence &lt;disputed&gt;/);assert.match(t.render({status:'unavailable',reason:'Calendar unverified'}),/Calendar unverified/);
});
test('terminal requests show their stopped time without presenting a remaining clock or service completion',()=>{
 const html=timing().render({status:'calculated',timingStopped:true,terminalStatus:'Cancelled',terminalAt:'2026-10-14T10:00:00+08:00',completedAt:null,overdue:true,remainingWorkingSeconds:3600,elapsedWorkingSeconds:28800,overdueWorkingSeconds:3600});
 assert.match(html,/Transaction ended/);assert.match(html,/Cancelled/);assert.match(html,/Elapsed working time/);assert.match(html,/Overdue working time/);assert.doesNotMatch(html,/Remaining working time/);assert.doesNotMatch(html,/Date completed/);assert.doesNotMatch(html,/Completed Beyond Deadline/);
});
test('monitor states are distinct from transaction status and show overdue working time',()=>{
 const t=timing();assert.equal(t.label('approaching'),'Approaching Deadline');assert.equal(t.label('due_today'),'Due Today');assert.equal(t.label('review_required'),'For Verification');assert.equal(t.duration(3660),'1h 1m');assert.match(t.render({status:'calculated',monitorState:'due_today'}),/Due Today/);assert.equal(t.extensionLabel({decision:'approve',effective:false,noticeStatus:'sent'}),'Awaiting Acknowledgment');assert.equal(t.extensionLabel({decision:'approve',effective:true},'review_required'),'For Verification');
});
test('processing information displays the extended deadline alongside the original',()=>{
 const html=timing().render({status:'calculated',originalDeadline:'2026-10-13T09:00:00Z',extendedDeadline:'2026-10-14T09:00:00Z',originalOverdue:true,originalOverdueWorkingSeconds:3600,overdue:false});assert.match(html,/Original deadline/);assert.match(html,/Extended deadline/);assert.match(html,/Original deadline overdue/);assert.match(html,/Within Deadline/);
});
test('Super Admin transaction filter displays overdue working time without changing request status',()=>{
 const superCode=fs.readFileSync(path.resolve(__dirname,'../../../Super Admin/personnel-transactions.js'),'utf8');const fields={transactionSourceFilter:{value:'all'},assignmentFilter:{value:'all'},superArtaFilter:{value:'overdue'},assignmentRows:{innerHTML:''}};
 const c={document:{getElementById:id=>fields[id],querySelector:()=>null,querySelectorAll:()=>[]},escapeHtml:String,ArtaTiming:timing(),UniServeUX:realUniServeUX()};c.window=c;vm.createContext(c);vm.runInContext(functionSource(fs.readFileSync(path.resolve(__dirname,'../../../Super Admin/super-admin.js'),'utf8'),'icon')+'\n'+superCode+'\npersonnelTransactions=[{key:"appointment:A1",kind:"queue",id:"Q1",reference:"VIS-1",service:"Service",source:"Appointment",transactionStatus:"In Progress",history:[]},{key:"queue:Q2",kind:"queue",id:"Q2",reference:"VIS-2",service:"Service",source:"Walk-in",transactionStatus:"Pending",history:[]}];superArtaMonitor=[{key:"appointment:A1",kind:"appointment",id:"A1",state:"overdue",timing:{overdueWorkingSeconds:3660}},{key:"queue:Q2",kind:"queue",id:"Q2",state:"due_today",timing:{}}];renderPersonnelRows();',c);
 assert.match(fields.assignmentRows.innerHTML,/VIS-1/);assert.doesNotMatch(fields.assignmentRows.innerHTML,/VIS-2/);assert.match(fields.assignmentRows.innerHTML,/In Progress/);/* overdue state renders as plain text plus a duration line */assert.match(fields.assignmentRows.innerHTML,/<span class="status-text is-danger" title="Overdue">Overdue<\/span><span class="status-text-sub">1h 1m overdue<\/span>/);
});
test('Admin reports selected evidence with the current revisions',async()=>{
 const admin=fs.readFileSync(path.resolve(__dirname,'../../../Admin/admin.js'),'utf8');let actions,posted;
 const fields={artaCorrectionEvidence:{value:'0'},artaCorrectionReason:{value:'Receipt date is incorrect'},artaCorrectionSupport:{value:'Signed receiving ledger 123'}};
 const c={get window(){return c;},UniServeUX:realUniServeUX(),SharedAppointments:{request:async(path,method,body)=>{if(method){posted={path,body};return {};}return {revision:3,evidenceRevision:4,original:{},evidence:[{kind:'requirements',eventAt:'2026-10-13T10:00:00+08:00',evidence:'Ledger 123'}]};}},openModal:(title,html,buttons)=>{actions=buttons;assert.match(html,/extensions are handled separately/);},document:{getElementById:id=>fields[id],querySelector:()=>null,querySelectorAll:()=>[]},toast(){},closeModal(){},escapeHtml:String};
 vm.createContext(c);vm.runInContext(admin.slice(admin.indexOf('async function reportArtaCorrection('),admin.indexOf('function recordArtaReceipt(')),c);await c.reportArtaCorrection('transaction','T1');await actions[1].action();assert.equal(posted.path,'/deadline-corrections/transaction/T1');assert.equal(posted.body.evidenceRevision,4);assert.equal(posted.body.revision,3);assert.equal(posted.body.evidenceIndex,0);
});
test('Admin documents a delay without changing the deadline',async()=>{
 const admin=fs.readFileSync(path.resolve(__dirname,'../../../Admin/admin.js'),'utf8');let actions,posted,html;
 const fields={artaDelayReason:{value:'Additional review required'},artaDelayEvidence:{value:'Review ledger reference 123'}};
 const c={SharedAppointments:{request:async(path,method,body)=>{if(method){posted={path,body};return {};}return {revision:2,history:[],timing:{status:'calculated',overdue:true}};}},openModal:(title,content,buttons)=>{html=content;actions=buttons;},document:{getElementById:id=>fields[id],querySelector:()=>null,querySelectorAll:()=>[]},toast(){},closeModal(){},escapeHtml:String,fmtDateTime:String,ArtaTiming:timing()};
 vm.createContext(c);vm.runInContext(functionSource(admin,'artaDurationDisplay')+'\n'+admin.slice(admin.indexOf('function artaDelayDetails('),admin.indexOf('function recordArtaReceipt(')),c);await c.recordArtaDelay('transaction','T1');assert.match(html,/does not extend the deadline/);await actions[1].action();assert.equal(posted.path,'/arta-delays/transaction/T1');assert.equal(posted.body.revision,2);assert.equal(posted.body.reason,'Additional review required');
});
test('extension request submits evidence and describes the calculated deadline as pending',async()=>{
 const admin=fs.readFileSync(path.resolve(__dirname,'../../../Admin/admin.js'),'utf8');let actions,posted,html;
 const fields={artaExtensionReason:{value:'Additional review required'},artaExtensionEvidence:{value:'Synthetic evidence ledger 123'}};
 const c={SharedAppointments:{request:async(path,method,body)=>{if(method){posted=body;return {request:{proposedDeadline:'2026-10-14T17:00:00+08:00'}};}return {revision:2,history:[],request:null};}},openModal:(title,content,buttons)=>{html=content;actions=buttons;},document:{getElementById:id=>fields[id]},toast(){},closeModal(){},escapeHtml:String,fmtDateTime:String};
 vm.createContext(c);vm.runInContext(admin.slice(admin.indexOf('async function requestArtaExtension('),admin.indexOf('function recordArtaReceipt(')),c);await c.requestArtaExtension('transaction','T1');await actions[1].action();assert.equal(posted.revision,2);assert.match(html,/existing deadline still applies/);assert.match(html,/2026-10-14/);
});

test('timing shows the processing end at document issuance separately from release to the client',()=>{
 const vm=require('node:vm'),fs=require('node:fs'),path=require('node:path');const c={window:{}};vm.createContext(c);
 vm.runInContext(fs.readFileSync(path.resolve(__dirname,'../../../shared/arta-timing.js'),'utf8'),c);
 const html=c.window.ArtaTiming.render({status:'calculated',countingPolicyScope:'operational',processingStart:'2026-10-12T10:00:00+08:00',originalDeadline:'2026-10-13T17:00:00+08:00',completedAt:'2026-10-13T11:00:00+08:00',releasedAt:'2026-10-15T10:00:00+08:00',processingEndEvent:'document_issued',overdue:false});
 assert.match(html,/Processing completed \(document issued\)/);assert.match(html,/Released to client/);assert.match(html,/Completed Within Operational Deadline/);
 const same=c.window.ArtaTiming.render({status:'calculated',processingStart:'2026-10-12T10:00:00+08:00',originalDeadline:'2026-10-13T17:00:00+08:00',completedAt:'2026-10-13T11:00:00+08:00',releasedAt:'2026-10-13T11:00:00+08:00',processingEndEvent:'service_fulfilled'});
 assert.match(same,/Processing completed/);assert.doesNotMatch(same,/Released to client/);
 const sent=c.window.ArtaTiming.render({status:'calculated',processingStart:'2026-10-12T10:00:00+08:00',originalDeadline:'2026-10-13T17:00:00+08:00',completedAt:'2026-10-13T15:00:00+08:00',documentReadyAt:'2026-10-13T11:00:00+08:00',processingEndEvent:'document_sent',processingRoute:'digital',awaitingRelease:true});
 assert.match(sent,/Processing completed \(soft copy sent\)/);assert.match(sent,/Document ready/);assert.match(sent,/Awaiting collection \(not counted as processing time\)/);
 const unsent=c.window.ArtaTiming.render({status:'calculated',processingStart:'2026-10-12T10:00:00+08:00',originalDeadline:'2026-10-13T17:00:00+08:00',documentReadyAt:'2026-10-13T11:00:00+08:00',processingRoute:'digital'});
 assert.match(unsent,/When the soft copy is sent/);assert.doesNotMatch(unsent,/Processing completed \(/);
});
test('timing shows a physical document as still processing until its official issuance, and the Section 10 note without approving',()=>{
 const t=timing();const c={window:{ArtaTiming:t}};
 const ready=c.window.ArtaTiming.render({status:'calculated',processingStart:'2026-10-12T10:00:00+08:00',originalDeadline:'2026-10-13T17:00:00+08:00',processingRoute:'physical',documentReadyAt:'2026-10-13T09:00:00+08:00',overdue:true,automaticApproval:{status:'overdue_undetermined',reason:'Section 10 coverage of this service has not been validated.',note:'System eligibility assessment only.'}});
 assert.match(ready,/When the signed document is officially issued/);assert.match(ready,/Document ready \(prepared, not yet issued\)/);assert.match(ready,/Section 10 eligibility assessment/);assert.match(ready,/Overdue · coverage undetermined/);assert.match(ready,/System eligibility assessment only/);assert.doesNotMatch(ready,/Processing completed \(/);
 const declined=c.window.ArtaTiming.render({status:'calculated',processingStart:'2026-10-12T10:00:00+08:00',originalDeadline:'2026-10-13T17:00:00+08:00',timingStopped:true,terminalStatus:'Declined',processingEndEvent:'written_disapproval',disapproval:{reason:'Not enrolled',by:'Staff A',supervisorApproval:{immediateSupervisor:'Head B'}}});
 assert.match(declined,/Written disapproval/);assert.match(declined,/Not enrolled · by Staff A · approved by Head B/);
});
