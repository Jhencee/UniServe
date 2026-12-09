// File-scoped confidential access; record assignments remain separate from file grants.
(function () {
  let accessData = null;
  let fileAccessData = null;
  let activePreview = null;
  let previewExpiryTimer = null;
  let previewCheckTimer = null;
  const api = (path = '', method = 'GET', data) => UniServeUX.request('/confidential' + path, method, data);
  const fileApi = (path = '', method = 'GET', data) => UniServeUX.request('/confidential' + path, method, data);
  function fileError(error, fallback) {
    if (error?.status >= 500 || error instanceof TypeError) return 'The confidential file service is temporarily unavailable. Please try again.';
    return error?.message || fallback;
  }

  function sourceFor(record) {
    const id = String(record?.id || '');
    if (id.startsWith('appointment:')) return { sourceType: 'appointment', recordId: id.slice(12) };
    if (id.startsWith('queue:')) return { sourceType: 'queue', recordId: id.slice(6) };
    if (record?.appointmentId) return { sourceType: 'appointment', recordId: String(record.appointmentId) };
    return { sourceType: 'transaction', recordId: id };
  }
  function fileStatus(file) {
    if (file.accessStatus) return file.accessStatus;
    if (file.requestStatus === 'Pending Approval') return 'Access Requested';
    if (file.requestStatus === 'Declined') return 'Declined';
    if (file.requestStatus === 'Cancelled') return 'Cancelled';
    return 'Request Access';
  }
  function parseExpiry(value) {
    if (!value) return 0;
    const text = String(value);
    const parsed = Date.parse(/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/.test(text) ? text.replace(' ', 'T') + 'Z' : text);
    return Number.isFinite(parsed) ? parsed : 0;
  }
  function timeText(value) {
    const time = parseExpiry(value);
    return time ? new Intl.DateTimeFormat('en-PH', { timeZone: 'Asia/Manila', month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' }).format(time) : '';
  }
  async function loadFileList(source, reference = '') {
    const query = new URLSearchParams(source).toString();
    const result = await fileApi('/files?' + query);
    return { ...result, reference: result.reference || reference, source };
  }
  function openFilePickerForRecord(record) {
    if (!record) return;
    const source = sourceFor(record);
    return openConfidentialFilePicker(source.sourceType, source.recordId, record.code || record.visitId || record.reference || '');
  }
  window.openConfidentialFilePicker = async function (sourceType, recordId, reference = '') {
    try {
      const data = await loadFileList({ sourceType, recordId }, reference);
      const rows = (data.files || []).map(file => {
        const status = fileStatus(file);
        const active = status === 'Access Granted' && parseExpiry(file.expiresAt) > Date.now();
        const pending = status === 'Access Requested';
        const actions = active
          ? `<button type="button" class="btn btn-ghost btn-sm" data-file-view="${escapeHtml(file.permissionId)}" data-file-name="${escapeHtml(file.name)}" data-expires="${escapeHtml(file.expiresAt || '')}" data-source-type="${escapeHtml(data.source.sourceType)}" data-record-id="${escapeHtml(data.source.recordId)}" data-file-id="${escapeHtml(file.fileId)}">${icon('eye',14)} View File</button>${file.allowDownload ? `<button type="button" class="btn btn-ghost btn-sm" data-file-download="${escapeHtml(file.permissionId)}" data-file-name="${escapeHtml(file.name)}">${icon('download',14)} Download File</button>` : ''}`
          : pending ? '<span class="muted">Access Requested</span>' : `<button type="button" class="btn btn-ghost btn-sm" data-file-request="${escapeHtml(file.fileId)}" data-file-slot="${escapeHtml(file.slot)}" data-file-name="${escapeHtml(file.name)}">Request Access</button>`;
        const expiry = active ? `<small class="field-hint">Access expires ${escapeHtml(timeText(file.expiresAt))}${file.allowDownload ? ' · Download allowed' : ''}</small>` : '';
        const reason = file.decisionReason ? `<small class="field-hint">${escapeHtml(file.decisionReason)}</small>` : '';
        return `<div class="confidential-file-row"><div class="confidential-file-copy"><strong>${escapeHtml(file.name)}</strong>${reason}${expiry}</div><div class="confidential-file-status">${statusPill(status)}</div><div class="confidential-file-actions">${actions}</div></div>`;
      }).join('');
      const body = `<p class="field-hint">${icon('lock',14)} Super Admin authorization is required for each confidential file.</p><p class="field-hint">${escapeHtml(data.reference || reference)}${data.serviceName ? ' · ' + escapeHtml(data.serviceName) : ''}</p><div class="confidential-file-list">${rows || '<p class="conf-requests-empty">No confidential files are available for this record.</p>'}</div>`;
      openModal('Confidential files', body, [{ label: 'Done', cls: 'btn-ghost', action: closeModal }]);
      const modal = document.querySelector('#activeModal .modal-body');
      modal?.querySelectorAll('[data-file-request]').forEach(button => button.addEventListener('click', () => requestFileAccess(data.source, data.reference, data.serviceName, button.dataset.fileId, button.dataset.fileSlot, button.dataset.fileName)));
      modal?.querySelectorAll('[data-file-view]').forEach(button => button.addEventListener('click', () => serveFile(button.dataset.fileView, 'view', button.dataset.fileName, button.dataset.expires, { sourceType: button.dataset.sourceType, recordId: button.dataset.recordId, fileId: button.dataset.fileId })));
      modal?.querySelectorAll('[data-file-download]').forEach(button => button.addEventListener('click', () => serveFile(button.dataset.fileDownload, 'download', button.dataset.fileName)));
    } catch (error) {
      toast(escapeHtml(fileError(error, 'Confidential files could not be loaded.')), 'err');
    }
  };
  async function requestFileAccess(source, reference, serviceName, fileId, fileSlot, fileName) {
    openModal('Request File Access', `<p class="field-hint">Super Admin authorization is required to open this confidential file.</p><div class="kv"><span>File</span><strong>${escapeHtml(fileName)}</strong></div><div class="kv"><span>Transaction</span><span>${escapeHtml(reference || '—')}</span></div>${serviceName ? `<div class="kv"><span>Service</span><span>${escapeHtml(serviceName)}</span></div>` : ''}<div class="field"><label for="confidentialFileReason">Reason for access</label><textarea id="confidentialFileReason" maxlength="500" required></textarea></div>`, [
      { label: 'Cancel', cls: 'btn-ghost', action: closeModal },
      { label: 'Request Access', cls: 'btn-primary', action: async () => {
        const reason = document.getElementById('confidentialFileReason')?.value.trim() || '';
        if (reason.length < 5) throw new Error('Enter a reason with at least 5 characters.');
        try{await fileApi('/file-requests', 'POST', { ...source, fileSlot, fileId, reason });}
        catch(error){throw new Error(fileError(error,'The access request could not be submitted.'));}
        closeModal();
        toast('Access request sent to Super Admin.', 'ok');
        try { await window.openConfidentialFilePicker(source.sourceType, source.recordId, reference); } catch (_) {}
      } }
    ]);
  }
  async function serveFile(permissionId, operation, fileName, expiresAt = '', fileContext = {}) {
    try {
      const token = loadSession().token || '';
      const apiBase = String(globalThis.UniServeConfig?.apiBase || '').replace(/\/+$/, '');
      if (!apiBase) throw new Error('The confidential file service is not configured.');
      const url = apiBase + '/confidential/file-permissions/' + encodeURIComponent(permissionId) + '/content/' + operation;
      const response = await fetch(url, { headers: { Accept: '*/*', Authorization: 'Bearer ' + token }, cache: 'no-store' });
      if (!response.ok) {
        let message = 'File access has expired or is unavailable.';
        try { const result = await response.json(); if (response.status === 403 || response.status === 410) message = result.message || message; } catch (_) {}
        const error = new Error(message); error.status = response.status; throw error;
      }
      const blob = await response.blob();
      const objectUrl = URL.createObjectURL(blob);
      if (operation === 'download') {
        const anchor = document.createElement('a'); anchor.href = objectUrl; anchor.download = fileName || 'confidential-file'; anchor.rel = 'noopener'; anchor.click();
        setTimeout(() => URL.revokeObjectURL(objectUrl), 10000);
        toast('File downloaded.', 'ok');
        return;
      }
      clearActivePreview();
      activePreview = { url: objectUrl, permissionId, ...fileContext };
      const type = blob.type || '';
      const preview = type === 'application/pdf' ? `<iframe class="confidential-file-preview" src="${objectUrl}" title="${escapeHtml(fileName)}"></iframe>` : type.startsWith('image/') ? `<img class="confidential-file-preview-image" src="${objectUrl}" alt="${escapeHtml(fileName)}">` : `<p class="field-hint">Preview is unavailable for this file type.</p><a class="btn btn-ghost btn-sm" href="${objectUrl}" target="_blank" rel="noopener">Open file</a>`;
      const expiry = parseExpiry(expiresAt);
      openModal('Confidential file', `<p class="field-hint">${escapeHtml(fileName)}${expiresAt ? ' · Access expires ' + escapeHtml(timeText(expiresAt)) : ''}</p>${preview}`,[{label:'Done',cls:'btn-ghost',action:closeModal}]);
      const activeModal=document.getElementById('activeModal');if(activeModal)activeModal.dataset.confidentialFilePermission=permissionId;
      const current = activePreview;
      if (expiry) previewExpiryTimer = setTimeout(() => {
        if (activePreview !== current) return;
        clearActivePreview();toast('File access expired.', 'err');
      }, Math.max(0, expiry - Date.now()));
      schedulePreviewCheck(current);
      const observer = new MutationObserver(() => {
        if (document.getElementById('activeModal')) return;
        if (activePreview === current) clearActivePreview();
        observer.disconnect();
      });
      observer.observe(document.body, { childList: true });
    } catch (error) {
      toast(escapeHtml(fileError(error, 'The file could not be opened.')), 'err');
      if (activePreview?.permissionId === permissionId && (error.status===403||error.status===410||parseExpiry(expiresAt)<=Date.now())) clearActivePreview();
    }
  }
  function clearActivePreview() {
    clearTimeout(previewExpiryTimer);clearTimeout(previewCheckTimer);previewExpiryTimer=null;previewCheckTimer=null;
    if(activePreview){URL.revokeObjectURL(activePreview.url);activePreview=null;}
    const modal=document.getElementById('activeModal');if(modal?.dataset.confidentialFilePermission){delete modal.dataset.confidentialFilePermission;closeModal();}
  }
  function schedulePreviewCheck(preview) {
    clearTimeout(previewCheckTimer);
    previewCheckTimer=setTimeout(async()=>{
      if(activePreview!==preview)return;
      if(document.visibilityState==='hidden'){schedulePreviewCheck(preview);return;}
      try{
        const result=await loadFileList({sourceType:preview.sourceType,recordId:preview.recordId});
        const current=(result.files||[]).find(file=>file.fileId===preview.fileId);
        if(!current||current.accessStatus!=='Access Granted'||current.permissionId!==preview.permissionId){clearActivePreview();toast('File access is no longer available.','err');return;}
      }catch(error){if(error.status===403||error.status===404){clearActivePreview();toast('File access is no longer available.','err');return;}}
      schedulePreviewCheck(preview);
    },15000);
  }
  window.addEventListener('uniserve:session-ended',clearActivePreview);
  window.addEventListener('offline',clearActivePreview);

  window.openConfidentialAccess = async function () {
    try {
      const [assignments, requests] = await Promise.all([api(), fileApi('/file-requests')]);
      accessData = assignments; fileAccessData = requests;
      document.getElementById('content').innerHTML = `<div class="card"><div class="card-head page-back-heading"><button type="button" class="page-back-button" onclick="renderTransactions()" aria-label="Back to transactions" title="Back to transactions">${icon('arrowleft',18)}</button><div class="page-back-heading-copy"><h3>Request Access</h3><div class="desc">Review confidential file access requests and permissions</div></div></div><div class="confidential-access-tabs"><h4 class="my-requests-heading">My Requests</h4></div><div id="confidentialAccessBody"></div></div>`;
      paintConfidentialRequests();
    } catch (error) { toast(escapeHtml(fileError(error, 'Confidential access could not be loaded.')), 'err'); }
  };
  window.paintConfidentialRequests = function () {
    const body = document.getElementById('confidentialAccessBody'); if (!body) return;
    const rows = (fileAccessData?.requests || []).map(request => {
      const access = request.accessStatus || request.requestStatus;
      const action = request.requestStatus === 'Pending Approval' ? `<button class="btn btn-ghost btn-sm" data-cancel-file-request="${escapeHtml(request.id)}">Cancel request</button>` : `<button class="btn btn-ghost btn-sm" data-open-request-file="${escapeHtml(request.sourceType)}" data-record-id="${escapeHtml(request.recordId)}" data-reference="${escapeHtml(request.reference || '')}">View file status</button>`;
      return `<tr><td><strong>${escapeHtml(request.fileName)}</strong>${request.serviceName ? `<div class="muted">${escapeHtml(request.serviceName)}</div>` : ''}</td><td class="mono">${escapeHtml(request.reference || '—')}</td><td>${escapeHtml(timeText(request.createdAt))}</td><td>${statusPill(access)}</td><td>${escapeHtml(request.reason)}</td><td class="act-cell">${action}</td></tr>`;
    }).join('');
    body.innerHTML = `<div class="table-wrap"><table><thead><tr><th>File</th><th>Transaction</th><th>Requested</th><th>Status</th><th>Reason</th><th>Actions</th></tr></thead><tbody>${rows || '<tr class="empty-row"><td colspan="6">No confidential file access requests.</td></tr>'}</tbody></table></div>`;
    body.querySelectorAll('[data-cancel-file-request]').forEach(button => button.addEventListener('click', async () => {
      if (!await UniServeUX.confirm('Cancel access request', 'Cancel this pending request?', 'Cancel request')) return;
      try { await fileApi('/file-requests/' + encodeURIComponent(button.dataset.cancelFileRequest), 'DELETE'); toast('Request cancelled.', 'ok'); fileAccessData = await fileApi('/file-requests'); paintConfidentialRequests(); } catch (error) { toast(escapeHtml(fileError(error, 'The access request could not be cancelled.')), 'err'); }
    }));
    body.querySelectorAll('[data-open-request-file]').forEach(button => button.addEventListener('click', () => window.openConfidentialFilePicker(button.dataset.openRequestFile, button.dataset.recordId, button.dataset.reference)));
  };
  window.openApprovedAccessRequest = async function (notificationId) {
    try {
      let item = (window.approvedAccessNotifications || []).find(request => request.notificationId === notificationId || request.id === notificationId);
      if (!item?.fileRequest) return;
      const data = await fileApi('/file-requests?requestId=' + encodeURIComponent(item.id));
      item = (data.requests || [])[0];
      if (!item) throw new Error('This file request is no longer available.');
      await window.openConfidentialFilePicker(item.sourceType, item.recordId, item.reference || '');
    } catch (error) { toast(escapeHtml(fileError(error, 'The file request could not be opened.')), 'err'); }
  };
  window.requestTransactionAccess = function (id) { const record = loadDB().transactions.find(item => item.id === id); if (record) openFilePickerForRecord(record); };
  window.requestAppointmentEditAccess = function (id) { const record = loadDB().appointments.find(item => item.id === id); if (record) window.openConfidentialFilePicker('appointment', id, record.visitId || record.code || ''); };
  window.showAppointmentAccess = function (id) { const record = loadDB().appointments.find(item => item.id === id); if (record) window.openConfidentialFilePicker('appointment', id, record.visitId || record.code || ''); };
  window.requestVisitorLogFiles = function (id) { const record = loadDB().transactions.find(item => item.id === id); if (record) openFilePickerForRecord(record); };
  window.requestConfidentialQueueFiles = function (id) { window.openConfidentialFilePicker('queue', id, loadDB().queues.find(item => item.id === id)?.visitId || id); };
  window.requestConfidentialAccess = function (record) { return openFilePickerForRecord(record); };
  window.requestConfidentialFileAccess = async function (record, onOk, scope = 'view', allowRequest = true) {
    if (scope !== 'view' || !allowRequest) { toast('File authorization does not grant access to transaction actions.', 'err'); return; }
    await openFilePickerForRecord(record);
  };
  window.isAssignedConfidentialRecord = function (id) { return accessData?.cases?.some(item => item.id === id && item.assigned_admin_id === currentUser.id) || false; };

  const originalCard = renderTxnCard;
  renderTxnCard = function (keep) {
    originalCard(keep);
    const actions = document.getElementById('txnHeaderActions');
    if (actions && !actions.querySelector('.txn-request-access')) {
      const button = document.createElement('button'); button.type = 'button'; button.className = 'btn btn-ghost btn-sm txn-request-access';
      button.innerHTML = icon('lock',14) + ' Request Access'; button.onclick = openConfidentialAccess; actions.insertBefore(button, actions.firstChild);
    }
  };
  const originalDetail = openTxnDetail;
  openTxnDetail = function (id) {
    const record = loadDB().transactions.find(item => item.id === id);
    if (record?.restricted) { openFilePickerForRecord(record); return; }
    originalDetail(id);
  };
  const originalPrint = printTransaction;
  printTransaction = function (id) {
    const record = loadDB().transactions.find(item => item.id === id);
    if (record?.restricted) { openFilePickerForRecord(record); return; }
    originalPrint(id);
  };
  const originalVisitorLogPrint = printVisitorLog;
  printVisitorLog = function () {
    const entries = logbookRows(loadDB(), true);
    if (entries.some(entry => entry.confidentialCaseId || entry.restricted)) { originalVisitorLogPrint(false); return; }
    originalVisitorLogPrint(false);
  };
  fileApi('/file-requests').then(data => { fileAccessData = data; }).catch(() => {});
})();
