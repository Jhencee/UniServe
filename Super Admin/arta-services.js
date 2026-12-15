let artaServices = [];
let artaSearch = '';
let artaFilter = 'all';
let artaCitizenCharter = null;
let artaReadiness = null;
let artaAuthorityUsers = null;
let artaReadinessPopoverEventsBound = false;
const ARTA_DOCUMENT_OUTPUTS = [['not_confirmed','Not Confirmed'],['none','None'],['physical','Physical Copy'],['digital','Digital Copy'],['both','Physical and Digital Copies']];
const ARTA_TRANSACTION_TYPES = [['G2C','G2C — Government to Citizen'],['G2B','G2B — Government to Business'],['G2G','G2G — Government to Government']];
const ARTA_SERVICE_ICON_NAMES = new Set(['cap','idcard','checkin','folder','alert','calendar','users','chart','home','chat','lock','log']);
const ARTA_WORKING_DAY_MAXIMUMS = Object.freeze({Simple:3,Complex:7,'Highly Technical':20});
const ARTA_SERVICE_ICON_FALLBACKS = {
 good_moral:'cap',student_id:'idcard',incident_report:'alert',excuse_letter:'checkin',
 scholarship_txn:'cap',concern:'alert',offcampus:'calendar',activity_approval:'checkin',
 orgevent:'users',sportsevent:'chart',lost_document:'folder',other:'home'
};
function artaServiceIconName(service) {
 const configured=String(service?.icon||'').trim();
 if(ARTA_SERVICE_ICON_NAMES.has(configured))return configured;
 return ARTA_SERVICE_ICON_FALLBACKS[service?.key]||'folder';
}

function artaStandardsVerified(arta) {
 return arta?.standardsVerified === true
  && typeof arta.charterReference === 'string'
  && arta.charterReference.trim().length >= 10
  && typeof arta.standardsVerifiedAt === 'string'
  && arta.standardsVerifiedAt.length > 0;
}
function artaValidDate(value){
 const match=/^(\d{4})-(\d{2})-(\d{2})$/.exec(String(value||''));if(!match)return false;
 const date=new Date(Date.UTC(Number(match[1]),Number(match[2])-1,Number(match[3])));
 return date.getUTCFullYear()===Number(match[1])&&date.getUTCMonth()+1===Number(match[2])&&date.getUTCDate()===Number(match[3]);
}

function artaRequirements(service, type) {
 const list=(type==='walkin'?service.walkinRequirements:service.appointmentRequirements) ?? service.requirements ?? [];
 return list.length ? list.join('\n') : 'None specified';
}

function artaServiceStatus(arta,readiness){
 const a=arta||{},hasDetails=['classification','processingTime','processingUnit','processingDuration','effectiveDate','charterReference','charterPageReference','standardsVerified','standardsVerifiedAt'].some(key=>a[key]!==undefined&&a[key]!==null&&a[key]!==''&&a[key]!==false);
 if(!hasDetails)return {label:'Not Configured',key:'not-configured'};
 const classification=['Simple','Complex','Highly Technical'].includes(a.classification),duration=artaDurationPositive(normalizeArtaDuration(a.processingDuration,a.processingTime,a.processingUnit)),effectiveDate=artaValidDate(a.effectiveDate);
 if(!classification||!duration||!effectiveDate)return {label:'Incomplete',key:'incomplete'};
  if(readiness?.mock===true&&readiness?.localTestReady===true)return {label:'Local test data',key:'local-test'};
 if(!artaStandardsVerified(a)||readiness?.standardsRecorded===false||readiness?.missing?.some(reason=>/Re-verify these standards against the current Charter/i.test(reason)))return {label:'Unverified',key:'unverified'};
 return {label:'Verified',key:'verified'};
}

const ARTA_PROCEDURE_STEPS_PREFIX_V1='UniServeProcedureSteps:v1\n';
const ARTA_PROCEDURE_STEPS_PREFIX_V2='UniServeProcedureSteps:v2\n';
function normalizeArtaDuration(components,legacyTime=null,legacyUnit='') {
 const result={workingDays:0,hours:0,minutes:0};
 if(components&&typeof components==='object'&&!Array.isArray(components)){
  for(const key of Object.keys(result)){const value=components[key]??0;if(!Number.isSafeInteger(Number(value))||Number(value)<0)return null;result[key]=Number(value);}
  return result;
 }
 const key=legacyUnit==='Working Days'?'workingDays':legacyUnit==='Hours'?'hours':legacyUnit==='Minutes'?'minutes':null;
 if(!key||!Number.isSafeInteger(Number(legacyTime))||Number(legacyTime)<1)return null;
 result[key]=Number(legacyTime);return result;
}
function artaDurationPositive(duration){return Boolean(duration&&duration.workingDays+duration.hours+duration.minutes>0);}
function artaProcessingTimeValidation(classification,duration){
 const maximum=ARTA_WORKING_DAY_MAXIMUMS[classification];
 if(!maximum)return {valid:false,field:'classification',message:'Select a valid classification.'};
 if(!duration||!['workingDays','hours','minutes'].every(key=>Number.isSafeInteger(duration[key])&&duration[key]>=0)||!artaDurationPositive(duration))return {valid:false,field:'processingTime',message:'Enter a positive processing time using whole, non-negative duration values.'};
 if(duration.workingDays>maximum)return {valid:false,field:'processingTime',maximum,message:'The maximum processing time for '+classification+' services is '+maximum+' working days.'};
 return {valid:true,maximum,message:'The maximum for '+classification+' services is '+maximum+' working days; shorter processing times are valid.'};
}
function formatArtaDuration(duration){
 if(!duration)return '';
 return [['workingDays','working day'],['hours','hour'],['minutes','minute']].filter(([key])=>duration[key]>0).map(([key,label])=>duration[key]+' '+label+(duration[key]===1?'':'s')).join(', ');
}
function artaDurationLegacyPair(duration){
 if(!duration)return {processingTime:null,processingUnit:null};
 const active=Object.entries({workingDays:'Working Days',hours:'Hours',minutes:'Minutes'}).filter(([key])=>duration[key]>0);
 return active.length===1?{processingTime:duration[active[0][0]],processingUnit:active[0][1]}:{processingTime:null,processingUnit:null};
}
function readArtaProcedureSteps(arta) {
 const raw=typeof arta?.procedures==='string'?arta.procedures:'';
 const prefix=raw.startsWith(ARTA_PROCEDURE_STEPS_PREFIX_V2)?ARTA_PROCEDURE_STEPS_PREFIX_V2:raw.startsWith(ARTA_PROCEDURE_STEPS_PREFIX_V1)?ARTA_PROCEDURE_STEPS_PREFIX_V1:null;
 if(prefix){
  try{
   const steps=JSON.parse(raw.slice(prefix.length));
   if(Array.isArray(steps))return {structured:true,steps:steps.map(step=>({clientAction:String(step?.clientAction||''),procedure:String(step?.procedure||''),personnel:String(step?.personnel||''),durationComponents:normalizeArtaDuration(step?.durationComponents,step?.duration,step?.unit)||{workingDays:0,hours:0,minutes:0}}))};
  }catch(_){/* Keep malformed or older records editable as plain text. */}
 }
 if(Array.isArray(arta?.procedures))return {structured:true,steps:arta.procedures.map(step=>({clientAction:String(step?.clientAction||''),procedure:String(step?.procedure||''),personnel:String(step?.personnel||''),durationComponents:normalizeArtaDuration(step?.durationComponents,step?.duration,step?.unit)||{workingDays:0,hours:0,minutes:0}}))};
 const hasLegacyEntry=Boolean(raw||arta?.personnel);
 return {structured:false,steps:hasLegacyEntry?[{clientAction:'',procedure:raw,personnel:String(arta?.personnel||''),durationComponents:{workingDays:0,hours:0,minutes:0}}]:[]};
}
function artaServiceDuration(arta){return formatArtaDuration(normalizeArtaDuration(arta?.processingDuration,arta?.processingTime,arta?.processingUnit));}
function artaServiceDurationMarkup(arta){
 const duration=normalizeArtaDuration(arta?.processingDuration,arta?.processingTime,arta?.processingUnit);
 if(!duration)return '—';
 const parts=[['workingDays','working day'],['hours','hour'],['minutes','minute']].filter(([key])=>duration[key]>0);
 if(!parts.length)return '—';
 const format=([key,label])=>escapeHtml(duration[key]+' '+label+(duration[key]===1?'':'s'));
 if(parts.length<2)return format(parts[0]);
 const primary=parts.find(([key])=>key==='workingDays')||parts[0],secondary=parts.filter(part=>part!==primary);
 return '<span class="arta-duration-primary">'+format(primary)+'</span><span class="arta-duration-secondary">'+secondary.map(format).join(', ')+'</span>';
}
function artaProcedureSummary(arta) {
 const parsed=readArtaProcedureSteps(arta);
 if(!parsed.steps.length)return 'Not specified';
 if(!parsed.structured)return parsed.steps[0].procedure||'Not specified';
 return parsed.steps.map((step,index)=>[
  'Step '+(index+1),
  step.clientAction?'Client action: '+step.clientAction:'',
  'Agency action: '+(step.procedure||'Not specified'),
  step.personnel?'Responsible: '+step.personnel:'',
  formatArtaDuration(step.durationComponents)?'Duration: '+formatArtaDuration(step.durationComponents):''
 ].filter(Boolean).join(' · ')).join('\n');
}

function artaRequirementList(service,type){return (type==='walkin'?service.walkinRequirements:service.appointmentRequirements) ?? service.requirements ?? [];}
// Configured form files (templates = downloadable forms, examples = filled-out examples). A file with no
// visit type, or "both", applies to walk-in and appointment visits, matching the visitor page.
function artaServiceFileNames(service,kind,type){return (Array.isArray(service?.[kind])?service[kind]:[]).filter(file=>!file?.visitType||file.visitType==='both'||file.visitType===type).map(file=>String(file?.name||'').trim()).filter(Boolean);}
function artaVisitRequirementsHtml(service,type){
 const forms=artaServiceFileNames(service,'templates',type),examples=artaServiceFileNames(service,'examples',type);
 const optional=(Array.isArray(type==='walkin'?service.walkinOptionalRequirements:service.appointmentOptionalRequirements)?(type==='walkin'?service.walkinOptionalRequirements:service.appointmentOptionalRequirements):[]).map(item=>String(item).trim()).filter(Boolean);
 return '<h6 class="arta-requirements-group">Requirements</h6>'+UniServeUX.numberedStepList(artaRequirementList(service,type))+(optional.length?'<h6 class="arta-requirements-group">Supporting documents (optional)</h6>'+UniServeUX.numberedStepList(optional):'')+(forms.length?'<h6 class="arta-requirements-group">Downloadable forms</h6>'+UniServeUX.numberedStepList(forms):'')+(examples.length?'<h6 class="arta-requirements-group">Filled-out examples</h6>'+UniServeUX.numberedStepList(examples):'');
}
function artaText(value) { return escapeHtml(value || 'Not specified').replace(/\n/g,'<br>'); }
function artaDetail(label,value) { return `<div><dt>${label}</dt><dd>${artaText(value)}</dd></div>`; }

async function renderArtaServices() {
 const content=document.getElementById('content');
 content.innerHTML='<div class="card"><div class="card-pad">'+UniServeUX.loadingStatus('Loading service standards')+'</div></div>';
 try {
  const result=await UniServeUX.request('/services?metadata=1');
  if(state_view!=='services')return;
  artaServices=result.services;
  const [settingsResult,readinessResult,adminsResult]=await Promise.allSettled([UniServeUX.request('/settings'),UniServeUX.request('/arta-readiness'),UniServeUX.request('/admins')]);
  artaCitizenCharter=settingsResult.status==='fulfilled'?(settingsResult.value.settings?.citizensCharter||null):null;
  artaReadiness=readinessResult.status==='fulfilled'?readinessResult.value:null;
  artaAuthorityUsers=adminsResult.status==='fulfilled'?(adminsResult.value.users||[]):null;
  if(state_view!=='services')return;
  content.innerHTML=`<div class="card arta-catalog"><div class="card-head"><div><h3>Service Standards</h3><div class="desc">Official Citizen’s Charter classifications and prescribed processing times</div></div></div><div class="filter-bar arta-toolbar"><div class="search-box">${icon('search',15)}<input id="artaSearch" type="search" placeholder="Search services" aria-label="Search services" value="${escapeHtml(artaSearch)}" oninput="artaSearch=this.value;renderArtaList()"></div><select class="filter-select" aria-label="Filter by record status" onchange="artaFilter=this.value;renderArtaList()"><option value="all">All services</option><option value="pending">Not Yet Recorded</option><option value="configured">Recorded</option></select><div class="arta-readiness-control"><button type="button" class="icon-btn arta-calendar-action arta-readiness-trigger ${artaReadinessButtonState()}" id="artaReadinessTrigger" aria-label="Configuration Readiness" title="Configuration Readiness" aria-haspopup="dialog" aria-expanded="false" aria-controls="artaReadinessPopover" onclick="toggleArtaReadinessPopover(event)">${icon(artaReadinessButtonIcon(),16)}</button><div class="arta-readiness-popover" id="artaReadinessPopover" role="dialog" aria-labelledby="artaReadinessTitle" hidden>${renderArtaReadinessPopover()}</div></div><button type="button" class="icon-btn arta-calendar-action" aria-label="Working Calendar" title="Working Calendar" onclick="openArtaCalendar()">${icon('calendar',16)}</button></div><div id="artaList"></div></div>`;
  content.querySelector('.arta-toolbar select').value=artaFilter;
  bindArtaReadinessPopoverEvents();
  renderArtaList();
 } catch(error){if(state_view==='services')content.innerHTML=`<div class="card"><div class="card-pad">${escapeHtml(error.message)}</div></div>`;}
}

