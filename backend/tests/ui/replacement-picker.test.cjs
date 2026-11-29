const {test}=require('node:test'),assert=require('node:assert/strict'),fs=require('node:fs'),vm=require('node:vm'),path=require('node:path');
const source=fs.readFileSync(path.resolve(__dirname,'../../../User/user.js'),'utf8');
test('corrected document uses an accessible native file picker and keeps the chosen file for submission',()=>{
 const c={findService:()=>({requirements:[]}),attachChip:()=>'',escapeHtml:String,icon:()=>'',fmtDateTime:String,readinessPillHtml:()=>'',computeReadiness:()=>({}),additionalRequirementHtml:()=>''};
 vm.createContext(c);vm.runInContext(source.slice(source.indexOf('function requirementsBlockHtml('),source.indexOf('function timelineStepsHtml(')),c);
 const html=c.requirementsBlockHtml({}, {id:'a',status:'Requested',attachments:[{review:{status:'Needs correction'}}]});
 assert.match(html,/<label class="appointment-upload-button" for="replacement0">/);
 assert.match(html,/<input id="replacement0" class="requirement-replacement-input" type="file"/);
 assert.match(html,/replaceVisitDocument\(this\)/);
});
