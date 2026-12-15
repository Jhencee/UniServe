// Daily Walk-in and Appointment intake limits, shared by the Admin and Super Admin panels.
// The server (/capacity-limits) enforces the limits and the revision check; this dialog
// only shows the counts and edits the configured values.
(function () {
  const MAX = 5000;
  const text = value => value === null || value === undefined ? 'No daily limit' : String(value);
  const fieldIssue = value => {
    const raw = String(value || '').trim();
    if (!raw) return '';
    if (!/^\d+$/.test(raw)) return 'Enter a whole number, or leave blank for no daily limit.';
    const number = Number(raw);
    return number < 1 || number > MAX ? `Enter a number from 1 to ${MAX}, or leave blank for no daily limit.` : '';
  };
  const toLimit = value => { const raw = String(value || '').trim(); return raw ? Number(raw) : null; };

  function summaryHtml(data) {
    const walk = data.walkIn || {}, appt = data.appointment || {};
    const remaining = (limit, left) => limit === null || limit === undefined ? 'Unlimited' : String(left);
    return `<div class="capacity-summary" role="group" aria-label="Today's intake">
      <div class="capacity-summary-item${walk.full ? ' is-full' : ''}"><span>Walk-ins today</span><strong>${escapeHtml(String(walk.registered ?? 0))} registered</strong><small>Limit: ${escapeHtml(text(walk.limit))} &middot; Remaining: ${escapeHtml(remaining(walk.limit, walk.remaining))}</small>${walk.full ? '<small class="capacity-full">Full: new walk-ins are blocked</small>' : ''}</div>
      <div class="capacity-summary-item${appt.full ? ' is-full' : ''}"><span>Appointments on ${escapeHtml(appt.date || '')}</span><strong>${escapeHtml(String(appt.booked ?? 0))} booked</strong><small>Limit: ${escapeHtml(text(appt.limit))} &middot; Remaining: ${escapeHtml(remaining(appt.limit, appt.remaining))}</small>${appt.full ? '<small class="capacity-full">Full: this date is closed to new requests</small>' : ''}</div>
    </div>`;
  }

  async function open() {
    let data;
    try { data = await UniServeUX.request('/capacity-limits'); }
    catch (error) { toast(escapeHtml(error.message), 'err'); return; }
    const limits = data.limits || {};
    openModal('Daily intake capacity', `<div class="capacity-settings">
      <p class="field-hint">Walk-in and appointment limits are separate. Cancelled visits free their place. Counts restart each operating day; past records are kept.</p>
      <div id="capacitySummary">${summaryHtml(data)}</div>
      <div class="field"><label for="capacityDate">Check appointments for date</label><input id="capacityDate" type="date" value="${escapeHtml(data.appointment?.date || '')}"></div>
      <div class="form-row">
        <div class="field" id="fwCapacityWalkIn"><label for="capacityWalkIn">Maximum walk-ins per day</label><input id="capacityWalkIn" type="number" inputmode="numeric" min="1" max="${MAX}" step="1" placeholder="No daily limit" value="${limits.walkIn ?? ''}" aria-describedby="capacityWalkInError"><div class="field-error" id="capacityWalkInError" role="alert"></div></div>
        <div class="field" id="fwCapacityAppointment"><label for="capacityAppointment">Maximum appointments per day</label><input id="capacityAppointment" type="number" inputmode="numeric" min="1" max="${MAX}" step="1" placeholder="No daily limit" value="${limits.appointment ?? ''}" aria-describedby="capacityAppointmentError"><div class="field-error" id="capacityAppointmentError" role="alert"></div></div>
      </div>
      <p class="field-hint">Leave a field blank for no daily limit. Lowering a limit never cancels visits already registered.</p>
    </div>`, [
      { label: 'Cancel', cls: 'btn-ghost', action: closeModal },
      { label: 'Save limits', cls: 'btn-primary', action: save },
    ]);
    const walkInput = document.getElementById('capacityWalkIn'), apptInput = document.getElementById('capacityAppointment'), saveButton = document.getElementById('modalBtn1');
    const initial = [walkInput.value, apptInput.value].join('|');
    let busy = false;
    const check = () => {
      let ok = true;
      for (const [input, wrap] of [[walkInput, 'fwCapacityWalkIn'], [apptInput, 'fwCapacityAppointment']]) {
        const issue = fieldIssue(input.value), field = document.getElementById(wrap);
        field.classList.toggle('has-error', !!issue); field.querySelector('.field-error').textContent = issue;
        input.setAttribute('aria-invalid', String(!!issue)); ok = ok && !issue;
      }
      const changed = [walkInput.value, apptInput.value].join('|') !== initial;
      saveButton.disabled = busy || !ok || !changed;
      saveButton.title = !ok ? 'Fix the highlighted limits first.' : !changed ? 'Change a limit to save.' : '';
      return ok && changed;
    };
    [walkInput, apptInput].forEach(input => input.addEventListener('input', check));
    check();
    document.getElementById('capacityDate').addEventListener('change', async event => {
      try { const fresh = await UniServeUX.request('/capacity-limits?date=' + encodeURIComponent(event.target.value)); data.appointment = fresh.appointment; data.walkIn = fresh.walkIn; document.getElementById('capacitySummary').innerHTML = summaryHtml(data); }
      catch (error) { toast(escapeHtml(error.message), 'err'); }
    });
    async function save() {
      if (busy || !check()) return;
      busy = true; saveButton.disabled = true; saveButton.textContent = 'Saving...';
      try {
        await UniServeUX.request('/capacity-limits', 'PUT', { walkInDailyLimit: toLimit(walkInput.value), appointmentDailyLimit: toLimit(apptInput.value), revision: data.revision });
        closeModal(); toast('Daily intake capacity updated.', 'ok');
        window.dispatchEvent(new CustomEvent('uniserve:capacity-updated'));
      } catch (error) {
        toast(escapeHtml(error.message), 'err');
        if (error.status === 409) { closeModal(); open(); return; }
        busy = false; if (saveButton.isConnected) { saveButton.textContent = 'Save limits'; check(); }
      }
    }
  }

  window.DailyCapacityUI = { open, fieldIssue, summaryHtml };
})();
