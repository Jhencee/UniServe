const test=require('node:test'),assert=require('node:assert/strict'),fs=require('node:fs'),vm=require('node:vm'),path=require('node:path');
const {prepareContext,appHelpers}=require('./support/ux.cjs');
const root=path.resolve(__dirname,'../../..');
const userSource=fs.readFileSync(path.join(root,'User/user.js'),'utf8');
const RULES=['PH_CONTACT_RE','STUDENT_NO_RE','isValidContact','normEmail','isValidEmail','GMAIL_FORMAT_MESSAGE','isValidGmail','isValidVisitorEmail','visitorEmailIssue','visitorEmailPolicyMessage','isValidPersonName','isValidStudentNo','markField','visitorFieldIssue','VISITOR_FIELD_LABELS','visitorFieldSuffixes'];

function element(id,props={}){
 const classes=new Set(props.className?props.className.split(' '):[]),attrs={};
 return {id,value:'',checked:false,type:'text',dataset:{},textContent:'',disabled:false,...props,
  classList:{add:c=>classes.add(c),remove:c=>classes.delete(c),contains:c=>classes.has(c),toggle:(c,on)=>{(on??!classes.has(c))?classes.add(c):classes.delete(c);}},
  setAttribute:(k,v)=>attrs[k]=String(v),getAttribute:k=>attrs[k],attrs,
  querySelector:()=>props.error||null,querySelectorAll:()=>props.inputs||[],matches:()=>false};
}
function visitorForm(prefix,isStudent){
 const els=new Map(),P=prefix.charAt(0).toUpperCase()+prefix.slice(1);
 for(const suffix of ['First','Last',isStudent?'IdNum':'IdType','Contact','Email']){
  const input=element(prefix+suffix),error=element('err'+suffix);
  els.set(prefix+suffix,input);els.set('fw'+P+suffix,element('fw'+P+suffix,{error,inputs:[input]}));
 }
 els.set(prefix+'TermsAccepted',element(prefix+'TermsAccepted',{type:'checkbox'}));
 els.set(prefix+'TermsStatus',element(prefix+'TermsStatus'));
 els.set(prefix+'SubmitHint',element(prefix+'SubmitHint'));
 const button=element(prefix+'SubmitBtn',{dataset:{visitorSubmit:prefix}});els.set(prefix+'SubmitBtn',button);
 return {els,button};
}
function setup({prefix='q',isStudent=true,acks=[]}={}){
 const {els,button}=visitorForm(prefix,isStudent),listeners={};
 const ackWrap=element('qRequirementAcks',{error:element('ackErr'),inputs:[]});if(acks.length)els.set('qRequirementAcks',ackWrap);
 const content={contains:()=>true,querySelector:sel=>sel==='[data-visitor-submit]'?button:null};
 const document={getElementById:id=>id==='visitorContent'?content:els.get(id)||null,querySelector:()=>null,
  querySelectorAll:sel=>sel.includes('data-requirement-ack')?acks:[],addEventListener:(name,fn)=>listeners[name]=fn,visibilityState:'visible'};
 const c=prepareContext({document,window:{addEventListener(){}},visitVisitorType:isStudent?'Student':'Guest',visitSelectedService:{key:'svc',appointmentRequirements:[]},scheduleAttachments:[],
  appointmentHasOnlyPaymentProofRequirements:()=>false,missingAppointmentRequirements:()=>[],focusFirstError(){},setInterval(){},sessionStorage:{getItem:()=>null}});
 c.window=c;c.addEventListener=()=>{};
 vm.createContext(c);vm.runInContext(appHelpers('User/user.js',RULES),c);
 vm.runInContext(fs.readFileSync(path.join(root,'User/visitor-form-validation.js'),'utf8'),c);
 return {c,els,button,listeners};
}
function fill(els,prefix,values){for(const [suffix,value] of Object.entries(values))els.get(prefix+suffix).value=value;}

test('Gmail addresses are checked for format, with a specific message for each problem',()=>{
 const {c}=setup();
 for(const ok of ['juan@gmail.com','juan.dela.cruz@gmail.com','JUAN.Cruz@Gmail.com','juan+oss@gmail.com'])assert.equal(c.isValidGmail(ok),true,ok);
 for(const bad of ['.juan@gmail.com','juan.@gmail.com','juan..cruz@gmail.com','juan_cruz@gmail.com','ju an@gmail.com','juan@gmail.co'])assert.equal(c.isValidGmail(bad),false,bad);
 assert.equal(c.visitorEmailIssue('','Guest'),'Enter your email address.');
 assert.match(c.visitorEmailIssue('juan@','Guest'),/complete email address/);
 assert.equal(c.visitorEmailIssue('juan..cruz@gmail.com','Guest'),vm.runInContext('GMAIL_FORMAT_MESSAGE',c));
 assert.match(c.visitorEmailIssue('juan@outlook.com','Guest'),/@gmail\.com/);
 assert.equal(c.visitorEmailIssue('juan@iskolarngbayan.pup.edu.ph','Student'),'');
 assert.equal(c.isValidVisitorEmail('juan..cruz@gmail.com','Student'),false);
});

