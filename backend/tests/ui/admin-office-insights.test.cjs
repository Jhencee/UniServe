const test=require('node:test'),assert=require('node:assert/strict'),fs=require('fs'),vm=require('vm'),path=require('path');
const c={Date,Intl,OfficeCalendar:{parts:d=>({date:new Intl.DateTimeFormat('en-CA',{timeZone:'Asia/Manila'}).format(d)})}};vm.createContext(c);vm.runInContext(fs.readFileSync(path.resolve(__dirname,'../../../Admin/dashboard-insights.js'),'utf8'),c);
const dates=['2026-11-18'];
test('analytics use check-in and completion timestamps, exclude private data and validate timing samples',()=>{
 const result=c.adminOfficeInsights({services:[{key:'id',label:'Student ID'}],appointments:[{date:'2026-11-18',status:'Booked'},{date:'2026-11-18',status:'No-show'},{date:'2026-11-18',status:'Completed',restricted:true}],queues:[
 {checkedInAt:'2026-11-18T01:00:00Z',servingAt:'2026-11-18T01:10:00Z',completedAt:'2026-11-18T01:20:00Z',status:'Completed',serviceKey:'id',feedback:{rating:5}},
 {createdAt:'2026-11-18T01:00:00Z',status:'Waiting'},
 {checkedInAt:'2026-11-17T01:00:00Z',completedAt:'2026-11-18T01:00:00Z',status:'Completed'},
 {checkedInAt:'2026-11-18T01:00:00Z',completedAt:'2026-11-18T02:00:00Z',status:'Completed',restricted:true},
 {checkedInAt:'2026-11-18T01:00:00Z',servingAt:'2026-11-18T02:00:00Z',completedAt:'2026-11-18T03:00:00Z',status:'Completed',serviceKey:'id',serviceHistory:[{outcome:'Transferred'}]},
 ]},dates);
 assert.equal(result.arrivals,2);assert.equal(result.completed,3);assert.equal(result.wait,10);assert.equal(result.service,10);assert.equal(result.waitSamples,1);assert.equal(result.serviceSamples,1);assert.equal(result.hours[0].label,'09:00');assert.equal(result.appointments,2);assert.equal(result.attendance.find(a=>a.label==='Awaiting arrival').count,1);assert.equal(result.feedback,1);assert.equal(result.rating,5);
});
test('empty data and invalid or reversed timings produce no invented averages',()=>{
 const empty=c.adminOfficeInsights({queues:[]},dates);assert.equal(empty.wait,null);assert.equal(empty.rating,null);assert.equal(empty.arrivals,0);
 const data=c.adminOfficeInsights({queues:[{status:'Completed',completedAt:'2026-11-18T01:00:00Z',checkedInAt:'invalid',servingAt:'2026-11-18T02:00:00Z',feedback:{rating:0}}]},dates);assert.equal(data.waitSamples,0);assert.equal(data.serviceSamples,0);assert.equal(data.feedback,0);
});
test('rating trends use completed-visit dates and render only with three response dates',()=>{
 const dates=['2026-11-16','2026-11-17','2026-11-18'];
 const queues=dates.map((date,index)=>({status:'Completed',completedAt:date+'T01:00:00Z',feedback:{rating:index+3}}));
 const data=c.adminOfficeInsights({queues},dates);assert.equal(data.feedbackTrend.length,3);assert.deepEqual(data.feedbackTrend.map(row=>row.rating),[3,4,5]);
 const sparse=c.adminOfficeInsights({queues:queues.slice(0,2)},dates);assert.deepEqual(Array.from(sparse.feedbackTrend),[]);
});

test('timing columns use a zero-based minutes axis and readable duration labels',()=>{
 const html=c.adminTimingColumns({wait:2.3,service:2.7,waitSamples:2,serviceSamples:2});
 assert.match(html,/2 min 18 sec/);assert.match(html,/2 min 42 sec/);assert.match(html,/Minutes/);assert.match(html,/starting at zero/);assert.match(html,/2 valid samples/);
 const missing=c.adminTimingColumns({wait:null,service:0,waitSamples:0,serviceSamples:1});assert.match(missing,/No data/);assert.match(missing,/0 min 00 sec/);
});

