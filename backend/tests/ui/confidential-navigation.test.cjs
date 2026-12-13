const test=require('node:test'),assert=require('node:assert/strict'),fs=require('node:fs'),path=require('node:path'),vm=require('node:vm');
const admin=fs.readFileSync(path.resolve(__dirname,'../../../Admin/admin.js'),'utf8');
const access=fs.readFileSync(path.resolve(__dirname,'../../../Admin/confidential-access.js'),'utf8');
test('current confidential data invalidates any previously retained page snapshot',()=>{
 const db={services:[{key:'private',confidential:true}],appointments:[]},content={cloneNode:()=>({querySelectorAll:()=>[],innerHTML:'ordinary rendered page'}),querySelector:()=>null};
 const c={document:{getElementById:()=>({innerHTML:''})},loadDB:()=>db,isConfidentialService:service=>service.confidential===true};vm.createContext(c);
 vm.runInContext(admin.slice(admin.indexOf('const staffPageSnapshots='),admin.indexOf('function showStaffPagePending(')),c);
 c.saveStaffPageSnapshot('appointments',content);assert.equal(vm.runInContext('staffPageSnapshots.size',c),1);
 db.appointments=[{id:'private-1',serviceKey:'private'}];
 assert.equal(c.showStaffPageSnapshot('appointments'),false);assert.equal(vm.runInContext('staffPageSnapshots.size',c),0);
});
test('access tab callbacks safely stop after their panel is removed',()=>{
 const c={window:{},accessData:{requests:[],cases:[]},document:{getElementById:()=>null},selectAccessTab:()=>{throw Error('Missing panel should not render');}};
 vm.createContext(c);
 vm.runInContext(access.slice(access.indexOf('  window.paintConfidentialRequests ='),access.indexOf('  window.requestConfidentialAccess =')),c);
 assert.doesNotThrow(()=>c.window.paintConfidentialRequests());
});
