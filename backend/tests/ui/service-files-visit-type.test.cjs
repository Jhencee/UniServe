const test=require('node:test'),assert=require('node:assert/strict'),fs=require('node:fs'),vm=require('node:vm'),path=require('node:path');
test('service files follow the selected visit type and preserve example indexes',()=>{
 const src=fs.readFileSync(path.resolve(__dirname,'../../../User/user.js'),'utf8');const start=src.indexOf('function serviceFileMatchesVisit('),end=src.indexOf('async function openServiceExample(',start);const ctx={icon:()=>'',escapeHtml:String};vm.createContext(ctx);vm.runInContext(src.slice(start,end),ctx);
 const svc={key:'test',templates:[{name:'Shared.pdf'},{name:'Walk.pdf',visitType:'walkin'},{name:'Appointment.pdf',visitType:'appointment'}],examples:[{name:'Walk example.pdf',visitType:'walkin'},{name:'Appointment example.pdf',visitType:'appointment'}]};
 const walk=ctx.documentsFormsHtml(svc,'walkin'),appointment=ctx.documentsFormsHtml(svc,'appointment');assert.match(walk,/Shared/);assert.match(walk,/Walk/);assert.doesNotMatch(walk,/Appointment/);assert.match(appointment,/Shared/);assert.match(appointment,/Appointment/);assert.doesNotMatch(appointment,/Walk/);
 const examples=ctx.documentsExamplesListHtml(svc,'appointment');assert.match(examples,/Appointment example/);assert.doesNotMatch(examples,/Walk example/);assert.match(examples,/data-example-index="1"/);
});
