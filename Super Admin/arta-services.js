let artaServices = [];
let artaSearch = '';
let artaFilter = 'all';
let artaCitizenCharter = null;
let artaReadiness = null;
let artaAuthorityUsers = null;
let artaProcedureDesignations = [];
let artaProcedureDesignationsLoaded = false;
let artaProcedureDesignationsPromise = null;
let artaReadinessPopoverEventsBound = false;
const ARTA_CLIENT_ACTION_OPTIONS = ['Accomplish application form','Submit requirements','Present identification','Provide additional requirements','Confirm submitted information','Wait for processing','Receive notification','Receive document','No action required'];
const ARTA_AGENCY_ACTION_OPTIONS = ['Receive request','Verify requirements','Review submitted information','Request additional requirements','Evaluate request','Process request','Prepare document','Review and approve','Notify client','Release document'];
const ARTA_DOCUMENT_OUTPUTS = [['not_confirmed','Not Confirmed'],['none','None'],['physical','Physical Copy'],['digital','Digital Copy'],['both','Physical and Digital Copies']];
const ARTA_TRANSACTION_TYPES = [['G2C','G2C — Government to Citizen'],['G2B','G2B — Government to Business'],['G2G','G2G — Government to Government']];
const ARTA_PROCEDURE_PRESET_TIMES = [
 {duration:1,unit:'Minutes'}, {duration:5,unit:'Minutes'}, {duration:10,unit:'Minutes'}, {duration:15,unit:'Minutes'},
 {duration:20,unit:'Minutes'}, {duration:30,unit:'Minutes'}, {duration:45,unit:'Minutes'},
 {duration:1,unit:'Hours'}, {duration:2,unit:'Hours'}, {duration:3,unit:'Hours'}, {duration:4,unit:'Hours'}
];
const ARTA_SERVICE_ICON_NAMES = new Set(['cap','idcard','checkin','folder','alert','calendar','users','chart','home','chat','lock','log']);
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
 const a=arta||{},hasDetails=['classification','processingTime','processingUnit','effectiveDate','charterReference','charterPageReference','standardsVerified','standardsVerifiedAt'].some(key=>a[key]!==undefined&&a[key]!==null&&a[key]!==''&&a[key]!==false);
 if(!hasDetails)return {label:'Not Configured',key:'not-configured'};
 const classification=['Simple','Complex','Highly Technical'].includes(a.classification),duration=Number.isSafeInteger(Number(a.processingTime))&&Number(a.processingTime)>0,unit=['Minutes','Hours','Working Days'].includes(a.processingUnit),effectiveDate=artaValidDate(a.effectiveDate);
 if(!classification||!duration||!unit||!effectiveDate)return {label:'Incomplete',key:'incomplete'};
  if(readiness?.mock===true&&readiness?.localTestReady===true)return {label:'Local test data',key:'local-test'};
 if(!artaStandardsVerified(a)||readiness?.standardsRecorded===false||readiness?.missing?.some(reason=>/Re-verify these standards against the current Charter/i.test(reason)))return {label:'Unverified',key:'unverified'};
 return {label:'Verified',key:'verified'};
}

const ARTA_PROCEDURE_STEPS_PREFIX='UniServeProcedureSteps:v1\n';
function readArtaProcedureSteps(arta) {
 const raw=typeof arta?.procedures==='string'?arta.procedures:'';
 if(raw.startsWith(ARTA_PROCEDURE_STEPS_PREFIX)){
  try{
   const steps=JSON.parse(raw.slice(ARTA_PROCEDURE_STEPS_PREFIX.length));
   if(Array.isArray(steps))return {structured:true,steps:steps.map(step=>({clientAction:String(step?.clientAction||''),procedure:String(step?.procedure||''),personnel:String(step?.personnel||''),duration:step?.duration==null?'':String(step.duration),unit:String(step?.unit||'')}))};
  }catch(_){/* Keep malformed or older records editable as plain text. */}
 }
 if(Array.isArray(arta?.procedures))return {structured:true,steps:arta.procedures.map(step=>({clientAction:String(step?.clientAction||''),procedure:String(step?.procedure||''),personnel:String(step?.personnel||''),duration:step?.duration==null?'':String(step.duration),unit:String(step?.unit||'')}))};
 const hasLegacyEntry=Boolean(raw||arta?.personnel);
 return {structured:false,steps:hasLegacyEntry?[{clientAction:'',procedure:raw,personnel:String(arta?.personnel||''),duration:'',unit:String(arta?.processingUnit||'')}]:[]};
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
  step.duration&&step.unit?'Duration: '+step.duration+' '+step.unit:''
 ].filter(Boolean).join(' · ')).join('\n');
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
  if(!artaProcedureDesignationsLoaded)artaProcedureDesignationsPromise=loadArtaProcedureDesignations(artaAuthorityUsers||[]);
 } catch(error){if(state_view==='services')content.innerHTML=`<div class="card"><div class="card-pad">${escapeHtml(error.message)}</div></div>`;}
}

