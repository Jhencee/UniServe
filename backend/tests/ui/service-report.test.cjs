const test = require('node:test'), assert = require('node:assert/strict'), fs = require('node:fs'), vm = require('node:vm'), path = require('node:path');
// Contexts get browser defaults they lack (real UniServeUX, window, document queries); test values win.
const {realUniServeUX,prepareContext}=require('./support/ux.cjs');
const source = fs.readFileSync(path.resolve(__dirname, '../../../shared/service-report.js'), 'utf8');
function serviceReport() { const context = { window: {}, Date, Intl }; vm.createContext(prepareContext(context)); vm.runInContext(source, context); return context.window.ServiceReport; }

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
  const base = { serviceKey: 'clearance', academicYear: '2026–2027', academicYearStart: '2026-09-01', academicYearEnd: '2027-08-31', period: 'range', from: '2026-11-02', to: '2026-11-02' };
  assert.deepEqual(Array.from(report.build(records, base), row => row.name), ['Carol', 'Ana']);
  assert.deepEqual(Array.from(report.build(records, { ...base, period: 'range', from: '2026-11-01', to: '2026-12-02' }), row => row.name), ['Ben', 'Carol', 'Ana']);
  assert.deepEqual(Array.from(report.build(records, { ...base, from: '2026-11-01', to: '2026-11-30' }), row => row.name), ['Carol', 'Ana']);
  assert.deepEqual(Array.from(report.build(records, { ...base, from: '2026-09-01', to: '2027-08-31' }), row => row.name), ['Ben', 'Carol', 'Ana']);
  assert.deepEqual(Array.from(report.build(records, { ...base, from: '', to: '' }), row => row.name), ['Ben', 'Carol', 'Ana']);
  assert.deepEqual(Array.from(report.build(records, { ...base, period: 'range', from: '2026-12-01', to: '2026-12-31' }), row => row.name), ['Ben']);
});

test('acted upon date uses the earliest explicit action and processing time counts calendar days', () => {
  const report = serviceReport(), receivedAt = '2026-11-02T09:00:00+08:00';
  const rows = report.build([
    { id: 'T1', service: 'clearance', name: 'Visitor', receivedAt, requestStatusHistory: [{ to: 'Under Review', at: '2026-11-02T10:00:00+08:00' }], serviceFulfilledAt: '2026-11-03T09:00:00+08:00', completedAt: '2026-11-03T09:00:00+08:00' },
    { id: 'T2', service: 'clearance', name: 'Recorded', receivedAt, actedUponAt: '2026-11-02T10:30:00+08:00' }
  ], { serviceKey: 'clearance', academicYearStart: '2026-09-01', academicYearEnd: '2027-08-31', period: 'range', from: '2026-11-02', to: '2026-11-02' });
  assert.equal(rows[0].actedUponAt, '2026-11-02T02:00:00.000Z'); assert.equal(rows[0].processingTime, '0 calendar days');
  assert.equal(rows[1].actedUponAt, '2026-11-02T02:30:00.000Z'); assert.equal(rows[1].processingTime, '0 calendar days');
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
    reportFilterPopoverHtml: () => '<details class="staff-filter-popover report-filter-popover"><input id="reportDraftFrom" type="date" value="2026-11-02"><input id="reportDraftTo" type="date" value="2026-11-02"></details>',
    reportServiceRange: { from: '2026-11-02', to: '2026-11-02' },
    reportExtraFilters: { service: { serviceKey: 'clearance', academicYear: 'ay-2026' } },
    reportServiceOptions: { services: [], years: [], default: { serviceKey: '', academicYear: '' } },
    SharedAppointments: { request: async (path, _method, body) => { requests.push({path,body}); if(path==='/academic-years')return {academicYears:[{id:'ay-2026',label:'2026–2027',startDate:'2026-09-01',endDate:'2027-08-31',isCurrent:true}]}; return { transactions: [
      { id: 'T1', assignmentKey: 'appointment:A1', service: 'clearance', academicYear: elements.serviceReportAcademicYear.value, name: '<Visitor>', receivedAt: '2026-11-02T01:00:00Z', requestStatusHistory:[{to:'Under Review',at:'2026-11-02T02:00:00Z'}] },
      { id: 'T1-FOLLOWUP', assignmentKey: 'appointment:A1', service: 'clearance', academicYear: elements.serviceReportAcademicYear.value, name: '<Visitor>', receivedAt: '2026-11-02T01:00:00Z' },
      { id: 'T2', assignmentKey: 'queue:Q2', service: 'clearance', academicYear: elements.serviceReportAcademicYear.value, name: 'Other date', receivedAt: '2026-11-03T01:00:00Z' }
    ] }; } },
    SpreadsheetExport: { download: async (...args) => { exported = args; } }
  };
  vm.createContext(prepareContext(context)); vm.runInContext(source, context); await context.window.openServiceReport();
  assert.match(content.innerHTML, /<details class="staff-filter-popover report-filter-popover">/);
  await context.window.runServiceReportAction('print');
  await context.window.runServiceReportAction('excel');
  assert.equal(requests.filter(request=>request.path==='/report-data').length,3); assert.ok(requests.filter(request=>request.path==='/report-data').every(request => request.body.kind === 'service' && request.body.serviceKey === 'clearance' && request.body.academicYearId==='ay-2026' && request.body.includeConf === false));
  assert.doesNotMatch(content.innerHTML, /Generate Report/);
  for (const html of [elements.serviceReportPreview.innerHTML, printed]) {
    assert.match(html, /&lt;(?:Clearance|CLEARANCE)&gt;/); assert.match(html, /(?:ACADEMIC YEAR|Academic year) 2026–2027/);
    assert.match(html, /Date of Request Acted Upon/); assert.match(html, /Nov 2, 2026/); assert.match(html, /<td>0 calendar days<\/td>/);
    assert.match(html, /Processing Time \(Provisional\)/); assert.match(html, /not the official ARTA processing time/);
    assert.match(html, /&lt;Visitor&gt;/); assert.doesNotMatch(html, /Other date/);
  }
  assert.deepEqual(Array.from(exported[1][10]), ['No.', 'Requestor', 'Date of Request', 'Date of Request Acted Upon', 'Processing Time (Provisional)']);
  assert.deepEqual(Array.from(exported[1][11]), [1, '<Visitor>', 'Nov 2, 2026', 'Nov 2, 2026', '0 calendar days']);
  assert.match(String(exported[1][13][0]), /Processing Time \(Provisional\) is the number of calendar days/); assert.match(String(exported[1][13][0]), /not the official ARTA processing time/);
  assert.equal(exported[0], 'OSS_Service_Transaction_Report_Clearance_2026_2027.xlsx');
  assert.match(content.innerHTML, /id="reportDraftFrom" type="date" value="2026-11-02"/);
  assert.match(content.innerHTML, /id="reportDraftTo" type="date" value="2026-11-02"/);
  assert.match(content.innerHTML, /All dates/);
  assert.doesNotMatch(content.innerHTML, /serviceReportToday|serviceReportAllDates|Today/);
  assert.equal(elements.serviceReportFrom.value, '2026-11-02'); assert.equal(elements.serviceReportTo.value, '2026-11-02');
});

