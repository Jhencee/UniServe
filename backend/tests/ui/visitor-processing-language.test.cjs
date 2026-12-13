const test=require('node:test');
const assert=require('node:assert/strict');
const fs=require('node:fs');
const vm=require('node:vm');
const path=require('node:path');
const {prepareContext,appHelpers}=require('./support/ux.cjs');

const source=fs.readFileSync(path.resolve(__dirname,'../../../User/user.js'),'utf8');
function setup(){
 const c={escapeHtml:value=>String(value).replace(/[&<>"']/g,char=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[char])),fmtDateTime:String};
 vm.createContext(prepareContext(c));
 vm.runInContext(appHelpers('User/user.js',['applicantServiceStatusHtml','findService','serviceDurationDisplay','processingDeadlineHtml']),c);
 return c;
}

test('visitor status shows the exact configured processing duration with simplified wording',()=>{
 const c=setup();
 const db={services:[{key:'svc',label:'Certificate',arta:{processingDuration:{workingDays:2,hours:2,minutes:10}}}]};
 const html=c.applicantServiceStatusHtml({transactionStatus:'Pending',serviceKey:'svc'},db);
 assert.match(html,/Expected processing time:<\/strong> 2 working days, 2 hours, 10 minutes/);
 assert.doesNotMatch(html,/Prescribed processing period/);
});

test('visitor deadline, waiting, and compliance labels use the simplified language',()=>{
 const c=setup();
 const calculated=c.processingDeadlineHtml({processingDeadline:{status:'calculated',deadline:'2026-10-14T17:00:00+08:00'}});
 assert.match(calculated,/Processing status:<\/strong> 2026-10-14T17:00:00\+08:00/);
 const waiting=c.processingDeadlineHtml({processingDeadline:{status:'not_started',unavailableReason:'not_started',statutoryLimitAssessment:{status:'not_assessed'}}});
 assert.match(waiting,/Processing status:<\/strong> Waiting for document checking\. Processing starts once the office confirms that all required documents and payments have been submitted\./);
 assert.match(waiting,/<strong>Compliance review:<\/strong> Not yet checked/);
 assert.doesNotMatch(waiting,/Not started yet|Statutory-limit assessment|Not assessed/);
});
