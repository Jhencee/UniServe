const test=require('node:test'),assert=require('node:assert/strict'),fs=require('node:fs'),vm=require('node:vm'),path=require('node:path');
const root=path.resolve(__dirname,'../../..');
const read=file=>fs.readFileSync(path.join(root,file),'utf8');

function capacityContext(responses){
 const elements=new Map(),requests=[],toasts=[];let modal=null;
 const el=(id,value='')=>{const listeners={};const node={id,value,checked:false,disabled:false,textContent:'',isConnected:true,listeners,attrs:{},classList:{set:new Set(),toggle(c,on){on?this.set.add(c):this.set.delete(c);},contains(c){return this.set.has(c);}},
  setAttribute(k,v){this.attrs[k]=v;},addEventListener(type,fn){listeners[type]=fn;},querySelector:()=>node.errorNode||(node.errorNode={textContent:''})};elements.set(id,node);return node;};
 const c={escapeHtml:String,toast:(m,t)=>toasts.push([m,t]),closeModal:()=>{modal=null;},CustomEvent:class{constructor(n){this.type=n;}},
  openModal:(title,body,buttons)=>{modal={title,body,buttons};elements.clear();
   for(const [,id,attrs] of body.matchAll(/<(?:input|select|button|div)\b[^>]*\bid="([^"]+)"([^>]*)>/g)){const value=(/value="([^"]*)"/.exec(attrs)||[])[1]||'';const node=el(id,value);node.checked=/\bchecked\b/.test(attrs);}},
  document:{getElementById:id=>elements.get(id),querySelector:()=>null},
  UniServeUX:{request:async(p,m='GET',body)=>{requests.push([p,m,body]);const r=responses.shift();if(r instanceof Error)throw r;return r;}}};
 c.window=c;c.dispatchEvent=()=>{};vm.createContext(c);vm.runInContext(read('shared/daily-capacity.js'),c);
 return {c,elements,requests,toasts,get modal(){return modal;}};
}
const walkIn={configured:true,officeOpenDay:true,registered:38,limit:40,remaining:2,calculated:48,override:40,overrideSource:'every',mode:'manual',counters:2,countersSource:'default',openMinutes:480,serviceMinutes:20,full:false};
const appointment={configured:true,slots:16,booked:3,limit:16,remaining:13,calculated:16,override:null,mode:'automatic',slotMinutes:30,perSlot:1,full:false};
const summary={date:'2026-12-14',today:'2026-12-14',revision:7,canConfigure:false,limits:{walkIn:40,appointment:null},config:{appointmentBookingPaused:false,walkInCounters:2},day:{revision:3},details:{walkIn,appointment}};

test('capacity dialog shows registered, booked and remaining places for walk-ins and appointments',async()=>{
 const t=capacityContext([summary]);await t.c.DailyCapacityUI.open();
 assert.equal(t.modal.title,'Daily intake capacity');
 assert.match(t.modal.body,/<h4>Walk-ins<\/h4><span class="capacity-state">Accepting<\/span>[\s\S]*<strong>2<\/strong><span>of 40 places left[\s\S]*Registered<\/span><strong>38/);
 assert.match(t.modal.body,/<h4>Appointments<\/h4>[\s\S]*<strong>13<\/strong><span>of 16 slots left[\s\S]*Booked<\/span><strong>3/);
 assert.match(t.modal.body,/Standing manual limit \(every day\): walk-ins 40/);
 const full=t.c.DailyCapacityUI.summaryHtml({date:'2026-12-15',details:{walkIn:{...walkIn,remaining:0,full:true},appointment:{configured:false,missing:['Appointment slot minutes']}}});
 assert.match(full,/capacity-card is-full[\s\S]*>Full</);assert.match(full,/Not configured[\s\S]*Missing: Appointment slot minutes/);
});

test('date capacity settings are validated inline and saved for the selected date',async()=>{
 const t=capacityContext([summary,{saved:true},{...summary,revision:8}]);await t.c.DailyCapacityUI.open();
 assert.deepEqual(JSON.parse(JSON.stringify(t.modal.buttons.map(b=>b.label))),['Cancel','Save date settings']);
 const walk=t.elements.get('capacityWalkIn'),appt=t.elements.get('capacityAppointment');
 walk.value='0';walk.listeners.input();assert.match(t.elements.get('fw_capacityWalkIn').errorNode.textContent,/from 1 to 5000/);
 await t.modal.buttons[1].action();assert.equal(t.requests.length,1,'an invalid value is not saved');
 walk.value='2.5';walk.listeners.input();assert.match(t.elements.get('fw_capacityWalkIn').errorNode.textContent,/whole number/);
 walk.value='30';appt.value='';walk.listeners.input();assert.equal(t.elements.get('fw_capacityWalkIn').errorNode.textContent,'');
 t.elements.get('capacityPauseAppointment').checked=true;
 await t.modal.buttons[1].action();
 assert.deepEqual(JSON.parse(JSON.stringify(t.requests[1])),['/capacity-day','PUT',{date:'2026-12-14',revision:3,walkInCounters:null,walkInLimit:30,appointmentLimit:null,walkInPaused:false,appointmentPaused:true}]);
 assert.deepEqual(t.toasts.at(-1),['Capacity settings for this date saved.','ok']);
});

test('past dates are view only',async()=>{
 const t=capacityContext([{...summary,date:'2026-12-10'}]);await t.c.DailyCapacityUI.open();
 assert.deepEqual(JSON.parse(JSON.stringify(t.modal.buttons.map(b=>b.label))),['Done']);assert.match(t.modal.body,/<fieldset class="capacity-day" disabled>/);
});

test('a blank limit means no daily limit',()=>{
 const t=capacityContext([]);assert.equal(t.c.DailyCapacityUI.fieldIssue(''),'');assert.equal(t.c.DailyCapacityUI.fieldIssue('5001').includes('5000'),true);
});

test('Admin appointments page no longer shows the Check in today card',()=>{
 const source=read('Admin/admin.js'),start=source.indexOf('function renderAppointments(keep)'),end=source.indexOf('function arrivalVisitorHtml(');
 const page=source.slice(start,end);assert.doesNotMatch(page,/Check in today/);assert.doesNotMatch(page,/arrival-checkin/);assert.doesNotMatch(page,/DailyCapacityUI\.open\(\)/,'daily capacity is managed from the Queue page');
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
