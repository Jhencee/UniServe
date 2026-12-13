const { test } = require('node:test');
// Contexts get browser defaults they lack (real UniServeUX, window, document queries); test values win.
const {realUniServeUX,prepareContext}=require('./support/ux.cjs');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const path = require('node:path');

function setup() {
  let database = { users: [
    { id: 'u1', username: 'admin', fullName: 'Super Admin', role: 'SUPER_ADMIN', active: true },
    { id: 'u2', username: 'staff', fullName: 'Staff', role: 'ADMIN', active: true, confidentialAccess: false }
  ] };
  const elements = new Map();
  const calls = [];
  const notices = [];
  let modal;
  let closed = 0;
  const context = {
    state_view: 'users', currentUser: database.users[0],
    ROLES: { ADMIN: { label: 'Admin' }, SUPER_ADMIN: { label: 'Super Admin' } },
    document: { getElementById(id) {
      if (id === 'activeModal') return null;
      if (!elements.has(id)) elements.set(id, { value: '', checked: false, innerHTML: '', textContent: '', hidden: true, checkValidity: () => true, setAttribute() {}, removeAttribute() {}, addEventListener() {}, focus() {} });
      return elements.get(id);
    } },
    loadDB: () => database, saveDB: value => { database = value; }, loadSession: () => ({ token: 'test-token' }),
    icon: () => '', escapeHtml: text => String(text).replaceAll('<', '&lt;'),
    btoa: value => Buffer.from(value).toString('base64'),
    logActivity: () => {}, toast: (text, type) => notices.push({ text, type }),
    openModal: (title, body, buttons) => { modal = { title, body, buttons }; },
    closeModal: () => { closed++; },
    fetch: async (url, options) => {
      calls.push({ url, ...options });
      return { ok: true, json: async () => options.method === 'GET' ? { users: database.users } : { user: {} } };
    }
  };
  vm.createContext(prepareContext(context));
  const sharedUI=fs.readFileSync(path.resolve(__dirname,'../../../shared/ui-components.js'),'utf8');
  vm.runInContext(sharedUI.slice(sharedUI.indexOf('function profilePasswordEye('),sharedUI.indexOf('function toggleProfilePassword(')),context);
  vm.runInContext(fs.readFileSync(path.resolve(__dirname, '../../../Super Admin/admin-management.js'), 'utf8'), context);
  return { context, elements, calls, notices, modal: () => modal, closed: () => closed };
}

test('confidential access confirms the current session password instead of repeating login',async()=>{
  const s=setup();
  s.context.document.getElementById('mCaPass').value='test-password';
  s.context.readSelectedReason=()=> 'Assigned to confidential cases';
  s.context.fetch=async(url,options)=>{
    s.calls.push({url,...options});
    return {ok:true,json:async()=>url.endsWith('/password/confirm')?{confirmed:true}:{user:{}}};
  };
  await s.context.applyConfAccess('u2',true);
  assert.ok(s.calls[0].url.endsWith('/password/confirm'));
  assert.equal(s.calls[0].headers.Authorization,'Bearer test-token');
  assert.equal(JSON.parse(s.calls[0].body).password,'test-password');
  assert.ok(s.calls.some(call=>call.method==='PATCH'&&call.url.endsWith('/admins/u2')));
});

test('table exposes every Admin action while protecting Super Admin', async () => {
  const app = setup();
  await app.context.renderUsers();
  const html = app.elements.get('userBody').innerHTML;
  for (const action of ['Edit Account', 'Confidential access', 'Reset Password', 'Deactivate', 'Remove']) assert.ok(html.includes(action));
  assert.ok(html.includes('Manage in My Profile'));
  assert.ok(!html.includes("openEditUserModal('u1')"));
});

test('one confidential menu offers assignment and requests for an active Admin',()=>{
  const app=setup();app.context.openConfidentialManagement('u2');
  assert.equal(app.modal().title,'Confidential access');
  assert.deepEqual(Array.from(app.modal().buttons,b=>b.label),['Close','Save permission','Review requests','Assign case']);
  app.context.loadDB().users[1].confidentialAccess=true;
  app.context.openConfidentialManagement('u2');
  assert.deepEqual(Array.from(app.modal().buttons,b=>b.label),['Close','Save permission','Review requests','Remove access','Assign case']);
});