test('field rules distinguish empty fields from invalid ones',()=>{
 const {c,els}=setup();
 assert.equal(c.visitorFieldIssue('q','First',true),'Enter your first name.');
 fill(els,'q',{First:'1234',IdNum:'2021-1',Contact:'+63 812'});
 assert.match(c.visitorFieldIssue('q','First',true),/valid first name/);
 assert.match(c.visitorFieldIssue('q','IdNum',true),/0000-00000-SM-0/);
 assert.match(c.visitorFieldIssue('q','Contact',true),/valid PH mobile number/);
 fill(els,'q',{IdNum:'2021-12345-SM-0',Contact:'+63 917 123 4567'});
 assert.equal(c.visitorFieldIssue('q','IdNum',true),'');assert.equal(c.visitorFieldIssue('q','Contact',true),'');
});

test('error labels appear beside the field and clear once the input becomes valid',()=>{
 const {els,listeners}=setup();
 const email=els.get('qEmail'),wrap=els.get('fwQEmail');email.value='juan..x@gmail.com';
 listeners.focusout({target:email});
 assert.equal(wrap.classList.contains('has-error'),true);assert.match(wrap.querySelector().textContent,/valid Gmail address/);assert.equal(email.attrs['aria-invalid'],'true');
 email.value='juan.x@gmail.com';listeners.input({target:email});
 assert.equal(wrap.classList.contains('has-error'),false);assert.equal(wrap.querySelector().textContent,'');assert.equal(email.attrs['aria-invalid'],'false');
});

test('untouched empty fields stay quiet until the visitor interacts',()=>{
 const {els,listeners}=setup();listeners.focusout({target:els.get('qFirst')});
 assert.equal(els.get('fwQFirst').classList.contains('has-error'),false);
});

test('walk-in submit stays disabled until fields, requirement confirmations and Terms are complete',()=>{
 const acks=[{checked:false},{checked:false}];const {c,els,button}=setup({acks});
 c.VisitorFormValidation.refresh();
 assert.equal(button.disabled,true);
 assert.match(c.VisitorFormValidation.missingItems('q').join(', '),/first name, last name, student number, mobile number, email address, requirement confirmations, acceptance of the Terms/);assert.equal(els.get('qSubmitHint').textContent,'');
 fill(els,'q',{First:'Juan',Last:'Dela Cruz',IdNum:'2021-12345-SM-0',Contact:'+63 917 123 4567',Email:'juan@gmail.com'});
 c.VisitorFormValidation.refresh();assert.equal(button.disabled,true);assert.match(c.VisitorFormValidation.missingItems('q').join(', '),/requirement confirmations, acceptance of the Terms/);
 acks.forEach(a=>a.checked=true);c.VisitorFormValidation.refresh();assert.equal(button.disabled,true);assert.deepEqual([...c.VisitorFormValidation.missingItems('q')],['acceptance of the Terms & Conditions']);assert.equal(els.get('qSubmitHint').textContent,'');
 els.get('qTermsAccepted').checked=true;c.VisitorFormValidation.refresh();
 assert.equal(button.disabled,false);assert.equal(els.get('qSubmitHint').textContent,'');
 els.get('qEmail').value='bad';c.VisitorFormValidation.refresh();assert.equal(button.disabled,true);
});

test('appointment submit also needs a date, a time slot and requirement files',()=>{
 const {c,els,button}=setup({prefix:'bk',isStudent:false});
 els.set('bkDate',element('bkDate'));els.set('bkTime',element('bkTime'));
 fill(els,'bk',{First:'Ana',Last:'Reyes',IdType:'Passport',Contact:'09171234567',Email:'ana@gmail.com'});els.get('bkTermsAccepted').checked=true;
 c.missingAppointmentRequirements=()=>['Request letter'];c.VisitorFormValidation.refresh();
 assert.equal(button.disabled,true);assert.match(c.VisitorFormValidation.missingItems('bk').join(', '),/preferred date, time slot, requirement files/);assert.equal(els.get('bkSubmitHint').textContent,'');
 els.get('bkDate').value='2026-12-15';els.get('bkTime').value='09:00';c.missingAppointmentRequirements=()=>[];c.VisitorFormValidation.refresh();
 assert.equal(button.disabled,false);
});