function artaCapabilityCounts(name){
 const records=artaServices.map(service=>({service,capability:artaReadiness?.services?.[service.key]?.capabilities?.[name],standards:artaReadiness?.services?.[service.key]?.capabilities?.citizensCharter}));
 const configured=records.filter(record=>record.standards?.ready===true);
 const applicable=name==='citizensCharter'?records:records.filter(record=>record.capability?.applicable===true);
 const entries=applicable.map(record=>record.capability).filter(Boolean),missingEntries=entries.filter(entry=>entry.ready!==true);
 const reasons=[...new Set(missingEntries.map(entry=>entry.reason).filter(Boolean))];
 return {total:applicable.length,ready:entries.filter(entry=>entry.ready===true).length,missing:missingEntries.length,reasons,configured:configured.length,catalog:records.length,entries,unconfigured:records.length-configured.length,excludedVerified:records.filter(record=>record.standards?.ready===true&&record.capability?.applicable!==true).length,notApplicable:entries.filter(entry=>entry.status==='not_applicable').length};
}
function artaReadinessStatusText(){
 if(!artaReadiness?.services)return 'Readiness information unavailable';
 const names=['citizensCharter','prescribedDeadline','statutoryLimit','extensionEligibility','extensionCalculation'],counts=names.map(name=>artaCapabilityCounts(name));
 const applicable=counts.filter(item=>item.total>0),ready=applicable.length>0&&applicable.every(item=>item.ready===item.total);
 return ready?'Ready':applicable.some(item=>item.ready>0)?'Needs attention':'Not configured';
}
function artaReadinessOverallState(){
 const status=artaReadinessStatusText();
 return status==='Ready'?'ready':status==='Needs attention'?'missing':'unavailable';
}
function artaReadinessButtonState(){return `is-${artaReadinessOverallState()}`;}
function artaReadinessButtonIcon(){return artaReadinessOverallState()==='ready'?'check-circle':'circle-alert';}
function artaReadinessItem(label,status,state='missing',detail=''){
 const symbol=state==='ready'?'check-circle':state==='unavailable'?'circle-alert':'circle-alert';
 return `<div class="arta-readiness-row"><span class="arta-readiness-label">${escapeHtml(label)}</span><span class="arta-readiness-result is-${state}">${icon(symbol,14)}<span>${escapeHtml(status)}</span></span>${detail?`<details class="arta-readiness-info"><summary aria-label="More information about ${escapeHtml(label)}" title="More information">${icon('info',14)}</summary><p class="arta-readiness-detail">${escapeHtml(detail)}</p></details>`:''}</div>`;
}
function artaAuthorityItem(label,flag,readinessKey){
 const configured=Array.isArray(artaAuthorityUsers),users=(artaAuthorityUsers||[]).filter(user=>user.active===true&&user[flag]===true),designations=[...new Set(users.map(user=>String(user.artaAuthorityDesignation||'').trim()).filter(Boolean))];
  const check=artaReadiness?.actions?.[readinessKey],authorityReady=check?.ready===true||check?.localTestReady===true;
 const state=!configured||typeof check?.ready!=='boolean'?'unavailable':authorityReady?'ready':'missing';
 const designation=!configured?'Unavailable':designations.join(', ');
 const mockVerification=check?.mock===true||check?.isMock===true||/mock|local test/i.test(String(check?.verificationMode||check?.verificationSource||check?.verificationStatus||''));
  const status=state==='unavailable'?'Unavailable':state==='ready'?(mockVerification?'Local mock only':'Verified'):users.length?'Verification incomplete':'Not designated';
 const symbol=state==='ready'?'check-circle':'circle-alert';
 return `<div class="arta-authority-row"><div class="arta-authority-identity"><span class="arta-authority-label">${escapeHtml(label)}</span>${designation?`<span class="arta-authority-designation">${escapeHtml(designation)}</span>`:''}</div><span class="arta-readiness-result is-${state}">${icon(symbol,14)}<span>${escapeHtml(status)}</span></span></div>`;
}
function renderArtaReadinessPopover(){
 const definitions=[['citizensCharter','Service Standards'],['prescribedDeadline','Deadline Calculation'],['statutoryLimit','Processing Limits'],['extensionEligibility','Extension Eligibility'],['extensionCalculation','Extension Calculation']];
 const rows=definitions.filter(([key])=>!['statutoryLimit','extensionEligibility','extensionCalculation'].includes(key)).map(([key,label])=>{
  const counts=artaCapabilityCounts(key);let status,state,detail;
  if(key==='citizensCharter'){
   status=counts.catalog===0?'Unavailable':counts.ready===counts.catalog?'Ready':counts.ready?`${counts.ready} of ${counts.catalog} Verified`:'Not Configured';
   state=counts.catalog===0?'unavailable':counts.ready===counts.catalog?'ready':'missing';
   detail=`${counts.ready} of ${counts.catalog} catalog services have verified standards. ${counts.unconfigured} service${counts.unconfigured===1?' is':'s are'} not configured or verified.`;
  }else if(key==='extensionCalculation'&&counts.total===0){
   const eligibility=artaCapabilityCounts('extensionEligibility');
   status=eligibility.total>0&&eligibility.ready===eligibility.total&&eligibility.notApplicable===eligibility.total?'Not Applicable':'Not Configured';
   state=status==='Not Applicable'?'ready':'missing';
   detail=status==='Not Applicable'?'All verified services are officially ineligible for extension.':'No eligible service currently has a calculation to assess. Record missing extension eligibility decisions for verified services.';
  }else if(counts.total===0){
   status=key==='extensionEligibility'?'Not Configured':'Not Configured';state='missing';
   detail=counts.configured?`No verified service has the classification and duration needed for this assessment. ${counts.excludedVerified} verified service${counts.excludedVerified===1?' lacks':'s lack'} the required information.`:'No verified service standards are available for this assessment.';
  }else{
   const pending=counts.entries.filter(entry=>entry.status==='pending_policy').length;
   const notAssessed=counts.entries.filter(entry=>entry.status==='not_assessed').length;
   const charterLimitCheck=key==='statutoryLimit'&&counts.entries.some(entry=>entry.status==='not_assessed'&&/agency-prescribed Highly Technical limit/i.test(String(entry.reason||'')));
   const notApplicable=counts.entries.filter(entry=>entry.status==='not_applicable').length;
   const exceeds=counts.entries.filter(entry=>entry.status==='exceeds_cap').length;
   if(counts.ready===counts.total){status=key==='extensionEligibility'&&notApplicable===counts.total?'Not Applicable':'Ready';state='ready';}
   else if(key==='statutoryLimit'&&exceeds){status=exceeds===1?'Exceeds Limit':`${exceeds} Exceed Limit`;state='missing';}
   else if(key==='statutoryLimit'&&notAssessed){status=charterLimitCheck?'Check Charter':'Not Assessed';state='missing';}
   else if(pending===counts.missing){status='Pending Policy';state='missing';}
   else if(key==='extensionEligibility') {status=`${counts.ready} of ${counts.total} Verified`;state='missing';}
   else if(counts.ready){status=`${counts.ready} of ${counts.total} Assessed`;state='missing';}
   else {status='Unavailable';state='unavailable';}
   const operational=key==='prescribedDeadline'&&counts.entries.some(entry=>entry.policyScope==='operational');
   const explanation=charterLimitCheck
    ?'Highly Technical services have a general 20-working-day ceiling. Check the approved Citizen’s Charter for any shorter service-specific limit.'
    :counts.reasons.slice(0,2).join(' ');
   const confirmedIneligible=key==='extensionCalculation'?artaCapabilityCounts('extensionEligibility').notApplicable:0;
   detail=`Applies to ${counts.total} verified service${counts.total===1?'':'s'}; ${counts.ready} assessed as ready.${operational?' Deadlines use the documented office-calendar operating rules; this is not an official ARTA interpretation or statutory compliance assessment.':''}${counts.unconfigured?` ${counts.unconfigured} catalog service${counts.unconfigured===1?' is':'s are'} not configured and excluded.`:''}${counts.excludedVerified?` ${counts.excludedVerified} verified service${counts.excludedVerified===1?' lacks':'s lack'} the duration or classification needed here.`:''}${notApplicable?` ${notApplicable} are not applicable.`:''}${confirmedIneligible?` ${confirmedIneligible} officially confirmed service${confirmedIneligible===1?' is':'s are'} not eligible for extension.`:''}${explanation?' '+explanation:''}`;
  }
  return artaReadinessItem(label,status,state,detail);
 });
 const overallClass=`is-${artaReadinessOverallState()}`;
 const calendar=artaReadiness?.system?.checks?.workingCalendar,calendarStatus=calendar?.ready===true?'Ready':!calendar?'Unavailable':calendar.effectiveDate?'Not Assessed':'Not Configured';
 rows.push(artaReadinessItem('Working Calendar',calendarStatus,calendar?.ready===true?'ready':calendar?'missing':'unavailable',calendar?.reason||'The applicable working calendar is unavailable.'));
 const overallStatus=artaReadinessStatusText();
 const overallIndicator=overallStatus==='Needs attention'?'':`<span class="arta-readiness-overall ${overallClass}">${escapeHtml(overallStatus)}</span>`;
 return `<div class="arta-readiness-popover-head"><strong id="artaReadinessTitle">Configuration Readiness</strong>${overallIndicator}</div><div class="arta-readiness-popover-section" aria-label="Service capabilities">${rows.join('')}</div><div class="arta-readiness-popover-section arta-authority-section"><strong>Approval authorities</strong>${artaAuthorityItem('Immediate Supervisor','artaImmediateSupervisor','disapproval')}${artaAuthorityItem('Agency Head','artaAgencyHead','suspension')}</div>`;
}
function setArtaReadinessPopover(open,restoreFocus=false){
 const button=document.getElementById('artaReadinessTrigger');
 // While open the panel is moved to <body>. On close, return every copy to its place in the toolbar; copies
 // left by an earlier render (their toolbar is gone) are removed, so no orphaned panel or duplicate id remains.
 document.querySelectorAll('.arta-readiness-popover').forEach(panel=>{const detached=panel.__actionMenuPlaceholder&&!panel.__actionMenuPlaceholder.isConnected;if(!open||detached){panel.hidden=true;UniServeUX.restoreActionMenu(panel);}});
 const popover=document.getElementById('artaReadinessPopover');
 if(!button||!popover||!button.isConnected||button.closest('[hidden]')){button?.setAttribute('aria-expanded','false');return;}
 button.setAttribute('aria-expanded',String(open));popover.hidden=!open;
 if(open)UniServeUX.positionActionMenu(button,popover);
 else if(restoreFocus)button.focus();
}
function toggleArtaReadinessPopover(event){
 const button=document.getElementById('artaReadinessTrigger');setArtaReadinessPopover(button?.getAttribute('aria-expanded')!=='true');
}
function bindArtaReadinessPopoverEvents(){
 if(artaReadinessPopoverEventsBound)return;artaReadinessPopoverEventsBound=true;
 // The open panel lives in <body>, so clicks inside it are not inside .arta-readiness-control.
 document.addEventListener('click',event=>{if(!event.target.closest('.arta-readiness-control, .arta-readiness-popover'))setArtaReadinessPopover(false);});
 document.addEventListener('keydown',event=>{if(event.key==='Escape'&&document.getElementById('artaReadinessTrigger')?.getAttribute('aria-expanded')==='true'){event.preventDefault();setArtaReadinessPopover(false,true);}});
 const reposition=()=>{if(document.getElementById('artaReadinessTrigger')?.getAttribute('aria-expanded')==='true')setArtaReadinessPopover(true);};
 window.addEventListener('resize',reposition,{passive:true});window.addEventListener('scroll',reposition,{passive:true,capture:true});
}

function toggleArtaDetails(index) {
 const details=document.getElementById(`arta-details-${index}`);
 const trigger=document.getElementById(`arta-service-name-${index}`);
 if(!details||!trigger)return;
 details.hidden=!details.hidden;
 trigger.setAttribute('aria-expanded',String(!details.hidden));
}

function renderArtaList() {
 const list=document.getElementById('artaList');if(!list)return;
 const items=artaServices.map((s,i)=>({s,i})).filter(({s})=>{
  const recorded=artaStandardsVerified(s.arta);
  return UniServeUX.matchesSearch([s.label,s.desc],artaSearch)
   &&(artaFilter==='all'||(artaFilter==='configured'?recorded:!recorded));
 });
 list.innerHTML=items.length?`<div class="table-wrap arta-service-table-wrap"><table class="arta-service-table"><thead><tr><th>Service</th><th>Classification</th><th>Processing Time</th><th>Status</th><th class="arta-action-heading">Action</th></tr></thead><tbody>${items.map(({s,i})=>{
  const a=s.arta||{},recorded=artaStandardsVerified(a),readiness=artaReadiness?.services?.[s.key],status=artaServiceStatus(a,readiness),classification=['Simple','Complex','Highly Technical'].includes(a.classification)?a.classification:'—',processingTime=artaServiceDurationMarkup(a);
  const details=`<dl>${artaDetail('Description',s.desc||'Not specified')}${artaDetail('Classification',recorded?a.classification:'Not Yet Recorded')}${artaDetail('Type of transaction',(ARTA_TRANSACTION_TYPES.find(([value])=>value===a.transactionType)||[])[1]||(recorded?'Not Yet Recorded — required when these standards are next verified':'Not Yet Recorded'))}${artaDetail('Who may avail',a.whoMayAvail||'Not specified')}${artaDetail('Document output',(ARTA_DOCUMENT_OUTPUTS.find(([value])=>value===a.documentOutput)||ARTA_DOCUMENT_OUTPUTS[0])[1])}${artaDetail('Processing time',recorded?(artaServiceDuration(a)||'Not Yet Recorded'):'Not Yet Recorded')}${artaDetail('Approved Citizen’s Charter reference',recorded?a.charterReference:'Not Yet Recorded')}<div><dt>Walk-in requirements</dt><dd>${artaVisitRequirementsHtml(s,'walkin')}</dd></div><div><dt>Appointment requirements</dt><dd>${artaVisitRequirementsHtml(s,'appointment')}</dd></div>${a?artaDetail('Service procedures',artaProcedureSummary(a))+((a.paymentRequirement||'unverified')==='required'?artaDetail('Fees and payment details',a.fees):'')+artaDetail('Payment requirement',({required:'Required',not_required:'Not required',unverified:'Not verified'})[a.paymentRequirement]||'Not verified')+(a.requiredDocuments?artaDetail('Previous document notes',a.requiredDocuments):''):''}</dl>`;
  return `<tr class="arta-row"><td class="arta-name"><div class="arta-service-cell"><span class="arta-service-icon" aria-hidden="true">${icon(artaServiceIconName(s),18)}</span><div class="arta-service-summary"><button type="button" class="arta-service-name" id="arta-service-name-${i}" aria-expanded="false" aria-controls="arta-details-${i}" onclick="toggleArtaDetails(${i})"><strong>${escapeHtml(s.label)}</strong></button><p title="${escapeHtml(s.desc||'')}">${escapeHtml(s.desc||'')}</p></div></div><span class="arta-mobile-label">Service</span></td><td data-label="Classification"><span class="arta-mobile-label">Classification</span><span class="arta-table-value">${escapeHtml(classification)}</span></td><td data-label="Processing Time"><span class="arta-mobile-label">Processing Time</span><span class="arta-table-value arta-processing-time">${processingTime}</span></td><td data-label="Status"><span class="arta-mobile-label">Status</span><span class="arta-status-badge is-${status.key}">${escapeHtml(status.label)}</span></td><td class="arta-edit-cell"><span class="arta-mobile-label">Action</span><button type="button" class="icon-btn" title="Edit ${escapeHtml(s.label)}" aria-label="Edit ${escapeHtml(s.label)}" onclick="openArtaService(${i})">${icon('edit',16)}</button></td></tr><tr class="arta-details-row" id="arta-details-${i}" hidden><td colspan="5"><div class="arta-details">${details}</div></td></tr>`;
 }).join('')}</tbody></table></div>`:'<div class="arta-empty">No services found.</div>';
}

