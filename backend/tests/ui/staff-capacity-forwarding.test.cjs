const test=require('node:test'),assert=require('node:assert/strict'),fs=require('node:fs'),vm=require('node:vm'),path=require('node:path');
const root=path.resolve(__dirname,'../../..');
const read=file=>fs.readFileSync(path.join(root,file),'utf8');

function capacityContext(responses){
 const elements=new Map(),requests=[],toasts=[];let modal=null;
 const el=(id,value='')=>{const listeners={};const node={id,value,disabled:false,textContent:'',title:'',isConnected:true,listeners,attrs:{},classList:{set:new Set(),toggle(c,on){on?this.set.add(c):this.set.delete(c);},contains(c){return this.set.has(c);}},
  setAttribute(k,v){this.attrs[k]=v;},addEventListener(type,fn){listeners[type]=fn;},querySelector:()=>node.errorNode||(node.errorNode={textContent:''})};elements.set(id,node);return node;};
 const c={escapeHtml:String,toast:(m,t)=>toasts.push([m,t]),closeModal:()=>{modal=null;},CustomEvent:class{constructor(n){this.type=n;}},
  openModal:(title,body,buttons)=>{modal={title,body,buttons};const limits=(/id="capacityWalkIn"[^>]*value="([^"]*)"/.exec(body)||[])[1]||'',appt=(/id="capacityAppointment"[^>]*value="([^"]*)"/.exec(body)||[])[1]||'';
   el('capacityWalkIn',limits);el('capacityAppointment',appt);el('fwCapacityWalkIn');el('fwCapacityAppointment');el('capacityDate');el('capacitySummary');el('modalBtn1');},
  document:{getElementById:id=>elements.get(id)},
  UniServeUX:{request:async(p,m='GET',body)=>{requests.push([p,m,body]);const r=responses.shift();if(r instanceof Error)throw r;return r;}}};
 c.window=c;c.dispatchEvent=()=>{};vm.createContext(c);vm.runInContext(read('shared/daily-capacity.js'),c);
 return {c,elements,requests,toasts,get modal(){return modal;}};
}
const summary={limits:{walkIn:40,appointment:null},walkIn:{limit:40,registered:38,remaining:2,full:false,day:'2026-12-14'},appointment:{limit:null,booked:3,remaining:null,full:false,date:'2026-12-14'},revision:7};

test('capacity dialog shows totals, registered visitors and remaining places for both limits',async()=>{
 const t=capacityContext([summary]);await t.c.DailyCapacityUI.open();
 assert.equal(t.modal.title,'Daily intake capacity');
 assert.match(t.modal.body,/38 registered/);assert.match(t.modal.body,/Limit: 40 &middot; Remaining: 2/);
 assert.match(t.modal.body,/3 booked/);assert.match(t.modal.body,/Limit: No daily limit &middot; Remaining: Unlimited/);
 const full=t.c.DailyCapacityUI.summaryHtml({walkIn:{limit:5,registered:5,remaining:0,full:true},appointment:{limit:2,booked:2,remaining:0,full:true,date:'2026-12-15'}});
 assert.match(full,/new walk-ins are blocked/);assert.match(full,/closed to new requests/);
});

