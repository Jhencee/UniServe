/* Aggregates only accessible records. Missing timestamps are not invented. */
let adminAnalyticsPeriod='all';
let adminOfficeInsightsContext=null;
function adminAnalyticsDates(date,db) {
  if(adminAnalyticsPeriod==='all'){
    const dates=new Set(),add=value=>{if(!value)return;const text=String(value);const day=/^\d{4}-\d{2}-\d{2}$/.test(text)?text:OfficeCalendar.parts(new Date(value)).date;if(day)dates.add(day);};
    (db?.transactions||[]).filter(record=>!record.restricted).forEach(record=>add(record.createdAt));
    (db?.queues||[]).filter(record=>!record.restricted).forEach(record=>{add(record.checkedInAt);add(record.completedAt);});
    (db?.appointments||[]).filter(record=>!record.restricted).forEach(record=>add(record.date));
    return [...dates].sort();
  }
  const end=new Date(date+'T12:00:00Z'),start=new Date(end);
  if(adminAnalyticsPeriod==='weekly')start.setUTCDate(start.getUTCDate()-(start.getUTCDay()+6)%7);
  if(adminAnalyticsPeriod==='monthly')start.setUTCDate(1);
  if(adminAnalyticsPeriod==='quarterly'){start.setUTCDate(1);start.setUTCMonth(Math.floor(start.getUTCMonth()/3)*3);}
  return Array.from({length:Math.round((end-start)/86400000)+1},(_,i)=>new Date(+start+i*86400000).toISOString().slice(0,10));
}
function adminOfficeInsightDates(db,from='',to='') {
  if(!from&&!to)return adminAnalyticsDates(OfficeCalendar.parts().date,db);
  const dates=new Set(),add=value=>{if(!value)return;const text=String(value);const day=/^\d{4}-\d{2}-\d{2}$/.test(text)?text:OfficeCalendar.parts(new Date(value)).date;if(day&&(!from||day>=from)&&(!to||day<=to))dates.add(day);};
  (db?.queues||[]).filter(record=>!record.restricted).forEach(record=>{add(record.checkedInAt);add(record.completedAt);});
  (db?.appointments||[]).filter(record=>!record.restricted).forEach(record=>add(record.date));
  return [...dates].sort();
}
function adminAnalyticsTabs() {
  return '<nav class="admin-analytics-periods" aria-label="Analytics period">'+[['all','All time'],['daily','Daily'],['weekly','Weekly'],['monthly','Monthly'],['quarterly','Quarterly']].map(([period,label])=>'<button type="button" aria-pressed="'+(period===adminAnalyticsPeriod)+'" onclick="setAdminAnalyticsPeriod(\''+period+'\')">'+label+'</button>').join('')+'</nav>';
}
function setAdminAnalyticsPeriod(period) {
  if(!['all','daily','weekly','monthly','quarterly'].includes(period))return;
  adminAnalyticsPeriod=period;if(typeof window!=='undefined')window.adminAnalyticsPeriod=period;renderDashboard();
}
function adminOfficeInsights(db,dates,scope='all') {
  const day=value=>{const d=new Date(value);return value&&Number.isFinite(+d)?OfficeCalendar.parts(d).date:'';};
  const dateSet=new Set(dates),activity=scope!=='quality',quality=scope!=='activity';
  const within=value=>dateSet.has(day(value));
  const queues=(db.queues||[]).filter(q=>!q.restricted);
  const arrivals=activity?queues.filter(q=>within(q.checkedInAt)):[];
  const completed=quality?queues.filter(q=>q.status==='Completed'&&within(q.completedAt)):[];
  const outcomes=[
    {label:'Completed',count:arrivals.filter(q=>q.status==='Completed').length},
    {label:'Still active',count:arrivals.filter(q=>['Waiting','Called','Serving','Skipped'].includes(q.status)).length},
    {label:'Cancelled',count:arrivals.filter(q=>q.status==='Cancelled').length},
    {label:'Unfinished',count:arrivals.filter(q=>q.status==='Unfinished').length}
  ];
  const unknown=arrivals.length-outcomes.reduce((sum,row)=>sum+row.count,0);
  if(unknown)outcomes.push({label:'Other status',count:unknown});
  const appointments=activity?(db.appointments||[]).filter(a=>!a.restricted&&dateSet.has(a.date)):[];
  const hours=Array.from({length:24},(_,hour)=>({label:String(hour).padStart(2,'0')+':00',count:0}));
  const weekdays=['Mon','Tue','Wed','Thu','Fri','Sat','Sun'];
  const arrivalMatrix=weekdays.map(label=>({label,counts:Array(24).fill(0)}));
  const services=new Map();
  (db.services||[]).forEach(service=>services.set(service.key,{label:service.label,count:0}));
  const hourFormatter=new Intl.DateTimeFormat('en-GB',{timeZone:'Asia/Manila',hour:'2-digit',hourCycle:'h23'}),weekdayFormatter=new Intl.DateTimeFormat('en-GB',{timeZone:'Asia/Manila',weekday:'short'});
  arrivals.forEach(q=>{
    const hour=Number(hourFormatter.format(new Date(q.checkedInAt)));
    hours[hour].count++;
    const weekday=weekdayFormatter.format(new Date(q.checkedInAt));
    arrivalMatrix[weekdays.indexOf(weekday)].counts[hour]++;
    const key=q.pickupTransactionId?'__document_pickup__':(q.serviceKey||q.serviceLabel||'Unspecified service');
    const current=services.get(key)||{label:key==='__document_pickup__'?'Document pickup':((db.services||[]).find(s=>s.key===key)?.label||q.serviceLabel||key),count:0};
    current.count++;services.set(key,current);
  });
  const minutes=(a,b)=>{const duration=(new Date(b)-new Date(a))/60000;return a&&b&&Number.isFinite(duration)&&duration>=0?duration:null;};
  const single=completed.filter(q=>!(q.serviceHistory||[]).some(s=>s.outcome==='Transferred'));
  const wait=single.map(q=>minutes(q.checkedInAt,q.servingAt)).filter(n=>n!==null);
  const service=single.map(q=>minutes(q.servingAt,q.completedAt)).filter(n=>n!==null);
  const mean=rows=>rows.length?Math.round(rows.reduce((a,b)=>a+b,0)/rows.length*10)/10:null;
  const feedback=completed.filter(q=>Number.isInteger(q.feedback?.rating)&&q.feedback.rating>=1&&q.feedback.rating<=5);
  const completedByDate=new Map();completed.forEach(q=>{const date=day(q.completedAt);completedByDate.set(date,(completedByDate.get(date)||0)+1);});
  const arrivalsByDate=new Map();arrivals.forEach(q=>{const date=day(q.checkedInAt);arrivalsByDate.set(date,(arrivalsByDate.get(date)||0)+1);});
  const feedbackByDate=new Map();feedback.forEach(q=>{const date=day(q.completedAt),rows=feedbackByDate.get(date)||[];rows.push(q.feedback.rating);feedbackByDate.set(date,rows);});
  const feedbackTrend=dates.map(date=>{const rows=feedbackByDate.get(date)||[];return rows.length?{date,rating:mean(rows),count:rows.length}:null;}).filter(Boolean);
  return {
    arrivals:arrivals.length,completed:completed.length,outcomes,
    daily:dates.map(date=>({label:date.slice(5),arrivals:arrivalsByDate.get(date)||0,completed:completedByDate.get(date)||0})),
    services:[...services.values()].sort((a,b)=>b.count-a.count||a.label.localeCompare(b.label)),hours:hours.filter(h=>h.count),arrivalMatrix,
    attendance:[['Attended',['Checked-in','Completed','Unfinished']],['No-Show',['No-show']],['Cancelled',['Cancelled']],['Awaiting arrival',['Booked','Scheduled']],['Awaiting approval',['Requested']]].map(([label,statuses])=>({label,count:appointments.filter(a=>statuses.includes(a.status)).length})),
    appointments:appointments.length,wait:mean(wait),service:mean(service),waitSamples:wait.length,serviceSamples:service.length,
    feedback:feedback.length,satisfied:feedback.filter(q=>q.feedback.rating>=4).length,rating:mean(feedback.map(q=>q.feedback.rating)),ratings:[5,4,3,2,1].map(n=>({label:n+' '+(n===1?'star':'stars'),count:feedback.filter(q=>q.feedback.rating===n).length})),feedbackTrend:feedbackTrend.length>=3?feedbackTrend:[]
  };
}
function adminOfficeInsightCards(db,dates,availability={},scope='activity') {
  const data=adminOfficeInsights(db,dates,scope);
  const card=(title,description,body,extra='')=>'<section class="card admin-insight-card '+extra+'"><div class="card-head"><div><h3>'+title+'</h3><div class="desc">'+description+'</div></div></div><div class="card-pad">'+body+'</div></section>';
  const status=(key,label,emptyMessage)=>availability[key]&&availability[key]!=='ready'?emptyChart(availability[key]==='loading'?'Loading '+label.toLowerCase()+'…':label+' data is unavailable.'):emptyChart(emptyMessage);
  const timing=adminTimingColumns(data);
  const outcomes=data.attendance.some(row=>row.count)?'<div class="appointment-outcomes-chart">'+dashboardChart(data.attendance,'donut','Appointment outcomes: '+data.attendance.map(row=>row.label+' '+row.count).join(', '))+'</div>':emptyChart('No appointment activity in this period.');
  if(scope==='quality')return card('Wait and service time','Single-service visits completed in this period',availability.queue&&availability.queue!=='ready'?status('queue','Wait and service time','No valid timing records in this period.'):timing,'admin-timing-card')+
    card('Visitor feedback','Ratings for completed visits',availability.queue&&availability.queue!=='ready'?status('queue','Visitor feedback','No feedback in this period.'):adminSatisfactionChart(data),'admin-feedback-card')+
    card('Rating trend','Average rating by visit completion date',availability.queue&&availability.queue!=='ready'?status('queue','Rating trend','Not enough feedback to show a trend.'):adminFeedbackTrend(data.feedbackTrend||[]),'admin-rating-trend-card');
  return card('Service demand','Checked-in visits by service',availability.queue&&availability.queue!=='ready'?status('queue','Service demand','No service demand in this period.'):data.services.some(row=>row.count)?dashboardBarChart(data.services):emptyChart('No service demand in this period.'),'admin-demand-card')+
    card('Appointment outcomes','Current status of scheduled appointments',availability.appointments&&availability.appointments!=='ready'?status('appointments','Appointment outcomes','No appointment activity in this period.'):outcomes,'admin-appointments-card')+
    card('Visit outcomes','Current status of checked-in visits',availability.queue&&availability.queue!=='ready'?status('queue','Visit outcomes','No recorded check-ins in this period.'):data.arrivals?dashboardChart(data.outcomes,'segments','Current outcomes of checked-in visits',['var(--dashboard-chart-6)','var(--dashboard-chart-1)','var(--dashboard-chart-3)','var(--dashboard-chart-4)','var(--dashboard-chart-5)']):emptyChart('No recorded check-ins in this period.'),'admin-outcomes-card')+
    card('Arrival patterns','Check-ins by weekday and hour',availability.queue&&availability.queue!=='ready'?status('queue','Arrival patterns','No recorded check-in times in this period.'):adminArrivalMatrix(data),'admin-arrival-card');
}
function adminOfficeInsightsHtml(db,dates,availability={}) {
  adminOfficeInsightsContext={db,dates,availability};
  const activityCards=adminOfficeInsightCards(db,dates,availability,'activity');
  const qualityCards=adminOfficeInsightCards(db,dates,availability,'quality');
  return '<div class="admin-office-insights"><section class="service-performance-group"><h4 class="service-performance-group-title">Service Activity</h4><div class="admin-insights-grid" id="adminServiceActivityGrid">'+activityCards+'</div></section>'+
    '<section class="service-performance-group"><h4 class="service-performance-group-title">Processing and Quality</h4><div class="admin-insights-grid" id="adminServiceQualityGrid">'+qualityCards+'</div></section></div>';
}
function setAdminOfficeInsightDateRange(from='',to='') {
  if(!adminOfficeInsightsContext)return;
  const {db,availability}=adminOfficeInsightsContext,dates=adminOfficeInsightDates(db,from,to),target=document.querySelector('.admin-office-insights');
  if(!target)return;
  const html=adminOfficeInsightsHtml(db,dates,availability),contentStart=html.indexOf('>')+1,contentEnd=html.lastIndexOf('</div>');
  target.innerHTML=html.slice(contentStart,contentEnd);
}

