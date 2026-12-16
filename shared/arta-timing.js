(function (root) {
  const esc = value => String(value ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
  const date = value => value ? esc(new Date(value).toLocaleString('en-PH', {timeZone:'Asia/Manila', dateStyle:'medium', timeStyle:'short'})) : 'Not available';
  const duration = value => value == null ? 'Not available' : `${Math.floor(value / 3600)}h ${Math.floor(value % 3600 / 60)}m`;
  const labels={within_deadline:'Within Deadline',approaching:'Approaching Deadline',due_today:'Due Today',overdue:'Overdue',completed_within_deadline:'Completed Within Deadline',completed_beyond_deadline:'Completed Beyond Deadline',review_required:'For Verification',unavailable:'Processing Status Unavailable',overdue_unassigned:'Overdue without assigned personnel'};
  const label = value => labels[value] || 'Processing Status Unavailable';
  // Compact wording for table cells; the full label is kept as the hover title.
  const shortLabels={within_deadline:'On track',approaching:'Approaching',due_today:'Due today',overdue:'Overdue',completed_within_deadline:'Completed on time',completed_beyond_deadline:'Completed late',review_required:'For verification',unavailable:'Unavailable',overdue_unassigned:'Overdue, unassigned'};
  const shortLabel = value => shortLabels[value] || 'Unavailable';
  const tone = value => ({overdue:'danger',overdue_unassigned:'danger',completed_beyond_deadline:'danger',approaching:'warn',due_today:'warn',within_deadline:'ok',completed_within_deadline:'ok'})[value] || 'neutral';
  // Status badge with the overdue time as plain text on a second line.
  const statusText = item => { const state=item?.state||'unavailable'; const time=state==='overdue'&&item?.timing?.overdueWorkingSeconds!=null?'<span class="status-text-sub">'+esc(duration(item.timing.overdueWorkingSeconds))+' overdue</span>':''; return '<span class="pill pill-'+(({danger:'danger',warn:'warn',ok:'ok'})[tone(state)]||'info')+'" title="'+esc(label(state))+'">'+esc(shortLabel(state))+'</span>'+time; };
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
    const rawState=monitorState || (t.status !== 'calculated' ? (t.status === 'review_required' ? 'review_required' : 'unavailable') : t.completedAt ? (t.overdue ? 'completed_beyond_deadline' : 'completed_within_deadline') : (t.overdue ? 'overdue' : 'within_deadline'));
    const operationalLabels={within_deadline:'Within Operational Deadline',approaching:'Approaching Operational Deadline',due_today:'Operational Deadline Due Today',overdue:'Operationally Overdue',completed_within_deadline:'Completed Within Operational Deadline',completed_beyond_deadline:'Completed Beyond Operational Deadline'};
    const status=t.countingPolicyScope==='operational'?(operationalLabels[rawState]||label(rawState)):label(rawState);
    const terminal=t.timingStopped?(t.terminalStatus==='Cancelled'?'Cancelled':'Disapproved'):null;
    const applicable=t.applicableDeadline||t.extendedDeadline||t.correctedDeadline||t.originalDeadline;
    const reliable=t.status==='calculated' && !['review_required','unavailable'].includes(monitorState);
    const assessment=t.statutoryLimitAssessment,assessmentLabels={within_limit:'Within statutory working-day limit',within_cap:'Within statutory working-day limit',exceeds_cap:'Exceeds statutory working-day limit',not_assessed:'Not assessed'};
    const assessmentText=assessment?`${assessmentLabels[assessment.status]||'Not assessed'}${assessment.scope==='local_test_only'?' (local testing only; not official)':''}${assessment.reason?' — '+assessment.reason:''}`:null;
    return row('Processing Status', `<strong>${esc(status)}</strong>`) + (t.reason ? row('Reason',esc(t.reason)) : '') +
      (t.prescribedDeadlineStatus?row(t.countingPolicyScope==='operational'?'Operational deadline calculation':'Prescribed deadline calculation',esc(t.prescribedDeadlineStatus==='calculated'?(t.countingPolicyScope==='operational'?'Available · office operational policy':'Available'):t.prescribedDeadlineStatus==='review_required'?'Needs verification':'Unavailable')):'')+(t.countingPolicyScope==='operational'?row('Deadline basis','Office calendar operational policy · not an official ARTA interpretation'): '')+(assessmentText?row('Statutory-limit assessment',esc(assessmentText)):'')+row('Service classification',esc(t.classification || 'Not verified')) + (t.transactionType ? row('Type of transaction',esc(t.transactionType)) : '') + row('Prescribed processing period',esc(period(t) || 'Not verified')) +
      (t.receivedAt?row('Date received',date(t.receivedAt)):'')+(terminal?row('Transaction ended',`${esc(terminal)} · ${date(t.terminalAt)}`):'')+row('Processing start',date(t.processingStart)) + row('Original deadline',date(t.originalDeadline)) + (t.correctedDeadline ? row('Corrected deadline',date(t.correctedDeadline)) : '') + (t.extendedDeadline ? row('Extended deadline',date(t.extendedDeadline)) : '') + (applicable?row('Applicable deadline',date(applicable)):'') +
      (reliable&&!t.completedAt&&!t.timingStopped&&t.remainingWorkingSeconds!=null?row('Remaining working time',duration(t.remainingWorkingSeconds)):'')+(reliable&&t.elapsedWorkingSeconds!=null?row('Elapsed working time',duration(t.elapsedWorkingSeconds)):'')+(t.completedAt?row(({document_issued:'Processing completed (document issued)',document_sent:'Processing completed (soft copy sent)',approved:'Processing completed (final approval)'})[t.processingEndEvent]||'Processing completed',date(t.completedAt)):(t.processingRoute==='digital'&&!t.timingStopped?row('Processing completed','When the soft copy is sent'):t.processingRoute==='physical'&&!t.timingStopped?row('Processing completed','When the signed document is officially issued'):''))+(t.endEventNote?row('Completion event',esc(t.endEventNote)):'')+(t.disapproval?row('Written disapproval',esc([t.disapproval.reason,t.disapproval.by?'by '+t.disapproval.by:'',t.disapproval.supervisorApproval?.immediateSupervisor?'approved by '+t.disapproval.supervisorApproval.immediateSupervisor:''].filter(Boolean).join(' · ')||'Recorded')):'')+(t.documentReadyAt&&t.documentReadyAt!==t.completedAt?row('Document ready (prepared, not yet issued)',date(t.documentReadyAt)):'')+(t.awaitingRelease?row('Release to client','Awaiting collection (not counted as processing time)'):'')+(t.releasedAt&&t.releasedAt!==t.completedAt?row('Released to client',date(t.releasedAt)):'')+(reliable&&t.overdue&&t.overdueWorkingSeconds!=null?row('Overdue working time',duration(t.overdueWorkingSeconds)):'')+
      ((t.correctedDeadline || t.extendedDeadline) && t.originalOverdue ? row('Original deadline overdue',duration(t.originalOverdueWorkingSeconds)) : '')+
      (t.automaticApproval&&['potentially_eligible','overdue_undetermined','overdue_not_covered'].includes(t.automaticApproval.status)?row('Section 10 eligibility assessment',esc(({potentially_eligible:'Overdue · potentially eligible. ',overdue_undetermined:'Overdue · coverage undetermined. ',overdue_not_covered:'Overdue · not covered. '})[t.automaticApproval.status]+(t.automaticApproval.reason||'')+' '+(t.automaticApproval.note||''))):'')+
      (t.issuanceSource==='historical_reconciliation'?row('Issuance record','Reconciled from documentary evidence after the event'):'');
  }
  async function load(element, kind, id, request, monitorState) {
    try { const data=await request('/personnel-assignments/'+encodeURIComponent(kind)+'/'+encodeURIComponent(id)+'/timing'); if(element.isConnected)element.innerHTML=render(data.artaTiming,monitorState); }
    catch(error) { if(element.isConnected)element.innerHTML='<p class="field-hint">'+esc(error.message || 'Timing information is unavailable.')+'</p>'; }
  }
  root.ArtaTiming = {render,load,esc,date,duration,period,label,shortLabel,statusText,extensionLabel};
})(window);