test('visitor feedback keeps rating counts and response totals separate from its trend card',()=>{
 c.escapeHtml=String;const ratings=[{label:'5 stars',count:2},{label:'4 stars',count:0},{label:'3 stars',count:1}];
 const feedbackTrend=[{date:'2026-11-16',rating:4,count:2},{date:'2026-11-17',rating:3.5,count:4},{date:'2026-11-18',rating:5,count:1}];
 const html=c.adminSatisfactionChart({satisfied:2,feedback:3,rating:4,ratings,feedbackTrend});
 assert.match(html,/2 of 3 respondents/);assert.match(html,/5 stars: 2/);assert.match(html,/4 \/ 5/);assert.match(html,/feedback-columns/);assert.doesNotMatch(html,/Rating trend/);assert.match(c.adminFeedbackTrend(feedbackTrend),/Rating \/ 5/);assert.match(c.adminFeedbackTrend(feedbackTrend),/2026-11-16/);
 c.emptyChart=text=>text;assert.match(c.adminSatisfactionChart({feedback:0}),/No feedback/);
});

test('arrival matrix groups Philippine weekdays and hours and ignores booking submission time',()=>{
 const data=c.adminOfficeInsights({queues:[{checkedInAt:'2026-11-17T16:30:00Z'},{checkedInAt:'2026-11-18T01:00:00Z'},{createdAt:'2026-11-18T01:00:00Z'}]},['2026-11-18']);
 const wed=data.arrivalMatrix.find(row=>row.label==='Wed');assert.equal(wed.counts[0],1);assert.equal(wed.counts[9],1);assert.equal(data.arrivals,2);
 const html=c.adminArrivalMatrix(data);assert.match(html,/Wed 0:00, 1 arrivals/);assert.equal((html.match(/class="arrival-dot level-[0-3]" style=/g)||[]).length,168);assert.match(html,/Arrivals per dot/);
});

test('analytics default to all recorded dates and retain selectable Philippine calendar periods',()=>{
 c.renderDashboard=()=>{};
 assert.equal(vm.runInContext('adminAnalyticsPeriod',c),'all');
 const history={transactions:[{createdAt:'2026-11-17T01:00:00Z'},{createdAt:'2026-11-19T01:00:00Z'},{createdAt:'2026-11-18T01:00:00Z',restricted:true}],queues:[{checkedInAt:'2026-11-18T02:00:00Z'}],appointments:[{date:'2026-11-16'},{date:'2026-11-19',restricted:true}]};
 assert.deepEqual(Array.from(c.adminAnalyticsDates('2026-11-19',history)),['2026-11-16','2026-11-17','2026-11-18','2026-11-19']);
 c.setAdminAnalyticsPeriod('daily');assert.equal(c.adminAnalyticsDates('2026-11-19').length,1);
 c.setAdminAnalyticsPeriod('weekly');assert.deepEqual(Array.from(c.adminAnalyticsDates('2026-11-19')),['2026-11-16','2026-11-17','2026-11-18','2026-11-19']);
 c.setAdminAnalyticsPeriod('monthly');assert.equal(c.adminAnalyticsDates('2026-11-19')[0],'2026-11-01');
 c.setAdminAnalyticsPeriod('quarterly');assert.equal(c.adminAnalyticsDates('2026-11-19')[0],'2026-10-01');assert.equal(c.adminAnalyticsDates('2026-11-19').at(-1),'2026-11-19');
 c.setAdminAnalyticsPeriod('daily');assert.match(c.adminAnalyticsTabs(),/onclick="setAdminAnalyticsPeriod\('all'\)"[^>]*>All time[\s\S]*aria-pressed="true" onclick="setAdminAnalyticsPeriod\('daily'\)"/);c.setAdminAnalyticsPeriod('all');
});

test('service demand includes all catalogue services even with no arrivals',()=>{
 const data=c.adminOfficeInsights({services:Array.from({length:7},(_,i)=>({key:'s'+i,label:'Service '+i})),queues:[]},['2026-11-19']);
 assert.equal(data.services.length,7);assert.ok(data.services.every(s=>s.count===0));
});
test('pickup visits count as arrivals but do not inflate service requests',()=>{
 const data=c.adminOfficeInsights({services:[{key:'moral',label:'Good Moral'}],queues:[
  {serviceKey:'moral',status:'Completed',checkedInAt:'2026-11-18T01:00:00Z'},
  {serviceKey:'moral',pickupTransactionId:'transaction-1',status:'Completed',checkedInAt:'2026-11-18T02:00:00Z'}
 ]},dates);
 assert.equal(data.arrivals,2);
 assert.equal(data.services.find(s=>s.label==='Good Moral').count,1);
 assert.equal(data.services.find(s=>s.label==='Document pickup').count,1);
});

