const test=require('node:test');
const assert=require('node:assert/strict');
const fs=require('node:fs');
const vm=require('node:vm');
const path=require('node:path');

const source=fs.readFileSync(path.resolve(__dirname,'../../../Super Admin/arta-services.js'),'utf8');
function setup(){
 const c={
  artaServices:[{key:'svc'}],
  artaReadiness:{
   services:{svc:{capabilities:{
    citizensCharter:{ready:true},
    prescribedDeadline:{applicable:true,ready:false,status:'pending_policy',reason:'Deadline policy needs review.'}
   }}},
   system:{checks:{workingCalendar:{ready:true}}},
   actions:{disapproval:{ready:true},suspension:{ready:true}}
  },
  artaAuthorityUsers:[],
  escapeHtml:value=>String(value).replace(/[&<>"']/g,char=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[char])),
  icon:(name)=>`<svg data-icon="${name}"></svg>`
 };
 vm.createContext(c);
 const start=source.indexOf('function artaCapabilityCounts(');
 const end=source.indexOf('function setArtaReadinessPopover(',start);
 vm.runInContext(source.slice(start,end),c);
 return c;
}

test('readiness indicator retains its position and warning state without the Needs Attention label',()=>{
 const c=setup();
 assert.equal(c.artaReadinessStatusText(),'Needs attention');
 assert.equal(c.artaReadinessButtonState(),'is-missing');
 assert.equal(c.artaReadinessButtonIcon(),'circle-alert');
 const html=c.renderArtaReadinessPopover();
 assert.match(html,/Configuration Readiness/);
 assert.doesNotMatch(html,/Needs attention/);
 assert.match(html,/Pending Policy/);
 assert.match(html,/Working Calendar/);
 assert.match(html,/Approval authorities/);
});

test('readiness icon uses the calendar neutral color in both themes',()=>{
 const css=fs.readFileSync(path.resolve(__dirname,'../../../Super Admin/super-admin.css'),'utf8');
 assert.match(css,/\.arta-readiness-trigger\s*\{\s*color:var\(--text-soft\);/);
 assert.doesNotMatch(css,/\.arta-readiness-trigger\.is-(?:ready|missing|unavailable)/);
 assert.doesNotMatch(css,/html\[data-theme="dark"\] \.arta-readiness-trigger/);
 assert.match(css,/\.icon-btn\s*\{[^}]*color:\s*var\(--text-soft\);/s);
});
