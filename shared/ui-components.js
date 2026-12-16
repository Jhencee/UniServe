(function(root) {
  'use strict';
  const API=(globalThis.UniServeConfig?.apiBase||'http://127.0.0.1:8000/api');
  const esc=value=>String(value ?? '').replace(/[&<>"']/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
  root.reasonSelectHtml=function(id,options,max=500){
    return `<div class="field"><label for="${id}">Reason</label><select id="${id}" onchange="toggleReasonOther(this)"><option value="">Select a reason</option>${options.map(option=>`<option>${esc(option)}</option>`).join('')}<option>Other</option></select></div><div class="field" id="${id}OtherField" hidden><label for="${id}Other">Other reason</label><textarea id="${id}Other" minlength="5" maxlength="${max}" placeholder="Please specify the reason."></textarea></div>`;
  };
  root.toggleReasonOther=function(select){const field=document.getElementById(select.id+'OtherField');field.hidden=select.value!=='Other';if(!field.hidden)field.querySelector('textarea').focus();};
  root.readSelectedReason=function(id){
    const choice=document.getElementById(id).value;
    if(!choice)throw Error('Select a reason.');
    if(choice!=='Other')return choice;
    const text=document.getElementById(id+'Other').value.trim();
    if(text.length<5)throw Error('Explain the other reason with at least 5 characters.');
    return text;
  };
  root.flowServiceHistory=function(history){
    if(!history?.length)return '';
    const date=value=>{const d=value?new Date(value):null;return !d||Number.isNaN(d.getTime())?'Not recorded':d.toLocaleString('en-US',{timeZone:'Asia/Manila',month:'short',day:'numeric',year:'numeric',hour:'numeric',minute:'2-digit'});};
    return '<section class="card card-pad flow-history"><h3>Service history</h3>'+history.map(step=>`<article class="flow-history-item"><div class="flow-history-heading"><h4>${esc(step.serviceLabel)}</h4><span class="flow-history-status">${esc(step.outcome)}</span></div>${step.adminName?'<p class="flow-history-staff">Handled by '+esc(step.adminName)+'</p>':''}<div class="flow-history-dates"><span><b>Started</b> ${esc(step.servingAt||step.calledAt?date(step.servingAt||step.calledAt):'Not started')}</span><span><b>Ended</b> ${esc(date(step.endedAt))}</span></div></article>`).join('')+'</section>';
  };
  const session=()=>{try{return JSON.parse(sessionStorage.getItem('ossuniserve_session')||'{}');}catch(_){return {};}};
  let connectionManager;
  function spinner(label='Loading',size=16){return `<span class="ux-spinner" role="status" aria-label="${esc(label)}" style="--ux-spinner-size:${Number(size)||16}px"><span aria-hidden="true"></span></span>`;}
  function loadingStatus(label='Loading',size=16){return `<span class="ux-loading-status" role="status">${spinner(label,size)}<span>${esc(label)}</span></span>`;}
  function tableSkeleton(columns=4,rows=5){
    const widths=['72%','46%','86%','58%','68%'];
    return Array.from({length:Math.max(1,Math.min(5,Number(rows)||5))},(_,row)=>`<tr class="ux-table-skeleton-row" aria-hidden="true">${Array.from({length:Math.max(1,Number(columns)||1)},(_,col)=>`<td><span class="ux-skeleton-bar" style="--ux-skeleton-width:${widths[(row+col)%widths.length]}"></span></td>`).join('')}</tr>`).join('');
  }
  function setButtonLoading(button,label='Processing…'){
    if(!button)return()=>{};
    if(button.dataset.uxLoading==='true')return()=>{};
    const html=button.innerHTML,width=button.getBoundingClientRect().width;
    button.dataset.uxLoading='true';button.dataset.uxOriginalHtml=html;button.dataset.uxOriginalWidth=String(width||0);
    button.style.minWidth=width?`${width}px`:'';button.disabled=true;button.setAttribute('aria-busy','true');
    button.innerHTML=`${spinner(label,14)}<span>${esc(label)}</span>`;
    return()=>{if(!button.isConnected)return;button.innerHTML=button.dataset.uxOriginalHtml||html;button.style.minWidth='';button.disabled=false;button.removeAttribute('aria-busy');delete button.dataset.uxLoading;delete button.dataset.uxOriginalHtml;delete button.dataset.uxOriginalWidth;};
  }
  async function runButtonAction(button,label,operation){
    if(!button||button.disabled||button.dataset.uxLoading==='true')return;
    const restore=setButtonLoading(button,label||'Processing…');
    try{return await operation();}finally{if(button.isConnected)restore();}
  }
  function ensureConnectionManager(){
    if(connectionManager||typeof document==='undefined')return connectionManager;
    let kind='',attempts=0,retryTimer=0,probePromise=null,autoGeneration=0;
    const copy={offline:['No internet connection','Check your internet connection and try again.','wifi-off'],unavailable:['Unable to connect','UniServe is temporarily unavailable. Please try again.','server'],timeout:['Unable to connect','UniServe is temporarily unavailable. Please try again.','server'],server:['Server error','UniServe could not complete this request. Please try again.','server']};
    const icon=name=>name==='wifi-off'?'<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M2 8.8a15 15 0 0 1 5.3-3.2M9.8 4.4A15 15 0 0 1 22 8.8M5 12a10 10 0 0 1 4.1-2.4M14.8 9.9A10 10 0 0 1 19 12M8.5 15.5a5 5 0 0 1 7 0M12 20h.01M2 2l20 20"/></svg>':'<svg viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="4" width="18" height="6" rx="1.5"/><rect x="3" y="14" width="18" height="6" rx="1.5"/><path d="M7 7h.01M7 17h.01M11 7h6M11 17h6"/></svg>';
    function paint(retrying=false){
      let node=document.getElementById('uxConnectionNotice');
      if(!kind){node?.remove();return;}
      if(!node){node=document.createElement('section');node.id='uxConnectionNotice';node.className='ux-connection-notice';node.setAttribute('role','status');node.setAttribute('aria-live','polite');document.body.appendChild(node);}
      node.className=`ux-connection-notice${retrying?' is-retrying':''}`;
      const [title,description,iconName]=copy[kind]||copy.unavailable;
      node.innerHTML=retrying?`<div class="ux-connection-loading">${spinner('Connecting to UniServe',30)}<strong>Reconnecting…</strong><span>Connecting to UniServe…</span></div>`:`<span class="ux-connection-mark" aria-hidden="true"></span><div class="ux-connection-copy"><strong>${esc(title)}</strong><span>${esc(description)}</span></div><button type="button" class="ux-connection-retry" onclick="UniServeUX.retryConnection()" aria-label="Try again">Retry</button>`;
    }
    function clear(){if(!kind)return;kind='';attempts=0;autoGeneration++;clearTimeout(retryTimer);retryTimer=0;paint();root.dispatchEvent(new CustomEvent('uniserve:connection-restored'));}
    function failed(next){kind=next;paint(false);}
    async function probe(){
      if(probePromise)return probePromise;
      if(root.navigator?.onLine===false){failed('offline');return false;}
      probePromise=(async()=>{try{
        const response=await root.fetch(API+'/settings',{method:'GET',headers:{Accept:'application/json'},cache:'no-store',signal:AbortSignal.timeout(8000)});
        if(response.status>=500||response.status===404){failed('server');return false;}
        clear();return true;
      }catch(error){failed(error?.name==='TimeoutError'?'timeout':'unavailable');return false;}finally{probePromise=null;}})();
      return probePromise;
    }
    function retryConnection(automatic=false){
      if(probePromise)return probePromise;
      const generation=++autoGeneration;attempts=0;
      const run=async()=>{
        if(generation!==autoGeneration)return false;
        if(root.navigator?.onLine===false){failed('offline');return false;}
        attempts++;paint(true);
        const okay=await probe();if(okay)return true;
        if(attempts<3){await new Promise(resolve=>{retryTimer=setTimeout(resolve,attempts*1200);});return run();}
        paint(false);return false;
      };
      if(!automatic)kind=kind||'unavailable';
      return run();
    }
    function onFailure(error){
      if(root.navigator?.onLine===false){failed('offline');return;}
      if(error?.name==='AbortError')return;
      if(error?.name==='TimeoutError'){failed('timeout');}
      else if(error instanceof TypeError){failed('unavailable');}
      else if(error?.status===502||error?.status===503||error?.status===504){failed('unavailable');}
      else if(error?.status>=500){failed('server');return;}
      else return;
      if(!probePromise&&attempts===0)retryConnection(true);
    }
    root.addEventListener('offline',()=>{autoGeneration++;clearTimeout(retryTimer);failed('offline');});
    root.addEventListener('online',()=>{if(kind){kind='unavailable';paint(true);retryConnection(true);}});
    if(root.navigator?.onLine===false)failed('offline');
    connectionManager={retryConnection,onFailure,clear,getState:()=>kind};
    if(!root.fetch.__uniserveConnectionAware){
      const originalFetch=root.fetch.bind(root),apiBase=new URL(API,root.location?.href||'http://localhost/');
      const awareFetch=async function(input,init){
        let apiRequest=false;
        try{const raw=typeof input==='string'?input:input?.url||String(input),url=new URL(raw,root.location?.href||apiBase.href);apiRequest=url.origin===apiBase.origin&&(url.pathname===apiBase.pathname||url.pathname.startsWith(apiBase.pathname.replace(/\/$/,'')+'/'));}catch(_){}
        try{const response=await originalFetch(input,init);if(apiRequest){if(response.ok||response.status<500&&response.status!==404)connectionManager?.clear();else{const error=Error('API request failed.');error.status=response.status;connectionManager?.onFailure(error);}}return response;}
        catch(error){if(apiRequest)connectionManager?.onFailure(error);throw error;}
      };
      awareFetch.__uniserveConnectionAware=true;root.fetch=awareFetch;
    }
    return connectionManager;
  }
  async function request(path,method='GET',body,options={}) {
    const manager=ensureConnectionManager();
    try{
      const response=await fetch(API+path,{method,headers:{Accept:'application/json','Content-Type':'application/json',Authorization:'Bearer '+(session().token||'')},...(body?{body:JSON.stringify(body)}:{}),signal:options.signal||AbortSignal.timeout(15000)});
      const result=await response.json().catch(()=>({}));
      if(!response.ok){const error=Error(Object.values(result.errors||{}).flat().join(' ')||result.message||'Please try again.');error.status=response.status;manager?.onFailure(error);throw error;}
      manager?.clear();
      return result;
    }catch(error){manager?.onFailure(error);throw error;}
  }
  function appointmentTime(value) {
    const m=/^(\d{1,2}):(\d{2})\s*(AM|PM)?$/i.exec(value||''); if(!m)return null;
    let h=Number(m[1]); if(m[3])h=h%12+(/PM/i.test(m[3])?12:0);return String(h).padStart(2,'0')+':'+m[2];
  }
  function timeLabel(value) {
    const time=appointmentTime(value);if(!time)return value||'';
    const [hour,minute]=time.split(':');const h=Number(hour);
    return `${h%12||12}:${minute} ${h>=12?'PM':'AM'}`;
  }
  function conflict(appt) {
    if(!appt.date || ['Cancelled','Declined','No-show','Completed','Checked-in','Unfinished'].includes(appt.status))return '';
    const time=appointmentTime(appt.time);if(!time)return '';
    const availability=OfficeCalendar.at(appt.date,time);
    return availability.open?'':availability.reason;
  }
  let preferredTarget='', month='',calendarPopoverActive=false,calendarTrigger=null,bookingDates={};
  // Appointment booking calendar: ask the server which dates are full or not taking requests, so they cannot be chosen.
  // The server still re-checks availability when the request is submitted.
  const BOOKING_BLOCKED={full:'Fully booked',paused:'Not taking requests',unavailable:'Unavailable'};
  async function loadBookingDates(){
    bookingDates={};
    if(preferredTarget!=='bkDate'||!month)return;
    const [y,m]=month.split('-').map(Number),days=new Date(Date.UTC(y,m,0)).getUTCDate();
    const serviceKey=typeof visitSelectedService!=='undefined'&&visitSelectedService?.key?visitSelectedService.key:'';
    try{
      const response=await fetch(API+'/appointment-dates?'+new URLSearchParams({from:month+'-01',days:String(days),serviceKey}),{headers:{Accept:'application/json'},cache:'no-store',signal:AbortSignal.timeout(15000)});
      if(response.ok)bookingDates=(await response.json()).dates||{};
    }catch(_){bookingDates={};}
  }
  function dismissCalendarPopover(restoreFocus=false){const popover=document.getElementById('uxCalendarPopover');popover?.remove();calendarPopoverActive=false;calendarTrigger?.setAttribute('aria-expanded','false');if(restoreFocus&&calendarTrigger?.isConnected)calendarTrigger.focus();calendarTrigger=null;}
  function positionCalendarPopover(popover){const rect=calendarTrigger?.getBoundingClientRect(),width=Math.min(460,window.innerWidth-24);popover.style.width=width+'px';popover.style.left=Math.max(12,Math.min((rect?.left||12),window.innerWidth-width-12))+'px';const height=popover.getBoundingClientRect().height,below=(rect?.bottom||12)+8;popover.style.top=(below+height<=window.innerHeight-12?below:Math.max(12,(rect?.top||height+20)-height-8))+'px';}
  async function visitorCalendar(target) {
    preferredTarget=target||''; month=OfficeCalendar.parts().date.slice(0,7);
    if(!await OfficeCalendar.refresh()) {root.toast('Cannot load office availability. Please try again.','err');return;}
    const active=document.getElementById('activeModal'),targetInput=preferredTarget&&document.getElementById(preferredTarget);
    calendarPopoverActive=!!(active&&targetInput&&active.contains(targetInput));
    if(calendarPopoverActive){calendarTrigger=targetInput.closest('.field')?.querySelector('button')||targetInput;calendarTrigger.setAttribute('aria-haspopup','dialog');calendarTrigger.setAttribute('aria-expanded','true');}
    await loadBookingDates();paintVisitorCalendar();
  }
  function paintVisitorCalendar() {
    const cfg=OfficeCalendar.get(),today=OfficeCalendar.parts().date,first=new Date(month+'-01T12:00:00Z');
    const count=new Date(first.getUTCFullYear(),first.getUTCMonth()+1,0).getDate();
    const body=`<div class="ux-calendar-toolbar"><button class="btn btn-ghost btn-sm" aria-label="Previous month" onclick="UniServeUX.calendarMove(-1)">&lsaquo;</button><h3>${first.toLocaleDateString('en-PH',{month:'long',year:'numeric',timeZone:'UTC'})}</h3><button class="btn btn-ghost btn-sm" aria-label="Next month" onclick="UniServeUX.calendarMove(1)">&rsaquo;</button></div>
      <div class="ux-calendar-legend"><span class="open">Available</span><span class="closed">Closed</span><span class="holiday">Holiday</span><span class="special">Special hours</span>${preferredTarget==='bkDate'?'<span class="booked">Fully booked</span>':''}</div>
      <div class="ux-calendar-grid">${['Sun','Mon','Tue','Wed','Thu','Fri','Sat'].map(n=>`<span>${n}</span>`).join('')}${'<span></span>'.repeat(first.getUTCDay())}${Array.from({length:count},(_,i)=>{
        const date=month+'-'+String(i+1).padStart(2,'0'),day=OfficeCalendar.day(date,cfg),ranges=OfficeCalendar.intervals(date,cfg);
        const blocked=date>=today&&ranges.length>0&&BOOKING_BLOCKED[bookingDates[date]];
        const available=date>=today && ranges.length>0 && !blocked;
        const name=blocked||day.name||(!day.open?'Closed':day.type==='special'?'Special hours':'Open');
        const type=day.type==='holiday'?'holiday':!day.open?'closed':day.type==='special'?'special':'open';
        return `<button type="button" class="ux-calendar-day ${type} ${blocked?'booked':''} ${date<today?'past':''} ${date===today?'today':''}" ${available?'':'disabled'} title="${esc(name)}${date<today?' (past date)':''}" aria-label="${date}, ${esc(name)}${available?'':' (unavailable)'}" ${date===today?'aria-current="date"':''} onclick="UniServeUX.calendarSelect('${date}')"><span class="ux-calendar-number">${i+1}</span><small>${esc(blocked||day.name||(day.type==='holiday'?'Holiday':!day.open?'Closed':day.type==='special'?'Special hours':''))}</small><span class="ux-calendar-dot" aria-hidden="true"></span></button>`;
      }).join('')}</div><p class="ux-calendar-note" id="visitorCalendarDetails" role="status">${preferredTarget?'Select a date to see available times. OSS will confirm your appointment.':''}${cfg.lunch.enabled?' Lunch: '+esc(OfficeCalendar.clock(cfg.lunch.start))+' &ndash; '+esc(OfficeCalendar.clock(cfg.lunch.end))+'.':''}</p>`;
    if(calendarPopoverActive){
      let popover=document.getElementById('uxCalendarPopover');if(!popover){popover=document.createElement('div');popover.id='uxCalendarPopover';popover.className='office-calendar-modal ux-calendar-popover';popover.setAttribute('role','dialog');popover.setAttribute('aria-label','Office availability');document.getElementById('activeModal')?.appendChild(popover);}
      popover.innerHTML=body;positionCalendarPopover(popover);
    }else{root.openModal('Office availability',body,[]);document.querySelector('#activeModal .modal')?.classList.add('office-calendar-modal');}
  }
  function calendarMove(delta) {const date=new Date(month+'-01T12:00:00Z');date.setUTCMonth(date.getUTCMonth()+delta);month=date.toISOString().slice(0,7);loadBookingDates().then(paintVisitorCalendar);}
  function calendarSelect(date) {
    const ranges=OfficeCalendar.intervals(date);if(date<OfficeCalendar.parts().date||!ranges.length||BOOKING_BLOCKED[bookingDates[date]])return;
    const label=ranges.map(([a,b])=>OfficeCalendar.clock(a)+' – '+OfficeCalendar.clock(b)).join(' and ');
    const readableDate=new Date(date+'T12:00:00Z').toLocaleDateString('en-PH',{weekday:'long',month:'long',day:'numeric',year:'numeric',timeZone:'Asia/Manila'});
    const note=document.getElementById('visitorCalendarDetails');
    note.innerHTML=esc(readableDate)+'<br>Open <span class="ux-calendar-hours">'+esc(label)+'</span>.';
    if(preferredTarget){const input=document.getElementById(preferredTarget);if(input){input.value=date;if(calendarPopoverActive)dismissCalendarPopover(false);else root.closeModal();input.dispatchEvent(new Event('change',{bubbles:true}));}}
  }
  async function queueNotification(appt,kind='confirmation') {
    if(!appt.email){root.toast('No email is available for this visit.','err');return;}
    const time=appointmentTime(appt.time);
    if(!appt.date||!time){root.toast('Assign a date and time before sending the pass.','err');return;}
    try {
      const result=await request('/notifications','POST',{visitId:appt.visitId||appt.code,email:appt.email,name:appt.name,service:appt.service,date:appt.date,time,kind});
      if(result.cancelToken){const db=root.loadDB(),record=db.appointments.find(a=>a.id===appt.id);if(record){record.notificationCancelToken=result.cancelToken;root.saveDB(db);}}
      root.toast(result.mailConfigured?'Email queued. A reminder will be sent one day before the appointment.':'Email saved as pending. Configure office email credentials and run the notification scheduler to deliver it.',result.mailConfigured?'ok':'err');
    }catch(error){root.toast(esc(error.message),'err');}
  }
  function notificationSentTime(value) {
    const raw=String(value||'').trim();
    const normalized=/^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}:\d{2}(?:\.\d+)?$/.test(raw)?raw.replace(' ','T')+'Z':raw;
    const date=new Date(normalized);
    if(!raw||Number.isNaN(date.getTime()))return '';
    return new Intl.DateTimeFormat('en-PH',{timeZone:'Asia/Manila',year:'numeric',month:'short',day:'numeric',hour:'numeric',minute:'2-digit',hour12:true}).format(date);
  }
  async function notificationStatus(appt) {
    try {
      const result=await request('/notifications?visitId='+encodeURIComponent(appt.visitId||appt.code));
      root.openModal('Email delivery details',result.notifications.length?result.notifications.map(n=>`<div class="kv"><span>${esc(n.kind)}</span><span>${esc(String(n.status).toLowerCase()==='superseded'?'Replaced':n.status)}${notificationSentTime(n.sent_at)?' · '+esc(notificationSentTime(n.sent_at)):''}</span></div>`).join(''):'<p>Confirmation emails are queued automatically when the schedule is saved. No email records were found for this visit.</p>',appt.status==='Booked'&&(result.notifications.some(n=>n.status==='failed')||!result.notifications.length)?[{label:'Resend email',cls:'resend-text',action:()=>queueNotification(appt,result.notifications.some(n=>n.kind==='rescheduled')?'rescheduled':'confirmation')}]:[]);
    }catch(error){root.toast(esc(error.message),'err');}
  }
  const auditKey='ossuniserve_pending_audit_v1';let syncing=false;
  function auditRecord(entry) {
    if(!['ADMIN','SUPER_ADMIN','SYSTEM'].includes(entry.role))return;
    if(!session().token||!['Appointments','Transactions','Settings','Confidential','Data','System','Authentication','Accounts','Queue','Messages','Feedback'].includes(entry.category))return;
    // Data changes are audited by the backend; keep browser-only export/print/session actions.
    if(!/print|download|export|session timed out|locked|relocked/i.test(entry.action))return;
    try{
      const records=JSON.parse(localStorage.getItem(auditKey)||'[]');
      records.push({actor:session().currentUser?.id,id:root.crypto?.randomUUID?.() || Date.now()+'-'+Math.random().toString(16).slice(2),category:entry.category,action:String(entry.action).replace(/<[^>]*>/g,'').slice(0,1000),target:entry.target||null,changes:(entry.changes||[]).map(c=>({field:String(c.field),from:String(c.from??''),to:String(c.to??'')}))});
      localStorage.setItem(auditKey,JSON.stringify(records));syncAudit();
    }catch(_){/* Existing local audit remains available if storage is full. */}
  }
  async function syncAudit() {
    if(syncing||!session().token)return;syncing=true;
    try{
      const items=JSON.parse(localStorage.getItem(auditKey)||'[]');
      for(const item of items.filter(i=>i.actor===session().currentUser?.id)){
        const {actor,...payload}=item;await request('/audit','POST',payload);
        const latest=JSON.parse(localStorage.getItem(auditKey)||'[]');localStorage.setItem(auditKey,JSON.stringify(latest.filter(i=>!(i.id===item.id&&i.actor===actor))));
      }
    }catch(_){/* Retry after connectivity returns; no audit entry is discarded. */}finally{syncing=false;}
  }
  function metrics(db,now=new Date()) {
    const start=now.getTime()-30*86400000, queues=(db.queues||[]).filter(q=>new Date(q.createdAt).getTime()>=start),appointments=(db.appointments||[]).filter(a=>new Date(a.date?a.date+'T12:00:00+08:00':a.createdAt).getTime()>=start);
    const waits=[],durations=[],hours=Array(24).fill(0);
    for(const q of queues){
      if(q.servingAt){const wait=(new Date(q.servingAt)-new Date(q.checkedInAt||q.createdAt))/60000;if(Number.isFinite(wait)&&wait>=0)waits.push(wait);}
      if(q.completedAt&&q.servingAt){const duration=(new Date(q.completedAt)-new Date(q.servingAt))/60000;if(Number.isFinite(duration)&&duration>=0)durations.push(duration);}
      const time=new Date(q.checkedInAt||q.createdAt);if(!Number.isNaN(+time))hours[Number(new Intl.DateTimeFormat('en-GB',{timeZone:'Asia/Manila',hour:'2-digit',hourCycle:'h23'}).format(time))]++;
    }
    const average=values=>values.length?values.reduce((a,b)=>a+b,0)/values.length:null;
    return {waiting:average(waits),service:average(durations),waitSamples:waits.length,serviceSamples:durations.length,noShows:appointments.filter(a=>a.status==='No-show').length,total:queues.length,hours};
  }
  function durationLabel(minutes){if(minutes===null||minutes===undefined||!Number.isFinite(Number(minutes)))return '?';const total=Math.max(0,Math.round(Number(minutes))),hours=Math.floor(total/60),mins=total%60;return hours?hours+'h'+(mins?' '+mins+'m':''):total+'m';}
  function reportHtml(db) {
    const m=metrics(db),max=Math.max(...m.hours,1);
    return `<div class="card ux-report"><div class="card-head"><div><h3>Queue &amp; appointment performance</h3><div class="desc">Last 30 days &middot; Queue and appointment summary</div></div><button class="btn btn-ghost btn-sm" onclick="UniServeUX.exportMetrics()">Download CSV</button></div><div class="card-pad"><div class="stat-grid"><div class="stat-card"><div class="lbl">Average waiting</div><div class="val">${m.waiting===null?'—':durationLabel(m.waiting)}</div><div class="field-hint">${m.waitSamples} timed visits</div></div><div class="stat-card"><div class="lbl">Average service</div><div class="val">${m.service===null?'—':durationLabel(m.service)}</div><div class="field-hint">${m.serviceSamples} completed visits</div></div><div class="stat-card"><div class="lbl">Missed appointments</div><div class="val">${m.noShows}</div></div></div><h3>Arrivals by hour</h3><div class="ux-hour-bars">${m.hours.some(Boolean)?m.hours.map((count,h)=>count?`<div class="ux-hour-row"><span>${OfficeCalendar.clock(String(h).padStart(2,'0')+':00')}</span><div class="ux-hour-track"><div class="ux-hour-fill" style="width:${Math.round(count/max*100)}%"></div></div><span>${count}</span></div>`:'').join(''):'<p class="field-hint">No arrivals recorded in the last 30 days.</p>'}</div></div></div>`;
  }
  function exportMetrics() {
    const m=metrics(root.loadDB()),rows=[['Metric','Value'],['Average waiting minutes',m.waiting??''],['Average service minutes',m.service??''],['Missed appointments',m.noShows],['Arrival hour','Visits'],...m.hours.map((n,h)=>[h,n])];
    const url=URL.createObjectURL(new Blob([rows.map(r=>r.join(',')).join('\r\n')],{type:'text/csv'}));const a=document.createElement('a');a.href=url;a.download='uniserve-performance-'+OfficeCalendar.parts().date+'.csv';a.click();URL.revokeObjectURL(url);
  }
  let pendingConfirmation=null, previousOverflow='', modalReturnFocus=null, modalSelectObserver=null;
  const inertBackground=new Map();
  function closeUnifiedModal() {
    closeCustomSelect();
    modalSelectObserver?.disconnect();modalSelectObserver=null;
    const modal=document.getElementById('activeModal');if(modal){modal.remove();document.body.style.overflow=previousOverflow;}
    for(const [element,wasInert] of inertBackground)element.inert=wasInert;inertBackground.clear();
    if(modalReturnFocus?.isConnected)modalReturnFocus.focus();modalReturnFocus=null;
    if(pendingConfirmation){const resolve=pendingConfirmation;pendingConfirmation=null;resolve(false);}
  }
  function unifiedModal(title,body,buttons=[]) {
    buttons=buttons.filter(button=>!(/^close$/i.test(String(button.label).trim())&&(button.action===root.closeModal||button.action===closeUnifiedModal)));
    closeUnifiedModal();modalReturnFocus=document.activeElement;previousOverflow=document.body.style.overflow;document.body.style.overflow='hidden';
    const visibleButtons=buttons.map((button,index)=>({button,index}));
    const overlay=document.createElement('div');overlay.className='overlay';overlay.id='activeModal';
    overlay.innerHTML=`<div class="modal" role="dialog" aria-modal="true" aria-labelledby="activeModalTitle" tabindex="-1"><div class="modal-head"><h3 id="activeModalTitle">${title}</h3><button class="close-x" id="modalCloseX" aria-label="Close dialog">${root.icon('x',18)}</button></div><div class="modal-body">${body}</div>${visibleButtons.length?`<div class="modal-foot">${visibleButtons.map(({button:b,index:i})=>`<button class="btn ${b.cls||'btn-ghost'} btn-sm" id="modalBtn${i}" data-modal-action="${i}" aria-label="${esc(b.label)}" title="${esc(b.label)}">${b.label}</button>`).join('')}</div>`:''}</div>`;
    document.body.appendChild(overlay);
    enhanceSelects(overlay);
    modalSelectObserver=new MutationObserver(records=>records.forEach(record=>{
      if(record.type==='attributes'&&record.target?.tagName==='SELECT')updateCustomSelect(record.target);
      record.addedNodes?.forEach(node=>enhanceSelects(node));
      if(record.type==='childList'&&record.target?.tagName==='SELECT')updateCustomSelect(record.target);
    }));
    modalSelectObserver.observe(overlay,{subtree:true,childList:true,attributes:true,attributeFilter:['disabled','required','hidden','data-loading','aria-invalid']});
    for(const element of document.body.children){if(element===overlay||['SCRIPT','STYLE','LINK'].includes(element.tagName)||element.hasAttribute('aria-live')||element.id==='toastContainer')continue;inertBackground.set(element,element.inert);element.inert=true;}
    const dismiss=()=>{if(overlay.dataset.busy!=='true')closeUnifiedModal();};
    // A text selection dragged out of a field ends with a click on the backdrop; only a press that starts there closes the dialog.
    let pressStartedOnBackdrop=false;overlay.addEventListener('pointerdown',e=>{pressStartedOnBackdrop=e.target===overlay;});
    overlay.querySelector('.close-x').onclick=dismiss;overlay.onclick=e=>{const started=pressStartedOnBackdrop;pressStartedOnBackdrop=false;if(e.target===overlay&&started)dismiss();};
    visibleButtons.forEach(({button,index:i})=>{overlay.querySelector(`[data-modal-action="${i}"]`).onclick=async event=>{
      if(overlay.dataset.busy==='true')return;overlay.dataset.busy='true';
      const controls=[...overlay.querySelectorAll('.modal-foot button,.close-x')];controls.forEach(b=>b.disabled=true);
      const actionControl=event.currentTarget,restore=()=>{};let restoreLoading=restore;
      try{const operation=button.action();if(operation&&typeof operation.then==='function')restoreLoading=setButtonLoading(actionControl,'Processing…');await operation;}catch(error){unifiedToast(esc(error.message||'Could not complete this action. Please try again.'),'err');}
      finally{restoreLoading();overlay.dataset.busy='false';controls.forEach(b=>b.disabled=false);}
    };});
    (overlay.querySelector('input:not([type="hidden"]):not(:disabled)')||overlay.querySelector('.ux-select-trigger:not(:disabled)')||overlay.querySelector('textarea:not(:disabled)')||overlay.querySelector('.modal-foot button')||overlay.querySelector('.modal')).focus();
  }
  function unifiedToast(message,type='ok') {
    let host=document.getElementById('toastWrap');if(!host){host=document.createElement('div');host.id='toastWrap';host.className='toast-wrap';document.body.appendChild(host);}
    const el=document.createElement('div');el.className='toast '+type;el.setAttribute('role',type==='err'?'alert':'status');
    el.innerHTML=`<span class="toast-ic">${root.icon(type==='err'?'x':'check',15)}</span><span class="toast-msg">${message}</span><button class="toast-close" type="button" aria-label="Dismiss notification">${root.icon('x',12)}</button>`;
    el.querySelector('button').onclick=()=>el.remove();host.appendChild(el);setTimeout(()=>el.remove(),type==='err'?7000:4000);
  }
  function confirmDialog(title,message,label='Confirm') {
    return new Promise(resolve=>{unifiedModal(esc(title),`<p>${esc(message)}</p>`,[{label:'Cancel',cls:'btn-ghost',action:()=>closeUnifiedModal()},{label,cls:'btn-danger-o',action:()=>{pendingConfirmation=null;closeUnifiedModal();resolve(true);}}]);pendingConfirmation=resolve;});
  }
  function previousDay(q,now=new Date()) {
    if(!['Waiting','Called','Skipped'].includes(q.status))return false;
    const stamp=new Date(q.checkedInAt||q.createdAt);return !Number.isNaN(+stamp)&&OfficeCalendar.parts(stamp).date<OfficeCalendar.parts(now).date;
  }
  function statusLabel(status){return ({Requested:'Pending',Booked:'Approved','Checked-in':'Checked In','No-show':'No-Show',Processing:'In Progress',Rejected:'Declined','Pending review':'Pending Verification',Accepted:'Verified','Needs correction':'For Correction'})[status]||status;}
  // Display-only names for stored service-request states; stored values and lifecycle rules are unchanged.
  function transactionStatusLabel(status){const value=String(status??'').trim();return ({'Awaiting Compliance':'Awaiting Requirements','For Release':'Ready for Release',Released:'Completed',Declined:'Disapproved'})[value]||value;}
  // Long requirement text: a two-line preview ending in an ellipsis that opens in place to the full text.
  // Display only; the stored text is never shortened.
  const EXPANDABLE_TEXT_LIMIT=110;
  function expandableText(value,limit=EXPANDABLE_TEXT_LIMIT){
    const text=String(value??'').trim();
    if(text.length<=limit)return '<span class="ux-expandable-text">'+esc(text)+'</span>';
    return '<button type="button" class="ux-expandable-text is-collapsible" aria-expanded="false" title="Show full text" onclick="UniServeUX.toggleExpandableText(this)"><span class="ux-expandable-body">'+esc(text)+'</span></button>';
  }
  function toggleExpandableText(button){if(!button)return;const open=button.getAttribute('aria-expanded')!=='true';button.setAttribute('aria-expanded',String(open));button.title=open?'Show less':'Show full text';}
  // Numbered markers joined by a line, styled after Visit progress. It only lists configured items in order;
  // it is not a progress or completion indicator.
  function numberedStepList(items,emptyText='None specified'){
    const list=(items||[]).map(item=>String(item??'').trim()).filter(Boolean);
    if(!list.length)return '<p class="ux-step-empty">'+esc(emptyText)+'</p>';
    return '<ol class="ux-step-list">'+list.map((item,index)=>'<li><span class="ux-step-marker" aria-hidden="true">'+(index+1)+'</span><div class="ux-step-content">'+expandableText(item)+'</div></li>').join('')+'</ol>';
  }
  function paginationIcon(direction){const path=direction==='previous'?'m15 18-6-6 6-6':'m9 18 6-6-6-6';return `<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="${path}"/></svg>`;}
  function positionActionMenu(trigger,menu){
    if(!trigger||!menu)return;
    if(menu.id&&!trigger.hasAttribute('aria-controls'))trigger.setAttribute('aria-controls',menu.id);
    const portal=menu.closest('#activeModal')||document.body;
    if(menu.parentElement!==portal){
      if(!menu.__actionMenuPlaceholder){menu.__actionMenuPlaceholder=document.createComment('action-menu-position');menu.parentNode?.insertBefore(menu.__actionMenuPlaceholder,menu);}
      portal.appendChild(menu);
    }
    const margin=8,gap=4,viewportWidth=document.documentElement.clientWidth||window.innerWidth,viewportHeight=window.innerHeight;
    const anchor=trigger.getBoundingClientRect();
    menu.style.position='fixed';menu.style.left='0px';menu.style.right='auto';menu.style.top='0px';menu.style.bottom='auto';menu.style.maxHeight='none';menu.style.overflowY='visible';
    const menuBounds=menu.getBoundingClientRect(),width=menuBounds.width,requiredHeight=menuBounds.height;
    const left=Math.max(margin,Math.min(anchor.right-width,viewportWidth-width-margin));
    const below=Math.max(0,viewportHeight-margin-anchor.bottom-gap),above=Math.max(0,anchor.top-gap-margin);
    const openAbove=requiredHeight>below&&above>below,available=openAbove?above:below;
    const height=Math.max(1,Math.min(requiredHeight,available));
    if(requiredHeight>available){menu.style.maxHeight=`${height}px`;menu.style.overflowY='auto';}
    const top=openAbove?anchor.top-gap-height:anchor.bottom+gap;
    menu.style.left=`${left}px`;menu.style.top=`${Math.max(margin,Math.min(top,viewportHeight-margin-height))}px`;
  }
  function restoreActionMenu(menu){
    if(!menu)return;
    const placeholder=menu.__actionMenuPlaceholder;
    if(placeholder){if(placeholder.parentNode){placeholder.parentNode.insertBefore(menu,placeholder);placeholder.remove();}else menu.remove();}
    delete menu.__actionMenuPlaceholder;
    menu.style.position='';menu.style.left='';menu.style.right='';menu.style.top='';menu.style.bottom='';menu.style.maxHeight='';menu.style.overflowY='';
  }
  // positionActionMenu moves an open menu to <body> (or the open modal). If the section holding its trigger is
  // re-rendered or removed, the placeholder is detached and the menu would stay on screen with no way to close it.
  function closeDetachedActionMenus(){
    for(const host of [document.body,document.getElementById('activeModal')]){
      if(!host)continue;
      for(const menu of [...host.children]){const placeholder=menu.__actionMenuPlaceholder;if(placeholder&&!placeholder.isConnected){menu.hidden=true;restoreActionMenu(menu);}}
    }
  }
  function dateTimeText(value){
    const date=value instanceof Date?value:new Date(value);
    if(!Number.isFinite(date.getTime()))return 'Not recorded';
    const options={timeZone:'Asia/Manila'};
    const datePart=new Intl.DateTimeFormat('en-PH',{...options,month:'short',day:'numeric',year:'numeric'}).format(date);
    const timePart=new Intl.DateTimeFormat('en-PH',{...options,hour:'numeric',minute:'2-digit'}).format(date);
    return `${datePart} \u00B7 ${timePart}`;
  }
  let customSelectSequence=0,openCustomSelect=null,typeaheadText='',typeaheadTimer=null;
  function updateCustomSelect(select){
    const state=select?.__uniServeSelect;if(!state)return;
    const selected=select.selectedOptions?.[0],placeholder=select.dataset.placeholder||select.options[0]?.textContent||'Select an option';
    const selectedIndex=select.selectedIndex,isPlaceholder=customSelectPlaceholder(select,selected,selectedIndex);
    state.value.textContent=select.dataset.loading==='true'?'Loading…':selected&&!isPlaceholder?selected.textContent:placeholder;
    state.trigger.disabled=select.disabled||select.dataset.loading==='true';
    state.trigger.setAttribute('aria-expanded',String(state.open));
    state.trigger.setAttribute('aria-required',String(select.required));
    state.trigger.classList.toggle('has-value',!!selected&&!isPlaceholder);
    state.trigger.setAttribute('aria-invalid',String(select.getAttribute('aria-invalid')==='true'));
    state.wrapper.hidden=select.hidden;
    if(select.hidden&&state.open)closeCustomSelect();
    state.trigger.classList.toggle('is-loading',select.dataset.loading==='true');
    if(state.open)renderCustomSelectOptions(state);
  }
  function customSelectPlaceholder(select,option,index){
    if(!option||option.value!==''||index!==0)return false;
    const label=option.textContent.trim().replace(/^[\s—–-]+/,'');
    return !!option.disabled||!!select?.dataset.placeholder||/^(select|choose)\b/i.test(label);
  }
  function customSelectOptionEnabled(select,index){const option=select?.options[index];return !!option&&!option.disabled&&!customSelectPlaceholder(select,option,index);}
  function renderCustomSelectOptions(state){
    const {select,list}=state;list.replaceChildren();
    [...select.options].forEach((option,index)=>{
      const disabled=!customSelectOptionEnabled(select,index),item=document.createElement('div');item.id=`${state.id}-option-${index}`;item.className='ux-select-option';item.setAttribute('role','option');item.setAttribute('aria-selected',String(select.selectedIndex===index));item.setAttribute('aria-disabled',String(disabled));item.dataset.index=String(index);item.textContent=option.textContent;
      if(disabled)item.classList.add('is-disabled');
      if(index===state.activeIndex)item.classList.add('is-active');
      item.addEventListener('pointerdown',event=>event.preventDefault());
      item.addEventListener('click',()=>chooseCustomSelectOption(state,index));list.appendChild(item);
    });
    if(state.activeIndex>=0&&customSelectOptionEnabled(select,state.activeIndex))state.trigger.setAttribute('aria-activedescendant',`${state.id}-option-${state.activeIndex}`);else state.trigger.removeAttribute('aria-activedescendant');
  }
  function positionCustomSelect(state){
    if(!state?.open||!state.trigger.isConnected)return;
    const rect=state.trigger.getBoundingClientRect(),portalRect=state.portal.getBoundingClientRect(),margin=8,gap=4,width=Math.min(Math.max(rect.width,180),window.innerWidth-margin*2),below=Math.max(0,window.innerHeight-rect.bottom-gap-margin),above=Math.max(0,rect.top-gap-margin),openAbove=below<180&&above>below,available=openAbove?above:below;
    state.list.style.position='absolute';state.list.style.left=`${Math.max(margin,Math.min(rect.left-portalRect.left,window.innerWidth-width-margin))}px`;state.list.style.width=`${width}px`;state.list.style.maxHeight=`${Math.max(80,Math.min(240,available))}px`;state.list.style.top=`${(openAbove?Math.max(margin,rect.top-gap-Math.min(240,available)):rect.bottom+gap)-portalRect.top}px`;
  }
  function closeCustomSelect(restoreFocus=false){
    const state=openCustomSelect;if(!state)return;clearTimeout(typeaheadTimer);typeaheadText='';state.list.remove();state.dialog?.removeAttribute('aria-owns');state.open=false;state.trigger.setAttribute('aria-expanded','false');state.trigger.removeAttribute('aria-activedescendant');openCustomSelect=null;if(restoreFocus&&state.trigger.isConnected)state.trigger.focus();
  }
  function chooseCustomSelectOption(state,index){
    const option=state.select.options[index];if(!customSelectOptionEnabled(state.select,index)||state.select.disabled)return;
    state.select.selectedIndex=index;state.select.dispatchEvent(new Event('change',{bubbles:true}));updateCustomSelect(state.select);closeCustomSelect(true);
  }
  function moveCustomSelectActive(state,step){
    const enabled=[...state.select.options].map((option,index)=>customSelectOptionEnabled(state.select,index)?index:-1).filter(index=>index>=0);if(!enabled.length)return;
    const current=enabled.indexOf(state.activeIndex),next=current<0?(step>0?0:enabled.length-1):(current+step+enabled.length)%enabled.length;state.activeIndex=enabled[next];renderCustomSelectOptions(state);state.list.querySelector(`#${state.id}-option-${state.activeIndex}`)?.scrollIntoView({block:'nearest'});
  }
  function enhanceSelect(select){
    if(typeof select==='string')select=document.getElementById(select);
    if(!select||select.tagName!=='SELECT'||select.__uniServeSelect||select.multiple||select.size>1||select.hasAttribute('data-native-select')||select.querySelector('optgroup'))return select;
    const wrapper=document.createElement('div');wrapper.className='ux-select';select.parentNode.insertBefore(wrapper,select);wrapper.appendChild(select);select.classList.add('ux-select-native');select.setAttribute('aria-hidden','true');select.tabIndex=-1;
    const trigger=document.createElement('button');trigger.type='button';trigger.id=`${select.id||'uxSelect'}Custom${++customSelectSequence}`;trigger.className='ux-select-trigger';trigger.setAttribute('aria-haspopup','listbox');trigger.setAttribute('aria-expanded','false');trigger.setAttribute('aria-controls',`uxSelectList${customSelectSequence}`);
    const labelId=select.getAttribute('aria-labelledby');if(labelId)trigger.setAttribute('aria-labelledby',labelId);else{const label=select.labels?.[0];if(label){if(!label.id)label.id=`uxSelectLabel${customSelectSequence}`;trigger.setAttribute('aria-labelledby',label.id);if(label.htmlFor===select.id)label.htmlFor=trigger.id;}else if(select.getAttribute('aria-label'))trigger.setAttribute('aria-label',select.getAttribute('aria-label'));}
    for(const attribute of ['aria-describedby','aria-description','title'])if(select.hasAttribute(attribute))trigger.setAttribute(attribute,select.getAttribute(attribute));
    if(select.required)trigger.setAttribute('aria-required','true');
    const value=document.createElement('span');value.className='ux-select-value';const chevron=document.createElementNS('http://www.w3.org/2000/svg','svg');chevron.setAttribute('viewBox','0 0 24 24');chevron.setAttribute('width','16');chevron.setAttribute('height','16');chevron.setAttribute('aria-hidden','true');chevron.innerHTML='<path d="m6 9 6 6 6-6" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"></path>';trigger.append(value,chevron);wrapper.appendChild(trigger);
    const list=document.createElement('div');list.id=trigger.getAttribute('aria-controls');list.className='ux-select-list';list.setAttribute('role','listbox');list.hidden=true;
    const state={id:list.id,select,wrapper,trigger,value,list,open:false,activeIndex:-1,portal:null,dialog:null};select.__uniServeSelect=state;
    trigger.addEventListener('click',()=>{if(select.disabled||select.dataset.loading==='true')return;if(state.open){closeCustomSelect();return;}closeCustomSelect();state.open=true;openCustomSelect=state;state.portal=document.getElementById('activeModal')||document.body;state.dialog=state.portal.querySelector?.('.modal')||null;state.dialog?.setAttribute('aria-owns',state.list.id);state.list.hidden=false;state.portal.appendChild(state.list);trigger.setAttribute('aria-expanded','true');state.activeIndex=customSelectOptionEnabled(select,select.selectedIndex)?select.selectedIndex:-1;renderCustomSelectOptions(state);positionCustomSelect(state);});
    select.addEventListener('change',()=>{select.removeAttribute('aria-invalid');updateCustomSelect(select);});
    select.addEventListener('invalid',()=>{trigger.setAttribute('aria-invalid','true');window.setTimeout(()=>{if(trigger.isConnected)trigger.focus();},0);});
    select.form?.addEventListener('reset',()=>window.setTimeout(()=>updateCustomSelect(select),0));
    updateCustomSelect(select);if(document.activeElement===select)trigger.focus();return select;
  }
  function enhanceSelects(scope){
    if(!scope)return;
    if(scope.matches?.('select'))enhanceSelect(scope);
    scope.querySelectorAll?.('select').forEach(enhanceSelect);
  }
  function enhanceFilterSelects(scope){
    if(!scope)return;
    const candidates=scope.matches?.('select')?[scope,...(scope.querySelectorAll?.('select')||[])]:[...(scope.querySelectorAll?.('select')||[])];
    const filterScope='.staff-filter-fields,.announcement-status-filter,.notification-status-filter,.report-type-select-container,.system-report-type-select-container,.arta-toolbar';
    candidates.forEach(select=>{if(!select.closest('#activeModal')&&select.closest(filterScope))enhanceSelect(select);});
  }
  function customSelectKeydown(event){
    const state=openCustomSelect,target=event.target;
    if(!state){if(target?.matches?.('.ux-select-trigger')&&['ArrowDown','ArrowUp','Enter',' '].includes(event.key)){event.preventDefault();target.click();}return;}
    if(event.key==='Tab'){closeCustomSelect();return;}
    if(event.key==='Escape'){event.preventDefault();event.stopImmediatePropagation();closeCustomSelect(true);return;}
    if(event.key==='ArrowDown'||event.key==='ArrowUp'){event.preventDefault();event.stopImmediatePropagation();moveCustomSelectActive(state,event.key==='ArrowDown'?1:-1);return;}
    if(event.key==='Home'||event.key==='End'){event.preventDefault();event.stopImmediatePropagation();const enabled=[...state.select.options].map((option,index)=>customSelectOptionEnabled(state.select,index)?index:-1).filter(index=>index>=0);state.activeIndex=enabled[event.key==='Home'?0:enabled.length-1]??-1;renderCustomSelectOptions(state);state.list.querySelector(`#${state.id}-option-${state.activeIndex}`)?.scrollIntoView({block:'nearest'});return;}
    if(event.key==='Enter'||event.key===' '){const index=state.activeIndex>=0?state.activeIndex:[...state.select.options].findIndex((option,index)=>customSelectOptionEnabled(state.select,index));if(index>=0){event.preventDefault();event.stopImmediatePropagation();chooseCustomSelectOption(state,index);}return;}
    if(event.key.length===1&&!event.ctrlKey&&!event.altKey&&!event.metaKey){typeaheadText+=event.key.toLocaleLowerCase();clearTimeout(typeaheadTimer);typeaheadTimer=setTimeout(()=>{typeaheadText='';},700);const found=[...state.select.options].findIndex((option,index)=>customSelectOptionEnabled(state.select,index)&&option.textContent.trim().toLocaleLowerCase().startsWith(typeaheadText));if(found>=0){event.preventDefault();event.stopImmediatePropagation();state.activeIndex=found;renderCustomSelectOptions(state);state.list.querySelector(`#${state.id}-option-${found}`)?.scrollIntoView({block:'nearest'});}}
  }
  if(typeof document!=='undefined'){
    document.addEventListener('keydown',customSelectKeydown,true);
    document.addEventListener('click',event=>{if(openCustomSelect&&!openCustomSelect.wrapper.contains(event.target)&&!openCustomSelect.list.contains(event.target))closeCustomSelect();},true);
    document.addEventListener('click',event=>{if(event.target.closest?.('.staff-filter-popover'))window.setTimeout(()=>document.querySelectorAll('.staff-filter-fields select.ux-select-native').forEach(updateCustomSelect),0);},true);
    window.addEventListener('resize',()=>positionCustomSelect(openCustomSelect));window.addEventListener('scroll',()=>positionCustomSelect(openCustomSelect),true);
    enhanceFilterSelects(document.body);
    const filterSelectObserver=new MutationObserver(records=>records.forEach(record=>{
      if(record.target?.tagName==='SELECT')updateCustomSelect(record.target);
      record.addedNodes?.forEach(enhanceFilterSelects);
    }));
    filterSelectObserver.observe(document.body,{subtree:true,childList:true});
  }
  function visitStatus(record){return statusLabel(record?.status||'');}
  function appointmentStatus(appt){
    if(appt?.status==='Booked'){
      const last=(appt.scheduleHistory||[]).at(-1);
      if(last && ['Booked','No-show','Unfinished'].includes(last.status) && (last.date!==appt.date || appointmentTime(last.time)!==appointmentTime(appt.time))) return 'Rescheduled';
    }
    return visitStatus(appt);
  }
  function statusBadge(status){
    const colors={Pending:'warn',Requested:'warn',Waiting:'warn',Unfinished:'warn','Under Review':'warn',Processing:'info',Serving:'info',Booked:'info',Scheduled:'info',Open:'info',Approved:'ok',Completed:'ok',Resolved:'ok',Called:'gold','Checked-in':'gold',Rejected:'danger',Declined:'danger',Cancelled:'danger','No-show':'danger',Skipped:'danger',Closed:'danger',Denied:'danger',Revoked:'danger',Expired:'danger',Disapproved:'danger'};
    return `<span class="pill pill-${colors[status]||'info'}">${esc(statusLabel(status))}</span>`;
  }
  function install() {root.openModal=unifiedModal;root.closeModal=closeUnifiedModal;root.toast=unifiedToast;root.statusPill=statusBadge;}
  // Shared list search: trimmed, case- and accent-insensitive, partial matching. Every word typed must appear in at
  // least one of the supplied fields, so "juan 2026" matches a name plus a reference. Callers pass only fields the
  // signed-in user can see, so hidden or restricted values are never matched.
  function searchText(value){return String(value??'').normalize('NFKD').replace(/[\u0300-\u036f]/g,'').toLocaleLowerCase().replace(/\s+/g,' ').trim();}
  function searchTerms(query){return searchText(query).split(' ').filter(Boolean);}
  function matchesSearch(fields,query){const terms=Array.isArray(query)?query:searchTerms(query);if(!terms.length)return true;const haystack=searchText([].concat(fields).filter(value=>value!==null&&value!==undefined&&value!=='').join(' '));return terms.every(term=>haystack.includes(term));}
  root.UniServeUX={searchText,searchTerms,matchesSearch,statusLabel,transactionStatusLabel,expandableText,toggleExpandableText,numberedStepList,visitStatus,appointmentStatus,appointmentTime,timeLabel,conflict,visitorCalendar,calendarMove,calendarSelect,queueNotification,notificationStatus,auditRecord,syncAudit,metrics,reportHtml,exportMetrics,request,escape:esc,confirm:confirmDialog,previousDay,paginationIcon,positionActionMenu,restoreActionMenu,enhanceSelect,enhanceSelects,enhanceFilterSelects,refreshSelect:updateCustomSelect,dateTimeText,spinner,loadingStatus,tableSkeleton,setButtonLoading,runButtonAction,retryConnection:()=>ensureConnectionManager()?.retryConnection(),connectionState:()=>ensureConnectionManager()?.getState()||'',install};
  if(typeof document!=='undefined') {
    ensureConnectionManager();
    const resetStaffFilterPanel=details=>{
      const panel=details?.querySelector('.staff-filter-panel');
      if(!panel)return;
      panel.style.position='';panel.style.left='';panel.style.right='';panel.style.top='';panel.style.zIndex='';panel.style.width='';
      panel.style.maxHeight='';panel.removeAttribute('data-ux-positioned');
    };
    const closeStaffPopoverSet=(restoreFocus=false)=>{
      const focusTarget=document.querySelector('.staff-filter-popover[open] > summary, .kebab-btn[aria-expanded="true"], .txn-detail-actions-trigger[aria-expanded="true"], #artaReadinessTrigger[aria-expanded="true"]');
      document.querySelectorAll('.staff-filter-popover[open]').forEach(details=>{details.open=false;details.querySelector('summary')?.setAttribute('aria-expanded','false');resetStaffFilterPanel(details);});
      root.closeKebabs?.();
      root.setArtaReadinessPopover?.(false);
      closeDetachedActionMenus();
      document.querySelectorAll('.ux-secondary-actions[open]').forEach(details=>{details.open=false;});
      root.dispatchEvent(new Event('uniserve:staff-popovers-dismissed'));
      if(restoreFocus&&focusTarget?.isConnected)focusTarget.focus();
    };
    const positionStaffFilterPanel=details=>{
      const summary=details?.querySelector(':scope > summary'),panel=details?.querySelector('.staff-filter-panel');
      if(!details?.open||!summary||!panel)return;
      const margin=12,gap=8,viewportWidth=document.documentElement.clientWidth||innerWidth,viewportHeight=innerHeight;
      panel.style.position='fixed';panel.style.left=`${margin}px`;panel.style.right='auto';panel.style.top=`${margin}px`;panel.style.zIndex='2000';panel.dataset.uxPositioned='true';
      const anchor=summary.getBoundingClientRect(),width=Math.min(panel.getBoundingClientRect().width,Math.max(1,viewportWidth-margin*2));
      panel.style.width=`${width}px`;
      const naturalHeight=Math.min(panel.scrollHeight,Math.min(600,viewportHeight*.72)),below=Math.max(0,viewportHeight-margin-anchor.bottom-gap),above=Math.max(0,anchor.top-gap-margin);
      const openAbove=naturalHeight>below&&above>below,available=openAbove?above:below,height=Math.max(1,Math.min(naturalHeight,available));
      const left=Math.max(margin,Math.min(anchor.right-width,viewportWidth-width-margin));
      const top=openAbove?anchor.top-gap-height:anchor.bottom+gap;
      panel.style.left=`${left}px`;panel.style.top=`${Math.max(margin,Math.min(top,viewportHeight-margin-height))}px`;panel.style.maxHeight=`${height}px`;
    };
    root.UniServeUX.closeStaffPopovers=closeStaffPopoverSet;
    root.UniServeUX.closeDetachedActionMenus=closeDetachedActionMenus;
    document.addEventListener('click',event=>{
      closeDetachedActionMenus();
      const summary=event.target.closest?.('.staff-filter-popover > summary');
      const details=summary?.parentElement;
      if(summary){
        document.querySelectorAll('.staff-filter-popover[open]').forEach(open=>{if(open!==details){open.open=false;open.querySelector('summary')?.setAttribute('aria-expanded','false');resetStaffFilterPanel(open);}});
        root.closeKebabs?.();
        if(document.getElementById('artaReadinessTrigger')?.getAttribute('aria-expanded')==='true')root.setArtaReadinessPopover?.(false);
        requestAnimationFrame(()=>{if(details?.open){summary.setAttribute('aria-expanded','true');positionStaffFilterPanel(details);}else{summary.setAttribute('aria-expanded','false');resetStaffFilterPanel(details);}});
        return;
      }
      const secondarySummary=event.target.closest?.('.ux-secondary-actions > summary');
      if(secondarySummary){
        document.querySelectorAll('.ux-secondary-actions[open]').forEach(open=>{if(open!==secondarySummary.parentElement)open.open=false;});
        document.querySelectorAll('.staff-filter-popover[open]').forEach(open=>{open.open=false;open.querySelector('summary')?.setAttribute('aria-expanded','false');resetStaffFilterPanel(open);});
        root.closeKebabs?.();
        return;
      }
      if(event.target.closest?.('.kebab-btn, .txn-detail-actions-trigger, #artaReadinessTrigger')){
        document.querySelectorAll('.staff-filter-popover[open]').forEach(open=>{open.open=false;open.querySelector('summary')?.setAttribute('aria-expanded','false');resetStaffFilterPanel(open);});
        document.querySelectorAll('.ux-secondary-actions[open]').forEach(open=>{open.open=false;});
        if(event.target.closest?.('#artaReadinessTrigger'))root.closeKebabs?.();
        return;
      }
      document.querySelectorAll('.staff-filter-popover[open]').forEach(open=>{if(!open.contains(event.target)){open.open=false;open.querySelector('summary')?.setAttribute('aria-expanded','false');resetStaffFilterPanel(open);}});
      const readiness=document.getElementById('artaReadinessPopover'),readinessTrigger=document.getElementById('artaReadinessTrigger');
      if(readiness&&!readiness.hidden&&!readiness.contains(event.target)&&!readinessTrigger?.contains(event.target))root.setArtaReadinessPopover?.(false);
      document.querySelectorAll('.ux-secondary-actions[open]').forEach(open=>{if(!open.contains(event.target))open.open=false;});
    },true);
    document.addEventListener('keydown',event=>{
      if(event.key!=='Escape')return;
      if(document.getElementById('uxCalendarPopover')){event.preventDefault();event.stopImmediatePropagation();dismissCalendarPopover(true);return;}
      const modal=document.getElementById('activeModal');
      const openInside=selector=>[...document.querySelectorAll(selector)].find(node=>!modal||modal.contains(node));
      const hasOpen=document.querySelector('.kebab-menu:not([hidden])')||openInside('.staff-filter-popover[open],.txn-detail-actions-trigger[aria-expanded="true"],#artaReadinessTrigger[aria-expanded="true"],.ux-secondary-actions[open]');
      if(!hasOpen)return;
      event.preventDefault();event.stopPropagation();
      const menu=hasOpen.matches('.kebab-menu')?hasOpen:hasOpen.matches('.txn-detail-actions-trigger')?hasOpen.parentElement?.querySelector('.kebab-menu:not([hidden])'):null;
      const trigger=hasOpen.matches('.staff-filter-popover')?hasOpen.querySelector(':scope > summary'):menu?(document.querySelector(`[aria-controls="${menu.id}"]`)||hasOpen.parentElement?.querySelector('.kebab-btn,.txn-detail-actions-trigger')):hasOpen.matches('.ux-secondary-actions')?hasOpen.querySelector(':scope > summary'):hasOpen;
      if(!modal&&menu){root.closeKebabs?.();trigger?.focus();return;}
      if(!modal){closeStaffPopoverSet(true);return;}
      if(hasOpen.matches('.staff-filter-popover')){hasOpen.open=false;hasOpen.querySelector('summary')?.setAttribute('aria-expanded','false');resetStaffFilterPanel(hasOpen);}
      else if(hasOpen.matches('.ux-secondary-actions'))hasOpen.open=false;
      else if(menu){root.closeKebabs?.();}
      else if(hasOpen.id==='artaReadinessTrigger')root.setArtaReadinessPopover?.(false);
      trigger?.focus();
    },true);
    document.addEventListener('click',event=>{const popover=document.getElementById('uxCalendarPopover');if(popover&&!popover.contains(event.target)&&!calendarTrigger?.contains(event.target))dismissCalendarPopover(false);},true);
    window.addEventListener('resize',()=>{const popover=document.getElementById('uxCalendarPopover');if(popover&&calendarTrigger?.isConnected)positionCalendarPopover(popover);});
    window.addEventListener('resize',()=>document.querySelectorAll('.staff-filter-popover[open]').forEach(positionStaffFilterPanel));
    window.addEventListener('scroll',()=>{if(document.querySelector('.staff-filter-popover[open]'))closeStaffPopoverSet(false);});
    const popoverObserver=new MutationObserver(()=>document.querySelectorAll('.staff-filter-popover').forEach(details=>{
      const summary=details.querySelector(':scope > summary');summary?.setAttribute('aria-expanded',String(details.open));
      if(details.dataset.uxDismissBound)return;details.dataset.uxDismissBound='true';
      details.addEventListener('toggle',()=>{summary?.setAttribute('aria-expanded',String(details.open));if(details.open)positionStaffFilterPanel(details);else resetStaffFilterPanel(details);});
    }));
    popoverObserver.observe(document.documentElement,{childList:true,subtree:true});
    let focusedBeforeModal=null,currentModal=null;
    document.addEventListener('click',()=>{if(!document.getElementById('activeModal'))focusedBeforeModal=document.activeElement;},true);
    document.addEventListener('click',event=>{const details=event.target.closest('.ux-secondary-actions');if(details&&event.target.closest('button'))details.open=false;},true);
    const observer=new MutationObserver(()=>{
      const modal=document.getElementById('activeModal');
      if(modal && modal!==currentModal){currentModal=modal;const title=modal.querySelector('.modal-head h3'),dialog=modal.querySelector('.modal');if(title&&dialog){title.id='activeModalTitle';dialog.setAttribute('aria-labelledby',title.id);} }
      if(!modal&&currentModal){currentModal=null;if(focusedBeforeModal?.isConnected)focusedBeforeModal.focus();}
      document.querySelectorAll('.field').forEach(field=>{const label=field.querySelector('label'),input=field.querySelector('input[id],select[id],textarea[id]');if(label&&input&&!label.htmlFor)label.htmlFor=input.id;});
    });
    observer.observe(document.documentElement,{childList:true,subtree:true});
    // Supply Enter submission for controls built outside native forms.
    document.addEventListener('keydown',event=>{
      if(event.key!=='Enter'||event.defaultPrevented||event.repeat||event.isComposing||event.keyCode===229||event.shiftKey||event.ctrlKey||event.altKey||event.metaKey)return;
      const input=event.target;
      if(!input.matches?.('input')||input.disabled||input.readOnly||input.closest('[onkeydown]'))return;
      if(['button','submit','reset','checkbox','radio','file','range','color','hidden'].includes(input.type))return;
      // Existing login/reset listeners already submit these controls.
      if(['loginUser','loginPass','fpEmail'].includes(input.id))return;
      const modal=document.getElementById('activeModal');
      if(modal&&!modal.contains(input))return;
      if(modal?.dataset.busy==='true'){event.preventDefault();return;}
      // Live search and filter boxes update as the user types. Enter there is not a submission, so it must not
      // activate the page's primary button (for example Create service in the card header).
      if(input.closest('.search-box,.ux-search,.thread-search,.filter-bar,[role="search"]')||(!modal&&input.type==='search'))return;
      if(input.form)return; // Preserve native submission and validation.
      const scope=modal||input.closest('.card,.login-card,section');
      if(!scope)return;
      const visible=button=>button.getClientRects().length&&!button.closest('[hidden],[inert]');
      const candidates=[...scope.querySelectorAll(modal?'.modal-foot button':'button.btn-primary,button[type="submit"],[data-enter-submit]')].filter(visible);
      const primary=candidates.filter(button=>button.matches('.btn-primary,[data-enter-submit],button[type="submit"]'));
      const action=primary.length===1?primary[0]:(modal&&candidates.length===1&&!/^(cancel|close|back)$/i.test(candidates[0].textContent.trim())?candidates[0]:null);
      if(!action)return;
      event.preventDefault();
      if(!action.disabled&&action.getAttribute('aria-disabled')!=='true')action.click();
    });
    document.addEventListener('keydown',event=>{
      const modal=document.getElementById('activeModal');if(!modal)return;
      if(event.key==='Escape'){if(modal.dataset.busy!=='true')root.closeModal();return;}
      if(event.key!=='Tab')return;
      const focusable=[...modal.querySelectorAll('button:not(:disabled),a[href],input:not(:disabled),select:not(:disabled),textarea:not(:disabled),[tabindex="0"]')].filter(e=>e.getClientRects().length);
      if(!focusable.length)return;const first=focusable[0],last=focusable[focusable.length-1];
      if(event.shiftKey&&(document.activeElement===first||!focusable.includes(document.activeElement))){event.preventDefault();last.focus();}
      else if(!event.shiftKey&&(document.activeElement===last||!focusable.includes(document.activeElement))){event.preventDefault();first.focus();}
    });
    setInterval(syncAudit,30000);root.addEventListener('online',syncAudit);
  }
})(globalThis);

// Shared live guidance for every new staff password field.
(function(){
  function passwordRequirements(value){
    const missing=[];
    if(value.length<12)missing.push('at least 12 characters');
    if(!/[A-Z]/.test(value))missing.push('an uppercase letter');
    if(!/[a-z]/.test(value))missing.push('a lowercase letter');
    if(!/[0-9]/.test(value))missing.push('a number');
    if(!/[^A-Za-z0-9\s]/.test(value))missing.push('a special character');
    if(value.length>72)missing.push('no more than 72 characters');
    return missing;
  }
  globalThis.staffPasswordRequirements=passwordRequirements;
  if(typeof document!=='undefined')document.addEventListener?.('input',function(event){
    const input=event.target;
    if(!['mUsPass','mResetPass','pfPass','fpPass'].includes(input.id))return;
    const hint=document.getElementById(input.getAttribute('aria-describedby'));
    if(!hint)return;
    const missing=passwordRequirements(input.value);
    hint.textContent=input.value ? (missing.length?'Still needed: '+missing.join(', ')+'.':'All password requirements met.') : 'At least 12 characters with uppercase and lowercase letters, a number, and a special character.';
    hint.style.color=missing.length?'var(--danger, #dc2626)':'var(--success, #15803d)';
  });
})();

function profilePasswordEye(hidden) {
 const path=hidden?'M3 9c2 4 5 6 9 6s7-2 9-6M5 12l-2 3M9 14.5l-1 3.5M15 14.5l1 3.5M19 12l2 3':'M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8zM12 15a3 3 0 100-6 3 3 0 000 6z';
 return '<svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="'+path+'"/></svg>';
}
function toggleProfilePassword(id,button) {
 const input=document.getElementById(id),show=input.type==='password';input.type=show?'text':'password';button.innerHTML=profilePasswordEye(!show);button.setAttribute('aria-label',show?'Hide password':'Show password');button.setAttribute('aria-pressed',String(show));
}

(function(){
 if(typeof document==='undefined'||typeof MutationObserver==='undefined')return;
 let sequence=0;
 function enhanceLabels(){
  document.querySelectorAll('.field label:not([for])').forEach(label=>{
   const field=label.closest('.field'),inputs=field.querySelectorAll('input:not([type="hidden"]),select,textarea');
   if(inputs.length!==1||label.querySelector('input,select,textarea'))return;
   const input=inputs[0];if(!input.id)input.id='accessible-field-'+(++sequence);label.htmlFor=input.id;
  });
  document.querySelectorAll('.nav-item').forEach(button=>{if(button.classList.contains('active'))button.setAttribute('aria-current','page');else button.removeAttribute('aria-current');});
  document.querySelectorAll('button[title]:not([aria-label])').forEach(button=>{if(!button.textContent.trim())button.setAttribute('aria-label',button.title);});
 }
 new MutationObserver(enhanceLabels).observe(document.body,{childList:true,subtree:true});enhanceLabels();
})();

// In-app visit notices do not request browser notification permission.
(function(root){
  if(typeof document==='undefined'||typeof root.addEventListener!=='function')return;
  try{localStorage.removeItem('uniserve:browser-alerts');}catch(_){}
  if(typeof navigator!=='undefined'&&navigator.serviceWorker?.getRegistrations){
    navigator.serviceWorker.getRegistrations().then(registrations=>Promise.all(registrations.filter(registration=>[registration.active,registration.waiting,registration.installing].some(worker=>{
      if(!worker?.scriptURL)return false;
      const url=new URL(worker.scriptURL,location.href);
      return url.origin===location.origin&&url.pathname.endsWith('/shared/notification-worker.js');
    })).map(registration=>registration.unregister()))).catch(()=>{});
  }
  root.addEventListener('uniserve:near-turn',event=>{
    const data=event.detail;if(!data?.id||document.visibilityState!=='visible')return;
    const message=data.ahead===0?'You are next in the waiting queue. Stay near OSS.':'Your turn is near. Only '+Number(data.ahead)+' people are ahead of you. Stay near OSS.';
    root.toast?.(message,'ok');
  });
  const intakeEvents=new Set();
  root.addEventListener('uniserve:intake-notification',event=>{
    const data=event.detail;if(!data?.id||intakeEvents.has(data.id))return;
    intakeEvents.add(data.id);if(intakeEvents.size>100)intakeEvents.delete(intakeEvents.values().next().value);
    if(document.visibilityState!=='visible')return;
    const message=data.mode==='closed'?'Admin closed walk-in intake'+(data.time?' at '+data.time:'')+'.':data.mode==='scheduled'?'Admin scheduled walk-in cutoff for '+data.time+'.':data.mode==='extra'?'Admin allowed extra walk-ins during office hours.':'Admin restored automatic walk-in cutoff.';
    root.toast?.(root.UniServeUX.escape(message),'ok');
  });
})(globalThis);
