const test=require('node:test'),assert=require('node:assert/strict'),fs=require('node:fs'),vm=require('node:vm'),path=require('node:path');
const source=fs.readFileSync(path.resolve(__dirname,'../../../Admin/admin.js'),'utf8');
test('opening Queue waits for an existing refresh instead of leaving the loader behind',async()=>{
 let finish,calls=0;const c={sharedQueueLoading:null,loadSharedQueue:()=>{calls++;return new Promise(resolve=>finish=resolve);},state_view:'dashboard'};vm.createContext(c);
 const start=source.indexOf('async function renderQueueDashboard('),end=source.indexOf('  const db = loadDB()',start);
 vm.runInContext(source.slice(start,end)+'}',c);
 const background=c.renderQueueDashboard(true),foreground=c.renderQueueDashboard(false);assert.equal(calls,1);finish();await Promise.all([background,foreground]);assert.equal(c.sharedQueueLoading,null);
});
test('failed navigation displays a retry',async()=>{
 const content={innerHTML:'',insertAdjacentHTML(){},querySelector:()=>true},elements={content,pageTitle:{},pageSub:{},sidebar:{classList:{remove(){}}}};
 const c={TITLES:{dashboard:['Dashboard','Overview']},state_view:'dashboard',currentUser:{id:'1'},staffViewMemory:{},sessionStorage:{setItem(){}},document:{getElementById:id=>elements[id]},escapeHtml:String,rememberStaffView(){},stopAdminQueuePolling(){},stopMessagesPolling(){},renderSidebar(){},restoreStaffView(){throw Error('Should not restore a failed page');},renderDashboard:async()=>{throw Error('Network error');}};
 for(const name of ['renderNotifications','renderCalendar','renderQueueDashboard','renderAppointments','renderVisitorLogbook','renderMessages','renderTransactions','renderFeedback','renderServicesManage','renderReports','renderProfile'])c[name]=()=>{};
 vm.createContext(c);vm.runInContext(source.slice(source.indexOf('let staffNavigationVersion='),source.indexOf("let notificationStatusFilter=",source.indexOf('let staffNavigationVersion='))),c);await c.navigate('dashboard');assert.match(content.innerHTML,/Could not load this page/);assert.match(content.innerHTML,/Retry/);
});
test('navigation removes the previous page immediately while Queue opens',async()=>{
 let finish;const content={innerHTML:'Dashboard content',querySelector:()=>null},elements={content,pageTitle:{},pageSub:{},sidebar:{classList:{remove(){}}}};
 const c={TITLES:{queue:['Queue',''],dashboard:['Dashboard','']},state_view:'dashboard',currentUser:{id:'1'},staffViewMemory:{},sessionStorage:{setItem(){}},document:{getElementById:id=>elements[id]},rememberStaffView(){},stopAdminQueuePolling(){},stopMessagesPolling(){},renderSidebar(){},restoreStaffView(){},escapeHtml:String,renderQueueDashboard:()=>new Promise(resolve=>finish=resolve)};
 for(const name of ['renderNotifications','renderCalendar','renderDashboard','renderAppointments','renderVisitorLogbook','renderMessages','renderTransactions','renderFeedback','renderServicesManage','renderReports','renderProfile'])c[name]=()=>{};
 vm.createContext(c);vm.runInContext(source.slice(source.indexOf('let staffNavigationVersion='),source.indexOf("let notificationStatusFilter=",source.indexOf('let staffNavigationVersion='))),c);
 const pending=c.navigate('queue');assert.match(content.innerHTML,/Queue status/);assert.match(content.innerHTML,/My Queue/);assert.doesNotMatch(content.innerHTML,/Dashboard content/);finish();await pending;
});
test('reports start queue and records requests together',async()=>{
 const api=fs.readFileSync(path.resolve(__dirname,'../../../shared/appointment-api.js'),'utf8');let finish,queueStarted=false,rendered=false;
 const c={state_view:'reports',records:()=>new Promise(resolve=>finish=resolve),request:async()=>({}),cache(){},loadSharedQueue:async()=>{queueStarted=true;},originalReports:async ok=>{rendered=ok;},toast(){},escapeHtml:String};
 vm.createContext(c);vm.runInContext(api.split('\n').find(line=>line.includes('renderReports=async function')),c);
 const pending=c.renderReports();assert.equal(queueStarted,true);assert.equal(rendered,false);finish();await pending;assert.equal(rendered,true);
});
