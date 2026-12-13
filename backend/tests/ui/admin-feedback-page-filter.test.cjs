const test=require('node:test'),assert=require('node:assert/strict'),fs=require('node:fs'),vm=require('node:vm'),path=require('node:path');
const admin=fs.readFileSync(path.resolve(__dirname,'../../../Admin/admin.js'),'utf8');
const adminCss=fs.readFileSync(path.resolve(__dirname,'../../../Admin/admin.css'),'utf8');
const sharedCss=fs.readFileSync(path.resolve(__dirname,'../../../shared/staff-tables.css'),'utf8');
const evaluation=fs.readFileSync(path.resolve(__dirname,'../../../shared/service-evaluations.js'),'utf8');
const {realUniServeUX}=require('./support/ux.cjs');

function adminContext(){
  const content={innerHTML:''},from={value:''},to={value:''},popover={open:true};let evaluationRange=null;
  const rows=[
    {id:'fb-a',name:'A',visitId:'VIS-A',serviceLabel:'Service A',completedAt:'2026-12-07T08:00:00Z',feedback:{rating:5,submittedAt:'2026-12-07T08:30:00Z',comment:'A'}},
    {id:'fb-b',name:'B',visitId:'VIS-B',serviceLabel:'Service B',completedAt:'2026-12-08T04:00:00Z',feedback:{rating:1,submittedAt:'2026-12-08T04:30:00Z',comment:'B'}}
  ];
  const c={RANGES:{fb:{from:'',to:''}},feedbackPage:1,FEEDBACK_PAGE_SIZE:10,
    loadDB:()=>({transactions:[]}),feedbackStats:()=>({rows}),escapeHtml:String,icon:()=>'<svg></svg>',STARS:n=>'*'.repeat(n),
    isTxnLocked:()=>false,maskName:String,serviceQueueLabel:()=> 'Service',feedbackCommentHtml:(_,value)=>value,
    fmtDateTime:value=>String(value),renderServiceEvaluations:(_,range)=>{evaluationRange=range;},
    document:{getElementById:id=>id==='content'?content:id==='feedbackDraftFrom'?from:id==='feedbackDraftTo'?to:null,querySelector:()=>popover}};
  c.UniServeUX=realUniServeUX();
  c.window=c;
  vm.createContext(c);
  const renderStart=admin.indexOf('function renderFeedback('),renderEnd=admin.indexOf('async function renderServicesManage()');
  vm.runInContext(admin.slice(renderStart,renderEnd),c);
  return {c,content,from,to,popover,getEvaluationRange:()=>evaluationRange};
}

test('Admin Feedback page shares a Manila-date filter and resets all Visitor Feedback values',()=>{
  const {c,content,from,to,popover,getEvaluationRange}=adminContext();
  c.RANGES.fb={from:'2026-12-08',to:'2026-12-08'};
  c.renderFeedback();
  assert.match(content.innerHTML,/class="feedback-page-heading"[\s\S]*<svg><\/svg>/);
  assert.match(content.innerHTML,/All dates|2026-12-08/);
  assert.doesNotMatch(content.innerHTML,/dateRangeHtml\('fb'\)/);
  assert.match(content.innerHTML,/id="feedbackFilterCount">1<\/span>/);
  const visitorSection=content.innerHTML.slice(content.innerHTML.indexOf('class="feedback-section"'),content.innerHTML.indexOf('class="feedback-evaluations-section"'));
  assert.doesNotMatch(visitorSection,/type="date"/);
  assert.match(content.innerHTML,/class="feedback-evaluations-section" aria-label="Service evaluations"/);
  assert.match(content.innerHTML,/class="stat-card"><div class="lbl">Responses<\/div><div class="val">1<\/div>/);
  assert.match(content.innerHTML,/class="stat-card"><div class="lbl">Average Rating<\/div><div class="val">1\.0<\/div>/);
  assert.deepEqual({...getEvaluationRange()},{from:'2026-12-08',to:'2026-12-08'});
  assert.equal(c.feedbackRowsInRange([{feedback:{submittedAt:'2026-12-07T16:30:00Z'}}],{from:'2026-12-08',to:'2026-12-08'}).length,1);
  from.value='2026-12-08';to.value='2026-12-08';c.feedbackPage=4;
  c.applyFeedbackFilters();
  assert.equal(c.RANGES.fb.from,'2026-12-08');assert.equal(c.feedbackPage,1);assert.equal(popover.open,false);
  c.resetFeedbackFilterDraft();c.applyFeedbackFilters();
  assert.deepEqual({...c.RANGES.fb},{from:'',to:''});
  assert.match(content.innerHTML,/All dates/);
  assert.match(content.innerHTML,/id="feedbackFilterCount" hidden><\/span>/);
  assert.match(content.innerHTML,/class="stat-card"><div class="lbl">Responses<\/div><div class="val">2<\/div>/);
  assert.match(content.innerHTML,/class="stat-card"><div class="lbl">Average Rating<\/div><div class="val">3\.0<\/div>/);
});

