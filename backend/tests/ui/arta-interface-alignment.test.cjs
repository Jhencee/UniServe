const test=require('node:test'),assert=require('node:assert/strict'),fs=require('node:fs'),vm=require('node:vm'),path=require('node:path');
const standards=fs.readFileSync(path.resolve(__dirname,'../../../Super Admin/arta-services.js'),'utf8');
test('Super Admin service editor records only referenced extension eligibility',()=>{
 assert.doesNotMatch(standards,/artaExtEnabled|artaExtVerified|artaExtNotice|data\.extensionRules|extensionPolicy:|extensionDays|extensionDuration/);
 assert.match(standards,/extensionEligibility/);assert.match(standards,/approvalReference/);
 assert.match(standards,/processingTime/);assert.match(standards,/charterReference/);
});
const src=fs.readFileSync(path.resolve(__dirname,'../../../Admin/admin.js'),'utf8');
test('service completion records explicit fulfillment and uses current revision',async()=>{
 let buttons,payload;const controls={requestStatusChoice:{value:'Completed'},requestStatusReason:{value:''}};
 const c={window:{UniServeLifecycleIntegration:true},loadDB:()=>({transactions:[{id:'t',requestStatusRevision:4}]}),openModal:(a,b,actions)=>buttons=actions,document:{getElementById:id=>controls[id]},SharedAppointments:{request:async(p,m,b)=>{payload=b},reloadRecords:async()=>{}},closeModal(){},renderTxnTable(){},toast(){},escapeHtml:String};vm.createContext(c);vm.runInContext(src.slice(src.indexOf('function editServiceRequestStatus('),src.indexOf('function reconcileDigitalDelivery(')),c);c.editServiceRequestStatus('t');await buttons[1].action();assert.equal(payload.fulfillmentConfirmed,true);assert.equal(payload.revision,4);
});
test('physical receipt is explicitly recorded without changing verification',async()=>{
 let body;const q={id:'q',serviceKey:'s',requirementChecks:[{serviceKey:'s',requirement:'ID',checked:true}]};const c={loadDB:()=>({queues:[q]}),queueRequirementSaving:new Set(),syncQueueRequirementControls(){},queueRequirementState:()=>({items:[{label:'ID'}]}),UniServeUX:{request:async(p,m,b)=>{body=b;return {queue:q}}},SharedAppointments:{cache(){}},document:{querySelectorAll:()=>[]},toast(){},escapeHtml:String};vm.createContext(c);vm.runInContext(src.slice(src.indexOf('async function recordPhysicalRequirement('),src.indexOf('function renderMyQueueCard(')),c);await c.recordPhysicalRequirement({closest:()=>({dataset:{queueId:'q'}}),dataset:{index:'0'}});assert.equal(body.physicalReceipt,true);assert.equal(body.checked,true);
});
const api=fs.readFileSync(path.resolve(__dirname,'../../../shared/appointment-api.js'),'utf8');
test('queue completion keeps the service outcome optional and sends explicit fulfillment only when selected',async()=>{
 let actions,body,markup;const fields={queueServiceOutcome:{value:'Completed'},queueOutcomeReason:{value:''}};const q={id:'q',status:'Serving',serviceKey:'s'};
 const c={window:{UniServeLifecycleIntegration:true},handleCompleteQueue:null,queueRequirementSaving:new Set(),loadSharedQueue:async()=>{},loadDB:()=>({queues:[q]}),queueRequirementState:()=>({ready:true}),documentPreparationSelected:()=>false,document:{getElementById:id=>fields[id]},openModal:(title,html,buttons)=>{markup=html;actions=buttons},request:async(p,m,b)=>{body=b;return {}},cache(){},sessionStorage:{removeItem(){}},closeModal(){},records:async()=>{},renderQueueDashboard:async()=>{},renderSidebar(){},toast(){},escapeHtml:String};vm.createContext(c);vm.runInContext(api.slice(api.indexOf('    handleCompleteQueue=async function(id){'),api.indexOf('    const original=renderAppointments;')),c);await c.handleCompleteQueue('q');assert.match(markup,/No status change/);await actions[1].action();assert.equal(body.serviceOutcome,'Completed');assert.equal(body.fulfillmentConfirmed,true);
 c.window.UniServeLifecycleIntegration=false;await c.handleCompleteQueue('q');assert.doesNotMatch(markup,/queueServiceOutcome/);
});
