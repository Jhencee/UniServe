const test = require('node:test');
const {realUniServeUX,prepareContext,appHelpers}=require('./support/ux.cjs');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');

const path = require('node:path');
const source = fs.readFileSync(path.resolve(__dirname, '../../../User/user.js'), 'utf8');
const sandbox = { escapeHtml: value => String(value).replace(/[&<>"']/g, char => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[char])), fmtDateTime: value => String(value) };
for (const name of ['serviceDurationDisplay', 'serviceStandardsHtml', 'processingDeadlineHtml']) {
  const start = source.indexOf(`function ${name}(`);
  assert.notEqual(start, -1, `${name} exists`);
  const next = source.indexOf('\nfunction ', start + 1);
  vm.runInNewContext(source.slice(start, next < 0 ? source.length : next), sandbox);
}

test('renders verified service period, procedure and fees from Charter data', () => {
  const html = sandbox.serviceStandardsHtml({arta: {
    processingTime: 3, processingUnit: 'Working Days',
    procedures: 'Submit the form\nReceive the certificate', fees: 'No fee',
    charterReference: 'Citizen Charter, page 4', effectiveDate: '2026-01-01'
  }});
  assert.match(html, /Expected processing time/);
  assert.match(html, /3 working days/);
  assert.match(html, /Submit the form/);
  assert.match(html, /No fee/);
  assert.match(html, /Citizen Charter, page 4/);
  assert.equal(sandbox.serviceStandardsHtml({}), '');
});

test('shows classification and type of transaction separately, only when configured', () => {
  const html = sandbox.serviceStandardsHtml({arta: {classification: 'Simple', transactionType: 'G2C', processingTime: 1, processingUnit: 'Hours'}});
  assert.match(html, /<dt>Classification<\/dt><dd>Simple<\/dd>/);
  assert.match(html, /<dt>Type of transaction<\/dt><dd>G2C — Government to Citizen<\/dd>/);
  assert.match(html, /1 hour/);
  const unknown = sandbox.serviceStandardsHtml({arta: {classification: 'Simple', transactionType: 'B2B'}});
  assert.doesNotMatch(unknown, /Type of transaction/);
});

test('never exposes serialized procedure records or unsafe charter links', () => {
  const html = sandbox.serviceStandardsHtml({arta: {
    processingTime: 3, processingUnit: 'Working Days',
    procedures: 'UniServeProcedureSteps:v1\n[{"clientAction":"Submit","procedure":"Review"}]',
    charterReference: 'Citizen Charter, page 4', charterDocument: {officialUrl: 'javascript:alert(1)'}
  }});
  assert.doesNotMatch(html, /UniServeProcedureSteps/);
  assert.doesNotMatch(html, /clientAction/);
  assert.doesNotMatch(html, /javascript:/);
  assert.doesNotMatch(html, /View Citizen/);
  const linked = sandbox.serviceStandardsHtml({arta: {processingTime: 2, processingUnit: 'Working Days', charterReference: 'Citizen Charter, page 4', charterDocument: {officialUrl: 'https://example.gov.ph/charter.pdf'}}});
  assert.match(linked, /href="https:\/\/example\.gov\.ph\/charter\.pdf"/);
});

test('labels calculated and unavailable processing deadlines accurately', () => {
  assert.match(sandbox.processingDeadlineHtml({processingDeadline:{status:'calculated',deadline:'2026-10-14T17:00:00+08:00'}}), /Processing status:<\/strong> 2026-10-14T17:00:00\+08:00/);
  assert.match(sandbox.processingDeadlineHtml({processingDeadline:{status:'calculated',extended:true,deadline:'2026-10-14T17:00:00+08:00'}}), /Updated processing status:<\/strong> 2026-10-14T17:00:00\+08:00/);
  assert.match(sandbox.processingDeadlineHtml({processingDeadline:{status:'unavailable'}}), /Not available/);
  assert.doesNotMatch(sandbox.processingDeadlineHtml({processingDeadline:{status:'unavailable'}}), /2026/);
});