function adminArrivalMatrix(data) {
  if(!data.arrivals)return emptyChart('No recorded check-in times in this period.');
  const maximum=Math.max(1,...data.arrivalMatrix.flatMap(row=>row.counts));
  const level=count=>count===0?0:Math.min(3,Math.ceil(count/maximum*3));
  const rows=data.arrivalMatrix.map((row,r)=>'<span class="arrival-matrix-weekday" style="grid-row:'+(r+1)+';grid-column:1">'+row.label+'</span>'+row.counts.map((count,h)=>'<span class="arrival-dot level-'+level(count)+'" style="grid-row:'+(r+1)+';grid-column:'+(h+2)+'" title="'+row.label+' '+String(h).padStart(2,'0')+':00: '+count+' arrivals" aria-hidden="true"></span>').join('')).join('');
  const ticks=[0,6,12,18,23].map(h=>'<span class="arrival-matrix-time" style="grid-row:8;grid-column:'+(h+2)+'">'+String(h).padStart(2,'0')+':00</span>').join('');
  const labels=[0,1,2,3].map(l=>{const min=l?Math.floor((l-1)*maximum/3)+1:0,max=l?Math.floor(l*maximum/3):0;return l&&min>max?'':'<span><i class="arrival-dot level-'+l+'"></i>'+min+(min===max?'':'&ndash;'+max)+'</span>';}).join('');
  const summary=data.arrivalMatrix.flatMap(row=>row.counts.map((count,h)=>count?row.label+' '+h+':00, '+count+' arrivals':'').filter(Boolean)).join('; ');
  return '<div class="admin-arrival-matrix" role="img" aria-label="Arrival counts by weekday and hour. '+summary+'"><div class="arrival-matrix-grid">'+rows+ticks+'</div><div class="arrival-matrix-legend"><span>Arrivals per dot</span>'+labels+'</div></div>';
}

