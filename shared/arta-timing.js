(function (root) {
  const esc = value => String(value ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
  const date = value => value ? esc(new Date(value).toLocaleString('en-PH', {timeZone:'Asia/Manila', dateStyle:'medium', timeStyle:'short'})) : 'Not available';
  const duration = value => value == null ? 'Not available' : `${Math.floor(value / 3600)}h ${Math.floor(value % 3600 / 60)}m`;
  const labels={within_deadline:'Within Deadline',approaching:'Approaching Deadline',due_today:'Due Today',overdue:'Overdue',completed_within_deadline:'Completed Within Deadline',completed_beyond_deadline:'Completed Beyond Deadline',review_required:'For Verification',unavailable:'Processing Status Unavailable',overdue_unassigned:'Overdue without assigned personnel'};
  const label = value => labels[value] || 'Processing Status Unavailable';
  const extensionLabel = (entry, timingStatus) => {
    if (!entry || entry.decision === 'pending') return 'Pending Approval';
    if (entry.decision === 'reject') return 'Disapproved';
    if (entry.effective) return timingStatus && timingStatus !== 'calculated' ? 'For Verification' : 'Extension Granted';
    if (entry.noticeStatus === 'sent') return 'Awaiting Acknowledgment';
    if (['failed','uncertain','superseded','cancelled'].includes(entry.noticeStatus)) return 'Extension Not Effective';
    return 'Awaiting Applicant Notice';
  };
  const row = (label, value) => `<div class="kv"><span>${label}</span><span>${value}</span></div>`;
  const period = t => {
    const legacy = Number(t.processingTime) || 0, unit = t.processingUnit || '';
    const parts = t.processingDuration && typeof t.processingDuration === 'object' ? t.processingDuration : {
      workingDays: unit === 'Working Days' ? legacy : 0,
      hours: unit === 'Hours' ? legacy : 0,
      minutes: unit === 'Minutes' ? legacy : 0
    };
    return [['workingDays', 'working day'], ['hours', 'hour'], ['minutes', 'minute']]
      .filter(([key]) => Number(parts[key]) > 0)
      .map(([key, label]) => `${Number(parts[key])} ${label}${Number(parts[key]) === 1 ? '' : 's'}`).join(', ');
  };
  function render(t,monitorState) {
    if (!t) return '<p class="field-hint">Timing information is unavailable.</p>';
    monitorState=t.monitorState || monitorState;
    const status = monitorState ? label(monitorState) : t.status !== 'calculated' ? label(t.status === 'review_required' ? 'review_required' : 'unavailable') : t.completedAt ? (t.overdue ? 'Completed Beyond Deadline' : 'Completed Within Deadline') : (t.overdue ? 'Overdue' : 'Within Deadline');
    const terminal=t.timingStopped?(t.terminalStatus==='Cancelled'?'Cancelled':'Disapproved'):null;
    const applicable=t.applicableDeadline||t.extendedDeadline||t.correctedDeadline||t.originalDeadline;
    const reliable=t.status==='calculated' && !['review_required','unavailable'].includes(monitorState);
    const assessment=t.statutoryLimitAssessment,assessmentLabels={within_limit:'Within statutory working-day limit',within_cap:'Within statutory working-day limit',exceeds_cap:'Exceeds statutory working-day limit',not_assessed:'Not assessed'};
    const assessmentText=assessment?`${assessmentLabels[assessment.status]||'Not assessed'}${assessment.scope==='local_test_only'?' (local testing only; not official)':''}${assessment.reason?' — '+assessment.reason:''}`:null;
    return row('Processing Status', `<strong>${esc(status)}</strong>`) + (t.reason ? row('Reason',esc(t.reason)) : '') +
      (t.prescribedDeadlineStatus?row('Prescribed deadline calculation',esc(t.prescribedDeadlineStatus==='calculated'?'Available':t.prescribedDeadlineStatus==='review_required'?'Needs verification':'Unavailable')):'')+(assessmentText?row('Statutory-limit assessment',esc(assessmentText)):'')+row('Service classification',esc(t.classification || 'Not verified')) + (t.transactionType ? row('Type of transaction',esc(t.transactionType)) : '') + row('Prescribed processing period',esc(period(t) || 'Not verified')) +
      (t.receivedAt?row('Date received',date(t.receivedAt)):'')+(terminal?row('Transaction ended',`${esc(terminal)} · ${date(t.terminalAt)}`):'')+row('Processing start',date(t.processingStart)) + row('Original deadline',date(t.originalDeadline)) + (t.correctedDeadline ? row('Corrected deadline',date(t.correctedDeadline)) : '') + (t.extendedDeadline ? row('Extended deadline',date(t.extendedDeadline)) : '') + (applicable?row('Applicable deadline',date(applicable)):'') +
      (reliable&&!t.completedAt&&!t.timingStopped&&t.remainingWorkingSeconds!=null?row('Remaining working time',duration(t.remainingWorkingSeconds)):'')+(reliable&&t.elapsedWorkingSeconds!=null?row('Elapsed working time',duration(t.elapsedWorkingSeconds)):'')+(t.completedAt?row('Date completed',date(t.completedAt)):'')+(reliable&&t.overdue&&t.overdueWorkingSeconds!=null?row('Overdue working time',duration(t.overdueWorkingSeconds)):'')+
      ((t.correctedDeadline || t.extendedDeadline) && t.originalOverdue ? row('Original deadline overdue',duration(t.originalOverdueWorkingSeconds)) : '');
  }
  async function load(element, kind, id, request, monitorState) {
    try { const data=await request('/personnel-assignments/'+encodeURIComponent(kind)+'/'+encodeURIComponent(id)+'/timing'); if(element.isConnected)element.innerHTML=render(data.artaTiming,monitorState); }
    catch(error) { if(element.isConnected)element.innerHTML='<p class="field-hint">'+esc(error.message || 'Timing information is unavailable.')+'</p>'; }
  }
  root.ArtaTiming = {render,load,esc,date,duration,period,label,extensionLabel};
})(window);
