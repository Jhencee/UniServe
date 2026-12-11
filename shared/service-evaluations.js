(function(){
  let evaluationData=null,evaluationRequest=null,evaluationTargetId=null,evaluationRange={from:'',to:''};
  const pages={summary:1,submitted:1},pageSize=10;
  const escape=value=>escapeHtml(value==null?'':String(value));
  function dateKey(value){
    if(!value)return '';
    if(/^\d{4}-\d{2}-\d{2}$/.test(String(value)))return String(value);
    const date=new Date(value);if(!Number.isFinite(date.getTime()))return '';
    const parts=new Intl.DateTimeFormat('en-CA',{timeZone:'Asia/Manila',year:'numeric',month:'2-digit',day:'2-digit'}).formatToParts(date);
    return ['year','month','day'].map(type=>parts.find(part=>part.type===type)?.value||'').join('-');
  }
  function withinRange(value){const key=dateKey(value);if(!key)return !evaluationRange.from&&!evaluationRange.to;return (!evaluationRange.from||key>=evaluationRange.from)&&(!evaluationRange.to||key<=evaluationRange.to);}
  function loadEvaluations(){
    if(evaluationData)return Promise.resolve(evaluationData);
    if(!evaluationRequest)evaluationRequest=UniServeUX.request('/service-evaluations').then(data=>(evaluationData=data||{services:[],responses:[],csmResponses:[],csmTransactions:[]},evaluationData)).catch(error=>{evaluationRequest=null;throw error;});
    return evaluationRequest;
  }
  function pager(section,targetId,items,page,last){
    if(!items.length)return '<div class="assignment-pagination"><span>0 records</span></div>';
    const first=(page-1)*pageSize;
    return `<div class="assignment-pagination" aria-label="${section==='summary'?'Generic evaluation summary':'Generic submitted evaluation'} pages"><span>${first+1}–${Math.min(first+pageSize,items.length)} of ${items.length} records</span><div><button type="button" class="pagination-icon-button" ${page<=1?'disabled':''} onclick="changeServiceEvaluationPage('${section}',${page-1},'${targetId}')" aria-label="Previous page" title="Previous page">${UniServeUX.paginationIcon('previous')}</button><span class="assignment-page-number">${page} / ${last}</span><button type="button" class="pagination-icon-button" ${page>=last?'disabled':''} onclick="changeServiceEvaluationPage('${section}',${page+1},'${targetId}')" aria-label="Next page" title="Next page">${UniServeUX.paginationIcon('next')}</button></div></div>`;
  }
  function tableCard(title,section,headers,items,renderRow,targetId){
    const last=Math.max(1,Math.ceil(items.length/pageSize));pages[section]=Math.min(pages[section],last);
    const first=(pages[section]-1)*pageSize,visible=items.slice(first,first+pageSize);
    const empty=`<tr class="empty-row"><td colspan="${headers.length}">No historical generic feedback for the selected period.</td></tr>`;
    return `<section class="card feedback-evaluation-card"><div class="card-head"><h3>${title}</h3></div><div class="table-wrap"><table><thead><tr>${headers.map(header=>`<th>${escape(header)}</th>`).join('')}</tr></thead><tbody>${visible.length?visible.map(renderRow).join(''):empty}</tbody></table></div>${pager(section,targetId,items,pages[section],last)}</section>`;
  }
  const percent=(count,total)=>total?`${(count/total*100).toFixed(1)}%`:'Not measurable';
  const scoreBand=score=>score===null?'Not measurable':score<60?'Poor':score<80?'Fair':score<90?'Satisfactory':score<95?'Very Satisfactory':'Outstanding';
  function csmTable(title,headers,rows){return `<section class="card feedback-evaluation-card"><div class="card-head"><h3>${title}</h3></div><div class="table-wrap"><table><thead><tr>${headers.map(header=>`<th>${escape(header)}</th>`).join('')}</tr></thead><tbody>${rows.length?rows.join(''):`<tr class="empty-row"><td colspan="${headers.length}">No records for the selected period.</td></tr>`}</tbody></table></div></section>`;}
  function csmReport(data){
    // CSM responses and their eligible-transaction denominator use the same
    // completed-transaction cohort for the selected reporting period.
    const responses=(data.csmResponses||[]).filter(row=>withinRange(row.completedAt));
    const transactions=(data.csmTransactions||[]).filter(row=>withinRange(row.completedAt));
    const sqd=Array.from({length:9},(_,number)=>{
      const counts=[1,2,3,4,5].map(value=>responses.filter(row=>Number(row.sqd?.[number])===value).length);
      const valid=counts.reduce((sum,count)=>sum+count,0),agree=counts[3]+counts[4],na=responses.filter(row=>row.sqd?.[number]==='na').length;
      return {number,counts,valid,agree,na};
    });
    const overall=sqd.slice(1).reduce((sum,item)=>({agree:sum.agree+item.agree,valid:sum.valid+item.valid}),{agree:0,valid:0});
    const overallScore=overall.valid?overall.agree/overall.valid*100:null;
    const completed=transactions.length,responseRate=completed?percent(responses.length,completed):'Not measurable';
    const summary=`<section class="card feedback-evaluation-card"><div class="card-head"><div><h3>ARTA Client Satisfaction Measurement · v2</h3><div class="desc">Based on the MC 2023-05 Annex A online questionnaire. Period is grouped by transaction completion date.</div></div></div><div class="card-pad"><div class="stat-grid"><div class="stat-card"><div class="lbl">Responses</div><div class="val">${responses.length}</div></div><div class="stat-card"><div class="lbl">Eligible completed transactions</div><div class="val">${completed}</div></div><div class="stat-card"><div class="lbl">Response rate</div><div class="val">${responseRate}</div></div><div class="stat-card"><div class="lbl">Overall SQD1–8</div><div class="val">${overallScore===null?'—':`${overallScore.toFixed(2)}%`}</div></div><div class="stat-card"><div class="lbl">Rating band</div><div class="val">${scoreBand(overallScore)}</div></div><div class="stat-card"><div class="lbl">Valid SQD1–8 answers</div><div class="val">${overall.valid}</div></div></div><p class="field-hint">Agreement score = Agree + Strongly agree ÷ valid answers; N/A responses are excluded. SQD0 is reported separately. Response rate uses the same eligible completed-transaction cohort as the service-specific table.</p></div></section>`;
    const demographicRows=[];
    for(const [field,label] of [['clientType','Client type'],['sex','Sex'],['age','Age'],['region','Region of residence']]){
      const counts=new Map();responses.forEach(row=>{const value=String(row[field]??'').trim()||'Not specified';counts.set(value,(counts.get(value)||0)+1);});
      [...counts].sort((a,b)=>a[0].localeCompare(b[0],undefined,{numeric:true})).forEach(([value,count])=>demographicRows.push(`<tr><td>${escape(label)}</td><td>${escape(value)}</td><td>${count}</td><td>${percent(count,responses.length)}</td></tr>`));
    }
    const demographics=csmTable('Respondent profile',['Measure','Response','Count','Share of responses'],demographicRows);
    const charterDefinition={
      cc1:{label:'CC1 · Awareness',options:{1:'Knows CC and saw it',2:'Knows CC but did not see it',3:'Learned of CC on seeing it',4:'Does not know CC and did not see it'}},
      cc2:{label:'CC2 · Visibility',options:{1:'Easy to see',2:'Somewhat easy to see',3:'Difficult to see',4:'Not visible at all'},na:5},
      cc3:{label:'CC3 · Helpfulness',options:{1:'Helped very much',2:'Somewhat helped',3:'Did not help'},na:4}
    };
    const charterRows=[];
    for(const [field,meta] of Object.entries(charterDefinition)){
      const values=responses.map(row=>Number(row[field])).filter(Number.isInteger),na=meta.na?values.filter(value=>value===meta.na).length:0,valid=values.length-na;
      Object.entries(meta.options).forEach(([value,label])=>{const count=values.filter(item=>item===Number(value)).length;charterRows.push(`<tr><td>${escape(meta.label)}</td><td>${escape(label)}</td><td>${count}</td><td>${percent(count,valid)}</td><td>${na}</td></tr>`);});
    }
    const charter=csmTable('Citizen’s Charter results',['Question','Response','Count','Share excluding N/A','N/A count'],charterRows);
    const statements=[
      'I am satisfied with the service that I availed.',
      'I spent a reasonable amount of time for my transaction.',
      'The office followed the transaction’s requirements and steps based on the information provided.',
      'The steps (including payment) I needed to do for my transaction were easy and simple.',
      'I easily found information about my transaction from the office’s website.',
      'I paid a reasonable amount of fees for my transaction.',
      'I am confident my online transaction was secure.',
      'The office’s online support was available, and online support was quick to respond if I asked questions.',
      'I got what I needed from the government office, or (if denied) denial of request was sufficiently explained to me.'
    ];
    const sqdRows=sqd.map(item=>`<tr><td>SQD${item.number}</td><td>${escape(statements[item.number])}</td>${item.counts.map(count=>`<td>${count}</td>`).join('')}<td>${item.na}</td><td>${percent(item.agree,item.valid)}</td></tr>`);
    const sqdTable=csmTable('Service Quality Dimensions',['Measure','Statement','Strongly disagree','Disagree','Neither agree nor disagree','Agree','Strongly agree','N/A','Agree + strongly agree'],sqdRows);
    const services=new Map();
    (data.csmServices||[]).forEach(row=>{const key=row.serviceKey||row.service||'unknown';services.set(key,{key,service:row.service||key,completed:0});});
    transactions.forEach(row=>{const key=row.serviceKey||row.service||'unknown',entry=services.get(key)||{key,service:row.service||key,completed:0};entry.completed++;services.set(key,entry);});
    responses.forEach(row=>{const key=row.serviceKey||row.service||'unknown',entry=services.get(key)||{key,service:row.service||key,completed:0};entry.service=row.service||entry.service;services.set(key,entry);});
    const serviceRows=[...services.values()].filter(group=>group.completed>0).sort((a,b)=>a.service.localeCompare(b.service)).map(group=>{
      const rows=responses.filter(row=>(row.serviceKey||row.service||'unknown')===group.key),answers=rows.flatMap(row=>sqd.slice(1).map(item=>Number(row.sqd?.[item.number])).filter(value=>value>=1&&value<=5)),agree=answers.filter(value=>value>=4).length;
      return `<tr><td>${escape(group.service)}</td><td>${rows.length}</td><td>${group.completed}</td><td>${group.completed?percent(rows.length,group.completed):'Not measurable'}</td><td>${answers.length?percent(agree,answers.length):'Not measurable'}</td></tr>`;
    });
    const noClientRows=[...services.values()].filter(group=>group.completed===0).sort((a,b)=>a.service.localeCompare(b.service)).map(group=>`<tr><td>${escape(group.service)}</td><td>0</td></tr>`);
    const suggestions=responses.filter(row=>String(row.suggestions||'').trim()).map(row=>`<tr><td>${escape(row.service)}</td><td>${escape(row.suggestions)}</td></tr>`);
    const suggestionsReport=csmTable('Optional suggestions',['Service','Suggestion'],suggestions);
    const annexNote=`<section class="card feedback-evaluation-card"><div class="card-head"><h3>Annex B report preparation</h3></div><div class="card-pad"><p class="field-hint">The implemented collection method is online through the visitor interface and secure post-transaction email link; UniServe does not capture physical survey methods. UniServe provides the eligible completed-transaction cohort, response rate, respondent profile, Citizen’s Charter results, and SQD scoring above. Complete institution-specific report items separately: geographic and office coverage, sampling method and confidence level or margin of error, interpretation of response rates, and any resulting action plan. UniServe does not infer these details.</p></div></section>`;
    return summary+demographics+charter+sqdTable+csmTable('Service-specific results',['Service','CSM responses','Eligible completed transactions','Response rate','Overall SQD1–8 agreement'],serviceRows)+csmTable('Services with no eligible completed transactions in the selected period',['Service','Eligible completed transactions'],noClientRows)+suggestionsReport+annexNote;
  }
  function paint(targetId,data){
    const target=document.getElementById(targetId);if(!target)return;
    const responses=(data.responses||[]).filter(row=>withinRange(row.submittedAt)),groups=new Map();
    responses.forEach(row=>{const service=row.service||'Service';if(!groups.has(service))groups.set(service,{service,count:0,quality:0,timeliness:0,courtesy:0,average:0});const summary=groups.get(service);summary.count++;['quality','timeliness','courtesy','rating'].forEach(field=>{summary[field==='rating'?'average':field]+=Number(row[field])||0;});});
    const services=[...groups.values()].map(row=>({service:row.service,count:row.count,quality:(row.quality/row.count).toFixed(2).replace(/\.00$/,''),timeliness:(row.timeliness/row.count).toFixed(2).replace(/\.00$/,''),courtesy:(row.courtesy/row.count).toFixed(2).replace(/\.00$/,''),average:(row.average/row.count).toFixed(2).replace(/\.00$/,'')}));
    target.innerHTML=csmReport(data)+`<section class="card feedback-evaluation-card"><div class="card-head"><div><h3>Historical generic feedback</h3><div class="desc">Legacy three-criterion responses remain separate from CSM v2.</div></div></div></section>`+
      tableCard('Historical Generic Feedback Summary','summary',['Service','Responses','Quality','Timeliness','Courtesy','Average'],services,row=>`<tr><td>${escape(row.service)}</td><td>${Number(row.count)||0}</td><td>${escape(row.quality)}</td><td>${escape(row.timeliness)}</td><td>${escape(row.courtesy)}</td><td>${escape(row.average)}</td></tr>`,targetId)+
      tableCard('Historical Generic Submissions','submitted',['Reference','Service','Ratings','Average','Comments','Submitted'],responses,row=>`<tr><td>${escape(row.originalReference)}</td><td>${escape(row.service)}</td><td>${escape(row.quality)} / ${escape(row.timeliness)} / ${escape(row.courtesy)}</td><td>${escape(row.rating)}</td><td>${escape(row.comment||'—')}</td><td>${escape(row.submittedAt)}</td></tr>`,targetId);
  }
  window.renderServiceEvaluations=async function(targetId,range,refresh=false){
    evaluationTargetId=targetId;
    if(range){const next={from:range.from||'',to:range.to||''};if(next.from!==evaluationRange.from||next.to!==evaluationRange.to){pages.summary=1;pages.submitted=1;}evaluationRange=next;}
    if(refresh){evaluationData=null;evaluationRequest=null;pages.summary=1;pages.submitted=1;}
    const target=document.getElementById(targetId);if(!target)return;
    if(evaluationData){paint(targetId,evaluationData);return;}
    target.setAttribute('aria-busy','true');
    target.innerHTML=`<section class="card feedback-evaluation-card"><div class="card-head"><h3>ARTA Client Satisfaction Measurement · v2</h3></div><div class="table-wrap"><table><thead><tr><th>Measure</th><th>Results</th></tr></thead><tbody>${UniServeUX.tableSkeleton(2,4)}</tbody></table></div></section>`;
    try{paint(targetId,await loadEvaluations());document.getElementById(targetId)?.removeAttribute('aria-busy');}
    catch(error){const current=document.getElementById(targetId);if(current){current.removeAttribute('aria-busy');current.innerHTML=`<div class="card card-pad" role="alert">${escape(error.message||'Could not load service evaluations.')}</div>`;}}
  };
  window.changeServiceEvaluationPage=function(section,page,targetId){if(!Object.prototype.hasOwnProperty.call(pages,section))return;pages[section]=Math.max(1,page);if(evaluationData)paint(targetId||evaluationTargetId,evaluationData);};
  window.openServiceEvaluations=async function(){
    try{
      const data=await loadEvaluations();
      const services=(data.services||[]).map(s=>`<tr><td>${escape(s.service)}</td><td>${Number(s.count)||0}</td><td>${escape(s.quality)}</td><td>${escape(s.timeliness)}</td><td>${escape(s.courtesy)}</td><td>${escape(s.average)}</td></tr>`).join('');
      const responses=(data.responses||[]).map(r=>`<tr><td>${escape(r.originalReference)}</td><td>${escape(r.service)}</td><td>${escape(r.quality)} / ${escape(r.timeliness)} / ${escape(r.courtesy)}</td><td>${escape(r.rating)}</td><td>${escape(r.comment||'—')}</td><td>${escape(r.submittedAt)}</td></tr>`).join('');
      const legacy=`<section class="card feedback-evaluation-card"><div class="card-head"><div><h3>Historical generic feedback</h3><div class="desc">Legacy three-criterion responses remain separate from CSM v2.</div></div></div></section><div class="table-wrap"><table><thead><tr><th>Service</th><th>Responses</th><th>Quality</th><th>Timeliness</th><th>Courtesy</th><th>Average</th></tr></thead><tbody>${services||'<tr><td colspan="6">No historical generic feedback.</td></tr>'}</tbody></table></div><h4>Historical generic submissions</h4><div class="table-wrap"><table><thead><tr><th>Reference</th><th>Service</th><th>Ratings</th><th>Average</th><th>Comments</th><th>Submitted</th></tr></thead><tbody>${responses||'<tr><td colspan="6">No historical generic feedback.</td></tr>'}</tbody></table></div>`;
      openModal('Service evaluations',csmReport({...data,csmResponses:data.csmResponses||[],csmTransactions:data.csmTransactions||[]})+legacy,[{label:'Close',cls:'btn-ghost',action:closeModal}]);
    }catch(error){toast(escape(error.message),'err');}
  };
})();