test('visit outcomes count each checked-in visit once and exclude unarrived bookings',()=>{
 const statuses=['Completed','Waiting','Called','Serving','Skipped','Cancelled','Unfinished'];
 const data=c.adminOfficeInsights({queues:statuses.map(status=>({status,checkedInAt:'2026-11-19T01:00:00Z'})).concat([{status:'Waiting',createdAt:'2026-11-19T01:00:00Z'}])},['2026-11-19']);
 assert.equal(data.arrivals,7);assert.equal(data.outcomes.reduce((n,row)=>n+row.count,0),7);assert.equal(data.outcomes.find(row=>row.label==='Still active').count,4);assert.equal(data.outcomes.find(row=>row.label==='Completed').count,1);
});
test('Office Performance matches chart type to data: demand comparison, appointment shares, and visit outcome composition',()=>{
 c.escapeHtml=String;c.emptyChart=message=>'<p>'+message+'</p>';c.dashboardChart=(rows,type,label)=>'<div data-chart-type="'+type+'" aria-label="'+label+'">'+rows.map(row=>row.label+': '+row.count).join(', ')+'</div>';c.dashboardBarChart=rows=>'<div class="dashboard-bars">'+rows.map(row=>row.label+': '+row.count).join(', ')+'</div>';
 const html=c.adminOfficeInsightsHtml({services:[{key:'id',label:'Student ID'}],appointments:[{date:'2026-11-18',status:'Booked'}],queues:[{checkedInAt:'2026-11-18T01:00:00Z',servingAt:'2026-11-18T01:10:00Z',completedAt:'2026-11-18T01:20:00Z',status:'Completed',serviceKey:'id',feedback:{rating:5}}]},dates);
 assert.match(html,/data-chart-type="donut" aria-label="Appointment outcomes:/);assert.match(html,/data-chart-type="segments" aria-label="Current outcomes of checked-in visits"/);assert.match(html,/dashboard-bars/);assert.match(html,/admin-timing-columns/);assert.match(c.adminOfficeInsightCards({queues:[{status:'Completed',checkedInAt:'2026-11-18T01:00:00Z',servingAt:'2026-11-18T01:02:00Z',completedAt:'2026-11-18T01:04:00Z'}]},dates,{},'quality'),/Wait and service time/);assert.ok(html.indexOf('Service demand')<html.indexOf('Appointment outcomes'));assert.ok(html.indexOf('Appointment outcomes')<html.indexOf('Visit outcomes'));assert.ok(html.indexOf('Arrival patterns')<html.indexOf('Wait and service time'));assert.match(html,/admin-arrival-card/);assert.doesNotMatch(html,/admin-insight-note|Accessible records only|Hover over a dot/);
});
test('Admin Service Performance renders all insights in continuous activity and quality sections',()=>{
 c.escapeHtml=String;c.emptyChart=message=>'<p>'+message+'</p>';c.dashboardChart=(rows,type,label)=>'<div data-chart-type="'+type+'" aria-label="'+label+'">chart</div>';c.dashboardBarChart=rows=>'<div class="dashboard-bars">bars</div>';
 const html=c.adminOfficeInsightsHtml({services:[],appointments:[],queues:[]},dates);
 assert.doesNotMatch(html,/role="tablist"|role="tab"|aria-selected|onclick=/);assert.match(html,/<h4 class="service-performance-group-title">Service Activity<\/h4>/);assert.match(html,/<h4 class="service-performance-group-title">Processing and Quality<\/h4>/);assert.match(html,/id="adminServiceActivityGrid"/);assert.match(html,/id="adminServiceQualityGrid"/);
 for(const title of ['Service demand','Appointment outcomes','Visit outcomes','Arrival patterns'])assert.equal((html.match(new RegExp('<h3>'+title+'<\\/h3>','g'))||[]).length,1,title);
 const activity=html.slice(html.indexOf('id="adminServiceActivityGrid"'),html.indexOf('id="adminServiceQualityGrid"'));assert.match(activity,/Service demand/);assert.match(activity,/Appointment outcomes/);assert.match(activity,/Visit outcomes/);assert.match(activity,/Arrival patterns/);assert.doesNotMatch(activity,/Wait and service time|Visitor feedback/);
 const quality=html.slice(html.indexOf('id="adminServiceQualityGrid"'));assert.match(quality,/Wait and service time/);assert.match(quality,/Visitor feedback/);assert.ok(html.indexOf('Arrival patterns')<html.indexOf('Wait and service time'));
});
test('Admin section headings are static and the shared dashboard has no service tabs',()=>{
 const html=c.adminOfficeInsightsHtml({queues:[],appointments:[],services:[]},dates);assert.doesNotMatch(html,/role="tab|onclick=/);assert.equal((html.match(/service-performance-group-title/g)||[]).length,2);
});
test('the shared Admin date filter updates local activity and quality charts',()=>{
 c.escapeHtml=String;c.emptyChart=message=>'<p>'+message+'</p>';c.dashboardChart=(rows,type)=>'<div data-chart-type="'+type+'">'+rows.map(row=>row.label+': '+row.count).join(', ')+'</div>';c.dashboardBarChart=rows=>'<div class="dashboard-bars">'+rows.map(row=>row.label+': '+row.count).join(', ')+'</div>';
 const db={services:[{key:'id',label:'Student ID'}],appointments:[{date:'2026-11-18',status:'Booked'},{date:'2026-11-19',status:'Booked'}],queues:[{checkedInAt:'2026-11-18T01:00:00Z',status:'Completed',serviceKey:'id',completedAt:'2026-11-18T01:10:00Z',servingAt:'2026-11-18T01:05:00Z'},{checkedInAt:'2026-11-19T01:00:00Z',status:'Completed',serviceKey:'id',completedAt:'2026-11-19T01:10:00Z',servingAt:'2026-11-19T01:05:00Z'}]};
 const target={innerHTML:''};c.document={querySelector:()=>target};c.adminOfficeInsightsHtml(db,['2026-11-18','2026-11-19'],{});c.setAdminOfficeInsightDateRange('2026-11-18','2026-11-18');assert.match(target.innerHTML,/Student ID: 1/);assert.match(target.innerHTML,/Awaiting arrival: 1/);assert.match(target.innerHTML,/Waiting time/);
});
test('service activity uses a 2x2 chart grid with full-width arrival patterns and a single-column mobile layout',()=>{
 const css=fs.readFileSync(path.resolve(__dirname,'../../../shared/admin-chart-theme.css'),'utf8');
 assert.match(css,/admin-office-insights \.admin-insights-grid \{ grid-template-columns:repeat\(2,minmax\(0,1fr\)\)/);
 assert.match(css,/admin-office-insights \.admin-insights-grid > \.admin-insight-card \{ grid-column:span 1; \}/);
 assert.match(css,/admin-office-insights \.admin-insights-grid > \.admin-arrival-card \{ grid-column:1 \/ -1; \}/);
 assert.match(css,/@media\(max-width:680px\)[\s\S]*?admin-office-insights \.admin-insights-grid \{ grid-template-columns:minmax\(0,1fr\);/);
});
test('Admin Service Performance uses shared two-column card styling and section spacing',()=>{
 const css=fs.readFileSync(path.resolve(__dirname,'../../../shared/admin-chart-theme.css'),'utf8');
 assert.match(css,/\.admin-office-insights \.service-performance-group \+ \.service-performance-group \{ margin-top:18px; \}/);
 assert.match(css,/\.admin-office-insights \.service-performance-group-title \{/);
 assert.match(css,/\.admin-office-insights \.admin-insights-grid \{ grid-template-columns:repeat\(2,minmax\(0,1fr\)\)/);
 assert.match(css,/\.admin-office-insights \.admin-insight-card \{ min-height:240px;[^}]*border:1px solid var\(--border\)/);
 assert.match(css,/\.admin-office-insights \.admin-insight-card \.helper-empty \{[^}]*min-height:64px/);
 assert.match(css,/admin-office-insights \.arta-chart-empty svg \{ display:block; width:16px; height:16px; max-width:16px/);
 assert.match(css,/\.admin-service-dashboard #artaDashboard \.super-service-head \.arta-toolbar \{ flex:1; justify-content:flex-end/);
});
test('Admin dashboard places live attention before shared-period historical analytics',()=>{
 const source=fs.readFileSync(path.resolve(__dirname,'../../../Admin/admin.js'),'utf8');
 const order=['Current overview','Operational overview','Queue status','Processing deadlines','artaProcessingStatusSlot','Transaction activity','Service performance','artaPerformanceSlot','adminOfficeInsightsHtml'].map(label=>source.indexOf(label));
 assert.ok(order.every(index=>index>=0));assert.deepEqual(order,[...order].sort((a,b)=>a-b));
 assert.match(source,/adminAnalyticsTabs\(\).*admin-activity-card/s);assert.match(source,/mountArtaDashboard\('admin',\{period:adminAnalyticsPeriod,from:adminAnalyticsPeriod==='all'\?'':dates\[0\]\|\|'',to:adminAnalyticsPeriod==='all'\?'':dates\[dates\.length-1\]\|\|''\},window\.adminDashboardRequestVersion\)/);
});