async function openArtaService(index) {
 const service=artaServices[index],a=service.arta||{},recorded=artaStandardsVerified(a);
 const procedureState=readArtaProcedureSteps(a);
 // Procedure fields are single-line inputs, which drop line breaks from older multi-line text; compare
 // what the field can actually hold so an untouched legacy procedure is not treated as edited.
 const sameProcedureText=(left,right)=>String(left||'').replace(/[\r\n]/g,'')===String(right||'').replace(/[\r\n]/g,'');
 const draftKey='uniserve_arta_service_draft:'+(currentUser?.id||'')+':'+service.key,draftBase=JSON.stringify(a);
 let serviceDraft=null;try{serviceDraft=JSON.parse(sessionStorage.getItem(draftKey)||'null');}catch(_){}
 if(serviceDraft&&(serviceDraft.base!==draftBase||!serviceDraft.fields||!Array.isArray(serviceDraft.procedures))){serviceDraft=null;try{sessionStorage.removeItem(draftKey);}catch(_){}}
 const clearServiceDraft=()=>{try{sessionStorage.removeItem(draftKey);}catch(_){}};
 let procedureRows=serviceDraft?serviceDraft.procedures.map(step=>({clientAction:String(step.clientAction||''),procedure:String(step.procedure||''),personnel:String(step.personnel||''),durationComponents:Object.fromEntries(['workingDays','hours','minutes'].map(key=>[key,Number(step.durationComponents?.[key]||0)])),expanded:true})):procedureState.steps.map(step=>({...step,expanded:false}));
 const initialProcessingDuration=normalizeArtaDuration(a.processingDuration,a.processingTime,a.processingUnit)||{workingDays:0,hours:0,minutes:0};
 const select=(id,values,current)=>'<select id="'+id+'"><option value="">Select</option>'+values.map(value=>'<option value="'+escapeHtml(value)+'"'+(value===current?' selected':'')+'>'+escapeHtml(value==='Working Days'?'Working days':value)+'</option>').join('')+'</select>';
 const actionField=(index,kind,label,value,maxLength,required=false)=>{
  const id='artaProcedure'+kind+index;
  return '<div class="field arta-procedure-field"><label for="'+id+'">'+label+(required?' <span class="arta-required" aria-hidden="true">*</span>':'')+'</label><input id="'+id+'" class="arta-procedure-text" type="text" maxlength="'+maxLength+'" placeholder="Enter '+label.toLowerCase()+'" value="'+escapeHtml(value)+'"'+(required?' required':'')+'></div>';
 };
 const procedureRow=(step,rowIndex)=>{
  return '<article class="arta-procedure-row" data-procedure-index="'+rowIndex+'"><details class="arta-procedure-disclosure"'+(step.expanded===false?'':' open')+'><summary><strong>Step '+(rowIndex+1)+'</strong><span class="arta-procedure-summary" data-procedure-summary>'+escapeHtml(step.procedure||'Agency action not set')+'</span><span class="arta-procedure-chevron" aria-hidden="true">'+icon('chevron-right',14)+'</span></summary><div class="arta-procedure-fields">'+
   actionField(rowIndex,'ClientAction','Client action',step.clientAction,1000)+
   actionField(rowIndex,'Description','Agency action',step.procedure,1000,true)+
   actionField(rowIndex,'Personnel','Responsible personnel or designation',step.personnel,300,true)+
   '<div class="field arta-procedure-field arta-procedure-time-field"><div class="arta-procedure-duration-fields">'+[['workingDays','Working Days'],['hours','Hours'],['minutes','Minutes']].map(([key,label])=>'<div><label for="artaProcedure'+key+rowIndex+'">'+label+' <span class="arta-required" aria-hidden="true">*</span></label><input id="artaProcedure'+key+rowIndex+'" type="number" class="arta-procedure-duration" data-duration-unit="'+key+'" min="0" max="9007199254740991" step="1" value="'+escapeHtml(step.durationComponents?.[key]??0)+'" inputmode="numeric" required></div>').join('')+'</div></div>'+ 
   '</div></details><button type="button" class="icon-btn arta-procedure-remove" data-remove-procedure="'+rowIndex+'" aria-label="Remove step '+(rowIndex+1)+'" title="Remove step">'+icon('trash',14)+'</button></article>';
 };
 const renderProcedureRows=()=>procedureRows.length?procedureRows.map(procedureRow).join(''):'<p class="arta-procedure-empty">No steps recorded</p>';
 const readProcedureRow=row=>{
  return {
   clientAction:row.querySelector('input[id^="artaProcedureClientAction"]')?.value||'',
   procedure:row.querySelector('input[id^="artaProcedureDescription"]')?.value||'',
   personnel:row.querySelector('input[id^="artaProcedurePersonnel"]')?.value||'',
   durationComponents:Object.fromEntries(['workingDays','hours','minutes'].map(key=>[key,Number(row.querySelector('[data-duration-unit="'+key+'"]')?.value||0)])),
   expanded:row.querySelector('.arta-procedure-disclosure')?.open!==false
  };
 };
 const charterConfigured=Boolean(artaCitizenCharter?.documentTitle&&artaCitizenCharter?.edition&&artaCitizenCharter?.effectiveDate);
 const charterIsLocalMock=artaCitizenCharter?.localMockData===true||(charterConfigured&&artaReadiness?.system?.mock===true);
 const charterProvenance=charterIsLocalMock?'Local mock data':artaCitizenCharter?.verified===true&&artaCitizenCharter?.verifiedAt?'Officially verified':'Not verified';
 const charterSnapshotMatchesCurrent=Boolean(a.charterDocumentSnapshot&&artaCitizenCharter&&a.charterDocumentSnapshot.documentTitle===artaCitizenCharter.documentTitle&&a.charterDocumentSnapshot.edition===artaCitizenCharter.edition&&a.charterDocumentSnapshot.effectiveDate===artaCitizenCharter.effectiveDate&&(a.charterDocumentSnapshot.officialUrl||null)===(artaCitizenCharter.officialUrl||null)&&(a.charterDocumentSnapshot.verifiedAt||null)===(artaCitizenCharter.verifiedAt||null));
 const savedProceduresComplete=!procedureState.structured||procedureState.steps.every(step=>step.procedure.trim()&&step.personnel.trim()&&artaDurationPositive(step.durationComponents));
 const savedPaymentComplete=['required','not_required'].includes(a.paymentRequirement)&&(a.paymentRequirement!=='required'||Boolean(String(a.fees||'').trim()));
 const extensionStatus=a.extensionEligibility?.verified===true?(a.extensionEligibility?.eligible===true?'eligible':a.extensionEligibility?.ineligibleConfirmed===true?'ineligible':'not_configured'):'not_configured';
 const savedVerificationComplete=['Simple','Complex','Highly Technical'].includes(a.classification)&&artaDurationPositive(initialProcessingDuration)&&artaValidDate(a.effectiveDate)&&savedProceduresComplete&&savedPaymentComplete;
 const initialConfirmation=recorded&&savedVerificationComplete&&charterConfigured&&!charterIsLocalMock&&artaCitizenCharter?.verified===true&&Boolean(artaCitizenCharter?.verifiedAt)&&charterSnapshotMatchesCurrent&&a.standardsVerificationSource!=='local_mock';
 const savedCharterLabel=a.charterDocumentSnapshot?`${a.charterDocumentSnapshot.documentTitle} — ${a.charterDocumentSnapshot.edition}`:(a.charterReference||'Not recorded');
 const currentCharterLabel=charterConfigured?`${artaCitizenCharter.documentTitle} — ${artaCitizenCharter.edition}`:'';
 const savedReferenceMatchesCurrent=Boolean(currentCharterLabel&&(savedCharterLabel===currentCharterLabel||savedCharterLabel.startsWith(currentCharterLabel+'; ')));
 const showSavedServiceReference=recorded&&savedCharterLabel!=='Not recorded'&&(!charterConfigured||!savedReferenceMatchesCurrent);
 const body=[
  '<form id="artaServiceStandardsForm" class="arta-form arta-service-form" novalidate>',
  '<nav class="arta-service-tabs" role="tablist" aria-label="Service standard sections">',
  '<button type="button" id="artaTabStandards" role="tab" aria-controls="artaPanelStandards" aria-selected="true" tabindex="0" data-service-tab="standards">'+icon('checkin',15)+'<span>Service standards</span></button>',
  '<button type="button" id="artaTabCharter" role="tab" aria-controls="artaPanelCharter" aria-selected="false" tabindex="-1" data-service-tab="charter">'+icon('folder',15)+'<span>Citizen&#39;s Charter</span></button>',
  '<button type="button" id="artaTabProcedures" role="tab" aria-controls="artaPanelProcedures" aria-selected="false" tabindex="-1" data-service-tab="procedures">'+icon('clipboard-list',15)+'<span>Procedures</span></button>',
  '<button type="button" id="artaTabRequirements" role="tab" aria-controls="artaPanelRequirements" aria-selected="false" tabindex="-1" data-service-tab="requirements">'+icon('check-circle',15)+'<span>Requirements</span></button>',
  '<button type="button" id="artaTabFeesPolicies" role="tab" aria-controls="artaPanelFeesPolicies" aria-selected="false" tabindex="-1" data-service-tab="fees">'+icon('sliders',15)+'<span>Fees &amp; policies</span></button>',
  '</nav>',
  '<div class="arta-service-content">',
  '<section class="arta-service-panel" id="artaPanelStandards" role="tabpanel" aria-labelledby="artaTabStandards" data-service-panel="standards"><h4>Service standards</h4><div class="arta-service-standard-grid">'+
   '<div class="field"><label for="artaClass">Classification</label><select id="artaClass"><option value="">Select classification</option><option value="Simple"'+(a.classification==='Simple'?' selected':'')+'>Simple</option><option value="Complex"'+(a.classification==='Complex'?' selected':'')+'>Complex</option><option value="Highly Technical"'+(a.classification==='Highly Technical'?' selected':'')+'>Highly Technical</option></select></div>'+
   '<div class="field"><label for="artaTransactionType">Type of transaction</label><select id="artaTransactionType"><option value="">Select type of transaction</option>'+ARTA_TRANSACTION_TYPES.map(([value,label])=>'<option value="'+value+'"'+(a.transactionType===value?' selected':'')+'>'+escapeHtml(label)+'</option>').join('')+'</select></div>'+
   '<div class="field"><label for="artaWhoMayAvail">Who may avail <span class="muted">(optional)</span></label><textarea id="artaWhoMayAvail" rows="2" maxlength="1000" placeholder="As stated in the Citizen&#39;s Charter">'+escapeHtml(a.whoMayAvail||'')+'</textarea></div>'+
   '<div class="field arta-overall-duration-field"><label>Processing time <span class="arta-required" aria-hidden="true">*</span></label><div class="arta-processing-duration-fields">'+[['workingDays','Working Days'],['hours','Hours'],['minutes','Minutes']].map(([key,label])=>'<div><label for="artaProcessing'+key+'">'+label+'</label><input id="artaProcessing'+key+'" class="arta-processing-duration" type="number" min="0" max="9007199254740991" step="1" value="'+escapeHtml(initialProcessingDuration[key])+'" inputmode="numeric" required></div>').join('')+'</div><p class="field-hint" id="artaProcessingLimitHint" aria-live="polite">Enter the Charter duration as written. Zero is allowed for unused units.</p></div>'+
   '<div class="field"><label for="artaEffectiveDate">Effective date</label><input type="date" id="artaEffectiveDate" value="'+escapeHtml(a.effectiveDate||'')+'"></div></div></section>',
  '<section class="arta-service-panel" id="artaPanelCharter" role="tabpanel" aria-labelledby="artaTabCharter" data-service-panel="charter" hidden><div class="arta-section-header"><h4>Citizen&#39;s Charter</h4><button type="button" class="btn btn-arta-outline btn-sm arta-configure-charter" id="artaConfigureCharter" onclick="closeModal();navigate(\'settings\')">Configure</button></div><div class="arta-charter-summary"><div><span>Charter title</span><strong>'+escapeHtml(artaCitizenCharter?.documentTitle||'Not configured')+'</strong></div><div><span>Edition</span><strong>'+escapeHtml(artaCitizenCharter?.edition||'Not provided')+'</strong></div><div><span>Effective date</span><strong>'+(charterConfigured?escapeHtml(artaCitizenCharter.effectiveDate):'Not provided')+'</strong></div><span class="arta-charter-provenance">'+escapeHtml(charterProvenance)+'</span>'+(charterConfigured&&artaCitizenCharter.officialUrl?'<a href="'+escapeHtml(artaCitizenCharter.officialUrl)+'" target="_blank" rel="noopener noreferrer">View document</a>':'')+'</div>'+(showSavedServiceReference?'<p class="arta-charter-history">Saved service reference: '+escapeHtml(savedCharterLabel)+'.</p>':'')+'<div class="field"><label for="artaCharterPage">Page or section <span class="muted">(optional)</span></label><input type="text" id="artaCharterPage" maxlength="300" value="'+escapeHtml(a.charterPageReference||'')+'" placeholder="Page, section or item"></div></section>',
  '<section class="arta-service-panel" id="artaPanelProcedures" role="tabpanel" aria-labelledby="artaTabProcedures" data-service-panel="procedures" hidden><div class="arta-section-header"><h4>Procedures</h4></div><div id="artaProcedureRows" class="arta-procedure-list">'+renderProcedureRows()+'</div><div class="arta-procedure-actions"><button type="button" class="btn btn-arta-outline btn-sm calendar-duty-add arta-procedure-add" data-add-procedure>'+icon('plus',13)+'<span>Add step</span></button></div></section>',
  '<section class="arta-service-panel" id="artaPanelRequirements" role="tabpanel" aria-labelledby="artaTabRequirements" data-service-panel="requirements" hidden><h4>Requirements and forms</h4><div class="arta-requirements-columns"><section><h5>Walk-in</h5>'+artaVisitRequirementsHtml(service,'walkin')+'</section><section><h5>Appointment</h5>'+artaVisitRequirementsHtml(service,'appointment')+'</section></div></section>',
  '<section class="arta-service-panel" id="artaPanelFeesPolicies" role="tabpanel" aria-labelledby="artaTabFeesPolicies" data-service-panel="fees" hidden><h4>Fees &amp; policies</h4><div class="field"><label for="artaDocumentOutput">Document Output</label><select id="artaDocumentOutput">'+ARTA_DOCUMENT_OUTPUTS.map(([value,label])=>'<option value="'+value+'"'+((ARTA_DOCUMENT_OUTPUTS.some(([known])=>known===a.documentOutput)?a.documentOutput:'not_confirmed')===value?' selected':'')+'>'+escapeHtml(label)+'</option>').join('')+'</select></div><fieldset class="field arta-coverage-fieldset"><legend>Section 10 automatic approval coverage</legend><p class="field-hint">Record only a determination already made and documented by the OSS or its legal office. This setting does not decide coverage, and UniServe never grants or declares automatic approval: under RA 11032 §10 and IRR Rule VIII §§1 and 4, ARTA verifies and declares it upon the applicant\'s complaint.</p><label for="artaAutomaticApprovalCoverage">Validated determination</label><select id="artaAutomaticApprovalCoverage">'+[['not_determined','Not yet determined'],['covered_original_application','Covered: original application under Section 10'],['not_covered','Not covered']].map(([value,label])=>'<option value="'+value+'"'+(((['covered_original_application','not_covered'].includes(a.automaticApprovalCoverage?.status)?a.automaticApprovalCoverage.status:'not_determined'))===value?' selected':'')+'>'+escapeHtml(label)+'</option>').join('')+'</select><label for="artaCoverageCategory">Statutory category (for covered services)</label><select id="artaCoverageCategory"><option value="">Select</option>'+['license','clearance','permit','certification','authorization'].map(c=>'<option value="'+c+'"'+(a.automaticApprovalCoverage?.category===c?' selected':'')+'>'+c.charAt(0).toUpperCase()+c.slice(1)+'</option>').join('')+'</select><label for="artaCoverageAuthority">Determined by (name)</label><input type="text" id="artaCoverageAuthority" maxlength="200" value="'+escapeHtml(a.automaticApprovalCoverage?.authorityName||'')+'"><label for="artaCoverageDesignation">Designation</label><input type="text" id="artaCoverageDesignation" maxlength="200" value="'+escapeHtml(a.automaticApprovalCoverage?.authorityDesignation||'')+'"><label for="artaCoverageReference">Validation document reference</label><input type="text" id="artaCoverageReference" maxlength="300" value="'+escapeHtml(a.automaticApprovalCoverage?.validationReference||'')+'"><label for="artaCoverageDate">Determination date</label><input type="date" id="artaCoverageDate" value="'+escapeHtml(a.automaticApprovalCoverage?.determinationDate||'')+'"><label for="artaCoverageBasis">Basis (statutory category, original vs. renewal, Charter reference)</label><textarea id="artaCoverageBasis" maxlength="1000">'+escapeHtml(a.automaticApprovalCoverage?.basis||'')+'</textarea>'+((a.automaticApprovalCoverageHistory||[]).length?'<p class="field-hint">'+(a.automaticApprovalCoverageHistory.length)+' recorded determination(s); the history is kept in the audit log.</p>':'')+'</fieldset><div class="field"><label for="artaPaymentRequirement">Payment requirement</label><select id="artaPaymentRequirement"><option value="unverified"'+((a.paymentRequirement||'unverified')==='unverified'?' selected':'')+'>Not yet verified</option><option value="not_required"'+(a.paymentRequirement==='not_required'?' selected':'')+'>No payment required</option><option value="required"'+(a.paymentRequirement==='required'?' selected':'')+'>Payment required</option></select><p id="artaPaymentNotRequired" class="arta-payment-state"'+(a.paymentRequirement==='not_required'?'':' hidden')+'>No service fee is required.</p><p id="artaPaymentUnverified" class="arta-payment-state"'+((a.paymentRequirement||'unverified')==='unverified'?'':' hidden')+'>Payment requirement has not been verified.</p></div><div id="artaPaymentRequiredFields" class="field arta-payment-required-fields"'+(a.paymentRequirement==='required'?'':' hidden')+'><label for="artaFees">Service fee and payment details</label><textarea id="artaFees" maxlength="2000" rows="2" placeholder="Describe applicable fees, charges, or payment conditions">'+escapeHtml(a.fees||'')+'</textarea></div><div class="arta-extension-control"><div class="field arta-extension-status-field"><label for="artaExtensionStatus">Citizen&#39;s Charter extension status</label><select id="artaExtensionStatus"><option value="not_configured"'+(extensionStatus==='not_configured'?' selected':'')+'>Not verified</option><option value="eligible"'+(extensionStatus==='eligible'?' selected':'')+'>Eligible</option><option value="ineligible"'+(extensionStatus==='ineligible'?' selected':'')+'>Not eligible</option></select></div><small>Record the approved Charter basis and authorization.</small><div id="artaExtensionDetails" class="arta-extension-details" '+(extensionStatus!=='not_configured'?'':'hidden')+'><div class="arta-field-pair"><div class="field"><label for="artaExtensionCharter">Charter reference</label><input id="artaExtensionCharter" type="text" minlength="10" maxlength="1000" value="'+escapeHtml(a.extensionEligibility?.charterReference||'')+'"></div><div class="field"><label for="artaExtensionApproval">Approval reference</label><input id="artaExtensionApproval" type="text" minlength="8" maxlength="500" value="'+escapeHtml(a.extensionEligibility?.approvalReference||'')+'"></div><div class="field"><label for="artaExtensionDate">Effective date</label><input id="artaExtensionDate" type="date" value="'+escapeHtml(a.extensionEligibility?.effectiveDate||'')+'"></div><div class="field" id="artaExtensionNoticeField" '+(extensionStatus==='eligible'?'':'hidden')+'><label for="artaExtensionNotice">Notice route</label>'+select('artaExtensionNotice',['signed','alternative'],a.extensionEligibility?.noticeMethod||'')+'</div></div></div></div></section>',
  '</div>',
  '<div class="field arta-verification arta-standards-confirmation" hidden><label class="calendar-check arta-confirmation-check"><input id="artaStandardsVerified" type="checkbox" '+(initialConfirmation?'checked':'')+' disabled aria-describedby="artaStandardsConfirmationHint"> <span>I confirm these standards match the approved Citizen&#39;s Charter.</span></label><p class="field-hint arta-confirmation-hint" id="artaStandardsConfirmationHint">Complete all required service standards to enable confirmation.</p></div>',
  '</form>'
 ].join(''); openModal('<span class="arta-service-modal-heading"><span>Edit Service Standards</span><small>'+escapeHtml(service.label)+'</small></span>',body,[
  {label:'Cancel',cls:'btn-arta-outline',action:()=>{clearServiceDraft();closeModal();}},
  {label:'Save Changes',cls:'btn-primary',action:async()=>{
   const form=document.querySelector('#activeModal .arta-service-form');
   if(!form)return;
   const value=id=>document.getElementById(id).value.trim();
   const standardsVerified=document.getElementById('artaStandardsVerified').checked;
   if(standardsVerified){const eligibility=verificationEligibility();if(!eligibility.eligible)focusServiceField(eligibility.field,eligibility.reason||'Complete all required service standards before confirming.');}
   const classification=value('artaClass'),transactionType=value('artaTransactionType'),whoMayAvail=value('artaWhoMayAvail'),processingDuration={workingDays:Number(value('artaProcessingworkingDays')||0),hours:Number(value('artaProcessinghours')||0),minutes:Number(value('artaProcessingminutes')||0)},legacyProcessing=artaDurationLegacyPair(processingDuration),charterPageReference=value('artaCharterPage'),effectiveDate=value('artaEffectiveDate');
   const processingValidation=artaProcessingTimeValidation(classification,processingDuration);
   // Enforce the classification and duration when confirming standards or when either value is edited. A service
   // whose classification or duration has not been recorded yet can still save unrelated changes; no value is assumed.
   const processingChanged=classification!==(a.classification||'')||JSON.stringify(processingDuration)!==JSON.stringify(initialProcessingDuration);
   const processingIncomplete=!classification||!artaDurationPositive(processingDuration);
   const processingCleared=(Boolean(a.classification)&&!classification)||(artaDurationPositive(initialProcessingDuration)&&!artaDurationPositive(processingDuration));
   if(!processingValidation.valid&&(standardsVerified||processingCleared||(processingChanged&&!processingIncomplete)))focusServiceField(processingValidation.field==='classification'?'#artaClass':'#artaProcessingworkingDays',processingValidation.message);
   // Services verified before Type of transaction was required may save operational settings; the server
   // still requires the type whenever a service-standard field changes.
   if(standardsVerified&&!transactionType&&!artaStandardsVerified(a))focusServiceField('#artaTransactionType','Select the type of transaction from the Citizen\'s Charter before confirming.');
   if(standardsVerified&&!charterConfigured)focusServiceField('#artaConfigureCharter','Configure the Citizen\'s Charter in System Settings before confirming service standards.');
   if(standardsVerified&&!artaValidDate(effectiveDate))focusServiceField('#artaEffectiveDate','Enter the effective date of the approved service standards before confirming.');
   const paymentRequirement=value('artaPaymentRequirement'),feeDetails=value('artaFees');
   if(standardsVerified&&!['required','not_required'].includes(paymentRequirement))focusServiceField('#artaPaymentRequirement','Confirm whether payment is required before verifying these standards.');
   if(standardsVerified&&paymentRequirement==='required'&&!feeDetails)focusServiceField('#artaFees','Enter the applicable fee or payment details before verifying these standards.');
   const currentRows=[...form.querySelectorAll('.arta-procedure-row')].map(readProcedureRow);
   currentRows.forEach((step,rowIndex)=>{
    const original=procedureState.steps[rowIndex];
    const unchanged=original&&['clientAction','procedure','personnel'].every(key=>sameProcedureText(step[key],original[key]))&&JSON.stringify(step.durationComponents)===JSON.stringify(original.durationComponents);
    const hasPositiveDuration=artaDurationPositive(step.durationComponents),hasAny=Boolean(step.clientAction.trim()||step.procedure.trim()||step.personnel.trim()||hasPositiveDuration);
    const validDuration=Object.values(step.durationComponents).every(value=>Number.isSafeInteger(value)&&value>=0&&value<=Number.MAX_SAFE_INTEGER);
    const complete=Boolean(step.procedure.trim()&&step.personnel.trim()&&hasPositiveDuration&&validDuration);
    const row=form.querySelectorAll('.arta-procedure-row')[rowIndex];
    const requireStructuredStep=procedureState.structured||!unchanged;
    if(standardsVerified&&requireStructuredStep&&!hasAny)focusServiceField(row?.querySelector('input[id^="artaProcedureDescription"]'),'Complete or remove each procedure step before verifying the service standards.');
    if(standardsVerified&&requireStructuredStep&&hasAny&&!complete){
     const agency=row?.querySelector('input[id^="artaProcedureDescription"]'),personnelField=row?.querySelector('input[id^="artaProcedurePersonnel"]');
     const badPart=Object.keys(step.durationComponents).find(key=>!Number.isSafeInteger(step.durationComponents[key])||step.durationComponents[key]<0||step.durationComponents[key]>Number.MAX_SAFE_INTEGER);
     const target=!step.procedure.trim()?agency:!step.personnel.trim()?personnelField:badPart?row?.querySelector('[data-duration-unit="'+badPart+'"]'):!hasPositiveDuration?row?.querySelector('[data-duration-unit="workingDays"]'):agency;
     focusServiceField(target,'Enter agency action, responsible designation, and non-negative whole duration components with a positive total.');
    }
   });
   const unchangedLegacy=!procedureState.structured&&currentRows.length===1&&procedureState.steps.length===1&&['clientAction','procedure','personnel'].every(key=>sameProcedureText(currentRows[0][key],procedureState.steps[0][key]))&&JSON.stringify(currentRows[0].durationComponents)===JSON.stringify(procedureState.steps[0].durationComponents);
   const procedures=unchangedLegacy?String(a.procedures||''):currentRows.length?ARTA_PROCEDURE_STEPS_PREFIX_V2+JSON.stringify(currentRows.map(step=>({clientAction:step.clientAction.trim(),procedure:step.procedure.trim(),personnel:step.personnel.trim(),durationComponents:step.durationComponents}))):'';
   const personnel=unchangedLegacy?String(a.personnel||''):currentRows.map((step,rowIndex)=>step.personnel.trim()?(rowIndex+1)+'. '+step.personnel.trim():'').filter(Boolean).join('\n');
   if(procedures.length>5000)focusServiceField('#artaProcedureRows','Reduce procedure details so they fit the service record.');
   if(personnel.length>2000)focusServiceField('.arta-procedure-personnel','Shorten the responsible personnel entries to fit the service record.');
   const extensionStatus=value('artaExtensionStatus'),extensionEligible=extensionStatus==='eligible';
   let extensionEligibility=extensionStatus==='not_configured'?{eligible:false}:null,extensionConfigurationSkipped=false;
   if(extensionStatus!=='not_configured'){
    const candidate={eligible:extensionEligible,ineligibleConfirmed:extensionStatus==='ineligible',charterReference:value('artaExtensionCharter'),approvalReference:value('artaExtensionApproval'),effectiveDate:value('artaExtensionDate'),...(extensionEligible?{noticeMethod:value('artaExtensionNotice')}:{})};
    if(candidate.charterReference.length>=10&&candidate.approvalReference.length>=8&&artaValidDate(candidate.effectiveDate)&&candidate.effectiveDate<=manilaToday()&&(!extensionEligible||['signed','alternative'].includes(candidate.noticeMethod)))extensionEligibility=candidate;
    else extensionConfigurationSkipped=true;
   }
   const documentOutput=value('artaDocumentOutput')||'not_confirmed';
   const coverageStatus=value('artaAutomaticApprovalCoverage')||'not_determined';
   const automaticApprovalCoverage=coverageStatus==='not_determined'?{status:'not_determined'}:{status:coverageStatus,category:coverageStatus==='covered_original_application'?(value('artaCoverageCategory')||null):null,authorityName:value('artaCoverageAuthority'),authorityDesignation:value('artaCoverageDesignation'),validationReference:value('artaCoverageReference'),determinationDate:value('artaCoverageDate'),basis:value('artaCoverageBasis')};
   if(coverageStatus!=='not_determined'&&(!automaticApprovalCoverage.authorityName||!automaticApprovalCoverage.authorityDesignation||automaticApprovalCoverage.validationReference.length<8||!automaticApprovalCoverage.determinationDate||automaticApprovalCoverage.basis.length<10||(coverageStatus==='covered_original_application'&&!automaticApprovalCoverage.category))){toast('Section 10 coverage needs the deciding authority, designation, validation reference (8+ characters), date, basis (10+ characters) and, if covered, the statutory category.','err');return;}
   const editableStandardsChanged=()=>form.querySelector('#artaClass').value!==(a.classification||'')||whoMayAvail!==(a.whoMayAvail||'')||form.querySelector('#artaTransactionType').value!==(a.transactionType||'')||JSON.stringify(processingDuration)!==JSON.stringify(initialProcessingDuration)||effectiveDate!==(a.effectiveDate||'')||charterPageReference!==(a.charterPageReference||'')||paymentRequirement!==(a.paymentRequirement||'unverified')||feeDetails!==String(a.fees||'').trim()||proceduresChanged(currentRows);
   const standardsVerifiedPayload=verification.disabled&&recorded&&!editableStandardsChanged()?undefined:standardsVerified;
   const stableCharterReference=recorded&&charterSnapshotMatchesCurrent&&charterPageReference===(a.charterPageReference||'')?a.charterReference:null;
   const data={procedures,fees:feeDetails,personnel,...(extensionEligibility?{extensionEligibility}:{}),paymentRequirement,documentOutput,automaticApprovalCoverage,classification:classification||null,transactionType:transactionType||null,whoMayAvail:whoMayAvail||null,processingDuration,...legacyProcessing,charterPageReference:charterPageReference||null,effectiveDate:effectiveDate||null,...(stableCharterReference?{charterReference:stableCharterReference}:{}),...(standardsVerifiedPayload===undefined?{}:{standardsVerified:standardsVerifiedPayload})};
   let result;
   try{result=await UniServeUX.request('/services/'+encodeURIComponent(service.key)+'/arta','PUT',data);}
   catch(error){
    const message=String(error?.message||'');
    if(/procedure|step|personnel|duration/i.test(message)){
     const row=form.querySelector('.arta-procedure-row');
     const target=/client action/i.test(message)?row?.querySelector('input[id^="artaProcedureClientAction"]'):/personnel|designation/i.test(message)?row?.querySelector('input[id^="artaProcedurePersonnel"]'):/duration|processing time/i.test(message)?row?.querySelector('.arta-procedure-duration'):row?.querySelector('input[id^="artaProcedureDescription"]');
     focusServiceField(target||form.querySelector('[data-add-procedure]'),message);
    }
    if(/extension|approval|notice route/i.test(message))focusServiceField(/date/i.test(message)?'#artaExtensionDate':/approval|delegation/i.test(message)?'#artaExtensionApproval':/notice/i.test(message)?'#artaExtensionNotice':/select either/i.test(message)?'#artaExtensionStatus':'#artaExtensionCharter',message);
    if(/payment|fee/i.test(message))focusServiceField(/fee/i.test(message)?'#artaFees':'#artaPaymentRequirement',message);
    if(/effective date/i.test(message))focusServiceField('#artaEffectiveDate',message);
    if(/type of transaction/i.test(message))focusServiceField('#artaTransactionType',message);
    if(/classification/i.test(message))focusServiceField('#artaClass',message);
    if(/processing duration|processing period|statutory limit/i.test(message))focusServiceField('#artaProcessingworkingDays',message);
    if(/citizen|charter/i.test(message))focusServiceField(/page|section|reference/i.test(message)?'#artaCharterPage':'#artaConfigureCharter',message);
    if(/standard/i.test(message))focusServiceField('#artaStandardsVerified',message);
    throw error;
   }
   const saveMessage=result.verified===true?'Service standards saved and verified.':result.localMock===true?'Draft saved for local testing; standards remain unverified.':'Draft saved; standards remain unverified.';
   const finalMessage=(result.limitComparison==='exceeds_statutory_limit'?saveMessage+' The verified Charter period exceeds the statutory working-day limit.':result.limitComparison==='requires_authoritative_review'?saveMessage+' Compound duration was recorded, but statutory comparison and deadline calculation need an officially confirmed counting rule.':result.limitComparison==='requires_policy_confirmation'?saveMessage+' Statutory limit comparison for this unit still needs policy verification.':saveMessage)+(extensionConfigurationSkipped?' Incomplete extension changes were not saved.':'');
   clearServiceDraft();closeModal();await renderArtaServices();toast(finalMessage,'ok');
  }}
 ]);
 const modal=document.querySelector('#activeModal .modal');
 modal?.classList.add('arta-service-modal');
 const form=modal?.querySelector('.arta-service-form');
 if(!form)return;
 const footer=modal.querySelector('.modal-foot'),confirmation=form.querySelector('.arta-standards-confirmation');
 if(footer&&confirmation){
  const actions=document.createElement('div');actions.className='arta-service-footer-actions';
  [...footer.querySelectorAll(':scope > button')].forEach(button=>actions.append(button));
  confirmation.hidden=false;
  confirmation.querySelector('input')?.setAttribute('form',form.id);
  footer.prepend(confirmation);footer.append(actions);
 }
 const content=form.querySelector('.arta-service-content');
 const tabButtons=[...form.querySelectorAll('[role="tab"]')],tabPanels=[...form.querySelectorAll('[role="tabpanel"]')];
 const tabList=form.querySelector('[role="tablist"]'),setTabOrientation=()=>tabList?.setAttribute('aria-orientation',window.matchMedia('(max-width: 700px)').matches?'horizontal':'vertical');
 setTabOrientation();
 const activateServiceTab=(name,focus=false)=>{
  setTabOrientation();
  const selected=tabButtons.find(button=>button.dataset.serviceTab===name);if(!selected)return;
  tabButtons.forEach(button=>{const active=button===selected;button.setAttribute('aria-selected',String(active));button.tabIndex=active?0:-1;});
  tabPanels.forEach(panel=>{panel.hidden=panel.dataset.servicePanel!==name;});
  if(content)content.scrollTop=0;
  if(focus)selected.focus();
 };
 tabButtons.forEach((button,index)=>button.addEventListener('click',()=>activateServiceTab(button.dataset.serviceTab)));
 tabList?.addEventListener('keydown',event=>{
  const horizontal=window.matchMedia('(max-width: 700px)').matches;
  const previous=horizontal?'ArrowLeft':'ArrowUp',nextKey=horizontal?'ArrowRight':'ArrowDown';
  if(![previous,nextKey,'Home','End'].includes(event.key))return;
  event.preventDefault();
  const current=tabButtons.indexOf(event.target.closest('[role="tab"]'));
  const next=event.key==='Home'?0:event.key==='End'?tabButtons.length-1:(current+(event.key===nextKey?1:-1)+tabButtons.length)%tabButtons.length;
  activateServiceTab(tabButtons[next].dataset.serviceTab,true);
 });
 const focusServiceField=(target,message)=>{
  const field=typeof target==='string'?(form.querySelector(target)||modal.querySelector(target)):target;
  if(field){
   const panel=field.closest('[data-service-panel]');if(panel)activateServiceTab(panel.dataset.servicePanel);
   else if(field.id==='artaStandardsVerified')activateServiceTab('standards');
   const disclosure=field.closest('details');if(disclosure)disclosure.open=true;
   if(!field.matches('input,select,textarea,button,[tabindex]'))field.tabIndex=-1;
   field.setAttribute('aria-invalid','true');
   const procedureField=field.closest('.arta-procedure-field');
   if(procedureField){
    let error=procedureField.querySelector('.arta-field-error');
    if(!error){error=document.createElement('small');error.className='arta-field-error';error.id=(field.id||'artaProcedureField')+'Error';procedureField.append(error);}
    error.textContent=message;field.setAttribute('aria-describedby',error.id);
   }
   requestAnimationFrame(()=>{field.focus({preventScroll:true});field.scrollIntoView({block:'nearest'});});
  }
  throw Error(message);
 };
 const clearServiceInvalidState=event=>{
  const field=event.target;field.removeAttribute('aria-invalid');
  const procedureField=field.closest('.arta-procedure-field');
  if(procedureField){procedureField.querySelector('.arta-field-error')?.remove();field.removeAttribute('aria-describedby');}
  field.closest('[aria-invalid="true"]')?.removeAttribute('aria-invalid');
 };
 modal.addEventListener('input',clearServiceInvalidState);
 modal.addEventListener('change',clearServiceInvalidState);
 const processingLimitHint=form.querySelector('#artaProcessingLimitHint');
 const updateProcessingLimitHint=()=>{
  const duration=Object.fromEntries(['workingDays','hours','minutes'].map(key=>[key,Number(form.querySelector('#artaProcessing'+key).value||0)]));
  const classification=form.querySelector('#artaClass').value;
  const validation=artaProcessingTimeValidation(classification,duration);
  // Not yet recorded is a neutral state, not an error; over-limit or malformed values are errors.
  const incomplete=!classification||(!artaDurationPositive(duration)&&['workingDays','hours','minutes'].every(key=>Number.isSafeInteger(duration[key])&&duration[key]>=0));
  if(processingLimitHint){processingLimitHint.textContent=incomplete?(classification?validation.message:'Select a classification to see its maximum processing time.'):validation.message;processingLimitHint.classList.toggle('is-error',!validation.valid&&!incomplete);}
 };
 form.querySelector('#artaClass').addEventListener('change',updateProcessingLimitHint);
 form.querySelectorAll('.arta-processing-duration').forEach(input=>input.addEventListener('input',updateProcessingLimitHint));
 updateProcessingLimitHint();
 const paymentRequirementField=form.querySelector('#artaPaymentRequirement'),paymentFields=form.querySelector('#artaPaymentRequiredFields'),paymentNotRequired=form.querySelector('#artaPaymentNotRequired'),paymentUnverified=form.querySelector('#artaPaymentUnverified');
 const refreshPaymentFields=()=>{
  const state=paymentRequirementField.value;
  paymentFields.hidden=state!=='required';paymentNotRequired.hidden=state!=='not_required';paymentUnverified.hidden=state!=='unverified';
 };
 paymentRequirementField.addEventListener('change',refreshPaymentFields);refreshPaymentFields();
 const readProcedureRows=()=>[...form.querySelectorAll('.arta-procedure-row')].map(readProcedureRow);
 form.addEventListener('click',event=>{
  const add=event.target.closest('[data-add-procedure]'),remove=event.target.closest('[data-remove-procedure]');
  if(add){
   verification.checked=false;
   procedureRows=readProcedureRows();
   procedureRows.push({clientAction:'',procedure:'',personnel:'',durationComponents:{workingDays:0,hours:0,minutes:0},expanded:true});
   form.querySelector('#artaProcedureRows').innerHTML=renderProcedureRows();
   form.querySelector('#artaProcedureRows .arta-procedure-row:last-child input[id^="artaProcedureClientAction"]')?.focus();
    reevaluateStandardsConfirmation();
  }
  if(remove){
   verification.checked=false;
   procedureRows=readProcedureRows();
   procedureRows.splice(Number(remove.dataset.removeProcedure),1);
   form.querySelector('#artaProcedureRows').innerHTML=renderProcedureRows();
   form.querySelector('[data-add-procedure]')?.focus();
    reevaluateStandardsConfirmation();
  }
 });
 form.addEventListener('input',event=>{
  const row=event.target.closest('.arta-procedure-row');
  const summary=row?.querySelector('[data-procedure-summary]');
  if(summary&&event.target.matches('input[id^="artaProcedureDescription"]'))summary.textContent=event.target.value.trim()||'Agency action not set';
 });
  const verification=document.getElementById('artaStandardsVerified');
  const manilaToday=()=>{const parts=new Intl.DateTimeFormat('en-CA',{timeZone:'Asia/Manila',year:'numeric',month:'2-digit',day:'2-digit'}).formatToParts(new Date()),get=type=>parts.find(part=>part.type===type)?.value||'';return `${get('year')}-${get('month')}-${get('day')}`;};
  const currentProcedureRows=()=>[...form.querySelectorAll('.arta-procedure-row')].map(readProcedureRow);
  const proceduresChanged=rows=>rows.length!==procedureState.steps.length||rows.some((step,index)=>{const original=procedureState.steps[index];return !original||!['clientAction','procedure','personnel'].every(key=>sameProcedureText(step[key],original[key]))||JSON.stringify(step.durationComponents)!==JSON.stringify(original.durationComponents);});
  const standardsMaterialChanged=()=>{
   const duration={workingDays:Number(form.querySelector('#artaProcessingworkingDays').value||0),hours:Number(form.querySelector('#artaProcessinghours').value||0),minutes:Number(form.querySelector('#artaProcessingminutes').value||0)};
   const page=form.querySelector('#artaCharterPage').value.trim();
   return form.querySelector('#artaClass').value!==(a.classification||'')||form.querySelector('#artaWhoMayAvail').value.trim()!==(a.whoMayAvail||'')||form.querySelector('#artaTransactionType').value!==(a.transactionType||'')||JSON.stringify(duration)!==JSON.stringify(initialProcessingDuration)||form.querySelector('#artaEffectiveDate').value!==(a.effectiveDate||'')||page!==(a.charterPageReference||'')||form.querySelector('#artaPaymentRequirement').value!==(a.paymentRequirement||'unverified')||form.querySelector('#artaFees').value.trim()!==String(a.fees||'').trim()||proceduresChanged(currentProcedureRows())||!charterSnapshotMatchesCurrent;
  };
  const verificationEligibility=()=>{
   const classInput=form.querySelector('#artaClass'),typeInput=form.querySelector('#artaTransactionType'),dateInput=form.querySelector('#artaEffectiveDate'),paymentInput=form.querySelector('#artaPaymentRequirement'),feesInput=form.querySelector('#artaFees');
   const durationInputs=['workingDays','hours','minutes'].map(key=>form.querySelector('#artaProcessing'+key)),duration=Object.fromEntries(['workingDays','hours','minutes'].map((key,index)=>[key,Number(durationInputs[index].value||0)]));
   if(!['Simple','Complex','Highly Technical'].includes(classInput.value))return {eligible:false,field:classInput,reason:'Select a service classification.'};
   if((!recorded||standardsMaterialChanged())&&!['G2C','G2B','G2G'].includes(typeInput.value))return {eligible:false,field:typeInput,reason:'Select the transaction type stated in the Citizen’s Charter.'};
   if(durationInputs.some(input=>!input.checkValidity()||!Number.isSafeInteger(Number(input.value))))return {eligible:false,field:durationInputs.find(input=>!input.checkValidity()||!Number.isSafeInteger(Number(input.value)))||durationInputs[0],reason:'Enter whole-number processing durations; zero is allowed for unused units.'};
   if(!artaDurationPositive(duration))return {eligible:false,field:durationInputs[0],reason:'Enter a positive total processing duration.'};
   const effectiveDate=dateInput.value;if(!artaValidDate(effectiveDate))return {eligible:false,field:dateInput,reason:'Enter a valid service-standards effective date.'};
   if(effectiveDate>manilaToday())return {eligible:false,field:dateInput,reason:'The service-standards effective date cannot be in the future.'};
   const charterDate=artaCitizenCharter?.effectiveDate;
   if(!String(artaCitizenCharter?.documentTitle||'').trim()||!String(artaCitizenCharter?.edition||'').trim()||!charterConfigured)return {eligible:false,field:form.querySelector('#artaConfigureCharter'),reason:'Enter the current Citizen’s Charter title, edition, and effective date in System Settings.'};
   if(!artaValidDate(charterDate))return {eligible:false,field:form.querySelector('#artaConfigureCharter'),reason:'Enter a valid Citizen’s Charter effective date in System Settings.'};
   if(charterDate>manilaToday())return {eligible:false,field:form.querySelector('#artaConfigureCharter'),reason:'The Citizen’s Charter effective date cannot be in the future.'};
   if(charterIsLocalMock)return {eligible:false,field:form.querySelector('#artaConfigureCharter'),reason:'The current Citizen’s Charter is local test data. Use the approved Charter record before confirming.'};
   if(artaCitizenCharter?.verified!==true||!artaCitizenCharter?.verifiedAt)return {eligible:false,field:form.querySelector('#artaConfigureCharter'),reason:'Verify the current Citizen’s Charter in System Settings before confirming.'};
   const page=form.querySelector('#artaCharterPage').value.trim(),charterReference=artaCitizenCharter.documentTitle.trim()+' — '+artaCitizenCharter.edition.trim()+(page?'; '+page:'');
   if(charterReference.trim().length<10)return {eligible:false,field:form.querySelector('#artaCharterPage'),reason:'Add a page or section so the Citizen’s Charter reference identifies the source.'};
   if(!['required','not_required'].includes(paymentInput.value))return {eligible:false,field:paymentInput,reason:'Confirm whether this service requires payment.'};
   if(paymentInput.value==='required'&&!feesInput.value.trim())return {eligible:false,field:feesInput,reason:'Enter the applicable fee or payment details.'};
   if(paymentInput.value==='required'&&!feesInput.checkValidity())return {eligible:false,field:feesInput,reason:'Correct the fee or payment details.'};
   const rows=currentProcedureRows(),mustValidateProcedures=procedureState.structured||proceduresChanged(rows);
   if(mustValidateProcedures){
    const rowElements=[...form.querySelectorAll('.arta-procedure-row')],invalidIndex=rows.findIndex((step,index)=>{const durationValid=Object.values(step.durationComponents).every(value=>Number.isSafeInteger(value)&&value>=0&&value<=Number.MAX_SAFE_INTEGER);return !step.procedure.trim()||!step.personnel.trim()||!artaDurationPositive(step.durationComponents)||!durationValid||[...rowElements[index].querySelectorAll('input')].some(input=>!input.checkValidity());});
    if(invalidIndex>=0){const step=rows[invalidIndex],row=rowElements[invalidIndex],invalidInput=[...row.querySelectorAll('input')].find(input=>!input.checkValidity());let field,reason;if(!step.procedure.trim()){field=row?.querySelector('input[id^="artaProcedureDescription"]');reason='Enter the agency action for each procedure step.';}else if(!step.personnel.trim()){field=row?.querySelector('input[id^="artaProcedurePersonnel"]');reason='Enter the responsible designation for each procedure step.';}else if(invalidInput){field=invalidInput;reason='Correct the invalid value in this procedure step.';}else{const invalidDuration=Object.keys(step.durationComponents).find(key=>!Number.isSafeInteger(step.durationComponents[key])||step.durationComponents[key]<0||step.durationComponents[key]>Number.MAX_SAFE_INTEGER);field=invalidDuration?row?.querySelector('[data-duration-unit="'+invalidDuration+'"]'):row?.querySelector('[data-duration-unit="workingDays"]');reason=invalidDuration?'Enter non-negative whole-number procedure durations.':'Enter a positive total duration for each procedure step.';}return {eligible:false,field,reason};}
   }
   return {eligible:true,field:null};
  };
  const reevaluateStandardsConfirmation=()=>{const result=verificationEligibility(),hint=modal.querySelector('#artaStandardsConfirmationHint');verification.disabled=!result.eligible;if(!result.eligible)verification.checked=false;if(hint){hint.textContent=result.reason||'Complete all required service standards to enable confirmation.';hint.hidden=result.eligible;}return result;};
  const invalidatesStandards=target=>Boolean(target?.matches('#artaClass,#artaTransactionType,#artaWhoMayAvail,#artaProcessingworkingDays,#artaProcessinghours,#artaProcessingminutes,#artaEffectiveDate,#artaCharterPage,#artaPaymentRequirement,#artaFees,.arta-processing-duration')||target?.closest('.arta-procedure-row'));
  const invalidateStandardsConfirmation=event=>{if(invalidatesStandards(event.target))verification.checked=false;reevaluateStandardsConfirmation();};
  form.addEventListener('input',invalidateStandardsConfirmation);
  form.addEventListener('change',invalidateStandardsConfirmation);
 const extensionStatusField=form.querySelector('#artaExtensionStatus'),extensionDetails=form.querySelector('#artaExtensionDetails'),extensionNoticeField=form.querySelector('#artaExtensionNoticeField');
 const updateExtensionDetails=()=>{const status=extensionStatusField.value,recorded=status!=='not_configured',eligible=status==='eligible';extensionDetails.hidden=!recorded;extensionNoticeField.hidden=!eligible;extensionDetails.querySelectorAll('input').forEach(input=>input.required=recorded);form.querySelector('#artaExtensionNotice').required=eligible;};
  extensionStatusField.addEventListener('change',updateExtensionDetails);updateExtensionDetails();
  // Unsaved edits are kept for this browser tab so an interrupted edit can be continued. The confirmation
  // box is never restored: verification stays an explicit action.
  const draftFields=()=>[...form.querySelectorAll('input[id],select[id],textarea[id]')].filter(field=>field.id!=='artaStandardsVerified'&&!field.closest('.arta-procedure-row')&&field.type!=='file');
  if(serviceDraft){
   const stepText=step=>[step.clientAction,step.procedure,step.personnel].map(value=>String(value||'').replace(/[\r\n]/g,'')).join('|')+'|'+['workingDays','hours','minutes'].map(key=>Number(step.durationComponents?.[key]||0)).join(',');
   let restored=serviceDraft.procedures.length!==procedureState.steps.length||serviceDraft.procedures.some((step,index)=>stepText(step)!==stepText(procedureState.steps[index]));
   draftFields().forEach(field=>{if(!Object.prototype.hasOwnProperty.call(serviceDraft.fields,field.id))return;const saved=serviceDraft.fields[field.id];if(field.type==='checkbox'||field.type==='radio'){if(field.checked!==Boolean(saved)){field.checked=Boolean(saved);restored=true;field.dispatchEvent(new Event('change',{bubbles:true}));}}else if(field.value!==String(saved)){field.value=String(saved);restored=true;field.dispatchEvent(new Event('change',{bubbles:true}));}});
   if(!restored){clearServiceDraft();serviceDraft=null;}
  }
  if(serviceDraft){
   verification.checked=false;
   content?.insertAdjacentHTML('afterbegin','<p class="field-hint arta-draft-notice" role="status">Unsaved changes restored. <button type="button" class="btn btn-ghost btn-sm" data-discard-draft>Discard</button></p>');
   content?.querySelector('[data-discard-draft]')?.addEventListener('click',()=>{clearServiceDraft();closeModal();openArtaService(index);});
  }
  const saveServiceDraft=()=>{if(!form.isConnected)return;try{sessionStorage.setItem(draftKey,JSON.stringify({base:draftBase,fields:Object.fromEntries(draftFields().map(field=>[field.id,field.type==='checkbox'||field.type==='radio'?field.checked:field.value])),procedures:readProcedureRows().map(({expanded,...step})=>step)}));}catch(_){}};
  form.addEventListener('input',saveServiceDraft);form.addEventListener('change',saveServiceDraft);form.addEventListener('click',event=>{if(event.target.closest('[data-add-procedure],[data-remove-procedure]'))saveServiceDraft();});
  reevaluateStandardsConfirmation();
}