test('a submission in progress keeps its button disabled',()=>{
 const {c,els,button}=setup();fill(els,'q',{First:'Juan',Last:'Cruz',IdNum:'2021-12345-SM-0',Contact:'09171234567',Email:'juan@gmail.com'});els.get('qTermsAccepted').checked=true;
 button.disabled=true;button.dataset.busy='1';c.VisitorFormValidation.refresh();assert.equal(button.disabled,true);
});

test('Enter on an incomplete form reveals errors instead of submitting',()=>{
 let submitted=0,revealed;const c={window:{submitForm:()=>submitted++},VisitorFormValidation:{revealAll:p=>revealed=p}};c.globalThis=c;vm.createContext(c);
 vm.runInContext(appHelpers('User/user.js',['uxEnter']),c);
 const submit={disabled:true,dataset:{visitorSubmit:'q'}};const event={key:'Enter',target:{tagName:'INPUT'},preventDefault(){},currentTarget:{querySelector:()=>submit}};
 c.uxEnter(event,'submitForm');assert.equal(submitted,0);assert.equal(revealed,'q');
 submit.disabled=false;c.uxEnter(event,'submitForm');assert.equal(submitted,1);
});

test('walk-in requirements are an information list without checkboxes, and optional ones stay plain text',()=>{
 const c={documentsChecklist:new Map(),escapeHtml:String};vm.createContext(c);vm.runInContext(userSource.slice(userSource.indexOf('function documentsChecklistHtml('),userSource.indexOf('function renderDocumentsPage()')),c);
 const html=c.documentsChecklistHtml({key:'svc',requirements:['Valid ID','Request form'],optionalRequirements:['Old receipt']});
 // Staff verify walk-in requirements at the counter, so the visitor has nothing to tick and nothing blocks submission.
 assert.equal((html.match(/<input/g)||[]).length,0);assert.doesNotMatch(html,/data-requirement-ack|qRequirementAcks/);
 assert.match(html,/Requirements to bring/);assert.match(html,/<li class="documents-checklist-item">Valid ID<\/li><li class="documents-checklist-item">Request form<\/li>/);assert.match(html,/<li>Old receipt<\/li>/);assert.ok(!/for your reference/.test(html));
});

test('appointment upload status is plain text, not a disabled checkbox',()=>{
 const source=userSource.slice(userSource.indexOf('function updateScheduleAttachUI()'),userSource.indexOf('async function confirmSchedulePrompt()'));
 assert.ok(!source.includes('type="checkbox"'));assert.match(source,/appointment-upload-status/);
});

test('Terms acceptance is marked as required',()=>{
 const c={};vm.createContext(c);vm.runInContext(appHelpers('User/user.js',['visitorTermsHtml']),c);
 const html=c.visitorTermsHtml('q');assert.match(html,/aria-required="true"/);assert.match(html,/\(required\)/);
});

test('slot status shows remaining appointment places and full days',async()=>{
 const fields={bkOffice:{value:'Office of Student Services'},bkDate:{value:'2026-12-15'},bkTime:{isConnected:true},bkSlotStatus:{textContent:''}};let response;
 const c={visitSelectedService:{key:'svc'},document:{getElementById:id=>fields[id]},SharedAppointments:{request:async()=>response},URLSearchParams,escapeHtml:String,UniServeUX:{timeLabel:String}};
 vm.createContext(c);vm.runInContext(userSource.slice(userSource.indexOf('let bookingSlotVersion='),userSource.indexOf('function uxDropFiles')),c);
 response={slots:['09:00'],dailyCapacity:{limit:5,remaining:2,full:false}};await c.refreshBookingSlots();assert.equal(fields.bkSlotStatus.textContent,'2 of 5 appointment places left for this date.');
 response={slots:[],dailyCapacity:{limit:5,remaining:0,full:true}};await c.refreshBookingSlots();assert.match(fields.bkSlotStatus.textContent,/fully booked/);assert.equal(fields.bkTime.disabled,true);
 response={slots:['09:00'],dailyCapacity:{limit:null,remaining:null,full:false}};await c.refreshBookingSlots();assert.equal(fields.bkSlotStatus.textContent,'');
});

test('walk-in entry shows remaining daily places',async()=>{
 const button={disabled:true},status={textContent:''};
 const c={isOfficeHours:()=>true,document:{getElementById:id=>id==='walkInEntryButton'?button:status},UniServeUX:{request:async()=>({accepting:true,dailyLimit:40,remainingToday:3})}};
 vm.createContext(c);vm.runInContext(appHelpers('User/user.js',['refreshWalkInEntryAvailability']),c);
 await c.refreshWalkInEntryAvailability();assert.equal(button.disabled,false);assert.equal(status.textContent,'Get a queue number · Only 3 walk-in slots left today');
});

