const test = require('node:test'), assert = require('node:assert/strict'), fs = require('node:fs'), vm = require('node:vm'), path = require('node:path');
const source = fs.readFileSync(path.resolve(__dirname, '../../../shared/service-report.js'), 'utf8');
function serviceReport() { const context = { window: {}, Date, Intl }; vm.createContext(context); vm.runInContext(source, context); return context.window.ServiceReport; }

test('Service Report filters by service and range, monthly, and yearly request dates', () => {
  const report = serviceReport(), records = [
    { id: 'T1', assignmentKey: 'appointment:A1', service: 'clearance', name: 'Ana', receivedAt: '2026-11-01T16:30:00Z' },
    { id: 'T1-FOLLOWUP', assignmentKey: 'appointment:A1', service: 'clearance', name: 'Ana', receivedAt: '2026-11-01T16:30:00Z' },
    { id: 'T2', assignmentKey: 'queue:Q2', service: 'clearance', name: 'Ben', receivedAt: '2026-12-02T02:00:00Z' },
    { id: 'T5', queueId: 'Q5', service: 'clearance', name: 'Carol', receivedAt: '2026-11-02T01:00:00Z' },
    { id: 'T5-FOLLOWUP', queueId: 'Q5', appointmentId: 'A5-FOLLOWUP', service: 'clearance', name: 'Carol', receivedAt: '2026-11-02T01:00:00Z' },
    { id: 'T3', assignmentKey: 'queue:Q3', service: 'clearance', name: 'No date' },
    { id: 'T4', assignmentKey: 'queue:Q4', service: 'other', name: 'Other service', receivedAt: '2026-11-02T01:00:00Z' }
  ];
  const base = { serviceKey: 'clearance', academicYear: '2026–2027', period: 'range', from: '2026-11-02', to: '2026-11-02' };
  assert.deepEqual(Array.from(report.build(records, base), row => row.name), ['Ana', 'Carol']);
  assert.deepEqual(Array.from(report.build(records, { ...base, period: 'range', from: '2026-11-01', to: '2026-12-02' }), row => row.name), ['Ana', 'Carol', 'Ben']);
  assert.deepEqual(Array.from(report.build(records, { ...base, period: 'month', month: '2026-11' }), row => row.name), ['Ana', 'Carol']);
  assert.deepEqual(Array.from(report.build(records, { ...base, period: 'year', year: '2026' }), row => row.name), ['Ana', 'Carol', 'Ben']);
  assert.deepEqual(Array.from(report.build(records, { ...base, from: '', to: '' }), row => row.name), ['Ana', 'Carol', 'Ben', 'No date']);
  assert.equal(report.build(records, { ...base, period: 'range', from: '2026-12-01', to: '2026-12-31', academicYearRecorded: true }).length, 0);
});

test('acted upon date and processing time use only an explicit timestamp', () => {
  const report = serviceReport(), receivedAt = '2026-11-02T09:00:00+08:00';
  const rows = report.build([
    { id: 'T1', service: 'clearance', name: 'Visitor', receivedAt, requestStatusHistory: [{ to: 'Under Review', at: '2026-11-02T10:00:00+08:00' }], serviceFulfilledAt: '2026-11-03T09:00:00+08:00', completedAt: '2026-11-03T09:00:00+08:00' },
    { id: 'T2', service: 'clearance', name: 'Recorded', receivedAt, actedUponAt: '2026-11-02T10:30:00+08:00' }
  ], { serviceKey: 'clearance', period: 'range', from: '2026-11-02', to: '2026-11-02' });
  assert.equal(rows[0].actedUponAt, null); assert.equal(rows[0].processingTime, 'Not available');
  assert.equal(rows[1].actedUponAt, '2026-11-02T10:30:00+08:00'); assert.equal(rows[1].processingTime, '1h 30m');
});

