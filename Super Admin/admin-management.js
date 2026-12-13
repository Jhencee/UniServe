// Database-backed Admin Management authenticated by the current login token.
let adminManagementBusy = false;
async function adminRequest(path = '', method = 'GET', data) {
  const response = await fetch((globalThis.UniServeConfig?.apiBase||'http://127.0.0.1:8000/api')+'/admins' + path, {
    method,
    headers: { Accept: 'application/json', 'Content-Type': 'application/json', Authorization: 'Bearer ' + (loadSession().token || '') },
    ...(data === undefined ? {} : { body: JSON.stringify(data) })
  });
  const result = await response.json();
  if (!response.ok) {const error=new Error(Object.values(result.errors || {}).flat().join(' ') || result.message || 'Account action failed.');error.status=response.status;error.errors=result.errors||null;throw error;}
  return result;
}
function cacheAdmins(users) {
  const db = loadDB();
  db.users = users;
  saveDB(db);
}
async function refreshAdmins() {
  cacheAdmins((await adminRequest()).users);
  if (state_view === 'users' && document.getElementById('userBody')) renderUserTable();
}
async function renderUsers() {
  document.getElementById('content').innerHTML = `<div class="card">
    <div class="card-head"><div><h3>Admin Accounts</h3><div class="desc">Create and manage OSS Admin accounts</div><div class="desc" id="confSummary"></div></div>
    <div class="admin-management-header-actions"><button class="btn btn-primary btn-sm" onclick="openUserForm()">${icon('plus', 14)} Add Admin</button></div></div>
    <div id="adminLoadError" class="err-box" hidden></div>
    <div class="table-wrap"><table aria-busy="true"><thead><tr><th>Name</th><th>Email</th><th>Role</th><th>Confidential Access</th><th>Status</th><th>Action</th></tr></thead><tbody id="userBody">${UniServeUX.tableSkeleton(6,5)}</tbody></table></div></div>`;
  try { await refreshAdmins(); }
  catch (error) {
    if (state_view !== 'users') return;
    document.querySelector('#userBody')?.closest('table')?.removeAttribute('aria-busy');
    document.getElementById('userBody').innerHTML = '<tr><td colspan="6">Unable to load accounts.</td></tr>';
    const errorBox = document.getElementById('adminLoadError');
    errorBox.hidden = false;
    const detail = error instanceof TypeError
      ? 'Cannot reach the UniServe API. Check the API address, connection and CORS settings.'
      : error instanceof SyntaxError
        ? 'The UniServe API returned an unreadable response. Check that the configured API URL points to the backend.'
        : `${error.status ? `API error ${error.status}: ` : ''}${error.message || 'The request failed.'}`;
    errorBox.textContent = '';
    errorBox.append(document.createTextNode(`Cannot load accounts. ${detail} `));
    const retry = document.createElement('button');
    retry.className = 'btn btn-sm';
    retry.type = 'button';
    retry.textContent = 'Retry';
    retry.addEventListener('click', renderUsers);
    errorBox.append(retry);
  }
}
function renderUserTable() {
  const users = loadDB().users;
  document.querySelector('#userBody')?.closest('table')?.removeAttribute('aria-busy');
  document.getElementById('userBody').innerHTML = users.map(user => `<tr>
    <td>${escapeHtml(user.fullName)}</td><td>${escapeHtml(user.email || '—')}</td>
    <td>${user.role === 'ADMIN' ? 'Admin' : (ROLES[user.role]?.label || 'Admin')}</td><td>${user.role === 'ADMIN' ? (user.confidentialAccess ? 'Authorized' : 'No access') : 'Not applicable'}</td>
    <td>${user.active ? 'Active' : 'Disabled'}</td><td class="act-cell super-account-actions">${user.role === 'ADMIN' ? `<button class="icon-btn kebab-btn" title="Account actions" aria-haspopup="true" onclick="toggleKebab(event,'${user.id}')">${icon('dots', 16)}</button>
    <div class="kebab-menu" id="kebab_${user.id}" hidden>
      <button class="kebab-item" onclick="closeKebabs();openEditUserModal('${user.id}')">${icon('edit',14)} Edit Account</button>
      <button class="kebab-item" onclick="closeKebabs();openConfidentialManagement('${user.id}')">${icon('lock',14)} Confidential access</button>
      <button class="kebab-item" onclick="closeKebabs();openResetAdminPassword('${user.id}')">${icon('lock',14)} Reset Password</button>
      <button class="kebab-item" onclick="closeKebabs();toggleUser('${user.id}')">${icon(user.active?'x':'check',14)} ${user.active ? 'Deactivate' : 'Activate'}</button>
      <button class="kebab-item" onclick="closeKebabs();deleteUser('${user.id}')">${icon('trash',14)} Remove</button>
    </div>` : `<button class="icon-btn" title="Manage in My Profile" aria-label="Manage in My Profile" onclick="navigate('profile')">${icon('userc', 16)}</button>`}</td></tr>`).join('');
  const admins = users.filter(user => user.role === 'ADMIN');
  document.getElementById('confSummary').textContent = `${admins.filter(user => user.confidentialAccess).length} of ${admins.length} Admins authorized for confidential case assignments. Confidential files require separate approval.`;
}
async function saveAdminAction(id, data, action, remove = false) {
  if(data?.password!==undefined && (data.password.length<12 || data.password.length>72 || !/[A-Z]/.test(data.password) || !/[a-z]/.test(data.password) || !/[0-9]/.test(data.password) || !/[^A-Za-z0-9\s]/.test(data.password))){toast('At least 12 characters with uppercase and lowercase letters, a number, and a special character.','err');return;}
  if (adminManagementBusy) return;
  adminManagementBusy = true;
  const modal = document.getElementById('activeModal');
  const modalButtons = modal?.querySelectorAll('.modal-foot button') || [];
  const actionButton = modal?.querySelector('.modal-foot .btn-primary, .modal-foot .btn-danger-o');
  const actionLabel = !id && !remove ? 'Creating account…' : remove ? 'Removing account…' : 'Saving changes…';
  const restoreActionButton=actionButton?UniServeUX.setButtonLoading(actionButton,actionLabel):()=>{};
  modalButtons.forEach(button => button.disabled = true);
  try {
    const result = await adminRequest(id ? '/' + encodeURIComponent(id) : '', remove ? 'DELETE' : id ? 'PATCH' : 'POST', remove ? undefined : data);
    const db = loadDB();
    logActivity(db, currentUser, action, { category: 'Accounts', target: data?.email || accountById(id)?.email || id });
    saveDB(db);
    closeModal();
    try { await refreshAdmins(); }
    catch (_) { if (state_view === 'users') await renderUsers(); }
    if(!id && !remove){
      const state=result.credentialsEmailState;
      toast(state==='sent'?'Admin account created. Credentials email accepted by the mail server.':state==='uncertain'?'Admin account created. Credentials email delivery could not be confirmed.':state==='paused'?'Admin account created. Credentials email is paused and was not sent.':state==='failed'?'Admin account created, but credentials email could not be sent.':state==='unavailable'?'Admin account created, but email status is unavailable.':state==='queued'?'Admin account created. Credentials email queued.':'Admin account created. Credentials email status is pending.',state==='failed'||state==='uncertain'||state==='paused'||state==='unavailable'?'err':'ok');
    } else toast('Account updated.', 'ok');
  } catch (error) {
    if (error.status === 428) {
      if (typeof confirmStaffAction !== 'function') {
        toast('Password confirmation is unavailable. Reload the page and try again.', 'err');
        return;
      }
      confirmStaffAction(() => saveAdminAction(id, data, action, remove));
      return;
    }
    const fieldErrors=error.errors&&!remove?Object.entries(error.errors):[];
    if(fieldErrors.length&&document.getElementById('mUsFirst')){const [field,messages]=fieldErrors[0];markAdminFormError(field,[].concat(messages)[0]||error.message);return;}
    toast(escapeHtml(error instanceof TypeError ? 'Cannot connect to UniServe. Check your connection and try again.' : error.message), 'err');
  }
  finally {
    adminManagementBusy = false;
    modalButtons.forEach(button => button.disabled = false);
    if (actionButton?.isConnected) restoreActionButton();
  }
}
function accountById(id) { return loadDB().users.find(user => user.id === id && user.role === 'ADMIN'); }
function adminAccountSummary(user,status,statusClass='') {
  return `<div class="admin-account-summary"><div><span class="admin-account-label">Admin account</span><strong>${escapeHtml(user.fullName)}</strong></div><span class="admin-account-status ${statusClass}">${escapeHtml(status)}</span></div>`;
}
function openConfidentialManagement(id) {
  const user=accountById(id);if(!user)return;
  openModal('Confidential access',`<div class="conf-access-form">${adminAccountSummary(user,user.confidentialAccess?'Authorized':'No access',user.confidentialAccess?'is-positive':'')}
    <div class="field"><label class="service-confidentiality-permission-check" for="mManageServiceConfidentiality"><input id="mManageServiceConfidentiality" type="checkbox" data-saved="${user.manageServiceConfidentiality===true}" ${user.manageServiceConfidentiality===true?'checked':''} onchange="showServiceConfidentialityPermissionChange()"><span>Manage Service Confidentiality</span></label><p class="field-hint">Allows changes to service confidentiality settings. It does not grant confidential case or file access.</p></div>
    <div class="field" id="serviceConfidentialityPermissionChange" hidden><label for="mManageServiceConfidentialityReason">Reason for permission change</label><textarea id="mManageServiceConfidentialityReason" maxlength="500" placeholder="Explain why this permission is being granted or revoked."></textarea><label for="mManageServiceConfidentialityPassword">Confirm with Super Admin password</label><input id="mManageServiceConfidentialityPassword" type="password" autocomplete="current-password"></div>
  </div>`,[
    {label:'Close',cls:'btn-ghost',action:closeModal},
    {label:'Save permission',cls:'btn-primary',action:()=>applyServiceConfidentialityPermission(id)},
    {label:'Review requests',cls:'btn-ghost',action:()=>openConfidentialRequests(id)},
    ...(user.confidentialAccess?[{label:'Remove access',cls:'btn-ghost',action:()=>openConfAccessModal(id)}]:[]),
    ...(user.active?[{label:'Assign case',cls:'btn-primary',action:()=>openConfidentialAssignment(id)}]:[])
  ]);
}
function showServiceConfidentialityPermissionChange() {
  const input=document.getElementById('mManageServiceConfidentiality'),fields=document.getElementById('serviceConfidentialityPermissionChange');
  if(input&&fields)fields.hidden=String(input.checked)===input.dataset.saved;
}
async function applyServiceConfidentialityPermission(id) {
  const user=accountById(id),input=document.getElementById('mManageServiceConfidentiality');if(!user||!input)return;
  const allowed=input.checked,saved=user.manageServiceConfidentiality===true;
  // Nothing changed: say so instead of silently ignoring the click.
  if(allowed===saved){toast(`No change to save. ${escapeHtml(user.fullName)} ${saved?'already has':'does not have'} Manage Service Confidentiality. ${saved?'Untick':'Tick'} the box to change it.`,'warn');return;}
  const reason=document.getElementById('mManageServiceConfidentialityReason').value.trim(),password=document.getElementById('mManageServiceConfidentialityPassword').value;
  if(reason.length<5){toast('Enter a reason of at least 5 characters.','err');document.getElementById('mManageServiceConfidentialityReason').focus();return;}
  if(!password){toast('Enter your Super Admin password to confirm this change.','err');document.getElementById('mManageServiceConfidentialityPassword').focus();return;}
  try{
    const response=await fetch((globalThis.UniServeConfig?.apiBase||'http://127.0.0.1:8000/api')+'/password/confirm',{method:'POST',headers:{Accept:'application/json','Content-Type':'application/json',Authorization:'Bearer '+(loadSession().token||'')},body:JSON.stringify({password})});
    const result=await response.json();if(!response.ok||result.confirmed!==true)throw Error(result.message||'Incorrect Super Admin password.');
  }catch(error){toast(escapeHtml(error instanceof TypeError?'Cannot connect to UniServe. Check your connection and try again.':error.message),'err');return;}
  return saveAdminAction(id,{manageServiceConfidentiality:allowed,manageServiceConfidentialityReason:reason},`${allowed?'Granted':'Revoked'} Manage Service Confidentiality for ${user.fullName}: ${reason}`);
}
async function confidentialRequest(path='',method='GET',data) {
  const response=await fetch((globalThis.UniServeConfig?.apiBase||'http://127.0.0.1:8000/api')+'/confidential'+path,{method,headers:{Accept:'application/json','Content-Type':'application/json',Authorization:'Bearer '+(loadSession().token||'')},...(data?{body:JSON.stringify(data)}:{})});
  const result=await response.json();if(!response.ok)throw Error(result.message||'Unable to process confidential access.');return result;
}
async function confidentialFileRequest(path='',method='GET',data) {
  return UniServeUX.request('/confidential/file-requests'+path,method,data);
}
function confidentialFileError(error,fallback='The confidential file request could not be completed.'){
  return error?.status>=500||error instanceof TypeError?'The confidential file service is temporarily unavailable. Please try again.':(error?.message||fallback);
}
async function openConfidentialRequests(adminId='',requestId=''){
  try{
    const query=requestId?'?requestId='+encodeURIComponent(requestId):'';
    const data=await confidentialFileRequest(query);const requests=(data.requests||[]).filter(r=>(!adminId||String(r.requesterId)===String(adminId))&&(!requestId||String(r.id)===String(requestId))&&(r.requestStatus==='Pending Approval'||r.accessStatus==='Access Granted'));
    openModal('Confidential file access requests',requests.length?`<div class="conf-requests-list">${requests.map(r=>`<button type="button" class="conf-request-row" onclick="reviewConfidentialFileRequest('${escapeHtml(r.id)}')"><span class="conf-request-content"><span class="conf-request-heading"><strong>${escapeHtml(r.requesterName)}</strong><span class="conf-request-status" data-status="${escapeHtml(r.requestStatus)}">${escapeHtml(r.accessStatus||r.requestStatus)}</span></span><span class="conf-request-meta">${escapeHtml(r.reference||'')}${r.serviceName?' · '+escapeHtml(r.serviceName):''}</span><span class="conf-request-reason">${escapeHtml(r.fileName)}</span></span></button>`).join('')}</div>`:'<p class="conf-requests-empty">No pending requests or active file permissions.</p>',[
      {label:adminId?'Back':'Close',cls:'btn-ghost',action:()=>adminId?openConfidentialManagement(adminId):closeModal()}
    ]);
  }catch(error){toast(escapeHtml(confidentialFileError(error,'Confidential access requests could not be loaded.')),'err');}
}
async function reviewConfidentialFileRequest(id){
  try{
    const request=(await confidentialFileRequest('?requestId='+encodeURIComponent(id))).requests?.[0];if(!request)throw Error('This request is unavailable.');
    const details=`<div class="conf-access-form"><div class="kv"><span>Requesting Admin</span><strong>${escapeHtml(request.requesterName)}</strong></div><div class="kv"><span>Transaction</span><span>${escapeHtml(request.reference||'—')}</span></div>${request.serviceName?`<div class="kv"><span>Service</span><span>${escapeHtml(request.serviceName)}</span></div>`:''}<div class="kv"><span>File</span><span>${escapeHtml(request.fileName)}</span></div><div class="kv"><span>Requested</span><span>${escapeHtml(oversightDate(request.createdAt))}</span></div><div class="kv"><span>Status</span><span>${escapeHtml(request.accessStatus||request.requestStatus)}</span></div><div class="field"><label>Reason for access</label><p>${escapeHtml(request.reason)}</p></div>${request.decisionReason?`<p class="field-hint">${escapeHtml(request.decisionReason)}</p>`:''}</div>`;
    const buttons=[{label:'Close',cls:'btn-ghost',action:()=>openConfidentialRequests('',id)}];
    if(request.requestStatus==='Pending Approval'){
      buttons.push({label:'Decline',cls:'btn-ghost',action:()=>declineConfidentialFileRequest(id)});
      buttons.push({label:'Approve Access',cls:'btn-primary',action:()=>approveConfidentialFileRequest(id)});
    }else if(request.canRevoke){buttons.push({label:'Revoke Access',cls:'btn-danger-o',action:()=>revokeConfidentialFilePermission(request.permissionId,id)});}
    openModal('Confidential file access request',details,buttons);
  }catch(error){toast(escapeHtml(confidentialFileError(error,'This file request could not be loaded.')),'err');}
}
function approveConfidentialFileRequest(id){
  openModal('Approve file access',`<div class="field"><label for="confFileDuration">Access duration</label><select id="confFileDuration"><option value="5">5 minutes</option><option value="10">10 minutes</option><option value="15" selected>15 minutes</option><option value="30">30 minutes</option></select></div><label class="check-row"><input id="confFileDownload" type="checkbox"><span>Allow file download</span></label>`,[
    {label:'Cancel',cls:'btn-ghost',action:()=>reviewConfidentialFileRequest(id)},
    {label:'Approve Access',cls:'btn-primary',action:async()=>{try{const minutes=Number(document.getElementById('confFileDuration').value);const allowDownload=document.getElementById('confFileDownload').checked;await confidentialFileRequest('/'+encodeURIComponent(id),'PATCH',{decision:'Approved',minutes,allowDownload});toast('File access approved.','ok');await openConfidentialRequests();}catch(error){toast(escapeHtml(confidentialFileError(error)),'err');}}}
  ]);
}
function declineConfidentialFileRequest(id){
  openModal('Decline file access',`<div class="field"><label for="confFileDeclineReason">Reason for declining</label><textarea id="confFileDeclineReason" maxlength="500" required></textarea></div>`,[
    {label:'Cancel',cls:'btn-ghost',action:()=>reviewConfidentialFileRequest(id)},
    {label:'Decline',cls:'btn-primary',action:async()=>{try{const reason=document.getElementById('confFileDeclineReason').value.trim();if(reason.length<5)throw Error('Enter a reason with at least 5 characters.');await confidentialFileRequest('/'+encodeURIComponent(id),'PATCH',{decision:'Declined',reason});toast('Request declined.','ok');await openConfidentialRequests();}catch(error){toast(escapeHtml(confidentialFileError(error)),'err');}}}
  ]);
}
function revokeConfidentialFilePermission(permissionId,requestId){
  openModal('Revoke file access',`<div class="field"><label for="confFileRevokeReason">Reason for revoking access</label><textarea id="confFileRevokeReason" maxlength="500" required></textarea></div>`,[
    {label:'Cancel',cls:'btn-ghost',action:()=>reviewConfidentialFileRequest(requestId)},
    {label:'Revoke Access',cls:'btn-danger-o',action:async()=>{try{const reason=document.getElementById('confFileRevokeReason').value.trim();if(reason.length<5)throw Error('Enter a reason with at least 5 characters.');if(!await UniServeUX.confirm('Revoke file access','The Admin will no longer be able to open this file.','Revoke Access'))return;await UniServeUX.request('/confidential/file-permissions/'+encodeURIComponent(permissionId)+'/revoke','PATCH',{reason});toast('File access revoked.','ok');await openConfidentialRequests();}catch(error){toast(escapeHtml(confidentialFileError(error)),'err');}}}
  ]);
}
async function openConfidentialAssignment(adminId=''){
  try{
    const data=await confidentialRequest();const admins=loadDB().users.filter(u=>u.role==='ADMIN'&&u.active),target=adminId?admins.find(u=>String(u.id)===String(adminId)):null;
    if(!data.cases.length||(!adminId&&!admins.length)){toast('An existing confidential case and an active Admin are required.','err');return;}
    if(adminId&&!target){toast('This Admin must be active before a case can be assigned.','err');return;}
    const assignedAdmin=target?adminAccountSummary(target,target.confidentialAccess?'Authorized':'No access',target.confidentialAccess?'is-positive':''):'';
    const adminSelector=target?'':`<div class="field"><label for="confAdminSelect">Admin</label><select id="confAdminSelect">${admins.map(a=>`<option value="${escapeHtml(a.id)}">${escapeHtml(a.fullName)}</option>`).join('')}</select></div>`;
    openModal('Assign confidential case',`<div class="conf-access-form">${assignedAdmin}<div class="field"><label for="confCaseSelect">Case</label><select id="confCaseSelect"><option value="">Select a case</option>${data.cases.map(c=>`<option value="${escapeHtml(c.id)}">${escapeHtml(c.code)}</option>`).join('')}</select></div>${adminSelector}<div class="field"><label for="confAssignPassword">Confirm with Super Admin password</label><input id="confAssignPassword" type="password" autocomplete="current-password"><p class="field-hint">Case assignment provides case-detail access. Confidential files still require separate approval.</p></div></div>`,[
      {label:'Cancel',cls:'btn-ghost',action:()=>adminId?openConfidentialManagement(adminId):closeModal()},{label:'Assign case',cls:'btn-primary',action:async()=>{try{const caseId=document.getElementById('confCaseSelect').value;if(!caseId)throw Error('Select a case to assign.');await confidentialRequest('/cases/'+encodeURIComponent(caseId),'PATCH',{adminId:target?.id||document.getElementById('confAdminSelect').value,password:document.getElementById('confAssignPassword').value});closeModal();try{await refreshAdmins();}catch(_){}toast('Case assigned.','ok');}catch(error){toast(escapeHtml(error.message),'err');}}}
    ]);
  }catch(error){toast(escapeHtml(error.message),'err');}
}
function openUserForm() { openAdminForm(null); }
function openEditUserModal(id) {
  const user=accountById(id);
  if(!user)return;
  openAdminForm(user);
  const target=document.getElementById('accountLastSignIn');
  if(!target)return;
  getSystemOversight().then(data=>{
    if(!target.isConnected)return;
    const account=data.accounts.find(a=>String(a.id)===String(id));
    target.textContent=account?(account.lastSignIn?oversightDate(account.lastSignIn):'No sign-in recorded'):'Sign-in history unavailable';
    if(account?.active&&account.reviewInactive)target.textContent+=' ? Over 90 days ago; check if this account is still needed.';
  }).catch(()=>{if(target.isConnected)target.textContent='Sign-in history unavailable';});
}
function accountCapital(value) { return value.replace(/(^|[\s-])([\p{L}])/gu, (_,gap,letter)=>gap+letter.toLocaleUpperCase()); }
// Inline field messages for the Add/Edit Admin modals. Staff sign in with their email address, so it is required and unique.
const ADMIN_FORM_FIELDS={firstName:'mUsFirst',lastName:'mUsLast',fullName:'mUsFirst',email:'mUsEmail',password:'mUsPass'};
function setAdminFieldError(id,message) {
  const input=document.getElementById(id),error=document.getElementById(id+'Error');
  if(!input)return;
  if(message)input.setAttribute('aria-invalid','true');else input.removeAttribute('aria-invalid');
  if(error){error.textContent=message||'';error.hidden=!message;}
}
// Returns the email problem, or '' when valid. An unchanged existing value (including a legacy blank) is accepted.
function adminEmailProblem(user) {
  const input=document.getElementById('mUsEmail');if(!input)return '';
  const value=input.value.trim(),original=(user?.email||'').trim();
  if(user&&value.toLowerCase()===original.toLowerCase())return '';
  if(!value)return 'Enter an email address.';
  if(!input.checkValidity())return 'Enter a valid email address.';
  if((loadDB().users||[]).some(x=>x.id!==user?.id&&String(x.email||'').trim().toLowerCase()===value.toLowerCase()))return 'That email address is already in use.';
  return '';
}
// Marks the failing field in the open account modal; the modal and entered values stay in place.
function markAdminFormError(field,message) {
  const id=ADMIN_FORM_FIELDS[field],input=document.getElementById(id||'');
  if(input&&document.getElementById(id+'Error')){setAdminFieldError(id,message);input.focus();return true;}
  if(input){input.setAttribute('aria-invalid','true');input.addEventListener('input',()=>input.removeAttribute('aria-invalid'),{once:true});input.focus();}
  toast(escapeHtml(message),'err');
  return Boolean(input);
}
function capitalizeAccountInput(input) { const start=input.selectionStart,end=input.selectionEnd; input.value=accountCapital(input.value); if(start!==null)input.setSelectionRange(start,end); }
function toggleAccountPassword(id,button) { const input=document.getElementById(id),show=input.type==='password';input.type=show?'text':'password';button.setAttribute('aria-pressed',String(show));button.setAttribute('aria-label',show?'Hide password':'Show password');button.innerHTML=profilePasswordEye(!show); }
function secureAccountRandomInt(max) { const range=0x100000000,limit=range-(range%max),buffer=new Uint32Array(1);do{crypto.getRandomValues(buffer);}while(buffer[0]>=limit);return buffer[0]%max; }
function generateAdminTemporaryPassword() {
  if(!globalThis.crypto?.getRandomValues){toast('Secure password generation is unavailable in this browser. Enter a password manually.','err');return;}
  const groups=['ABCDEFGHJKLMNPQRSTUVWXYZ','abcdefghijkmnopqrstuvwxyz','23456789','!@#$%^&*()-_=+'];
  const all=groups.join(''),chars=groups.map(group=>group[secureAccountRandomInt(group.length)]);
  while(chars.length<16)chars.push(all[secureAccountRandomInt(all.length)]);
  for(let i=chars.length-1;i>0;i--){const j=secureAccountRandomInt(i+1);[chars[i],chars[j]]=[chars[j],chars[i]];}
  const input=document.getElementById('mUsPass');if(input){input.value=chars.join('');input.dispatchEvent(new Event('input',{bubbles:true}));input.focus();}
}
function openAdminForm(user) {
  const parts=(user?.fullName||'').trim().split(/\s+/),first=parts.shift()||'',last=parts.join(' ');
  openModal(user ? 'Edit Admin Account' : 'Add Admin Account', `
    ${user ? '<div class="admin-last-signin-row"><span>Last recorded sign-in</span><span id="accountLastSignIn">'+UniServeUX.loadingStatus('Loading sign-in history')+'</span></div><section class="admin-edit-section"><h4>Account information</h4>' : ''}
    <div class="admin-create-account ${user?'admin-edit-account':''}">
    <div class="form-row"><div class="field"><label for="mUsFirst">First name <span class="req" aria-hidden="true">*</span></label><input id="mUsFirst" autocomplete="off" maxlength="60" required aria-describedby="mUsFirstError" oninput="capitalizeAccountInput(this)" placeholder="Enter first name" value="${escapeHtml(first)}"><p class="field-error account-field-error" id="mUsFirstError" aria-live="polite" hidden></p></div><div class="field"><label for="mUsLast">Last name <span class="req" aria-hidden="true">*</span></label><input id="mUsLast" autocomplete="off" maxlength="60" required aria-describedby="mUsLastError" oninput="capitalizeAccountInput(this)" placeholder="Enter last name" value="${escapeHtml(last)}"><p class="field-error account-field-error" id="mUsLastError" aria-live="polite" hidden></p></div></div>
    <div class="field"><label for="mUsEmail">Email address <span class="req" aria-hidden="true">*</span></label><input id="mUsEmail" name="admin-account-email" type="email" inputmode="email" autocomplete="off" autocapitalize="none" spellcheck="false" maxlength="120" placeholder="Enter email address" required aria-describedby="mUsEmailError" value="${escapeHtml(user?.email || '')}"><p class="field-error account-field-error" id="mUsEmailError" aria-live="polite" hidden></p></div>
    ${user ? `</div></section><div class="admin-edit-divider" role="separator"></div><section class="admin-authority-section"><div class="admin-authority-heading"><h4>Authority Designation</h4></div><div class="admin-authority-options"><label class="check-row"><input id="mArtaSupervisor" type="checkbox" ${user.artaImmediateSupervisor?'checked':''}><span>Immediate supervisor</span></label><label class="check-row"><input id="mArtaHead" type="checkbox" ${user.artaAgencyHead?'checked':''}><span>Agency head</span></label></div><div class="admin-authority-fields" id="mArtaFields" ${user.artaImmediateSupervisor||user.artaAgencyHead?'':'hidden'}><div class="field"><label for="mArtaDesignation">Official designation</label><input id="mArtaDesignation" maxlength="160" value="${escapeHtml(user.artaAuthorityDesignation||'')}" placeholder="As stated in the official appointment or delegation"></div><div class="field"><label for="mArtaReference">Appointment or delegation reference</label><input id="mArtaReference" maxlength="500" value="${escapeHtml(user.artaAuthorityReference||'')}" placeholder="Appointment or delegation reference"></div><p class="field-hint">Use only institutionally verified designations and references.</p></div></section>` : ''}
    ${user ? '' : `<div class="admin-create-divider" role="separator"></div><div class="field admin-temp-password-field"><div class="admin-temp-password-label"><label for="mUsPass">Temporary password <span class="req" aria-hidden="true">*</span></label><button type="button" class="admin-generate-password" onclick="generateAdminTemporaryPassword()"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M20 7v5h-5M4.9 9a7.5 7.5 0 0 1 12.8-2L20 12M4 17v-5h5m10.1 3a7.5 7.5 0 0 1-12.8 2L4 12"/></svg>Generate password</button></div><div class="account-password-input"><input id="mUsPass" type="password" autocomplete="new-password" minlength="12" maxlength="72" required aria-describedby="mUsPassHint" placeholder="Enter temporary password"><button type="button" class="account-pass-toggle" aria-label="Show password" aria-pressed="false" onclick="toggleAccountPassword('mUsPass',this)">${profilePasswordEye(true)}</button></div><div class="field-hint" id="mUsPassHint">At least 12 characters with uppercase and lowercase letters, a number, and a special character.</div><p class="field-hint admin-credentials-note">Login credentials will be sent to the registered email address.</p></div>`}
    ${user ? '' : '</div>'}`, [
    { label: 'Cancel', cls: 'btn-ghost', action: closeModal },
    { label: user ? 'Save Changes' : 'Create Account', cls: 'btn-primary', action: () => {
      const firstName=accountCapital(document.getElementById('mUsFirst').value.trim()),lastName=accountCapital(document.getElementById('mUsLast').value.trim());
      setAdminFieldError('mUsFirst',firstName?'':'Enter a first name.');setAdminFieldError('mUsLast',lastName?'':'Enter a last name.');
      const emailProblem=adminEmailProblem(user);setAdminFieldError('mUsEmail',emailProblem);
      if(!firstName||!lastName||emailProblem){document.getElementById(!firstName?'mUsFirst':!lastName?'mUsLast':'mUsEmail').focus();return;}
      // The internal username is never sent; an unchanged email address is not sent either.
      const emailInput=document.getElementById('mUsEmail').value.trim(),emailChanged=!user||emailInput.toLowerCase()!==(user.email||'').trim().toLowerCase();
      const data = { firstName,lastName,fullName: firstName+' '+lastName };
      if(emailChanged)data.email=emailInput;
      if(user){data.artaImmediateSupervisor=document.getElementById('mArtaSupervisor').checked;data.artaAgencyHead=document.getElementById('mArtaHead').checked;data.artaAuthorityDesignation=document.getElementById('mArtaDesignation').value.trim();data.artaAuthorityReference=document.getElementById('mArtaReference').value.trim();if((data.artaImmediateSupervisor||data.artaAgencyHead)&&(data.artaAuthorityDesignation.length<3||data.artaAuthorityReference.length<8)){toast('Enter the official authority designation and reference.','err');return;}}
      if (!user) { data.password = document.getElementById('mUsPass').value; data.confidentialAccess = false; }
      return saveAdminAction(user?.id, data, `${user ? 'Updated' : 'Created'} Admin account ${data.email || user?.email || data.fullName}`);
    } }
  ]);
  // Inline messages clear as soon as the field becomes valid; the email message also appears while typing an invalid address.
  const emailField=document.getElementById('mUsEmail');
  ['mUsFirst','mUsLast'].forEach(id=>document.getElementById(id)?.addEventListener('input',event=>{if(event.target.value.trim())setAdminFieldError(id,'');}));
  emailField?.addEventListener('input',()=>{const problem=adminEmailProblem(user);setAdminFieldError('mUsEmail',emailField.value.trim()?problem:(document.getElementById('mUsEmailError')?.hidden?'':problem));});
  if(!user){
    const createButton=document.getElementById('activeModal')?.querySelector('[data-modal-action="1"]');
    if(createButton&&emailField)emailField.addEventListener('input',()=>{createButton.disabled=Boolean(emailField.value.trim()&&adminEmailProblem(null));});
  }
  if(user){
    const modal=document.getElementById('activeModal'),content=modal?.querySelector('.modal-body'),saveButton=modal?.querySelector('[data-modal-action="1"]');
    const supervisor=document.getElementById('mArtaSupervisor'),agencyHead=document.getElementById('mArtaHead'),authorityFields=document.getElementById('mArtaFields');
    if(!content||!saveButton||!supervisor||!agencyHead||!authorityFields)return;
    const initial={first:accountCapital(first),last:accountCapital(last),email:(user.email||'').trim().toLowerCase(),supervisor:!!user.artaImmediateSupervisor,agencyHead:!!user.artaAgencyHead,designation:(user.artaAuthorityDesignation||'').trim(),reference:(user.artaAuthorityReference||'').trim()};
    const current=()=>({first:accountCapital(document.getElementById('mUsFirst').value.trim()),last:accountCapital(document.getElementById('mUsLast').value.trim()),email:document.getElementById('mUsEmail').value.trim().toLowerCase(),supervisor:supervisor.checked,agencyHead:agencyHead.checked,designation:document.getElementById('mArtaDesignation').value.trim(),reference:document.getElementById('mArtaReference').value.trim()});
    const updateAuthorityFields=()=>{authorityFields.hidden=!(supervisor.checked||agencyHead.checked);};
    const updateSaveState=()=>{
      updateAuthorityFields();const value=current(),changed=Object.keys(initial).some(key=>value[key]!==initial[key]);
      const accountValid=Boolean(value.first&&value.last)&&!adminEmailProblem(user);
      const authorityValid=!(value.supervisor||value.agencyHead)||(value.designation.length>=3&&value.reference.length>=8);
      saveButton.disabled=!(changed&&accountValid&&authorityValid);
    };
    content.addEventListener('input',updateSaveState);content.addEventListener('change',updateSaveState);updateSaveState();
  }
}
function openConfAccessModal(id) {
  const user = accountById(id); if (!user) return;
  openModal('Handle confidential visits', `<div class="conf-access-form">${adminAccountSummary(user,user.confidentialAccess?'Authorized':'No access',user.confidentialAccess?'is-positive':'')}
    ${user.confidentialAccess ? '' : reasonSelectHtml('mCaReason',['Assigned to confidential cases','Covering for another authorized Admin','Official case review','Authorized audit or compliance'],200)}
    <div class="field"><label for="mCaPass">Confirm with Super Admin password</label><input id="mCaPass" type="password" autocomplete="current-password"><p class="field-hint">Required to change this Admin’s confidential access.</p></div></div>`, [
    { label: 'Cancel', cls: 'btn-ghost', action: () => openConfidentialManagement(id) },
    { label: user.confidentialAccess ? 'Remove Access' : 'Grant Access', cls: 'btn-primary', action: () => applyConfAccess(id, !user.confidentialAccess) }
  ]);
}
async function applyConfAccess(id, on) {
  try {
    const response = await fetch((globalThis.UniServeConfig?.apiBase||'http://127.0.0.1:8000/api')+'/password/confirm', {
      method: 'POST', headers: { Accept: 'application/json', 'Content-Type': 'application/json', Authorization:'Bearer '+(loadSession().token||'') },
      body: JSON.stringify({ password: document.getElementById('mCaPass').value })
    });
    const result = await response.json();
    if (!response.ok || result.confirmed !== true) { toast('Incorrect Super Admin password.', 'err'); return; }
  } catch (_) { toast('Cannot connect to UniServe. Check your connection and try again.', 'err'); return; }
  let reason='';
  try { if(on) reason=readSelectedReason('mCaReason'); } catch(error) { toast(escapeHtml(error.message),'err'); return; }
  if (on && reason.length < 5) { toast('Add a short reason for granting access.', 'err'); return; }
  return saveAdminAction(id, { confidentialAccess: on }, `${on ? 'Granted' : 'Revoked'} Confidential access for ${id}${reason ? ': ' + reason : ''}`);
}
function toggleUser(id) {
  const user = accountById(id); if (!user) return;
  openModal(user.active ? 'Deactivate Admin Account' : 'Activate Admin Account', `${adminAccountSummary(user,user.active?'Active':'Disabled',user.active?'is-positive':'')}<p class="admin-action-copy">${user.active ? 'This account will no longer be able to sign in or use existing sessions.' : 'This account will be allowed to sign in again.'}</p>`, [
    { label: 'Cancel', cls: 'btn-ghost', action: closeModal },
    { label: user.active ? 'Deactivate' : 'Activate', cls: user.active ? 'btn-danger-o' : 'btn-primary', action: () => saveAdminAction(id, { active: !user.active }, `${user.active ? 'Deactivated' : 'Activated'} account ${user.email || user.fullName}`) }
  ]);
}
function deleteUser(id) {
  const user = accountById(id); if (!user) return;
  openModal('Remove Admin Account', `${adminAccountSummary(user,user.active?'Active':'Disabled',user.active?'is-positive':'')}<p class="admin-action-copy">This account will no longer be able to sign in.</p>`, [
    { label: 'Cancel', cls: 'btn-ghost', action: closeModal },
    { label: 'Remove Account', cls: 'btn-danger-o', action: () => saveAdminAction(id, undefined, `Removed Admin account ${user.email || user.fullName}`, true) }
  ]);
}
function openResetAdminPassword(id) {
  const user = accountById(id); if (!user) return;
  openModal('Reset Admin Password', `${adminAccountSummary(user,user.active?'Active':'Disabled',user.active?'is-positive':'')}<div class="field"><label>New Temporary Password</label><div class="account-password-input"><input id="mResetPass" type="password" autocomplete="new-password" minlength="12" maxlength="72" aria-describedby="mResetPassHint"><button type="button" class="account-pass-toggle" aria-label="Show password" aria-pressed="false" onclick="toggleAccountPassword('mResetPass',this)">${profilePasswordEye(true)}</button></div><div class="field-hint" id="mResetPassHint">At least 12 characters with uppercase and lowercase letters, a number, and a special character.</div></div>`, [
    { label: 'Cancel', cls: 'btn-ghost', action: closeModal },
    { label: 'Reset Password', cls: 'btn-primary', action: () => saveAdminAction(id, { password: document.getElementById('mResetPass').value }, `Reset password for ${user.email || user.fullName}`) }
  ]);
}