test('account review shows only that Admin’s confidential requests',async()=>{
  const app=setup();
  app.context.UniServeUX.request=async()=>({requests:[
    {id:'one',requesterId:'u2',requesterName:'Sam',requestStatus:'Pending Approval',accessStatus:'Pending',reference:'CASE-1',fileName:'supporting.pdf',reason:'Review'},
    {id:'two',requesterId:'u3',requesterName:'Jhen',requestStatus:'Pending Approval',accessStatus:'Pending',reference:'CASE-2',fileName:'evidence.pdf',reason:'Review'}
  ]});
  app.context.openConfidentialManagement('u2');await app.modal().buttons.find(button=>button.label==='Review requests').action();
  assert.match(app.modal().body,/Sam/);assert.doesNotMatch(app.modal().body,/Jhen/);
  await app.context.openConfidentialRequests();assert.match(app.modal().body,/Sam/);assert.match(app.modal().body,/Jhen/);
});
test('canceling case assignment returns to that Admin’s confidential options',async()=>{
  const app=setup();app.context.fetch=async()=>({ok:true,json:async()=>({cases:[{id:'case1',code:'CASE-1'}]})});
  await app.context.openConfidentialAssignment('u2');assert.equal(app.modal().title,'Assign confidential case');
  app.modal().buttons.find(button=>button.label==='Cancel').action();
  assert.equal(app.modal().title,'Confidential access');assert.match(app.modal().body,/Staff/);
});

test('create button sends account fields to MySQL API', async () => {
  const app = setup();
  app.context.openUserForm();
  for (const [id, value] of Object.entries({ mUsFirst: 'New', mUsLast: 'Staff', mUsEmail: 'staff@example.com', mUsPass: 'TestPassword123!' })) app.context.document.getElementById(id).value = value;
  await app.modal().buttons[1].action();
  assert.equal(app.calls[0].method, 'POST');
  const data = JSON.parse(app.calls[0].body);
  assert.equal(data.username, undefined);
  assert.equal(data.email, 'staff@example.com');
  assert.equal(data.confidentialAccess, false);
  assert.equal(app.closed(), 1);
});

test('remove requires its confirmation button and sends DELETE', async () => {
  const app = setup();
  app.context.deleteUser('u2');
  assert.equal(app.calls.length, 0);
  await app.modal().buttons[1].action();
  assert.equal(app.calls[0].method, 'DELETE');
  assert.ok(app.calls[0].url.endsWith('/u2'));
});

test('failed save keeps the modal open and reports an error', async () => {
  const app = setup();
  app.context.fetch = async () => ({ ok: false, json: async () => ({ errors: { email: ['That email address already exists.'] } }) });
  await app.context.saveAdminAction(null, { email: 'duplicate@example.com' }, 'Created');
  assert.equal(app.closed(), 0);
  const inline = app.context.document.getElementById('mUsEmailError');
  assert.equal(inline.hidden, false);
  assert.match(inline.textContent, /already exists/);
  assert.equal(app.notices.length, 0);
});
test('account deactivation requires confirmation before PATCH', async () => {
  const app=setup();app.context.toggleUser('u2');assert.equal(app.calls.length,0);
  assert.equal(app.modal().title,'Deactivate Admin Account');
  await app.modal().buttons[1].action();assert.equal(app.calls[0].method,'PATCH');
  assert.equal(JSON.parse(app.calls[0].body).active,false);
});

 test('database refresh removes stale browser Super Admin entries', async () => {
  const app = setup();
  app.context.loadDB().users.push({id:'placeholder',role:'SUPER_ADMIN',fullName:'System Administrator'});
  app.context.fetch = async () => ({ok:true,json:async()=>({users:[{id:'real',role:'SUPER_ADMIN',fullName:'Real Super Admin',active:true}]})});
  await app.context.refreshAdmins();
  assert.deepEqual(Array.from(app.context.loadDB().users, u=>u.id), ['real']);
  assert.ok(!app.elements.get('userBody').innerHTML.includes('System Administrator'));
 });
