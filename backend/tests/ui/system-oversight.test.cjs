const {test}=require('node:test');
const {realUniServeUX}=require('./support/ux.cjs');
const assert=require('node:assert/strict');
const fs=require('node:fs'),path=require('node:path'),vm=require('node:vm');
function setup(request=async()=>({})) {
  const elements=new Map();
  const element=()=>({innerHTML:'',isConnected:true,querySelectorAll:()=>[],addEventListener(){}});
  let modal;const errors=[];const context={state_view:'systemhealth',currentUser:{id:'super'},closeModal(){},openModal:(title,body,buttons)=>modal={title,body,buttons},
    escapeHtml:value=>String(value).replaceAll('&','&amp;').replaceAll('<','&lt;').replaceAll('>','&gt;').replaceAll('"','&quot;'),
    icon:()=>'<svg aria-hidden="true"></svg>',
    document:{getElementById(id){if(!elements.has(id))elements.set(id,element());return elements.get(id);}},
    window:{UniServeRealtime:{connected:false}},UniServeUX:realUniServeUX({request}),AbortSignal,Date,URL,
    toast(){},setTimeout,clearTimeout};
  vm.createContext(context);
  vm.runInContext(fs.readFileSync(path.resolve(__dirname,'../../../Super Admin/system-oversight.js'),'utf8'),context);
  const originalError=context.oversightError;context.oversightError=(target,error,retry)=>{errors.push(error);originalError(target,error,retry);};
  return {context,elements,errors,get modal(){return modal;}};
}
function fixture() {
  return {checkedAt:new Date().toISOString(),security:{failedOrDenied24h:2,structuralIssues:0,auditCheck:'Structural check only'},
    accounts:[{id:'admin',name:'<script>bad()</script>',role:'ADMIN',active:true,confidentialAccess:true,headAdmin:false,lastSignIn:null,reviewInactive:false}],changes:[],
    configuration:{maintenance:false,sessionMinutes:30},
    health:{api:{state:'responding',detail:'API responds'},database:{state:'responding',detail:'Queries completed'},scheduler:{state:'unverified',detail:'No heartbeat'},worker:{state:'unverified',detail:'No heartbeat'},mail:{state:'configured',detail:'Not delivery proof',failed:0,lastSent:null},queue:{pending:0,failed:0},realtime:{state:'configured',detail:'Configured only'}},
    backups:{latest:null,scheduled:false}};
}
test('access review displays server-backed staff status and access review controls',async()=>{
  const s=setup(async()=>fixture());await s.context.renderAccessReview();
  const html=s.elements.get('oversightPageBody').innerHTML;
  assert.ok(html.includes('Staff member'),html+' '+String(s.errors[0]?.stack||s.errors[0]));assert.ok(html.includes('Admin'),html);assert.ok(html.includes('Active'),html);
  assert.ok(html.includes('View details'));assert.ok(html.includes('Checked'));
});
test('access review does not infer inactivity when server has no sign-in record',async()=>{
  const s=setup(async()=>fixture());await s.context.renderAccessReview();
  s.context.openAccessReviewDetails('admin',fixture().accounts);
  assert.ok(s.modal.body.includes('No sign-in recorded'));assert.ok(!s.modal.body.includes('over 90 days ago'));
});
test('access review escapes staff names and does not invent inactivity for missing signins',async()=>{
  const s=setup(async()=>fixture());s.context.state_view='accessreview';await s.context.renderAccessReview();
  const html=s.elements.get('oversightPageBody').innerHTML;
  assert.ok(html.includes('&lt;script&gt;'),html+' '+String(s.errors[0]?.stack||s.errors[0]));assert.ok(!html.includes('<script>'));
  assert.ok(html.includes('View details'));assert.ok(!html.includes('Needs review</td>'));
});
test('unavailable access-review data shows retry guidance rather than cached staff data',async()=>{
  const s=setup(async()=>{throw Object.assign(Error('Not found'),{status:404});});
  await s.context.renderAccessReview();
  assert.ok(s.elements.get('oversightPageBody').innerHTML.includes('Server oversight information is unavailable'));
  assert.ok(s.elements.get('oversightPageBody').innerHTML.includes('Retry'));
});
test('server guidance follows the connected address without assuming localhost',()=>{
  const s=setup();
  s.context.location={href:'https://oss.uniserve.vercel.app/portal'};
  assert.equal(s.context.oversightServerLocation(),'your hosting dashboard');
  s.context.UniServeConfig={apiBase:'/api'};
  assert.equal(s.context.oversightServerLocation(),'your hosting dashboard');
  s.context.UniServeConfig={apiBase:'http://127.0.0.1:8000/api'};
  assert.equal(s.context.oversightServerLocation(),'your local server configuration');
  s.context.UniServeConfig={apiBase:'https://uniserve.wasmer.app/api'};
  assert.equal(s.context.oversightServerLocation(),'your hosting dashboard');
});

test('server alerts preserve security and recovery priorities',()=>{
  const s=setup();const alerts=s.context.oversightAlerts(fixture());
  assert.equal(alerts[0].page,'activitylog');assert.equal(alerts.at(-1).page,'backup');
  assert.ok(!alerts.some(a=>a.page==='accessreview'));
});
test('late access-review response does not overwrite a newer access-review render',async()=>{
  const resolvers=[];const s=setup(()=>new Promise(resolve=>resolvers.push(resolve)));
  const first=s.context.renderAccessReview();
  const second=s.context.renderAccessReview();
  resolvers.forEach(resolve=>resolve(fixture()));await Promise.all([first,second]);
  assert.ok(s.elements.get('oversightPageBody').innerHTML.includes('Staff member'),s.elements.get('oversightPageBody').innerHTML);
  assert.ok(!s.elements.get('oversightPageBody').innerHTML.includes('Loading server information'));
});
