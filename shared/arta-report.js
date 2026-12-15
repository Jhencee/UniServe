(function(){
 let artaPreviewRevision=0;
 const text=value=>value===null||value===undefined||value===''?'Unavailable':String(value),readable=value=>{let raw=text(value);try{raw=decodeURIComponent(raw);}catch(_){}return raw.replace(/&amp;/g,'&').replace(/&#39;/g,"'").replace(/&quot;/g,'"').replace(/&lt;/g,'<').replace(/&gt;/g,'>');},safe=value=>escapeHtml(readable(value));
 const date=value=>value?new Date(value).toLocaleString('en-PH',{timeZone:'Asia/Manila'}):'Unavailable';
 const duration=value=>value===null||value===undefined?'Unavailable':Math.floor(value/3600)+'h '+Math.floor(value%3600/60)+'m';
 const originalOutcome=value=>({within_at_completion:'Completed within original deadline',late_at_completion:'Completed after original deadline',past_original_deadline:'Active past original deadline',within_original_deadline:'Active within original deadline'}[value]||'Unavailable');
 function sections(data){
  const c=data.counts||{},records=Array.isArray(data.records)?data.records:[],denominator=data.onTimeDenominator??data.reliableCompleted??0;
  const completed=c.completed??(c.completed_within_deadline+c.completed_beyond_deadline+c.excludedCompleted);
  const rate=denominator===0||data.onTimeRate===null||data.onTimeRate===undefined?'Unavailable':data.onTimeRate+'%';
  const performanceRows=[
   ['Total transactions',c.total??0,'Active transactions',c.active??0],
   ['Completed transactions',completed,'Completed within applicable deadline',c.completed_within_deadline??0],
   ['Completed beyond applicable deadline',c.completed_beyond_deadline??0,'Currently beyond applicable deadline',c.overdue??0],
   ['Applicable deadline on-time rate',rate,'Rate denominator',denominator],
   ['Completed records excluded from on-time rate',c.excludedCompleted??0,'For verification',c.review_required??0],
   ['Processing status unavailable',c.unavailable??0,'Unknown cohort dates excluded',c.excludedUnknownDate??0],
   ['Statutory cap assessments within limit',c.statutoryLimitWithin??0,'Assessments exceeding cap',c.statutoryLimitExceeds??0],
   ['Statutory cap not assessed',c.statutoryLimitNotAssessed??0,'Local-only comparisons (not official)',c.localTestLimitComparisons??0]
  ];
  const hasFilteredTransactions=Number(c.total??records.length)>0||records.length>0;
  const serviceRows=hasFilteredTransactions?(data.services||[]).map(s=>{const serviceRecords=records.filter(r=>r.serviceKey===s.serviceKey);return [s.service,s.total??0,s.completed??0,s.within??0,s.beyond??0,serviceRecords.filter(r=>r.currentlyOverdue===true).length];}):[];
  const deadlineRows=records.map(r=>{const assessment=r.statutoryLimitAssessment,assessmentLabel=!assessment||assessment.status==='not_assessed'?'Not assessed':assessment.scope==='local_test_only'?'Local testing only':assessment.status==='exceeds_cap'?'Exceeds statutory limit':'Within statutory limit',deadlineStatus=r.prescribedDeadlineStatus==='calculated'?(r.countingPolicyScope==='operational'?'Operational deadline available':'Deadline available'):r.prescribedDeadlineStatus==='review_required'?'Deadline needs verification':'Deadline unavailable',timingLabel=r.countingPolicyScope==='operational'?({within_deadline:'Within operational deadline',approaching:'Approaching operational deadline',due_today:'Operational deadline due today',overdue:'Operationally overdue',completed_within_deadline:'Completed within operational deadline',completed_beyond_deadline:'Completed beyond operational deadline'}[r.timingStatus]||ArtaTiming.label(r.timingStatus)):ArtaTiming.label(r.timingStatus);return [r.reference,r.service,r.classification,r.transactionType||'Not recorded',ArtaTiming.period(r)||'Not recorded',r.originalDeadline?date(r.originalDeadline):'Unavailable',originalOutcome(r.originalDeadlineOutcome),r.applicableDeadline?date(r.applicableDeadline):'Unavailable',assessmentLabel+(assessment?.reason?' · '+assessment.reason:''),r.transactionStatus||'Not recorded',deadlineStatus+' · '+timingLabel+(r.timingReason?' · '+r.timingReason:'')];});
  const endLabel={document_issued:'Document issued',document_sent:'Soft copy sent',approved:'Final approval',service_fulfilled:'Service completed',written_disapproval:'Written disapproval',cancelled:'Cancelled',disapproved_or_cancelled:'Disapproved or cancelled'};
  const completionRows=records.map(r=>[r.reference,r.service,r.intakeType==='appointment'?'Appointment':r.intakeType==='walk-in'?'Walk-in':'Not recorded',r.completedAt?date(r.completedAt):'Not yet completed',endLabel[r.processingEndEvent]||'Not recorded',r.documentIssuedAt?date(r.documentIssuedAt):'Not applicable or not recorded',r.releasedAt?date(r.releasedAt):'Not yet released']);
  const eventRows=records.flatMap(r=>[
   ...(r.deadlineCorrectionHistory||[]).map(c=>['Deadline correction',r.reference,r.service,'Authorized deadline correction',date(c.previousDeadline||r.originalDeadline),date(c.resultingDeadline||r.applicableDeadline),[c.decision||'Recorded',c.decisionAt?'on '+date(c.decisionAt):null].filter(Boolean).join(' · ')]),
   ...(r.extensions||[]).map(e=>{const needsReview=['review_required','unavailable'].includes(r.timingStatus),decision=ArtaTiming.extensionLabel(e,needsReview?'review_required':'calculated'),outcome=[decision,e.decidedBy?'By '+e.decidedBy:null,e.decidedAt?date(e.decidedAt):null,e.noticeStatus?'Notice '+e.noticeStatus:null,e.effective?(needsReview?'Effective; verification required':'Recorded effective'):'Not effective'].filter(Boolean).join(' · ');return ['Extension',r.reference,r.service,e.reason||'Unavailable',date(e.originalDeadline||r.originalDeadline),e.effective?date(e.proposedDeadline)+(needsReview?' (verification required)':''):'Not effective',outcome];}),
   ...(r.delays||[]).map(d=>['Documented delay',r.reference,r.service,d.reason||'Unavailable',date(r.originalDeadline),'No revised deadline recorded','Recorded'+(d.recordedBy?' by '+d.recordedBy:'')+(d.recordedAt?' on '+date(d.recordedAt):'')+'; documentation does not change the applicable deadline.'])
  ]);
  return [
   {key:'performance',title:'Performance Summary',headers:['Measure','Value','Measure','Value'],rows:performanceRows,widths:[34,16,34,16]},
   {key:'service',title:'Service Performance',headers:['Service','Total transactions','Completed','Completed on time','Completed late','Currently overdue'],rows:serviceRows,emptyMessage:'No records for the selected period.',widths:[24,13,14,16,14,19]},
   {key:'deadlines',title:'Transaction Deadline Monitoring',headers:['Reference','Service','Classification','Type of transaction','Prescribed processing period','Original deadline','Original deadline outcome','Applicable deadline','Statutory-limit assessment','Transaction status','Timing status'],rows:deadlineRows,emptyMessage:'No records for the selected period.',widths:[7,11,8,6,10,9,10,9,10,10,10]},
   {key:'completion',title:'Processing Completion and Release',headers:['Reference','Service','Transaction type','Processing completed','End of processing','Document issued or sent','Released to client'],rows:completionRows,emptyMessage:'No records for the selected period.',widths:[12,18,11,16,14,15,14]},
   {key:'extensions',title:'Deadline Corrections, Extensions and Documented Delays',headers:['Record type','Reference','Service','Reason','Previous deadline','Revised deadline','Decision or recorded outcome'],rows:eventRows,emptyMessage:'No records for the selected period.',widths:[15,10,13,18,13,13,18]}
  ];
 }
 function reportPeriod(filters){return !filters.from&&!filters.to?'All dates':(filters.from||'Start')+' to '+(filters.to||'Present');}
 function reportFilterText(filters){return ['Transaction type: '+(filters.transactionType==='walk-in'?'Walk-ins':filters.transactionType==='appointment'?'Appointments':'All'),'Service: '+(filters.service||'All'),'Classification: '+(filters.classification||'All'),'Personnel: '+(filters.personnel||'All authorized'),'Processing status: '+(filters.timing||'All')].join(' · ');}
 function reportSectionTable(section){
  if(!section.rows.length)return '<p class="arta-report-empty" role="status">'+safe(section.emptyMessage||'No records for the selected period.')+'</p>';
  const cols=section.widths?'<colgroup>'+section.widths.map(width=>'<col style="width:'+width+'%">').join('')+'</colgroup>':'';
  return '<div class="table-wrap arta-report-table-wrap"><table class="rpt-table compact-report-table arta-report-table arta-report-table-'+safe(section.key)+'">'+cols+'<thead><tr>'+section.headers.map(h=>'<th>'+safe(h)+'</th>').join('')+'</tr></thead><tbody>'+section.rows.map(row=>'<tr>'+row.map(v=>'<td>'+safe(v)+'</td>').join('')+'</tr>').join('')+'</tbody></table></div>';
 }
 function reportSectionHtml(section){return '<section class="arta-report-document-section"><h3>'+safe(section.title)+'</h3>'+reportSectionTable(section)+'</section>';}
 function reportNote(data){
  const denominator=data.onTimeDenominator??data.reliableCompleted??0,label=data.onTimeDenominatorLabel||'measurable completed transactions with calculable deadlines and verified fulfillment evidence';
  return 'This report presents internal UniServe deadline-timeliness indicators, not official ARTA reporting formulas. New deadlines marked operational use the documented office-calendar policy; this is not an officially confirmed ARTA interpretation. The on-time rate = completed within the applicable recorded deadline / '+label+' (n='+denominator+'); a zero denominator is Unavailable. Deadline timeliness is not statutory-limit compliance. Statutory cap assessments remain separately identified and unassessed where rules are unresolved. Completed records excluded, for-verification records, and records with unavailable timing are excluded from the rate; unknown cohort dates excluded by the selected period are listed in Performance Summary. Original and applicable deadlines are distinct. Documented delays do not automatically extend deadlines; extensions awaiting verification are identified.';
 }
 function reportHtml(data){
  const filters=data.filters||{},period=reportPeriod(filters);
  return reportLetterhead()+'<div class="report-title-block"><h2>ARTA Monitoring Report</h2><div class="report-meta"><span>Request cohort period: '+safe(period)+' · Philippine time</span><span>Generated: '+safe(date(data.generatedAt))+' by '+safe(data.generatedBy)+'</span></div><p>'+safe(reportFilterText(filters))+'</p></div><div class="compact-office-report arta-report-document">'+sections(data).map(reportSectionHtml).join('')+'<p class="doc-footnote arta-report-note">'+safe(reportNote(data))+'</p>'+reportSignatureBlock()+'</div>';
 }
 function nativePreview(data){
  const nativeSections=sections(data).map(section=>'<section class="reports-native-section arta-native-section arta-native-'+safe(section.key)+'"><div class="reports-native-section-head"><h3>'+safe(section.title)+'</h3></div>'+reportSectionTable(section)+'</section>').join('');
  return nativeSections+'<p class="reports-summary-note arta-report-limitations">'+safe(reportNote(data))+'</p>';
 }
 async function fetchReport(filters,format){return UniServeUX.request('/arta-report','POST',{...filters,format});}
 async function printReport(filters){const data=await fetchReport(filters,'pdf');printInjected(reportHtml(data),true);return data;}
 function artaExcelRows(data){
  const period=reportPeriod(data.filters||{}),sectionsData=sections(data);
  const rows=[['Republic of the Philippines'],['Polytechnic University of the Philippines'],['Office of the Vice President for Campuses'],['Santa Maria Campus'],['ARTA Monitoring Report'],['Request cohort period: '+readable(period)+' Philippine time'],['Generated: '+date(data.generatedAt)+' by '+data.generatedBy],['Filters: '+readable(reportFilterText(data.filters||{}))],[]],sectionRows=[],tableHeaderRows=[],noteRows=[];
  for(const section of sectionsData){sectionRows.push(rows.length);rows.push([section.title]);if(section.rows.length){tableHeaderRows.push(rows.length);rows.push(section.headers,...section.rows.map(row=>row.map(text)));}else{noteRows.push(rows.length);rows.push([section.emptyMessage||'No records for the selected period.']);}rows.push([]);}
  noteRows.push(rows.length);for(const line of reportNote(data).match(/.{1,145}(?:\s|$)/g)||[reportNote(data)])rows.push([line.trim()]);
  rows.push([],['Prepared by, OSS Admin',currentUser.fullName],['Noted by, Head, Office of Student Services',''],[],['Km. 38, Pulong Buhangin, Santa Maria, Bulacan, 3022'],['Website: www.pup.edu.ph | Email: stamaria@pup.edu.ph'],['A Leading Comprehensive Polytechnic University in Asia']);
  return {rows,sectionRows,tableHeaderRows,noteRows};
 }
 async function exportArtaReportData(data){
  const output=artaExcelRows(data);
  await SpreadsheetExport.download('OSS_ARTA_Monitoring_Report.xlsx',output.rows,Array(8).fill(24),{sheetName:'ARTA Monitoring',filter:false,sectionRows:output.sectionRows,tableHeaderRows:output.tableHeaderRows,noteRows:output.noteRows,tableStart:9,reportLayout:true,mergeRows:[5,6,7],fitRows:true,fitPage:true,headerIndent:10,logoUrl:'../shared/pup.jpg',secondLogoUrl:'../shared/pilipinas.png'});
 }
 async function downloadReport(filters){const data=await fetchReport(filters,'excel');await exportArtaReportData(data);toast('Report downloaded.','ok');return data;}
 window.ArtaComplianceReport={preview:nativePreview,request:fetchReport,print:printReport,download:downloadReport};
 window.openArtaReport=async function(){
  const content=document.getElementById('reportTypeContent');if(!content)return;
  window.runArtaReportAction=()=>toast('The ARTA Monitoring Report is unavailable. No report was printed or exported.','err');
  if(typeof reportArtaOptions!=='undefined')reportArtaOptions={services:[],personnel:[]};
  const renderShell=body=>'<div class="reports-section-head arta-report-section-head no-print"><div class="reports-section-title"><h3>ARTA Monitoring Report</h3><span class="report-context-range">'+escapeHtml(typeof reportRangeText==='function'?reportRangeText():'All dates')+'</span></div>'+reportFilterPopoverHtml()+'</div><section class="service-report-preview" aria-label="ARTA Monitoring Report preview"><div id="artaReportPreview" aria-live="polite">'+body+'</div></section>';
  content.innerHTML=renderShell(UniServeUX.loadingStatus('Loading report data'));
  let data;try{data=await UniServeUX.request('/arta-dashboard');}catch(error){const message=error.status===401?'Your session has expired. Sign in again.':error.status===403?'You do not have permission to view this report.':'The ARTA Monitoring Report could not be loaded. Please try again later.';const target=document.getElementById('artaReportPreview');if(target)target.innerHTML='<p class="err-box" role="alert">'+escapeHtml(message)+'</p>';return;}
  if(typeof reportArtaOptions!=='undefined')reportArtaOptions={services:data.services||[],personnel:data.personnel||[]};
  content.innerHTML=renderShell(UniServeUX.loadingStatus('Loading report data'));
  try{
   const filters=()=>{const selected=typeof reportExtraFilters!=='undefined'?reportExtraFilters.arta:{};const range=typeof reportBounds==='function'?reportBounds():{from:'',to:''};return {from:range.from||null,to:range.to||null,classification:selected.classification||null,service:selected.service||null,personnel:selected.personnel||null,timing:selected.timing||null,transactionType:selected.transactionType||null};};
   const renderPreview=data=>{const target=document.getElementById('artaReportPreview');if(target)target.innerHTML=nativePreview(data);};
   const action=async format=>{const revision=format==='preview'?++artaPreviewRevision:0;try{const data=await fetchReport(filters(),format);if(format==='preview'&&revision!==artaPreviewRevision)return;renderPreview(data);if(format==='preview')return;if(format==='pdf'){printInjected(reportHtml(data),true);return;}await exportArtaReportData(data);toast('Report downloaded.','ok');}catch(e){const message=e.status===401?'Your session has expired. Sign in again.':e.status===403?'You do not have permission to access these report records.':e.status===422?'The selected filters are invalid. Review them and try again.':'The ARTA Monitoring Report could not be prepared. Please try again later.';if(format==='preview'&&revision===artaPreviewRevision){const target=document.getElementById('artaReportPreview');if(target)target.innerHTML='<p class="err-box" role="alert">'+escapeHtml(message)+'</p>';}toast(message,'err');}};
   window.runArtaReportAction=action;window.refreshArtaReportPreview=()=>action('preview');await action('preview');
  }catch(e){const target=document.getElementById('artaReportPreview');if(target)target.innerHTML='<p class="err-box" role="alert">The ARTA Monitoring Report could not be prepared. Please try again later.</p>';}
 };
})();

