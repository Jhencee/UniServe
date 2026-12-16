let calendarMonth = OfficeCalendar.parts().date.slice(0, 7);
let calendarBusy = false;
let calendarDisplayedConfig = null;

function calendarAppointmentWarning() {
  const date = document.getElementById('mApptDate')?.value, time = document.getElementById('mApptTime')?.value;
  const warning = document.getElementById('calendarApptWarning');
  if (!warning) return;
  warning.textContent = date && time && !OfficeCalendar.at(date,time).open ? OfficeCalendar.at(date,time).reason + '. Choose an open time outside lunch.' : '';
}

function calendarMove(delta) {
  const date = new Date(calendarMonth + '-01T12:00:00Z');
  date.setUTCMonth(date.getUTCMonth() + delta);
  calendarMonth = date.toISOString().slice(0, 7); renderCalendar();
}
function calendarStatusPill(type) {
  const classes = {open: 'pill-ok', closed: 'pill-danger', holiday: 'pill-info', special: 'pill-warn'};
  const labels = {open: 'Open', closed: 'Closed', holiday: 'Holiday', special: 'Special hours'};
  return '<span class="pill ' + classes[type] + '">' + labels[type] + '</span>';
}
function renderCalendar() {
  const cfg = OfficeCalendar.get(), first = new Date(calendarMonth + '-01T12:00:00Z');
  calendarDisplayedConfig = cfg;
  const count = new Date(first.getUTCFullYear(), first.getUTCMonth() + 1, 0).getDate();
  const todayKey = OfficeCalendar.parts().date, names = ['Sun','Mon','Tue','Wed','Thu','Fri','Sat'];
  // Office exceptions take precedence over read-only working-calendar holidays and closures for the same date.
  const upcoming = Object.entries({...(cfg.workingCalendarDays || {}), ...cfg.days}).filter(([date, day]) => date >= todayKey && day.type !== 'open').sort(([a],[b]) => a.localeCompare(b)).slice(0, 6);
  document.getElementById('content').innerHTML = `
    <div class="calendar-page">
      <div class="calendar-layout">
        <div class="card">
          <div class="card-head"><div><h3>Calendar</h3><div class="desc">Select a day to manage its hours or closure.</div></div></div><div class="calendar-month-heading"><h4>${first.toLocaleDateString('en-PH',{month:'long',year:'numeric',timeZone:'UTC'})}</h4><div class="toolbar calendar-month-controls"><button type="button" class="btn btn-ghost btn-sm" title="Previous month" aria-label="Previous month" onclick="calendarMove(-1)"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m14 6-6 6 6 6"/></svg></button><button class="btn btn-ghost btn-sm" onclick="calendarMonth=OfficeCalendar.parts().date.slice(0,7);renderCalendar()">Today</button><button class="btn btn-ghost btn-sm" aria-label="Next month" onclick="calendarMove(1)"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m10 6 6 6-6 6"/></svg></button></div></div>
          <div class="calendar-legend">${['open','closed','holiday','special'].map(calendarStatusPill).join('')}</div>
          <div class="calendar-grid">${names.map(n => `<span class="calendar-heading">${n}</span>`).join('')}${'<span class="calendar-empty"></span>'.repeat(first.getUTCDay())}${Array.from({length:count},(_,i) => {
            const date = `${calendarMonth}-${String(i+1).padStart(2,'0')}`, day = OfficeCalendar.day(date,cfg);
            const label = day.name || (day.type === 'special' ? OfficeCalendar.clock(day.start) + '–' + OfficeCalendar.clock(day.end) : day.open ? '' : 'Closed');
            const managed = day.source === 'working-calendar' ? ' (set in the working calendar)' : '';
            return `<button class="calendar-day cal-${day.type} ${date === todayKey ? 'cal-today' : ''}" onclick="calendarEditDay('${date}')" aria-label="${date}, ${escapeHtml((day.name || day.type) + managed)}"${managed ? ` title="${escapeHtml(day.name + managed)}"` : ''} ${date === todayKey ? 'aria-current="date"' : ''}><span class="calendar-day-number">${i+1}</span><span class="calendar-day-label">${escapeHtml(label)}</span><span class="calendar-day-dot" aria-hidden="true"></span></button>`;
          }).join('')}</div>
        </div>
        <div class="card calendar-upcoming"><div class="card-head"><div><h3>Coming up</h3><div class="desc">Upcoming holidays and changes</div></div></div><div class="card-pad">${upcoming.length ? upcoming.map(([date,day]) => `<div class="calendar-upcoming-item"><div class="calendar-upcoming-date">${new Date(date+'T12:00:00Z').toLocaleDateString('en-PH',{month:'short',day:'numeric',timeZone:'UTC'})} ${calendarStatusPill(day.type)}</div><div class="calendar-upcoming-name">${escapeHtml(day.name || 'Special hours')}</div>${day.type === 'special' ? `<div class="field-hint">${OfficeCalendar.clock(day.start)} &ndash; ${OfficeCalendar.clock(day.end)}</div>` : ''}</div>`).join('') : '<p class="muted">No upcoming exceptions.</p>'}</div></div>
      </div>
      <div class="card calendar-hours-card calendar-availability-card">
        <div class="card-head"><div><h3>Office availability</h3><div class="desc">Office hours and service availability</div></div></div>
        <div class="card-pad calendar-schedule">
          <div class="calendar-availability-status"><span class="calendar-availability-label">Office status</span><span class="pill ${OfficeCalendar.status().open?'pill-ok':'pill-danger'}">${OfficeCalendar.status().open?'Open':OfficeCalendar.status().lunch?'On Break':'Closed'}</span><span class="calendar-availability-note">${OfficeCalendar.status().message==='Open now'?'':escapeHtml(OfficeCalendar.status().message)}${OfficeCalendar.status().open?'':' · Next opening: '+escapeHtml(OfficeCalendar.status().nextLabel)}</span></div>
          <section class="calendar-availability-section" aria-labelledby="calendarWeeklyTitle"><div class="calendar-section-head"><div><h4 id="calendarWeeklyTitle">Weekly office hours</h4><p>Regular opening and closing times</p></div><button class="btn btn-ghost btn-sm calendar-section-action" onclick="calendarEditHours()">${icon('edit',14)} Edit office hours</button></div>
            <div class="calendar-week">${cfg.weekly.map((day,i) => `<div class="calendar-weekday${day.open ? '' : ' is-closed'}"><span class="calendar-weekday-name">${names[i]}</span><div class="calendar-weekday-hours">${day.open ? '<div class="calendar-time-range"><time>' + OfficeCalendar.clock(day.start) + '</time><span aria-hidden="true">?</span><time>' + OfficeCalendar.clock(day.end) + '</time></div>' : '<span class="calendar-closed-label">Closed</span>'}</div></div>`).join('')}
            </div><div class="calendar-lunch"><span>${icon('clock',14)} Lunch break</span><span>${cfg.lunch.enabled ? OfficeCalendar.clock(cfg.lunch.start) + ' &ndash; ' + OfficeCalendar.clock(cfg.lunch.end) : 'Disabled'}</span></div>
          </section>
          <section class="calendar-availability-section calendar-personnel-section" aria-labelledby="calendarPersonnelTitle"><div class="calendar-section-head"><h4 id="calendarPersonnelTitle">Personnel availability</h4><button class="btn btn-ghost btn-sm calendar-section-action" onclick="calendarEditAvailability()">${icon('edit',14)} Edit details</button></div>
            ${cfg.officersOnDuty?.length?'<div class="calendar-personnel-list">'+cfg.officersOnDuty.map((name,i)=>{const status=cfg.officerStatuses?.[i]||'On Duty';return '<div class="calendar-personnel-row"><span class="calendar-personnel-name">'+icon('userc',15)+'<span>'+escapeHtml(name)+'</span></span><span class="calendar-personnel-status '+calendarPersonnelStatusClass(status)+'"><i aria-hidden="true"></i>'+escapeHtml(status)+'</span></div>';}).join('')+'</div>':'<p class="calendar-personnel-empty">Not assigned</p>'}
          </section>
          <section class="calendar-availability-section calendar-id-hours-section" aria-labelledby="calendarServiceTitle"><div class="calendar-section-head"><h4 id="calendarServiceTitle">Student ID appointment hours</h4></div><p class="calendar-id-hours-summary">${icon('clock',15)}<span>${cfg.studentIdSlots==null?'All available office appointment times':cfg.studentIdSlots.length?calendarStudentIdWindows(cfg.studentIdSlots).join('; '):'No times available'}</span></p></section>
        </div>
      </div>
    </div>`;
}
function calendarPersonnelStatusClass(status) {
  return ({'On Duty':'is-on-duty','On Break':'is-on-break','Off Duty':'is-off-duty','Unavailable':'is-unavailable'})[status] || 'is-other-status';
}
function calendarStudentIdWindows(slots) {
  const ranges=[];
  for(const time of [...new Set(slots||[])].sort()) {
    const [hour,minute]=time.split(':').map(Number),start=hour*60+minute,last=ranges[ranges.length-1];
    if(last&&last.end===start)last.end+=30;else ranges.push({start,end:start+30});
  }
  const format=minutes=>String(Math.floor(minutes/60)).padStart(2,'0')+':'+String(minutes%60).padStart(2,'0');
  return ranges.map(range=>OfficeCalendar.clock(format(range.start))+' to '+OfficeCalendar.clock(format(range.end)));
}
function calendarEditAvailability() {
  const cfg=OfficeCalendar.get(); calendarDisplayedConfig=cfg;
  const ranges=[];
  for(const time of (cfg.studentIdSlots||[]).slice().sort()) {
    const [h,m]=time.split(':').map(Number), minutes=h*60+m, last=ranges[ranges.length-1];
    if(last && last.end===minutes) last.end+=30; else ranges.push({start:minutes,end:minutes+30});
  }
  const choices=ranges.length?ranges.map(range=>calendarIdTimeRow(range.start,range.end)).join(''):calendarIdTimeRow();
  openModal('Edit availability details', '<section class="calendar-duty-section"><div class="calendar-duty-heading"><h4>Personnel availability</h4></div><div class="calendar-duty-columns" aria-hidden="true"><span>Full name</span><span>Status</span><span></span></div><div id="calOfficers" class="calendar-duty-editor">'+(cfg.officersOnDuty?.length?cfg.officersOnDuty:['']).map((name,i)=>calendarDutyRow(name,cfg.officerStatuses?.[i]||'On Duty')).join('')+'</div><button type="button" class="btn btn-ghost btn-sm calendar-duty-add" onclick="calendarAddDuty()">'+icon('plus',13)+' Add personnel</button></section><section class="calendar-id-editor-section"><h4>Student ID appointment hours</h4><div class="field calendar-id-mode-field"><label for="calIdMode">Availability</label><select id="calIdMode" onchange="document.getElementById(&quot;calIdTimesField&quot;).hidden=this.value!==&quot;specific&quot;"><option value="all" '+(cfg.studentIdSlots==null?'selected':'')+'>All office hours</option><option value="specific" '+(cfg.studentIdSlots!=null?'selected':'')+'>Choose times</option></select></div><fieldset id="calIdTimesField" class="calendar-slot-field" '+(cfg.studentIdSlots==null?'hidden':'')+'><div id="calendarIdTimesList" class="calendar-id-times">'+choices+'</div></fieldset><p class="field-hint calendar-id-hours-note">Set hours in 30-minute steps. A student ID appointment is offered only when its whole time slot fits inside these hours. Office hours and lunch breaks still apply.</p></section>',[{label:'Cancel',cls:'btn-ghost',action:closeModal},{label:'Save changes',cls:'btn-primary',action:()=>{
    const staff=Array.from(document.querySelectorAll('#calOfficers .calendar-duty-row'),row=>({name:row.querySelector('input').value.trim(),status:row.querySelector('select').value})).filter(row=>row.name); const names=staff.map(row=>row.name);
    const slots=[];
    if(document.getElementById('calIdMode').value==='specific') for(const row of document.querySelectorAll('#calendarIdTimesList .calendar-id-time-row')) {
      const [start,end]=Array.from(row.querySelectorAll('input'),input=>input.value);
      if(!start||!end||start>=end){toast('Closing time must be after opening time.','err');return;}
      const [h,m]=start.split(':').map(Number),[eh,em]=end.split(':').map(Number);
      const from=h*60+m,to=eh*60+em;
      if((to-from)%30){toast('Choose hours in 30-minute intervals.','err');return;}
      for(let t=from;t<to;t+=30) slots.push(String(Math.floor(t/60)).padStart(2,'0')+':'+String(t%60).padStart(2,'0'));
    }
    if(names.length>30||names.some(n=>n.length>150)||new Set(names).size!==names.length){toast('Enter up to 30 distinct full names.','err');return;}
    if(document.getElementById('calIdMode').value==='specific' && (slots.length===0||slots.length>48||slots.some(t=>!/^([01]\d|2[0-3]):[0-5]\d$/.test(t))||new Set(slots).size!==slots.length)){toast('Enter available hours with up to 48 distinct appointment times.','err');return;}
    cfg.officersOnDuty=names;cfg.officerStatuses=staff.map(row=>row.status);cfg.studentIdSlots=document.getElementById('calIdMode').value==='all'?null:slots.sort();calendarConfirmSave(cfg,'Office availability');
  }}]);
}
function calendarDutyRow(name='',status='On Duty') {
  return '<div class="calendar-duty-row"><div class="field calendar-duty-name-field"><input type="text" maxlength="150" aria-label="Personnel full name" placeholder="Full name" value="'+escapeHtml(name)+'"></div><div class="field calendar-duty-status-field"><select aria-label="Personnel availability">'+['On Duty','Off Duty','On Break','Unavailable'].map(value=>'<option'+(value===status?' selected':'')+'>'+value+'</option>').join('')+'</select></div><button type="button" class="icon-btn calendar-duty-remove" aria-label="Remove personnel" title="Remove personnel" onclick="this.parentElement.remove()">'+icon('trash',14)+'</button></div>';
}
function calendarAddDuty() {
  const list=document.getElementById('calOfficers');
  if(list.children.length>=30){toast('You can add up to 30 admins.','err');return;}
  list.insertAdjacentHTML('beforeend',calendarDutyRow());list.lastElementChild.querySelector('input').focus();
}
function calendarIdTimeRow(start=null,end=null) {
  const value=minutes=>minutes===null?'':String(Math.floor(minutes/60)).padStart(2,'0')+':'+String(minutes%60).padStart(2,'0');
  return '<div class="calendar-id-time-row"><div class="form-row calendar-id-time-fields"><div class="field"><label>Opens</label><input type="time" aria-label="Student ID service opens" value="'+value(start)+'"></div><div class="field"><label>Closes</label><input type="time" aria-label="Student ID service closes" value="'+value(end)+'"></div></div><button type="button" class="btn btn-ghost btn-sm calendar-remove-id-hours" aria-label="Remove service hours" onclick="this.parentElement.remove()">Remove</button></div>';
}
function calendarAddIdTime() {
  const list=document.getElementById('calendarIdTimesList');
  if(list.children.length>=48){toast('You can add up to 48 time ranges.','err');return;}
  list.insertAdjacentHTML('beforeend',calendarIdTimeRow());list.lastElementChild.querySelector('input').focus();
}
function calendarEditHours() {
  const cfg = OfficeCalendar.get(); calendarDisplayedConfig = cfg;
  const names = ['Sunday','Monday','Tuesday','Wednesday','Thursday','Friday','Saturday'];
  openModal('Edit office hours', `<p class="field-hint calendar-hours-note">Set the weekly schedule and lunch break. Day overrides still apply.</p><div class="calendar-hours-editor"><div class="calendar-hours-columns" aria-hidden="true"><span>Day</span><span>Opening time</span><span>Closing time</span></div>${cfg.weekly.map((day,i) => `<div class="calendar-hours-row"><label class="calendar-check" for="calOpen${i}"><input type="checkbox" id="calOpen${i}" ${day.open ? 'checked' : ''} onchange="calendarToggleHours(${i})">${names[i]}</label><span class="calendar-hours-closed" ${day.open?'hidden':''}>Closed</span><div class="field calendar-hours-time-field" ${day.open?'':'hidden'}><input type="time" id="calStart${i}" aria-label="${names[i]} opening time" value="${day.start}" ${day.open ? '' : 'disabled'}></div><div class="field calendar-hours-time-field" ${day.open?'':'hidden'}><input type="time" id="calEnd${i}" aria-label="${names[i]} closing time" value="${day.end}" ${day.open ? '' : 'disabled'}></div></div>`).join('')}</div><div class="calendar-lunch-section"><label class="calendar-check" for="calLunchEnabled"><input type="checkbox" id="calLunchEnabled" ${cfg.lunch.enabled ? 'checked' : ''} onchange="calendarToggleLunch()">Lunch break</label><div class="form-row calendar-lunch-fields"><div class="field"><label for="calLunchStart">Starts</label><input type="time" id="calLunchStart" value="${cfg.lunch.start}" ${cfg.lunch.enabled ? '' : 'disabled'}></div><div class="field"><label for="calLunchEnd">Ends</label><input type="time" id="calLunchEnd" value="${cfg.lunch.end}" ${cfg.lunch.enabled ? '' : 'disabled'}></div></div></div>`, [{label:'Cancel',cls:'btn-ghost',action:closeModal},{label:'Save schedule',cls:'btn-primary',action:calendarSaveHours}]);
}
function calendarToggleHours(i) {
  const disabled = !document.getElementById('calOpen'+i).checked;
  const start=document.getElementById('calStart'+i),end=document.getElementById('calEnd'+i),row=start.closest('.calendar-hours-row'),closed=row.querySelector('.calendar-hours-closed');
  // The shared time control wraps each input, so toggle the field container rather than the input's parent.
  start.disabled=disabled;end.disabled=disabled;start.closest('.calendar-hours-time-field').hidden=disabled;end.closest('.calendar-hours-time-field').hidden=disabled;closed.hidden=!disabled;
}
function calendarToggleLunch() {
  const disabled = !document.getElementById('calLunchEnabled').checked;
  document.getElementById('calLunchStart').disabled = disabled; document.getElementById('calLunchEnd').disabled = disabled;
}
function calendarEditDay(date) {
  const cfg = OfficeCalendar.get(), existing = cfg.days[date] || OfficeCalendar.day(date,cfg);
  const dateLabel=new Date(date+'T12:00:00Z').toLocaleDateString('en-PH',{weekday:'long',month:'long',day:'numeric',year:'numeric',timeZone:'UTC'});
  // Holidays and closures from the Super Admin working calendar are read-only here.
  if (!cfg.days[date] && cfg.workingCalendarDays?.[date]) {
    const managed = cfg.workingCalendarDays[date];
    openModal('Day details', `<div class="calendar-day-editor"><p class="calendar-editor-date">${escapeHtml(dateLabel)}</p><div>${calendarStatusPill(managed.type)}</div><p class="calendar-upcoming-name">${escapeHtml(managed.name)}</p><p class="field-hint">Managed by the Super Admin in the working calendar.</p></div>`, [{label:'Close',cls:'btn-ghost',action:closeModal}]);
    return;
  }
  openModal('Edit day', `
    <div class="calendar-day-editor"><p class="calendar-editor-date">${escapeHtml(dateLabel)}</p><p class="field-hint calendar-editor-help">Set the office status for this date.</p>
    <div class="field"><label for="calType">Day status</label><select id="calType" onchange="calendarUpdateDayFields()">${['open','closed','holiday','special'].map(type => `<option value="${type}" ${existing.type === type ? 'selected' : ''}>${type === 'special' ? 'Special hours' : type[0].toUpperCase()+type.slice(1)}</option>`).join('')}</select></div>
    <div class="field" id="calNameField"><label id="calNameLabel" for="calName">Reason or note</label><input id="calName" maxlength="200" value="${escapeHtml(existing.name || '')}" placeholder="Add a reason or note"></div>
    <div class="calendar-editor-times" id="calDayTimes"><div class="field"><label for="calDayStart">Opens</label><input id="calDayStart" type="time" value="${existing.start || '08:00'}"></div><div class="field"><label for="calDayEnd">Closes</label><input id="calDayEnd" type="time" value="${existing.end || '17:00'}"></div></div></div>
    `, [
    {label:'Use weekly schedule',cls:'calendar-weekly-schedule',action:() => calendarUseWeeklySchedule(date)},
    {label:'Cancel',cls:'btn-ghost',action:closeModal},
    {label:'Save day',cls:'btn-primary',action:() => {
      const type = document.getElementById('calType').value, name = document.getElementById('calName').value.trim();
      if (['closed','holiday'].includes(type) && !name) {toast('Enter a reason or holiday name.','err');return;}
      cfg.days[date] = {type,name};
      if (type === 'special') {
        const start = document.getElementById('calDayStart').value, end = document.getElementById('calDayEnd').value;
        if (!start || !end || start >= end) {toast('Closing time must be after opening time.','err');return;}
        Object.assign(cfg.days[date],{start,end});
      }
      calendarConfirmSave(cfg,date);
    }}]);
  calendarUpdateDayFields();
}
function calendarUpdateDayFields() {
  const type=document.getElementById('calType').value;
  document.getElementById('calNameField').hidden=type==='open';
  document.getElementById('calDayTimes').hidden=type!=='special';
  const label=document.getElementById('calNameLabel'),input=document.getElementById('calName');
  label.textContent=type==='holiday'?'Holiday name':type==='closed'?'Reason for closure':'Note (optional)';
  input.placeholder=type==='holiday'?'Enter holiday name':type==='closed'?'Enter a reason':'Add a note';
}
function calendarUseWeeklySchedule(date) {
  const cfg = OfficeCalendar.get();
  delete cfg.days[date];
  calendarConfirmSave(cfg,date);
}
function calendarSaveHours() {
  const cfg = JSON.parse(JSON.stringify(calendarDisplayedConfig || OfficeCalendar.get()));
  cfg.weekly = cfg.weekly.map((_,i) => ({open:document.getElementById(`calOpen${i}`).checked,start:document.getElementById(`calStart${i}`).value,end:document.getElementById(`calEnd${i}`).value}));
  cfg.lunch = {enabled:document.getElementById('calLunchEnabled').checked,start:document.getElementById('calLunchStart').value,end:document.getElementById('calLunchEnd').value};
  if ([...cfg.weekly,cfg.lunch].some(range => !range.start || !range.end || range.start >= range.end)) {toast('Each closing time must be after its opening time.','err');return;}
  calendarConfirmSave(cfg,'Office hours');
}
function calendarAffected(cfg,target) {
  const singleDay = /^\d{4}-\d{2}-\d{2}$/.test(target);
  return loadDB().appointments.filter(a => a.date >= OfficeCalendar.parts().date && (!singleDay || a.date === target) && ['Requested','Booked'].includes(a.status) && (() => {
    if (!a.time) return !OfficeCalendar.intervals(a.date,cfg).length;
    const match = /^(\d{1,2}):(\d{2})\s*(AM|PM)?$/i.exec(a.time);
    if (!match) return false;
    let hour = Number(match[1]); if (match[3]) hour = hour % 12 + (/PM/i.test(match[3]) ? 12 : 0);
    const time = `${String(hour).padStart(2,'0')}:${match[2]}`;
    const now=OfficeCalendar.parts();
    if(a.date===now.date&&time<=now.time)return false;
    return OfficeCalendar.at(a.date,time).open && !OfficeCalendar.at(a.date,time,cfg).open;
  })());
}
function calendarConfirmSave(cfg,target) {
  if (calendarBusy) return;
  const affected = calendarAffected(cfg,target);
  if (!affected.length) {calendarPersist(cfg,target,affected,'keep');return;}
  openModal('Existing bookings are affected', `<div class="calendar-affected"><p class="calendar-affected-notice"><strong>${affected.length} ${affected.length===1?'booking':'bookings'}</strong> fall within the new closure or lunch hours.</p><p class="field-hint">Visitors retain their bookings until an Admin changes them.</p><div class="calendar-affected-list">${affected.map(a => `<div class="calendar-affected-item"><strong>${escapeHtml(a.name || 'Visitor')}</strong><span>${escapeHtml(a.date+' · '+a.time)}</span><span class="calendar-affected-reference">${escapeHtml(a.visitId || a.code || '')}</span></div>`).join('')}</div></div>`,[
    {label:'Go back',cls:'btn-ghost',action:closeModal},
    {label:'Save & keep bookings',cls:'btn-ghost',action:() => calendarPersist(cfg,target,affected,'keep')},
    {label:'Save & review bookings',cls:'btn-primary',action:() => calendarPersist(cfg,target,affected,'review')}
  ]);
}
async function calendarPersist(cfg,target,affected,decision) {
  if (calendarBusy) return; calendarBusy = true;
  try {
    await OfficeCalendar.save(cfg,{affected:affected.length,decision});
    const db = loadDB();
    logActivity(db,currentUser,`Changed calendar ${target}; ${affected.length} booking(s) affected; ${decision}`,{category:'Settings',target,changes:[{field:'Calendar',from:'Revision '+cfg.revision,to:'Revision '+(cfg.revision+1)}]});
    saveDB(db); closeModal(); renderCalendar(); toast('Calendar saved.'+(affected.length?' '+affected.length+' booking(s) '+(decision==='review'?'flagged for review.':'kept as scheduled.'):' No existing bookings affected.'),'ok');
    if (decision === 'review') {navigate('appointments');if(typeof renderAppointments==='function')await renderAppointments(true); if (affected[0]) openApptDetail(affected[0].id);}
  } catch (error) {toast(escapeHtml(error.message),'err'); await OfficeCalendar.refresh();}
  finally {calendarBusy = false;}
}

if (typeof window !== 'undefined') window.addEventListener('office-calendar-change', () => { if (typeof state_view !== 'undefined' && state_view === 'appointments' && !document.getElementById('activeModal')) renderApptTable(); calendarAppointmentWarning(); });
