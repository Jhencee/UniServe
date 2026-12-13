const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const root = path.resolve(__dirname, '../../..');
const source = fs.readFileSync(path.join(root, 'shared/csm-report.js'), 'utf8');

function load(responses) {
  const calls = [], downloads = [];
  const context = {
    window: {},
    escapeHtml: value => String(value).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c])),
    UniServeUX: { request: async url => { calls.push(url); return responses(url); } },
    SpreadsheetExport: { download: (name, rows, widths, options) => { downloads.push(JSON.parse(JSON.stringify({ name, rows, options }))); } },
    Intl, Date, Map, Number, String, Boolean, Array, Object, Error,
  };
  vm.createContext(context);
  vm.runInContext(source, context);
  return { report: context.window.CsmReport, calls, downloads };
}
const official = { csmResponses: [{ reference: 'VIS-000777', service: 'Good Moral', serviceKey: 'good_moral', completedAt: '2026-12-01T02:00:00Z', cc1: 1, cc2: 1, cc3: 1, sqd: [5, 5, 5, 5, 5, 5, 5, 5, 5] }], csmTransactions: [{ serviceKey: 'good_moral', service: 'Good Moral', completedAt: '2026-12-01T02:00:00Z' }], csmServices: [{ serviceKey: 'good_moral', service: 'Good Moral' }] };
const demo = { ...official, csmResponses: [{ ...official.csmResponses[0], reference: 'QSMP' }], demonstration: true, demonstrationBatch: 'uniserve-sample-2026-12' };
const server = url => (url.includes('demonstration=1') ? demo : official);

test('demonstration mode is off by default and requests the official summary', async () => {
  const { report, calls } = load(server);
  assert.equal(report.demonstration, false);
  assert.doesNotMatch(report.toggleHtml('openCsmReport()'), /type="checkbox" checked/);
  const data = await report.model({});
  assert.deepEqual([...calls], ['/service-evaluations']);
  assert.equal(data.demonstration, false);
  assert.doesNotMatch(report.preview(data, 'All dates', ''), /DEMONSTRATION|Demonstration Data/);
  assert.doesNotMatch(report.documentHtml(data, 'All dates', 'Admin'), /DEMONSTRATION/);
});

test('the toggle switches to demonstration data, labelled on screen and in print', async () => {
  const { report, calls } = load(server);
  report.setDemonstration(true);
  assert.match(report.toggleHtml('openCsmReport()'), /type="checkbox" checked/);
  assert.match(report.toggleHtml('openCsmReport()'), /window\.CsmReport\.setDemonstration\(this\.checked\);openCsmReport\(\)/);
  const data = await report.model({});
  assert.deepEqual([...calls], ['/service-evaluations?demonstration=1']);
  assert.equal(data.demonstration, true);
  const screen = report.preview(data, 'All dates', '');
  assert.match(screen, /Client Satisfaction Measurement Report \(Demonstration Data\)/);
  assert.match(screen, /not official ARTA Client Satisfaction Measurement results/);
  const printed = report.documentHtml(data, 'All dates', 'Admin');
  assert.equal(printed.split('csm-demo-banner').length - 1, 2, 'banner at the top and bottom of the printed report');
  assert.match(printed, /\(Demonstration Data\)/);
  report.setDemonstration(false);
  assert.equal(report.demonstration, false);
});

test('an explicit filter overrides the toggle, for printing and export', async () => {
  const { report, calls } = load(server);
  await report.model({ demonstration: true });
  await report.model({ demonstration: false });
  assert.deepEqual([...calls], ['/service-evaluations?demonstration=1', '/service-evaluations']);
});

test('a server response in the wrong mode is refused, never shown under the wrong label', async () => {
  const sendsOfficial = load(() => official);
  await assert.rejects(sendsOfficial.report.model({ demonstration: true }), /could not be confirmed/);
  const sendsDemo = load(() => demo);
  await assert.rejects(sendsDemo.report.model({ demonstration: false }), /could not be confirmed/);
});

test('the Excel export prefixes DEMO_ and carries the notice, keeping the layout aligned', async () => {
  const { report, downloads } = load(server);
  await report.excel('OSS_CSM_Report.xlsx', await report.model({ demonstration: false }), 'All dates', 'Admin');
  await report.excel('OSS_CSM_Report.xlsx', await report.model({ demonstration: true }), 'All dates', 'Admin');
  const [plain, marked] = downloads;
  assert.equal(plain.name, 'OSS_CSM_Report.xlsx');
  assert.equal(marked.name, 'DEMO_OSS_CSM_Report.xlsx');
  assert.ok(!plain.rows.flat().some(cell => String(cell).includes('DEMONSTRATION')));
  assert.equal(marked.rows[4][0], 'Client Satisfaction Measurement Report (Demonstration Data)');
  assert.match(marked.rows[7][0], /^DEMONSTRATION DATA/);
  assert.deepEqual(plain.options.headingRows, [0, 1, 4]);
  assert.deepEqual(marked.options.headingRows, [0, 1, 4, 7]);
  // The table starts one row later, and every section header moves with it.
  assert.equal(marked.options.tableStart, plain.options.tableStart + 1);
  assert.deepEqual(marked.options.sectionRows, plain.options.sectionRows.map(n => n + 1));
  assert.deepEqual(marked.rows.slice(9), plain.rows.slice(8));
});

test('both portals offer the toggle and label demonstration prints and downloads in the activity log', () => {
  for (const file of ['Admin/admin.js', 'Super Admin/super-admin.js']) {
    const code = fs.readFileSync(path.join(root, file), 'utf8');
    assert.match(code, /CsmReport\.toggleHtml\('(openCsmReport|renderSystemReportOverview)\(\)'\)/, file);
    assert.equal(code.split("+(data.demonstration?' (demonstration data)':'')").length - 1, 2, file);
  }
});