async function openArtaCalendar(restoredDraft=null) {
 try {
  const result=restoredDraft?.sourceResult||await UniServeUX.request('/calendar/arta');
  const versions=[...(result.versions||[])].sort((a,b)=>a.effectiveDate.localeCompare(b.effectiveDate));let latest=versions.at(-1);
  let selectedVersion=versions.find(version=>Number(version.revision)===Number(restoredDraft?.selectedRevision))||latest;
  const localMockCalendar=()=>result.localMockMode===true||selectedVersion?.verificationSource==='local_mock';
  let weekly=selectedVersion?.weekly||Array.from({length:7},()=>({open:false,start:'',end:''}));
  const holidays=result.nationalHolidays||[],coverage=result.regularHolidayCoverage||{};
  let breakRows=(selectedVersion?.breaks||[]).map(item=>({start:item.start||'',end:item.end||''}));
  let exceptionRows=Object.entries(selectedVersion?.days||{}).filter(([,item])=>!item?.officialHoliday).sort(([a],[b])=>a.localeCompare(b)).map(([date,item])=>({date,type:item.type||'closed',name:item.name||'',basis:item.basis||'',start:item.start||'',end:item.end||''}));
  let effectiveDate=restoredDraft?.effectiveDate||selectedVersion?.effectiveDate||'';
  let calendarVerification=restoredDraft?.verified??Boolean(selectedVersion?.verified);
  if(restoredDraft){weekly=restoredDraft.weekly;breakRows=restoredDraft.breakRows;exceptionRows=restoredDraft.exceptionRows;}
  const configured=Boolean(versions.length);let editMode=!configured||Boolean(restoredDraft),hasUnsavedChanges=Boolean(restoredDraft);
  const weekOrder=[['Sunday',0],['Monday',1],['Tuesday',2],['Wednesday',3],['Thursday',4],['Friday',5],['Saturday',6]];
  const escape=escapeHtml,classificationLabels={regular:'Regular holiday',special_non_working:'Special non-working',additional_special_non_working:'Additional special non-working',special_working:'Special working'};
  const today=new Intl.DateTimeFormat('en-CA',{timeZone:'Asia/Manila',year:'numeric',month:'2-digit',day:'2-digit'}).format(new Date());
  let month=restoredDraft?.month||today.slice(0,7),selectedDate=restoredDraft?.selectedDate||today;
  const daysInMonth=key=>new Date(Number(key.slice(0,4)),Number(key.slice(5,7)),0).getDate();
  const labelMonth=key=>new Date(key+'-01T12:00:00Z').toLocaleDateString('en-PH',{month:'long',year:'numeric',timeZone:'UTC'});
  const labelDate=date=>new Date(date+'T12:00:00Z').toLocaleDateString('en-PH',{weekday:'long',month:'long',day:'numeric',year:'numeric',timeZone:'UTC'});
  const holidayByDate=Object.fromEntries(holidays.map(item=>[item.date,item]));
  const manualForDate=date=>exceptionRows.find(item=>item.date===date)||null;
  const dayType=date=>{
   const manual=manualForDate(date),official=holidayByDate[date];
   if(manual?.type)return manual.type;
   if(official)return official.classification==='special_working'?'special':'holiday';
   return weekly[new Date(date+'T12:00:00Z').getUTCDay()]?.open?'open':'closed';
  };
  const selectedInfo=()=>{
   const official=holidayByDate[selectedDate],manual=manualForDate(selectedDate);
   const day=weekly[new Date(selectedDate+'T12:00:00Z').getUTCDay()];
   const type=manual?.type||'closed',hasHours=['open','special'].includes(type),nameRequired=['holiday','closed'].includes(type);
   const officialHtml=official?`<div class="arta-calendar-selected-record"><span class="arta-calendar-selected-kind is-regular">Predefined ${escape(classificationLabels[official.classification]||'holiday')}</span><span><strong>${escape(official.name)}</strong> · ${escape(classificationLabels[official.classification]||'Regular holiday')}</span><span>Reference: ${escape(official.proclamationReference||'Presidential proclamation')}</span><a href="${escape(official.sourceUrl||'#')}" target="_blank" rel="noopener noreferrer">View proclamation</a></div>`:'';
   const manualSummary=manual?`<span class="arta-calendar-selected-kind is-manual">Manually configured exception</span><span>${escape(manual.name||({open:'Special working day',special:'Adjusted working hours',closed:'Office closure',holiday:'Holiday'})[manual.type]||'Calendar exception')}</span>${manual.basis?`<span class="arta-calendar-selected-basis">Official basis: ${escape(manual.basis)}</span>`:''}`:'';
   const manualEditor=editMode&&manual?`<div class="arta-calendar-selected-editor"><label class="field arta-calendar-field"><span>Type</span><select class="arta-selected-exception-type"><option value="holiday" ${type==='holiday'?'selected':''}>Holiday</option><option value="closed" ${type==='closed'?'selected':''}>Office Closure</option><option value="open" ${type==='open'?'selected':''}>Special Working Day</option><option value="special" ${type==='special'?'selected':''}>Adjusted Working Hours</option></select></label><label class="field arta-calendar-field"><span>Reason</span><input type="text" class="arta-selected-exception-name" maxlength="200" value="${escape(manual.name)}" ${nameRequired?'required':''}></label><label class="field arta-calendar-field"><span>Official basis</span><input type="text" class="arta-selected-exception-basis" maxlength="500" value="${escape(manual.basis)}" placeholder="Issuance or official reference" required></label><div class="arta-calendar-selected-hours" ${hasHours?'':'hidden'}><label class="field arta-calendar-field"><span>Start time</span><input type="time" class="arta-selected-exception-start" value="${escape(manual.start)}" ${hasHours?'required':''}></label><label class="field arta-calendar-field"><span>End time</span><input type="time" class="arta-selected-exception-end" value="${escape(manual.end)}" ${hasHours?'required':''}></label></div><button type="button" class="icon-btn arta-calendar-remove arta-selected-exception-remove" data-remove-selected-exception aria-label="Remove manual calendar exception" title="Remove manual calendar exception">${icon('trash',14)}<span>Remove exception</span></button></div>`:'';
   const action=editMode&&!manual?`<button type="button" class="btn btn-arta-outline btn-sm arta-calendar-add" data-add-selected-exception ${exceptionRows.length>=5000?'disabled':''}>+ Add manual exception</button>`:'';
   return `<strong>${escape(labelDate(selectedDate))}</strong>${officialHtml}${manualSummary}${manualEditor}${action}${official||manual?'':`<span>${day?.open?'Regular working hours apply.':'Closed under the saved weekly schedule.'}</span>`}`;
  };
  const coverageYears=Object.entries(coverage).filter(([,state])=>state.status==='complete_regular_holiday_records').map(([year])=>year).join(', ');
  const breakHtml=()=>breakRows.length?breakRows.map((item,index)=>`<div class="calendar-lunch-fields arta-calendar-repeat-row arta-calendar-break-row" data-break-index="${index}"><div class="field"><label for="artaBreakStart${index}">Starts</label><input type="time" id="artaBreakStart${index}" class="arta-break-start" value="${escape(item.start)}" required></div><div class="field"><label for="artaBreakEnd${index}">Ends</label><input type="time" id="artaBreakEnd${index}" class="arta-break-end" value="${escape(item.end)}" required></div><button type="button" class="icon-btn arta-calendar-remove" data-remove-break="${index}" aria-label="Remove break period ${index+1}" title="Remove break period">${icon('trash',14)}</button></div>`).join(''):'<p class="arta-calendar-empty">No break periods added.</p>';
  const renderMonth=()=>{
   const first=new Date(month+'-01T12:00:00Z'),count=daysInMonth(month),prefix=first.getUTCDay();
   const cells=Array.from({length:prefix},()=>'<span class="calendar-empty" aria-hidden="true"></span>');
   for(let index=1;index<=count;index++){
    const date=month+'-'+String(index).padStart(2,'0'),type=dayType(date),official=holidayByDate[date],manual=manualForDate(date);
    const summary=official?official.name:(manual?.name|| (type==='special'?'Special working day':type==='open'?'Working day':'Closed'));
    const label=official?.name||manual?.name||(manual?.type==='special'?'Adjusted hours':manual?.type==='open'?'Special working day':manual?.type==='holiday'?'Holiday':manual?.type==='closed'?'Closure':type==='open'?'Working day':'Closed');
    const statusLabel=official?`Predefined ${classificationLabels[official.classification]||'holiday'}`:manual?'Manual exception':label;
    cells.push(`<button type="button" class="calendar-day cal-${type} ${official?'arta-day-regular-holiday':''} ${manual?'arta-day-manual-exception':''} ${date===today?'cal-today':''} ${date===selectedDate?'arta-day-selected':''}" data-arta-date="${date}" aria-pressed="${date===selectedDate}" aria-label="${escape(date+', '+summary+', '+statusLabel)}" title="${escape(summary+' · '+statusLabel)}" ${date===today?'aria-current="date"':''}><span class="calendar-day-number">${index}</span><span class="calendar-day-dot" aria-hidden="true"></span></button>`);
   }
   const grid=document.getElementById('artaCalendarGrid');if(grid)grid.innerHTML=weekOrder.map(([name])=>`<span class="calendar-heading">${name.slice(0,3)}</span>`).join('')+cells.join('');
   const heading=document.getElementById('artaCalendarMonth');if(heading)heading.textContent=labelMonth(month);
   const info=document.getElementById('artaCalendarSelected');if(info)info.innerHTML=selectedInfo();
   const coverageNote=document.getElementById('artaCalendarCoverage');if(coverageNote)coverageNote.textContent=coverageYears?`Verified regular-holiday records: ${coverageYears}.`:'No predefined regular-holiday year coverage is available.';
  };
  const weeklyHtml=()=>weekOrder.map(([name,index])=>{
   const day=weekly[index]||{open:false,start:'',end:''},open=!!day.open;
   return `<div class="calendar-hours-row"><label class="calendar-check"><input type="checkbox" class="arta-week-open" data-day-index="${index}" ${open?'checked':''}><span>${name}</span></label><span class="calendar-hours-closed" ${open?'hidden':''}>Closed</span><div class="field calendar-hours-time-field" ${open?'':'hidden'}><input type="time" class="arta-week-start" data-day-index="${index}" aria-label="${name} opening time" value="${escape(day.start||'')}" ${open?'required':'disabled'}></div><div class="field calendar-hours-time-field" ${open?'':'hidden'}><input type="time" class="arta-week-end" data-day-index="${index}" aria-label="${name} closing time" value="${escape(day.end||'')}" ${open?'required':'disabled'}></div></div>`;
  }).join('');
  const formatTime=value=>value?OfficeCalendar.clock(value):'';
  const dateLabel=date=>date?new Date(date+'T12:00:00Z').toLocaleDateString('en-PH',{month:'short',day:'numeric',year:'numeric',timeZone:'UTC'}):'Not set';
  const editDetailsHtml=()=>`<section class="arta-calendar-section" aria-labelledby="artaEffectiveHeading"><h4 id="artaEffectiveHeading">Effective date and verification</h4><div class="arta-calendar-effective-grid"><label class="field arta-calendar-field"><span>Effective date</span><input id="artaCalendarEffective" type="date" value="${escape(effectiveDate)}" required></label><label class="field arta-calendar-field"><span>Verification</span><select id="artaCalendarVerified" required><option value="false" ${calendarVerification?'':'selected'}>Unverified</option><option value="true" ${calendarVerification?'selected':''}>${localMockCalendar()?'Verified for local testing':'Verified official calendar'}</option></select></label></div><p class="arta-calendar-coverage">Regular-holiday coverage: ${escape(coverageYears||'not available')}.</p>${versions.length?'':'<p class="field-hint arta-calendar-unconfigured" role="status">Working calendar is not configured.</p>'}</section><section class="arta-calendar-section" aria-labelledby="artaWeeklyHeading"><h4 id="artaWeeklyHeading">Weekly working hours</h4><div class="calendar-hours-editor"><div class="calendar-hours-columns" aria-hidden="true"><span>Day</span><span>Opening time</span><span>Closing time</span></div>${weeklyHtml()}</div></section><section class="arta-calendar-section" aria-labelledby="artaBreakHeading"><div class="arta-calendar-section-heading"><h4 id="artaBreakHeading">Break periods</h4><button type="button" class="btn btn-arta-outline btn-sm arta-calendar-add" data-add-break ${breakRows.length>=10?'disabled':''}><span aria-hidden="true">+</span><span>Add break</span></button></div><div class="arta-calendar-repeat-list calendar-lunch-section" id="artaCalendarBreaks">${breakHtml()}</div></section>`;
  const summaryDetailsHtml=()=>{
   const weeklyRows=weekOrder.map(([name,index])=>{const day=weekly[index]||{open:false};return `<div class="arta-calendar-summary-row"><span>${name}</span><span>${day.open?`${escape(formatTime(day.start))} – ${escape(formatTime(day.end))}`:'Closed'}</span></div>`;}).join('');
   const breaks=breakRows.length?breakRows.map(item=>`<li>${escape(formatTime(item.start))} – ${escape(formatTime(item.end))}</li>`).join(''):'<li>None</li>';
   const exceptions=exceptionRows.length?exceptionRows.map(item=>`<li><span>${escape(dateLabel(item.date))}</span><span>${escape(item.name||({open:'Special working day',special:'Adjusted working hours',closed:'Office closure',holiday:'Holiday'})[item.type]||'Calendar exception')}${item.start&&item.end?` · ${escape(formatTime(item.start))}–${escape(formatTime(item.end))}`:''}</span></li>`).join(''):'<li>None</li>';
   const localMock=localMockCalendar();
   const officiallyVerified=!localMock&&selectedVersion?.verified===true&&selectedVersion?.verificationSource==='official';
   const verificationText=localMock?(selectedVersion?.verified===true?'Verified for local testing':'Unverified local testing data'):(officiallyVerified?'Verified official calendar':'Unverified');
   const verification=officiallyVerified||localMock&&selectedVersion?.verified===true?'<span class="arta-calendar-verification-icon is-verified">'+icon('check-circle',15)+'</span>':'<span class="arta-calendar-verification-icon is-unverified">'+icon('circle-alert',15)+'</span>';
   const versionControl=versions.length>1?`<select class="arta-calendar-version-select" id="artaCalendarVersionSelect" aria-label="Select calendar version">${versions.map(version=>`<option value="${escape(version.revision)}" ${Number(version.revision)===Number(selectedVersion?.revision)?'selected':''}>Effective ${escape(dateLabel(version.effectiveDate))} · Revision ${escape(version.revision)}</option>`).join('')}</select>`:'';
   return `<section class="arta-calendar-section arta-calendar-summary-section"><div class="arta-calendar-summary-heading"><h4>Calendar Details</h4><div class="arta-calendar-summary-actions">${versionControl}<button type="button" class="btn btn-arta-outline btn-sm arta-calendar-edit" data-arta-edit-calendar title="Edit working calendar">${icon('edit',14)}<span>Edit</span></button></div></div><dl class="arta-calendar-summary-meta"><div><dt>Effective date</dt><dd>${escape(dateLabel(selectedVersion?.effectiveDate))}</dd></div><div><dt>Verification</dt><dd class="arta-calendar-verification">${verification}<span>${escape(verificationText)}</span></dd></div></dl></section><section class="arta-calendar-section arta-calendar-summary-section"><h4>Weekly working hours</h4><div class="arta-calendar-summary-week">${weeklyRows}</div></section><section class="arta-calendar-section arta-calendar-summary-section"><h4>Break schedule</h4><ul class="arta-calendar-summary-list">${breaks}</ul></section><section class="arta-calendar-section arta-calendar-summary-section"><h4>Calendar exceptions</h4><ul class="arta-calendar-summary-list">${exceptions}</ul></section><section class="arta-calendar-section arta-calendar-summary-section"><h4>Timezone</h4><p class="arta-calendar-summary-value">${escape(selectedVersion?.timezone||'Asia/Manila')}</p></section>`;
  };
  let calendarFooter=null;
  const updateMode=({focusClose=true}={})=>{
   const details=document.getElementById('artaCalendarDetails'),modal=document.querySelector('#activeModal .arta-calendar-modal');
   if(details)details.innerHTML=editMode?editDetailsHtml():summaryDetailsHtml();
   if(!calendarFooter)calendarFooter=modal?.querySelector('.modal-foot');
   if(calendarFooter&&modal){if(editMode){if(!calendarFooter.isConnected)modal.append(calendarFooter);}else calendarFooter.remove();}
   const form=document.querySelector('#activeModal .arta-calendar-form');if(form)form.classList.toggle('is-readonly',!editMode);
   if(!editMode&&focusClose)modal?.querySelector('#modalCloseX')?.focus();
  };
  openModal('Working Calendar',`<form class="arta-calendar-form" novalidate><div class="arta-working-calendar-layout"><div class="arta-calendar-column arta-calendar-source-column"><section class="arta-calendar-section arta-calendar-month-section calendar-page" aria-labelledby="artaCalendarMonth"><div class="calendar-month-heading"><h4 id="artaCalendarMonth"></h4><div class="toolbar calendar-month-controls"><button type="button" class="btn btn-arta-outline btn-sm" data-arta-month="-1" title="Previous month" aria-label="Previous month"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m14 6-6 6 6 6"/></svg></button><button type="button" class="btn btn-arta-outline btn-sm" data-arta-month="today">Today</button><button type="button" class="btn btn-arta-outline btn-sm" data-arta-month="1" title="Next month" aria-label="Next month"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m10 6 6 6-6 6"/></svg></button></div></div><div class="calendar-legend arta-calendar-legend"><span class="pill pill-ok">Working day</span><span class="pill pill-danger">Closed</span><span class="pill pill-info">Holiday</span><span class="pill pill-warn">Special hours</span></div><div class="calendar-grid arta-calendar-grid" id="artaCalendarGrid"></div><div class="arta-calendar-selected" id="artaCalendarSelected" aria-live="polite"></div><p class="arta-calendar-coverage" id="artaCalendarCoverage" role="status"></p></section></div><div class="arta-calendar-column arta-calendar-config-column"><div id="artaCalendarDetails" class="arta-calendar-details"></div></div></div></form>`,[
   {label:'Cancel',cls:'btn-arta-outline',action:async()=>{if(hasUnsavedChanges){await confirmCalendarDiscard();return;}if(configured){syncRepeaters();weekly=selectedVersion.weekly;effectiveDate=selectedVersion.effectiveDate;calendarVerification=Boolean(selectedVersion.verified);breakRows=(selectedVersion.breaks||[]).map(item=>({start:item.start||'',end:item.end||''}));exceptionRows=Object.entries(selectedVersion.days||{}).filter(([,item])=>!item?.officialHoliday).sort(([a],[b])=>a.localeCompare(b)).map(([date,item])=>({date,type:item.type||'closed',name:item.name||'',basis:item.basis||'',start:item.start||'',end:item.end||''}));editMode=false;hasUnsavedChanges=false;updateMode();renderMonth();}else closeModal();}},
   {label:'Save Changes',cls:'btn-primary',action:async()=>{
    const modal=document.querySelector('#activeModal .arta-calendar-modal'),form=modal?.querySelector('.arta-calendar-form');
    if(!form||!form.reportValidity())return;
    syncRepeaters();
    const formEffectiveDate=form.querySelector('#artaCalendarEffective').value;
    const occupied=versions.find(version=>version.effectiveDate===formEffectiveDate&&Number(version.revision)!==Number(selectedVersion?.revision));
    if(occupied)throw Error(`A calendar version already applies on ${dateLabel(formEffectiveDate)}. Edit that version or choose an unoccupied effective date.`);
    if(selectedVersion&&formEffectiveDate!==selectedVersion.effectiveDate&&formEffectiveDate<=latest.effectiveDate)throw Error('A new calendar version must take effect after the latest saved version. To correct this configuration, keep its current effective date.');
    const formWeekly=Array.from({length:7},(_,index)=>{
     const open=form.querySelector(`.arta-week-open[data-day-index="${index}"]`).checked;
     const start=form.querySelector(`.arta-week-start[data-day-index="${index}"]`).value,end=form.querySelector(`.arta-week-end[data-day-index="${index}"]`).value;
     if(open&&(!start||!end||start>=end))throw Error('Each working day needs an end time after its start time.');
     return {open,start:open?start:null,end:open?end:null};
    });
    const verified=form.querySelector('#artaCalendarVerified').value==='true';
    if(verified&&!formWeekly.some(day=>day.open))throw Error('A verified calendar must include at least one working day.');
    const breaks=breakRows.map(item=>({...item}));
    if(breaks.length>10)throw Error('A calendar can include up to 10 break periods.');
    for(const item of breaks)if(!item.start||!item.end||item.start>=item.end)throw Error('Each break period needs an end time after its start time.');
    const orderedBreaks=[...breaks].sort((a,b)=>a.start.localeCompare(b.start));
    for(let index=1;index<orderedBreaks.length;index++)if(orderedBreaks[index].start<orderedBreaks[index-1].end)throw Error('Break periods cannot overlap.');
    const days={},workingRanges=formWeekly.filter(day=>day.open).map(day=>({start:day.start,end:day.end}));
    for(const item of exceptionRows){
     if(!item.date)throw Error('Choose a date for each manual calendar exception.');
     if(days[item.date])throw Error('Each calendar exception needs a unique date.');
     if(item.basis.trim().length<5)throw Error('Provide the official issuance or authority for each manual exception.');
     const hasHours=['open','special'].includes(item.type);
     if(['holiday','closed'].includes(item.type)&&!item.name.trim())throw Error('Add a reason for each holiday or office closure.');
     if(hasHours&&(!item.start||!item.end||item.start>=item.end))throw Error('Each working exception needs an end time after its start time.');
     days[item.date]={type:item.type,name:item.name.trim()||null,basis:item.basis.trim(),start:hasHours?item.start:null,end:hasHours?item.end:null};
     if(hasHours)workingRanges.push({start:item.start,end:item.end});
    }
    for(const item of breaks){const fits=workingRanges.some(range=>range.start<=item.start&&range.end>=item.end);if(!fits)throw Error('Break periods must fit within recorded working hours.');}
    const editedRevision=selectedVersion?.revision??null;
     const saved=await UniServeUX.request('/calendar/arta','PUT',{revision:result.revision,editRevision:editedRevision,effectiveDate:formEffectiveDate,verified,weekly:formWeekly,breaks,days});
    if(saved?.version){if(saved.revised&&editedRevision!==null){const index=versions.findIndex(version=>Number(version.revision)===Number(editedRevision));if(index>=0)versions[index]=saved.version;else versions.push(saved.version);}else versions.push(saved.version);versions.sort((a,b)=>a.effectiveDate.localeCompare(b.effectiveDate));selectedVersion=saved.version;latest=versions.at(-1);result.revision=saved.revision;weekly=selectedVersion.weekly;effectiveDate=selectedVersion.effectiveDate;calendarVerification=Boolean(selectedVersion.verified);breakRows=(selectedVersion.breaks||[]).map(item=>({start:item.start||'',end:item.end||''}));exceptionRows=Object.entries(selectedVersion.days||{}).filter(([,item])=>!item?.officialHoliday).sort(([a],[b])=>a.localeCompare(b)).map(([date,item])=>({date,type:item.type||'closed',name:item.name||'',basis:item.basis||'',start:item.start||'',end:item.end||''}));}
    editMode=false;hasUnsavedChanges=false;updateMode();renderMonth();toast('Working calendar saved.','ok');
   }}
  ]);
  const modal=document.querySelector('#activeModal .modal');modal?.classList.add('arta-calendar-modal');
  const form=modal?.querySelector('.arta-calendar-form');if(!form)return;
  updateMode();
  form.addEventListener('submit',event=>event.preventDefault());
  const syncRepeaters=()=>{
   form.querySelectorAll('.arta-calendar-break-row').forEach(row=>{const index=Number(row.dataset.breakIndex);if(breakRows[index])breakRows[index]={start:row.querySelector('.arta-break-start').value,end:row.querySelector('.arta-break-end').value};});
   const selected=exceptionRows.find(item=>item.date===selectedDate);
   if(selected&&form.querySelector('.arta-selected-exception-type'))Object.assign(selected,{type:form.querySelector('.arta-selected-exception-type').value,name:form.querySelector('.arta-selected-exception-name').value,basis:form.querySelector('.arta-selected-exception-basis').value,start:form.querySelector('.arta-selected-exception-start')?.value||'',end:form.querySelector('.arta-selected-exception-end')?.value||''});
  };
  const captureCalendarDraft=()=>{
   syncRepeaters();
   const currentForm=document.querySelector('#activeModal .arta-calendar-form');
   return {effectiveDate:currentForm?.querySelector('#artaCalendarEffective')?.value||effectiveDate,verified:currentForm?.querySelector('#artaCalendarVerified')?.value==='true',selectedRevision:selectedVersion?.revision,sourceResult:JSON.parse(JSON.stringify(result)),weekly:Array.from({length:7},(_,index)=>{const open=!!currentForm?.querySelector(`.arta-week-open[data-day-index="${index}"]`)?.checked;return {open,start:open?(currentForm.querySelector(`.arta-week-start[data-day-index="${index}"]`)?.value||''):null,end:open?(currentForm.querySelector(`.arta-week-end[data-day-index="${index}"]`)?.value||''):null};}),breakRows:breakRows.map(item=>({...item})),exceptionRows:exceptionRows.map(item=>({...item})),selectedDate,month};
  };
  const confirmCalendarDiscard=async()=>{
   const draft=captureCalendarDraft();
   const discard=await UniServeUX.confirm('Discard unsaved changes?','Your unsaved calendar changes will be lost.','Discard changes');
   if(!discard)await openArtaCalendar(draft);
   return discard;
  };
  const invalidateCalendarVerification=event=>{if(editMode){hasUnsavedChanges=true;const verification=form.querySelector('#artaCalendarVerified');if(event.target.id!=='artaCalendarVerified'&&verification?.value==='true')verification.value='false';}};
  form.addEventListener('input',event=>{syncRepeaters();invalidateCalendarVerification(event);});
  form.addEventListener('change',event=>{
   syncRepeaters();invalidateCalendarVerification(event);
   if(event.target.matches('#artaCalendarVersionSelect')){
    const next=versions.find(version=>Number(version.revision)===Number(event.target.value));if(!next)return;
    selectedVersion=next;weekly=next.weekly||[];effectiveDate=next.effectiveDate;calendarVerification=Boolean(next.verified);
    breakRows=(next.breaks||[]).map(item=>({start:item.start||'',end:item.end||''}));
    exceptionRows=Object.entries(next.days||{}).filter(([,item])=>!item?.officialHoliday).sort(([a],[b])=>a.localeCompare(b)).map(([date,item])=>({date,type:item.type||'closed',name:item.name||'',basis:item.basis||'',start:item.start||'',end:item.end||''}));
    hasUnsavedChanges=false;updateMode({focusClose:false});renderMonth();return;
   }
   if(event.target.matches('.arta-week-open')){const index=event.target.dataset.dayIndex,disabled=!event.target.checked,row=event.target.closest('.calendar-hours-row');row.querySelector('.calendar-hours-closed').hidden=!disabled;row.querySelectorAll(`.arta-week-start[data-day-index="${index}"],.arta-week-end[data-day-index="${index}"]`).forEach(input=>{input.disabled=disabled;input.required=!disabled;input.closest('.calendar-hours-time-field').hidden=disabled;});}
   if(event.target.matches('.arta-selected-exception-type')){syncRepeaters();renderMonth();form.querySelector('.arta-selected-exception-type')?.focus();}
  });
  form.addEventListener('click',event=>{
   const target=event.target.closest('button');if(!target)return;
   if(target.matches('[data-arta-edit-calendar]')){event.preventDefault();editMode=true;hasUnsavedChanges=false;updateMode();document.getElementById('artaCalendarEffective')?.focus();return;}
   if(target.hasAttribute('data-arta-month')){syncRepeaters();const delta=target.dataset.artaMonth;if(delta==='today'){month=today.slice(0,7);selectedDate=today;}else{const date=new Date(month+'-01T12:00:00Z');date.setUTCMonth(date.getUTCMonth()+Number(delta));month=date.toISOString().slice(0,7);selectedDate=month+'-01';}renderMonth();return;}
   const dateButton=target.closest('[data-arta-date]');if(dateButton){syncRepeaters();selectedDate=dateButton.dataset.artaDate;month=selectedDate.slice(0,7);renderMonth();return;}
   const addBreak=target.closest('[data-add-break]'),removeBreak=target.closest('[data-remove-break]'),addException=target.closest('[data-add-selected-exception]'),removeException=target.closest('[data-remove-selected-exception]');
   if(editMode&&(addBreak||removeBreak||addException||removeException))hasUnsavedChanges=true;
   if(addBreak&&!addBreak.disabled){syncRepeaters();if(breakRows.length>=10)return;breakRows.push({start:'',end:''});form.querySelector('#artaCalendarBreaks').innerHTML=breakHtml();form.querySelector('.arta-calendar-break-row:last-child .arta-break-start')?.focus();form.querySelector('[data-add-break]').disabled=breakRows.length>=10;}
   if(removeBreak){syncRepeaters();breakRows.splice(Number(removeBreak.dataset.removeBreak),1);form.querySelector('#artaCalendarBreaks').innerHTML=breakHtml();form.querySelector('[data-add-break]').disabled=breakRows.length>=10;form.querySelector('[data-add-break]').focus();}
   if(addException&&!addException.disabled){syncRepeaters();if(exceptionRows.length>=5000||manualForDate(selectedDate))return;exceptionRows.push({date:selectedDate,type:'closed',name:'',basis:'',start:'',end:''});renderMonth();form.querySelector('.arta-selected-exception-type')?.focus();}
   if(removeException){syncRepeaters();const index=exceptionRows.findIndex(item=>item.date===selectedDate);if(index>=0)exceptionRows.splice(index,1);renderMonth();form.querySelector('[data-add-selected-exception]')?.focus();}
  });
  const overlay=document.getElementById('activeModal');
  overlay?.addEventListener('click',event=>{
   if(!editMode||!hasUnsavedChanges||overlay.dataset.busy==='true')return;
   const closing=event.target===overlay||event.target.closest('#modalCloseX');if(!closing)return;
   event.preventDefault();event.stopImmediatePropagation();
   void confirmCalendarDiscard();
  },true);
  if(window.__artaCalendarEscapeGuard)window.removeEventListener('keydown',window.__artaCalendarEscapeGuard,true);
  window.__artaCalendarEscapeGuard=function protectCalendarEscape(event){
   if(event.key!=='Escape'||document.getElementById('activeModal')!==overlay||!editMode||!hasUnsavedChanges)return;
   event.preventDefault();event.stopImmediatePropagation();
   void confirmCalendarDiscard();
  };
  window.addEventListener('keydown',window.__artaCalendarEscapeGuard,true);
  renderMonth();
 }catch(error){toast(escapeHtml(error.message),'err');}
}
