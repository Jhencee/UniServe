const test=require('node:test'),assert=require('node:assert/strict'),fs=require('node:fs'),vm=require('node:vm'),path=require('node:path');
const {realUniServeUX,prepareContext,appHelpers}=require('./support/ux.cjs');

test('transaction report uses recorded request status instead of completed visit status',()=>{
 const admin=fs.readFileSync(path.resolve(__dirname,'../../../Admin/admin.js'),'utf8');
 const shared=fs.readFileSync(path.resolve(__dirname,'../../../shared/ui-components.js'),'utf8');
 const c={};vm.createContext(prepareContext(c));vm.runInContext(appHelpers("Admin/admin.js",["requestStatusLabel"]),c)/*page-helpers*/;
 vm.runInContext(shared.slice(shared.indexOf('  function statusLabel('),shared.indexOf('  function visitStatus(')),c);
 c.UniServeUX=realUniServeUX({statusLabel:c.statusLabel});
 vm.runInContext(admin.slice(admin.indexOf('function reportTransactionStatusRows('),admin.indexOf('function reportAppointmentSummary(')),c);
 const rows=Array.from(c.reportTransactionStatusRows([{status:'Completed',transactionStatus:'Pending'},{status:'Completed',transactionStatus:null},{status:'Completed',transactionStatus:'Completed'},{status:'Completed',transactionStatus:'Disapproved'},{status:'Serving',transactionStatus:'In Progress'}]),row=>Array.from(row));
 assert.deepEqual(rows.filter(row=>row[0]==='Pending'),[['Pending',1]]);
 assert.deepEqual(rows.filter(row=>row[0]==='Not recorded'),[['Not recorded',1]]);
 assert.deepEqual(rows.filter(row=>row[0]==='Completed'),[['Completed',1]]);
 assert.equal(rows.reduce((sum,row)=>sum+row[1],0),5);
 assert.match(admin,/const statusRows=reportTransactionStatusRows\(records\)/);
});
