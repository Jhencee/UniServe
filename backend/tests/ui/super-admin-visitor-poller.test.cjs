const test=require('node:test');
const assert=require('node:assert/strict');
const fs=require('node:fs');
const vm=require('node:vm');
const path=require('node:path');
// Normalized: a Windows checkout (core.autocrlf) has CRLF line endings, and the markers below use LF.
const source=fs.readFileSync(path.resolve(__dirname,'../../../shared/appointment-api.js'),'utf8').replace(/\r\n/g,'\n');

// The portal-specific block: Admin branch, then the visitor-only branch.
const start=source.indexOf("  if(document.body?.dataset.portal==='admin') {");
const visitorStart=source.indexOf('  } else if(typeof visitorView!==\'undefined\') {',start);
const end=source.indexOf('\n  }\n',visitorStart)+4;

function run(context){
 const intervals=[];
 Object.assign(context,{setInterval:fn=>intervals.push(fn),sessionStorage:{getItem:()=>'APT-1'},document:{body:{dataset:{}},visibilityState:'visible',getElementById:()=>null},window:{}});
 vm.createContext(context);
 vm.runInContext(source.slice(start,end),context);
 return intervals;
}

test('Super Admin (no data-portal, no visitorView) does not start the visitor appointment poller',async()=>{
 assert.ok(start>=0&&visitorStart>start&&end>visitorStart,'portal block markers not found');
 const intervals=run({});
 assert.equal(intervals.length,0);
 for(const tick of intervals)await assert.doesNotReject(async()=>tick());
});

test('visitor portal still starts the appointment poller',()=>{
 const intervals=run({visitorView:'visit',refreshAppointmentPass:async()=>{}});
 assert.equal(intervals.length,1);
});