function adminTimingColumns(data) {
  const rows=[{label:'Waiting time',value:data.wait,samples:data.waitSamples},{label:'Service time',value:data.service,samples:data.serviceSamples}];
  if(rows.every(r=>r.value===null))return emptyChart('No valid timing records in this period.');
  const step=Math.max(1,Math.ceil(Math.max(...rows.map(r=>r.value||0))/4)),max=step*4;
  const duration=value=>{if(value===null)return 'No data';const seconds=Math.round(value*60);return Math.floor(seconds/60)+' min '+String(seconds%60).padStart(2,'0')+' sec';};
  const ticks=[0,2,4].map(i=>{const y=180-i*35;return '<line x1="54" x2="410" y1="'+y+'" y2="'+y+'" stroke="var(--border)" stroke-opacity=".5"/><text x="44" y="'+(y+4)+'" text-anchor="end">'+i*step+'</text>';}).join('');
  const columns=rows.map((row,i)=>{const x=155+i*155,height=(row.value||0)/max*140;return '<g><text x="'+x+'" y="'+(172-height)+'" text-anchor="middle" class="timing-value">'+duration(row.value)+'</text>'+(row.value!==null?'<rect x="'+(x-18)+'" y="'+(180-height)+'" width="36" height="'+height+'" rx="2" fill="'+(i?'var(--dashboard-chart-2)':'var(--dashboard-chart-4)')+'"><title>'+row.label+': '+duration(row.value)+'</title></rect>':'')+'<text x="'+x+'" y="205" text-anchor="middle">'+row.label+'</text><text x="'+x+'" y="224" text-anchor="middle">'+row.samples+' valid '+(row.samples===1?'sample':'samples')+'</text></g>';}).join('');
  return '<div class="admin-timing-columns"><svg viewBox="0 0 440 240" role="img" aria-label="Average waiting time '+duration(data.wait)+', '+data.waitSamples+' samples; average service time '+duration(data.service)+', '+data.serviceSamples+' samples. Vertical axis in minutes, starting at zero."><text x="12" y="20">Minutes</text>'+ticks+columns+'</svg></div>';
}

