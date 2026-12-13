const test=require('node:test'),assert=require('node:assert/strict'),fs=require('node:fs'),vm=require('node:vm'),path=require('node:path');
const source=fs.readFileSync(path.resolve(__dirname,'../../../Admin/confidential-access.js'),'utf8');
function visitorLogWrapper(currentUser){
 const prints=[],c={printTransaction(){},printVisitorLog:include=>prints.push(include),loadDB:()=>({transactions:[{id:'case-1'}]}),logbookRows:()=>[{restricted:true,confidentialCaseId:'case-1'}],currentUser};vm.createContext(c);
 const start=source.indexOf('  const originalVisitorLogPrint = printVisitorLog;'),end=source.indexOf('\n  };',start)+5;
 vm.runInContext(source.slice(start,end),c);c.printVisitorLog();return prints;
}
test('a stale Head Admin flag cannot restore confidential Visitor Log printing',()=>{
 assert.deepEqual(visitorLogWrapper({confidentialApprover:true}),[false]);
});
test('ordinary Admin can print a masked log without a combined unlock option',()=>{
 assert.deepEqual(visitorLogWrapper({confidentialApprover:false}),[false]);
});
