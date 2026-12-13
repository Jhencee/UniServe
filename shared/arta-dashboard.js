(function(){
 const esc=x=>escapeHtml(String(x??''));let options={services:[],personnel:[]},requestId={admin:0,super:0};const inFlight=new Map(),renderData=new Map(),renderGeneration={admin:null,super:null};
 const state={admin:null,super:null};
 const today=()=>{const p=new Intl.DateTimeFormat('en-CA',{timeZone:'Asia/Manila',year:'numeric',month:'2-digit',day:'2-digit'}).formatToParts(new Date());return ['year','month','day'].map(k=>p.find(v=>v.type===k).value).join('-');};
 function periodBounds(period){if(period==='all')return {from:'',to:''};const end=today(),d=new Date(end+'T00:00:00Z');if(period==='weekly')d.setUTCDate(d.getUTCDate()-(d.getUTCDay()+6)%7);if(period==='monthly')d.setUTCDate(1);if(period==='quarterly'){d.setUTCDate(1);d.setUTCMonth(Math.floor(d.getUTCMonth()/3)*3);}return {from:d.toISOString().slice(0,10),to:end};}
 const select=(label,id,items,all)=>`<label class="staff-filter-field staff-filter-field-full"><span>${label}</span><select id="${id}"><option value="">${all||'All'}</option>${items.map(([v,t])=>`<option value="${esc(v)}">${esc(t)}</option>`).join('')}</select></label>`;
 const empty=message=>`<div class="arta-chart-empty" role="status"><svg viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="14" width="4" height="7" rx="1"/><rect x="10" y="9" width="4" height="12" rx="1"/><rect x="17" y="5" width="4" height="16" rx="1"/></svg><span>${esc(message)}</span></div>`;
 const card=(title,subtitle,body,extra='',adminStyle=false)=>`<section class="card arta-performance-card ${adminStyle?'admin-insight-card':''} ${extra}"><div class="card-head"><div><h3>${title}</h3>${subtitle?`<div class="desc">${subtitle}</div>`:''}</div></div><div class="card-pad">${body}</div></section>`;
 const columns=(rows,label,options={})=>dashboardChart(rows.map(([label,count])=>({label,count})),'columns',label+': '+rows.map(([name,count])=>name+' '+count).join(', '),['var(--dashboard-chart-1,var(--accent))','var(--dashboard-chart-2,var(--text-soft))','var(--dashboard-chart-3,var(--accent))','var(--dashboard-chart-4,var(--text-soft))'],options);
// Counts that ask for action are shown as clickable tiles, not charts. rows: [label,count,onclick,tone]
 window.dashboardAttentionTiles=rows=>rows.map(([name,count,action,tone])=>{const value=Number(count)||0;return '<button type="button" class="staff-attention-item'+(value&&tone?' tone-'+tone:'')+'" onclick="'+esc(action)+'" aria-label="'+esc(name)+': '+value+'. Open the list."><span class="lbl">'+esc(name)+'</span><strong class="val">'+value+'</strong></button>';}).join('');
 const deadlineTiles=(role,counts)=>window.dashboardAttentionTiles([['Overdue',counts.overdue,"openArtaDashboardFilter('"+role+"','overdue')",'danger'],['Due today',counts.due_today,"openArtaDashboardFilter('"+role+"','due_today')",'warn'],['For verification',counts.review_required,"openArtaDashboardFilter('"+role+"','review_required')"]]);
 function renderSuperCurrentDeadlines(host,currentCounts,state='ready'){
  const card=host.querySelector('#artaCurrentDeadlines'),body=card?.querySelector('.staff-attention-set,.card-pad');if(!body)return false;
  if(state==='loading'){body.innerHTML=UniServeUX.loadingStatus('Loading current deadlines');return true;}
  if(state==='error'){body.innerHTML='<p class="field-hint" role="alert">Current deadline data is unavailable.</p>';return true;}
  const definitions=[['Due today','due_today','due'],['Overdue','overdue','overdue'],['For verification','review_required','review']];
  const valid=currentCounts&&definitions.every(([,key])=>Object.prototype.hasOwnProperty.call(currentCounts,key)&&Number.isSafeInteger(currentCounts[key])&&currentCounts[key]>=0);
  if(!valid){body.innerHTML='<p class="field-hint" role="alert">Current deadline data is unavailable.</p>';return true;}
  body.innerHTML=deadlineTiles('super',currentCounts);
  return true;
 }
 async function requestWithTimeout(path,milliseconds=15000){
  return UniServeUX.request(path,'GET',undefined,{signal:AbortSignal.timeout(milliseconds)});
 }
 function comparison(items,label){
  const valid=items.filter(item=>(Number(item.within)||0)+(Number(item.beyond)||0)>0);
  if(!valid.length)return '';
  const max=Math.max(1,...valid.map(item=>(Number(item.within)||0)+(Number(item.beyond)||0)));
  const summary=valid.map(item=>`${item.service||item.name}: within applicable deadline ${Number(item.within)||0}, beyond applicable deadline ${Number(item.beyond)||0}`).join('; ');
  const measure=(count,kind)=>`<div class="arta-comparison-measure"><span class="arta-comparison-track"><span class="arta-comparison-fill ${kind}" style="width:${Math.max(0,Number(count)||0)/max*100}%"></span></span><strong>${Number(count)||0}</strong></div>`;
  return `<div class="arta-grouped-comparison" role="img" aria-label="${esc(label)}. ${esc(summary)}"><div class="arta-comparison-legend"><span><i class="within"></i>Within applicable deadline</span><span><i class="beyond"></i>Beyond applicable deadline</span></div><div class="arta-comparison-list">${valid.map(item=>`<div class="arta-comparison-row"><span class="arta-comparison-name" title="${esc(item.service||item.name)}">${esc(item.service||item.name)}</span><div class="arta-comparison-measures">${measure(item.within,'within')}${measure(item.beyond,'beyond')}</div></div>`).join('')}</div></div>`;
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
   const requestStatusRows=[['Active',Number(c.active)||0],['Completed',Number(c.completed)||0],['Cancelled',Number(c.cancelled)||0],['Declined',Number(c.disapproved)||0]];
   const requestStatusTotal=requestStatusRows.reduce((sum,[,count])=>sum+count,0);
   const requestStatusChart=dashboardChart(requestStatusRows.map(([label,count])=>({label,count})),'donut',`Transaction counts by status: ${requestStatusRows.map(([label,count])=>`${label} ${count}`).join(', ')}`,['var(--dashboard-chart-1,var(--accent))','var(--dashboard-chart-6,#36815f)','var(--dashboard-chart-3,var(--text-soft))','var(--danger)'],{centerValue:requestStatusTotal,centerLabel:'requests'});
   const serviceVolumeRows=(data.services||[]).map(item=>({label:item.service||item.serviceKey||'Service',count:Number(item.total)||0})).sort((a,b)=>b.count-a.count);
   const serviceVolumeTotal=Number(c.total)||0;
   const serviceVolumeChart=serviceVolumeRows.length?`<div class="arta-service-volume">${dashboardBarChart(serviceVolumeRows,'Requests by service',{colors:['var(--dashboard-chart-1,var(--accent))','var(--dashboard-chart-2,#00b894)','var(--dashboard-chart-3,#e84d96)','var(--dashboard-chart-4,#f5b700)','var(--dashboard-chart-5,#f47721)','var(--dashboard-chart-6,#00a86b)']})}<p class="arta-chart-note">${serviceVolumeTotal} request${serviceVolumeTotal===1?'':'s'} in the selected period</p></div>`:empty('No requests in the selected period.');
   const completed=[['Within applicable deadline',c.completed_within_deadline],['Beyond applicable deadline',c.completed_beyond_deadline]];
   const processingRate=data.onTimeRate!==null&&data.onTimeRate!==undefined&&Number.isFinite(Number(data.onTimeRate))?Number(data.onTimeRate):null;
   const processing=data.reliableCompleted>0&&processingRate!==null?`<div class="arta-processing-performance">${dashboardChart(completed.map(([label,count])=>({label,count})),'donut',`Applicable deadline outcomes among ${data.reliableCompleted} measured completions: ${completed.map(([name,count])=>name+' '+count).join(', ')}`,['var(--super-chart-2,var(--dashboard-chart-2))','var(--super-chart-5,var(--dashboard-chart-5))'],{centerValue:esc(processingRate)+'%',centerLabel:'within deadline'})}<p class="arta-processing-measured">${data.reliableCompleted} measured completions</p></div>` : empty('No verified processing-time data is available.');
   // Current ARTA CSM results: overall score = share of SQD1-SQD8 answers rated 4-5 (N/A excluded), computed by the server.
   const csat=data.csat||{},csmCount=Number(csat.count)||0,csmScore=csat.overallScore===null||csat.overallScore===undefined||!Number.isFinite(Number(csat.overallScore))?null:Number(csat.overallScore);
   const csmServices=(csat.services||[]).filter(item=>item&&item.overallScore!==null&&item.overallScore!==undefined&&Number.isFinite(Number(item.overallScore))).map(item=>({label:item.service||item.serviceKey||'Service',count:Number(item.overallScore)}));
   const legacyCount=Number(csat.legacy?.count)||0,legacyNote=legacyCount?`<p class="arta-chart-note">${legacyCount} historical star rating${legacyCount===1?'':'s'} from the former form ${legacyCount===1?'is':'are'} not included in the CSM score.</p>`:'';
   const csmScoreChart=csmScore===null?empty('CSM score not measurable (all answers N/A)'):dashboardChart([{label:'Agree or strongly agree',count:csmScore},{label:'Other valid responses',count:Math.max(0,100-csmScore)}],'donut','CSM valid answers by rating',['var(--success,#36815f)','var(--text-soft)'],{centerValue:csmScore.toFixed(1)+'%',centerLabel:'positive'});
   const csmServiceScoreList=csmServices.length?`<div class="arta-csm-service-scores" aria-label="CSM score by service"><h4>By service</h4>${csmServices.map(item=>`<div><span title="${esc(item.label)}">${esc(item.label)}</span><strong>${esc(item.count.toFixed(1))}%</strong></div>`).join('')}</div>`:'';
   const satisfaction=csmCount?`<div class="arta-csm-content"><div class="arta-chart-summary"><span>${csmCount} CSM response${csmCount===1?'':'s'}</span></div>${csmScoreChart}${csmServiceScoreList}${legacyNote}</div>`:`<div class="arta-csm-content">${empty('No CSM survey responses yet.')}${legacyNote}</div>`;
   const comparisonGroups=[['Services',data.services,'Service completions within and beyond applicable deadline'],...(role==='super'?[['Personnel',data.personnel,'Personnel completions within and beyond applicable deadline']]:[])].map(([title,items,label])=>({title,chart:comparison(items,label)})).filter(group=>group.chart);
   const performance=comparisonGroups.length?`<div class="arta-comparisons">${comparisonGroups.map(group=>`<div><h4>${group.title}</h4>${group.chart}</div>`).join('')}</div>`:empty('No verified processing-time data is available.',role);
    const activeFilterCount=[selected.from||selected.to,selected.classification,selected.service,role==='super'?selected.personnel:''].filter(Boolean).length;
   const servicePanels=role==='super'?`<section class="service-performance-group"><div class="arta-performance-grid">${card('Requests by status','Transaction status counts in the selected period',requestStatusChart)}${card('Service evaluations','Client Satisfaction Measurement (CSM) overall score',satisfaction)}${card('Workload','Transaction volume',workloadChart)}${card('Requests by service','Transaction volume by service',serviceVolumeChart)}</div></section>`:'';
   panel.innerHTML=`<section aria-labelledby="artaPerformanceHeading"><div class="super-service-head"><h3 class="overview-section-title" id="artaPerformanceHeading">Service Performance</h3><div class="arta-toolbar"><details class="staff-filter-popover arta-filter-popover" id="artaDashFilterPopover"><summary class="staff-filter-trigger" aria-label="Service performance filters"><span>${icon('sliders',16)} Filters</span><span id="artaDashFilterCount" class="staff-filter-count"${activeFilterCount?'':' hidden'}>${activeFilterCount}</span></summary><div class="staff-filter-panel"><div class="staff-filter-fields"><div class="staff-filter-date-label">Date range</div><label class="staff-filter-field"><span>From</span><input type="date" id="artaDashFrom" aria-label="From date"></label><label class="staff-filter-field"><span>To</span><input type="date" id="artaDashTo" aria-label="To date"></label>${select('Classification','artaDashClass',[['Simple','Simple'],['Complex','Complex'],['Highly Technical','Highly Technical']],'All classifications')}${select('Service','artaDashService',options.services,'All Services')}${role==='super'?select('Personnel','artaDashPersonnel',options.personnel,'All personnel'):''}</div><p class="staff-filter-error" id="artaDashError" role="alert"></p><div class="staff-filter-actions"><button type="button" class="btn btn-ghost btn-sm" onclick="resetArtaDashboardFilters('${role}')">Reset</button><button type="button" class="btn btn-primary btn-sm" onclick="applyArtaDashboardFilters('${role}')">Apply</button></div></div></details></div></div>${servicePanels}</section>`;
   panel.dataset.loaded='true';panel.removeAttribute('aria-busy');
    window.artaDashboardFilters={...selected,services:options.services};
    if(role==='admin'){
     const activityGrid=document.getElementById('adminServiceActivityGrid'),qualityGrid=document.getElementById('adminServiceQualityGrid');
     activityGrid?.querySelectorAll('.arta-admin-performance-injected').forEach(element=>element.remove());qualityGrid?.querySelectorAll('.arta-admin-performance-injected,.arta-admin-performance-error').forEach(element=>element.remove());
     if(qualityGrid&&requestScope==='performance')qualityGrid.insertAdjacentHTML('afterbegin',card('Requests by status','Transaction counts in the selected period',requestStatusChart,'arta-admin-performance-injected arta-admin-processing-card',true));
    }
   panel.classList.toggle('arta-super-dashboard',role==='super');
   const toolbar=panel.querySelector('.arta-toolbar');
   const heading=panel.querySelector('#artaPerformanceHeading');
   if(role==='super'&&heading){heading.id='superServicePerformanceHeading';heading.closest('section')?.setAttribute('aria-labelledby','superServicePerformanceHeading');}
   if(toolbar&&!toolbar.children.length)toolbar.remove();
   const attention=host.querySelector('#artaCurrentDeadlines')||(role==='admin'?document.getElementById('artaCurrentDeadlines'):null);
   const attentionBody=`<div class="arta-quick-links" aria-label="Current transaction shortcuts"><button class="deadline-due" type="button" onclick="openArtaDashboardFilter('${role}','due_today')">Due today <strong>${now.due_today}</strong></button><button class="deadline-overdue" type="button" onclick="openArtaDashboardFilter('${role}','overdue')">Overdue <strong>${now.overdue}</strong></button><button class="deadline-review" type="button" onclick="openArtaDashboardFilter('${role}','review_required')">For verification <strong>${now.review_required}</strong></button></div>`;
   const deadlineCounts=role==='admin'?document.querySelector('#artaCurrentDeadlines .arta-deadline-counts'):null;
   if(deadlineCounts)deadlineCounts.innerHTML=deadlineTiles('admin',now);
   if(attention&&!deadlineCounts&&role==='admin'){const body=attention.querySelector('.card-pad');if(body)body.innerHTML=attentionBody;}
   else if(!attention&&role==='admin'){const live=document.createElement('section');live.id='artaCurrentDeadlines';live.className='card arta-current-deadlines';live.setAttribute('aria-label','Current deadlines');live.setAttribute('aria-live','polite');live.innerHTML=`<div class="card-head"><div><h3>Current deadlines</h3></div></div><div class="card-pad">${attentionBody}</div>`;const slot=host.querySelector('#artaCurrentDeadlinesSlot');if(slot)slot.append(live);else{const metrics=host.querySelector('.analytics-metrics')?.closest('.dash-section');if(metrics)metrics.after(live);else panel.before(live);}}
   let ratings=document.getElementById('artaClientRatings');
   if(role==='super'){ratings?.remove();}
   else if(requestScope==='performance'){if(!ratings){ratings=document.createElement('section');ratings.id='artaClientRatings';ratings.className='card arta-client-ratings admin-insight-card admin-feedback-card';const grid=host.querySelector('#adminServiceQualityGrid')||host.querySelector('.admin-insights-grid');if(grid)grid.append(ratings);else host.append(ratings);}ratings.hidden=false;ratings.innerHTML=`<div class="card-head"><div><h3>Requests by service</h3></div><div class="desc">Transaction volume by service</div></div><div class="card-pad">${serviceVolumeChart}</div>`;}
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
  }
 };
 window.loadAdminArtaPerformance=()=>window.mountArtaDashboard('admin',undefined,window.adminDashboardRequestVersion,'performance');
 window.setArtaDashboardPeriod=(role,period)=>{if(!['all','daily','weekly','monthly','quarterly','custom'].includes(period))return;if(period==='custom'){const filters=document.getElementById('artaDashFilterPopover');if(filters)filters.open=true;return;}return window.mountArtaDashboard(role,{period,...periodBounds(period)});};
 window.applyArtaDashboardFilters=role=>{const val=id=>document.getElementById(id)?.value||'',from=val('artaDashFrom'),to=val('artaDashTo');if(from&&to&&from>to){const error=document.getElementById('artaDashError');if(error)error.textContent='The start date must be on or before the end date.';return;}const previous=state[role];return window.mountArtaDashboard(role,{from,to,period:from===previous.from&&to===previous.to?previous.period:'custom',classification:val('artaDashClass'),service:val('artaDashService'),personnel:role==='super'?val('artaDashPersonnel'):''});};
 window.resetArtaDashboardFilters=role=>{const period=role==='admin'?(window.adminAnalyticsPeriod||'all'):'all';return window.mountArtaDashboard(role,{period,...periodBounds(period),classification:'',service:'',personnel:''});};
 window.openArtaDashboardFilter=async(role,filter)=>{if(role==='admin'){const processing=['within_deadline','approaching','due_today','overdue','review_required','unavailable'].includes(filter)?filter:'all',serviceKey=state.admin?.service||'',service=serviceKey?((options.services.find(([key])=>key===serviceKey)||[])[1]||''):'';if(typeof openAssignmentsWithContext==='function'){await openAssignmentsWithContext({processing,service});return;}await navigate('transactions');}else if(typeof openPersonnelTransactionsWithContext==='function'){openPersonnelTransactionsWithContext({timing:['approaching','due_today','overdue','completed_within_deadline','completed_beyond_deadline','review_required','unavailable'].includes(filter)?filter:'all',assignment:['assigned','unassigned'].includes(filter)?filter:'all'});}};
})();