function adminSatisfactionChart(data) {
  if(!data.feedback)return emptyChart('No feedback on completed visits in this period.');
  const rows=(data.ratings||[]), max=Math.max(1,...rows.map(row=>row.count));
  const columns=rows.map((row,i)=>{const x=45+i*68,height=row.count/max*88;return '<g><title>'+escapeHtml(row.label)+': '+row.count+'</title><rect x="'+(x-15)+'" y="'+(110-height)+'" width="30" height="'+height+'" rx="4" fill="var(--dashboard-chart-4)"/><text x="'+x+'" y="'+(103-height)+'" text-anchor="middle">'+row.count+'</text><text x="'+x+'" y="130" text-anchor="middle">'+escapeHtml(row.label)+'</text></g>';}).join('');
  return '<div class="admin-satisfaction"><div class="admin-satisfaction-heading"><strong>'+data.rating+' / 5</strong><span>Average rating · '+data.feedback+' response'+(data.feedback===1?'':'s')+'</span></div><svg class="feedback-columns" viewBox="0 0 360 140" role="img" aria-label="'+rows.map(row=>escapeHtml(row.label)+': '+row.count).join(', ')+'"><line x1="20" y1="110" x2="340" y2="110" stroke="var(--border)"/>'+columns+'</svg><p>'+data.satisfied+' of '+data.feedback+' respondents rated 4–5 stars</p></div>';
}

