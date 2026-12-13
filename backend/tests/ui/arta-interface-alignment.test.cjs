const test=require('node:test'),assert=require('node:assert/strict'),fs=require('node:fs'),vm=require('node:vm'),path=require('node:path');
const standards=fs.readFileSync(path.resolve(__dirname,'../../../Super Admin/arta-services.js'),'utf8');
test('Super Admin service editor records only referenced extension eligibility',()=>{
 assert.doesNotMatch(standards,/artaExtEnabled|artaExtVerified|artaExtNotice|data\.extensionRules|extensionPolicy:|extensionDays|extensionDuration/);
 assert.match(standards,/extensionEligibility/);assert.match(standards,/approvalReference/);
 assert.match(standards,/processingTime/);assert.match(standards,/charterReference/);
});
const src=fs.readFileSync(path.resolve(__dirname,'../../../Admin/admin.js'),'utf8');
test('service completion records explicit fulfillment and uses current revision',async()=>{
 let buttons,payload;const controls={requestStatusChoice:{value:'Completed'},requestStatusReason:{value:''},requestFulfillmentConfirm:{checked:false}};
 const c={window:{UniServeLifecycleIntegration:true},loadDB:()=>({transactions:[{id:'t',requestStatusRevision:4}]}),openModal:(a,b,actions)=>buttons=actions,document:{getElementById:id=>controls[id]},SharedAppointments:{request:async(p,m,b)=>{payload=b},reloadRecords:async()=>{}},closeModal(){},renderTxnTable(){},toast(){},escapeHtml:String};vm.createContext(c);vm.runInContext(src.slice(src.indexOf('function editServiceRequestStatus('),src.indexOf('function reconcileDigitalDelivery(')),c);c.editServiceRequestStatus('t');await buttons[1].action();assert.equal(payload,undefined,'completion is not sent until fulfillment is explicitly confirmed');controls.requestFulfillmentConfirm.checked=true;await buttons[1].action();assert.equal(payload.fulfillmentConfirmed,true);assert.equal(payload.revision,4);
});
test('ticking a counter requirement records its paper receipt; payment and unticking do not',async()=>{
 const bodies=[];const q={id:'q',serviceKey:'s'};const c={loadDB:()=>({queues:[q]}),queueRequirementSaving:new Set(),syncQueueRequirementControls(){},queueRequirementsHtml:()=>'',pickupIdentityDrafts:new Map(),QUEUE_PAYMENT_REQUIREMENT:'Payment received',UniServeUX:{request:async(p,m,b)=>{bodies.push(b);return {queue:q}}},SharedAppointments:{cache(){}},document:{querySelectorAll:()=>[]},currentUser:{id:'a'},toast(){},escapeHtml:String};vm.createContext(c);vm.runInContext(src.slice(src.indexOf('async function saveQueueRequirement('),src.indexOf('function renderMyQueueCard(')),c);
 const input=(requirement,checked)=>({checked,dataset:{index:'0',serviceKey:'s',requirement},closest:()=>({dataset:{queueId:'q'},querySelector:()=>null})});
 await c.saveQueueRequirement(input('ID',true));await c.saveQueueRequirement(input('Payment received',true));await c.saveQueueRequirement(input('ID',false));
 assert.equal(bodies[0].physicalReceipt,true);assert.equal(bodies[0].checked,true);assert.equal(bodies[1].physicalReceipt,undefined);assert.equal(bodies[2].physicalReceipt,undefined);
 assert.doesNotMatch(src,/Record physical receipt|recordPhysicalRequirement/);
});
const api=fs.readFileSync(path.resolve(__dirname,'../../../shared/appointment-api.js'),'utf8');
test('queue completion keeps the service outcome optional and sends explicit fulfillment only when selected',async()=>{
 let actions,body,markup;const fields={queueServiceOutcome:{value:'Completed'},queueOutcomeReason:{value:''},queueFulfillmentConfirm:{checked:false}};const q={id:'q',status:'Serving',serviceKey:'s'};
 const c={window:{UniServeLifecycleIntegration:true},handleCompleteQueue:null,queueRequirementSaving:new Set(),loadSharedQueue:async()=>{},loadDB:()=>({queues:[q]}),queueRequirementState:()=>({ready:true}),documentPreparationSelected:()=>false,document:{getElementById:id=>fields[id]},openModal:(title,html,buttons)=>{markup=html;actions=buttons},request:async(p,m,b)=>{body=b;return {}},cache(){},sessionStorage:{removeItem(){}},closeModal(){},records:async()=>{},renderQueueDashboard:async()=>{},renderSidebar(){},toast(){},escapeHtml:String};vm.createContext(c);vm.runInContext(api.slice(api.indexOf('    handleCompleteQueue=async function(id){'),api.indexOf('    const original=renderAppointments;')),c);await c.handleCompleteQueue('q');assert.match(markup,/No status change/);await actions[1].action();assert.equal(body,undefined,'a fulfilled outcome is not sent until it is explicitly confirmed');fields.queueFulfillmentConfirm.checked=true;await actions[1].action();assert.equal(body.serviceOutcome,'Completed');assert.equal(body.fulfillmentConfirmed,true);
 c.window.UniServeLifecycleIntegration=false;await c.handleCompleteQueue('q');assert.doesNotMatch(markup,/queueServiceOutcome/);
});
test('queue completion offers only outcomes the request lifecycle allows from its current status',async()=>{
 let markup;const q={id:'q',status:'Serving',serviceKey:'s',requestStatus:'Pending'};
 const c={window:{UniServeLifecycleIntegration:true},handleCompleteQueue:null,queueRequirementSaving:new Set(),loadSharedQueue:async()=>{},loadDB:()=>({queues:[q]}),queueRequirementState:()=>({ready:true}),documentPreparationSelected:()=>false,document:{getElementById:()=>null},openModal:(title,html)=>{markup=html;},request:async()=>({}),cache(){},sessionStorage:{removeItem(){}},closeModal(){},records:async()=>{},renderQueueDashboard:async()=>{},renderSidebar(){},toast(){},escapeHtml:String};
 vm.createContext(c);vm.runInContext(api.slice(api.indexOf('    handleCompleteQueue=async function(id){'),api.indexOf('    const original=renderAppointments;')),c);
 await c.handleCompleteQueue('q');assert.doesNotMatch(markup,/value="Approved"/);assert.match(markup,/value="Under Review"/);assert.match(markup,/value="Disapproved"/);
 q.requestStatus='Under Review';await c.handleCompleteQueue('q');assert.match(markup,/value="Approved"/);assert.doesNotMatch(markup,/<option value="Under Review">/);
});