function artaSystemDeadlineReady(){
 const ready=artaReadiness?.system?.ready===true||artaReadiness?.system?.localTestReady===true;
 if(!artaReadiness?.system||typeof artaReadiness.system.ready!=='boolean')return null;
 return ready;
}
function artaReadinessButtonState(){
 const ready=artaSystemDeadlineReady();
 return ready===true?'is-ready':ready===false?'is-missing':'is-unavailable';
}
function artaReadinessButtonIcon(){
 const ready=artaSystemDeadlineReady();
 return ready===true?'check-circle':'circle-alert';
}
function artaReadinessStatusText(){
 const ready=artaSystemDeadlineReady();
 return ready===true?(artaReadiness?.system?.mock?'Ready for local testing':'Deadline configuration ready'):ready===false?'Deadline calculation unavailable':'Readiness information unavailable';
}
function artaReadinessItem(label,result,localLabel='Local mock data'){
 const localTest=result?.mock===true&&result?.localTestReady===true;
 const state=localTest?'ready':result&&typeof result.ready==='boolean'?(result.ready?'ready':'missing'):'unavailable';
 const text=localTest?localLabel:state==='ready'?'Ready':state==='missing'?'Needs attention':'Unavailable';
 const symbol=state==='ready'?'check-circle':'circle-alert';
 return `<div class="arta-readiness-row"><span>${escapeHtml(label)}</span><span class="arta-readiness-result is-${state}">${icon(symbol,14)}<span>${text}</span></span></div>`;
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
 const checks=artaReadiness?.system?.checks,systemReady=artaSystemDeadlineReady();
 const hasHourMinuteStandards=artaServices.some(service=>['Minutes','Hours'].includes(service.arta?.processingUnit));
 const limitCheck=checks?{ready:checks.statutoryLimit?.ready===true&&(!hasHourMinuteStandards||checks.timeUnitLimit?.ready===true),localTestReady:artaReadiness?.system?.mock===true&&checks.statutoryLimit?.ready===true&&(!hasHourMinuteStandards||checks.timeUnitLimit?.localTestReady===true),mock:artaReadiness?.system?.mock===true}:null;
 const overallClass=systemReady===true?'is-ready':systemReady===false?'is-missing':'is-unavailable';
 return `<div class="arta-readiness-popover-head"><strong id="artaReadinessTitle">Configuration Readiness</strong><span class="arta-readiness-overall ${overallClass}">${escapeHtml(artaReadinessStatusText())}</span></div><div class="arta-readiness-popover-section" aria-label="Deadline configuration">${artaReadinessItem('Citizen’s Charter',checks?.citizensCharter)}${artaReadinessItem('Working Calendar',checks?.workingCalendar)}${artaReadinessItem('Counting Policy',checks?.countingPolicy,'Local testing only')}${artaReadinessItem('Processing Limits',limitCheck,'Local testing convention')}</div><div class="arta-readiness-popover-section arta-authority-section"><strong>Approval authorities</strong>${artaAuthorityItem('Immediate Supervisor','artaImmediateSupervisor','disapproval')}${artaAuthorityItem('Agency Head','artaAgencyHead','suspension')}</div>`;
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

async function loadArtaProcedureDesignations(adminUsers=[]) {
 artaProcedureDesignationsLoaded=true;
 const values=new Set();
 artaServices.forEach(service=>{
  const arta=service.arta||{};
  const parsed=readArtaProcedureSteps(arta);
  parsed.steps.forEach(step=>{if(step.personnel.trim())values.add(step.personnel.trim());});
  if(!parsed.structured&&String(arta.personnel||'').trim())values.add(String(arta.personnel).trim());
 });
 (adminUsers||[]).filter(user=>user.active&&String(user.artaAuthorityDesignation||'').trim()).forEach(user=>values.add(String(user.artaAuthorityDesignation).trim()));
 artaProcedureDesignations=[...values].sort((a,b)=>a.localeCompare(b));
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
  return `${s.label||''} ${s.desc||''}`.toLowerCase().includes(artaSearch.trim().toLowerCase())
   &&(artaFilter==='all'||(artaFilter==='configured'?recorded:!recorded));
 });
 list.innerHTML=items.length?`<div class="table-wrap arta-service-table-wrap"><table class="arta-service-table"><thead><tr><th>Service</th><th>Classification</th><th>Processing Time</th><th>Status</th><th class="arta-action-heading">Action</th></tr></thead><tbody>${items.map(({s,i})=>{
  const a=s.arta||{},recorded=artaStandardsVerified(a),readiness=artaReadiness?.services?.[s.key],status=artaServiceStatus(a,readiness),classification=['Simple','Complex','Highly Technical'].includes(a.classification)?a.classification:'—',processingTime=Number.isSafeInteger(Number(a.processingTime))&&Number(a.processingTime)>0&&['Minutes','Hours','Working Days'].includes(a.processingUnit)?`${a.processingTime} ${a.processingUnit}`:'—';
  const details=`<dl>${artaDetail('Description',s.desc||'Not specified')}${artaDetail('Classification',recorded?a.classification:'Not Yet Recorded')}${artaDetail('Type of transaction',(ARTA_TRANSACTION_TYPES.find(([value])=>value===a.transactionType)||[])[1]||(recorded?'Not Yet Recorded — required when these standards are next verified':'Not Yet Recorded'))}${artaDetail('Document output',(ARTA_DOCUMENT_OUTPUTS.find(([value])=>value===a.documentOutput)||ARTA_DOCUMENT_OUTPUTS[0])[1])}${artaDetail('Processing time',recorded?`${a.processingTime} ${a.processingUnit}`:'Not Yet Recorded')}${artaDetail('Approved Citizen’s Charter reference',recorded?a.charterReference:'Not Yet Recorded')}${artaDetail('Walk-in requirements',artaRequirements(s,'walkin'))}${artaDetail('Appointment requirements',artaRequirements(s,'appointment'))}${a?artaDetail('Service procedures',artaProcedureSummary(a))+((a.paymentRequirement||'unverified')==='required'?artaDetail('Fees and payment details',a.fees):'')+artaDetail('Payment requirement',({required:'Required',not_required:'Not required',unverified:'Not verified'})[a.paymentRequirement]||'Not verified')+(a.requiredDocuments?artaDetail('Previous document notes',a.requiredDocuments):''):''}</dl>`;
  return `<tr class="arta-row"><td class="arta-name"><div class="arta-service-cell"><span class="arta-service-icon" aria-hidden="true">${icon(artaServiceIconName(s),18)}</span><div class="arta-service-summary"><button type="button" class="arta-service-name" id="arta-service-name-${i}" aria-expanded="false" aria-controls="arta-details-${i}" onclick="toggleArtaDetails(${i})"><strong>${escapeHtml(s.label)}</strong></button><p>${escapeHtml(s.desc||'')}</p></div></div><span class="arta-mobile-label">Service</span></td><td data-label="Classification"><span class="arta-mobile-label">Classification</span><span class="arta-table-value">${escapeHtml(classification)}</span></td><td data-label="Processing Time"><span class="arta-mobile-label">Processing Time</span><span class="arta-table-value">${escapeHtml(processingTime)}</span></td><td data-label="Status"><span class="arta-mobile-label">Status</span><span class="arta-status-badge is-${status.key}">${escapeHtml(status.label)}</span></td><td class="arta-edit-cell"><span class="arta-mobile-label">Action</span><button type="button" class="icon-btn" title="Edit ${escapeHtml(s.label)}" aria-label="Edit ${escapeHtml(s.label)}" onclick="openArtaService(${i})">${icon('edit',16)}</button></td></tr><tr class="arta-details-row" id="arta-details-${i}" hidden><td colspan="5"><div class="arta-details">${details}</div></td></tr>`;
 }).join('')}</tbody></table></div>`:'<div class="arta-empty">No services found.</div>';
}

