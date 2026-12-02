const test=require('node:test'),assert=require('node:assert/strict'),fs=require('node:fs'),vm=require('node:vm'),path=require('node:path');
const source=fs.readFileSync(path.resolve(__dirname,'../../../Admin/admin.js'),'utf8');
function setup(result){
 let opened=false,notice='';
 const c={state_view:'services',loadDB:()=>({services:[{key:'test'}]}),SharedAppointments:{request:async()=>{if(result instanceof Error)throw result;return result;}},toast:message=>notice=message,escapeHtml:String,openModal(){opened=true;},icon:()=>'',currentUser:{confidentialAccess:false},ICON_CHOICES:['home'],document:{getElementById:()=>({addEventListener(){}})},renderSvcTplList(){},renderServiceExamples(){},closeModal(){}};
 vm.createContext(c);vm.runInContext('let svcFormTemplates=[],svcFormExamples=[];'+source.slice(source.indexOf('async function openServiceForm('),source.indexOf('async function deleteService(')),c);
 return {c,get opened(){return opened},get notice(){return notice},templates:()=>vm.runInContext('svcFormTemplates',c)};
}
test('service editor loads existing file contents before opening',async()=>{
 const s=setup({service:{key:'test',label:'Test',icon:'home',templates:[{name:'form.pdf',dataUrl:'data:application/pdf;base64,QUJD'}],examples:[]}});
 await s.c.openServiceForm('test');assert.equal(s.opened,true);assert.equal(s.templates()[0].dataUrl,'data:application/pdf;base64,QUJD');
});
test('service editor stays closed when files cannot be loaded',async()=>{
 for(const result of [new Error('Network failed'),{service:{key:'test',templates:[{name:'form.pdf'}],examples:[]}}]){
  const s=setup(result);await s.c.openServiceForm('test');assert.equal(s.opened,false);assert.ok(s.notice);
 }
});
test('service keys stay within server limits and reject names without supported characters',()=>{
 const c={};vm.createContext(c);vm.runInContext(source.slice(source.indexOf('const slugify ='),source.indexOf('\n',source.indexOf('const slugify =')))+'\nthis.makeKey=slugify;',c);
 const key=c.makeKey('A very long service name that exceeds the maximum allowed service key length');
 assert.ok(key.length<=50);assert.match(key,/^[a-z0-9_-]+$/);assert.equal(c.makeKey('---'), '');
});
