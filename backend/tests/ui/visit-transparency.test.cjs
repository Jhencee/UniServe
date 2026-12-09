const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');

const path = require('node:path');
const source = fs.readFileSync(path.resolve(__dirname, '../../../User/user.js'), 'utf8');
const sandbox = { escapeHtml: value => String(value).replace(/[&<>"']/g, char => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[char])), fmtDateTime: value => String(value) };
for (const name of ['serviceStandardsHtml', 'processingDeadlineHtml']) {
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
  assert.match(html, /Prescribed processing period/);
  assert.match(html, /3 Working Days/);
  assert.match(html, /Submit the form/);
  assert.match(html, /No fee/);
  assert.match(html, /Citizen Charter, page 4/);
  assert.equal(sandbox.serviceStandardsHtml({}), '');
});

test('labels calculated and unavailable service-processing deadlines accurately', () => {
  assert.match(sandbox.processingDeadlineHtml({processingDeadline:{status:'calculated',deadline:'2026-10-14T17:00:00+08:00'}}), /Service-processing deadline/);
  assert.match(sandbox.processingDeadlineHtml({processingDeadline:{status:'calculated',extended:true,deadline:'2026-10-14T17:00:00+08:00'}}), /Updated service-processing deadline/);
  assert.match(sandbox.processingDeadlineHtml({processingDeadline:{status:'unavailable'}}), /Not available/);
  assert.doesNotMatch(sandbox.processingDeadlineHtml({processingDeadline:{status:'unavailable'}}), /2026/);
});