test('Admin Reports keeps all report types together in the report selector', () => {
  const admin = fs.readFileSync(path.resolve(__dirname, '../../../Admin/admin.js'), 'utf8');
  const html = admin.slice(admin.indexOf('async function renderReports('), admin.indexOf('function reportDuration('));
  assert.match(html, /Service Transaction Report/); assert.match(html, /ARTA Monitoring Report/); assert.match(html, /Client Satisfaction Measurement Report/);
  assert.match(html, /option value="service"/); assert.match(admin, /if\(type==='service'\)return openServiceReport\(\)/);
});

// ---------------------------------------------------------------- acted upon and provisional processing time
const yearFilter = { serviceKey: 'clearance', academicYearStart: '2026-09-01', academicYearEnd: '2027-08-31', from: '', to: '' };
const one = (record) => { const rows = serviceReport().build([{ id: 'T', service: 'clearance', name: 'V', receivedAt: '2026-11-02T09:00:00+08:00', ...record }], yearFilter); assert.equal(rows.length, 1); return rows[0]; };

test('pending and cancelled requests without a recorded action show — for both columns', () => {
  for (const record of [
    { requestStatus: 'Pending' },
    { requestStatus: 'Pending', requestStatusHistory: [{ from: null, to: 'Pending', at: '2026-11-02T09:00:00+08:00' }] },
    { requestStatus: 'Cancelled', requestStatusHistory: [{ from: 'Pending', to: 'Cancelled', by: 'Visitor', at: '2026-11-03T09:00:00+08:00' }] },
  ]) { const row = one(record); assert.equal(row.actedUponAt, null); assert.equal(row.processingTime, '—'); }
});

test('visit or queue completion alone is never treated as the request action', () => {
  const row = one({ status: 'Completed', completedAt: '2026-11-04T10:00:00+08:00', timeOut: '2026-11-04T10:00:00+08:00', requestStatus: 'Pending' });
  assert.equal(row.actedUponAt, null); assert.equal(row.processingTime, '—');
});

