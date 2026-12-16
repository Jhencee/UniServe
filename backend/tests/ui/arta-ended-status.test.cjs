const test=require('node:test'),assert=require('node:assert/strict'),fs=require('node:fs'),path=require('node:path'),vm=require('node:vm');
const w={};vm.runInNewContext(fs.readFileSync(path.resolve(__dirname,'../../../shared/arta-timing.js'),'utf8'),{window:w});const A=w.ArtaTiming;

test('a request cancelled or disapproved after its deadline shows how it ended, not Overdue',()=>{
 const cancelled={state:'overdue',current:false,timing:{timingStopped:true,terminalStatus:'Cancelled',overdue:true,overdueWorkingSeconds:3600}};
 assert.match(A.statusText(cancelled),/<span class="pill pill-info"[^>]*>Cancelled<\/span><span class="status-text-sub">after the deadline<\/span>/);
 assert.doesNotMatch(A.statusText(cancelled),/Overdue/);
 const disapproved={state:'within_deadline',timing:{timingStopped:true,terminalStatus:'Declined',overdue:false}};
 assert.match(A.statusText(disapproved),/>Disapproved<\/span>$/);
 assert.match(A.render({status:'calculated',overdue:true,timingStopped:true,terminalStatus:'Cancelled'}),/<strong>Cancelled after the deadline<\/strong>/);
 // A running request that is late still shows Overdue.
 assert.match(A.statusText({state:'overdue',timing:{overdue:true,overdueWorkingSeconds:3600}}),/pill-danger[^>]*>Overdue/);
});
