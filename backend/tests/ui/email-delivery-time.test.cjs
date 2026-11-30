const test=require('node:test'),assert=require('node:assert/strict'),fs=require('node:fs'),vm=require('node:vm'),path=require('node:path');
const source=fs.readFileSync(path.resolve(__dirname,'../../../shared/ui-components.js'),'utf8');
const c={Date,Intl};vm.createContext(c);
vm.runInContext(source.slice(source.indexOf('  function notificationSentTime('),source.indexOf('  async function notificationStatus(')),c);
test('email delivery time displays stored UTC timestamps in Philippine time',()=>{
 for(const value of ['2026-11-30 09:00:00','2026-11-30T09:00:00Z']){
  const result=c.notificationSentTime(value);assert.match(result,/5:00\s*PM/i);assert.doesNotMatch(result,/Philippine time/);
 }
 assert.equal(c.notificationSentTime('invalid'),'');
});
