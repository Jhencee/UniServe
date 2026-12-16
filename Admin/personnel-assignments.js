let staffAssignments=[];
let artaMonitor={transactions:[],notifications:[]}, artaFilter='all', artaMonitorBusy=false, artaMonitorLoadedAt=0;
let staffAssignmentsLoading=false,staffAssignmentsError='';
const assignmentAccepting=new Set();
let staffSuperAdmins=[];
// Ownership label shown under the handler's name: who currently holds the transaction.
function assignmentOwnershipHtml(t){const status=t.assignmentStatus||(t.assignedId?'Assigned':'Unassigned');if(status==='Assigned'||status==='Unassigned')return '';return '<br><span class="ownership-pill" title="'+escapeHtml(status)+'">'+escapeHtml(status==='Forwarded to Super Admin'?'Forwarded':status==='Taken over by Super Admin'?'Taken over':status)+'</span>';}
function canForwardAssignment(t){return t.active!==false&&t.assignedRole!=='SUPER_ADMIN'&&(!t.assignedId||t.assignedId===currentUser.id);}
// Menu item in the row's actions menu (same "⋮" menu as the other staff tables).
function forwardAssignmentButton(t){return canForwardAssignment(t)?`<button type="button" class="kebab-item" aria-label="Forward ${escapeHtml(t.reference)} to the Super Admin" data-assignment-kind="${escapeHtml(t.kind)}" data-assignment-id="${escapeHtml(t.id)}" onclick="closeKebabs();openForwardToSuperAdmin(this.dataset.assignmentKind,this.dataset.assignmentId)">${icon('send',14)} Forward to Super Admin</button>`:'';}
// One action: a single round button. Several: one "⋮" menu, as in the Appointments and Queue tables.
function assignmentActionsHtml(t,index,accepting){
 const forward=forwardAssignmentButton(t),view=t.assignedId||t.active===false;
 if(!forward)return view?`<button type="button" class="icon-btn" title="View transaction details" aria-label="View transaction details" data-assignment-kind="${escapeHtml(t.kind)}" data-assignment-id="${escapeHtml(t.id)}" onclick="assignmentDetail(this.dataset.assignmentKind,this.dataset.assignmentId)">${icon('eye',16)}</button>`:`<button type="button" class="icon-btn" title="Accept and assign this transaction to yourself" aria-label="Accept and assign this transaction to yourself" ${accepting?'disabled':''} onclick="acceptStaffAssignmentAt(${index})">${icon('user-check',16)}</button>`;
 const primary=view?`<button type="button" class="kebab-item" data-assignment-kind="${escapeHtml(t.kind)}" data-assignment-id="${escapeHtml(t.id)}" onclick="closeKebabs();assignmentDetail(this.dataset.assignmentKind,this.dataset.assignmentId)">${icon('eye',14)} View details</button>`:`<button type="button" class="kebab-item" ${accepting?'disabled':''} onclick="closeKebabs();acceptStaffAssignmentAt(${index})">${icon('user-check',14)} Accept and assign to me</button>`;
 const key=`assignment_${index}`;
 return `<button type="button" class="icon-btn kebab-btn" title="Transaction actions" aria-label="Actions for ${escapeHtml(t.reference||'transaction')}" aria-haspopup="true" onclick="toggleKebab(event,'${key}')">${icon('dots',16)}</button><div class="kebab-menu" id="kebab_${key}" hidden>${primary}${forward}</div>`;
}
function openForwardToSuperAdmin(kind,id){
 const t=staffAssignments.find(item=>item.kind===kind&&item.id===id);if(!t)return;
 if(!canForwardAssignment(t)){toast('Only unassigned transactions or transactions assigned to you can be forwarded.','err');return;}
 if(!staffSuperAdmins.length){toast('No active Super Admin is available to receive this transaction.','err');return;}
 const picker=staffSuperAdmins.length>1?`<div class="field" id="fwForwardHead"><label for="forwardHead">Super Admin <span class="req" aria-hidden="true">*</span></label><select id="forwardHead"><option value="">Select a Super Admin</option>${staffSuperAdmins.map(h=>`<option value="${escapeHtml(h.id)}">${escapeHtml(h.full_name)}</option>`).join('')}</select><div class="field-error"></div></div>`:'';
 openModal('Forward to Super Admin',`<div class="forward-dialog"><dl class="forward-summary"><div><dt>Transaction</dt><dd>${escapeHtml(t.reference)}</dd></div><div><dt>Service</dt><dd>${escapeHtml(t.service)}</dd></div>${staffSuperAdmins.length===1?`<div><dt>Send to</dt><dd>${escapeHtml(staffSuperAdmins[0].full_name)} <span>Super Admin</span></dd></div>`:''}</dl>${picker}<div class="field" id="fwForwardReason"><label for="forwardReason">Reason <span class="req" aria-hidden="true">*</span></label><textarea id="forwardReason" rows="3" maxlength="500" placeholder="Why does this need the Super Admin?" aria-describedby="forwardHint"></textarea><div class="field-error" role="alert"></div></div><p class="forward-hint" id="forwardHint">${icon('clock',14)}<span>The Super Admin becomes the handler. Assignment history keeps a record of this transfer.</span></p></div>`,[
  {label:'Cancel',cls:'btn-ghost',action:closeModal},
  {label:'Forward',cls:'btn-primary',action:async()=>{
   if(!check(true))return;const button=document.getElementById('modalBtn1');button.disabled=true;button.textContent='Forwarding...';
   try{await SharedAppointments.request('/personnel-assignments/'+encodeURIComponent(kind)+'/'+encodeURIComponent(id)+'/forward','POST',{revision:t.revision,reason:document.getElementById('forwardReason').value.trim(),superAdminId:document.getElementById('forwardHead')?.value||null});closeModal();toast('Transaction forwarded to the Super Admin.','ok');await refreshStaffAssignments();}
   catch(e){toast(escapeHtml(e.message),'err');if(button.isConnected){button.textContent='Forward';check();}if(e.status===409){closeModal();await refreshStaffAssignments();}}
  }}
 ]);
 const reason=document.getElementById('forwardReason'),head=document.getElementById('forwardHead'),send=document.getElementById('modalBtn1');const touched=new Set();
 function check(show=false){
  const reasonIssue=reason.value.trim().length<5?'Enter a reason of at least 5 characters.':'',headIssue=head&&!head.value?'Select the Super Admin to receive this transaction.':'';
  for(const [wrap,issue,input] of [['fwForwardReason',reasonIssue,reason],['fwForwardHead',headIssue,head]]){const field=document.getElementById(wrap);if(!field)continue;const visible=!!issue&&(show||touched.has(wrap));field.classList.toggle('has-error',visible);field.querySelector('.field-error').textContent=visible?issue:'';input.setAttribute('aria-invalid',String(visible));}
  send.disabled=!!(reasonIssue||headIssue);return !(reasonIssue||headIssue);
 }
 reason.addEventListener('input',()=>check());reason.addEventListener('blur',()=>{touched.add('fwForwardReason');check();});head?.addEventListener('change',()=>{touched.add('fwForwardHead');check();});check();reason.focus();
}
async function refreshArtaMonitor(){
 if(artaMonitorBusy)return;artaMonitorBusy=true;
 try{artaMonitor=await SharedAppointments.request('/arta-monitor');artaMonitorLoadedAt=Date.now();if(state_view==='transactions'){renderStaffAssignments();renderTxnTable();}if(state_view==='notifications')renderNotifications();if(typeof refreshSidebarNotificationCount==='function')refreshSidebarNotificationCount();}
 catch(_){artaMonitor={transactions:[],notifications:[]};if(state_view==='notifications')renderNotifications();if(typeof refreshSidebarNotificationCount==='function')refreshSidebarNotificationCount();}finally{artaMonitorBusy=false;}
}
function clearArtaMonitor(){artaMonitor={transactions:[],notifications:[]};artaMonitorLoadedAt=0;}
function artaItem(kind,id){const assignment=staffAssignments.find(t=>t.kind===kind&&t.id===id);return artaMonitor.transactions.find(t=>(assignment&&t.key===assignment.key)||(t.kind===kind&&t.id===id));}
function artaStateCell(item){if(!item)return 'Processing Status Unavailable';if(ArtaTiming.ended?.(item))return escapeHtml(ArtaTiming.endedLabel(item)+(item.timing.overdue?' after the deadline':''));const text=ArtaTiming.label(item.state);return escapeHtml(text)+(item.state==='overdue'?' · '+escapeHtml(ArtaTiming.duration(item.timing?.overdueWorkingSeconds)):'');}
function setArtaFilter(value){artaFilter=value;txnPage=1;renderTxnTable();}
function setAssignmentArtaFilter(value){assignmentArtaFilter=value||'all';assignmentPage=1;renderStaffAssignmentTable();}
function assignmentAppliedFilterCount(){return Number(!!assignmentServiceFilter)+Number(assignmentArtaFilter!=='all');}
function updateAssignmentFilterCount(){const node=document.getElementById('assignmentFilterCount');if(!node)return;const count=assignmentAppliedFilterCount();node.textContent=String(count);node.hidden=!count;}
function syncAssignmentFilterDraft(){const service=document.getElementById('assignmentServiceFilter'),processing=document.getElementById('assignmentArtaFilter');if(service)service.value=assignmentServiceFilter||'';if(processing)processing.value=assignmentArtaFilter||'all';}
function resetAssignmentFilterDraft(){const service=document.getElementById('assignmentServiceFilter'),processing=document.getElementById('assignmentArtaFilter');if(service)service.value='';if(processing)processing.value='all';}
function applyAssignmentFilters(){if(typeof txnContextFilters!=='undefined')txnContextFilters=false;const popover=document.querySelector('.assignment-filter-popover');assignmentServiceFilter=document.getElementById('assignmentServiceFilter')?.value||'';assignmentArtaFilter=document.getElementById('assignmentArtaFilter')?.value||'all';assignmentPage=1;if(popover)popover.open=false;renderStaffAssignmentTable();}
function assignmentArtaCell(item){return (item?.state||'unavailable')==='unavailable'?'<span class="muted assignment-processing-unavailable">Unavailable</span>':ArtaTiming.statusText(item);}
function openArtaNotice(id){const n=artaMonitor.notifications.find(item=>item.id===id);if(!n)return;if(n.kind==='transaction')openTransactionFromNotification(n.transactionId);else openAssignmentFromNotification(n.kind,n.transactionId);}
async function refreshStaffAssignments(){
 staffAssignmentsLoading=true;staffAssignmentsError='';if(state_view==='transactions')renderStaffAssignments();
 try { const result=await SharedAppointments.request('/personnel-assignments'); staffAssignments=result.transactions;staffSuperAdmins=result.superAdmins||[];staffAssignmentsLoading=false; if(state_view==='transactions'){renderStaffAssignments();renderTxnTable();} refreshArtaMonitor(); }
 catch(error){staffAssignmentsLoading=false;staffAssignmentsError=error.message||'Could not load assignments.';if(state_view==='transactions')renderStaffAssignments();}
}
function assignmentForTransaction(id){return staffAssignments.find(t=>t.kind==='transaction'&&t.id===id);}
// Mine: held by this Admin, or handed by them to the Super Admin (forwarded, or held when taken over).
function assignmentMine(t){if(t.assignedId===currentUser.id)return true;if(!['Forwarded to Super Admin','Taken over by Super Admin'].includes(t.assignmentStatus))return false;return (t.history||[]).some(h=>(h.action==='forwarded'&&h.assignedById===currentUser.id)||(h.action==='taken over'&&h.previousId===currentUser.id));}
function assignmentIsActive(t){return !['Completed','Cancelled','Declined','Disapproved','Resolved','Released','Claimed','Skipped','No-show','No Show'].includes(String(t.transactionStatus||t.status||'').trim());}
function assignmentRowsForFilters({ownership=true}={}){
 const search=UniServeUX.searchTerms(document.getElementById('assignmentSearch')?.value??assignmentSearchValue);
 return staffAssignments.map((t,index)=>({t,index})).filter(({t})=>assignmentIsActive(t))
  .filter(({t})=>!assignmentServiceFilter||t.service===assignmentServiceFilter)
  .filter(({t})=>assignmentArtaFilter==='all'||(artaItem(t.kind,t.id)?.state||'unavailable')===assignmentArtaFilter)
  .filter(({t})=>UniServeUX.matchesSearch([t.reference,t.service,t.assignedName],search))
  .filter(({t})=>!ownership||assignmentFilter==='all'||(assignmentFilter==='mine'?assignmentMine(t):!t.assignedId));
}
function renderStaffAssignments(){
 const panel=document.getElementById('staffAssignmentPanel');if(!panel)return;
 if(!['all','within_deadline','approaching','due_today','overdue','review_required','unavailable'].includes(assignmentArtaFilter))assignmentArtaFilter='all';
 const services=[...new Set(staffAssignments.filter(assignmentIsActive).map(t=>t.service).filter(Boolean))].sort((a,b)=>a.localeCompare(b));
 if(!panel.querySelector('.assignment-filter-button'))panel.innerHTML=`<div class="card-head"><div><h3>Assigned Transactions</h3><div class="desc">Manage service request assignments.</div></div></div><div class="subnav txn-owner-tabs assignment-filter-tabs" role="tablist" aria-label="Assignment filter">${[['all','All'],['mine','Assigned to Me'],['unassigned','Unassigned']].map(([f,label])=>`<button type="button" role="tab" data-assignment-filter="${f}" class="assignment-filter-button ${assignmentFilter===f?'active':''}" aria-selected="${assignmentFilter===f}" onclick="setAssignmentFilter('${f}')">${label}<span class="cnt" data-assignment-count="${f}">0</span></button>`).join('')}</div><div class="filter-bar txn-filter-row-primary active-assignment-toolbar"><div class="search-box">${icon('search',15)}<input id="assignmentSearch" type="search" aria-label="Search assigned transactions by reference or service" placeholder="Reference or service" value="${escapeHtml(assignmentSearchValue)}" oninput="assignmentSearchValue=this.value;assignmentPage=1;renderStaffAssignmentTable()"></div><details class="staff-filter-popover assignment-filter-popover txn-filter-popover" ontoggle="if(this.open)syncAssignmentFilterDraft()"><summary class="staff-filter-trigger"><span>${icon('sliders',16)} Filters</span><span id="assignmentFilterCount" class="staff-filter-count" hidden>0</span></summary><div class="staff-filter-panel"><div class="staff-filter-fields"><label class="staff-filter-field staff-filter-field-full"><span>Transaction category</span><select id="assignmentServiceFilter" aria-label="Transaction category"><option value="">All services</option>${services.map(service=>`<option value="${escapeHtml(service)}">${escapeHtml(service)}</option>`).join('')}</select></label><label class="staff-filter-field staff-filter-field-full"><span>Processing status</span><select id="assignmentArtaFilter" aria-label="Processing status">${[['all','All Processing Statuses'],['within_deadline','Within Deadline'],['approaching','Approaching Deadline'],['due_today','Due Today'],['overdue','Overdue'],['review_required','For Verification'],['unavailable','Processing Status Unavailable']].map(([v,l])=>`<option value="${v}">${l}</option>`).join('')}</select></label></div><div class="staff-filter-actions"><button type="button" class="btn btn-ghost btn-sm" onclick="resetAssignmentFilterDraft()">Reset</button><button type="button" class="btn btn-primary btn-sm" onclick="applyAssignmentFilters()">Apply</button></div></details></div><div class="table-wrap"><table><thead><tr><th>Reference</th><th>Service</th><th>Source</th><th>Personnel</th><th>Processing Status</th><th class="appointment-action-heading">Actions</th></tr></thead><tbody id="staffAssignmentRows"></tbody></table></div><div id="staffAssignmentPagination" class="assignment-pagination" aria-label="Assignment pages"></div>`;
 const popover=document.querySelector('.assignment-filter-popover'),draftService=document.getElementById('assignmentServiceFilter')?.value,draftArta=document.getElementById('assignmentArtaFilter')?.value;
 const serviceSelect=document.getElementById('assignmentServiceFilter');if(serviceSelect){serviceSelect.innerHTML=`<option value="">All services</option>${services.map(service=>`<option value="${escapeHtml(service)}">${escapeHtml(service)}</option>`).join('')}`;serviceSelect.value=popover?.open?(draftService||''):assignmentServiceFilter;}
 const artaSelect=document.getElementById('assignmentArtaFilter');if(artaSelect)artaSelect.value=popover?.open?(draftArta||'all'):assignmentArtaFilter;
 renderStaffAssignmentTable();
}
function assignmentDetail(kind,id){if(kind==='appointment')openApptDetail(id,true);else if(kind==='queue')openQueueVisitDetail(id);else if(kind==='transaction')openTxnDetail(id);}
function setAssignmentFilter(filter){if(!['all','mine','unassigned'].includes(filter))return;assignmentFilter=filter;assignmentPage=1;document.querySelectorAll('[data-assignment-filter]').forEach(button=>{const active=button.dataset.assignmentFilter===filter;button.classList.toggle('active',active);button.setAttribute('aria-selected',String(active));});renderStaffAssignmentTable();}
function changeAssignmentPage(page){assignmentPage=Math.max(1,page);renderStaffAssignmentTable();}
function renderStaffAssignmentTable(){
 const body=document.getElementById('staffAssignmentRows');if(!body)return;
 const base=assignmentRowsForFilters({ownership:false});
 const rows=base.filter(({t})=>assignmentFilter==='all'||(assignmentFilter==='mine'?assignmentMine(t):!t.assignedId));
 for(const filter of ['all','mine','unassigned']){const count=document.querySelector(`[data-assignment-count="${filter}"]`);if(count)count.textContent=String(filter==='all'?base.length:base.filter(({t})=>filter==='mine'?assignmentMine(t):!t.assignedId).length);}
 const pages=Math.max(1,Math.ceil(rows.length/ASSIGNMENT_PAGE_SIZE));assignmentPage=Math.min(assignmentPage,pages);const start=(assignmentPage-1)*ASSIGNMENT_PAGE_SIZE;
 const visible=rows.slice(start,start+ASSIGNMENT_PAGE_SIZE);
 body.innerHTML=visible.length?visible.map(({t},index)=>{const key=`${t.kind}:${t.id}`,accepting=assignmentAccepting.has(key);return `<tr><td class="mono">${escapeHtml(t.reference)}</td><td>${escapeHtml(t.service)}</td><td>${escapeHtml(t.source)}</td><td>${escapeHtml(t.assignedName||'Unassigned')}${assignmentOwnershipHtml(t)}</td><td>${assignmentArtaCell(artaItem(t.kind,t.id))}</td><td class="act-cell appointment-action-cell assignment-action-cell">${assignmentActionsHtml(t,index,accepting)}</td></tr>`;}).join(''):staffAssignmentsLoading?`<tr><td colspan="6" class="assignment-empty">Loading assignments&hellip;</td></tr>`:staffAssignmentsError?`<tr><td colspan="6" class="assignment-empty" role="alert">${escapeHtml(staffAssignmentsError)}</td></tr>`:`<tr><td colspan="6" class="assignment-empty">${base.length?'No assignments match these filters.':'No assigned transactions.'}</td></tr>`;
 const pagination=document.getElementById('staffAssignmentPagination');if(pagination)pagination.innerHTML=rows.length?`<span>${start+1}–${Math.min(start+ASSIGNMENT_PAGE_SIZE,rows.length)} of ${rows.length} records</span><div><button type="button" class="pagination-icon-button" ${assignmentPage<=1?'disabled':''} onclick="changeAssignmentPage(${assignmentPage-1})" aria-label="Previous page" title="Previous page">${UniServeUX.paginationIcon('previous')}</button><span class="assignment-page-number">${assignmentPage} / ${pages}</span><button type="button" class="pagination-icon-button" ${assignmentPage>=pages?'disabled':''} onclick="changeAssignmentPage(${assignmentPage+1})" aria-label="Next page" title="Next page">${UniServeUX.paginationIcon('next')}</button></div>`:'<span>0 records</span>';
 updateAssignmentFilterCount();
}
function acceptStaffAssignmentAt(index){const row=assignmentRowsForFilters().filter(({t})=>assignmentFilter==='all'||(assignmentFilter==='mine'?assignmentMine(t):!t.assignedId))[(assignmentPage-1)*ASSIGNMENT_PAGE_SIZE+index];if(row)acceptStaffAssignment(row.t.kind,row.t.id,row.t.revision);}
async function acceptStaffAssignment(kind,id,revision){
 const key=`${kind}:${id}`;if(assignmentAccepting.has(key))return;assignmentAccepting.add(key);renderStaffAssignmentTable();
 try{await SharedAppointments.request('/personnel-assignments/'+encodeURIComponent(kind)+'/'+encodeURIComponent(id),'POST',{revision});closeModal();await refreshStaffAssignments();toast('Transaction assigned to you.','ok');}catch(e){toast(escapeHtml(e.message),'err');await refreshStaffAssignments();}finally{assignmentAccepting.delete(key);renderStaffAssignmentTable();}
}
