const {test}=require('node:test');
const assert=require('node:assert/strict');
const fs=require('node:fs');
const vm=require('node:vm');
const path=require('node:path');
const source=fs.readFileSync(path.resolve(__dirname,'../../../Admin/admin.js'),'utf8');
test('transfer form submits the reason, type, and current revision with the existing queue action',async()=>{
 let modal,request;const q={id:'Q1',serviceKey:'one',transferRevision:2};
 const fields={mTransferSvc:{value:'two'},mTransferReason:{value:'Correct requested service'},mTransferType:{value:'correction'}};
 const c={loadDB:()=>({queues:[q],services:[{key:'one',label:'One'},{key:'two',label:'Two'}]}),openModal:(title,html,buttons)=>{modal={html,buttons}},queueRef:()=>q.id,escapeHtml:String,document:{getElementById:id=>fields[id]},closeModal:()=>{},renderQueueDashboard:async()=>{},toast:()=>{},UniServeUX:{request:async(...args)=>{request=args}}};
 vm.createContext(c);vm.runInContext(source.slice(source.indexOf('function openTransferModal('),source.indexOf('function openQueueVisitDetail(')),c);c.openTransferModal('Q1');await modal.buttons[1].action();
 assert.equal(request[0],'/queue/Q1');assert.equal(request[2].transferReason,'Correct requested service');assert.equal(request[2].transferType,'correction');assert.equal(request[2].transferRevision,2);assert.equal(request[2].status,'Waiting');
});
