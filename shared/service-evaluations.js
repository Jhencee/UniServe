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
  function withinRange(value){
    const key=dateKey(value);if(!key)return !evaluationRange.from&&!evaluationRange.to;
    return (!evaluationRange.from||key>=evaluationRange.from)&&(!evaluationRange.to||key<=evaluationRange.to);
  }
  function loadEvaluations(){
    if(evaluationData)return Promise.resolve(evaluationData);
    if(!evaluationRequest)evaluationRequest=UniServeUX.request('/service-evaluations').then(data=>(evaluationData=data||{services:[],responses:[]},evaluationData)).catch(error=>{evaluationRequest=null;throw error;});
    return evaluationRequest;
  }
  function pager(section,targetId,items,page,last){
    if(!items.length)return '<div class="assignment-pagination"><span>0 records</span></div>';
    const first=(page-1)*pageSize;
    return `<div class="assignment-pagination" aria-label="${section==='summary'?'Evaluation summary':'Submitted evaluation'} pages"><span>${first+1}–${Math.min(first+pageSize,items.length)} of ${items.length} records</span><div><button type="button" class="pagination-icon-button" ${page<=1?'disabled':''} onclick="changeServiceEvaluationPage('${section}',${page-1},'${targetId}')" aria-label="Previous page" title="Previous page">${UniServeUX.paginationIcon('previous')}</button><span class="assignment-page-number">${page} / ${last}</span><button type="button" class="pagination-icon-button" ${page>=last?'disabled':''} onclick="changeServiceEvaluationPage('${section}',${page+1},'${targetId}')" aria-label="Next page" title="Next page">${UniServeUX.paginationIcon('next')}</button></div></div>`;
  }
  function tableCard(title,section,headers,items,renderRow,targetId){
    const last=Math.max(1,Math.ceil(items.length/pageSize));pages[section]=Math.min(pages[section],last);
    const first=(pages[section]-1)*pageSize,visible=items.slice(first,first+pageSize);
    const empty=`<tr class="empty-row"><td colspan="${headers.length}">No evaluations available.</td></tr>`;
    return `<section class="card feedback-evaluation-card"><div class="card-head"><h3>${title}</h3></div><div class="table-wrap"><table><thead><tr>${headers.map(header=>`<th>${header}</th>`).join('')}</tr></thead><tbody>${visible.length?visible.map(renderRow).join(''):empty}</tbody></table></div>${pager(section,targetId,items,pages[section],last)}</section>`;
  }
  function paint(targetId,data){
    const target=document.getElementById(targetId);if(!target)return;
    const responses=(data.responses||[]).filter(row=>withinRange(row.submittedAt)),groups=new Map();
    responses.forEach(row=>{
      const service=row.service||'Service';
      if(!groups.has(service))groups.set(service,{service,count:0,quality:0,timeliness:0,courtesy:0,average:0});
      const summary=groups.get(service);summary.count++;
      ['quality','timeliness','courtesy','rating'].forEach(field=>{summary[field==='rating'?'average':field]+=Number(row[field])||0;});
    });
    const services=[...groups.values()].map(row=>({service:row.service,count:row.count,quality:(row.quality/row.count).toFixed(2).replace(/\.00$/,''),timeliness:(row.timeliness/row.count).toFixed(2).replace(/\.00$/,''),courtesy:(row.courtesy/row.count).toFixed(2).replace(/\.00$/,''),average:(row.average/row.count).toFixed(2).replace(/\.00$/,'')}));
    target.innerHTML=tableCard('Evaluation Summary','summary',['Service','Responses','Quality','Timeliness','Courtesy','Average'],services,row=>`<tr><td>${escape(row.service)}</td><td>${Number(row.count)||0}</td><td>${escape(row.quality)}</td><td>${escape(row.timeliness)}</td><td>${escape(row.courtesy)}</td><td>${escape(row.average)}</td></tr>`,targetId)+
      tableCard('Submitted Evaluations','submitted',['Reference','Service','Ratings','Average','Comments','Submitted'],responses,row=>`<tr><td>${escape(row.originalReference)}</td><td>${escape(row.service)}</td><td>${escape(row.quality)} / ${escape(row.timeliness)} / ${escape(row.courtesy)}</td><td>${escape(row.rating)}</td><td>${escape(row.comment||'—')}</td><td>${escape(row.submittedAt)}</td></tr>`,targetId);
  }
  window.renderServiceEvaluations=async function(targetId,range,refresh=false){
    evaluationTargetId=targetId;
    if(range){const next={from:range.from||'',to:range.to||''};if(next.from!==evaluationRange.from||next.to!==evaluationRange.to){pages.summary=1;pages.submitted=1;}evaluationRange=next;}
    if(refresh){evaluationData=null;evaluationRequest=null;pages.summary=1;pages.submitted=1;}
    const target=document.getElementById(targetId);if(!target)return;
    if(evaluationData){paint(targetId,evaluationData);return;}
    target.setAttribute('aria-busy','true');
    target.innerHTML=`<section class="card feedback-evaluation-card"><div class="card-head"><h3>Evaluation Summary</h3></div><div class="table-wrap"><table><thead><tr><th>Service</th><th>Responses</th><th>Quality</th><th>Timeliness</th><th>Courtesy</th><th>Average</th></tr></thead><tbody>${UniServeUX.tableSkeleton(6,4)}</tbody></table></div></section><section class="card feedback-evaluation-card"><div class="card-head"><h3>Submitted Evaluations</h3></div><div class="table-wrap"><table><thead><tr><th>Reference</th><th>Service</th><th>Ratings</th><th>Average</th><th>Comments</th><th>Submitted</th></tr></thead><tbody>${UniServeUX.tableSkeleton(6,4)}</tbody></table></div></section>`;
    try{paint(targetId,await loadEvaluations());document.getElementById(targetId)?.removeAttribute('aria-busy');}
    catch(error){const current=document.getElementById(targetId);if(current){current.removeAttribute('aria-busy');current.innerHTML=`<div class="card card-pad" role="alert">${escape(error.message||'Could not load service evaluations.')}</div>`;}}
  };
  window.changeServiceEvaluationPage=function(section,page,targetId){
    if(!Object.prototype.hasOwnProperty.call(pages,section))return;
    pages[section]=Math.max(1,page);
    if(evaluationData)paint(targetId||evaluationTargetId,evaluationData);
  };
  window.openServiceEvaluations=async function(){
    try{
      const data=await loadEvaluations();
      const services=(data.services||[]).map(s=>`<tr><td>${escape(s.service)}</td><td>${Number(s.count)||0}</td><td>${escape(s.quality)}</td><td>${escape(s.timeliness)}</td><td>${escape(s.courtesy)}</td><td>${escape(s.average)}</td></tr>`).join('');
      const responses=(data.responses||[]).map(r=>`<tr><td>${escape(r.originalReference)}</td><td>${escape(r.service)}</td><td>${escape(r.quality)} / ${escape(r.timeliness)} / ${escape(r.courtesy)}</td><td>${escape(r.rating)}</td><td>${escape(r.comment||'—')}</td><td>${escape(r.submittedAt)}</td></tr>`).join('');
      openModal('Service evaluations',`<div class="table-wrap"><table><thead><tr><th>Service</th><th>Responses</th><th>Quality</th><th>Timeliness</th><th>Courtesy</th><th>Average</th></tr></thead><tbody>${services||'<tr><td colspan="6">No evaluations available.</td></tr>'}</tbody></table></div><h4>Submitted evaluations</h4><div class="table-wrap"><table><thead><tr><th>Reference</th><th>Service</th><th>Ratings</th><th>Average</th><th>Comments</th><th>Submitted</th></tr></thead><tbody>${responses||'<tr><td colspan="6">No evaluations available.</td></tr>'}</tbody></table></div>`,[{label:'Close',cls:'btn-ghost',action:closeModal}]);
    }catch(error){toast(escape(error.message),'err');}
  };
})();
