const {test}=require('node:test'),assert=require('node:assert/strict'),fs=require('node:fs'),vm=require('node:vm'),path=require('node:path');
const source=fs.readFileSync(path.resolve(__dirname,'../../../User/user.js'),'utf8');
test('each listed requirement needs its own upload',()=>{
 const c={};vm.createContext(c);vm.runInContext(source.slice(source.indexOf('function serviceRequirements('),source.indexOf('function serviceRequirements(')+source.slice(source.indexOf('function serviceRequirements(')).indexOf('\n')),c);vm.runInContext(source.slice(source.indexOf('function missingAppointmentRequirements('),source.indexOf('function uxDropFiles(')),c);
 const service={requirements:['ID','Form']};
 assert.deepEqual(Array.from(c.missingAppointmentRequirements(service,[{requirement:'ID'},{requirement:'ID'}])),['Form']);
 assert.deepEqual(Array.from(c.missingAppointmentRequirements(service,[{requirement:'ID'},{requirement:'Form'}])),[]);
 assert.deepEqual(Array.from(c.missingAppointmentRequirements(service,[{}])),['ID','Form']);
});
