const test=require('node:test'),assert=require('node:assert/strict'),fs=require('fs'),vm=require('vm'),path=require('path');
// Contexts get browser defaults they lack (real UniServeUX, window, document queries); test values win.
const {realUniServeUX,prepareContext}=require('./support/ux.cjs');
const source=fs.readFileSync(path.resolve(__dirname,'../../../Admin/admin.js'),'utf8');
function render(queueAvailable=true){
 const content={innerHTML:''};
 const db={queues:[{id:'waiting',status:'Waiting'},{id:'called',status:'Called'},{id:'serving',status:'Serving'},{id:'private',status:'Waiting',restricted:true},{id:'done',status:'Completed',createdAt:'2026-11-17',completedAt:'2026-11-18T02:00:00Z'},{id:'old',status:'Completed',completedAt:'2026-11-17T02:00:00Z'}],appointments:[{status:'Requested'},{status:'Requested',restricted:true},{status:'Booked',rescheduleRequested:true}],transactions:[{status:'Pending',createdAt:'2026-11-18T01:00:00Z'}]};
 const c={loadDB:()=>db,OfficeCalendar:{parts:(date)=>({date:date?new Intl.DateTimeFormat('en-CA',{timeZone:'Asia/Manila'}).format(date):'2026-11-18'})},isDue:()=>true,adminAnalyticsDates:()=>['2026-11-17','2026-11-18'],adminAnalyticsTabs:()=>'',document:{getElementById:()=>content},window:{},dashboardScheduledVisitors:()=>'<section>Scheduled arrivals</section>',svgLineChart:()=>'<svg></svg>',adminOfficeInsightsHtml:()=>'<section>Office performance</section>',emptyChart:t=>t,Date,appointmentView:'calendar',apptFilter:'all',RANGES:{appt:{}},staffViewMemory:{appointments:{apptFilter:'all'}},navigate:page=>{c.destination=page},dashboardAttentionTiles:(rows,label)=>'<div aria-label="'+label+'">'+rows.map(([name,count,action])=>'<button onclick="'+action+'"><span>'+name+'</span><strong>'+count+'</strong></button>').join('')+'</div>'};
 c.window.adminDashboardQueueAvailable=queueAvailable;c.document.addEventListener=()=>{};vm.createContext(prepareContext(c));const analytics=fs.readFileSync(require('node:path').resolve(__dirname,'../../../shared/dashboard-analytics.js'),'utf8');vm.runInContext(analytics,c);vm.runInContext(source.slice(source.indexOf('function renderDashboard() {'),source.indexOf('let adminQueuePollTimer')),c);c.renderDashboard();return{html:content.innerHTML,c};
}
test('daily dashboard puts clickable open-work counts first and today\'s numbers after',()=>{
 const {html}=render();assert.match(html,/Active queue<\/div><div class="val">3<\/div>/);assert.match(html,/Completed today<\/div><div class="val">1<\/div>/);
 assert.doesNotMatch(html,/Queue status:/);assert.ok(html.indexOf('Needs attention')<html.indexOf('Active queue'));
 assert.match(html,/onclick="openAppointmentsWithFilter\('Requested'\)"><span>Appointment requests<\/span><strong>1<\/strong>/);assert.match(html,/onclick="openAppointmentsWithFilter\('Needs rescheduling'\)"><span>Schedule changes/);
 assert.match(html,/Appointment requests<\/span>[^]*?<strong>1/);assert.match(html,/Schedule changes<\/span>[^]*?<strong>1/);
 assert.doesNotMatch(html,/Scheduled arrivals|Serving \/ called|Visitor satisfaction|Service request trends|Transaction status/);
});
test('unavailable queue data is shown as unavailable rather than an old count',()=>{
 const {html}=render(false);assert.match(html,/Queue data is unavailable/);assert.doesNotMatch(html,/Queue status: waiting 1|Unfinished visits<\/span>/);assert.match(html,/Appointment requests<\/span>[^]*?<strong>1/);
});
test('dashboard automatically retries the queue after loading current records',async()=>{
 const api=fs.readFileSync(path.resolve(__dirname,'../../../shared/appointment-api.js'),'utf8');let calls=0,finish;const rendered=[];
 const c={AbortSignal,dashboardFetchVersion:0,state_view:'dashboard',window:{},records:async()=>{},request:async()=>({}),cache(){},loadSharedQueue:()=>{calls++;return calls===1?Promise.reject(Error('timeout')):new Promise(resolve=>finish=resolve);},originalDashboard:()=>rendered.push({...c.window.adminDashboardAvailability}),toast(){},escapeHtml:String,document:{querySelector:()=>null}};vm.createContext(prepareContext(c));
 const start=api.indexOf('    renderDashboard=async function(){'),end=api.indexOf('    const originalReports=',start);vm.runInContext(api.slice(start,end),c);
 const pending=c.renderDashboard();await new Promise(resolve=>setImmediate(resolve));assert.equal(calls,2);assert.equal(rendered.at(-1).records,'ready');assert.equal(rendered.at(-1).appointments,'ready');assert.equal(rendered.at(-1).queue,'loading');finish();await pending;assert.equal(rendered.at(-1).queue,'ready');
});
test('reports start queue, records and appointment reads together',async()=>{
 const api=fs.readFileSync(path.resolve(__dirname,'../../../shared/appointment-api.js'),'utf8');
 const started=[],finish={};
 const pending=name=>{started.push(name);return new Promise(resolve=>{finish[name]=resolve;});};
 let rendered=false;
 const c={state_view:'reports',loadSharedQueue:()=>pending('queue'),records:()=>pending('records'),request:()=>pending('appointments'),cache(){},originalReports:async queue=>{assert.equal(await queue,true);rendered=true;},toast(){throw Error('unexpected error');},escapeHtml:String};vm.createContext(prepareContext(c));
 const start=api.indexOf('    renderReports=async function()'),end=api.indexOf('    renderTransactions=',start);vm.runInContext(api.slice(start,end),c);
 const result=c.renderReports();assert.deepEqual(started,['queue','records','appointments']);
 finish.records();finish.appointments({});finish.queue();await result;assert.equal(rendered,true);
});