function adminFeedbackTrend(rows) {
  if(rows.length<3)return emptyChart('Not enough feedback to show a trend.');
  const width=480,height=176,left=52,right=20,top=26,bottom=34,plotWidth=width-left-right,plotHeight=height-top-bottom;
  const points=rows.map((row,index)=>({x:left+(rows.length===1?plotWidth/2:index*plotWidth/(rows.length-1)),y:top+plotHeight-row.rating/5*plotHeight,row}));
  const path=points.map((point,index)=>(index?'L':'M')+point.x.toFixed(1)+' '+point.y.toFixed(1)).join(' ');
  const ticks=[0,2.5,5].map(value=>{const y=top+plotHeight-value/5*plotHeight;return '<line x1="'+left+'" x2="'+(width-right)+'" y1="'+y+'" y2="'+y+'" stroke="var(--border)"/><text x="'+(left-8)+'" y="'+(y+4)+'" text-anchor="end">'+value+'</text>';}).join('');
  const labelEvery=Math.max(1,Math.ceil(points.length/8));
  const marks=points.map((point,index)=>'<circle cx="'+point.x.toFixed(1)+'" cy="'+point.y.toFixed(1)+'" r="3.5" fill="var(--dashboard-chart-1)"><title>'+point.row.date+': average '+point.row.rating+' out of 5, '+point.row.count+' response'+(point.row.count===1?'':'s')+'</title></circle>'+((index%labelEvery===0||index===points.length-1)?'<text x="'+point.x.toFixed(1)+'" y="'+(height-10)+'" text-anchor="middle">'+point.row.date.slice(5)+'</text>':'' )).join('');
  const summary=rows.map(row=>row.date+': '+row.rating+'/5, '+row.count+' responses').join('; ');
  return '<svg class="feedback-trend" viewBox="0 0 '+width+' '+height+'" role="img" aria-label="Average visitor rating out of five by completion date. '+summary+'"><text x="14" y="'+(height/2)+'" text-anchor="middle" transform="rotate(-90 14 '+(height/2)+')">Rating / 5</text>'+ticks+'<path d="'+path+'" fill="none" stroke="var(--dashboard-chart-1)" stroke-width="2" vector-effect="non-scaling-stroke"/>'+marks+'</svg>';
}
