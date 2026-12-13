const test=require('node:test'),assert=require('node:assert/strict'),fs=require('node:fs'),vm=require('node:vm'),path=require('node:path');
const source=fs.readFileSync(path.resolve(__dirname,'../../../Admin/admin.js'),'utf8');
function setup(request){const calls=[],context={SharedAppointments:{request:async(...args)=>{calls.push(args);return request(...args);}},reviveDates(){},loadDB:()=>({transactions:[{name:'Redacted'}]}),saveDB(){},document:{getElementById:()=>null},toast:()=>{}};vm.createContext(context);vm.runInContext(source.slice(0,source.indexOf('function averageReportMetric(')),context);return {context,calls};}

test('report printing requires a fresh server authorization response, independent of cached approval flags',async()=>{
 let rendered=false;const {context,calls}=setup(async()=>{const error=Error('Forbidden');error.status=403;throw error;});
 context.currentUser={confidentialApprover:true};
 await context.authorizedReportOutput({kind:'transaction',id:'case-1',includeConf:true},()=>{rendered=true;});
 assert.equal(rendered,false);assert.equal(calls.length,1);assert.deepEqual(calls[0],['/report-data','POST',{kind:'transaction',id:'case-1',includeConf:true}]);
});

test('combined reports request redacted data and render only the server snapshot',async()=>{
 const snapshot={transactions:[{name:'Restricted record',restricted:true}]};const {context,calls}=setup(async()=>snapshot);let name='';
 await context.authorizedReportOutput({kind:'combined',includeConf:false},()=>{name=context.loadDB().transactions[0].name;});
 assert.equal(name,'Restricted record');assert.equal(calls[0][2].includeConf,false);
});

test('legacy record unlock and approver methods are absent from Admin UI code',()=>{
 assert.doesNotMatch(source,/requireConfUnlock|openRequestRecord|confidentialApprover/);
});
