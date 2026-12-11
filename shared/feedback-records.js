(function(){
  const PAGE_SIZE=10;
  let source=[],filtered=[],page=1,targetId='content',searchQuery='',loaded=false,draft={from:'',to:'',service:'',satisfaction:'',type:''},applied={...draft};
  const text=value=>escapeHtml(value==null?'':String(value));
  const dateKey=value=>{
    if(!value)return '';
    if(/^\d{4}-\d{2}-\d{2}$/.test(String(value)))return String(value);
    const date=new Date(value);if(!Number.isFinite(date.getTime()))return '';
    const parts=new Intl.DateTimeFormat('en-CA',{timeZone:'Asia/Manila',year:'numeric',month:'2-digit',day:'2-digit'}).formatToParts(date);
    return ['year','month','day'].map(type=>parts.find(part=>part.type===type)?.value||'').join('-');
  };
  const fmt=value=>{if(!value)return 'Not recorded';const date=new Date(value);return Number.isFinite(date.getTime())?new Intl.DateTimeFormat('en-PH',{timeZone:'Asia/Manila',dateStyle:'medium',timeStyle:'short'}).format(date):'Not recorded';};
  const csmOption=value=>({1:'Strongly disagree',2:'Disagree',3:'Neither agree nor disagree',4:'Agree',5:'Strongly agree',na:'N/A'})[value]||'Not recorded';
  const ccOptions={cc1:{1:'Knows the Citizen’s Charter and saw it',2:'Knows the Charter but did not see it',3:'Learned of the Charter upon seeing it',4:'Does not know the Charter and did not see it'},cc2:{1:'Easy to see',2:'Somewhat easy to see',3:'Difficult to see',4:'Not visible at all',5:'N/A'},cc3:{1:'Helped very much',2:'Somewhat helped',3:'Did not help',4:'N/A'}};
  function normalize(data){
    const csm=(data.csmResponses||[]).map((row,index)=>({kind:'csm',source:row,reference:row.reference||'',service:row.service||'Service',serviceKey:row.serviceKey||'',date:row.submittedAt||row.completedAt||'',satisfaction:row.sqd?.[0]??null,index:`csm-${index}`}));
    const legacy=(data.responses||[]).map((row,index)=>({kind:'legacy',source:row,reference:row.originalReference||'',service:row.service||'Service',serviceKey:row.serviceKey||row.service||'',date:row.submittedAt||'',satisfaction:Number(row.rating),index:`legacy-${index}`}));
    return [...csm,...legacy].sort((a,b)=>new Date(b.date||0)-new Date(a.date||0));
  }
  function typeLabel(row){return row.kind==='csm'?'Current questionnaire':'Historical feedback';}
  function satisfactionText(row){return row.kind==='csm'?csmOption(row.satisfaction):(Number.isFinite(row.satisfaction)?`${row.satisfaction} / 5`:'Not recorded');}
  function matches(row,query){
    if(applied.type&&row.kind!==applied.type)return false;
    const serviceValue=row.serviceKey||row.service;if(applied.service&&serviceValue!==applied.service)return false;
    const day=dateKey(row.date);if(applied.from&&(!day||day<applied.from))return false;if(applied.to&&(!day||day>applied.to))return false;
    if(applied.satisfaction&&String(row.satisfaction)!==applied.satisfaction)return false;
    if(query){const priorLabels=row.kind==='csm'?'CSM v2 SQD0':'Legacy feedback legacy rating';const haystack=[row.reference,row.service,typeLabel(row),priorLabels,satisfactionText(row),row.source.suggestions,row.source.comment,row.source.clientType,row.source.region].join(' ').toLowerCase();if(!haystack.includes(query))return false;}
    return true;
  }
  function buildFiltered(){const query=searchQuery.trim().toLowerCase();filtered=source.filter(row=>matches(row,query));page=Math.max(1,Math.min(page,Math.max(1,Math.ceil(filtered.length/PAGE_SIZE))));}
  function serviceOptions(){const values=new Map();for(const row of source)values.set(row.serviceKey||row.service,row.service);return [...values].filter(([key])=>key).sort((a,b)=>a[1].localeCompare(b[1]));}
  function fieldOptions(items,selected){return items.map(([value,label])=>`<option value="${text(value)}" ${String(value)===String(selected)?'selected':''}>${text(label)}</option>`).join('');}
  function renderToolbar(){
    const options=serviceOptions(),active=Object.values(applied).filter(Boolean).length;
    return `<div class="filter-bar txn-filter-row-primary feedback-records-toolbar"><label class="search-box feedback-records-search">${icon('search',15)}<input id="feedbackRecordsSearch" type="search" placeholder="Search feedback" aria-label="Search feedback" value="${text(searchQuery)}" oninput="feedbackRecordsSearchChanged(this.value)"></label>
      <details class="staff-filter-popover feedback-records-filter" ontoggle="if(this.open)syncFeedbackRecordFilterDraft()"><summary class="staff-filter-trigger"><span>${icon('sliders',16)} Filters</span><span class="staff-filter-count" ${active?'':'hidden'}>${active||''}</span></summary>
        <div class="staff-filter-panel"><div class="staff-filter-fields">
          <div class="staff-filter-date-label">Date range</div>
          <label class="staff-filter-field"><span>From</span><input id="feedbackRecFrom" type="date" value="${text(applied.from)}" onchange="syncFeedbackRecordDateBounds('from')"></label>
          <label class="staff-filter-field"><span>To</span><input id="feedbackRecTo" type="date" value="${text(applied.to)}" onchange="syncFeedbackRecordDateBounds('to')"></label>
          <label class="staff-filter-field"><span>Service</span><select id="feedbackRecService"><option value="">All services</option>${fieldOptions(options,applied.service)}</select></label>
          <label class="staff-filter-field"><span>Overall satisfaction</span><select id="feedbackRecSatisfaction"><option value="">All responses</option>${fieldOptions([['1','Strongly disagree / 1'],['2','Disagree / 2'],['3','Neither agree nor disagree / 3'],['4','Agree / 4'],['5','Strongly agree / 5'],['na','N/A']],applied.satisfaction)}</select></label>
          <label class="staff-filter-field"><span>Feedback type</span><select id="feedbackRecType"><option value="">All types</option>${fieldOptions([['csm','Current questionnaire'],['legacy','Historical feedback']],applied.type)}</select></label>
        </div><div class="staff-filter-actions"><button type="button" class="btn btn-ghost btn-sm" onclick="resetFeedbackRecordFilters()">Reset</button><button type="button" class="btn btn-primary btn-sm" onclick="applyFeedbackRecordFilters()">Apply</button></div></div></details></div>`;
  }
  function renderRows(){
    buildFiltered();const body=document.getElementById('feedbackRecordsBody'),count=document.getElementById('feedbackRecordsCount'),pager=document.getElementById('feedbackRecordsPagination');if(!body||!count||!pager)return;
    const from=(page-1)*PAGE_SIZE,visible=filtered.slice(from,from+PAGE_SIZE);
    body.innerHTML=visible.length?visible.map((row,index)=>`<tr><td>${from+index+1}</td><td class="mono">${text(row.reference||'—')}</td><td>${text(row.service)}</td><td>${text(satisfactionText(row))}</td><td class="nw">${text(fmt(row.date))}</td><td class="table-actions-cell"><button type="button" class="icon-btn" title="View feedback details" aria-label="View feedback details" onclick="openFeedbackRecordDetails('${row.index}')">${icon('eye',16)}</button></td></tr>`).join(''):`<tr class="empty-row"><td colspan="6">${source.length?'No feedback matches these filters.':'No feedback records yet.'}</td></tr>`;
    count.textContent=filtered.length?`${from+1}–${Math.min(from+PAGE_SIZE,filtered.length)} of ${filtered.length} records`:`0 records`;
    const pages=Math.max(1,Math.ceil(filtered.length/PAGE_SIZE));pager.innerHTML=filtered.length?`<button type="button" class="pagination-icon-button" ${page<=1?'disabled':''} onclick="changeFeedbackRecordPage(${page-1})" aria-label="Previous page">${UniServeUX.paginationIcon('previous')}</button><span class="assignment-page-number">${page} / ${pages}</span><button type="button" class="pagination-icon-button" ${page>=pages?'disabled':''} onclick="changeFeedbackRecordPage(${page+1})" aria-label="Next page">${UniServeUX.paginationIcon('next')}</button>`:'';
  }
  function detailLine(label,value){return `<div class="feedback-detail-line"><span>${text(label)}</span><strong>${text(value||'Not provided')}</strong></div>`;}
  function serviceDetail(row,reference,date){return `<div class="feedback-detail-meta"><div><span>Service</span><strong>${text(row.service||'Not provided')}</strong></div><div><span>Reference</span><strong>${text(reference||'Not provided')}</strong></div><div><span>Submitted</span><strong>${text(fmt(date))}</strong></div></div>`;}
  function ratingSmiley(value){
    const score=Number(value);if(!Number.isInteger(score)||score<1||score>5)return '';
    const mouths={1:'M7 17 Q12 11 17 17',2:'M7 16 Q12 13 17 16',3:'M8 15 H16',4:'M7 14 Q12 18 17 14',5:'M6.5 13 Q12 20 17.5 13'};
    return `<svg class="feedback-rating-smiley" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="9.25"/><path d="M8.5 9.2h.01M15.5 9.2h.01 ${mouths[score]}"/></svg>`;
  }
  function csmDetails(row){
    const profile=[['Client type',row.clientType],['Sex',row.sex],['Age',row.age],['Region of residence',row.region]].filter(([,v])=>v!==null&&v!==undefined&&String(v)!=='');
    const charter=[['CC1 — Awareness',ccOptions.cc1[row.cc1]],['CC2 — Visibility',ccOptions.cc2[row.cc2]],['CC3 — Helpfulness',ccOptions.cc3[row.cc3]]];
    const dimensions=[['Responsiveness',1],['Reliability',2],['Access and Facilities',3],['Communication',4],['Costs',5],['Integrity',6],['Assurance',7],['Outcome',8]];
    const renderDimension=([label,number])=>`<div class="feedback-sqd-item"><span>${label}</span><strong>${text(csmOption(row.sqd?.[number]))}</strong></div>`;
    const rating=row.sqd?.[0],ratingText=csmOption(rating);
    return `${serviceDetail(row,row.reference,row.submittedAt||row.completedAt)}
      ${profile.length?`<section class="feedback-detail-section"><h4>Client Profile</h4>${profile.map(([k,v])=>detailLine(k,v)).join('')}</section>`:''}
      <section class="feedback-detail-section"><h4>Citizen's Charter</h4>${charter.map(([k,v])=>detailLine(k,v)).join('')}</section>
      <section class="feedback-overall-row"><strong>Overall Satisfaction</strong><span class="feedback-overall-value">${ratingSmiley(rating)}<span>${text(ratingText)}</span></span></section>
      <section class="feedback-detail-section feedback-sqd-section"><h4>Service Quality Dimensions</h4><div class="feedback-sqd-grid"><div>${dimensions.slice(0,4).map(renderDimension).join('')}</div><div>${dimensions.slice(4).map(renderDimension).join('')}</div></div></section>
      <section class="feedback-detail-section feedback-suggestions-section"><h4>Suggestions or Comments</h4><p class="feedback-detail-comment${row.suggestions?'':' is-muted'}">${text(row.suggestions||'No suggestion provided.')}</p></section>`;
  }
  function legacyDetails(row){return `${serviceDetail(row,row.originalReference,row.submittedAt)}<section class="feedback-detail-section"><h4>Historical Overall Satisfaction</h4>${detailLine('Rating',`${row.rating??'Not recorded'} / 5`)}${detailLine('Quality',row.quality)}${detailLine('Timeliness',row.timeliness)}${detailLine('Courtesy',row.courtesy)}</section><section class="feedback-detail-section feedback-suggestions-section"><h4>Suggestions or Comments</h4><p class="feedback-detail-comment${row.comment?'':' is-muted'}">${text(row.comment||'No suggestion provided.')}</p></section>`;}
  window.openFeedbackRecordDetails=function(index){const [kind,position]=String(index).split('-'),row=(kind==='csm'?window.__feedbackCsmRows:window.__feedbackLegacyRows)?.[Number(position)];if(!row)return;const html=kind==='csm'?csmDetails(row):legacyDetails(row);openModal('Feedback details',`<div class="feedback-details-modal">${html}</div>`,[]);};
  window.feedbackRecordsSearchChanged=function(value){searchQuery=String(value||'');page=1;renderRows();};
  window.changeFeedbackRecordPage=function(next){page=Math.max(1,next);renderRows();};
  window.syncFeedbackRecordFilterDraft=function(){const from=document.getElementById('feedbackRecFrom'),to=document.getElementById('feedbackRecTo');if(!from||!to)return;from.value=applied.from;to.value=applied.to;document.getElementById('feedbackRecService').value=applied.service;document.getElementById('feedbackRecSatisfaction').value=applied.satisfaction;document.getElementById('feedbackRecType').value=applied.type;syncFeedbackRecordDateBounds();};
  window.syncFeedbackRecordDateBounds=function(changed){const from=document.getElementById('feedbackRecFrom'),to=document.getElementById('feedbackRecTo');if(!from||!to)return;from.max=to.value||'';to.min=from.value||'';if(from.value&&to.value&&from.value>to.value){if(changed==='from')to.value=from.value;else from.value=to.value;}};
  window.applyFeedbackRecordFilters=function(){const from=document.getElementById('feedbackRecFrom'),to=document.getElementById('feedbackRecTo');if(!from||!to)return;syncFeedbackRecordDateBounds();applied={from:from.value||'',to:to.value||'',service:document.getElementById('feedbackRecService').value,satisfaction:document.getElementById('feedbackRecSatisfaction').value,type:document.getElementById('feedbackRecType').value};page=1;renderFeedbackRecords(targetId,false);};
  window.resetFeedbackRecordFilters=function(){applied={from:'',to:'',service:'',satisfaction:'',type:''};page=1;renderFeedbackRecords(targetId,false);};
  window.renderFeedbackRecords=async function(id='content',refresh=false){
    targetId=id;const target=document.getElementById(id);if(!target)return;
    target.innerHTML=`<section class="card visitor-log-card feedback-records-card"><div class="card-head"><div><h3>Feedback Records</h3><div class="desc">View submitted client feedback.</div></div></div>${renderToolbar()}<div class="table-wrap feedback-records-table-wrap"><table><thead><tr><th>#</th><th>Reference</th><th>Service</th><th>Overall Satisfaction</th><th>Date Submitted</th><th class="table-actions-heading">Actions</th></tr></thead><tbody id="feedbackRecordsBody"><tr class="empty-row"><td colspan="6">Loading feedback records…</td></tr></tbody></table></div><div class="assignment-pagination feedback-records-footer" aria-label="Feedback pages"><span id="feedbackRecordsCount">Loading records…</span><div id="feedbackRecordsPagination"></div></div></section>`;
    try{if(refresh||!loaded){const data=await UniServeUX.request('/service-evaluations');source=normalize(data||{});window.__feedbackCsmRows=data?.csmResponses||[];window.__feedbackLegacyRows=data?.responses||[];loaded=true;}renderRows();}
    catch(error){const body=document.getElementById('feedbackRecordsBody');if(body)body.innerHTML=`<tr class="empty-row"><td colspan="5">${text(error.message||'Feedback records could not be loaded.')}</td></tr>`;}
  };
})();