async function openArtaService(index) {
 if(artaProcedureDesignationsPromise)await artaProcedureDesignationsPromise;
 const service=artaServices[index],a=service.arta||{},recorded=artaStandardsVerified(a);
 const procedureState=readArtaProcedureSteps(a);
 let procedureRows=procedureState.steps.map(step=>({...step,expanded:false}));
 const classLimits={Simple:3,Complex:7,'Highly Technical':20};
 const processingTimeLimit=classLimits[a.classification]||0;
 const savedTime=Number(a.processingTime)||'';
 const savedUnit=String(a.processingUnit||'');
 const presetIsSaved=recorded&&savedUnit==='Working Days'&&Number.isInteger(Number(savedTime))&&Number(savedTime)>=1&&Number(savedTime)<=processingTimeLimit;
 let initialPreset=presetIsSaved?String(savedTime):(savedTime?'custom':'');
 let initialCustomDuration=presetIsSaved?'':String(savedTime||'');
 let initialCustomUnit=presetIsSaved?'':savedUnit;
 const select=(id,values,current)=>'<select id="'+id+'"><option value="">Select</option>'+values.map(value=>'<option value="'+escapeHtml(value)+'"'+(value===current?' selected':'')+'>'+escapeHtml(value==='Working Days'?'Working days':value)+'</option>').join('')+'</select>';
 const processingOptions=(classification,current)=>'<option value="">Select processing time</option>'+Array.from({length:classLimits[classification]||0},(_,index)=>index+1).map(value=>'<option value="'+value+'"'+(String(value)===String(current)?' selected':'')+'>'+value+' working day'+(value===1?'':'s')+'</option>').join('')+'<option value="custom"'+(current==='custom'?' selected':'')+'>Custom duration</option>';
 const processingLimitHint=classification=>classLimits[classification]?'Maximum: '+classLimits[classification]+' working days.':'Select a classification to see the maximum.';
 const procedureTimeOptions=()=>{
  const storedDuration=Number(a.processingTime),storedUnit=String(a.processingUnit||''),hasStandard=Number.isSafeInteger(storedDuration)&&storedDuration>0&&['Minutes','Hours','Working Days'].includes(storedUnit);
  const dayLimit=classLimits[a.classification]||1;
  let options=[...ARTA_PROCEDURE_PRESET_TIMES,...Array.from({length:dayLimit},(_,index)=>({duration:index+1,unit:'Working Days'}))];
  if(hasStandard)options=options.filter(option=>option.unit!==storedUnit||option.duration<=storedDuration);
  return options;
 };
 const procedureTimeOptionValue=option=>'preset|'+option.unit+'|'+option.duration;
 const timeChoices=procedureTimeOptions();
 const actionField=(index,kind,label,value,options)=>{
  const id='artaProcedure'+kind+index,customId=id+'Custom',customValue=options.includes(value)?'':value,selected=options.includes(value)?value:(value?'__custom_action__':'');
  return '<div class="field arta-procedure-field"><label for="'+id+'">'+label+'</label><select id="'+id+'" class="arta-procedure-'+kind.toLowerCase()+'"><option value="">Select '+label.toLowerCase()+'</option>'+options.map(option=>'<option value="'+escapeHtml(option)+'"'+(selected===option?' selected':'')+'>'+escapeHtml(option)+'</option>').join('')+'<option value="__custom_action__"'+(selected==='__custom_action__'?' selected':'')+'>Custom action</option></select><input id="'+customId+'" class="arta-procedure-custom" type="text" maxlength="1000" aria-label="Custom '+label.toLowerCase()+'" placeholder="Enter '+label.toLowerCase()+'" value="'+escapeHtml(customValue)+'"'+(selected==='__custom_action__'?'':' hidden')+'></div>';
 };
 const procedureRow=(step,rowIndex)=>{
  const designationSelected=artaProcedureDesignations.includes(step.personnel)?step.personnel:(step.personnel?'__other_designation__':''),
   timeMatch=timeChoices.find(option=>option.duration===Number(step.duration)&&option.unit===step.unit),timeSelected=timeMatch?procedureTimeOptionValue(timeMatch):(step.duration||step.unit?'__custom_duration__':''),
   customTimeUnitOptions=['Minutes','Hours','Working Days'].map(unit=>'<option value="'+unit+'"'+(unit===step.unit?' selected':'')+'>'+unit+'</option>').join('');
  return '<article class="arta-procedure-row" data-procedure-index="'+rowIndex+'"><details class="arta-procedure-disclosure"'+(step.expanded===false?'':' open')+'><summary><strong>Step '+(rowIndex+1)+'</strong><span class="arta-procedure-summary" data-procedure-summary>'+escapeHtml(step.procedure||'Agency action not set')+'</span><span class="arta-procedure-chevron" aria-hidden="true">'+icon('chevron-right',14)+'</span></summary><div class="arta-procedure-fields">'+
   actionField(rowIndex,'ClientAction','Client action',step.clientAction,ARTA_CLIENT_ACTION_OPTIONS)+
   actionField(rowIndex,'Description','Agency action',step.procedure,ARTA_AGENCY_ACTION_OPTIONS)+
   '<div class="field arta-procedure-field"><label for="artaProcedurePersonnel'+rowIndex+'">Responsible personnel or designation</label><select id="artaProcedurePersonnel'+rowIndex+'" class="arta-procedure-personnel"><option value="">Select designation</option>'+artaProcedureDesignations.map(value=>'<option value="'+escapeHtml(value)+'"'+(designationSelected===value?' selected':'')+'>'+escapeHtml(value)+'</option>').join('')+'<option value="__other_designation__"'+(designationSelected==='__other_designation__'?' selected':'')+'>Other designation</option></select><input id="artaProcedurePersonnelCustom'+rowIndex+'" class="arta-procedure-custom" type="text" maxlength="300" aria-label="Other official designation" placeholder="Enter official designation" value="'+escapeHtml(designationSelected==='__other_designation__'?step.personnel:'')+'"'+(designationSelected==='__other_designation__'?'':' hidden')+'></div>'+ 
   '<div class="field arta-procedure-field"><label for="artaProcedureTime'+rowIndex+'">Processing time</label><select id="artaProcedureTime'+rowIndex+'" class="arta-procedure-time"><option value="">Select processing time</option>'+timeChoices.map(option=>'<option value="'+escapeHtml(procedureTimeOptionValue(option))+'"'+(timeSelected===procedureTimeOptionValue(option)?' selected':'')+'>'+option.duration+' '+(option.unit==='Working Days'?'working day'+(option.duration===1?'':'s'):option.unit.toLowerCase())+'</option>').join('')+'<option value="__custom_duration__"'+(timeSelected==='__custom_duration__'?' selected':'')+'>Custom duration</option></select><div class="arta-procedure-custom-time"'+(timeSelected==='__custom_duration__'?'':' hidden')+'><input type="number" class="arta-procedure-duration" min="1" step="1" aria-label="Custom processing duration" placeholder="Duration" value="'+escapeHtml(step.duration)+'"><select class="arta-procedure-unit" aria-label="Custom processing time unit"><option value="">Select unit</option>'+customTimeUnitOptions+(step.unit&&!['Minutes','Hours','Working Days'].includes(step.unit)?'<option selected value="'+escapeHtml(step.unit)+'">'+escapeHtml(step.unit)+'</option>':'')+'</select></div></div>'+ 
   '</div></details><button type="button" class="icon-btn arta-procedure-remove" data-remove-procedure="'+rowIndex+'" aria-label="Remove step '+(rowIndex+1)+'" title="Remove step">'+icon('trash',14)+'</button></article>';
 };
 const renderProcedureRows=()=>procedureRows.length?procedureRows.map(procedureRow).join(''):'<p class="arta-procedure-empty">No steps recorded</p>';
 const readProcedureRow=row=>{
  const clientSelect=row.querySelector('select[id^="artaProcedureClientAction"]'),agencySelect=row.querySelector('select[id^="artaProcedureDescription"]'),personnelSelect=row.querySelector('.arta-procedure-personnel'),timeSelect=row.querySelector('.arta-procedure-time');
  const customValue=(control,selectValue,sentinel)=>selectValue===sentinel?(control?.value||''):selectValue;
  let duration='',unit='';
  if(timeSelect?.value.startsWith('preset|')){const [,presetUnit,presetDuration]=timeSelect.value.split('|');duration=presetDuration;unit=presetUnit;}
  else if(timeSelect?.value==='__custom_duration__'){duration=row.querySelector('.arta-procedure-duration')?.value||'';unit=row.querySelector('.arta-procedure-unit')?.value||'';}
  return {
   clientAction:customValue(row.querySelector('input[id^="artaProcedureClientAction"]'),clientSelect?.value,'__custom_action__'),
   procedure:customValue(row.querySelector('input[id^="artaProcedureDescription"]'),agencySelect?.value,'__custom_action__'),
   personnel:customValue(row.querySelector('input[id^="artaProcedurePersonnelCustom"]'),personnelSelect?.value,'__other_designation__'),
   duration,unit,expanded:row.querySelector('.arta-procedure-disclosure')?.open!==false
  };
 };
 const charterConfigured=Boolean(artaCitizenCharter?.documentTitle&&artaCitizenCharter?.edition&&artaCitizenCharter?.effectiveDate);
 const charterIsLocalMock=artaCitizenCharter?.localMockData===true||(charterConfigured&&artaReadiness?.system?.mock===true);
 const charterProvenance=charterIsLocalMock?'Local mock data':artaCitizenCharter?.verified===true&&artaCitizenCharter?.verifiedAt?'Officially verified':'Not verified';
 const charterSnapshotMatchesCurrent=Boolean(a.charterDocumentSnapshot&&artaCitizenCharter&&a.charterDocumentSnapshot.documentTitle===artaCitizenCharter.documentTitle&&a.charterDocumentSnapshot.edition===artaCitizenCharter.edition&&a.charterDocumentSnapshot.effectiveDate===artaCitizenCharter.effectiveDate&&(a.charterDocumentSnapshot.officialUrl||null)===(artaCitizenCharter.officialUrl||null)&&(a.charterDocumentSnapshot.verifiedAt||null)===(artaCitizenCharter.verifiedAt||null));
 const savedProceduresComplete=!procedureState.structured||procedureState.steps.every(step=>step.procedure.trim()&&step.personnel.trim()&&Number.isSafeInteger(Number(step.duration))&&Number(step.duration)>0&&['Minutes','Hours','Working Days'].includes(step.unit));
 const savedPaymentComplete=['required','not_required'].includes(a.paymentRequirement)&&(a.paymentRequirement!=='required'||Boolean(String(a.fees||'').trim()));
 const savedExtensionComplete=a.extensionEligibility?.eligible!==true||(a.extensionEligibility?.verified===true&&String(a.extensionEligibility?.charterReference||'').trim().length>=10&&String(a.extensionEligibility?.approvalReference||'').trim().length>=8&&artaValidDate(a.extensionEligibility?.effectiveDate)&&['signed','alternative'].includes(a.extensionEligibility?.noticeMethod));
 const savedVerificationComplete=['Simple','Complex','Highly Technical'].includes(a.classification)&&Number.isSafeInteger(Number(a.processingTime))&&Number(a.processingTime)>0&&['Minutes','Hours','Working Days'].includes(a.processingUnit)&&artaValidDate(a.effectiveDate)&&savedProceduresComplete&&savedPaymentComplete&&savedExtensionComplete;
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
   '<div class="field"><label for="artaTimePreset">Processing time</label><select id="artaTimePreset" aria-describedby="artaProcessingLimit"'+(a.classification?'':' disabled')+'>'+processingOptions(a.classification,initialPreset)+'</select><p class="field-hint arta-processing-limit" id="artaProcessingLimit">'+processingLimitHint(a.classification)+'</p></div>'+
   '<div id="artaCustomTimeDetails" class="arta-field-pair arta-custom-time"'+(initialPreset==='custom'?'':' hidden')+'><div class="field"><label for="artaTime">Duration</label><input type="number" min="1" step="1" id="artaTime" placeholder="Duration" value="'+escapeHtml(initialCustomDuration)+'"'+(initialPreset==='custom'?' required':'')+'></div><div class="field"><label for="artaUnit">Unit</label>'+select('artaUnit',['Minutes','Hours','Working Days'],initialCustomUnit)+'</div></div>'+
   '<div class="field"><label for="artaEffectiveDate">Effective date</label><input type="date" id="artaEffectiveDate" value="'+escapeHtml(a.effectiveDate||'')+'"></div></div></section>',
  '<section class="arta-service-panel" id="artaPanelCharter" role="tabpanel" aria-labelledby="artaTabCharter" data-service-panel="charter" hidden><div class="arta-section-header"><h4>Citizen&#39;s Charter</h4><button type="button" class="btn btn-arta-outline btn-sm arta-configure-charter" id="artaConfigureCharter" onclick="closeModal();navigate(\'settings\')">Configure</button></div><div class="arta-charter-summary"><div><span>Charter title</span><strong>'+escapeHtml(artaCitizenCharter?.documentTitle||'Not configured')+'</strong></div><div><span>Edition</span><strong>'+escapeHtml(artaCitizenCharter?.edition||'Not provided')+'</strong></div><div><span>Effective date</span><strong>'+(charterConfigured?escapeHtml(artaCitizenCharter.effectiveDate):'Not provided')+'</strong></div><span class="arta-charter-provenance">'+escapeHtml(charterProvenance)+'</span>'+(charterConfigured&&artaCitizenCharter.officialUrl?'<a href="'+escapeHtml(artaCitizenCharter.officialUrl)+'" target="_blank" rel="noopener noreferrer">View document</a>':'')+'</div>'+(showSavedServiceReference?'<p class="arta-charter-history">Saved service reference: '+escapeHtml(savedCharterLabel)+'.</p>':'')+'<div class="field"><label for="artaCharterPage">Page or section <span class="muted">(optional)</span></label><input type="text" id="artaCharterPage" maxlength="300" value="'+escapeHtml(a.charterPageReference||'')+'" placeholder="Page, section or item"></div></section>',
  '<section class="arta-service-panel" id="artaPanelProcedures" role="tabpanel" aria-labelledby="artaTabProcedures" data-service-panel="procedures" hidden><div class="arta-section-header"><h4>Procedures</h4><button type="button" class="btn btn-arta-outline btn-sm calendar-duty-add arta-procedure-add" data-add-procedure>'+icon('plus',13)+'<span>Add step</span></button></div><div id="artaProcedureRows" class="arta-procedure-list">'+renderProcedureRows()+'</div></section>',
  '<section class="arta-service-panel" id="artaPanelRequirements" role="tabpanel" aria-labelledby="artaTabRequirements" data-service-panel="requirements" hidden><h4>Requirements</h4><div class="arta-requirements-columns"><section><h5>Walk-in</h5><p>'+artaText(artaRequirements(service,'walkin'))+'</p></section><section><h5>Appointment</h5><p>'+artaText(artaRequirements(service,'appointment'))+'</p></section></div></section>',
  '<section class="arta-service-panel" id="artaPanelFeesPolicies" role="tabpanel" aria-labelledby="artaTabFeesPolicies" data-service-panel="fees" hidden><h4>Fees &amp; policies</h4><div class="field"><label for="artaDocumentOutput">Document Output</label><select id="artaDocumentOutput">'+ARTA_DOCUMENT_OUTPUTS.map(([value,label])=>'<option value="'+value+'"'+((ARTA_DOCUMENT_OUTPUTS.some(([known])=>known===a.documentOutput)?a.documentOutput:'not_confirmed')===value?' selected':'')+'>'+escapeHtml(label)+'</option>').join('')+'</select></div><div class="field"><label for="artaPaymentRequirement">Payment requirement</label><select id="artaPaymentRequirement"><option value="unverified"'+((a.paymentRequirement||'unverified')==='unverified'?' selected':'')+'>Not yet verified</option><option value="not_required"'+(a.paymentRequirement==='not_required'?' selected':'')+'>No payment required</option><option value="required"'+(a.paymentRequirement==='required'?' selected':'')+'>Payment required</option></select><p id="artaPaymentNotRequired" class="arta-payment-state"'+(a.paymentRequirement==='not_required'?'':' hidden')+'>No service fee is required.</p><p id="artaPaymentUnverified" class="arta-payment-state"'+((a.paymentRequirement||'unverified')==='unverified'?'':' hidden')+'>Payment requirement has not been verified.</p></div><div id="artaPaymentRequiredFields" class="field arta-payment-required-fields"'+(a.paymentRequirement==='required'?'':' hidden')+'><label for="artaFees">Service fee and payment details</label><textarea id="artaFees" maxlength="2000" rows="2" placeholder="Describe applicable fees, charges, or payment conditions">'+escapeHtml(a.fees||'')+'</textarea></div><div class="arta-extension-control"><label class="calendar-check arta-extension-check"><input type="checkbox" id="artaExtensionEligible" '+(a.extensionEligibility?.eligible===true?'checked':'')+'> <span>Allow extension under the approved Citizen&#39;s Charter.</span></label><small>Recorded approval, notice, and supporting evidence are required.</small><div id="artaExtensionDetails" class="arta-extension-details" '+(a.extensionEligibility?.eligible===true?'':'hidden')+'><div class="arta-field-pair"><div class="field"><label for="artaExtensionCharter">Charter reference</label><input id="artaExtensionCharter" type="text" minlength="10" maxlength="1000" value="'+escapeHtml(a.extensionEligibility?.charterReference||'')+'"></div><div class="field"><label for="artaExtensionApproval">Approval reference</label><input id="artaExtensionApproval" type="text" minlength="8" maxlength="500" value="'+escapeHtml(a.extensionEligibility?.approvalReference||'')+'"></div><div class="field"><label for="artaExtensionDate">Effective date</label><input id="artaExtensionDate" type="date" value="'+escapeHtml(a.extensionEligibility?.effectiveDate||'')+'"></div><div class="field"><label for="artaExtensionNotice">Notice route</label>'+select('artaExtensionNotice',['signed','alternative'],a.extensionEligibility?.noticeMethod||'')+'</div></div></div></div></section>',
  '</div>',
  '<div class="field arta-verification arta-standards-confirmation" hidden><label class="calendar-check arta-confirmation-check"><input id="artaStandardsVerified" type="checkbox" '+(initialConfirmation?'checked':'')+'> <span>I confirm these standards match the approved Citizen&#39;s Charter.</span></label></div>',
  '</form>'
 ].join(''); openModal('<span class="arta-service-modal-heading"><span>Edit Service Standards</span><small>'+escapeHtml(service.label)+'</small></span>',body,[
  {label:'Cancel',cls:'btn-arta-outline',action:closeModal},
  {label:'Save Changes',cls:'btn-primary',action:async()=>{
   const form=document.querySelector('#activeModal .arta-service-form');
   if(!form)return;
   const value=id=>document.getElementById(id).value.trim();
   const standardsVerified=document.getElementById('artaStandardsVerified').checked;
   if(standardsVerified&&!form.checkValidity()){const invalid=form.querySelector(':invalid');if(invalid)focusServiceField(invalid,invalid.validationMessage||'Complete the required field before confirming these standards.');}
   const classification=value('artaClass'),transactionType=value('artaTransactionType'),timePreset=value('artaTimePreset'),customDuration=timePreset==='custom',processingTime=customDuration?value('artaTime'):timePreset,processingUnit=customDuration?value('artaUnit'):(timePreset?'Working Days':''),charterPageReference=value('artaCharterPage'),effectiveDate=value('artaEffectiveDate');
   if(standardsVerified&&!classification)focusServiceField('#artaClass','Select a classification before confirming.');
   // Services verified before Type of transaction was required may save operational settings; the server
   // still requires the type whenever a service-standard field changes.
   if(standardsVerified&&!transactionType&&!artaStandardsVerified(a))focusServiceField('#artaTransactionType','Select the type of transaction from the Citizen\'s Charter before confirming.');
   if(standardsVerified&&(!processingTime||!processingUnit))focusServiceField('#artaTimePreset','Select a processing time before confirming.');
   if(standardsVerified&&!charterConfigured)focusServiceField('#artaConfigureCharter','Configure the Citizen\'s Charter in System Settings before confirming service standards.');
   if(standardsVerified&&!artaValidDate(effectiveDate))focusServiceField('#artaEffectiveDate','Enter the effective date of the approved service standards before confirming.');
   const paymentRequirement=value('artaPaymentRequirement'),feeDetails=value('artaFees');
   if(standardsVerified&&!['required','not_required'].includes(paymentRequirement))focusServiceField('#artaPaymentRequirement','Confirm whether payment is required before verifying these standards.');
   if(standardsVerified&&paymentRequirement==='required'&&!feeDetails)focusServiceField('#artaFees','Enter the applicable fee or payment details before verifying these standards.');
   const currentRows=[...form.querySelectorAll('.arta-procedure-row')].map(readProcedureRow);
   let allDurationsComplete=true;
   currentRows.forEach((step,rowIndex)=>{
    const original=procedureState.steps[rowIndex];
    const unchanged=original&&['clientAction','procedure','personnel','duration','unit'].every(key=>String(step[key]||'')===String(original[key]||''));
    const hasAny=Boolean(step.clientAction.trim()||step.procedure.trim()||step.personnel.trim()||step.duration||step.unit);
    const complete=Boolean(step.procedure.trim()&&step.personnel.trim()&&step.duration&&step.unit);
    const row=form.querySelectorAll('.arta-procedure-row')[rowIndex];
    const requireStructuredStep=procedureState.structured||!unchanged;
    if(standardsVerified&&requireStructuredStep&&!hasAny)focusServiceField(row?.querySelector('select[id^="artaProcedureDescription"]'),'Complete or remove each procedure step before verifying the service standards.');
    if(standardsVerified&&requireStructuredStep&&hasAny&&!complete){
     const agency=row?.querySelector('select[id^="artaProcedureDescription"]'),personnelField=row?.querySelector('.arta-procedure-personnel'),time=row?.querySelector('.arta-procedure-time');
     const target=!step.procedure.trim()?(agency?.value==='__custom_action__'?row?.querySelector('input[id^="artaProcedureDescription"]'):agency):!step.personnel.trim()?(personnelField?.value==='__other_designation__'?row?.querySelector('input[id^="artaProcedurePersonnelCustom"]'):personnelField):!step.duration?(time?.value==='__custom_duration__'?row?.querySelector('.arta-procedure-duration'):time):!step.unit?(time?.value==='__custom_duration__'?row?.querySelector('.arta-procedure-unit'):time):time;
     focusServiceField(target,'Each procedure step needs a procedure, responsible designation, duration, and time unit.');
    }
    if(complete){
     const duration=Number(step.duration);
     if(!Number.isSafeInteger(duration)||duration<1)focusServiceField(row?.querySelector('.arta-procedure-time'),'Procedure durations must be whole numbers greater than zero.');
    }else if(!complete)allDurationsComplete=false;
   });
    if(standardsVerified&&procedureState.structured&&allDurationsComplete){
    const invalidUnit=currentRows.findIndex(step=>!['Minutes','Hours','Working Days'].includes(step.unit));if(invalidUnit>=0)focusServiceField(form.querySelectorAll('.arta-procedure-row')[invalidUnit]?.querySelector('.arta-procedure-time'),'Select minutes, hours or working days for each procedure step.');
    const total=currentRows.reduce((sum,step)=>sum+Number(step.duration),0);
    if(!Number.isSafeInteger(total)||total<1)focusServiceField(form.querySelector('.arta-procedure-time'),'The combined procedure duration exceeds the safe numeric range.');
   }
   const unchangedLegacy=!procedureState.structured&&currentRows.length===1&&procedureState.steps.length===1&&['clientAction','procedure','personnel','duration','unit'].every(key=>String(currentRows[0][key]||'')===String(procedureState.steps[0][key]||''));
   const procedures=unchangedLegacy?String(a.procedures||''):currentRows.length?ARTA_PROCEDURE_STEPS_PREFIX+JSON.stringify(currentRows.map(step=>({clientAction:step.clientAction.trim(),procedure:step.procedure.trim(),personnel:step.personnel.trim(),duration:step.duration?Number(step.duration):null,unit:step.unit||null}))):'';
   const personnel=unchangedLegacy?String(a.personnel||''):currentRows.map((step,rowIndex)=>step.personnel.trim()?(rowIndex+1)+'. '+step.personnel.trim():'').filter(Boolean).join('\n');
   if(procedures.length>5000)focusServiceField('#artaProcedureRows','Reduce procedure details so they fit the service record.');
   if(personnel.length>2000)focusServiceField('.arta-procedure-personnel','Shorten the responsible personnel entries to fit the service record.');
   const extensionEligible=document.getElementById('artaExtensionEligible').checked;
   const extensionEligibility=extensionEligible?{eligible:true,charterReference:value('artaExtensionCharter'),approvalReference:value('artaExtensionApproval'),effectiveDate:value('artaExtensionDate'),noticeMethod:value('artaExtensionNotice')}:{eligible:false};
   if(extensionEligible){
    if(extensionEligibility.charterReference.length<10)focusServiceField('#artaExtensionCharter','Enter the Citizen\'s Charter reference for extension eligibility.');
    if(extensionEligibility.approvalReference.length<8)focusServiceField('#artaExtensionApproval','Enter the approval or delegation reference.');
    if(!artaValidDate(extensionEligibility.effectiveDate))focusServiceField('#artaExtensionDate','Enter a valid effective date.');
    if(!extensionEligibility.noticeMethod)focusServiceField('#artaExtensionNotice','Select the notice route.');
   }
   const documentOutput=value('artaDocumentOutput')||'not_confirmed';
   const data={procedures,fees:feeDetails,personnel,extensionEligibility,paymentRequirement,documentOutput,classification:classification||null,transactionType:transactionType||null,processingTime:processingTime?Number(processingTime):null,processingUnit:processingUnit||null,charterPageReference:charterPageReference||null,effectiveDate:effectiveDate||null,standardsVerified};
   let result;
   try{result=await UniServeUX.request('/services/'+encodeURIComponent(service.key)+'/arta','PUT',data);}
   catch(error){
    const message=String(error?.message||'');
    if(/procedure|step|personnel|duration/i.test(message))focusServiceField(form.querySelector('.arta-procedure-row select[id^="artaProcedureDescription"]')||form.querySelector('.arta-procedure-row .arta-procedure-time')||form.querySelector('[data-add-procedure]'),message);
    if(/extension|approval|notice route/i.test(message))focusServiceField(/date/i.test(message)?'#artaExtensionDate':/approval|delegation/i.test(message)?'#artaExtensionApproval':/notice/i.test(message)?'#artaExtensionNotice':'#artaExtensionCharter',message);
    if(/payment|fee/i.test(message))focusServiceField(/fee/i.test(message)?'#artaFees':'#artaPaymentRequirement',message);
    if(/effective date/i.test(message))focusServiceField('#artaEffectiveDate',message);
    if(/type of transaction/i.test(message))focusServiceField('#artaTransactionType',message);
    if(/classification/i.test(message))focusServiceField('#artaClass',message);
    if(/processing|statutory limit/i.test(message))focusServiceField('#artaTimePreset',message);
    if(/citizen|charter/i.test(message))focusServiceField(/page|section|reference/i.test(message)?'#artaCharterPage':'#artaConfigureCharter',message);
    if(/standard/i.test(message))focusServiceField('#artaStandardsVerified',message);
    throw error;
   }
   closeModal();await renderArtaServices();toast(result.limitComparison==='requires_policy_confirmation'?'Saved. Statutory limit comparison for this unit still needs policy verification.':'Service standards saved.','ok');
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
   requestAnimationFrame(()=>{field.focus({preventScroll:true});field.scrollIntoView({block:'nearest'});});
  }
  throw Error(message);
 };
 const clearServiceInvalidState=event=>{event.target.removeAttribute('aria-invalid');event.target.closest('[aria-invalid="true"]')?.removeAttribute('aria-invalid');};
 modal.addEventListener('input',clearServiceInvalidState);
 modal.addEventListener('change',clearServiceInvalidState);
 const paymentRequirementField=form.querySelector('#artaPaymentRequirement'),paymentFields=form.querySelector('#artaPaymentRequiredFields'),paymentNotRequired=form.querySelector('#artaPaymentNotRequired'),paymentUnverified=form.querySelector('#artaPaymentUnverified');
 const refreshPaymentFields=()=>{
  const state=paymentRequirementField.value;
  paymentFields.hidden=state!=='required';paymentNotRequired.hidden=state!=='not_required';paymentUnverified.hidden=state!=='unverified';
 };
 paymentRequirementField.addEventListener('change',refreshPaymentFields);refreshPaymentFields();
 const readProcedureRows=()=>[...form.querySelectorAll('.arta-procedure-row')].map(readProcedureRow);
 const refreshProcedureRow=row=>{
  if(!row)return;
  const clientSelect=row.querySelector('select[id^="artaProcedureClientAction"]'),agencySelect=row.querySelector('select[id^="artaProcedureDescription"]'),personnelSelect=row.querySelector('.arta-procedure-personnel'),timeSelect=row.querySelector('.arta-procedure-time');
  const toggle=(selectElement,input)=>{if(input)input.hidden=selectElement?.value!=='__custom_action__';};
  toggle(clientSelect,row.querySelector('input[id^="artaProcedureClientAction"]'));
  toggle(agencySelect,row.querySelector('input[id^="artaProcedureDescription"]'));
  toggle(personnelSelect,row.querySelector('input[id^="artaProcedurePersonnelCustom"]'));
  const customTime=row.querySelector('.arta-procedure-custom-time');if(customTime)customTime.hidden=timeSelect?.value!=='__custom_duration__';
  const agencyValue=agencySelect?.value==='__custom_action__'?row.querySelector('input[id^="artaProcedureDescription"]')?.value:agencySelect?.value;
  const summary=row.querySelector('[data-procedure-summary]');if(summary)summary.textContent=agencySelect?.value==='__custom_action__'?(agencyValue||'Agency action not set'):(agencyValue||'Agency action not set');
 };
 form.addEventListener('click',event=>{
  const add=event.target.closest('[data-add-procedure]'),remove=event.target.closest('[data-remove-procedure]');
  if(add){
   verification.checked=false;
   procedureRows=readProcedureRows();
   procedureRows.push({clientAction:'',procedure:'',personnel:'',duration:'',unit:'',expanded:true});
   form.querySelector('#artaProcedureRows').innerHTML=renderProcedureRows();
   form.querySelector('#artaProcedureRows .arta-procedure-row:last-child select[id^="artaProcedureClientAction"]')?.focus();
  }
  if(remove){
   verification.checked=false;
   procedureRows=readProcedureRows();
   procedureRows.splice(Number(remove.dataset.removeProcedure),1);
   form.querySelector('#artaProcedureRows').innerHTML=renderProcedureRows();
   form.querySelector('[data-add-procedure]')?.focus();
  }
 });
 form.addEventListener('input',event=>refreshProcedureRow(event.target.closest('.arta-procedure-row')));
 form.addEventListener('change',event=>{
  const row=event.target.closest('.arta-procedure-row');refreshProcedureRow(row);
  if(event.target.matches('select[id^="artaProcedureClientAction"],select[id^="artaProcedureDescription"],.arta-procedure-personnel')){
   const custom=event.target.value==='__custom_action__'||event.target.value==='__other_designation__';
   if(custom)row.querySelector(event.target.matches('.arta-procedure-personnel')?'input[id^="artaProcedurePersonnelCustom"]':`input[id^="${event.target.id}"]`)?.focus();
  }
 });
 const classField=form.querySelector('#artaClass'),timePreset=form.querySelector('#artaTimePreset'),customDetails=form.querySelector('#artaCustomTimeDetails'),durationField=form.querySelector('#artaTime'),unitField=form.querySelector('#artaUnit'),verification=document.getElementById('artaStandardsVerified');
 const invalidatesStandards=target=>Boolean(target?.matches('#artaClass,#artaTimePreset,#artaTime,#artaUnit,#artaEffectiveDate,#artaCharterPage,#artaPaymentRequirement,#artaFees,#artaExtensionEligible,#artaExtensionCharter,#artaExtensionApproval,#artaExtensionDate,#artaExtensionNotice')||target?.closest('.arta-procedure-row'));
 const invalidateStandardsConfirmation=event=>{if(invalidatesStandards(event.target))verification.checked=false;};
 form.addEventListener('input',invalidateStandardsConfirmation);
 form.addEventListener('change',invalidateStandardsConfirmation);
 const setCustomTimeVisibility=()=>{const custom=timePreset.value==='custom';customDetails.hidden=!custom;durationField.required=custom;unitField.required=custom;};
 timePreset.addEventListener('change',()=>{setCustomTimeVisibility();verification.checked=false;});
 classField.addEventListener('change',()=>{
  const current=timePreset.value,custom=current==='custom',duration=custom?durationField.value:current,unit=custom?unitField.value:'Working Days',limit=classLimits[classField.value]||0;
  const validWholeDuration=Number.isSafeInteger(Number(duration))&&Number(duration)>=1;
  const durationValid=!duration||(custom?(validWholeDuration&&(unit!=='Working Days'||Number(duration)<=limit)):(unit==='Working Days'&&validWholeDuration&&Number(duration)<=limit));
  const canUsePreset=!custom&&durationValid&&Boolean(duration);
  const keepCustom=custom&&durationValid;
  timePreset.disabled=!classField.value;
  timePreset.innerHTML=processingOptions(classField.value,canUsePreset?String(duration):(keepCustom?'custom':''));
  if(keepCustom){durationField.value=duration;unitField.value=unit;}
  else if(!durationValid){durationField.value='';unitField.value='';}
  const limitHint=document.getElementById('artaProcessingLimit');if(limitHint)limitHint.textContent=processingLimitHint(classField.value);
  setCustomTimeVisibility();verification.checked=false;
 });
 [durationField,unitField].forEach(input=>{input.addEventListener('input',()=>{verification.checked=false;});input.addEventListener('change',()=>{verification.checked=false;});});
 const extensionToggle=form.querySelector('#artaExtensionEligible'),extensionDetails=form.querySelector('#artaExtensionDetails');
 const updateExtensionDetails=()=>{extensionDetails.hidden=!extensionToggle.checked;extensionDetails.querySelectorAll('input,select').forEach(input=>input.required=extensionToggle.checked);};
 extensionToggle.addEventListener('change',updateExtensionDetails);updateExtensionDetails();
 ['artaClass','artaTimePreset','artaTime','artaUnit','artaCharterPage','artaEffectiveDate'].forEach(id=>{
  const input=document.getElementById(id);
  input.addEventListener('input',()=>{verification.checked=false;});
  input.addEventListener('change',()=>{verification.checked=false;});
 });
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
