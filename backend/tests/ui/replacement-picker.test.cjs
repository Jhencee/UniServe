const {test}=require('node:test'),assert=require('node:assert/strict'),fs=require('node:fs'),vm=require('node:vm'),path=require('node:path');
const source=fs.readFileSync(path.resolve(__dirname,'../../../User/user.js'),'utf8');
test('corrected document uses an accessible native file picker and keeps the chosen file for submission',()=>{
 const c={UniServeUX:{statusLabel:String},window:{},document:{getElementById:()=>null},findService:()=>({requirements:[]}),attachChip:()=>'',escapeHtml:String,icon:()=>'',fmtDateTime:String,readinessPillHtml:()=>'',computeReadiness:()=>({}),additionalRequirementHtml:()=>''};
 vm.createContext(c);vm.runInContext(source.slice(source.indexOf('window.replacementFiles = new Map()'),source.indexOf('function timelineStepsHtml(')),c);
 const html=c.requirementsBlockHtml({}, {id:'a',status:'Requested',attachments:[{review:{status:'Needs correction'}}]});
 assert.match(html,/<label class="service-file-add appointment-upload-button" for="replacement0"/);
 assert.match(html,/<input id="replacement0" class="requirement-replacement-input" type="file"/);
 assert.match(html,/replaceVisitDocument\(this\)/);
 c.rememberReplacementFile({files:[{name:'corrected.pdf'}],dataset:{visitId:'a',index:'0'}});
 assert.match(c.requirementsBlockHtml({}, {id:'a',status:'Requested',attachments:[{review:{status:'Needs correction'}}]}),/corrected\.pdf/);
});
test('submission uses the retained file and the latest server revision',async()=>{
 const api=fs.readFileSync(path.resolve(__dirname,'../../../shared/appointment-api.js'),'utf8'),calls=[],file={name:'corrected.pdf',size:12};
 const c={window:{replacementFiles:new Map([[JSON.stringify(['a','0']),file]])},document:{getElementById:()=>({files:[]})},loadDB:()=>({appointments:[{id:'a',revision:1}]}),visitorRequest:async(url,method,body)=>{calls.push({url,method,body});return {appointment:{id:'a',revision:method==='PUT'?4:3}};},readFilesAsAttachments:async files=>[{name:files[0].name,dataUrl:'data:application/pdf;base64,AA=='}],cache:()=>{},showPassModalReadonly:()=>{},toast:()=>{},escapeHtml:String};
 vm.createContext(c);vm.runInContext(api.slice(api.indexOf('  window.replaceVisitDocument='),api.indexOf('  window.markDocumentReadinessUnsaved=')),c);
 await c.window.replaceVisitDocument({dataset:{visitId:'a',index:'0'}});
 assert.equal(calls[1].body.revision,3);assert.equal(calls[1].body.name,'corrected.pdf');assert.equal(c.window.replacementFiles.size,0);
});
