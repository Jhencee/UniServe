// Readable, read-only presentation of configured service procedures.
// Supports v1 single-unit and v2 compound structured records plus legacy free text.
// Serialized data is never rendered: malformed structured records render nothing.
(function (root) {
  'use strict';
  const PREFIXES = ['UniServeProcedureSteps:v2\n', 'UniServeProcedureSteps:v1\n'];
  const esc = value => String(value ?? '').replace(/[&<>"']/g, character => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[character]);
  const text = value => typeof value === 'string' ? value.trim() : '';

  function parse(raw) {
    const value = typeof raw === 'string' ? raw : '';
    const prefix = PREFIXES.find(candidate => value.startsWith(candidate));
    if (prefix) {
      try {
        const steps = JSON.parse(value.slice(prefix.length));
        if (!Array.isArray(steps)) return { kind: 'invalid' };
        const clean = steps.filter(step => step && typeof step === 'object').map(step => ({
          clientAction: text(step.clientAction),
          agencyAction: text(step.procedure),
          personnel: text(step.personnel),
          durationComponents: normalizeDuration(step.durationComponents, step.duration, step.unit)
        })).filter(step => step.clientAction || step.agencyAction);
        return clean.length ? { kind: 'steps', steps: clean } : { kind: 'empty' };
      } catch (_) {
        return { kind: 'invalid' };
      }
    }
    // A serialized-looking value with an unknown version is never shown as text.
    if (/^UniServeProcedureSteps:/i.test(value.trim())) return { kind: 'invalid' };
    const lines = value.split(/\r?\n/).map(line => line.trim()).filter(Boolean);
    return lines.length ? { kind: 'text', lines } : { kind: 'empty' };
  }

  function normalizeDuration(parts, legacyDuration, legacyUnit) {
    const result = { workingDays: 0, hours: 0, minutes: 0 };
    if (parts && typeof parts === 'object' && !Array.isArray(parts)) {
      for (const key of Object.keys(result)) {
        const value = parts[key] ?? 0;
        if (!Number.isSafeInteger(Number(value)) || Number(value) < 0) return result;
        result[key] = Number(value);
      }
      return result;
    }
    const key = legacyUnit === 'Working Days' ? 'workingDays' : legacyUnit === 'Hours' ? 'hours' : legacyUnit === 'Minutes' ? 'minutes' : '';
    if (key && Number.isSafeInteger(legacyDuration) && legacyDuration > 0) result[key] = legacyDuration;
    return result;
  }

  function duration(step) {
    const labels = { workingDays: ['working day', 'working days'], hours: ['hour', 'hours'], minutes: ['minute', 'minutes'] };
    return Object.entries(labels).filter(([key]) => step.durationComponents?.[key] > 0)
      .map(([key, forms]) => `${step.durationComponents[key]} ${forms[step.durationComponents[key] === 1 ? 0 : 1]}`).join(', ');
  }

  /**
   * options.agencyLabel: short prefix for the office action line when a client action exists.
   * options.invalidText: message for records that cannot be read (omit to render nothing).
   */
  function html(raw, options = {}) {
    const result = parse(raw);
    if (result.kind === 'steps') {
      return `<ol class="service-procedure-steps">${result.steps.map((step, index) => {
        const primary = step.clientAction || step.agencyAction;
        const secondary = step.clientAction && step.agencyAction ? step.agencyAction : '';
        const meta = [step.personnel, duration(step)].filter(Boolean);
        return `<li class="service-procedure-step"><span class="service-procedure-number" aria-hidden="true">${index + 1}</span><div class="service-procedure-body"><p class="service-procedure-primary">${esc(primary)}</p>${secondary ? `<p class="service-procedure-secondary">${options.agencyLabel ? `<span class="service-procedure-label">${esc(options.agencyLabel)}</span> ` : ''}${esc(secondary)}</p>` : ''}${meta.length ? `<p class="service-procedure-meta">${meta.map(esc).join('<span aria-hidden="true"> · </span>')}</p>` : ''}</div></li>`;
      }).join('')}</ol>`;
    }
    if (result.kind === 'text') return `<div class="service-procedure-text">${result.lines.map(line => `<p>${esc(line)}</p>`).join('')}</div>`;
    if (result.kind === 'invalid' && options.invalidText) return `<p class="service-procedure-empty">${esc(options.invalidText)}</p>`;
    return '';
  }

  root.UniServeProcedures = { parse, html, duration };
})(window);
