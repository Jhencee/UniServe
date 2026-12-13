const {test}=require('node:test');
const assert=require('node:assert/strict');
const fs=require('node:fs');
const vm=require('node:vm');
const path=require('node:path');
const source=fs.readFileSync(path.resolve(__dirname,'../../../User/user.js'),'utf8');
const context={escapeHtml:String,icon:()=>'',isOfficeHours:()=>true,FEEDBACK_MAX:300};
context.timelineStepsHtml=()=>'';context.fmtDateTime=String;
vm.createContext(context);
vm.runInContext(source.slice(source.indexOf('function visitProgressHtml('),source.indexOf('function hasActivePickup(')),context);
vm.runInContext(source.slice(source.indexOf('function hasActivePickup('),source.indexOf('function feedbackSectionHtml(')),context);
vm.runInContext(source.slice(source.indexOf('function feedbackSectionHtml('),source.indexOf('function setFeedbackStars(')),context);
test('feedback is shown for the original visit, not its pickup',()=>{
 assert.match(context.feedbackSectionHtml({id:'original',status:'Completed',evaluationEligible:true}),/Share Feedback/);
 assert.match(context.feedbackSectionHtml({status:'Completed',evaluationEligible:true,feedback:{rating:5}}),/Thank you for sharing your feedback/);
 assert.equal(context.feedbackSectionHtml({status:'Completed',pickupOfVisitId:'VIS-ORIGINAL'}),'');
 assert.equal(context.feedbackSectionHtml({status:'Completed',pickupTransactionId:'transaction',feedback:{rating:5}}),'');
});
test('failed soft-copy delivery gives the same contact instruction in summary and progress',()=>{
 const q={status:'Completed',pickupStatus:'Ready',deliveryFormat:'digital',digitalDeliveryStatus:'Failed',pickupProgress:{documentStatus:'Ready'}};
 assert.match(context.pickupSummaryHtml(q),/Delivery failed — contact OSS/);
 assert.match(context.visitProgressHtml(q),/Delivery failed — contact OSS/);
 assert.match(source,/q\.digitalDeliveryStatus==='Failed'\?'Delivery failed — contact OSS\.'/);
});
test('pickup summary offers only the next appropriate action',()=>{
 assert.match(context.pickupSummaryHtml({status:'Completed',pickupStatus:'Preparing'}),/In Progress/);
 assert.match(context.pickupSummaryHtml({status:'Completed',pickupStatus:'Preparing'}),/Choose delivery/);
 assert.match(context.pickupSummaryHtml({status:'Completed',pickupStatus:'Ready'}),/Choose delivery/);
 assert.match(context.pickupSummaryHtml({status:'Completed',pickupStatus:'Ready',deliveryFormat:'hard'}),/Join pickup queue/);
 assert.match(context.pickupSummaryHtml({status:'Completed',pickupStatus:'Ready',pickupProgress:{pickup:{status:'Waiting'}}}),/View pickup queue/);
 assert.doesNotMatch(context.pickupSummaryHtml({status:'Serving',pickupOfVisitId:'VIS-ORIGINAL',pickupProgress:{documentStatus:'Ready'}}),/button/);
 assert.match(context.pickupSummaryHtml({status:'Completed',pickupStatus:'Claimed'}),/Released/);
 assert.doesNotMatch(context.pickupSummaryHtml({status:'Completed',pickupStatus:'Claimed'}),/button/);
});
test('a delivery in progress or needing review cannot be changed by the visitor',()=>{
 for(const status of ['Processing','Uncertain']){
  const q={status:'Completed',pickupStatus:'Ready',deliveryFormat:'digital',digitalDeliveryStatus:status,pickupProgress:{documentStatus:'Ready'}};
  assert.doesNotMatch(context.pickupSummaryHtml(q),/Change delivery|Choose delivery/);
  assert.match(context.pickupSummaryHtml(q),status==='Processing'?/in progress/:/needs review/);
 }
});
test('a sent soft copy is described as sent rather than confirmed fulfillment',()=>{
 const q={status:'Completed',pickupStatus:'Ready',deliveryFormat:'digital',digitalDeliveryStatus:'Sent',pickupProgress:{documentStatus:'Ready'}};
 assert.match(context.pickupSummaryHtml(q),/Sent by email/);
 assert.doesNotMatch(context.pickupSummaryHtml(q),/Released/);
});
test('joining pickup is disabled when OSS is closed but delivery can still be changed',()=>{
 context.isOfficeHours=()=>false;const html=context.pickupSummaryHtml({status:'Completed',pickupStatus:'Ready',deliveryFormat:'hard'});
 assert.match(html,/disabled aria-describedby="pickupClosedNotice"/);assert.match(html,/Pickup queue is available during OSS office hours/);assert.match(html,/Change delivery/);
 assert.match(context.pickupSummaryHtml({status:'Completed',pickupStatus:'Ready',pickupProgress:{pickup:{status:'Waiting'}}}),/View pickup queue/);
 context.isOfficeHours=()=>true;
});
