// Readable, read-only presentation of configured service procedures.
// Supports structured "UniServeProcedureSteps:v1" records and legacy free text.
// Serialized data is never rendered: malformed structured records render nothing.
(function (root) {
  'use strict';
  const PREFIX = 'UniServeProcedureSteps:v1\n';
  const UNITS = { Minutes: ['minute', 'minutes'], Hours: ['hour', 'hours'], 'Working Days': ['working day', 'working days'] };
  const esc = value => String(value ?? '').replace(/[&<>"']/g, character => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[character]);
  const text = value => typeof value === 'string' ? value.trim() : '';

  function parse(raw) {
    const value = typeof raw === 'string' ? raw : '';
    if (value.startsWith(PREFIX)) {
      try {
        const steps = JSON.parse(value.slice(PREFIX.length));
        if (!Array.isArray(steps)) return { kind: 'invalid' };
        const clean = steps.filter(step => step && typeof step === 'object').map(step => ({
          clientAction: text(step.clientAction),
          agencyAction: text(step.procedure),
          personnel: text(step.personnel),
          duration: Number.isSafeInteger(step.duration) && step.duration > 0 ? step.duration : null,
          unit: UNITS[step.unit] ? step.unit : ''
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

  function duration(step) {
    if (!step.duration || !step.unit) return '';
    const [one, many] = UNITS[step.unit];
    return `${step.duration} ${step.duration === 1 ? one : many}`;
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
