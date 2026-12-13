const test=require('node:test'),assert=require('node:assert/strict'),vm=require('node:vm'),fs=require('node:fs'),path=require('node:path');
const source=fs.readFileSync(path.resolve(__dirname,'../../../shared/appointment-api.js'),'utf8');
test('staff slots show full capacity, remaining capacity, and disabled past times',()=>{
 const c={escapeHtml:String,UniServeUX:{timeLabel:String}};vm.createContext(c);vm.runInContext(source.slice(source.indexOf('let staffSlotVersion=0;')),c);
 const result=c.staffAppointmentSlotsHtml({availability:[{time:'09:00',status:'full',available:false,occupied:2,capacity:2,remaining:0},{time:'09:30',status:'available',available:true,occupied:1,capacity:2,remaining:1},{time:'08:00',status:'past',available:false,occupied:0,capacity:2,remaining:2}]});
 assert.equal(result.available,1);assert.equal(result.slots.length,3);assert.match(result.options,/09:00/);assert.match(result.options,/disabled/);assert.match(result.options,/09:30/);assert.match(result.options,/1 available/);
});
test('selecting a slot updates the saved time while disabled slots cannot be chosen',()=>{
 let warnings=0,updates=0;const allowed={disabled:false},disabled={disabled:true};
 const c={calendarAppointmentWarning:()=>warnings++,updateStaffScheduleAction:()=>updates++};vm.createContext(c);vm.runInContext(source.slice(source.indexOf('let staffSlotVersion=0;')),c);
 c.selectStaffAppointmentSlot(allowed);assert.equal(warnings,1);assert.equal(updates,1);
 c.selectStaffAppointmentSlot(disabled);assert.equal(warnings,1);assert.equal(updates,1);
});
test('the existing reservation is labelled separately from other bookings',()=>{
 const c={escapeHtml:String,UniServeUX:{timeLabel:String}};vm.createContext(c);vm.runInContext(source.slice(source.indexOf('let staffSlotVersion=0;')),c);
 const result=c.staffAppointmentSlotsHtml({currentReservation:{time:'09:30'},availability:[{time:'09:30',status:'available',available:true,occupied:1,capacity:2,remaining:1,pending:1,confirmed:0}]});
 assert.equal(result.available,1);assert.match(result.options,/09:30/);assert.match(result.options,/1 available/);assert.doesNotMatch(result.options,/Your reserved time/);
});
