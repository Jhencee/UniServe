const test=require('node:test'),assert=require('node:assert/strict'),vm=require('node:vm'),fs=require('node:fs'),path=require('node:path');
const {realUniServeUX,prepareContext,appHelpers}=require('./support/ux.cjs');
const source=fs.readFileSync(path.resolve(__dirname,'../../../Admin/admin.js'),'utf8');
test('My Queue renders active visitors and blocks a third call',async()=>{
 const el={innerHTML:''};const mine=[{id:'first',status:'Called'},{id:'second',status:'Serving'}];
 const c={window:{},sharedQueueLoading:false,loadSharedQueue:async()=>{},state_view:'queue',document:{querySelector:()=>null,getElementById:()=>el},loadDB:()=>({queues:mine}),queueStats:()=>({next:{id:'next'},waiting:1,serving:2}),myQueueEntries:()=>mine,waitingQueueSorted:()=>[],currentUser:{id:'one',fullName:'Admin One'},UniServeUX:{previousDay:()=>false},escapeHtml:String,fmtMinutes:()=>'',icon:()=>'',renderMyQueueCard:(db,q)=>`CARD:${q.id}`,queueRef:q=>q.id,serviceQueueLabel:()=>'',entryMethodLabel:()=>'',startAdminQueuePolling(){}};
 c.fmtCompactMinutes=()=>'';
 vm.createContext(prepareContext(c));vm.runInContext(appHelpers("Admin/admin.js",["visitorCategoryLabel","guestClassLabel"]),c)/*page-helpers*/;vm.runInContext(source.slice(source.indexOf('async function renderQueueDashboard('),source.indexOf('function renderMyQueueCard(')),c);
 await c.renderQueueDashboard();assert.ok(el.innerHTML.includes('CARD:first'));assert.ok(el.innerHTML.includes('CARD:second'));
 assert.ok(el.innerHTML.includes('You have two active visitors.'));
 assert.ok(!el.innerHTML.includes('onclick="reviewRemainingVisits()"'));
 assert.ok(!el.innerHTML.includes('aria-label="Queue service guidance"'));
 const callButton=el.innerHTML.match(/<button[^>]*onclick="handleCallNext\(\)"[^>]*>/)[0];assert.ok(callButton.includes('disabled'));
 mine.pop();await c.renderQueueDashboard();assert.ok(!el.innerHTML.match(/<button[^>]*onclick="handleCallNext\(\)"[^>]*>/)[0].includes('disabled'));
 c.waitingQueueSorted=()=>[{id:'waiting',status:'Waiting',source:'Walk-in'}];c.queueRequirementsBadge=()=>'';
 await c.renderQueueDashboard();assert.ok(el.innerHTML.includes('>Actions</th>'));assert.ok(el.innerHTML.includes('aria-label="Actions for waiting"'));assert.ok(el.innerHTML.includes('data-queue-id="waiting" onclick="closeKebabs();openQueueVisitDetail(this.dataset.queueId)"'));
 for(const action of ['Arrange another visit','Call Now','Cancel visit'])assert.ok(el.innerHTML.includes(action));
});
test('active visitors have independent begin and complete actions',()=>{
 const c={queueRequirementState:()=>({ready:true}),queueRequirementSaving:new Set(),queueRequirementsHtml:()=>'',visitRequirements:()=>[],isServiceDelayed:()=>false,documentPreparationSelected:()=>false,escapeHtml:String,queueRef:q=>q.id,serviceQueueLabel:()=>'',entryMethodLabel:()=>'',icon:()=>''};vm.createContext(prepareContext(c));vm.runInContext(appHelpers("Admin/admin.js",["visitorCategoryLabel","guestClassLabel"]),c)/*page-helpers*/;
 vm.runInContext(source.slice(source.indexOf('function renderMyQueueCard('),source.indexOf('async function handleCallNext(')),c);
 const called=c.renderMyQueueCard({}, {id:'first',status:'Called'}),serving=c.renderMyQueueCard({}, {id:'second',status:'Serving'});
 assert.ok(called.includes("handleBeginServing('first')"));assert.ok(serving.includes("handleCompleteQueue('second')"));assert.ok(!serving.includes("handleCompleteQueue('first')"));
});