test('unfinished visitor details are kept in page memory only and cleared on abandon',()=>{
 const storage=new Map([['oss_visitor_draft_v1','{"Student":{"First":"Old"}}']]),inputs=new Map();
 const c=prepareContext({sessionStorage:{getItem:k=>storage.get(k)||null,setItem:(k,v)=>storage.set(k,v),removeItem:k=>storage.delete(k)},visitVisitorType:'Student',document:{querySelectorAll:()=>[...inputs.values()],getElementById:id=>inputs.get(id),addEventListener:()=>{}}});
 vm.createContext(c);vm.runInContext(fs.readFileSync(path.join(root,'User/visit-flow.js'),'utf8'),c);
 assert.equal(storage.size,0,'legacy stored drafts are removed on load');
 inputs.set('qFirst',{id:'qFirst',value:'Juan',type:'text'});inputs.set('qEmail',{id:'qEmail',value:'juan@gmail.com',type:'email'});c.captureVisitorDraft();
 assert.equal(storage.size,0,'drafts are never written to browser storage');
 inputs.get('qFirst').value='';c.restoreVisitorDraft('q');assert.equal(inputs.get('qFirst').value,'Juan');
 c.clearVisitorDraft();inputs.get('qFirst').value='';c.restoreVisitorDraft('q');assert.equal(inputs.get('qFirst').value,'');
});

test('Back/Forward restore and idle timeout discard unsubmitted details',()=>{
 const source=fs.readFileSync(path.join(root,'User/visitor-form-validation.js'),'utf8');
 const winListeners={},docListeners={},inputs=[{type:'text',value:'Juan'},{type:'checkbox',checked:true},{type:'hidden',value:'Office'}];
 let cleared=0,rendered=0,hub=0,toasts=[],fetched=[];const storage=new Map([['ossuniserve_visitor_token','tok']]);
 const c={window:{addEventListener:(n,fn)=>winListeners[n]=fn},document:{addEventListener:(n,fn)=>docListeners[n]=fn,querySelectorAll:()=>inputs,querySelector:()=>null,getElementById:()=>null,visibilityState:'visible'},
  clearVisitorDraft:()=>cleared++,documentsChecklist:new Map([['svc',new Set(['0'])]]),scheduleAttachments:[{name:'a.pdf'}],closeModal(){},
  visitorView:'visit',visitorHubOpen:false,visitStep:'walkin',renderVisitScreen:()=>rendered++,showVisitorHub:()=>hub++,toast:m=>toasts.push(m),historyFlow:{},
  sessionStorage:{getItem:k=>storage.get(k)||null,removeItem:k=>storage.delete(k)},fetch:(url,opts)=>{fetched.push([url,opts]);return Promise.resolve();},setInterval(){},Date};
 c.globalThis=c;vm.createContext(c);vm.runInContext(source.slice(source.indexOf('// Unsubmitted visitor details')),c);
 winListeners.pageshow({persisted:true});
 assert.equal(inputs[0].value,'');assert.equal(inputs[1].checked,false);assert.equal(inputs[2].value,'Office');
 assert.equal(cleared,1);assert.equal(c.scheduleAttachments.length,0);assert.equal(c.documentsChecklist.size,0);assert.equal(rendered,1);
 winListeners.pageshow({persisted:false});assert.equal(rendered,1);
 assert.equal(c.checkVisitorIdle(),false);
 vm.runInContext('visitorLastActivity=Date.now()-31*60*1000',c);
 assert.equal(c.checkVisitorIdle(),true);
 assert.equal(storage.has('ossuniserve_visitor_token'),false);assert.match(fetched[0][0],/\/visitor\/logout$/);assert.equal(fetched[0][1].headers['X-Visitor-Token'],'tok');
 assert.equal(hub,1);assert.match(toasts[0],/inactive for 30 minutes/);
});

test('contact input keeps one +63 prefix when a full number is typed, pasted or autofilled',()=>{
 const start=userSource.indexOf('function formatContactInput'),end=userSource.indexOf('const PH_CONTACT_RE');
 const c=vm.createContext({});vm.runInContext(userSource.slice(start,end),c);
 const run=value=>{const el={value,selectionStart:null,setSelectionRange(){}};c.formatContactInput(el);return el.value;};
 for(const [input,expected] of [
  ['+630917','+63 917'],
  ['+6309171234567','+63 917 123 4567'],
  ['+63+639171234567','+63 917 123 4567'],
  ['+63+63 917 123 4567','+63 917 123 4567'],
  ['+63639171234567','+63 917 123 4567'],
  ['+639171234567','+63 917 123 4567'],
  ['09171234567','+63 917 123 4567'],
  ['+63','+63'],
 ]) assert.equal(run(input),expected,input);
});
