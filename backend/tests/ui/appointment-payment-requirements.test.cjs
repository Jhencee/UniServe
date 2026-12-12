const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

test('appointment uploads omit proof-of-payment items while preserving other and walk-in requirements', () => {
  const source = fs.readFileSync(path.resolve(__dirname, '../../../User/user.js'), 'utf8');
  const start = source.indexOf('function isVisitorPaymentProofRequirement(');
  const end = source.indexOf('function computeReadiness(', start);
  const context = {};
  vm.createContext(context);
  vm.runInContext(source.slice(start, end), context);
  const service = {
    requirements: ['Proof of Payment', 'Valid School ID', 'Payment receipt (if applicable)'],
    appointmentOptionalRequirements: ['Official receipt', 'Supporting letter'],
    walkinRequirements: ['Proof of Payment', 'Valid School ID'],
  };
  assert.deepEqual(Array.from(context.serviceRequirements(service, 'appointment')), ['Valid School ID']);
  assert.deepEqual(Array.from(context.serviceOptionalRequirements(service, 'appointment')), ['Supporting letter']);
  assert.equal(context.appointmentHasOnlyPaymentProofRequirements({ requirements: ['Proof of Payment'] }), true);
  assert.deepEqual(Array.from(context.serviceRequirements(service, 'walkin')), ['Proof of Payment', 'Valid School ID']);
});
