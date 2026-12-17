const test=require('node:test'),assert=require('node:assert/strict'),vm=require('node:vm'),fs=require('node:fs'),path=require('node:path');
const source=fs.readFileSync(path.resolve(__dirname,'../../../shared/date-time-controls.js'),'utf8');
const c={};vm.createContext(c);
vm.runInContext(source.slice(source.indexOf('const bounds ='),source.indexOf('function dateOutsideBounds('))+source.slice(source.indexOf('const to24 ='),source.indexOf('function position(')).replace(/const /g,'var ')+';this.timeControls=timeControls;',c);
const disabled=(html,id)=>[...html.matchAll(new RegExp(`<select id="uxTime1${id}"[\\s\\S]*?</select>`,'g'))][0][0].match(/value="([^"]+)"[^>]*disabled/g)?.map(m=>m.match(/value="([^"]+)"/)[1])||[];
const state=(min,draft)=>({id:1,kind:'time',input:{min,max:''},time:'',draft});

test('time picker offers only times at or after the minimum',()=>{
 const none=c.timeControls(state('',null));
 assert.deepEqual(disabled(none,'Hour'),[]);assert.deepEqual(disabled(none,'Minute'),[]);assert.deepEqual(disabled(none,'Period'),[]);
 const pm=c.timeControls(state('18:14',{hour:'',minute:'',period:'PM'}));
 assert.deepEqual(disabled(pm,'Period'),['AM']);
 assert.deepEqual(disabled(pm,'Hour'),['1','2','3','4','5','12']);
 const six=c.timeControls(state('18:14',{hour:'6',minute:'',period:'PM'}));
 assert.deepEqual(disabled(six,'Minute'),Array.from({length:14},(_,i)=>String(i).padStart(2,'0')));
 const seven=c.timeControls(state('18:14',{hour:'7',minute:'',period:'PM'}));
 assert.deepEqual(disabled(seven,'Minute'),[]);
});