test('capacity limits are validated inline and Save stays disabled until a valid change',async()=>{
 const t=capacityContext([summary,{...summary,revision:8}]);await t.c.DailyCapacityUI.open();
 const save=t.elements.get('modalBtn1'),walk=t.elements.get('capacityWalkIn'),appt=t.elements.get('capacityAppointment');
 assert.equal(save.disabled,true,'unchanged values cannot be saved');
 // The shared modal drops a plain "Close" button (it has its own close icon), which would renumber Save away from modalBtn1.
 assert.ok(!/^close$/i.test(String(t.modal.buttons[0].label).trim()),'the dismiss button keeps Save at modalBtn1');assert.equal(t.modal.buttons[1].label,'Save limits');
 walk.value='0';walk.listeners.input();assert.equal(save.disabled,true);assert.match(t.elements.get('fwCapacityWalkIn').errorNode.textContent,/from 1 to 5000/);
 walk.value='2.5';walk.listeners.input();assert.match(t.elements.get('fwCapacityWalkIn').errorNode.textContent,/whole number/);
 walk.value='60';appt.value='25';walk.listeners.input();assert.equal(save.disabled,false);assert.equal(t.elements.get('fwCapacityWalkIn').errorNode.textContent,'');
 await t.modal.buttons[1].action();
 assert.deepEqual(JSON.parse(JSON.stringify(t.requests[1])),['/capacity-limits','PUT',{walkInDailyLimit:60,appointmentDailyLimit:25,revision:7}]);
 assert.deepEqual(t.toasts.at(-1),['Daily intake capacity updated.','ok']);
});

test('a blank limit means no daily limit',()=>{
 const t=capacityContext([]);assert.equal(t.c.DailyCapacityUI.fieldIssue(''),'');assert.equal(t.c.DailyCapacityUI.fieldIssue('5001').includes('5000'),true);
});

test('Admin appointments page no longer shows the Check in today card',()=>{
 const source=read('Admin/admin.js'),start=source.indexOf('function renderAppointments(keep)'),end=source.indexOf('function arrivalVisitorHtml(');
 const page=source.slice(start,end);assert.doesNotMatch(page,/Check in today/);assert.doesNotMatch(page,/arrival-checkin/);assert.match(page,/DailyCapacityUI\.open\(\)/);
 assert.match(source,/label:'Check in',cls:'btn-primary',action:\(\)=>adminCheckInAppointment/,'check-in stays available from the appointment details');
});

function adminAssignments(rows,superAdmins=[{id:'head',full_name:'Head Admin'}]){
 const source=read('Admin/personnel-assignments.js'),requests=[];let modal;const elements=new Map();
 const c={currentUser:{id:'admin-1'},staffAssignments:rows,escapeHtml:String,icon:n=>'['+n+']',toast(){},closeModal(){},
  openModal:(title,body,buttons)=>{modal={title,body,buttons};for(const id of ['forwardReason','forwardHead','modalBtn1','fwForwardReason','fwForwardHead'])if(body.includes(`id="${id}"`)||id==='modalBtn1'){const listeners={};elements.set(id,{id,value:'',disabled:false,listeners,addEventListener:(t,f)=>listeners[t]=f,setAttribute(){},focus(){},isConnected:true,classList:{toggle(){}},querySelector:()=>({textContent:''})});}},
  document:{getElementById:id=>elements.get(id)||null},SharedAppointments:{request:async(...args)=>{requests.push(args);return {};}},refreshStaffAssignments:async()=>{}};
 vm.createContext(c);vm.runInContext(source.slice(source.indexOf('let staffSuperAdmins'),source.indexOf('async function refreshStaffAssignments')).replace(/^let staffSuperAdmins=\[\];/,''),c);
 c.staffSuperAdmins=superAdmins;
 return {c,requests,elements,get modal(){return modal;}};
}