test('inline preview, print, and Excel use the same five columns, title, and fresh filtered service records', async () => {
  let printed = '', exported, requests = [];
  const makeElement = value => ({ value, innerHTML: '', hidden: false, dataset: {}, listeners: {}, classes: new Set(), classList: { toggle(name, enabled) { enabled ? this.owner.classes.add(name) : this.owner.classes.delete(name); }, owner: null }, addEventListener(type, fn) { this.listeners[type] = fn; }, async click() { await this.listeners.click?.(); } });
  const elements = Object.fromEntries(['serviceReportService','serviceReportAcademicYear','serviceReportFrom','serviceReportTo','serviceReportToday','serviceReportAllDates','serviceReportPreview','serviceReportPrint','serviceReportExcel','serviceReportAcademicYears','serviceReportAcademicHint'].map(id => [id, makeElement(({serviceReportService:'clearance',serviceReportAcademicYear:'2026–2027',serviceReportFrom:'2026-11-02',serviceReportTo:'2026-11-02'})[id] || '')]));
  for (const element of Object.values(elements)) element.classList.owner = element;
  const dateRange = makeElement(''); dateRange.classList.owner = dateRange;
  const content = makeElement('');
  Object.defineProperty(content, 'innerHTML', { get() { return this._html || ''; }, set(value) { this._html = value; for (const id of Object.keys(elements)) if (value.includes(`id="${id}"`)) elements[id] ||= makeElement(''); } });
  const context = {
    window: {}, Date, Intl, currentUser: { fullName: 'Admin' },
    loadDB: () => ({ services: [{ key: 'clearance', label: '<Clearance>' }], transactions: [{ service: 'clearance', academicYear: elements.serviceReportAcademicYear.value }] }),
    toast() {}, closeModal() {}, reportLetterhead: () => '<header>Office</header>', reportFooter: () => '<footer>Office footer</footer>', reportSignatureBlock: () => '<footer>Signatures</footer>',
    printInjected: html => { printed = html; },
    reportSignatureBlock: () => '<footer>Signatures</footer>',
    document: { getElementById: id => id === 'reportTypeContent' ? content : elements[id], querySelector: selector => selector === '.service-report-date-range' ? dateRange : null },
    SharedAppointments: { request: async (_path, _method, body) => { requests.push(body); return { transactions: [
      { id: 'T1', assignmentKey: 'appointment:A1', service: 'clearance', academicYear: elements.serviceReportAcademicYear.value, name: '<Visitor>', receivedAt: '2026-11-02T01:00:00Z' },
      { id: 'T1-FOLLOWUP', assignmentKey: 'appointment:A1', service: 'clearance', academicYear: elements.serviceReportAcademicYear.value, name: '<Visitor>', receivedAt: '2026-11-02T01:00:00Z' },
      { id: 'T2', assignmentKey: 'queue:Q2', service: 'clearance', academicYear: elements.serviceReportAcademicYear.value, name: 'Other date', receivedAt: '2026-11-03T01:00:00Z' }
    ] }; } },
    SpreadsheetExport: { download: async (...args) => { exported = args; } }
  };
  vm.createContext(context); vm.runInContext(source, context); await context.window.openServiceReport();
  assert.match(content.innerHTML, /<label>Academic Year<select id="serviceReportAcademicYear">/);
  assert.match(content.innerHTML, /<option value="[^"]+" selected>/);
  await elements.serviceReportPrint.click();
  await elements.serviceReportExcel.click();
  assert.equal(requests.length, 2); assert.ok(requests.every(body => body.kind === 'service' && body.serviceKey === 'clearance' && body.includeConf === false));
  assert.doesNotMatch(content.innerHTML, /Generate Report/);
  for (const html of [elements.serviceReportPreview.innerHTML, printed]) {
    assert.match(html, /&lt;CLEARANCE&gt;/); assert.match(html, /ACADEMIC YEAR 2026–2027/);
    assert.match(html, /Date of Request Acted Upon/); assert.match(html, /Not recorded/); assert.match(html, /Not available/);
    assert.match(html, /&lt;Visitor&gt;/); assert.doesNotMatch(html, /Other date/);
  }
  assert.deepEqual(Array.from(exported[1][7]), ['No.', 'Requestor', 'Date of Request', 'Date of Request Acted Upon', 'Processing Time']);
  assert.deepEqual(Array.from(exported[1][8]), [1, '<Visitor>', 'Nov 2, 2026', 'Not recorded', 'Not available']);
  assert.equal(exported[0], 'OSS_Service_Report.xlsx');
  assert.match(content.innerHTML, /id="serviceReportFrom" class="date-in" type="date" aria-label="From date"\s*>/);
  assert.match(content.innerHTML, /id="serviceReportTo" class="date-in" type="date" aria-label="To date"\s*>/);
  assert.doesNotMatch(content.innerHTML, /serviceReportToday|serviceReportAllDates|Today|All dates/);
  assert.equal(elements.serviceReportFrom.value, '2026-11-02'); assert.equal(elements.serviceReportTo.value, '2026-11-02');
});

test('Admin Reports keeps all report types together in the report selector', () => {
  const admin = fs.readFileSync(path.resolve(__dirname, '../../../Admin/admin.js'), 'utf8');
  const html = admin.slice(admin.indexOf('async function renderReports('), admin.indexOf('function reportDuration('));
  assert.match(html, /Service Transaction Summary/); assert.match(html, /ARTA Compliance Report/); assert.match(html, /Service Report/);
  assert.match(html, /data-report-type="service"/); assert.match(admin, /if\(type==='service'\)return openServiceReport\(\)/);
});
