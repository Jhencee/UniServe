const test=require('node:test');const assert=require('node:assert/strict');const fs=require('node:fs');const vm=require('node:vm');const path=require('node:path');
test('assignment filters show assigned, unassigned and selected personnel',()=>{
 const elements={assignmentFilter:{value:'all'},assignmentRows:{innerHTML:''}};
 const ctx={document:{getElementById:id=>elements[id]},escapeHtml:value=>String(value??''),console};
 vm.createContext(ctx);vm.runInContext(fs.readFileSync(path.resolve(__dirname,'../../../Super Admin/personnel-transactions.js'),'utf8')+'\npersonnelTransactions=[{reference:"A",service:"One",source:"Walk-in",status:"Waiting",assignedId:"x",assignedName:"X"},{reference:"B",service:"Two",source:"Appointment",status:"Requested",assignedId:null}];',ctx);
 for(const [filter,shown,hidden] of [['assigned','A','B'],['unassigned','B','A'],['person:x','A','B']]){elements.assignmentFilter.value=filter;vm.runInContext('renderPersonnelRows()',ctx);assert.match(elements.assignmentRows.innerHTML,new RegExp('>'+shown+'<'));assert.doesNotMatch(elements.assignmentRows.innerHTML,new RegExp('>'+hidden+'<'));}
});
