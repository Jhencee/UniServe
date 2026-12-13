const {test}=require('node:test');
const {realUniServeUX,prepareContext,appHelpers}=require('./support/ux.cjs');
const assert=require('node:assert/strict');
const fs=require('node:fs');
const vm=require('node:vm');
const path=require('node:path');
const source=fs.readFileSync(path.resolve(__dirname,'../../../Admin/admin.js'),'utf8');
function fixture(record){
 let modal,request;
 const fields={deliveryReviewAction:{value:'retry'},deliveryReviewEvidence:{value:'Mail log reference 123'},deliveryReviewReason:{value:'Verified mail log'},deliveryReviewConfirm:{checked:true},deliveryReviewTime:{value:''}};
 const c={loadDB:()=>({transactions:[record]}),escapeHtml:String,toast:()=>{},closeModal:()=>{},renderTxnTable:()=>{},openTxnDetail:()=>{},document:{getElementById:id=>fields[id]},openModal:(title,html,buttons)=>{modal={title,html,buttons}},SharedAppointments:{request:async(...args)=>{request=args},reloadRecords:async()=>{}}};
 vm.createContext(prepareContext(c));vm.runInContext(appHelpers("Admin/admin.js",["digitalDeliveryReviewChoices"]),c)/*page-helpers*/;vm.runInContext(source.slice(source.indexOf('function reconcileDigitalDelivery('),source.indexOf('function sendDigitalDocument(')),c);c.reconcileDigitalDelivery(record.id);
 return {modal,fields,getRequest:()=>request};
}
test('review form records evidence and uses the attempt and current status for safe retry',async()=>{
 const f=fixture({id:'T1',deliveryFormat:'digital',digitalDeliveryStatus:'Queued',digitalDeliveryAttemptId:'attempt-1'});
 assert.match(f.modal.html,/Prepare a safe retry/);assert.match(f.modal.html,/Evidence reference/);await f.modal.buttons[1].action();
 assert.equal(f.getRequest()[0],'/service-records/T1/digital-reconciliation');assert.equal(f.getRequest()[2].attempt,'attempt-1');assert.equal(f.getRequest()[2].status,'Queued');assert.equal(f.getRequest()[2].confirmed,true);
});
test('sent delivery exposes receipt and fulfillment actions without treating them as automatic',()=>{
 const f=fixture({id:'T1',deliveryFormat:'digital',digitalDeliveryStatus:'Sent',requestStatus:'For Release'});assert.match(f.modal.html,/Record applicant receipt/);assert.match(f.modal.html,/Record service fulfillment/);assert.doesNotMatch(f.modal.html,/Prepare a safe retry/);
});
