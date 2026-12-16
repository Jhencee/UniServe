const test=require('node:test'),assert=require('node:assert/strict'),vm=require('node:vm'),fs=require('node:fs'),path=require('node:path');
const {prepareContext,appHelpers}=require('./support/ux.cjs');
const source=fs.readFileSync(path.resolve(__dirname,'../../../Admin/admin.js'),'utf8');
const manila=ms=>new Date(ms+8*3600000).toISOString();

test('booked appointments appear in the queue Waiting table once their check-in window opens',async()=>{
 const now=Date.now(),day=manila(now).slice(0,10),hm=ms=>manila(ms).slice(11,16);
 const appts=[
  {id:'due',shared:true,status:'Booked',date:day,time:hm(now+10*60000),name:'Due Visitor',service:'Good Moral',queueNumber:'A-001',visitId:'VIS-1'},
  {id:'later',shared:true,status:'Booked',date:day,time:hm(now+3*3600000),name:'Later Visitor',service:'Good Moral'},
  {id:'in',shared:true,status:'Checked-in',date:day,time:hm(now),name:'Already In'},
  {id:'secret',shared:true,restricted:true,status:'Booked',date:day,time:hm(now),name:'Hidden'}];
 if(hm(now+3*3600000)<hm(now))return; // near midnight the "later" slot falls on the next day; skip
 const el={innerHTML:''};let checkedIn=null;
 const c={window:{},sharedQueueLoading:false,loadSharedQueue:async()=>{},state_view:'queue',document:{querySelector:()=>null,getElementById:()=>el},loadDB:()=>({queues:[],appointments:appts}),queueStats:()=>({waiting:0,serving:0}),myQueueEntries:()=>[],waitingQueueSorted:()=>[],currentUser:{id:'one',fullName:'Admin One'},UniServeUX:{previousDay:()=>false,conflict:()=>false,timeLabel:t=>t},escapeHtml:String,fmtMinutes:()=>'',fmtCompactMinutes:()=>'',icon:()=>'',renderMyQueueCard:()=>'',queueRef:q=>q.id,serviceQueueLabel:()=>'',entryMethodLabel:()=>'',startAdminQueuePolling(){},today:()=>day,SharedAppointments:{request:async()=>[],cache(){}}};
 vm.createContext(prepareContext(c));vm.runInContext(appHelpers("Admin/admin.js",["visitorCategoryLabel","guestClassLabel"]),c);vm.runInContext(source.slice(source.indexOf('async function renderQueueDashboard('),source.indexOf('function renderMyQueueCard(')),c);
 await c.renderQueueDashboard();
 assert.match(el.innerHTML,/1 appointment to check in/);
 assert.match(el.innerHTML,/<tr class="queue-arrival-row">[\s\S]*A-001[\s\S]*Due Visitor[\s\S]*Not checked in[\s\S]*onclick="adminCheckInAppointment\(this\.dataset\.appointmentId\)">Check in<\/button>/);
 assert.doesNotMatch(el.innerHTML,/Later Visitor|Already In|Hidden/);
 assert.doesNotMatch(el.innerHTML,/Queue is empty/);
});
