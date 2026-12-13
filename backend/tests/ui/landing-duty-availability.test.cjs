const test=require('node:test'),assert=require('node:assert/strict'),fs=require('node:fs'),vm=require('node:vm'),path=require('node:path');
test('landing shows personnel on duty while the office is open or on lunch break',()=>{
 const source=fs.readFileSync(path.resolve(__dirname,'../../../Landing/landing.js'),'utf8');
 const start=source.indexOf('let personnelExpanded = false;'),end=source.indexOf('\nlet servicesPreviewExpanded',start);
 const element={dataset:{},innerHTML:''};let open=true,maintenance=false,lunch=false;
 const context={document:{getElementById:()=>element},loadDB:()=>({systemSettings:{maintenanceMode:maintenance}}),isOfficeHours:()=>open,waitingQueueSorted:()=>[],isDue:()=>false,servingQueueEntries:()=>[],window:{},icon:()=>'',OfficeCalendar:{status:()=>({open,lunch,message:'Closed for lunch',nextLabel:'Tomorrow'}),get:()=>({officersOnDuty:['Admin One'],officerStatuses:['On Duty'],lunch:{end:'13:00'}}),clock:value=>value},escapeHtml:x=>x};
 vm.createContext(context);vm.runInContext(source.slice(start,end),context);
 context.renderOfficeStatus();assert.match(element.innerHTML,/Personnel on duty/);assert.match(element.innerHTML,/Admin One/);
 open=false;context.renderOfficeStatus();assert.match(element.innerHTML,/>Closed</);assert.doesNotMatch(element.innerHTML,/Personnel on duty|Admin One/);
 lunch=true;context.renderOfficeStatus();assert.match(element.innerHTML,/On Break/);assert.match(element.innerHTML,/Personnel on duty/);assert.match(element.innerHTML,/Admin One/);
 open=true;maintenance=true;context.renderOfficeStatus();assert.match(element.innerHTML,/Temporarily Unavailable/);assert.doesNotMatch(element.innerHTML,/Personnel on duty|Admin One/);
});
