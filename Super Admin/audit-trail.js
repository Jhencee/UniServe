let centralAuditRows = [];
let centralAuditPage = 1;
let centralAuditRequest=0;
let centralAuditFilterTimer;
let centralAuditSearch='';
let centralAuditActors=[];
let centralAuditAppliedFilters={from:'',to:'',category:'',actor:'',role:''};
let centralAuditDraftFilters={...centralAuditAppliedFilters};
function queueCentralAuditFilter(){centralAuditSearch=(document.getElementById('centralAuditQ')?.value||'').trim();clearTimeout(centralAuditFilterTimer);centralAuditRequest++;centralAuditPage=1;centralAuditFilterTimer=setTimeout(loadCentralAudit,350);}
function centralAuditFilterCount(){return Number(Boolean(centralAuditAppliedFilters.from||centralAuditAppliedFilters.to))+Number(Boolean(centralAuditAppliedFilters.category))+Number(Boolean(centralAuditAppliedFilters.actor))+Number(Boolean(centralAuditAppliedFilters.role));}
function updateCentralAuditFilterCount(){const badge=document.querySelector('.central-audit-filter-popover .staff-filter-count'),count=centralAuditFilterCount();if(badge){badge.textContent=count||'';badge.hidden=!count;}}
function syncCentralAuditFilterDraft(){centralAuditDraftFilters={...centralAuditAppliedFilters};for(const [key,id]of [['from','centralAuditDraftFrom'],['to','centralAuditDraftTo'],['category','centralAuditDraftCategory'],['actor','centralAuditDraftActor'],['role','centralAuditDraftRole']]){const field=document.getElementById(id);if(field)field.value=centralAuditDraftFilters[key]||'';}}
function resetCentralAuditFilterDraft(){centralAuditDraftFilters={from:'',to:'',category:'',actor:'',role:''};for(const id of ['centralAuditDraftFrom','centralAuditDraftTo','centralAuditDraftCategory','centralAuditDraftActor','centralAuditDraftRole']){const field=document.getElementById(id);if(field)field.value='';}}
function applyCentralAuditFilters(){const from=document.getElementById('centralAuditDraftFrom')?.value||'',to=document.getElementById('centralAuditDraftTo')?.value||'',category=document.getElementById('centralAuditDraftCategory')?.value||'',actor=document.getElementById('centralAuditDraftActor')?.value||'',role=document.getElementById('centralAuditDraftRole')?.value||'';if(from&&to&&from>to){toast('The start date must be on or before the end date.','err');return;}centralAuditAppliedFilters={from,to,category,actor,role};const popover=document.querySelector('.central-audit-filter-popover');if(popover)popover.open=false;centralAuditPage=1;updateCentralAuditFilterCount();loadCentralAudit();}
function centralAuditFilterPopoverHtml(){const count=centralAuditFilterCount();return `<details class="staff-filter-popover central-audit-filter-popover" ontoggle="if(this.open)syncCentralAuditFilterDraft()"><summary class="staff-filter-trigger"><span>${icon('sliders',16)} Filters</span><span class="staff-filter-count"${count?'':' hidden'}>${count||''}</span></summary><div class="staff-filter-panel"><div class="staff-filter-fields"><div class="staff-filter-date-label">Date range</div><label class="staff-filter-field"><span>From</span><input id="centralAuditDraftFrom" type="date" aria-label="From date"></label><label class="staff-filter-field"><span>To</span><input id="centralAuditDraftTo" type="date" aria-label="To date"></label><label class="staff-filter-field staff-filter-field-full"><span>Category</span><select id="centralAuditDraftCategory" aria-label="Category"><option value="">All categories</option>${['Authentication','Accounts','Queue','Appointments','Transactions','Settings','Confidential','Data','Messages','Feedback','Announcements','System'].map(c=>`<option value="${escapeHtml(c)}">${escapeHtml(c)}</option>`).join('')}</select></label><label class="staff-filter-field staff-filter-field-full"><span>Role</span><select id="centralAuditDraftRole" aria-label="Staff role"><option value="">All roles</option><option value="ADMIN">Admin</option><option value="SUPER_ADMIN">Super Admin</option></select></label><label class="staff-filter-field staff-filter-field-full"><span>Account</span><select id="centralAuditDraftActor" aria-label="Staff account"><option value="">All accounts</option>${centralAuditActors.map(u=>{const role=u.role==='SUPER_ADMIN'?'Super Admin':u.role==='ADMIN'?'Admin':'Former account';const ident=[u.email,role].filter(Boolean).join(' · ');const countLabel=u.activityCount?`${u.activityCount} recorded ${u.activityCount===1?'activity':'activities'}`:'No recorded activities';return `<option value="${escapeHtml(u.id)}">${escapeHtml(u.name)}${ident?' — '+escapeHtml(ident):''} (${escapeHtml(countLabel)})</option>`;}).join('')}</select></label></div><div class="staff-filter-actions"><button type="button" class="btn btn-ghost btn-sm" onclick="resetCentralAuditFilterDraft()">Reset</button><button type="button" class="btn btn-primary btn-sm" onclick="applyCentralAuditFilters()">Apply</button></div></div></details>`;}
function clearCentralAuditReview(){
  globalThis.centralAuditReview=null;centralAuditPage=1;centralAuditSearch='';centralAuditAppliedFilters={from:'',to:'',category:'',actor:'',role:''};centralAuditDraftFilters={...centralAuditAppliedFilters};
  for(const id of ['centralAuditQ','centralAuditDraftFrom','centralAuditDraftTo','centralAuditDraftCategory','centralAuditDraftActor','centralAuditDraftRole']){const field=document.getElementById(id);if(field)field.value='';}
  updateCentralAuditFilterCount();
  loadCentralAudit();
}
async function renderCentralAudit() {
  const host=document.getElementById('content');
  let panel=document.getElementById('centralAudit');
  if(!panel){panel=document.createElement('div');panel.id='centralAudit';panel.className='card ux-audit';host.appendChild(panel);
    panel.innerHTML=`<div class="card-head"><div><h3>Audit Trail</h3><div class="desc">Monitor administrative activities and record changes.</div></div><div class="audit-header-actions"><button class="btn btn-primary btn-sm" onclick="UniServeUX.runButtonAction(this,'Preparing report…',()=>exportCentralAudit('print'))">${icon('print',14)} Print Report</button><button class="btn btn-ghost btn-sm" onclick="UniServeUX.runButtonAction(this,'Preparing Excel…',()=>exportCentralAudit('xlsx'))">${icon('download',14)} Download Excel</button></div></div>
      <div class="audit-search-toolbar"><div class="search-box">${icon('search',15)}<input id="centralAuditQ" aria-label="Search staff account, email, action or record" placeholder="Search staff account, email, action or record" value="${escapeHtml(centralAuditSearch)}" oninput="queueCentralAuditFilter()"></div>${centralAuditFilterPopoverHtml()}</div>
      <div class="table-wrap"><table class="audit-records-table"><thead><tr><th>When</th><th>Staff member</th><th>Category</th><th>What happened</th><th>Record</th><th>Actions</th></tr></thead><tbody id="centralAuditBody"></tbody></table></div><div class="audit-pagination" id="centralAuditPager"></div>`;
  }
  await UniServeUX.syncAudit();
  await loadCentralAudit();
}
async function loadCentralAudit(background=false){
  const requestNumber=++centralAuditRequest;
  const body=document.getElementById('centralAuditBody');if(!body)return;
  if(!background){centralAuditRows=[];body.closest('table')?.setAttribute('aria-busy','true');body.innerHTML=UniServeUX.tableSkeleton(6,5);}
  try{
    const pending=globalThis.centralAuditReview;
    if(pending?.locate){
      pending.locate=false;
      const locate=new URLSearchParams({review:pending.kind,review_to:pending.to,review_locate:'1'});
      if(pending.from)locate.set('review_from',pending.from);
      try{
        const target=await UniServeUX.request('/audit?'+locate);
        if(!body.isConnected||requestNumber!==centralAuditRequest)return;
        if(target.reviewScope?.kind===pending.kind&&Number.isInteger(target.reviewScope.page)&&target.reviewScope.page>0)centralAuditPage=target.reviewScope.page;
      }catch(_){ /* Still show the normal audit table if the target cannot be located. */ }
    }
    const params=centralAuditParams();params.set('page',centralAuditPage);
    const result=await UniServeUX.request('/audit?'+params);
    if(!body.isConnected||requestNumber!==centralAuditRequest)return;
    if(Array.isArray(result.actors)){centralAuditActors=result.actors;const actorSelect=document.getElementById('centralAuditDraftActor');if(actorSelect){const selected=actorSelect.value;actorSelect.innerHTML=`<option value="">All accounts</option>${centralAuditActors.map(u=>{const role=u.role==='SUPER_ADMIN'?'Super Admin':u.role==='ADMIN'?'Admin':'Former account';const ident=[u.email,role].filter(Boolean).join(' · '),countLabel=u.activityCount?`${u.activityCount} recorded ${u.activityCount===1?'activity':'activities'}`:'No recorded activities';return `<option value="${escapeHtml(u.id)}">${escapeHtml(u.name)}${ident?' — '+escapeHtml(ident):''} (${escapeHtml(countLabel)})</option>`;}).join('')}`;actorSelect.value=selected;}}
    const matches=new Set(),review=globalThis.centralAuditReview;
    if(review&&result.data.length){
      const matchParams=new URLSearchParams({review:review.kind,review_to:review.to});
      if(review.from)matchParams.set('review_from',review.from);
      result.data.forEach(row=>matchParams.append('review_ids[]',row.id));
      try{
        const selected=await UniServeUX.request('/audit?'+matchParams);
        if(selected.reviewScope?.kind===review.kind)selected.data.forEach(row=>matches.add(String(row.id)));
      }catch(_){ /* Keep the normal audit table available if highlighting cannot load. */ }
      if(!body.isConnected||requestNumber!==centralAuditRequest)return;
    }
    centralAuditRows=result.data;
    body.closest('table')?.removeAttribute('aria-busy');
    body.innerHTML=result.data.length?result.data.map((e,index)=>{
      const date=new Date(e.created_at.includes('T')?e.created_at:e.created_at.replace(' ','T')+'Z');
      const role=e.actor_role==='SUPER_ADMIN'?'Super Admin':e.actor_role==='ADMIN'?'Admin':e.actor_id?'Former account':'Visitor / system';
      return `<tr${matches.has(String(e.id))?' class="audit-notification-match"':''}><td>${escapeHtml(date.toLocaleString('en-PH',{timeZone:'Asia/Manila',hour12:true}))}</td><td>${escapeHtml(e.actor_name)}<br><small>${escapeHtml(role)}${e.actor_email?' · '+escapeHtml(e.actor_email):e.actor_id?' · ID '+escapeHtml(e.actor_id):''}</small></td><td>${auditCatPill(e.category)}</td><td>${escapeHtml(auditActionLabel(e.action))}${e.source==='browser'?'<br><small>Browser-reported activity</small>':''}</td><td>${e.target&&!/^\/?api\//.test(e.target)?escapeHtml(e.target):'&mdash;'}</td><td class="table-actions-cell"><button type="button" class="icon-btn" aria-label="View audit details" title="View details" onclick="openCentralAuditDetails(${index})">${icon('eye',16)}</button></td></tr>`;
    }).join(''):'<tr><td colspan="6">No shared audit records match these filters. Clear the filters or try another date range.</td></tr>';
    document.getElementById('centralAuditPager').innerHTML=`<div class="audit-pagination"><p class="audit-pagination-info"><span>${result.total} records</span></p><nav class="audit-pagination-buttons" aria-label="Audit pages"><button type="button" class="pagination-icon-button" ${result.current_page===1?'disabled':''} onclick="centralAuditPage--;loadCentralAudit()" aria-label="Previous page" title="Previous page">${UniServeUX.paginationIcon('previous')}</button><span class="assignment-page-number">${result.current_page} / ${result.last_page}</span><button type="button" class="pagination-icon-button" ${result.current_page>=result.last_page?'disabled':''} onclick="centralAuditPage++;loadCentralAudit()" aria-label="Next page" title="Next page">${UniServeUX.paginationIcon('next')}</button></nav></div>`;
    if(review?.scroll){
      review.scroll=false;
      const row=body.querySelector?.('.audit-notification-match');
      if(row){row.tabIndex=-1;row.focus({preventScroll:true});row.scrollIntoView({behavior:globalThis.matchMedia?.('(prefers-reduced-motion: reduce)').matches?'instant':'smooth',block:'center'});}
    }
  }catch(error){if(body.isConnected&&requestNumber===centralAuditRequest){if(background){if(typeof toast==='function')toast('Could not refresh the audit trail. Previously loaded records are still shown.','err');}else body.innerHTML=`<tr><td colspan="6" role="alert">${escapeHtml(error.message)} <button class="btn btn-ghost btn-sm" onclick="loadCentralAudit()">Retry</button></td></tr>`;}}
}
function centralAuditParams(){const params=new URLSearchParams();if(centralAuditSearch)params.set('q',centralAuditSearch);for(const [key,value]of Object.entries(centralAuditAppliedFilters))if(value)params.set(key,value);return params;}
let centralAuditExportBusy=false;
async function exportCentralAudit(format){
 if(centralAuditExportBusy)return;centralAuditExportBusy=true;
 try{
  const params=centralAuditParams(),entries=[];let page=1,result;
  do{
    params.set('page',page++);result=await UniServeUX.request('/audit?'+params);
    entries.push(...result.data);
  }while(result.next_page_url);
  const actorLabel=e=>`${e.actor_name}${e.actor_role==='ADMIN'?' (Admin)':e.actor_role==='SUPER_ADMIN'?' (Super Admin)':e.actor_id?' (Former account)':''}${e.actor_email?' · '+e.actor_email:e.actor_id?' · ID '+e.actor_id:''}`;
  const rows=entries.map(e=>[new Date(e.created_at.includes('T')?e.created_at:e.created_at.replace(' ','T')+'Z').toLocaleString('en-PH',{timeZone:'Asia/Manila',hour12:true}),actorLabel(e),e.category,auditActionLabel(e.action),e.target&&!/^\/?api\//.test(e.target)?e.target:'',(e.changes||[]).map(c=>`${c.field}: ${c.from?c.from+' → ':''}${c.to}`).join('; ')]);
  const detailHeaders=['Event ID','Time','Who','Category','Action','Record','Field','Before','After'];
  const value=v=>v===''||v==null?'Not set':String(v);
  const detailRows=entries.flatMap((entry,index)=>(entry.changes?.length?entry.changes:[null]).map(change=>[entry.id??'',...rows[index].slice(0,5),change?.field||'',change?value(change.from):'',change?value(change.to):'']));
  if(format==='xlsx')SpreadsheetExport.download('Audit_Trail.xlsx',[detailHeaders,...detailRows],[12,24,24,18,32,24,26,36,36]);
  else {
    const selectedActor=centralAuditActors.find(a=>a.id===params.get('actor'));
    const filters=[['From',params.get('from')||'All dates'],['To',params.get('to')||'All dates'],['Category',params.get('category')||'All categories'],['Role',params.get('role')==='ADMIN'?'Admin':params.get('role')==='SUPER_ADMIN'?'Super Admin':'All roles'],['Account',selectedActor?`${selectedActor.name}${selectedActor.email?' · '+selectedActor.email:''}`:'All accounts'],['Search',params.get('q')||'None']];
    const cells=values=>values.map(cell=>`<td>${escapeHtml(cell)}</td>`).join('');
    printInjected(`${reportLetterhead()}<div class="report-title-block"><h2>Audit Trail Report</h2><div class="report-meta"><span>Records: ${entries.length}</span><span>Generated: ${escapeHtml(String(fmtDateTime(new Date())).replace(/&middot;/g,' / '))} by ${escapeHtml(currentUser.fullName)}</span></div></div><div class="compact-office-report"><table class="rpt-table compact-report-table"><caption>Filters applied</caption><thead><tr><th>Filter</th><th>Selection</th></tr></thead><tbody>${filters.map(row=>`<tr>${cells(row)}</tr>`).join('')}</tbody></table><table class="rpt-table compact-report-table"><caption>Audit records</caption><thead><tr>${detailHeaders.map(h=>`<th>${escapeHtml(h)}</th>`).join('')}</tr></thead><tbody>${detailRows.length?detailRows.map(row=>`<tr>${cells(row)}</tr>`).join(''):`<tr><td colspan="${detailHeaders.length}">No records match these filters.</td></tr>`}</tbody></table><p class="doc-footnote">Each changed field is shown on its own row. Records reflect the selected filters and retained server audit history.</p>${reportSignatureBlock()}</div>`);
  }
  const db=loadDB();logActivity(db,currentUser,format!=='print'?'Downloaded audit trail':'Opened audit trail print report',{category:'Data'});saveDB(db);
 }catch(error){toast(escapeHtml(error.message),'err');}finally{centralAuditExportBusy=false;}
}

function openCentralAuditDetails(index) {
 const entry=centralAuditRows[index];
 if(!entry)return;
 const value=v=>v===null||v===undefined||v===''?'Not set':String(v);
 const changes=(entry.changes||[]).filter(c=>!['area','result'].includes(String(c.field).trim().toLowerCase())&&value(c.from)!==value(c.to));
 const date=new Date(entry.created_at.includes('T')?entry.created_at:entry.created_at.replace(' ','T')+'Z');
 const result=(entry.changes||[]).find(c=>String(c.field).toLowerCase()==='result');
 const record=entry.target&&!/^\/?api\//.test(entry.target)?entry.target:null;
 const role=entry.actor_role==='SUPER_ADMIN'?'Super Admin':entry.actor_role==='ADMIN'?'Admin':entry.actor_id?'Former account':'Visitor / system';
 openModal('Audit event details',`<div class="audit-event-dialog"><h4>${escapeHtml(auditActionLabel(entry.action))}</h4><dl class="audit-event-meta"><div><dt>Staff member</dt><dd>${escapeHtml(entry.actor_name)}</dd></div><div><dt>Role</dt><dd>${escapeHtml(role)}</dd></div>${entry.actor_id?`<div><dt>Account ID</dt><dd>${escapeHtml(entry.actor_id)}</dd></div>`:''}${entry.actor_email?`<div><dt>Email at time of activity</dt><dd>${escapeHtml(entry.actor_email)}</dd></div>`:''}<div><dt>When</dt><dd>${escapeHtml(date.toLocaleString('en-PH',{timeZone:'Asia/Manila',hour12:true}))}</dd></div><div><dt>Category</dt><dd>${escapeHtml(entry.category)}</dd></div>${record?`<div><dt>Record</dt><dd>${escapeHtml(record)}</dd></div>`:''}${result?`<div><dt>Outcome</dt><dd>${escapeHtml(value(result.to))}</dd></div>`:''}</dl><h5>What changed</h5>${changes.length?`<div class="table-wrap"><table><thead><tr><th>Setting or field</th><th>Previous value</th><th>New value</th></tr></thead><tbody>${changes.map(c=>`<tr><td>${escapeHtml(c.field)}</td><td>${escapeHtml(value(c.from))}</td><td>${escapeHtml(value(c.to))}</td></tr>`).join('')}</tbody></table></div>`:'<p class="field-hint">No setting or permission changes were recorded for this event.</p>'}</div>`,[{label:'Close',cls:'btn-ghost',action:closeModal}]);
}
