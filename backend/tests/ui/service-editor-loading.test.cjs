const test=require('node:test'),assert=require('node:assert/strict'),fs=require('node:fs'),vm=require('node:vm'),path=require('node:path');
const source=fs.readFileSync(path.resolve(__dirname,'../../../Admin/admin.js'),'utf8');
function setup(result){
 let notice='';const content={innerHTML:''},elements=new Map();
 const c={state_view:'services',loadDB:()=>({services:[{key:'test'}]}),SharedAppointments:{request:async()=>{if(result instanceof Error)throw result;return result;}},toast:message=>notice=message,escapeHtml:String,icon:(name,size)=>`<svg data-icon="${name}" width="${size}"></svg>`,currentUser:{confidentialAccess:false},ICON_CHOICES:['home'],CONFIDENTIAL_SERVICES:[],document:{getElementById:id=>id==='content'?content:(elements.get(id)||{addEventListener(){},focus(){}}),querySelector:()=>null},numberServiceRequirements(){}};
 vm.createContext(c);vm.runInContext('let svcFormTemplates=[],svcFormExamples=[];'+source.slice(source.indexOf('function serviceFileVisitTypeSelected('),source.indexOf('async function deleteService(')),c);
 return {c,content,get notice(){return notice},templates:()=>vm.runInContext('svcFormTemplates',c)};
}
test('service editor loads existing attachment data into the dedicated editor view',async()=>{
 const s=setup({service:{key:'test',label:'Test',icon:'home',templates:[{name:'form.pdf',dataUrl:'data:application/pdf;base64,QUJD'}],examples:[]}});
 await s.c.openServiceForm('test');assert.equal(s.content.innerHTML.includes('id="serviceEditorForm"'),true);assert.equal(s.content.innerHTML.includes('Service Information'),true);assert.equal(s.content.innerHTML.includes('Service Requirements'),true);assert.equal(s.content.innerHTML.includes('Service Attachments'),true);assert.equal(s.content.innerHTML.includes('Processing Requirements'),true);assert.equal(s.content.innerHTML.includes('activeModal'),false);assert.equal(s.templates()[0].dataUrl,'data:application/pdf;base64,QUJD');
});
test('service editor remains on the catalog when attachment data cannot be loaded',async()=>{
 for(const result of [new Error('Network failed'),{service:{key:'test',templates:[{name:'form.pdf'}],examples:[]}}]){
  const s=setup(result);await s.c.openServiceForm('test');assert.equal(s.content.innerHTML,'');assert.ok(s.notice);
 }
});
test('service attachment availability uses independent visit checkboxes and retains both selections by default',async()=>{
 const s=setup({service:{key:'test',label:'Test',icon:'home',templates:[{name:'shared.pdf',dataUrl:'data:application/pdf;base64,QUJD'}],examples:[]}});await s.c.openServiceForm('test');
 const html=vm.runInContext('serviceFileVisitOptions(svcFormTemplates[0],"template",0)',s.c);assert.match(html,/Walk-in/);assert.match(html,/Appointment/);assert.equal((html.match(/<input type="checkbox"[^>]*\schecked/g)||[]).length,2);assert.equal(s.templates()[0].visitType,undefined);
 vm.runInContext('setServiceFileVisitType("template",0,"walkin",false)',s.c);assert.equal(s.templates()[0].visitType,'appointment');
 vm.runInContext('setServiceFileVisitType("template",0,"walkin",true)',s.c);assert.equal(s.templates()[0].visitType,'both');
 vm.runInContext('setServiceFileVisitType("template",0,"walkin",false)',s.c);assert.equal(s.templates()[0].visitType,'appointment');
 vm.runInContext('setServiceFileVisitType("template",0,"appointment",false)',s.c);assert.equal(s.templates()[0].visitType,'appointment','At least one visit mode remains selected');
});
test('service keys stay within server limits and reject names without supported characters',()=>{
 const c={};vm.createContext(c);vm.runInContext(source.slice(source.indexOf('const slugify ='),source.indexOf('\n',source.indexOf('const slugify =')))+'\nthis.makeKey=slugify;',c);
 const key=c.makeKey('A very long service name that exceeds the maximum allowed service key length');
 assert.ok(key.length<=50);assert.match(key,/^[a-z0-9_-]+$/);assert.equal(c.makeKey('---'), '');
});
