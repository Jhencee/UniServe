(function(){
 const esc=x=>escapeHtml(String(x??''));let options={services:[],personnel:[]},requestId={admin:0,super:0};const inFlight=new Map(),renderData=new Map(),renderGeneration={admin:null,super:null};
 const state={admin:null,super:null};
 const today=()=>{const p=new Intl.DateTimeFormat('en-CA',{timeZone:'Asia/Manila',year:'numeric',month:'2-digit',day:'2-digit'}).formatToParts(new Date());return ['year','month','day'].map(k=>p.find(v=>v.type===k).value).join('-');};
 function periodBounds(period){if(period==='all')return {from:'',to:''};const end=today(),d=new Date(end+'T00:00:00Z');if(period==='weekly')d.setUTCDate(d.getUTCDate()-(d.getUTCDay()+6)%7);if(period==='monthly')d.setUTCDate(1);if(period==='quarterly'){d.setUTCDate(1);d.setUTCMonth(Math.floor(d.getUTCMonth()/3)*3);}return {from:d.toISOString().slice(0,10),to:end};}
 const select=(label,id,items,all)=>`<label class="staff-filter-field staff-filter-field-full"><span>${label}</span><select id="${id}"><option value="">${all||'All'}</option>${items.map(([v,t])=>`<option value="${esc(v)}">${esc(t)}</option>`).join('')}</select></label>`;
 const empty=message=>`<div class="arta-chart-empty" role="status"><svg viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="14" width="4" height="7" rx="1"/><rect x="10" y="9" width="4" height="12" rx="1"/><rect x="17" y="5" width="4" height="16" rx="1"/></svg><span>${esc(message)}</span></div>`;
 const bars=(rows,label,options)=>dashboardBarChart(rows.map(([label,count])=>({label,count})),label+': '+rows.map(([name,count])=>name+' '+count).join(', '),options);
 const card=(title,subtitle,body,extra='',adminStyle=false)=>`<section class="card arta-performance-card ${adminStyle?'admin-insight-card':''} ${extra}"><div class="card-head"><div><h3>${title}</h3>${subtitle?`<div class="desc">${subtitle}</div>`:''}</div></div><div class="card-pad">${body}</div></section>`;
 const columns=(rows,label,options={})=>dashboardChart(rows.map(([label,count])=>({label,count})),'columns',label+': '+rows.map(([name,count])=>name+' '+count).join(', '),['var(--dashboard-chart-1,var(--accent))','var(--dashboard-chart-2,var(--text-soft))','var(--dashboard-chart-3,var(--accent))','var(--dashboard-chart-4,var(--text-soft))'],options);
 function renderSuperCurrentDeadlines(host,currentCounts,state='ready'){
  const card=host.querySelector('#artaCurrentDeadlines'),body=card?.querySelector('.card-pad');if(!body)return false;
  if(state==='loading'){body.innerHTML=UniServeUX.loadingStatus('Loading current deadlines');return true;}
  if(state==='error'){body.innerHTML='<p class="field-hint" role="alert">Current deadline data is unavailable.</p>';return true;}
  const definitions=[['Due today','due_today','due'],['Overdue','overdue','overdue'],['For verification','review_required','review']];
  const valid=currentCounts&&definitions.every(([,key])=>Object.prototype.hasOwnProperty.call(currentCounts,key)&&Number.isSafeInteger(currentCounts[key])&&currentCounts[key]>=0);
  if(!valid){body.innerHTML='<p class="field-hint" role="alert">Current deadline data is unavailable.</p>';return true;}
  const rows=definitions.map(([label,key,tone])=>[label,currentCounts[key],tone]),max=Math.max(1,...rows.map(([,count])=>count));
  body.innerHTML=`<div class="super-deadline-lollipop" role="group" aria-label="Current deadline counts">${rows.map(([label,count,tone])=>`<div class="super-deadline-item" role="img" aria-label="${label}: ${count}"><span class="super-deadline-track"><span class="super-deadline-stem super-deadline-${tone}" style="--share:${count/max*100}%"><span class="super-deadline-marker${count===0?' is-zero':''}">${count}</span></span></span><span class="super-deadline-label">${label}</span></div>`).join('')}</div>`;
  return true;
 }
 async function requestWithTimeout(path,milliseconds=15000){
  return UniServeUX.request(path,'GET',undefined,{signal:AbortSignal.timeout(milliseconds)});
 }
 function comparison(items,label){
  const valid=items.filter(item=>item.within+item.beyond>0);
  if(!valid.length)return '';
  const labeled=valid.flatMap(item=>[[`Within · ${item.service||item.name}`,item.within],[`Beyond · ${item.service||item.name}`,item.beyond]]);
  return bars(labeled,label);
 }
 window.mountArtaDashboard=async function(role,filters,refreshKey,scope){
  const host=document.querySelector(role==='admin'?'.admin-service-dashboard':'.system-overview');if(!host)return;
  if(!state[role])state[role]={period:'all',...periodBounds('all'),classification:'',service:'',personnel:''};
  if(filters)state[role]={...state[role],...filters};
  const selected=state[role],requestScope=role==='admin'?(scope||'performance'):null,query={from:selected.from,to:selected.to,classification:selected.classification,service:selected.service,personnel:role==='super'?selected.personnel:'',...(requestScope?{scope:requestScope}:{})};
  if(role==='admin'&&typeof window.setAdminOfficeInsightDateRange==='function')window.setAdminOfficeInsightDateRange(selected.from||'',selected.to||'');
  let panel=host.querySelector('#artaDashboard');if(!panel){panel=document.createElement('section');panel.id='artaDashboard';panel.className='dash-section';const slot=host.querySelector('#artaPerformanceSlot');if(slot)slot.append(panel);else host.append(panel);}
  const id=++requestId[role],hasRendered=panel.dataset.loaded==='true';let deadlineHandled=false;
  if(!hasRendered){if(role==='super')renderSuperCurrentDeadlines(host,null,'loading');panel.setAttribute('aria-busy','true');panel.innerHTML=`<section class="card arta-performance-card"><div class="card-head"><div><h3>Service Performance</h3></div></div><div class="card-pad"><span class="ux-skeleton-bar" style="width:46%" aria-hidden="true"></span><span class="ux-skeleton-bar" style="width:78%;margin-top:14px" aria-hidden="true"></span></div></section>`;}
  else panel.setAttribute('aria-busy','true');
  try{
   const params=new URLSearchParams(Object.entries(query).filter(([,v])=>v)),path='/arta-dashboard'+(params.size?'?'+params:''),requestKey=role+':'+(refreshKey==null?'manual':refreshKey)+':'+path,renderKey=refreshKey==null?null:role+':'+refreshKey+':'+path;
   if(renderKey&&renderGeneration[role]!==refreshKey){for(const key of renderData.keys())if(key.startsWith(role+':'))renderData.delete(key);renderGeneration[role]=refreshKey;}
   let data=renderKey?renderData.get(renderKey):null;
   if(!data){let pending=inFlight.get(requestKey);if(!pending){pending=requestWithTimeout(path).finally(()=>inFlight.delete(requestKey));inFlight.set(requestKey,pending);}data=await pending;if(renderKey)renderData.set(renderKey,data);}
   if(id!==requestId[role]||!panel.isConnected)return;
   options={services:(data.availableServices||data.services||[]).map(s=>[s.serviceKey,s.service]),personnel:(data.availablePersonnel||data.personnel||[]).filter(p=>p.id).map(p=>[p.id,p.name])};
   const c=data.counts,now=role==='super'?(data.currentCounts||{}):(data.currentCounts||data.counts);
   if(role==='super')deadlineHandled=renderSuperCurrentDeadlines(host,data.currentCounts);
   const workload=role==='admin'?[['My assigned',c.myAssigned],['Pending',c.pendingInProgress],['Extensions',c.pendingExtensions]]:[['Assigned',c.assigned],['Unassigned',c.unassigned],['Extensions',c.pendingExtensions],['Delays',c.documentedDelays]];
   const workloadChart=workload.some(row=>row[1])?columns(workload,'Workload indicators'):empty('No workload recorded in this period.');
   const completed=[['Within prescribed deadline',c.completed_within_deadline],['Beyond prescribed deadline',c.completed_beyond_deadline]];
   const processing=data.reliableCompleted?`<div class="arta-chart-summary"><strong>${data.onTimeRate===null?'Unavailable':esc(data.onTimeRate)+'%'}</strong><span>within prescribed deadline · ${data.reliableCompleted} measured completions</span></div>${dashboardChart(completed.map(([label,count])=>({label,count})),'segments','Prescribed service deadline outcomes',['var(--dashboard-chart-2,var(--accent))','var(--danger)'])}` : empty('No verified processing-time data is available.',role);
   const lifecycle=[['Active',c.active,'active'],['Completed',c.completed??0,'completed'],['Cancelled',c.cancelled??0,'cancelled'],['Disapproved',c.disapproved??0,'disapproved']];
   const lifecycleBars=dashboardBarChart(lifecycle.map(([label,count])=>({label,count})),'Transaction status: '+lifecycle.map(([label,count])=>label+' '+count).join(', '));
   const statusChart=`<div class="arta-status-overview"><div class="arta-status-total"><span>Total transactions</span><strong>${c.total}</strong></div>${lifecycleBars}<div class="arta-status-totals" aria-label="Processing measures">${[['Measurable',data.reliableCompleted],['For verification',c.review_required],['Processing status unavailable',c.unavailable],['Past original deadline',c.activeOriginalBeyond??0]].map(([label,value])=>`<span><small>${label}</small><strong>${value}</strong></span>`).join('')}</div></div>`;
   // The backend assigns one timing state per transaction, and increments review_required separately from active due_today/overdue states.
   const deadlineRows=[['Due today',now.due_today,'due_today'],['Overdue',now.overdue,'overdue'],['For verification',now.review_required,'review_required']];
   const deadlineColors=['var(--dashboard-chart-1, #2563eb)','var(--dashboard-chart-2, #00b894)','var(--dashboard-chart-3, #f5a623)'];
   const deadlineChart=dashboardChart(deadlineRows.map(([label,count])=>({label,count})),'donut','Processing deadlines: '+deadlineRows.map(([label,count])=>label+' '+count).join(', '),deadlineColors,{legendRow:(row,index,color)=>`<button type="button" class="chart-legend-row arta-deadline-legend-row" aria-label="${esc(row.label)}: ${row.count}. Open matching transactions." onclick="openArtaDashboardFilter('${role}','${deadlineRows[index][2]}')"><i style="background:${color}"></i><span>${esc(row.label)}</span><strong>${row.count}</strong></button>`});
   const satisfaction=data.csat.count?`<div class="arta-chart-summary"><strong>${esc(data.csat.average)} <small>/ 5</small></strong><span>${data.csat.count} evaluation${data.csat.count===1?'':'s'}</span></div>${columns([['Quality',data.csat.quality],['Timeliness',data.csat.timeliness],['Courtesy',data.csat.courtesy]],'Average client satisfaction ratings out of five',{max:5})}`:empty('No evaluations yet.');
   const comparisonGroups=[['Services',data.services,'Service completions within and beyond deadline'],...(role==='super'?[['Personnel',data.personnel,'Personnel completions within and beyond deadline']]:[])].map(([title,items,label])=>({title,chart:comparison(items,label)})).filter(group=>group.chart);
   const performance=comparisonGroups.length?`<div class="arta-comparisons">${comparisonGroups.map(group=>`<div><h4>${group.title}</h4>${group.chart}</div>`).join('')}</div>`:empty('No verified processing-time data is available.',role);
    const activeFilterCount=[selected.from||selected.to,selected.classification,selected.service,role==='super'?selected.personnel:''].filter(Boolean).length;
    const servicePanels=role==='super'?`<section class="service-performance-group"><h4 class="service-performance-group-title">Service Activity</h4><div class="arta-performance-grid">${card('Workload','Transaction volume',workloadChart)}</div></section><section class="service-performance-group"><h4 class="service-performance-group-title">Processing and Quality</h4><div class="arta-performance-grid">${card('Processing performance','Transaction processing times',processing)}${card('Processing status','Current transaction deadlines',statusChart)}${card('Service and personnel','Completed transactions within and beyond deadline',performance)}${card('Service evaluations','Average rating and criterion scores',satisfaction)}</div></section>`:'';
   panel.innerHTML=`<section aria-labelledby="artaPerformanceHeading"><div class="super-service-head"><h3 class="overview-section-title" id="artaPerformanceHeading">Service Performance</h3><div class="arta-toolbar"><details class="staff-filter-popover arta-filter-popover" id="artaDashFilterPopover"><summary class="staff-filter-trigger" aria-label="Service performance filters"><span>${icon('sliders',16)} Filters</span><span id="artaDashFilterCount" class="staff-filter-count"${activeFilterCount?'':' hidden'}>${activeFilterCount}</span></summary><div class="staff-filter-panel"><div class="staff-filter-fields"><div class="staff-filter-date-label">Date range</div><label class="staff-filter-field"><span>From</span><input type="date" id="artaDashFrom" aria-label="From date"></label><label class="staff-filter-field"><span>To</span><input type="date" id="artaDashTo" aria-label="To date"></label>${select('Classification','artaDashClass',[['Simple','Simple'],['Complex','Complex'],['Highly Technical','Highly Technical']],'All classifications')}${select('Service','artaDashService',options.services,'All Services')}${role==='super'?select('Personnel','artaDashPersonnel',options.personnel,'All personnel'):''}</div><p class="staff-filter-error" id="artaDashError" role="alert"></p><div class="staff-filter-actions"><button type="button" class="btn btn-ghost btn-sm" onclick="resetArtaDashboardFilters('${role}')">Reset</button><button type="button" class="btn btn-primary btn-sm" onclick="applyArtaDashboardFilters('${role}')">Apply</button></div></div></details></div></div>${servicePanels}</section>`;
   panel.dataset.loaded='true';panel.removeAttribute('aria-busy');
    const formatDate=value=>{if(!value)return '';const date=new Date(value+'T12:00:00+08:00');return Number.isNaN(+date)?value:new Intl.DateTimeFormat('en-US',{timeZone:'Asia/Manila',month:'short',day:'numeric',year:'numeric'}).format(date);};
    const dateSummary=selected.from||selected.to?(selected.from&&selected.to&&selected.from===selected.to?formatDate(selected.from):`${selected.from?formatDate(selected.from):'Beginning'} – ${selected.to?formatDate(selected.to):'Present'}`):'All dates';
    const serviceSummary=selected.service?(options.services.find(([key])=>key===selected.service)?.[1]||selected.service):'All Services';
    window.artaDashboardFilters={...selected,services:options.services};
    panel.querySelector('.super-service-head')?.insertAdjacentHTML('afterend',`<p class="arta-performance-summary"><span>${esc(dateSummary+' · '+serviceSummary)}</span><span class="arta-performance-disclaimer">Operational indicators; not official ARTA reporting formulas.</span></p>`);
    if(role==='admin'){
     const activityGrid=document.getElementById('adminServiceActivityGrid'),qualityGrid=document.getElementById('adminServiceQualityGrid');
     activityGrid?.querySelectorAll('.arta-admin-performance-injected').forEach(element=>element.remove());qualityGrid?.querySelectorAll('.arta-admin-performance-injected,.arta-admin-performance-error').forEach(element=>element.remove());
     if(activityGrid)activityGrid.insertAdjacentHTML('afterbegin',card('Workload','Transaction volume',workloadChart,'arta-admin-performance-injected',true));
     if(qualityGrid&&requestScope==='performance')qualityGrid.insertAdjacentHTML('afterbegin',card('Processing performance','Transaction processing times',processing,'arta-admin-performance-injected arta-admin-processing-card',true)+card('Service performance','Completed transactions within and beyond deadline',performance,'arta-admin-performance-injected arta-admin-service-card',true));
    }
   panel.classList.toggle('arta-super-dashboard',role==='super');
   const toolbar=panel.querySelector('.arta-toolbar');
   const heading=panel.querySelector('#artaPerformanceHeading');
   if(role==='super'&&heading){heading.id='superServicePerformanceHeading';heading.closest('section')?.setAttribute('aria-labelledby','superServicePerformanceHeading');}
   if(toolbar&&!toolbar.children.length)toolbar.remove();
   const attention=host.querySelector('#artaCurrentDeadlines')||(role==='admin'?document.getElementById('artaCurrentDeadlines'):null);
   const attentionBody=`<div class="arta-quick-links" aria-label="Current transaction shortcuts"><button class="deadline-due" type="button" onclick="openArtaDashboardFilter('${role}','due_today')">Due today <strong>${now.due_today}</strong></button><button class="deadline-overdue" type="button" onclick="openArtaDashboardFilter('${role}','overdue')">Overdue <strong>${now.overdue}</strong></button><button class="deadline-review" type="button" onclick="openArtaDashboardFilter('${role}','review_required')">For verification <strong>${now.review_required}</strong></button></div>`;
   const deadlineCounts=role==='admin'?document.querySelector('#artaCurrentDeadlines .arta-deadline-counts'):null;
   const statusSlot=role==='admin'?document.getElementById('artaProcessingStatusSlot'):null;
   if(deadlineCounts)deadlineCounts.innerHTML=deadlineChart;
   if(statusSlot)statusSlot.innerHTML=statusChart;
   if(attention&&!deadlineCounts&&role==='admin'){const body=attention.querySelector('.card-pad');if(body)body.innerHTML=attentionBody;}
   else if(!attention&&role==='admin'){const live=document.createElement('section');live.id='artaCurrentDeadlines';live.className='card arta-current-deadlines';live.setAttribute('aria-label','Current deadlines');live.setAttribute('aria-live','polite');live.innerHTML=`<div class="card-head"><div><h3>Current deadlines</h3></div></div><div class="card-pad">${attentionBody}</div>`;const slot=host.querySelector('#artaCurrentDeadlinesSlot');if(slot)slot.append(live);else{const metrics=host.querySelector('.analytics-metrics')?.closest('.dash-section');if(metrics)metrics.after(live);else panel.before(live);}}
   let ratings=document.getElementById('artaClientRatings');
   if(role==='super'){ratings?.remove();}
   else if(requestScope==='performance'){if(!ratings){ratings=document.createElement('section');ratings.id='artaClientRatings';ratings.className='card arta-client-ratings admin-insight-card admin-feedback-card';const grid=host.querySelector('#adminServiceQualityGrid')||host.querySelector('.admin-insights-grid');if(grid)grid.append(ratings);else host.append(ratings);}ratings.hidden=false;ratings.innerHTML=`<div class="card-head"><div><h3>Service evaluations</h3></div></div><div class="card-pad">${satisfaction}</div>`;}
   else if(ratings){ratings.hidden=true;ratings.replaceChildren?.();}
   for(const [key,element] of Object.entries({from:'artaDashFrom',to:'artaDashTo',classification:'artaDashClass',service:'artaDashService',personnel:'artaDashPersonnel'})){const field=document.getElementById(element);if(field)field.value=selected[key]||'';}
  }catch(e){
   if(id!==requestId[role]||!panel.isConnected)return;
   panel.removeAttribute('aria-busy');
   if(hasRendered){if(!panel.querySelector('.arta-refresh-warning'))panel.insertAdjacentHTML('afterbegin','<p class="arta-refresh-warning" role="status">Updates are temporarily unavailable. The displayed information may not be current.</p>');return;}
   if(role==='admin'&&requestScope==='performance'){
    const grid=document.getElementById('adminServiceQualityGrid');grid?.querySelectorAll('.arta-admin-performance-injected,.arta-admin-performance-error').forEach(element=>element.remove());
    if(grid)grid.insertAdjacentHTML('afterbegin','<section class="card admin-insight-card arta-admin-performance-error"><div class="card-pad" role="alert">Processing and quality data is unavailable. <button type="button" class="btn btn-ghost btn-sm" onclick="loadAdminArtaPerformance()">Retry</button></div></section>');
    const ratings=document.getElementById('artaClientRatings');if(ratings)ratings.hidden=true;return;
   }
   panel.innerHTML=`<div class="card"><div class="card-pad" role="alert">Service performance is unavailable. <button type="button" class="btn btn-ghost btn-sm" onclick="mountArtaDashboard('${role}')">Retry</button></div></div>`;
   if(role==='super'&&!deadlineHandled)renderSuperCurrentDeadlines(host,null,'error');
   const counts=document.querySelector('#artaCurrentDeadlines .arta-deadline-counts');if(counts)counts.innerHTML='<p class="field-hint" role="status">Current deadline data is unavailable.</p>';
   const status=document.getElementById('artaProcessingStatusSlot');if(status)status.innerHTML='<p class="field-hint" role="status">Transaction status is unavailable.</p>';
  }
 };
 window.loadAdminArtaPerformance=()=>window.mountArtaDashboard('admin',undefined,window.adminDashboardRequestVersion,'performance');
 window.setArtaDashboardPeriod=(role,period)=>{if(!['all','daily','weekly','monthly','quarterly','custom'].includes(period))return;if(period==='custom'){const filters=document.getElementById('artaDashFilterPopover');if(filters)filters.open=true;return;}return window.mountArtaDashboard(role,{period,...periodBounds(period)});};
 window.applyArtaDashboardFilters=role=>{const val=id=>document.getElementById(id)?.value||'',from=val('artaDashFrom'),to=val('artaDashTo');if(from&&to&&from>to){const error=document.getElementById('artaDashError');if(error)error.textContent='The start date must be on or before the end date.';return;}const previous=state[role];return window.mountArtaDashboard(role,{from,to,period:from===previous.from&&to===previous.to?previous.period:'custom',classification:val('artaDashClass'),service:val('artaDashService'),personnel:role==='super'?val('artaDashPersonnel'):''});};
 window.resetArtaDashboardFilters=role=>{const period=role==='admin'?(window.adminAnalyticsPeriod||'all'):'all';return window.mountArtaDashboard(role,{period,...periodBounds(period),classification:'',service:'',personnel:''});};
 window.openArtaDashboardFilter=async(role,filter)=>{if(role==='admin'){await navigate('transactions');if(typeof setTxnFilter==='function')setTxnFilter('my');if(typeof setArtaFilter==='function')setArtaFilter(['approaching','due_today','overdue','completed_within_deadline','completed_beyond_deadline','review_required','unavailable'].includes(filter)?filter:'all');}else{navigate('reports');await renderPersonnelTransactions();const timing=document.getElementById('superArtaFilter'),assignment=document.getElementById('assignmentFilter');if(timing&&['approaching','due_today','overdue','completed_within_deadline','completed_beyond_deadline','review_required','unavailable'].includes(filter))timing.value=filter;if(assignment&&['assigned','unassigned'].includes(filter))assignment.value=filter;renderPersonnelRows();}};
})();
