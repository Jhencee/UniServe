const test=require('node:test'),assert=require('node:assert/strict'),fs=require('node:fs'),vm=require('node:vm'),path=require('node:path');
const source=fs.readFileSync(path.resolve(__dirname,'../../../Admin/admin.js'),'utf8');
const appointmentApiSource=fs.readFileSync(path.resolve(__dirname,'../../../shared/appointment-api.js'),'utf8');
function setup(){
 const target={innerHTML:''},ids=[{removed:false,removeAttribute(name){assert.equal(name,'id');this.removed=true;}}];
 const clone={innerHTML:'<p>Previous data</p>',querySelectorAll:()=>ids};
 const db={appointments:[],services:[]};
 const content={innerHTML:'<tr><td>Permitted visitor details</td></tr>',cloneNode:()=>clone,querySelector:(selector)=>selector==='.confidential-appointment-row'&&content.hasConfidentialRow?{}:null};
 const c={db,loadDB:()=>db,isConfidentialService:service=>!!service?.confidential||service?.key==='incident_report',document:{getElementById:()=>target}};vm.createContext(c);
 vm.runInContext(source.slice(source.indexOf('const staffPageSnapshots='),source.indexOf('function showStaffPagePending(')),c);
 return {c,target,ids,content};
}
test('a previously viewed page appears inactive and clearly marked while refreshing',()=>{
 const s=setup();s.c.saveStaffPageSnapshot('appointments',s.content);assert.equal(s.ids[0].removed,true);
 assert.equal(s.c.showStaffPageSnapshot('appointments'),true);assert.match(s.target.innerHTML,/aria-label="Previously loaded data is being updated"/);assert.doesNotMatch(s.target.innerHTML,/>Previously loaded data; updating\.</);assert.match(s.target.innerHTML,/inert/);
});
function authorizedPrivateCase(){return {id:'appointment-private',serviceKey:'incident_report',shared:true,restricted:false,name:'Permitted visitor'};}
test('assigned staff with confidential capability can view permitted details but they are not snapshotted',()=>{
 const s=setup();s.c.db.appointments=[authorizedPrivateCase()];s.content.hasConfidentialRow=true;
 s.c.saveStaffPageSnapshot('appointments',s.content);
 assert.match(s.content.innerHTML,/Permitted visitor details/);
 assert.equal(vm.runInContext('staffPageSnapshots.size',s.c),0);
 assert.equal(s.c.showStaffPageSnapshot('appointments'),false);
});
test('removing permanent assignment cannot restore previously rendered confidential content',()=>{
 const s=setup();s.c.db.appointments=[authorizedPrivateCase()];s.content.hasConfidentialRow=true;s.c.saveStaffPageSnapshot('appointments',s.content);
 // The next server response reflects assignment removal and redacts the appointment.
 s.c.db.appointments=[{...authorizedPrivateCase(),restricted:true,name:'Restricted record'}];
 assert.equal(s.c.showStaffPageSnapshot('appointments'),false);
 assert.doesNotMatch(s.target.innerHTML,/Permitted visitor/);
});
test('removing confidential capability cannot restore previously rendered confidential content',()=>{
 const s=setup();s.c.db.appointments=[authorizedPrivateCase()];s.content.hasConfidentialRow=true;s.c.saveStaffPageSnapshot('appointments',s.content);
 // The next server response reflects capability removal and redacts the appointment.
 s.c.db.appointments=[{...authorizedPrivateCase(),restricted:true,name:'Restricted record'}];
 assert.equal(s.c.showStaffPageSnapshot('appointments'),false);
 assert.doesNotMatch(s.target.innerHTML,/Permitted visitor/);
});
test('failed refresh keeps the panel, hides confidential row details and reports the failure',async()=>{
 const cell=text=>({innerHTML:text});const button={disabled:false,tabIndex:0};
 const privateRow={cells:[cell('Private visitor'),cell('Confidential service')],classList:{added:[],add(name){this.added.push(name);}},querySelectorAll:selector=>selector==='td'?privateRow.cells:[button]};
 const publicRow={cells:[cell('Public visitor')]};
 const attributes={};const toasts=[];
 const target={innerHTML:'<section class="panel">kept</section>',querySelector:selector=>selector==='.confidential-appointment-row'?privateRow:null,querySelectorAll:selector=>selector==='.confidential-appointment-row'?[privateRow]:[],setAttribute:(name,value)=>{attributes[name]=value;},removeAttribute:name=>{delete attributes[name];}};
 const c={state_view:'appointments',document:{getElementById:()=>target},request:async()=>{assert.equal(attributes['aria-busy'],'true');assert.doesNotMatch(privateRow.cells.map(x=>x.innerHTML).join(' '),/Private visitor|Confidential service/);throw Error('authorization refresh failed');},cache(){},loadSharedQueue:async()=>{},renderAppointments:()=>{},toast:(message,tone)=>toasts.push([message,tone]),escapeHtml:String,window:{}};
 vm.createContext(c);
 vm.runInContext(appointmentApiSource.slice(appointmentApiSource.indexOf('const original=renderAppointments;'),appointmentApiSource.indexOf('adminCheckInAppointment=async function(id){')),c);
 await c.renderAppointments(true);
 assert.equal(target.innerHTML,'<section class="panel">kept</section>');
 assert.doesNotMatch(privateRow.cells.map(x=>x.innerHTML).join(' '),/Private visitor|Confidential service/);
 assert.equal(publicRow.cells[0].innerHTML,'Public visitor');
 assert.ok(privateRow.classList.added.includes('is-verifying-access'));
 assert.equal(button.disabled,true);
 assert.equal(attributes['aria-busy'],undefined);
 assert.deepEqual(toasts,[['Could not verify current appointment access. Confidential details stay hidden until the next refresh.','err']]);
});