test('a completed request uses its recorded action: status history, service fulfillment, or acted-upon date', () => {
  const byHistory = one({ requestStatus: 'Completed', requestStatusHistory: [{ from: 'Pending', to: 'Completed', at: '2026-11-05T15:00:00+08:00' }] });
  assert.equal(byHistory.actedUponAt, '2026-11-05T07:00:00.000Z'); assert.equal(byHistory.processingTime, '3 calendar days');
  const byFulfilment = one({ serviceFulfilledAt: '2026-11-03T08:00:00+08:00' });
  assert.equal(byFulfilment.actedUponAt, '2026-11-03T00:00:00.000Z'); assert.equal(byFulfilment.processingTime, '1 calendar day');
  const byRecorded = one({ actedUponAt: '2026-11-02T17:00:00+08:00' });
  assert.equal(byRecorded.processingTime, '0 calendar days');
});

test('multiple status-history entries use the earliest valid action on or after the request date', () => {
  const row = one({
    serviceFulfilledAt: '2026-11-09T09:00:00+08:00',
    requestStatusHistory: [
      { to: 'Completed', at: '2026-11-09T09:00:00+08:00' },
      { to: 'Pending', at: '2026-11-02T09:05:00+08:00' },          // not an action status
      { to: 'Under Review', at: '2026-11-01T12:00:00+08:00' },     // before the request: ignored
      { to: 'In Progress', at: '2026-11-06T11:00:00+08:00' },
      { to: 'Under Review', at: '2026-11-04T16:00:00+08:00' },     // earliest valid action
    ],
  });
  assert.equal(row.actedUponAt, '2026-11-04T08:00:00.000Z'); assert.equal(row.processingTime, '2 calendar days');
});

test('missing and invalid timestamps are ignored rather than guessed', () => {
  const ignored = one({ actedUponAt: 'not-a-date', serviceFulfilledAt: '', requestStatusHistory: [{ to: 'Completed' }, { to: 'Approved', at: 'yesterday' }, null, { to: 'Approved', at: '2026-13-45T10:00:00Z' }] });
  assert.equal(ignored.actedUponAt, null); assert.equal(ignored.processingTime, '—');
  const mixed = one({ actedUponAt: 'invalid', requestStatusHistory: [{ to: 'Approved', at: 'bad' }, { to: 'Approved', at: '2026-11-07T10:00:00+08:00' }] });
  assert.equal(mixed.actedUponAt, '2026-11-07T02:00:00.000Z'); assert.equal(mixed.processingTime, '5 calendar days');
  // A request without a valid request date is not listed at all.
  assert.equal(serviceReport().build([{ id: 'X', service: 'clearance', name: 'No date', receivedAt: 'invalid', serviceFulfilledAt: '2026-11-07T10:00:00+08:00' }], yearFilter).length, 0);
});

test('calendar days follow Philippine dates, not 24-hour periods', () => {
  // 11:30 PM to 12:15 AM the next Manila day is one calendar day, though only 45 minutes apart.
  assert.equal(one({ receivedAt: '2026-11-02T23:30:00+08:00', actedUponAt: '2026-11-03T00:15:00+08:00' }).processingTime, '1 calendar day');
  // 12:05 AM to 11:55 PM on the same Manila day is zero calendar days.
  assert.equal(one({ receivedAt: '2026-11-03T00:05:00+08:00', actedUponAt: '2026-11-03T23:55:00+08:00' }).processingTime, '0 calendar days');
  // Same instants written in UTC give the same Manila result.
  assert.equal(one({ receivedAt: '2026-11-02T15:30:00Z', actedUponAt: '2026-11-02T16:15:00Z' }).processingTime, '1 calendar day');
});

test('records sharing one request merge their histories before the earliest action is chosen', () => {
  const rows = serviceReport().build([
    { id: 'T1', assignmentKey: 'appointment:A1', service: 'clearance', name: 'Ana', receivedAt: '2026-11-02T09:00:00+08:00', requestStatusHistory: [{ to: 'Completed', at: '2026-11-06T09:00:00+08:00' }] },
    { id: 'T1-FOLLOWUP', assignmentKey: 'appointment:A1', service: 'clearance', name: 'Ana', receivedAt: '2026-11-02T09:00:00+08:00', requestStatusHistory: [{ to: 'Under Review', at: '2026-11-03T09:00:00+08:00' }] },
  ], yearFilter);
  assert.equal(rows.length, 1); assert.equal(rows[0].processingTime, '1 calendar day');
});

test('the provisional calculation stays inside the Service Transaction Report', () => {
  const root = path.resolve(__dirname, '../../..');
  const artaSources = ['shared/arta-dashboard.js', 'shared/arta-report.js', 'shared/arta-timing.js', 'Admin/admin.js', 'Super Admin/super-admin.js', 'Super Admin/personnel-transactions.js'].map(f => path.join(root, f)).filter(f => fs.existsSync(f));
  assert.equal(artaSources.length, 6);
  for (const file of artaSources) assert.doesNotMatch(fs.readFileSync(file, 'utf8'), /ServiceReport\.processingTime|calendarDays\(/, file);
  assert.match(source, /not the official ARTA processing time/);
});
