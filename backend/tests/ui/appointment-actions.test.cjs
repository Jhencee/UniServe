const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const source = fs.readFileSync(path.resolve(__dirname, '../../../Admin/admin.js'), 'utf8');
const context = { icon: () => '', escapeHtml: String, today: () => '2026-11-25' };
vm.createContext(context);
vm.runInContext(source.slice(source.indexOf('function appointmentActionsHtml('), source.indexOf('function showAppointmentAccess(')), context);
function labels(status, extras = {}) {
  const html = context.appointmentActionsHtml({id:'test', shared:true, status, date:'2026-11-25', ...extras});
  return [...html.matchAll(/class="kebab-item(?: appointment-cancel-item)?"[^]*?">([^<]+)<\/button>/g)].map(match => match[1].trim());
}
test('cancelled appointments offer only details', () => {
  const html=context.appointmentActionsHtml({id:'test',shared:true,status:'Cancelled',date:'2026-11-25',followUpTasks:[{id:'task'}],attachments:[{}]});
  assert.match(html,/aria-label="View details for appointment test"/);
  assert.doesNotMatch(html,/kebab-item|Follow-up tasks|Review requirements|Cancel appointment/);
});
test('requested and booked actions reflect scheduling and uploaded requirements', () => {
  assert.deepEqual(labels('Requested', {attachments:[{}]}), ['View details','Follow-up tasks','Update service request','Review requirements','Review request','Decline','Email details']);
  assert.deepEqual(labels('Booked'), ['View details','Follow-up tasks','Update service request','View requirements','Reschedule','Email details','Cancel appointment']);
});
test('reviewed files show View requirements while a pending file still needs review', () => {
  assert.ok(labels('Booked', {attachments:[{review:{status:'Accepted'}}]}).includes('View requirements'));
  assert.ok(labels('Booked', {attachments:[{review:{status:'Accepted'}},{review:{status:'Pending review'}}]}).includes('Review requirements'));
});
test('completed and checked-in appointments omit schedule and cancellation actions', () => {
  assert.deepEqual(labels('Completed', {followUpTasks:[{id:'task'}]}), ['View details','Email details','Print']);
  assert.deepEqual(labels('Checked-in'), ['View details','Follow-up tasks','Update service request','Email details']);
});
test('restricted appointments expose only the access control', () => {
  const html=context.appointmentActionsHtml({id:'test',shared:true,status:'Booked',restricted:true});
  assert.match(html,/Confidential access required/);
  assert.doesNotMatch(html,/Follow-up tasks|Review requirements|Reschedule/);
});
test('view-only staff cannot edit a confidential appointment or review its requirements', () => {
  const actions = labels('Booked', {permissions:{editAppointment:false}, attachments:[{review:{status:'Pending review'}}]});
  assert.ok(actions.includes('View details'));
  assert.ok(actions.includes('View requirements'));
  for (const action of ['Follow-up tasks','Update service request','Review requirements','Reschedule','Decline']) assert.ok(!actions.includes(action));
});
test('no-show appointments hide follow-up actions until rescheduled', () => {
  assert.ok(!labels('No-show', {followUpTasks:[{id:'task'}]}).includes('Follow-up tasks'));
  assert.ok(labels('Booked', {followUpTasks:[{id:'task'}]}).includes('Follow-up tasks'));
});