test('Admins can forward only unassigned transactions or their own, and must give a reason',async()=>{
 const rows=[{kind:'queue',id:'q1',reference:'W-001',service:'ID',revision:3,assignedId:'admin-1',assignedRole:'ADMIN',assignmentStatus:'Assigned'},{kind:'queue',id:'q2',reference:'W-002',assignedId:'admin-2',assignedRole:'ADMIN'},{kind:'queue',id:'q3',reference:'A-001',assignedId:'head',assignedRole:'SUPER_ADMIN',assignmentStatus:'Forwarded to Super Admin'},{kind:'queue',id:'q4',reference:'W-004'}];
 const t=adminAssignments(rows);
 assert.match(t.c.forwardAssignmentButton(rows[0]),/Forward to Super Admin/);assert.equal(t.c.forwardAssignmentButton(rows[1]),'');assert.equal(t.c.forwardAssignmentButton(rows[2]),'');assert.match(t.c.forwardAssignmentButton(rows[3]),/Forward/);
 assert.match(t.c.assignmentOwnershipHtml(rows[2]),/Forwarded to Super Admin/);assert.equal(t.c.assignmentOwnershipHtml(rows[0]),'');
 t.c.openForwardToSuperAdmin('queue','q1');
 assert.match(t.modal.body,/Head Admin/);assert.equal(t.elements.get('modalBtn1').disabled,true,'Forward is disabled without a reason');
 t.elements.get('forwardReason').value='Needs head approval';t.elements.get('forwardReason').listeners.input();assert.equal(t.elements.get('modalBtn1').disabled,false);
 await t.modal.buttons[1].action();
 assert.equal(t.requests[0][0],'/personnel-assignments/queue/q1/forward');assert.deepEqual(JSON.parse(JSON.stringify(t.requests[0][2])),{revision:3,reason:'Needs head approval',superAdminId:null});
});

test('with several Super Admins the Admin must choose the recipient',()=>{
 const rows=[{kind:'queue',id:'q1',reference:'W-001',revision:1}];const t=adminAssignments(rows,[{id:'h1',full_name:'One'},{id:'h2',full_name:'Two'}]);
 t.c.openForwardToSuperAdmin('queue','q1');assert.match(t.modal.body,/<select id="forwardHead"/);
 t.elements.get('forwardReason').value='Escalation needed';t.elements.get('forwardReason').listeners.input();assert.equal(t.elements.get('modalBtn1').disabled,true);
 t.elements.get('forwardHead').value='h2';t.elements.get('forwardHead').listeners.change();assert.equal(t.elements.get('modalBtn1').disabled,false);
});

test('Super Admin sees forwarded work, can take over, and history names each ownership action',()=>{
 const source=read('Super Admin/personnel-transactions.js');
 const c={currentUser:{id:'head'},escapeHtml:String};vm.createContext(c);
 const start=source.indexOf('function personnelSelfId()'),end=source.indexOf('function openPersonnelTakeOver(');vm.runInContext(source.slice(start,end),c);
 const forwarded={assignedId:'head',assignedRole:'SUPER_ADMIN',assignmentStatus:'Forwarded to Super Admin'},taken={assignedId:'head',assignedRole:'SUPER_ADMIN',assignmentStatus:'Taken over by Super Admin'},admin={assignedId:'a1',assignedRole:'ADMIN',assignmentStatus:'Assigned'};
 assert.match(c.personnelOwnershipHtml(forwarded),/Forwarded to you/);assert.match(c.personnelOwnershipHtml(taken),/Taken over by Super Admin/);assert.equal(c.personnelOwnershipHtml(admin),'');
 assert.equal(c.canTakeOverPersonnel(forwarded),true);assert.equal(c.canTakeOverPersonnel(taken),false);assert.equal(c.canTakeOverPersonnel(admin),true);assert.equal(c.canTakeOverPersonnel({...admin,active:false}),false);
 assert.equal(c.personnelHistoryTitle({action:'forwarded'},false),'Forwarded to Super Admin');assert.equal(c.personnelHistoryTitle({action:'taken over'},true),'Taken over by Super Admin');assert.equal(c.personnelHistoryTitle({action:'returned to Admin'},true),'Returned to Admin');assert.equal(c.personnelHistoryTitle({},true),'Reassignment');
 assert.match(source,/<option value="forwarded">Forwarded to me<\/option>/);assert.match(source,/\/take-over','POST',\{revision:t\.revision,reason\}/);
});

test('Super Admin settings describe A/W numbering and no longer edit old prefixes',()=>{
 const source=read('Super Admin/super-admin.js');assert.doesNotMatch(source,/stQPrefixStudent|stQPrefixGuest/);assert.match(source,/<span>Appointments<\/span><strong>A-001, A-002/);assert.match(source,/<span>Walk-ins<\/span><strong>W-001, W-002/);assert.match(source,/Manage daily capacity/);
});
