(function (root) {
  'use strict';
  if (!root.UniServeUX || typeof document === 'undefined') return;

  let sequence = 0;
  let active = null;
  const esc = root.UniServeUX.escape;
  const inputSelector = 'input[type="date"],input[type="time"],input[type="datetime-local"]';
  const controlIcon = name => typeof root.icon === 'function' ? root.icon(name, 16) : name === 'clock' ? '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/></svg>' : '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="5" width="18" height="16" rx="2"/><path d="M16 3v4M8 3v4M3 10h18"/></svg>';
  const localDate = value => {
    const date = new Date(value.getFullYear(), value.getMonth(), value.getDate());
    return `${date.getFullYear()}-${String(date.getMonth() + 1).padStart(2, '0')}-${String(date.getDate()).padStart(2, '0')}`;
  };
  // Office "today" follows Asia/Manila when the shared office calendar is loaded.
  const todayValue = () => {
    try { const value = root.OfficeCalendar?.parts?.().date; if (/^\d{4}-\d{2}-\d{2}$/.test(value || '')) return value; } catch (_) { /* fall back to the device date */ }
    return localDate(new Date());
  };
  const chevron = (path, label, action) => `<button type="button" class="ux-date-picker-nav" aria-label="${label}" data-nav="${action}" onclick="UniServeDateTime.${action}"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="${path}"/></svg></button>`;
  const dateLabel = value => {
    if (!value) return 'Select a date';
    const date = new Date(`${value.slice(0, 10)}T12:00:00`);
    return Number.isFinite(date.getTime()) ? date.toLocaleDateString('en-PH', { month: 'short', day: 'numeric', year: 'numeric' }) : 'Select a date';
  };
  const timeLabel = value => {
    const match = String(value || '').match(/^(\d{2}):(\d{2})/);
    if (!match) return 'Select a time';
    const hour = Number(match[1]);
    return `${hour % 12 || 12}:${match[2]} ${hour >= 12 ? 'PM' : 'AM'}`;
  };
  const getTime = input => input.type === 'time' ? input.value : String(input.value || '').slice(11, 16);
  const getDate = input => input.type === 'date' ? input.value : String(input.value || '').slice(0, 10);
  const display = state => {
    const date = dateLabel(state.date);
    const time = timeLabel(state.time);
    state.value.textContent = state.kind === 'date' ? date : state.kind === 'time' ? time : state.date ? `${date} · ${state.time ? time : 'Select a time'}` : 'Select a date and time';
  };
  const bounds = state => ({ min: state.input.min || '', max: state.input.max || '' });
  function boundValue(value, kind) {
    if (!value) return '';
    return kind === 'date' ? value.slice(0, 10) : kind === 'time' ? value.slice(0, 5) : value.slice(0, 16);
  }
  function dateOutsideBounds(state, date) {
    const { min, max } = bounds(state);
    const value = boundValue(date, 'date');
    const minDate = boundValue(min, 'date');
    const maxDate = boundValue(max, 'date');
    return !!((minDate && value < minDate) || (maxDate && value > maxDate));
  }
  function valueOutsideBounds(state, date, time) {
    const { min, max } = bounds(state);
    if (state.kind === 'date') return dateOutsideBounds(state, date);
    if (state.kind === 'time') {
      const value = boundValue(time, 'time');
      return !!((min && value < boundValue(min, state.kind)) || (max && value > boundValue(max, state.kind)));
    }
    const value = date && time ? `${date}T${time}` : '';
    return !!(value && ((min && value < boundValue(min, state.kind)) || (max && value > boundValue(max, state.kind))));
  }
  function refresh(input) {
    const state = input?.__uniServeDateTime;
    if (!state) return;
    state.date = getDate(input);
    state.time = getTime(input);
    display(state);
    state.button.disabled = input.disabled || input.readOnly;
    state.button.setAttribute('aria-required', String(input.dataset.uxDateTimeRequired === 'true'));
    state.button.removeAttribute('aria-invalid');
    if (state.button.disabled && active === state) close();
    else if (active === state) paint(state);
  }
  function close(restoreFocus = false) {
    if (!active) return;
    const state = active;
    state.popover.remove();
    state.button.setAttribute('aria-expanded', 'false');
    active = null;
    if (restoreFocus && state.button.isConnected) state.button.focus();
  }
  function calendar(state) {
    const [year, month] = state.month.split('-').map(Number);
    const first = new Date(year, month - 1, 1);
    const count = new Date(year, month, 0).getDate();
    const today = todayValue();
    const days = Array.from({ length: count }, (_, index) => {
      const value = `${state.month}-${String(index + 1).padStart(2, '0')}`;
      const disabled = dateOutsideBounds(state, value);
      const label = new Date(year, month - 1, index + 1).toLocaleDateString('en-PH', { weekday: 'long', month: 'long', day: 'numeric', year: 'numeric' });
      const classes = ['ux-date-picker-day', value === state.date ? 'is-selected' : '', value === today ? 'is-today' : ''].filter(Boolean).join(' ');
      return `<button type="button" class="${classes}" data-date="${value}" aria-label="${esc(label)}" aria-pressed="${value === state.date}" ${value === today ? 'aria-current="date"' : ''} ${disabled ? 'disabled' : ''} onclick="UniServeDateTime.selectDate('${value}')"><span class="ux-date-picker-number">${index + 1}</span></button>`;
    }).join('');
    // Mirrors the Schedule Appointment calendar toolbar; year buttons support historical dates.
    return `<div class="ux-date-picker-calendar"><div class="ux-date-picker-month">${chevron('m11 17-5-5 5-5M18 17l-5-5 5-5', 'Previous year', 'moveYear(-1)')}${chevron('m15 18-6-6 6-6', 'Previous month', 'moveMonth(-1)')}<strong aria-live="polite">${esc(first.toLocaleDateString('en-PH', { month: 'long', year: 'numeric' }))}</strong>${chevron('m9 18 6-6-6-6', 'Next month', 'moveMonth(1)')}${chevron('m13 17 5-5-5-5M6 17l5-5-5-5', 'Next year', 'moveYear(1)')}</div><div class="ux-date-picker-grid">${['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'].map(day => `<span class="ux-date-picker-weekday" aria-hidden="true">${day}</span>`).join('')}${'<span aria-hidden="true"></span>'.repeat(first.getDay())}${days}</div></div>`;
  }
  const to24 = (hour, period) => (Number(hour) % 12) + (period === 'PM' ? 12 : 0);
  const hhmm = (hour24, minute) => `${String(hour24).padStart(2, '0')}:${minute}`;
  function timeControls(state) {
    const current = String(state.time || '').match(/^(\d{2}):(\d{2})$/);
    const hour24 = current ? Number(current[1]) : null;
    // A partly chosen time (draft) survives repaints, so earlier choices are kept while the lists narrow.
    const draft = state.draft || {};
    const hour = draft.hour ?? (hour24 === null ? '' : String(hour24 % 12 || 12));
    const minute = draft.minute ?? (current ? current[2] : '');
    const period = draft.period ?? (hour24 === null ? '' : hour24 >= 12 ? 'PM' : 'AM');
    // For a time field with min/max, times outside the bounds are listed but cannot be chosen.
    const { min, max } = state.kind === 'time' ? bounds(state) : { min: '', max: '' };
    const lo = boundValue(min, 'time'), hi = boundValue(max, 'time');
    const outside = value => (lo && value < lo) || (hi && value > hi);
    const periodDisabled = p => !!(lo || hi) && Array.from({ length: 12 }, (_, i) => hhmm(to24(i + 1, p), '00')).every((start, i) => outside(start) && outside(hhmm(to24(i + 1, p), '59')));
    const hourDisabled = h => !!(lo || hi) && !!period && outside(hhmm(to24(h, period), '00')) && outside(hhmm(to24(h, period), '59'));
    const minuteDisabled = m => !!(lo || hi) && !!hour && !!period && outside(hhmm(to24(hour, period), m));
    const prefix = `uxTime${state.id}`;
    const options = (items, selected, placeholder, disabled = () => false) => `<option value="">${placeholder}</option>${items.map(value => `<option value="${value}" ${value === selected ? 'selected' : ''} ${disabled(value) ? 'disabled' : ''}>${value}</option>`).join('')}`;
    return `<div class="ux-date-picker-time">${state.kind === 'time' ? '' : '<span class="ux-date-picker-time-label">Time</span>'}<div class="ux-date-picker-time-fields"><select id="${prefix}Hour" aria-label="Hour">${options(Array.from({ length: 12 }, (_, i) => String(i + 1)), hour, 'Hour', hourDisabled)}</select><span aria-hidden="true">:</span><select id="${prefix}Minute" aria-label="Minute">${options(Array.from({ length: 60 }, (_, i) => String(i).padStart(2, '0')), minute, 'Minute', minuteDisabled)}</select><select id="${prefix}Period" aria-label="AM or PM">${options(['AM', 'PM'], period, 'AM/PM', periodDisabled)}</select></div></div>`;
  }
  function position(state) {
    const rect = state.button.getBoundingClientRect();
    const popover = state.popover;
    const margin = 12;
    const gap = 6;
    const width = Math.min(state.kind === 'datetime-local' ? 340 : 300, window.innerWidth - margin * 2);
    popover.style.width = `${width}px`;
    const height = popover.getBoundingClientRect().height;
    const below = window.innerHeight - rect.bottom - gap - margin;
    const above = rect.top - gap - margin;
    const top = height <= below || below >= above ? rect.bottom + gap : Math.max(margin, rect.top - gap - height);
    popover.style.left = `${Math.max(margin, Math.min(rect.left, window.innerWidth - width - margin))}px`;
    popover.style.top = `${Math.max(margin, Math.min(top, window.innerHeight - height - margin))}px`;
  }
  function updateTime(state) {
    if (state.input.disabled || state.input.readOnly) return;
    const prefix = `uxTime${state.id}`;
    const hour = document.getElementById(`${prefix}Hour`)?.value;
    const minute = document.getElementById(`${prefix}Minute`)?.value;
    const period = document.getElementById(`${prefix}Period`)?.value;
    if (!hour || !minute || !period) return;
    let hour24 = Number(hour) % 12;
    if (period === 'PM') hour24 += 12;
    const selectedTime = `${String(hour24).padStart(2, '0')}:${minute}`;
    if (valueOutsideBounds(state, state.date, selectedTime)) {
      state.button.setAttribute('aria-invalid', 'true');
      return;
    }
    state.time = selectedTime;
    const complete = state.kind !== 'datetime-local' || Boolean(state.date && state.time);
    if (state.kind === 'time') close(true);
    state.input.value = state.kind === 'time' ? state.time : complete ? `${state.date}T${state.time}` : '';
    display(state);
    if (complete) state.input.dispatchEvent(new Event('change', { bubbles: true }));
  }
  function paint(state, focusSelector = '') {
    if (active !== state) return;
    state.popover.innerHTML = `${state.kind === 'time' ? '' : calendar(state)}${state.kind === 'date' ? '' : timeControls(state)}`;
    position(state);
    root.UniServeUX.enhanceSelects?.(state.popover);
    state.popover.querySelectorAll('select').forEach(select => select.addEventListener('change', () => {
      const prefix = `uxTime${state.id}`, read = part => document.getElementById(prefix + part)?.value ?? '';
      state.draft = { hour: read('Hour'), minute: read('Minute'), period: read('Period') };
      updateTime(state);
      // With a minimum or maximum time, repaint so the hour and minute lists only offer allowed times.
      if (active === state && state.kind === 'time' && (state.input.min || state.input.max)) paint(state, `#${select.id}`);
    }));
    if (focusSelector) state.popover.querySelector(focusSelector)?.focus({ preventScroll: true });
  }
  // Host the popover inside the surface that owns the field so existing
  // click-outside handlers (modals, staff filter popovers) treat it as "inside".
  const popoverHost = input => input.closest('.staff-filter-popover') || document.getElementById('activeModal') || document.body;
  function toggle(input) {
    const state = input?.__uniServeDateTime;
    if (!state || input.disabled || input.readOnly) return;
    if (active === state) { close(); return; }
    close();
    state.date = getDate(input);
    state.time = getTime(input);
    state.draft = null;
    state.month = (state.date || todayValue()).slice(0, 7);
    state.popover = document.createElement('div');
    state.popover.id = `uxDateTimePopover${state.id}`;
    state.popover.className = `ux-date-time-popover ux-date-time-popover-${state.kind}`;
    state.popover.setAttribute('role', 'dialog');
    state.popover.setAttribute('aria-label', state.kind === 'date' ? 'Choose a date' : state.kind === 'time' ? 'Choose a time' : 'Choose date and time');
    popoverHost(input).appendChild(state.popover);
    state.button.setAttribute('aria-controls', state.popover.id);
    state.button.setAttribute('aria-expanded', 'true');
    active = state;
    paint(state, state.kind === 'time' ? '.ux-select-trigger' : '.ux-date-picker-day.is-selected:not(:disabled),.ux-date-picker-day.is-today:not(:disabled),.ux-date-picker-day:not(:disabled)');
  }
  function selectDate(date) {
    if (!active || active.kind === 'time' || active.input.disabled || active.input.readOnly) return;
    const state = active;
    if (dateOutsideBounds(state, date)) return;
    state.date = date;
    const complete = state.kind === 'date' || Boolean(state.time);
    state.input.value = state.kind === 'date' ? date : complete ? `${date}T${state.time}` : '';
    display(state);
    if (state.kind === 'date') close(true);
    if (complete) state.input.dispatchEvent(new Event('change', { bubbles: true }));
    if (state.kind !== 'date') paint(state);
  }
  function shiftMonth(months, nav) {
    if (!active || active.kind === 'time') return;
    const [year, month] = active.month.split('-').map(Number);
    const next = new Date(year, month - 1 + months, 1);
    active.month = `${next.getFullYear()}-${String(next.getMonth() + 1).padStart(2, '0')}`;
    paint(active, `[data-nav="${nav}"]`);
  }
  const moveMonth = delta => shiftMonth(delta, `moveMonth(${delta})`);
  const moveYear = delta => shiftMonth(delta * 12, `moveYear(${delta})`);
  function enhance(input) {
    if (!input || input.__uniServeDateTime || !['date', 'time', 'datetime-local'].includes(input.type) || input.type === 'hidden' || input.closest('.schedule-date-picker-trigger') || !input.parentNode) return;
    const kind = input.type;
    const hadFocus = document.activeElement === input;
    const state = { id: ++sequence, kind, input, button: null, value: null, popover: null, date: getDate(input), time: getTime(input), month: '' };
    const wrapper = document.createElement('div');
    wrapper.className = 'ux-date-time-control';
    input.parentNode.insertBefore(wrapper, input);
    wrapper.appendChild(input);
    input.__uniServeDateTime = state;
    input.classList.add('ux-date-time-native');
    input.tabIndex = -1;
    input.setAttribute('aria-hidden', 'true');
    const required = input.required;
    input.required = false;
    if (required) input.dataset.uxDateTimeRequired = 'true';
    const button = document.createElement('button');
    button.type = 'button';
    button.className = `schedule-date-picker-trigger ux-date-time-trigger${kind === 'time' ? ' ux-time-trigger' : ''}`;
    button.id = `${input.id || 'dateTime'}Control${state.id}`;
    button.setAttribute('aria-haspopup', 'dialog');
    button.setAttribute('aria-expanded', 'false');
    button.setAttribute('aria-label', input.getAttribute('aria-label') || input.labels?.[0]?.textContent?.replace(/\*/g, '').trim() || `Choose ${kind === 'date' ? 'date' : kind === 'time' ? 'time' : 'date and time'}`);
    button.setAttribute('aria-required', String(required));
    // The visible value span must be referenced by state before display() runs;
    // a missing reference here previously aborted enhancement and left a dead trigger.
    const value = document.createElement('span');
    value.className = 'ux-date-time-value';
    button.appendChild(value);
    button.insertAdjacentHTML('beforeend', kind === 'time' ? '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg>' : controlIcon('calendar'));
    wrapper.appendChild(button);
    state.button = button;
    state.value = value;
    display(state);
    button.disabled = input.disabled || input.readOnly;
    if (hadFocus) button.focus({ preventScroll: true });
    const nativeValue = Object.getOwnPropertyDescriptor(HTMLInputElement.prototype, 'value');
    if (nativeValue?.get && nativeValue?.set) {
      Object.defineProperty(input, 'value', {
        configurable: true,
        enumerable: nativeValue.enumerable,
        get() { return nativeValue.get.call(this); },
        set(value) { nativeValue.set.call(this, value); refresh(this); }
      });
    }
    button.addEventListener('click', () => toggle(input));
    input.addEventListener('change', () => {
      refresh(input);
      button.removeAttribute('aria-invalid');
    });
    input.form?.addEventListener('reset', () => window.setTimeout(() => refresh(input), 0));
    input.labels && [...input.labels].forEach(label => { if (label.htmlFor === input.id) label.htmlFor = button.id; });
    if (input.form && required && !input.form.__uxDateTimeValidation) {
      input.form.__uxDateTimeValidation = true;
      input.form.addEventListener('submit', event => {
        const missing = [...input.form.querySelectorAll('.ux-date-time-native[data-ux-date-time-required="true"]')].find(control => !control.disabled && !control.value);
        if (!missing) return;
        event.preventDefault();
        const trigger = missing.__uniServeDateTime?.button;
        trigger?.setAttribute('aria-invalid', 'true');
        trigger?.focus();
      }, true);
    }
  }
  function enhanceDateTimeInputs(scope) {
    if (!scope) return;
    const inputs = scope.matches?.(inputSelector) ? [scope, ...(scope.querySelectorAll?.(inputSelector) || [])] : [...(scope.querySelectorAll?.(inputSelector) || [])];
    // One faulty field must never stop the remaining fields in the same form from being enhanced.
    inputs.forEach(input => { try { enhance(input); } catch (error) { root.console?.error?.('UniServe date/time control could not be initialised.', error); } });
  }

  root.UniServeDateTime = { enhance: enhanceDateTimeInputs, refresh, moveMonth, moveYear, selectDate };
  enhanceDateTimeInputs(document);
  new MutationObserver(records => records.forEach(record => {
    if (record.type === 'attributes' && record.target?.matches?.(inputSelector)) refresh(record.target);
    record.addedNodes?.forEach(enhanceDateTimeInputs);
  })).observe(document.body, { subtree: true, childList: true, attributes: true, attributeFilter: ['disabled', 'min', 'max', 'readonly'] });
  document.addEventListener('click', event => {
    if (active && !event.target.closest?.('.ux-date-time-control,.ux-date-time-popover,.ux-select-list')) close();
  }, true);
  document.addEventListener('keydown', event => { if (active && event.key === 'Escape') { event.preventDefault(); event.stopImmediatePropagation(); close(true); } }, true);
  window.addEventListener('resize', () => active && position(active));
  window.addEventListener('scroll', () => active && position(active), true);
})(window);
