const test=require('node:test'),assert=require('node:assert/strict'),fs=require('node:fs'),vm=require('node:vm'),path=require('node:path');
const source=fs.readFileSync(path.resolve(__dirname,'../../../Super Admin/admin-management.js'),'utf8');

test('Super Admin assignment UI sends a permanent case assignment through the current API',async()=>{
 const calls=[],messages=[];let modal;
 const fields={confCaseSelect:{value:'case-1'},confAssignPassword:{value:'super-secret-fixture'}};
 const c={window:{},globalThis:null,UniServeConfig:{apiBase:'https://api.test/api'},loadSession:()=>({token:'session'}),loadDB:()=>({users:[{id:'admin-1',role:'ADMIN',active:true,fullName:'Assigned Admin',confidentialAccess:true}]}),document:{getElementById:id=>fields[id]},fetch:async(url,options={})=>{calls.push({url,options});return {ok:true,json:async()=>({cases:[{id:'case-1',code:'VIS-123'}]})};},openModal:(title,body,buttons)=>modal={title,body,buttons},closeModal(){},refreshAdmins:async()=>{},toast:message=>messages.push(message),escapeHtml:String,adminAccountSummary:()=>'<div>Admin</div>'};c.globalThis=c;
 vm.createContext(c);vm.runInContext(source.slice(source.indexOf('async function confidentialRequest('),source.indexOf('async function openConfidentialRequests(')),c);vm.runInContext(source.slice(source.indexOf('async function openConfidentialAssignment('),source.indexOf('function openUserForm(')),c);
 await c.openConfidentialAssignment('admin-1');assert.equal(modal.title,'Assign confidential case');assert.match(modal.body,/Case assignment provides case-detail access/);
 await modal.buttons.find(button=>button.label==='Assign case').action();
 const request=calls.at(-1);assert.equal(request.url,'https://api.test/api/confidential/cases/case-1');assert.equal(request.options.method,'PATCH');assert.equal(JSON.parse(request.options.body).adminId,'admin-1');assert.equal(JSON.parse(request.options.body).password,'super-secret-fixture');assert.ok(messages.includes('Case assigned.'));
});

test('Super Admin confidential capability changes require a reason and password confirmation',async()=>{
 const actions=[],messages=[],fields={mManageServiceConfidentiality:{checked:true},mManageServiceConfidentialityReason:{value:'Assigned for authorized case handling'},mManageServiceConfidentialityPassword:{value:'confirmation-fixture'}};
 const c={window:{},globalThis:null,UniServeConfig:{apiBase:'https://api.test/api'},loadSession:()=>({token:'session'}),accountById:()=>({id:'admin-1',fullName:'Assigned Admin',manageServiceConfidentiality:false}),document:{getElementById:id=>fields[id]},fetch:async(url,options)=>({ok:true,json:async()=>({confirmed:true})}),saveAdminAction:async(...args)=>actions.push(args),toast:message=>messages.push(message),escapeHtml:String};c.globalThis=c;
 vm.createContext(c);vm.runInContext(source.slice(source.indexOf('async function applyServiceConfidentialityPermission('),source.indexOf('async function confidentialRequest(')),c);
 await c.applyServiceConfidentialityPermission('admin-1');assert.equal(actions.length,1);assert.equal(actions[0][0],'admin-1');assert.equal(actions[0][1].manageServiceConfidentiality,true);assert.equal(actions[0][1].manageServiceConfidentialityReason,'Assigned for authorized case handling');assert.match(actions[0][2],/Granted Manage Service Confidentiality/);
});

test('retired case-wide request review and timed unlock methods are absent',()=>{
 assert.doesNotMatch(source,/reviewConfidentialRequests|requireConfUnlock|\/cases\/[^'"`]*\/unlock/);
 assert.match(source,/function openConfidentialAssignment/);assert.match(source,/function applyServiceConfidentialityPermission/);
});
