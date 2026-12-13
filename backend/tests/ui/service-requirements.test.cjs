const test = require('node:test');
const {realUniServeUX,prepareContext,appHelpers}=require('./support/ux.cjs');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const path = require('node:path');

test('visitor uses only the selected visit type and supports older services', () => {
  const source = fs.readFileSync(path.resolve(__dirname, '../../../User/user.js'), 'utf8');
  const context = {};
  vm.createContext(prepareContext(context));vm.runInContext(appHelpers("User/user.js",["isVisitorPaymentProofRequirement"]),context)/*page-helpers*/;
  vm.runInContext(source.slice(source.indexOf('function serviceRequirements('), source.indexOf('function computeReadiness(')), context);
  const service = {requirements:['Old'], walkinRequirements:['Original'], appointmentRequirements:['Upload']};
  assert.deepEqual(context.serviceRequirements(service, 'walkin'), ['Original']);
  assert.deepEqual(context.serviceRequirements(service, 'appointment'), ['Upload']);
  assert.deepEqual(context.serviceRequirements({requirements:['Old']}, 'appointment'), ['Old']);
  assert.deepEqual(context.serviceRequirements({requirements:['Old'], walkinRequirements:[]}, 'walkin'), []);
});
