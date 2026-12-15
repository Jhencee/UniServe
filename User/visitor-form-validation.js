// Live validation and submit-button state for the visitor walk-in and
// appointment forms. Field rules live in user.js (visitorFieldIssue) so the
// same checks run here, on submission and in tests; the server re-validates.
(function () {
  const FIELD_RE = /^(q|bk)(First|Last|IdNum|IdType|Contact|Email)$/;
  const touched = new Set();
  const content = () => document.getElementById('visitorContent');
  const isStudent = () => visitVisitorType === 'Student';
  const wrapId = (prefix, suffix) => 'fw' + prefix.charAt(0).toUpperCase() + prefix.slice(1) + suffix;

  function checkField(prefix, suffix) {
    const issue = visitorFieldIssue(prefix, suffix, isStudent());
    markField(wrapId(prefix, suffix), !issue, issue);
    return !issue;
  }

  function appointmentFilesMissing() {
    const svc = visitSelectedService;
    if (!svc) return false;
    if (!scheduleAttachments.length && !Array.isArray(svc.appointmentRequirements) && !appointmentHasOnlyPaymentProofRequirements(svc)) return true;
    return missingAppointmentRequirements(svc, scheduleAttachments).length > 0;
  }

  function missingItems(prefix) {
    const missing = visitorFieldSuffixes(isStudent())
      .filter(suffix => document.getElementById(prefix + suffix) && visitorFieldIssue(prefix, suffix, isStudent()))
      .map(suffix => VISITOR_FIELD_LABELS[suffix]);
    if (prefix === 'q') {
      const acks = [...document.querySelectorAll('#qRequirementAcks [data-requirement-ack]')];
      if (acks.some(input => !input.checked)) missing.push('requirement confirmations');
    } else {
      if (!document.getElementById('bkDate')?.value) missing.push('preferred date');
      if (!document.getElementById('bkTime')?.value) missing.push('time slot');
      if (appointmentFilesMissing()) missing.push('requirement files');
    }
    if (!document.getElementById(prefix + 'TermsAccepted')?.checked) missing.push('acceptance of the Terms & Conditions');
    return missing;
  }

  function refresh() {
    const root = content();
    const button = root && root.querySelector('[data-visitor-submit]');
    if (!button || button.dataset.busy === '1') return;
    const prefix = button.dataset.visitorSubmit, missing = missingItems(prefix);
    button.disabled = missing.length > 0;
    button.setAttribute('aria-disabled', String(missing.length > 0));
    const hint = document.getElementById(prefix + 'SubmitHint');
    if (hint) hint.textContent = missing.length ? 'To continue, complete: ' + missing.join(', ') + '.' : '';
  }

  // Show every field error at once, e.g. when Enter is pressed on an incomplete form.
  function revealAll(prefix) {
    visitorFieldSuffixes(isStudent()).forEach(suffix => { if (document.getElementById(prefix + suffix)) { touched.add(prefix + suffix); checkField(prefix, suffix); } });
    if (prefix === 'q' && document.getElementById('qRequirementAcks')) {
      const ok = [...document.querySelectorAll('#qRequirementAcks [data-requirement-ack]')].every(input => input.checked);
      markField('qRequirementAcks', ok, 'Confirm each requirement before continuing.');
    }
    const terms = document.getElementById(prefix + 'TermsAccepted'), status = document.getElementById(prefix + 'TermsStatus');
    if (terms && !terms.checked && status) status.textContent = 'Please accept the Terms & Conditions before continuing.';
    refresh();
    if (typeof focusFirstError === 'function') focusFirstError();
  }

  document.addEventListener('focusout', event => {
    const match = FIELD_RE.exec(event.target.id || '');
    if (!match || !content()?.contains(event.target)) return;
    // Leave empty untouched fields quiet until the visitor has typed something.
    if (!event.target.value.trim() && !touched.has(event.target.id) && match[2] !== 'IdType') return;
    touched.add(event.target.id);
    checkField(match[1], match[2]);
  });
  ['input', 'change'].forEach(type => document.addEventListener(type, event => {
    if (!content()?.contains(event.target)) return;
    const match = FIELD_RE.exec(event.target.id || '');
    if (match) {
      const wrap = document.getElementById(wrapId(match[1], match[2]));
      // Re-check as the visitor types once a field has been visited, so a fixed
      // field loses its error immediately.
      if (touched.has(event.target.id) || wrap?.classList.contains('has-error') || type === 'change') { touched.add(event.target.id); checkField(match[1], match[2]); }
    }
    if (event.target.matches?.('[data-requirement-ack]') && document.getElementById('qRequirementAcks')?.classList.contains('has-error')) {
      markField('qRequirementAcks', [...document.querySelectorAll('#qRequirementAcks [data-requirement-ack]')].every(input => input.checked), 'Confirm each requirement before continuing.');
    }
    refresh();
  }));

  window.VisitorFormValidation = { refresh, revealAll, missingItems, clearTouched: () => touched.clear() };
  refresh();
})();

// Unsubmitted visitor details must not come back through Back/Forward (bfcache).
function discardUnsubmittedVisitorDetails() {
  clearVisitorDraft(); scheduleAttachments = []; documentsChecklist.clear(); globalThis.VisitorFormValidation?.clearTouched();
  document.querySelectorAll('#visitorContent .visit-details-form input, #visitorContent .visit-details-form select, #visitorContent .visit-details-form textarea').forEach(input => {
    if (input.type === 'hidden') return;
    if (input.type === 'checkbox' || input.type === 'radio') input.checked = false; else input.value = '';
  });
  if (document.querySelector('#activeModal .cf-sum, #activeModal .visitor-terms-content')) closeModal();
}
window.addEventListener('pagehide', discardUnsubmittedVisitorDetails);
window.addEventListener('pageshow', event => {
  if (!event.persisted) return;
  discardUnsubmittedVisitorDetails();
  if (visitorView === 'visit' && !visitorHubOpen && ['walkin','schedule'].includes(visitStep)) renderVisitScreen();
});

// Idle visitors: after 30 minutes without activity, end the verified email
// session (server side too) and discard any unsubmitted form details.
const VISITOR_IDLE_LIMIT_MS = 30 * 60 * 1000;
let visitorLastActivity = Date.now();
['pointerdown','keydown','touchstart','wheel'].forEach(type => document.addEventListener(type, () => { visitorLastActivity = Date.now(); }, { passive: true, capture: true }));
function checkVisitorIdle() {
  if (Date.now() - visitorLastActivity < VISITOR_IDLE_LIMIT_MS) return false;
  const token = sessionStorage.getItem('ossuniserve_visitor_token');
  const onForm = visitorView === 'visit' && !visitorHubOpen && ['walkin','schedule'].includes(visitStep);
  if (!token && !onForm) return false;
  visitorLastActivity = Date.now();
  if (token) {
    fetch((globalThis.UniServeConfig?.apiBase||'http://127.0.0.1:8000/api') + '/visitor/logout', { method: 'POST', keepalive: true, headers: { Accept: 'application/json', 'X-Visitor-Token': token } }).catch(() => {});
    sessionStorage.removeItem('ossuniserve_visitor_token');
  }
  discardUnsubmittedVisitorDetails();
  if (onForm || visitorView === 'history') { historyFlow = null; showVisitorHub(); }
  toast('You were inactive for 30 minutes. ' + (token ? 'Verify your email again to continue.' : 'Unsubmitted details were cleared.'));
  return true;
}
setInterval(checkVisitorIdle, 60000);
document.addEventListener('visibilitychange', () => { if (document.visibilityState === 'visible') checkVisitorIdle(); });
