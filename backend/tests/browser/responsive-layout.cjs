// Run with a headless Chrome CDP endpoint on 9224. Uses isolated API fixtures only.
const fs = require('node:fs');
const path = require('node:path');
const os = require('node:os');
const http = require('node:http');
const assert = require('node:assert/strict');
const root = path.resolve(__dirname, '../../..');
const out = path.join(os.tmpdir(), 'uniserve-browser-checks', 'responsive-checks');
fs.mkdirSync(out, {recursive:true});
const pause = ms => new Promise(resolve => setTimeout(resolve, ms));
const widths = [320,360,390,430,600,768,820,880,881,960,961,980,1024,1250,1280,1399,1440,1920,2560];
const viewports = [...widths.map(width=>({width,height:width<600?844:900})),{width:568,height:320},{width:844,height:390},{width:1024,height:600},{width:640,height:450}];
const settings = {orgName:'Office of Student Services',sessionTimeout:120,maintenanceMode:false,gracePeriodMinutes:15,noShowThresholdMinutes:60,appointmentSlotCapacity:1,allowParallelService:false};
const services = [{key:'good_moral',label:'Good Moral Character',desc:'Request a certification of good moral character.',icon:'cap',requirements:['Student identification card','Completed request form'],walkinRequirements:['Student identification card'],appointmentRequirements:['Student identification card','Completed request form'],active:true}];
const appointments = [{id:'fixture-a',visitId:'VIS-RESPONSIVE',code:'APT-TEST',name:'Responsive Test Visitor',email:'visitor@example.test',type:'Student',service:services[0].label,serviceKey:'good_moral',status:'Requested',date:'2026-11-10',time:'10:00',createdAt:new Date().toISOString(),revision:0,shared:true,attachments:[]}];
const calendar = {revision:0,weekly:Array.from({length:7},(_,i)=>({open:i>0&&i<6,start:'08:00',end:'17:00'})),lunch:{enabled:true,start:'12:00',end:'13:00'},days:{}};
function fixture(url, user) {
  const endpoint = new URL(url).pathname;
  if(endpoint.endsWith('/settings')) return {settings,revision:0};
  if(endpoint.endsWith('/services/good_moral')) return {service:{...services[0],templates:[{name:'Shared request form.pdf',size:2048,type:'application/pdf',dataUrl:'data:application/pdf;base64,JVBERi0xLjQK',visitType:'both'}],examples:[{name:'Completed example.pdf',size:2048,type:'application/pdf',dataUrl:'data:application/pdf;base64,JVBERi0xLjQK',visitType:'appointment'}],arta:{classification:'Simple',processingTime:3,processingUnit:'Working Days',procedures:'Review and certify',fees:'None',personnel:'Service desk'}}};
  if(endpoint.endsWith('/services')) return {services};
  if(endpoint.endsWith('/service-evaluations')) return {services:[{service:'General Service',count:2,quality:3,timeliness:3,courtesy:3,average:3}],responses:[{originalReference:'EVAL-OLD',service:'General Service',quality:5,timeliness:5,courtesy:5,rating:5,comment:'Older response',submittedAt:'2026-12-07T08:30:00Z'},{originalReference:'EVAL-TODAY',service:'General Service',quality:1,timeliness:1,courtesy:1,rating:1,comment:'Current response',submittedAt:'2026-12-08T04:30:00Z'}]};
  if(endpoint.endsWith('/appointments')) return {appointments};
  if(endpoint.endsWith('/calendar')) return {calendar};
  if(endpoint.endsWith('/admins')) return {users:user?[user]:[]};
  if(endpoint.endsWith('/reports')) return {activityLog:[],transactions:[],appointments,queues:[]};
  if(endpoint.endsWith('/service-records')) return {transactions:[],visitorLog:[]};
  if(endpoint.endsWith('/personnel-assignments')) return {transactions:[]};
  if(endpoint.endsWith('/queue')) return {queues:[]};
  if(endpoint.endsWith('/chats')) return {chats:[]};
  if(endpoint.endsWith('/audit')) return {data:[],current_page:1,last_page:1,total:0};
  if(endpoint.endsWith('/realtime/config')) return {enabled:false};
  if(endpoint.endsWith('/arta-dashboard')) return {counts:{total:1,active:1,completed:0,cancelled:0,disapproved:0,myAssigned:1,pendingInProgress:0,pendingExtensions:0,assigned:1,unassigned:0,documentedDelays:0,due_today:0,overdue:0,review_required:0,unavailable:0,completed_within_deadline:0,completed_beyond_deadline:0,activeOriginalBeyond:0},currentCounts:{due_today:0,overdue:0,review_required:0},reliableCompleted:0,onTimeRate:null,services:[],personnel:[],csat:{count:0,average:null,quality:null,timeliness:null,courtesy:null,services:[]}};
  if(endpoint.endsWith('/appointment-offices')) return {offices:['Office of Student Services']};
  if(endpoint.endsWith('/walk-in-capacity')) return {accepting:true};
  return {};
}
async function page(user) {
  const target = await (await fetch('http://127.0.0.1:9224/json/new?about:blank',{method:'PUT'})).json();
  const ws = new WebSocket(target.webSocketDebuggerUrl), pending = new Map(), errors=[];
  let serial=0;
  await new Promise((resolve,reject)=>{ws.onopen=resolve;ws.onerror=reject;});
  const send=(method,params={})=>new Promise((resolve,reject)=>{
    const id=++serial;pending.set(id,{resolve,reject});ws.send(JSON.stringify({id,method,params}));
  });
  ws.onmessage=event=>{
    const message=JSON.parse(event.data);
    if(message.id){const task=pending.get(message.id);pending.delete(message.id);message.error?task?.reject(Error(JSON.stringify(message.error))):task?.resolve(message.result);}
    if(message.method==='Runtime.exceptionThrown') errors.push(message.params.exceptionDetails.exception?.description||message.params.exceptionDetails.text);
    if(message.method==='Fetch.requestPaused') send('Fetch.fulfillRequest',{requestId:message.params.requestId,responseCode:200,responseHeaders:[{name:'Content-Type',value:'application/json'},{name:'Access-Control-Allow-Origin',value:'*'}],body:Buffer.from(JSON.stringify(fixture(message.params.request.url,user))).toString('base64')}).catch(console.error);
  };
  await send('Page.enable');await send('Runtime.enable');
  await send('Fetch.enable',{patterns:[{urlPattern:'*/api/*'}]});
  const db={users:user?[user]:[],services,transactions:[],appointments,chats:[],activityLog:[],queues:[],queueCounters:{},visitorLog:[],visitCounter:0,systemSettings:settings,sampleDataRemovedV2:true};
  await send('Page.addScriptToEvaluateOnNewDocument',{source:`window.UNISERVE_API_BASE='http://127.0.0.1:8765/api';if(!sessionStorage.getItem('responsive-test-init')){localStorage.clear();sessionStorage.clear();localStorage.setItem('ossuniserve_db_v1',${JSON.stringify(JSON.stringify(db))});${user?`sessionStorage.setItem('ossuniserve_session',${JSON.stringify(JSON.stringify({currentUser:user,token:'responsive-fixture'}))});`:''}sessionStorage.setItem('responsive-test-init','1');}`});
  const run=async expression=>{const result=await send('Runtime.evaluate',{expression,awaitPromise:true,returnByValue:true});if(result.exceptionDetails)throw Error(result.exceptionDetails.exception?.description||result.exceptionDetails.text);return result.result.value;};
  return {send,run,errors,
    goto:async url=>{await send('Page.navigate',{url:'http://127.0.0.1:8765'+url});await pause(600);for(let i=0;i<40;i++){if(await run("document.readyState==='complete'"))break;await pause(100);}},
    close:async()=>{await send('Page.close');ws.close();},
    screenshot:async name=>{const result=await send('Page.captureScreenshot',{format:'png',captureBeyondViewport:false});fs.writeFileSync(path.join(out,name+'.png'),Buffer.from(result.data,'base64'));}
  };
}
const geometry=`(()=>{
 const visible=el=>{const r=el.getBoundingClientRect(),s=getComputedStyle(el);return r.width>0&&r.height>0&&s.visibility!=='hidden'&&s.display!=='none'&&!el.closest('[hidden],[aria-hidden="true"],.skip-link,.sidebar:not(.open)')};
 const viewport=document.documentElement.clientWidth;
 const overflow=[...document.querySelectorAll('body *')].filter(visible).filter(el=>{
   const r=el.getBoundingClientRect();
   if(r.right<=viewport+1&&r.left>= -1)return false;
   for(let parent=el.parentElement;parent&&parent!==document.body;parent=parent.parentElement){
     const style=getComputedStyle(parent),bounds=parent.getBoundingClientRect();
     if(/auto|scroll|hidden|clip/.test(style.overflowX)&&(r.right>bounds.right+1||r.left<bounds.left-1))return false;
   }
   return true;
 }).slice(0,12).map(el=>({tag:el.tagName,cls:el.className,right:Math.round(el.getBoundingClientRect().right),width:Math.round(el.getBoundingClientRect().width)}));
 const bar=document.querySelector('.svc-selected-bar'),button=bar?.querySelector('button'),label=bar?.querySelector('.lbl');
 const modal=document.querySelector('#activeModal > .modal'),rect=modal?.getBoundingClientRect();
 const nav=document.querySelector('.landing-nav'),navRect=nav?.getBoundingClientRect(),actions=document.getElementById('navActions'),brand=nav?.querySelector('.brandline');
 const desktopHeaderFits=!navRect?.width||innerWidth<961||(getComputedStyle(document.getElementById('navToggle')).display==='none'&&getComputedStyle(actions).display!=='none'&&Math.abs(actions.getBoundingClientRect().top+actions.getBoundingClientRect().height/2-brand.getBoundingClientRect().top-brand.getBoundingClientRect().height/2)<2);
 return {viewport,scroll:document.documentElement.scrollWidth,overflow,desktopHeaderFits,buttonBesideLabel:!button||button.getBoundingClientRect().left>=label.getBoundingClientRect().right-1,modalFits:!rect||(rect.top>=-1&&rect.bottom<=innerHeight+1)};
})()`;
async function main(){
 const server=http.createServer((req,res)=>{
   const file=path.resolve(root,'.'+decodeURIComponent(new URL(req.url,'http://localhost').pathname));
   if(!file.startsWith(root+path.sep)){res.writeHead(403);return res.end();}
   fs.readFile(file,(error,data)=>{if(error){res.writeHead(404);return res.end();}res.setHeader('Content-Type',({'.html':'text/html','.css':'text/css','.js':'text/javascript','.jpg':'image/jpeg','.png':'image/png'})[path.extname(file)]||'application/octet-stream');res.end(data);});
 });
 await new Promise(resolve=>server.listen(8765,'127.0.0.1',resolve));
 const results=[];
 try{
  for(const portal of ['landing','visitor','admin','super']){
   if(process.argv.some(arg=>arg.startsWith('--portal='))&&!process.argv.includes('--portal='+portal))continue;
   const user=['admin','super'].includes(portal)?{id:'responsive-fixture',username:'fixture',fullName:'Responsive Test Administrator',role:portal==='super'?'SUPER_ADMIN':'ADMIN',active:true,confidentialAccess:true,confidentialApprover:true}:null;
   const p=await page(user);
   try{
    await p.goto(({landing:'/Landing/landing.html',visitor:'/User/user.html',admin:'/Admin/admin.html',super:'/Super%20Admin/superadmin.html'})[portal]);
    const allScreens=({landing:['home','menu','login','queue'],visitor:['home','services','choose','walkin','appointment','lookup','calendar-modal'],admin:['dashboard','queue','appointments','calendar','transactions','logbook','messages','services','reports','feedback','profile','appointment-modal'],super:['dashboard','users','services','reports','settings','activitylog','profile','calendar-modal']})[portal],screenArg=process.argv.find(arg=>arg.startsWith('--screen=')),screens=screenArg?allScreens.filter(screen=>screen===screenArg.slice(9)):allScreens;
    for(const screen of screens){
     if(portal==='landing')await p.run(screen==='menu'?"showScreen('landing');toggleNav()":screen==='login'?"showScreen('loginScreen')":screen==='queue'?"showScreen('landing');openPublicDisplay()":"showScreen('landing')");
     else if(portal==='visitor'){
      await p.run("closeModal();showVisitorHub()");
      if(screen!=='home')await p.run(screen==='calendar-modal'?"UniServeUX.visitorCalendar()":screen==='lookup'?"navigateVisitor('checkvisit')":`navigateVisitor('visit');visitVisitorType='Student';visitSelectedService=findService(loadDB(),'good_moral');${screen==='services'?'':screen==='choose'?'renderVisitChoose()':screen==='walkin'?'renderVisitWalkinForm()':'renderVisitScheduleForm()'}`);
     }else {
      await p.run("closeModal()");
      await p.run(screen==='calendar-modal'?"UniServeUX.visitorCalendar()":screen==='appointment-modal'?"openApptDetail('fixture-a',true)":`navigate('${screen}')`);
     }
     await pause(160);
     if(portal==='admin'&&screen==='feedback'){
      await p.run("const db=loadDB();db.queues=[{id:'fb-old',visitId:'VIS-FB-OLD',number:'Q-OLD',name:'Older feedback visitor',serviceKey:'good_moral',serviceLabel:'Good Moral Character',status:'Completed',completedAt:'2026-12-07T08:20:00Z',feedback:{rating:5,comment:'Older response',submittedAt:'2026-12-07T08:30:00Z'}},{id:'fb-today',visitId:'VIS-FB-TODAY',number:'Q-TODAY',name:'Current feedback visitor',serviceKey:'good_moral',serviceLabel:'Good Moral Character',status:'Completed',completedAt:'2026-12-08T04:20:00Z',feedback:{rating:1,comment:'Current response',submittedAt:'2026-12-08T04:30:00Z'}}];saveDB(db);renderFeedback()");await pause(200);
      assert.ok(await p.run("document.getElementById('feedbackDateRange')?.textContent.trim()==='All dates'&&document.getElementById('feedbackFilterCount')?.hidden&&document.querySelectorAll('.feedback-section input[type=date]').length===0"),'Feedback starts unrestricted with one filter outside the table');
      await p.run("document.querySelector('.feedback-filter-popover').open=true;document.getElementById('feedbackDraftFrom').value='2026-12-08';document.getElementById('feedbackDraftTo').value='2026-12-08';applyFeedbackFilters()");await pause(200);
      assert.equal(await p.run("document.getElementById('feedbackDateRange').textContent.trim()"),'2026-12-08');
      assert.equal(await p.run("document.querySelector('.feedback-summary-cards .stat-card .val').textContent.trim()"),'1');
      assert.ok(await p.run("document.getElementById('feedbackEvaluations').textContent.includes('EVAL-TODAY')&&!document.getElementById('feedbackEvaluations').textContent.includes('EVAL-OLD')"),'Evaluation tables follow the selected Manila date');
      await p.run("document.querySelector('.feedback-filter-popover').open=true;resetFeedbackFilterDraft();applyFeedbackFilters()");await pause(200);
      assert.equal(await p.run("document.getElementById('feedbackDateRange').textContent.trim()"),'All dates');
      assert.equal(await p.run("document.querySelector('.feedback-summary-cards .stat-card .val').textContent.trim()"),'2');
      assert.ok(await p.run("document.getElementById('feedbackEvaluations').textContent.includes('EVAL-TODAY')&&document.getElementById('feedbackEvaluations').textContent.includes('EVAL-OLD')"),'Reset restores all authorized evaluation records');
     }
     if(portal==='admin'&&screen==='services'){
      assert.ok(await p.run("!!document.getElementById('svcManageSearch')&&!!document.querySelector('.svc-manage-row')&&document.querySelector('.svc-manage-info').textContent.includes('0 transactions')"),'Service Catalog keeps the searchable horizontal service list and correctly pluralized transaction count');
      await p.run("document.getElementById('svcManageSearch').value='does not match';document.getElementById('svcManageSearch').dispatchEvent(new Event('input',{bubbles:true}))");
      assert.ok(await p.run("!document.querySelector('.svc-manage-row')&&document.querySelector('.service-catalog-empty').textContent.includes('No matching services')"),'Service Catalog search filters rows and shows the empty result');
      await p.run("document.getElementById('svcManageSearch').value='';document.getElementById('svcManageSearch').dispatchEvent(new Event('input',{bubbles:true}))");
      await p.send('Emulation.setDeviceMetricsOverride',{width:1280,height:900,deviceScaleFactor:1,mobile:false});await pause(120);
      if(process.argv.includes('--screenshots')){await p.screenshot('admin-service-catalog-desktop');await p.run("setTheme('dark')");await pause(120);await p.screenshot('admin-service-catalog-desktop-dark');await p.run("setTheme('light')");}
      await p.run("document.querySelector('.svc-manage-actions button').click()");await pause(250);
      assert.ok(await p.run("!!document.getElementById('serviceEditorForm')&&!document.getElementById('activeModal')&&['Service Information','Service Requirements','Service Attachments','Processing Requirements'].every(label=>document.getElementById('content').textContent.includes(label))"),'Service editing opens the dedicated, sectioned editor instead of a modal');
      assert.ok(await p.run("document.querySelectorAll('#svcTplList .service-file-visit-options input[type=checkbox]:checked').length===2&&document.querySelectorAll('#svcExampleList .service-file-visit-options input[type=checkbox]:checked').length===1"),'Attachment availability checkboxes reflect the saved both/appointment selections');
      await p.run("document.querySelector('.service-file-visit-options input[value=walkin]').click()");
      assert.equal(await p.run("document.querySelectorAll('#svcTplList .service-file-visit-options input[type=checkbox]:checked').length"),1,'Attachment visit type can be narrowed to one visit mode');
      assert.ok(await p.run("document.querySelector('#svcTplList .service-file-visit-options input[value=appointment]').checked"),'Appointment availability remains selected after narrowing');
      await p.send('Emulation.setDeviceMetricsOverride',{width:390,height:844,deviceScaleFactor:3,mobile:true});await pause(120);
      assert.ok(await p.run("document.documentElement.scrollWidth<=innerWidth+1&&document.querySelector('.service-editor-actions')"),'Service editor fits the mobile viewport');
      if(process.argv.includes('--screenshots')){await p.screenshot('admin-service-editor-mobile');await p.run("setTheme('dark')");await pause(120);await p.screenshot('admin-service-editor-mobile-dark');await p.run("setTheme('light')");}
     }
     if(portal==='super'&&screen==='services'){
      assert.ok(await p.run("!!document.querySelector('.arta-service-row')&&document.querySelector('.arta-service-summary').textContent.includes('Good Moral Character')&&document.querySelector('.arta-service-row .arta-edit-action')&&document.querySelectorAll('.arta-service-row button').length===2"),'Super Admin Service Standards keeps its horizontal row and edit-only permissions');
      const standardsWidth=await p.run('innerWidth');if(process.argv.includes('--screenshots')&&[390,1280].includes(standardsWidth)){await p.screenshot(`super-service-standards-${standardsWidth}-light`);await p.run("setTheme('dark')");await pause(160);await p.screenshot(`super-service-standards-${standardsWidth}-dark`);await p.run("setTheme('light')");}
     }
     if(portal==='visitor'&&screen==='appointment'){
      assert.ok(await p.run("document.querySelector('.appointment-upload-button.service-file-add')?.textContent.includes('Add file')"),'Visitor appointment requirements use the shared Add file control');
      await p.run("scheduleAttachments.push({name:'Requirement.pdf',size:2048,type:'application/pdf',requirement:serviceRequirements(visitSelectedService,'appointment')[0],dataUrl:'data:application/pdf;base64,JVBERi0xLjQK'});updateScheduleAttachUI()");
      assert.ok(await p.run("document.querySelector('.attach-remove')?.innerHTML.includes('M3 6h18')&&document.querySelector('.attach-remove').getAttribute('aria-label')==='Remove Requirement.pdf'"),'Visitor attachment removal is accessible and uses the trash action');
     }
     for(const {width,height} of viewports){
      await p.send('Emulation.setDeviceMetricsOverride',{width,height,deviceScaleFactor:width<600?3:1,mobile:width<600});await pause(35);
      const result=await p.run(geometry);results.push({portal,screen,width,height,...result});
     if(process.argv.includes('--screenshots')&&height>600&&[390,820,980,1280].includes(width)&&['home','appointment','walkin','queue','dashboard','settings','reports'].includes(screen)){await pause(250);await p.screenshot(`${portal}-${screen}-${width}`);}
     if(process.argv.includes('--screenshots')&&portal==='admin'&&screen==='feedback'&&[390,1280].includes(width)){await pause(180);await p.run("window.scrollTo(0,0)");await p.screenshot(`admin-feedback-${width}-light`);await p.run("setTheme('dark')");await pause(180);await p.screenshot(`admin-feedback-${width}-dark`);await p.run("setTheme('light');document.querySelector('.feedback-filter-popover').open=true");await pause(120);const panel=await p.run("(()=>{const r=document.querySelector('.feedback-filter-popover .staff-filter-panel').getBoundingClientRect();return {top:r.top,left:r.left,right:r.right,bottom:r.bottom,viewport:innerWidth,height:innerHeight};})()");assert.ok(panel.top>=0&&panel.left>=0&&panel.right<=panel.viewport+1&&panel.bottom<=panel.height+1,`Feedback filter popover fits at ${width}px`);await p.screenshot(`admin-feedback-filter-${width}-light`);await p.run("setTheme('dark')");await pause(160);await p.screenshot(`admin-feedback-filter-${width}-dark`);await p.run("setTheme('light');document.querySelector('.feedback-filter-popover').open=false");}
     if(process.argv.includes('--screenshots')&&portal!=='landing'&&screen==='dashboard'&&[390,1280].includes(width)){await pause(700);await p.run(`document.querySelector('${portal==='admin'?'.admin-office-insights':'#artaDashboard'}')?.scrollIntoView({block:'start'})`);await pause(250);await p.screenshot(`${portal}-service-performance-${width}-light`);await p.run("setTheme('dark')");await pause(220);await p.screenshot(`${portal}-service-performance-${width}-dark`);await p.run("setTheme('light');window.scrollTo(0,0)");}
     if(process.argv.includes('--screenshots')&&portal==='admin'&&screen==='dashboard'&&width===1280){await pause(400);await p.run("document.getElementById('adminServiceQualityGrid')?.scrollIntoView({block:'start'})");await pause(250);assert.ok(await p.run("(()=>{const a=document.querySelector('.admin-feedback-card')?.getBoundingClientRect(),b=document.querySelector('.admin-rating-trend-card')?.getBoundingClientRect();return !!a&&!!b&&Math.abs(a.top-b.top)<2&&a.left<b.left;})()"),'Visitor Feedback and Rating Trend render beside one another');await p.screenshot('admin-processing-quality-desktop-light');await p.run("setTheme('dark')");await pause(220);await p.screenshot('admin-processing-quality-desktop-dark');await p.run("setTheme('light');window.scrollTo(0,0)");}
     }
    }
    if(portal==='landing'){
     // Model the initial 980px layout viewport exposed by a phone's Desktop site mode.
     await p.send('Page.addScriptToEvaluateOnNewDocument',{source:"Object.defineProperty(window,'innerWidth',{configurable:true,value:980});document.addEventListener('DOMContentLoaded',()=>{delete window.innerWidth;},{once:true});"});
     await p.send('Emulation.setTouchEmulationEnabled',{enabled:true,maxTouchPoints:5});
     await p.send('Emulation.setDeviceMetricsOverride',{width:393,height:852,deviceScaleFactor:3,mobile:true});
     await p.goto('/Landing/landing.html');await pause(300);
     assert.equal(await p.run("document.querySelector('meta[name=viewport]').content"),'width=1440');
     assert.equal(await p.run("document.documentElement.clientWidth"),1440);
     assert.equal(await p.run("getComputedStyle(document.querySelector('.brand-title')).fontSize"),'18.4px');
     const logoWidth=await p.run("document.querySelector('#crestSlotA img').getBoundingClientRect().width");
     assert.ok(logoWidth>=32&&logoWidth<=64,'Desktop-site logo remains visible and balanced');
     assert.equal(await p.run("getComputedStyle(document.getElementById('navToggle')).display"),'none');
     assert.equal(await p.run("getComputedStyle(document.querySelector('.nav-link')).fontSize"),'13.12px');
     if(process.argv.includes('--screenshots'))await p.screenshot('landing-phone-exact-desktop');
    }
    if(user){
     await p.run('closeModal()');
     await p.run(`navigate('${portal==='admin'?'transactions':'reports'}')`);await pause(300);
     await p.send('Page.reload');await pause(900);
     assert.equal(await p.run('state_view'),portal==='admin'?'transactions':'reports',`${portal} returns to the selected page after reload`);
     await p.run("window.dispatchEvent(new CustomEvent('uniserve:changed',{detail:{resource:'settings'}}))");await pause(500);
     assert.equal(await p.run('state_view'),portal==='admin'?'transactions':'reports',`${portal} stays on the selected page after a background update`);
     for(const width of [320,820]){
      await p.send('Emulation.setDeviceMetricsOverride',{width,height:844,deviceScaleFactor:1,mobile:true});await pause(250);
      await p.run("document.querySelector('.menu-btn').click()");await pause(250);
      assert.ok(await p.run("document.querySelector('.sidebar').classList.contains('open')&&!document.querySelector('.mobile-drawer-backdrop').hidden"),`${portal} drawer opens at ${width}`);
      await p.run("document.dispatchEvent(new KeyboardEvent('keydown',{key:'Escape',bubbles:true}))");await pause(250);
      assert.ok(await p.run("!document.querySelector('.sidebar').classList.contains('open')&&document.querySelector('.mobile-drawer-backdrop').hidden"),`${portal} drawer closes at ${width}`);
     }
    }
    assert.deepEqual(p.errors,[],`${portal} JavaScript errors`);
   }finally{await p.close();}
  }
 }finally{await new Promise(resolve=>server.close(resolve));}
 const failures=results.filter(result=>result.scroll>result.viewport+1||result.overflow.length||!result.buttonBesideLabel||!result.modalFits||!result.desktopHeaderFits);
 fs.writeFileSync(path.join(out,'results.json'),JSON.stringify({checks:results.length,failures,results},null,2));
 console.log(JSON.stringify({checks:results.length,failures:failures.map(({portal,screen,width,height,scroll,overflow,buttonBesideLabel,modalFits})=>({portal,screen,width,height,scroll,overflow,buttonBesideLabel,modalFits}))},null,2));
 if(!process.argv.includes('--audit'))assert.equal(failures.length,0,`Responsive layout failures; see ${path.join(out,'results.json')}`);
}
main().catch(error=>{console.error(error);process.exitCode=1;});
