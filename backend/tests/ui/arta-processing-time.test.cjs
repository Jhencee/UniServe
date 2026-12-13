const test=require('node:test'),assert=require('node:assert/strict'),fs=require('node:fs'),vm=require('node:vm'),path=require('node:path');
const source=fs.readFileSync(path.resolve(__dirname,'../../../Super Admin/arta-services.js'),'utf8');
const c={Number};vm.createContext(c);
vm.runInContext("const ARTA_WORKING_DAY_MAXIMUMS={Simple:3,Complex:7,'Highly Technical':20};\n"+source.slice(source.indexOf('function artaDurationPositive('),source.indexOf('function formatArtaDuration(')),c);
const validate=(classification,workingDays)=>vm.runInContext(`artaProcessingTimeValidation(${JSON.stringify(classification)},{workingDays:${workingDays},hours:0,minutes:0})`,c);
test('frontend accepts every positive working-day period up to each classification maximum',()=>{
 for(const [classification,maximum] of Object.entries({Simple:3,Complex:7,'Highly Technical':20})){
  for(let days=1;days<=maximum;days++)assert.equal(validate(classification,days).valid,true,`${classification} ${days} days`);
  const over=validate(classification,maximum+1);assert.equal(over.valid,false);assert.equal(over.maximum,maximum);assert.match(over.message,new RegExp(`${maximum} working days`));
 }
});
test('frontend rejects missing classification and zero, negative, or fractional durations',()=>{
 assert.equal(validate('',1).valid,false);
 for(const days of [0,-1,1.5])assert.equal(validate('Complex',days).valid,false);
});
test('service save and classification changes use the processing-time validator',()=>{
 assert.match(source,/const processingValidation=artaProcessingTimeValidation\(classification,processingDuration\)/);
 assert.match(source,/form\.querySelector\('#artaClass'\)\.addEventListener\('change',updateProcessingLimitHint\)/);
});
