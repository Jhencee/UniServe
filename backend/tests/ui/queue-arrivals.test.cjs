const test=require('node:test'),assert=require('node:assert/strict'),vm=require('node:vm'),fs=require('node:fs'),path=require('node:path');
const {prepareContext,appHelpers}=require('./support/ux.cjs');
const source=fs.readFileSync(path.resolve(__dirname,'../../../Admin/admin.js'),'utf8');
const manila=ms=>new Date(ms+8*3600000).toISOString();

test('all of today\'s booked appointments appear in the queue Waiting table, later ones tagged',async()=>{
 const now=Date.now(),day=manila(now).slice(0,10),hm=ms=>manila(ms).slice(11,16);
 const appts=[
  {id:'due',shared:true,status:'Booked',date:day,time:hm(now+10*60000),name:'Due Visitor',service:'Good Moral',queueNumber:'A-001',visitId:'VIS-1'},
  {id:'later',shared:true,status:'Booked',date:day,time:hm(now+3*3600000),name:'Later Visitor',service:'Good Moral'},
  {id:'in',shared:true,status:'Checked-in',date:day,time:hm(now),name:'Already In'},
  ...['Cancelled','Declined','Completed','No-show'].map((status,index)=>({id:'closed-'+index,shared:true,status,date:day,time:hm(now+20*60000),name:status+' Visitor',service:'Good Moral',queueNumber:'A-00'+(index+3)})),
  {id:'secret',shared:true,restricted:true,status:'Booked',date:day,time:hm(now),name:'Hidden'}];
 if(hm(now+3*3600000)<hm(now))return; // near midnight the "later" slot falls on the next day; skip
 const el={innerHTML:''};let checkedIn=null;
 const c={window:{},sharedQueueLoading:false,loadSharedQueue:async()=>{},state_view:'queue',document:{querySelector:()=>null,getElementById:()=>el},loadDB:()=>({queues:[],appointments:appts}),queueStats:()=>({waiting:0,serving:0}),myQueueEntries:()=>[],waitingQueueSorted:()=>[],currentUser:{id:'one',fullName:'Admin One'},UniServeUX:{previousDay:()=>false,conflict:()=>false,timeLabel:t=>t},escapeHtml:String,fmtMinutes:()=>'',fmtCompactMinutes:()=>'',icon:()=>'',renderMyQueueCard:()=>'',queueRef:q=>q.id,serviceQueueLabel:()=>'',entryMethodLabel:()=>'',startAdminQueuePolling(){},today:()=>day,SharedAppointments:{request:async()=>[],cache(){}}};
 vm.createContext(prepareContext(c));vm.runInContext(appHelpers("Admin/admin.js",["visitorCategoryLabel","guestClassLabel"]),c);vm.runInContext(source.slice(source.indexOf('async function renderQueueDashboard('),source.indexOf('function renderMyQueueCard(')),c);
 await c.renderQueueDashboard();
 assert.match(el.innerHTML,/2 appointments today not checked in/);
 assert.match(el.innerHTML,/<tr class="queue-arrival-row">[\s\S]*A-001[\s\S]*Due Visitor[\s\S]*Not checked in[\s\S]*toggleKebab\(event,'arrival_'\+this\.dataset\.appointmentId\)[\s\S]*id="kebab_arrival_due" hidden>[\s\S]*adminCheckInAppointment\(this\.dataset\.appointmentId\)">[\s\S]*Check in<\/button>[\s\S]*recordCanonicalReceipt\('appointment',this\.dataset\.appointmentId\)">[\s\S]*Receipt records<\/button>/);
 assert.match(el.innerHTML,/Due Visitor[\s\S]*Later Visitor[\s\S]*Later today/);
 assert.doesNotMatch(el.innerHTML,/Already In|Hidden|Cancelled Visitor|Declined Visitor|Completed Visitor|No-show Visitor/);
 assert.doesNotMatch(el.innerHTML,/Queue is empty/);
});

test('queue display lists today\'s appointments by number and time only',()=>{
 const landing=fs.readFileSync(path.resolve(__dirname,'../../../Landing/landing.js'),'utf8');
 const c={window:{UniServePublicAppointments:[{number:'A-002',visitId:'VIS-2',time:'14:30'},{number:null,visitId:'VIS-3',time:'09:00'}]},escapeHtml:String};
 vm.createContext(c);vm.runInContext(landing.slice(landing.indexOf('function pdAppointmentsHtml('),landing.indexOf('function renderOfficeStatus(')),c);
 const html=c.pdAppointmentsHtml();
 assert.match(html,/Today's appointments[\s\S]*A-002[\s\S]*2:30 PM[\s\S]*is-id">VIS-3[\s\S]*9:00 AM/);
 c.window.UniServePublicAppointments=[];assert.equal(c.pdAppointmentsHtml(),'');
});

test('admin appointment lists only expose a queue number on its scheduled day',()=>{
 const a=source.indexOf('function appointmentQueueNumber('),b=source.indexOf('\nfunction queueArrivalRowHtml',a);
 const c={today:()=> '2026-10-13'};vm.createContext(c);vm.runInContext(source.slice(a,b),c);
 assert.equal(c.appointmentQueueNumber({date:'2026-10-14',status:'Booked',queueNumber:'A-001'}),null);
 assert.equal(c.appointmentQueueNumber({date:'2026-10-13',status:'Booked',queueNumber:'A-001'}),'A-001');
 assert.equal(c.appointmentQueueNumber({date:'2026-10-12',status:'Completed',queueNumber:'A-001'}),null);
 assert.equal(c.appointmentQueueNumber({date:'2026-10-13',status:'Cancelled',queueNumber:'A-001'}),null);
});

test('waiting queue rows offer Receipt records for shared visits, not pickups',()=>{
 const row=source.slice(source.indexOf('waiting.map((q, i) =>'),source.indexOf("`<tr class=\"empty-row\"><td colspan=\"7\">Queue is empty."));
 assert.match(row,/q\.shared&&!q\.pickupTransactionId\?`<button type="button" class="kebab-item" data-queue-id="\$\{escapeHtml\(q\.id\)\}" onclick="closeKebabs\(\);recordCanonicalReceipt\('queue',this\.dataset\.queueId\)">\$\{icon\('log',14\)\} Receipt records<\/button>`/);
});
