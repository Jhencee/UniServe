const test=require('node:test'),assert=require('node:assert/strict'),fs=require('node:fs'),vm=require('node:vm'),path=require('node:path');
const {realUniServeUX,prepareContext,appHelpers}=require('./support/ux.cjs');

const source=fs.readFileSync(path.resolve(__dirname,'../../../Admin/admin.js'),'utf8');
test('report periods start at Philippine calendar boundaries',()=>{
 const c={today:()=> '2026-11-19',Date};vm.createContext(prepareContext(c));vm.runInContext(appHelpers("Admin/admin.js",["requestStatusLabel","reportUnscheduledAppointmentCount"]),c)/*page-helpers*/;
 vm.runInContext(source.slice(source.indexOf('function periodStart(p)'),source.indexOf('function buildReport()')),c);
 for(const [period,date] of [['Daily','2026-11-18T16:00:00.000Z'],['Weekly','2026-11-15T16:00:00.000Z'],['Monthly','2026-10-31T16:00:00.000Z'],['Quarterly','2026-09-30T16:00:00.000Z']])assert.equal(c.periodStart(period).toISOString(),date);
});
test('report durations preserve seconds and distinguish missing samples from zero',()=>{
 const c={};vm.createContext(prepareContext(c));vm.runInContext(appHelpers("Admin/admin.js",["requestStatusLabel","reportUnscheduledAppointmentCount"]),c)/*page-helpers*/;vm.runInContext(source.slice(source.indexOf('function reportDuration('),source.indexOf('function renderReportOverview(')),c);
 assert.equal(c.reportDuration(1.1),'1 min 06 sec');assert.equal(c.reportDuration(0),'0 min 00 sec');assert.equal(c.reportDuration(null),'No timed records');
});
test('Reports page provides one inline content area for all report types with a clear page heading',()=>{
 const render=source.slice(source.indexOf('async function renderReports('),source.indexOf('function reportDuration('));
 assert.match(render,/<option value="summary"/);assert.match(render,/<option value="arta"/);assert.match(render,/<option value="service"/);assert.match(render,/<option value="csm"/);assert.match(render,/id="reportTypeContent"/);assert.match(render,/id="reportOverview" class="reports-overview"/);assert.match(render,/renderReportOverview\(\)/);assert.match(render,/openArtaReport\(\)/);assert.match(render,/openServiceReport\(\)/);assert.ok(!render.includes('UniServeUX.reportHtml'));
 assert.match(render,/<h2>Reports<\/h2>/);assert.match(render,/Review transaction activity, ARTA processing, service delivery, and client feedback\./);
});
test('appointment summary uses scheduled dates and separates unscheduled requests',()=>{
 const c={escapeHtml:String,UniServeUX:{transactionStatusLabel:s=>({'For Release':'Ready for Release',Released:'Completed',Declined:'Disapproved','Awaiting Compliance':'Awaiting Requirements'}[String(s??'').trim()]||String(s??'').trim()),appointmentStatus:a=>({Requested:'Pending',Booked:'Approved'}[a.status]||a.status)}};vm.createContext(prepareContext(c));vm.runInContext(appHelpers("Admin/admin.js",["requestStatusLabel","reportUnscheduledAppointmentCount"]),c)/*page-helpers*/;vm.runInContext(source.slice(source.indexOf('function reportAppointmentStatusRows('),source.indexOf('function renderReportOverview(')),c);
 const html=c.reportAppointmentSummary({appointments:[{date:'2026-11-19',status:'Completed'},{date:'2026-11-18',status:'Completed'},{date:'2026-11-20',status:'Booked'},{status:'Requested'},{date:'2026-11-19',status:'Requested'}]},'2026-11-19','2026-11-19');
 assert.match(html,/<dt>Completed<\/dt><dd>1<\/dd>/);assert.match(html,/<dt>Approved<\/dt><dd>0<\/dd>/);assert.match(html,/<dt>Pending<\/dt><dd>1<\/dd>/);assert.match(html,/Unscheduled requests: <strong>1<\/strong>/);
});
test('print report uses compact tables, protects confidential identities, and excludes future records',()=>{
 const elements={repTitle:{},repPeriodLbl:{},repGenLbl:{},repBody:{}};
 const db={services:[{key:'general',label:'General'}],appointments:[],transactions:[{code:'PUBLIC',name:'Visitor',service:'general',status:'Completed',createdAt:new Date('2020-01-02'),servedBy:'Staff'},{code:'PRIVATE',name:'Secret visitor',service:'private',status:'Completed',createdAt:new Date('2020-01-02')},{code:'FUTURE',name:'Future visitor',service:'general',status:'Pending',createdAt:new Date('2099-01-01')}]};
 const c={loadDB:()=>db,reportBounds:()=>({from:'2020-01-01',to:'2020-01-03'}),rangeLabel:()=> 'Selected dates',reportRecords:db=>db.transactions.filter(t=>new Date(t.createdAt)<new Date('2020-01-04')),reportIncludeConf:false,reportPeriod:'Weekly',reportPeriodLabel:()=> 'Weekly',currentUser:{fullName:'Admin'},document:{getElementById:id=>elements[id]},escapeHtml:String,serviceLabel:()=> 'General',isConfidentialTxn:t=>t.service==='private',fmtDateTime:()=> 'Recorded date',reportDuration:()=> '1 min',averageReportMetric:()=>1,reportSignatureBlock:()=>'<div>Signatures</div>',UniServeUX:{transactionStatusLabel:s=>({'For Release':'Ready for Release',Released:'Completed',Declined:'Disapproved','Awaiting Compliance':'Awaiting Requirements'}[String(s??'').trim()]||String(s??'').trim()),statusLabel:s=>s,appointmentStatus:a=>a.status}};
 db.transactions[0].pickupStatus='Ready';db.transactions[1].pickupStatus='Preparing';
 vm.createContext(prepareContext(c));vm.runInContext(appHelpers("Admin/admin.js",["requestStatusLabel","reportUnscheduledAppointmentCount"]),c)/*page-helpers*/;vm.runInContext(source.slice(source.indexOf('function documentPickupLabel('),source.indexOf('function renderTransactions()'))+source.slice(source.indexOf('function reportAppointmentStatusRows('),source.indexOf('function reportAppointmentSummary('))+source.slice(source.indexOf('function buildReport()'),source.indexOf('async function downloadReportExcel()')),c);c.buildReport();
 const html=elements.repBody.innerHTML;assert.ok(html.includes('Confidential records are included only in aggregate counts'));assert.ok(!html.includes('PUBLIC'));assert.ok(!html.includes('Staff'));assert.ok(!html.includes('Secret visitor'));assert.ok(!html.includes('FUTURE'));assert.ok(!html.includes('<svg'));assert.ok(!html.includes('rpt-stat-grid'));assert.ok(html.includes('Signatures'));const serviceTotals=html.match(/<caption>Service totals<\/caption>([\s\S]*?)<\/table>/)?.[1]||'';assert.equal(Array.from(serviceTotals.matchAll(/<td>(\d+)<\/td>/g),match=>Number(match[1])).reduce((sum,value)=>sum+value,0),2);assert.match(html,/<td>Ready for Release<\/td><td>1<\/td>/);
});
test('spreadsheet includes pickup status and excludes future records while preserving privacy',async()=>{
 let exported;
 const db={services:[{key:'general',label:'General'}],chats:[],transactions:[
  {code:'PUBLIC',name:'Visitor',service:'general',status:'Completed',pickupStatus:'Ready',createdAt:'2020-01-02T00:00:00Z'},
  {code:'PRIVATE',name:'Secret',service:'private',status:'Completed',pickupStatus:'Claimed',createdAt:'2020-01-02T00:00:00Z'},
  {code:'FUTURE',name:'Future',service:'general',status:'Completed',pickupStatus:'Ready',createdAt:'2099-01-01T00:00:00Z'}]};
 const elements={repTitle:{},repPeriodLbl:{},repGenLbl:{},repBody:{}};
 elements.reportSheet={querySelectorAll:()=>Array.from(elements.repBody.innerHTML.matchAll(/<table class="rpt-table compact-report-table"><caption>(.*?)<\/caption>[\s\S]*?<\/table>/g),match=>({caption:{textContent:match[1]},rows:Array.from(match[0].matchAll(/<tr>([\s\S]*?)<\/tr>/g),row=>({cells:Array.from(row[1].matchAll(/<t[hd]>(.*?)<\/t[hd]>/g),cell=>({textContent:cell[1]}))}))}))};
 const c={Date,loadDB:()=>db,reportOutputActive:true,reportBounds:()=>({from:'2020-01-01',to:'2020-01-03'}),rangeLabel:()=> 'Selected dates',reportRecords:db=>db.transactions.filter(t=>new Date(t.createdAt)<new Date('2020-01-04')),reportPeriod:'Weekly',reportPeriodLabel:()=> 'Weekly',currentUser:{fullName:'Admin'},today:()=> '2020-01-03',fmtDateTime:()=> 'Recorded',isConfidentialTxn:t=>t.service==='private',serviceLabel:()=> 'General',escapeHtml:String,document:{getElementById:id=>elements[id]},reportDuration:()=> '1 min',averageReportMetric:()=>1,reportSignatureBlock:()=>'',UniServeUX:{transactionStatusLabel:s=>({'For Release':'Ready for Release',Released:'Completed',Declined:'Disapproved','Awaiting Compliance':'Awaiting Requirements'}[String(s??'').trim()]||String(s??'').trim()),statusLabel:s=>s,appointmentStatus:a=>a.status},SpreadsheetExport:{download:async(_,rows)=>exported=rows},logActivity:()=>{},saveDB:()=>{},toast:()=>{}};
 vm.createContext(prepareContext(c));vm.runInContext(appHelpers("Admin/admin.js",["requestStatusLabel","reportUnscheduledAppointmentCount"]),c)/*page-helpers*/;vm.runInContext(source.slice(source.indexOf('function documentPickupLabel('),source.indexOf('function renderTransactions()'))+source.slice(source.indexOf('function reportAppointmentStatusRows('),source.indexOf('function reportAppointmentSummary('))+source.slice(source.indexOf('function buildReport()'),source.indexOf('function renderProfile()')),c);await c.downloadReportExcel();
 assert.ok(exported.some(row=>row[0]==='Ready for Release'&&String(row[1])==='1'));
 assert.ok(exported.some(row=>row[0]==='Released'&&String(row[1])==='1'));
 assert.ok(!JSON.stringify(exported).includes('PUBLIC'));
 assert.ok(!JSON.stringify(exported).includes('Secret'));assert.ok(!JSON.stringify(exported).includes('FUTURE'));
});
