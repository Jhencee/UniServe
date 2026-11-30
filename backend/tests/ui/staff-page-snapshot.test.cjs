const test=require('node:test'),assert=require('node:assert/strict'),fs=require('node:fs'),vm=require('node:vm'),path=require('node:path');
const source=fs.readFileSync(path.resolve(__dirname,'../../../Admin/admin.js'),'utf8');
function setup(){
 const target={innerHTML:''},ids=[{removed:false,removeAttribute(name){assert.equal(name,'id');this.removed=true;}}];
 const clone={innerHTML:'<p>Previous data</p>',querySelectorAll:()=>ids};
 const content={cloneNode:()=>clone,querySelector:()=>null};
 const c={confUnlocked:new Map(),document:{getElementById:()=>target}};vm.createContext(c);
 vm.runInContext(source.slice(source.indexOf('const staffPageSnapshots='),source.indexOf('function showStaffPagePending(')),c);
 return {c,target,ids,content};
}
test('a previously viewed page appears inactive and clearly marked while refreshing',()=>{
 const s=setup();s.c.saveStaffPageSnapshot('appointments',s.content);assert.equal(s.ids[0].removed,true);
 assert.equal(s.c.showStaffPageSnapshot('appointments'),true);assert.match(s.target.innerHTML,/aria-label="Previously loaded data is being updated"/);assert.doesNotMatch(s.target.innerHTML,/>Previously loaded data; updating\.</);assert.match(s.target.innerHTML,/inert/);
});
test('confidential unlock prevents retaining or showing snapshots',()=>{
 const s=setup();s.c.saveStaffPageSnapshot('appointments',s.content);s.c.confUnlocked.set('case',Date.now());
 assert.equal(s.c.showStaffPageSnapshot('appointments'),false);s.c.confUnlocked.clear();assert.equal(s.c.showStaffPageSnapshot('appointments'),false);
});
