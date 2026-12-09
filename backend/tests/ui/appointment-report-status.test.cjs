const test=require('node:test'),assert=require('node:assert/strict'),fs=require('node:fs'),vm=require('node:vm'),path=require('node:path');
test('appointment report counts the displayed statuses without double counting rescheduled visits',()=>{
 const admin=fs.readFileSync(path.resolve(__dirname,'../../../Admin/admin.js'),'utf8');
 const shared=fs.readFileSync(path.resolve(__dirname,'../../../shared/ui-components.js'),'utf8');
 const c={escapeHtml:String};vm.createContext(c);
 vm.runInContext(shared.slice(shared.indexOf('  function appointmentTime('),shared.indexOf('  function statusBadge(')),c);
 c.UniServeUX={appointmentStatus:c.appointmentStatus};
 vm.runInContext(admin.slice(admin.indexOf('function reportAppointmentStatusRows('),admin.indexOf('function renderReportOverview(')),c);
 const appointments=[{status:'Booked',date:'2026-12-04',time:'09:00'},{status:'Booked',date:'2026-12-04',time:'10:00',scheduleHistory:[{status:'Booked',date:'2026-12-03',time:'09:00'}]},{status:'Declined',date:'2026-12-04'},{status:'Cancelled',cancelledBy:'Admin',date:'2026-12-04'},{status:'Cancelled',cancelledBy:'Visitor',date:'2026-12-04'},{status:'Unfinished',date:'2026-12-04'}];
 const counts=Object.fromEntries(c.reportAppointmentStatusRows(appointments));
 assert.equal(counts.Approved,1);assert.equal(counts.Rescheduled,1);assert.equal(counts.Declined,1);assert.equal(counts.Cancelled,2);assert.equal(counts.Unfinished,1);
 const html=c.reportAppointmentSummary({appointments},'2026-12-04','2026-12-04');
 assert.match(html,/<dt>Rescheduled<\/dt><dd>1<\/dd>/);assert.match(html,/<dt>Declined<\/dt><dd>1<\/dd>/);assert.match(html,/<dt>Cancelled<\/dt><dd>2<\/dd>/);
 assert.match(admin,/table\('Appointments scheduled in this period',\['Status','Appointments'\],reportAppointmentStatusRows\(scheduled\)\)/);
});
