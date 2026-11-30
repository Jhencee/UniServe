const test=require('node:test'),assert=require('node:assert/strict'),fs=require('node:fs'),vm=require('node:vm'),path=require('node:path');
const source=fs.readFileSync(path.resolve(__dirname,'../../../Admin/admin.js'),'utf8');
test('restores visitor log filters after the page has rendered',async()=>{
 let finish,rendered=false,restored=false;
 const c={TITLES:{logbook:['Visitor Log','']},state_view:'calendar',currentUser:{id:'a'},staffViewMemory:{},sessionStorage:{setItem(){}},document:{getElementById:()=>({classList:{remove(){}}})},rememberStaffView(){},stopAdminQueuePolling(){},stopMessagesPolling(){},renderSidebar(){},restoreStaffView(key){assert.equal(key,'logbook');assert.equal(rendered,true);restored=true;},renderVisitorLogbook:()=>new Promise(resolve=>{finish=()=>{rendered=true;resolve();};})};
 for(const name of ['renderNotifications','renderCalendar','renderDashboard','renderQueueDashboard','renderAppointments','renderMessages','renderTransactions','renderFeedback','renderServicesManage','renderReports','renderProfile'])c[name]=()=>{};
 vm.createContext(c);vm.runInContext(source.slice(source.indexOf('let staffNavigationVersion='),source.indexOf('let notificationStatusFilter=')),c);
 const pending=c.navigate('logbook');assert.equal(restored,false);finish();await pending;assert.equal(restored,true);
});
test('appointment refresh is safe before its table exists',()=>{
 const c={document:{getElementById:()=>null},loadDB(){throw Error('Should not read data without a table');}};
 vm.createContext(c);vm.runInContext(source.slice(source.indexOf('function renderApptTable()'),source.indexOf('async function previewApprovalTimes(')),c);
 assert.doesNotThrow(()=>c.renderApptTable());
});
