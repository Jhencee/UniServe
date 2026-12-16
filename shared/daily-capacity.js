// Daily intake capacity, shared by the Admin and Super Admin panels.
// The server calculates capacity from configured office resources and enforces every limit, pause and revision
// check; this dialog shows the figures for a selected date and edits the settings the signed-in role may change.
(function () {
  const MAX = 5000, MAX_COUNTERS = 50;
  const esc = value => escapeHtml(String(value ?? ''));
  const wholeIssue = (value, min, max, blank) => {
    const raw = String(value || '').trim();
    if (!raw) return '';
    if (!/^\d+$/.test(raw)) return `Enter a whole number${blank ? ', or leave blank ' + blank : ''}.`;
    const number = Number(raw);
    return number < min || number > max ? `Enter a number from ${min} to ${max}${blank ? ', or leave blank ' + blank : ''}.` : '';
  };
  const fieldIssue = value => wholeIssue(value, 1, MAX, 'for automatic capacity');
  const toNumber = value => { const raw = String(value || '').trim(); return raw ? Number(raw) : null; };
  const dateLabel = date => date ? new Date(date + 'T12:00:00Z').toLocaleDateString('en-PH', { weekday: 'short', month: 'short', day: 'numeric', year: 'numeric', timeZone: 'UTC' }) : '';

  function state(type, d) {
    if (!d.configured) return ['Not configured', 'is-warn'];
    if (type === 'walkIn' ? !d.officeOpenDay : !d.slots) return ['Office closed', 'is-muted'];
    if (d.paused) return [type === 'appointment' && d.globalPaused && !d.datePaused ? 'Paused for all dates' : 'Paused', 'is-warn'];
    if (d.full) return [type === 'walkIn' ? 'Full' : 'Fully booked', 'is-full'];
    return ['Accepting', 'is-ok'];
  }

  function card(type, d, date) {
    const [label, tone] = state(type, d);
    const counted = type === 'walkIn' ? ['Registered', d.registered] : ['Booked', d.booked];
    const override = d.override === null || d.override === undefined ? 'None' : `${d.override} (${d.overrideSource === 'date' ? 'this date only' : 'every day'})`;
    const basis = !d.configured ? 'Missing: ' + (d.missing || []).join(', ')
      : type === 'walkIn' ? `${d.counters} ${d.counters === 1 ? 'counter' : 'counters'} (${d.countersSource === 'date' ? 'set for this date' : 'default'}) × ${d.openMinutes} open minutes ÷ ${d.serviceMinutes} min per visitor${d.sharedAppointmentMinutes ? ` − ${d.sharedAppointmentMinutes} min used by appointments` : ''}`
      : `${d.slots} ${d.slots === 1 ? 'slot' : 'slots'} of ${d.slotMinutes} min × ${d.perSlot} per slot`;
    const row = (name, value) => `<div><span>${esc(name)}</span><strong>${esc(value)}</strong></div>`;
    const reasons = d.reasons || [];
    const headline = d.limit === null || d.limit === undefined
      ? `<div class="capacity-headline is-empty"><strong>—</strong><span>${d.configured ? 'No intake' : 'Capacity not set'}</span></div>`
      : `<div class="capacity-headline"><strong>${esc(d.remaining ?? 0)}</strong><span>of ${esc(d.limit)} ${type === 'walkIn' ? 'places' : 'slots'} left</span></div>`;
    const showBasis = d.configured || !reasons.length;
    return `<section class="capacity-card ${tone}" aria-label="${type === 'walkIn' ? 'Walk-ins' : 'Appointments'} on ${esc(date)}">
      <div class="capacity-card-head"><h4>${type === 'walkIn' ? 'Walk-ins' : 'Appointments'}</h4><span class="capacity-state">${esc(label)}</span></div>
      ${headline}
      <div class="capacity-facts">
        ${row(counted[0], counted[1])}
        ${row('Calculated capacity', d.configured ? d.calculated : 'Not configured')}
        ${row('Manual limit', override)}
        ${row('Limit in effect', d.limit ?? 'None (intake refused)')}
        ${row('Capacity mode', d.mode === 'manual' ? 'Manual override' : 'Automatic')}
      </div>
      ${showBasis ? `<p class="capacity-basis">${esc(basis)}</p>` : ''}
      ${reasons.length ? `<ul class="capacity-reasons">${reasons.map(r => `<li>${esc(r.text)}</li>`).join('')}</ul>` : ''}
    </section>`;
  }

  function summaryHtml(data) {
    const details = data.details || {};
    return `<div class="capacity-cards" role="group" aria-label="Capacity for ${esc(data.date || '')}">${card('walkIn', details.walkIn || {}, data.date)}${card('appointment', details.appointment || {}, data.date)}</div>`;
  }

  function numberField(id, label, value, placeholder, hint) {
    return `<div class="field capacity-stack-field" id="fw_${id}"><label for="${id}">${label}</label><input id="${id}" type="number" inputmode="numeric" min="1" step="1" placeholder="${esc(placeholder)}" value="${value ?? ''}" aria-describedby="${id}Error"><div class="field-error" id="${id}Error" role="alert"></div>${hint ? `<p class="field-hint capacity-field-hint">${hint}</p>` : ''}</div>`;
  }
  function checkField(id, label, checked, disabled) {
    return `<label class="capacity-check" for="${id}"><input id="${id}" type="checkbox" ${checked ? 'checked' : ''} ${disabled ? 'disabled' : ''}> <span>${label}</span></label>`;
  }

  function configHtml(c) {
    const field = (id, label, value, min, max, hint) => `<div class="field capacity-stack-field" id="fw_${id}"><label for="${id}">${label}</label><input id="${id}" type="number" inputmode="numeric" min="${min}" max="${max}" step="1" value="${value ?? ''}" placeholder="Not set" aria-describedby="${id}Error"><div class="field-error" id="${id}Error" role="alert"></div>${hint ? `<p class="field-hint capacity-field-hint">${hint}</p>` : ''}</div>`;
    return `<details class="capacity-config" ${c.walkInCounters && c.walkInServiceMinutes && c.appointmentCounterMode ? '' : 'open'}><summary>Capacity configuration (Super Admin)</summary>
      <p class="field-hint capacity-config-intro">These values describe the office's real resources. Walk-in registration stays closed as Not configured until they are set. Service minutes are counter time per visitor, not ARTA processing time.</p>
      <div class="capacity-config-grid">
      ${field('cfgCounters', 'Default walk-in counters', c.walkInCounters, 1, MAX_COUNTERS)}
      ${field('cfgService', 'Standard walk-in service minutes', c.walkInServiceMinutes, 1, 240)}
      <div class="field capacity-stack-field"><label for="cfgMode">Appointments are served</label><select id="cfgMode"><option value="" ${c.appointmentCounterMode ? '' : 'selected'} disabled>Choose…</option><option value="shared" ${c.appointmentCounterMode === 'shared' ? 'selected' : ''}>At the walk-in counters</option><option value="separate" ${c.appointmentCounterMode === 'separate' ? 'selected' : ''}>By separate staff</option></select></div>
      ${field('cfgSlot', 'Appointment slot minutes (5-minute steps)', c.appointmentSlotMinutes, 5, 240)}
      ${field('cfgPerSlot', 'Appointments per slot', c.appointmentsPerSlot, 1, MAX_COUNTERS)}
      ${field('cfgCutoff', 'Walk-in cutoff before closing (minutes)', c.walkInCutoffMinutes, 0, 240)}
      ${field('cfgBuffer', 'Walk-in safety buffer (minutes)', c.walkInBufferMinutes, 0, 120)}
      </div>
      <div class="capacity-inline-actions"><button type="button" class="btn btn-ghost btn-sm" id="capacitySaveConfig">Save configuration</button></div>
    </details>`;
  }

  async function open(requestedDate) {
    let data;
    const query = requestedDate ? '?date=' + encodeURIComponent(requestedDate) : '';
    try { data = await UniServeUX.request('/capacity-limits' + query); }
    catch (error) { toast(escapeHtml(error.message), 'err'); return; }
    const day = data.day || {}, config = data.config || {}, limits = data.limits || {};
    const editable = data.date >= data.today;
    const walkInPaused = day.walkInMode === 'closed';
    const standing = [limits.walkIn ? `walk-ins ${limits.walkIn}` : '', limits.appointment ? `appointments ${limits.appointment}` : ''].filter(Boolean);
    openModal('Daily intake capacity', `<div class="capacity-settings">
      <div class="field capacity-inline-field capacity-date-field"><label for="capacityDate">Date</label><input id="capacityDate" type="date" value="${esc(data.date)}"></div>
      <div id="capacitySummary">${summaryHtml(data)}</div>
      <div class="capacity-booking-row"><span>New appointment requests (all dates) <strong class="capacity-pill ${config.appointmentBookingPaused ? 'is-warn' : 'is-ok'}">${config.appointmentBookingPaused ? 'Paused' : 'Open'}</strong></span><button type="button" class="btn btn-ghost btn-sm" id="capacityToggleBooking">${config.appointmentBookingPaused ? 'Resume requests' : 'Pause requests'}</button></div>
      ${standing.length ? `<div class="capacity-standing"><p>Standing manual limit (every day): ${esc(standing.join(', '))}. A lower calculated capacity still applies.</p><div class="capacity-inline-actions">${limits.walkIn ? '<button type="button" class="btn btn-ghost btn-sm" id="capacityClearWalkIn">Walk-ins: return to automatic</button>' : ''}${limits.appointment ? '<button type="button" class="btn btn-ghost btn-sm" id="capacityClearAppointment">Appointments: return to automatic</button>' : ''}</div></div>` : ''}
      <fieldset class="capacity-day" ${editable ? '' : 'disabled'}><legend>Settings for ${esc(dateLabel(data.date))}${editable ? '' : ' (past date, view only)'}</legend>
        <div class="capacity-day-grid">
          <div class="capacity-day-group"><h5>Walk-ins</h5>
            ${numberField('capacityCounters', 'Counters serving', day.walkInCounters, config.walkInCounters ? `Default (${config.walkInCounters})` : 'Not set')}
            ${numberField('capacityWalkIn', 'Limit for this date', day.walkInLimit, 'Automatic')}
            ${checkField('capacityPauseWalkIn', 'Pause walk-in registration', walkInPaused)}
          </div>
          <div class="capacity-day-group"><h5>Appointments</h5>
            ${numberField('capacityAppointment', 'Limit for this date', day.appointmentLimit, 'Automatic')}
            ${checkField('capacityPauseAppointment', 'Pause appointment booking', day.appointmentPaused)}
          </div>
        </div>
      </fieldset>
      ${data.canConfigure ? configHtml(config) : ''}
      <p class="field-hint">Walk-in and appointment capacity are separate. A manual limit can lower capacity for a date but never raise it above the calculated capacity. Pausing or lowering a limit never cancels visits already registered; it only stops new ones until space is available.</p>
    </div>`, [
      { label: editable ? 'Cancel' : 'Done', cls: 'btn-ghost', action: closeModal },
      ...(editable ? [{ label: 'Save date settings', cls: 'btn-primary', action: saveDay }] : []),
    ]);

    const reopen = date => { closeModal(); open(date); };
    const fail = error => { toast(escapeHtml(error.message), 'err'); if (error.status === 409) reopen(data.date); };
    document.getElementById('capacityDate').addEventListener('change', event => { if (event.target.value) reopen(event.target.value); });
    document.getElementById('capacityToggleBooking').addEventListener('click', async () => {
      try { await UniServeUX.request('/capacity-appointment-booking', 'PUT', { paused: !config.appointmentBookingPaused, revision: data.revision, date: data.date }); toast(config.appointmentBookingPaused ? 'New appointment requests resumed.' : 'New appointment requests paused.', 'ok'); reopen(data.date); }
      catch (error) { fail(error); }
    });
    const clearStanding = key => async () => {
      try { await UniServeUX.request('/capacity-limits', 'PUT', { walkInDailyLimit: key === 'walkIn' ? null : limits.walkIn ?? null, appointmentDailyLimit: key === 'appointment' ? null : limits.appointment ?? null, revision: data.revision }); toast('Standing limit removed. Automatic capacity applies.', 'ok'); window.dispatchEvent(new CustomEvent('uniserve:capacity-updated')); reopen(data.date); }
      catch (error) { fail(error); }
    };
    document.getElementById('capacityClearWalkIn')?.addEventListener('click', clearStanding('walkIn'));
    document.getElementById('capacityClearAppointment')?.addEventListener('click', clearStanding('appointment'));

    const validate = fields => {
      let ok = true;
      for (const [id, check] of fields) {
        const input = document.getElementById(id), wrap = document.getElementById('fw_' + id);
        if (!input || !wrap) continue;
        const issue = check(input.value);
        wrap.classList.toggle('has-error', !!issue); wrap.querySelector('.field-error').textContent = issue; input.setAttribute('aria-invalid', String(!!issue)); ok = ok && !issue;
      }
      return ok;
    };
    const dayFields = [['capacityCounters', v => wholeIssue(v, 1, MAX_COUNTERS, 'to use the default')], ['capacityWalkIn', fieldIssue], ['capacityAppointment', fieldIssue]];
    dayFields.forEach(([id]) => document.getElementById(id)?.addEventListener('input', () => validate(dayFields)));
    let busy = false;
    async function saveDay() {
      if (busy || !validate(dayFields)) return;
      busy = true; const button = document.querySelector('#activeModal .modal-foot .btn-primary'); if (button) { button.disabled = true; button.textContent = 'Saving...'; }
      try {
        await UniServeUX.request('/capacity-day', 'PUT', { date: data.date, revision: day.revision || 0,
          walkInCounters: toNumber(document.getElementById('capacityCounters').value), walkInLimit: toNumber(document.getElementById('capacityWalkIn').value),
          appointmentLimit: toNumber(document.getElementById('capacityAppointment').value),
          walkInPaused: document.getElementById('capacityPauseWalkIn').checked, appointmentPaused: document.getElementById('capacityPauseAppointment').checked });
        toast('Capacity settings for this date saved.', 'ok'); window.dispatchEvent(new CustomEvent('uniserve:capacity-updated')); reopen(data.date);
      } catch (error) {
        busy = false; if (button?.isConnected) { button.disabled = false; button.textContent = 'Save date settings'; }
        fail(error);
      }
    }

    if (data.canConfigure) {
      const cfgFields = [['cfgCounters', v => v.trim() ? wholeIssue(v, 1, MAX_COUNTERS) : 'Required.'], ['cfgService', v => v.trim() ? wholeIssue(v, 1, 240) : 'Required.'],
        ['cfgSlot', v => !v.trim() ? 'Required.' : wholeIssue(v, 5, 240) || (Number(v) % 5 ? 'Use 5-minute steps.' : '')], ['cfgPerSlot', v => v.trim() ? wholeIssue(v, 1, MAX_COUNTERS) : 'Required.'],
        ['cfgCutoff', v => v.trim() ? wholeIssue(v, 0, 240) : 'Required.'], ['cfgBuffer', v => v.trim() ? wholeIssue(v, 0, 120) : 'Required.']];
      document.getElementById('capacitySaveConfig').addEventListener('click', async () => {
        const mode = document.getElementById('cfgMode').value;
        if (!validate(cfgFields)) return;
        if (!mode) { toast('Choose where appointments are served.', 'err'); return; }
        try {
          await UniServeUX.request('/capacity-config', 'PUT', { revision: data.revision, appointmentCounterMode: mode,
            walkInCounters: toNumber(document.getElementById('cfgCounters').value), walkInServiceMinutes: toNumber(document.getElementById('cfgService').value),
            appointmentSlotMinutes: toNumber(document.getElementById('cfgSlot').value), appointmentsPerSlot: toNumber(document.getElementById('cfgPerSlot').value),
            walkInCutoffMinutes: Number(document.getElementById('cfgCutoff').value), walkInBufferMinutes: Number(document.getElementById('cfgBuffer').value) });
          toast('Capacity configuration saved.', 'ok'); window.dispatchEvent(new CustomEvent('uniserve:capacity-updated')); reopen(data.date);
        } catch (error) { fail(error); }
      });
    }
  }

  window.DailyCapacityUI = { open, fieldIssue, summaryHtml };
})();