test('requirements use the service catalogue and checks remain scoped to the visit and service',()=>{
 const c={Set,currentUser:{id:'one'},findService:(db,key)=>db.services.find(s=>s.key===key),escapeHtml:s=>String(s).replaceAll('<','&lt;').replaceAll('"','&quot;')};vm.createContext(prepareContext(c));vm.runInContext(appHelpers("Admin/admin.js",["visitorCategoryLabel","guestClassLabel"]),c)/*page-helpers*/;
 vm.runInContext(source.slice(source.indexOf('const queueRequirementSaving'),source.indexOf('function renderMyQueueCard(')),c);
 const db={services:[{key:'a',requirements:['Clearance','Student ID','Clearance']},{key:'b',requirements:['Clearance']}]};
 const first={id:'first',serviceKey:'a',status:'Serving',assignedAdminId:'one',requirementChecks:[{serviceKey:'a',requirement:'Clearance',checked:true}]};
 assert.ok(c.queueRequirementsHtml(db,first).includes('1 of 2 checked'));
 assert.ok(c.queueRequirementsHtml(db,{...first,id:'second',requirementChecks:[]}).includes('0 of 2 checked'));
 assert.ok(c.queueRequirementsHtml(db,{...first,serviceKey:'b'}).includes('0 of 1 checked'));
 assert.ok(c.queueRequirementsHtml(db,{...first,status:'Completed'}).includes('disabled'));
 const called=c.queueRequirementsHtml(db,{...first,status:'Called'});
 assert.match(called,/type="checkbox"[^>]*disabled/);
 assert.ok(called.includes('Start service to check the requirements.'));
 const serving=c.queueRequirementsHtml(db,{...first,requirementChecks:[]});
 assert.doesNotMatch(serving,/type="checkbox"[^>]*disabled/);
 assert.ok(c.queueRequirementsHtml(db,{...first,assignedAdminId:'another'}).includes('disabled'));
 assert.equal(c.queueRequirementsHtml(db,{...first,restricted:true}),'');
 assert.ok(c.queueRequirementsHtml({services:[{key:'a',requirements:['<script>']}]},first).includes('&lt;script>'));
});

test('accepted matched appointment uploads satisfy checklist items without assuming every upload is complete',()=>{
 const c={Set};vm.createContext(prepareContext(c));vm.runInContext(appHelpers("Admin/admin.js",["visitorCategoryLabel","guestClassLabel"]),c)/*page-helpers*/;vm.runInContext(source.slice(source.indexOf('const queueRequirementSaving'),source.indexOf('function renderMyQueueCard(')),c);
 c.findService=(db,key)=>db.services.find(s=>s.key===key);
 const db={services:[{key:'a',requirements:['A','B']}],appointments:[{id:'appt',serviceKey:'a',attachments:[{review:{status:'Accepted',requirement:'A',serviceKey:'a'}},{review:{status:'Accepted',requirement:'A',serviceKey:'a'}},{review:{status:'Pending review',requirement:'B'}},{review:{status:'Accepted'}}]}]};
 const q={id:'q',serviceKey:'a',appointmentId:'appt',requirementChecks:[]};
 assert.equal(c.queueRequirementState(db,q).checked,1);assert.equal(c.queueRequirementState(db,q).ready,false);
 q.requirementChecks=[{serviceKey:'a',requirement:'B',checked:true}];assert.equal(c.queueRequirementState(db,q).ready,true);
 db.appointments[0].serviceKey='old-service';assert.equal(c.queueRequirementState(db,q).checked,1);
});
