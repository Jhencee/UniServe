const {test}=require('node:test'),assert=require('node:assert/strict'),fs=require('node:fs'),vm=require('node:vm'),path=require('node:path');
const source=fs.readFileSync(path.resolve(__dirname,'../../../Super Admin/super-admin.js'),'utf8');
function setup(){
 let mounted='',html='';const content={set innerHTML(value){html=value;},get innerHTML(){return html;}};
 const overview={querySelector:()=>null};
 const c={window:{mountArtaDashboard:scope=>mounted=scope},Date,loadDB:()=>({users:[{role:'ADMIN',active:true,confidentialAccess:true}],activityLog:[]}),document:{getElementById:id=>id==='content'?content:null,querySelector:selector=>selector==='.system-overview'?overview:null},reportDateKey:value=>new Intl.DateTimeFormat('en-CA',{timeZone:'Asia/Manila'}).format(new Date(value)),auditActionLabel:String,inferCategory:()=> 'System',dashboardMetricIcon:()=>'',icon:()=>'',svgLineChart:()=>'<div>Audit activity chart</div>',dashboardChart:(_rows,_type,label)=>'<div>'+label+'</div>',dashboardBarChart:()=>'<div>Security activity</div>',escapeHtml:String};
 vm.createContext(c);vm.runInContext(source.slice(source.indexOf('function renderDashboard() {'),source.indexOf('let reportPeriod =')),c);return {c,content:()=>html,mounted:()=>mounted};
}
test('Super Admin dashboard renders attention, account and security sections without a fabricated health score',()=>{
 const s=setup();s.c.renderDashboard();const html=s.content();
 for(const label of ['Needs attention','Processing deadlines','Active staff accounts','Handles confidential visits','Security and Access','Sign-ins and blocked access'])assert.ok(html.includes(label),label);
 assert.ok(!html.includes('Current deadlines'));
 assert.ok(!html.includes('Health score'));assert.ok(!html.includes('renderSystemHealth'));
});
test('Super Admin dashboard delegates ARTA metrics to the current shared dashboard renderer',()=>{
 const s=setup();s.c.renderDashboard();assert.equal(s.mounted(),'super');assert.ok(s.content().includes('artaPerformanceSlot'));
});
