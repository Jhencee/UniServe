const test=require('node:test'),assert=require('node:assert/strict'),fs=require('node:fs'),vm=require('node:vm'),path=require('node:path');
const source=fs.readFileSync(path.resolve(__dirname,'../../../Admin/admin.js'),'utf8');
const {realUniServeUX}=require('./support/ux.cjs');
test('restores visitor log filters after the page has rendered',async()=>{
 let finish,rendered=false,restored=false;
 const c={window:{addEventListener(){}},history:{state:null,replaceState(){},pushState(){}},UniServeUX:realUniServeUX(),loadDB:()=>({appointments:[],services:[]}),icon:()=>'',TITLES:{logbook:['Visitor Log','']},state_view:'calendar',currentUser:{id:'a'},staffViewMemory:{},sessionStorage:{setItem(){}},document:{getElementById:()=>({classList:{remove(){}},querySelector:()=>null})},rememberStaffView(){},stopAdminQueuePolling(){},stopMessagesPolling(){},renderSidebar(){},restoreStaffView(key){assert.equal(key,'logbook');assert.equal(rendered,true);restored=true;},renderVisitorLogbook:()=>new Promise(resolve=>{finish=()=>{rendered=true;resolve();};})};
 for(const name of ['renderNotifications','renderCalendar','renderDashboard','renderQueueDashboard','renderAppointments','renderMessages','renderTransactions','renderFeedback','renderServicesManage','renderReports','renderProfile'])c[name]=()=>{};
 vm.createContext(c);vm.runInContext(source.slice(source.indexOf('let staffNavigationVersion='),source.indexOf('let notificationStatusFilter=')),c);
 const pending=c.navigate('logbook');assert.equal(restored,false);finish();await pending;assert.equal(restored,true);
});
test('appointment refresh is safe before its table exists',()=>{
 const c={document:{getElementById:()=>null},loadDB(){throw Error('Should not read data without a table');}};
 vm.createContext(c);vm.runInContext(source.slice(source.indexOf('function renderApptTable()'),source.indexOf('async function previewApprovalTimes(')),c);
 assert.doesNotThrow(()=>c.renderApptTable());
});
test('visitor log opens its panel before fresh records arrive',async()=>{
 const api=fs.readFileSync(path.resolve(__dirname,'../../../shared/appointment-api.js'),'utf8');let finish;const renders=[];
 const c={state_view:'logbook',document:{getElementById:()=>null},originalLog:(keep,loading)=>renders.push({keep,loading}),records:()=>new Promise(resolve=>finish=resolve),toast(){},escapeHtml:String};vm.createContext(c);
 const start=api.indexOf('    renderVisitorLogbook=async function(keep,initial=false)'),end=api.indexOf("    if(state_view==='logbook')renderVisitorLogbook(true,true);",start);vm.runInContext(api.slice(start,end),c);
 const pending=c.renderVisitorLogbook(false);assert.equal(renders.length,1);assert.equal(renders[0].loading,true);finish();await pending;assert.equal(renders.length,2);assert.equal(renders[1].loading,undefined);
});
test('sidebar navigation replaces the previous panel before waiting for data',async()=>{
 let finish;const content={innerHTML:'Dashboard',querySelector:()=>null},elements={content,pageTitle:{},pageSub:{},sidebar:{classList:{remove(){}}}};
 const c={window:{addEventListener(){}},history:{state:null,replaceState(){},pushState(){}},UniServeUX:realUniServeUX(),loadDB:()=>({appointments:[],services:[]}),icon:()=>'',TITLES:{appointments:['Appointments','']},state_view:'dashboard',currentUser:{id:'a'},staffViewMemory:{},sessionStorage:{setItem(){}},document:{getElementById:id=>elements[id]},escapeHtml:String,rememberStaffView(){},stopAdminQueuePolling(){},stopMessagesPolling(){},renderSidebar(){},restoreStaffView(){},renderAppointments:()=>new Promise(resolve=>finish=resolve)};
 for(const name of ['renderNotifications','renderCalendar','renderDashboard','renderQueueDashboard','renderVisitorLogbook','renderMessages','renderTransactions','renderFeedback','renderServicesManage','renderReports','renderProfile'])c[name]=()=>{};
 vm.createContext(c);vm.runInContext(source.slice(source.indexOf('let staffNavigationVersion='),source.indexOf('let notificationStatusFilter=')),c);
 const pending=c.navigate('appointments');assert.match(content.innerHTML,/Scheduled Visits/);assert.doesNotMatch(content.innerHTML,/Check in today/);assert.match(content.innerHTML,/staff-skeleton/);assert.match(content.innerHTML,/inert/);assert.doesNotMatch(content.innerHTML,/Retrieving current data|Dashboard/);finish();await pending;
});