test('Feedback filter layout uses the shared responsive, theme-token filter control',()=>{
  assert.match(adminCss,/\.feedback-summary-cards\.stat-grid \{ grid-template-columns:repeat\(3,minmax\(0,1fr\)\); \}/);
  assert.match(adminCss,/@media\(max-width:520px\)[^\n]*feedback-summary-cards\.stat-grid \{ grid-template-columns:minmax\(0,1fr\);/);
  assert.match(adminCss,/@media\(max-width:600px\)[^\n]*feedback-section \.table-wrap > table,.feedback-evaluation-card \.table-wrap > table \{ min-width:760px;/);
  assert.match(sharedCss,/\.staff-filter-trigger \{[^\n]*border:0;[^\n]*background:transparent;[^\n]*box-shadow:none;/);
  assert.match(sharedCss,/\.staff-filter-panel \{[^\n]*background:var\(--surface\);/);
  assert.match(admin,/class="staff-filter-popover feedback-filter-popover"[\s\S]*icon\('sliders',16\)\} Filters/);
});

test('Evaluation Summary and Submitted Evaluations use only authorized evaluation submissions in the selected date range',async()=>{
  const target={innerHTML:'',setAttribute(){},removeAttribute(){},focus(){}},requests=[];
  const c={document:{getElementById:id=>id==='evaluations'?target:null},escapeHtml:String,
    UniServeUX:realUniServeUX({request:async path=>{requests.push(path);return {services:[{service:'Old',count:1}],responses:[
      {originalReference:'EVAL-A',service:'General',quality:5,timeliness:5,courtesy:5,rating:5,comment:'A',submittedAt:'2026-12-07T08:30:00Z'},
      {originalReference:'EVAL-B',service:'General',quality:1,timeliness:1,courtesy:1,rating:1,comment:'B',submittedAt:'2026-12-08T04:30:00Z'}
    ]};}})};
  c.window=c;
  vm.createContext(c);vm.runInContext(evaluation,c);
  await c.window.renderServiceEvaluations('evaluations',{from:'2026-12-08',to:'2026-12-08'});
  assert.match(target.innerHTML,/Historical Generic Feedback Summary/);assert.match(target.innerHTML,/Historical Generic Submissions/);
  assert.match(target.innerHTML,/EVAL-B/);assert.doesNotMatch(target.innerHTML,/EVAL-A/);
  assert.match(target.innerHTML,/General<\/td><td>1<\/td><td>1<\/td><td>1<\/td><td>1<\/td><td>1<\/td>/);
  await c.window.renderServiceEvaluations('evaluations',{from:'',to:''});
  assert.match(target.innerHTML,/EVAL-A/);assert.match(target.innerHTML,/EVAL-B/);
  assert.match(target.innerHTML,/General<\/td><td>2<\/td><td>3<\/td><td>3<\/td><td>3<\/td><td>3<\/td>/);
  assert.equal(requests.length,1);
});
