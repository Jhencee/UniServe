(function(){
  const nativeFetch=window.fetch.bind(window),API=(globalThis.UniServeConfig?.apiBase||'http://127.0.0.1:8000/api');
  const visitor=typeof visitorView!=='undefined',staff=typeof state_view!=='undefined';
  let sessionEnding=false;
  const sessionRequests=new AbortController();
  if(staff){
    const originalEnd=endSession,originalToast=toast;
    endSession=function(reason){if(sessionEnding)return;sessionEnding=true;sessionRequests.abort();window.dispatchEvent(new Event('uniserve:session-ended'));originalEnd(reason);};
    toast=function(...args){if(!sessionEnding)return originalToast(...args);};
  }
  window.fetch=async function(url,options={}){
    const visitorIdentity=window.visitorIdentityVersion||0;
    const staffRequest=staff&&typeof url==='string'&&url.startsWith(API),logout=staffRequest&&url===API+'/logout';
    if(staffRequest&&!logout){
      if(window.staffSessionReady&&!await window.staffSessionReady)throw new DOMException('Staff session is not verified.','AbortError');
      if(sessionEnding)throw new DOMException('Session ended.','AbortError');
      options={...options,signal:options.signal?AbortSignal.any([options.signal,sessionRequests.signal]):sessionRequests.signal};
    }
    if(typeof url==='string'&&url.startsWith(API)){
      const headers=new Headers(options.headers||{});
      const visitorToken=sessionStorage.getItem('ossuniserve_visitor_token');
      if(visitorToken)headers.set('X-Visitor-Token',visitorToken);
      const visit=url.match(/\/visits\/([^/]+)/)?.[1];
      if(visit){const token=sessionStorage.getItem('visit-token:'+decodeURIComponent(visit));if(token)headers.set('X-Visit-Token',token);}
      options={...options,headers};
    }
    const response=await nativeFetch(url,options);
    if(visitor&&typeof url==='string'&&url.startsWith(API)&&visitorIdentity!==(window.visitorIdentityVersion||0))throw new DOMException('Visitor changed. The previous request was discarded.','AbortError');
    if(staffRequest&&!logout){
      if(sessionEnding)throw new DOMException('Session ended.','AbortError');
      if(response.status===401)endSession('Your session ended. Please sign in again.');
    }
    if(typeof url==='string'&&url===API+'/visits'&&response.ok){const result=await response.clone().json();if(visitor&&visitorIdentity!==(window.visitorIdentityVersion||0))throw new DOMException('Visitor changed.','AbortError');if(result.visitToken)sessionStorage.setItem('visit-token:'+result.queue.visitId,result.visitToken);}
    if(visitor&&typeof url==='string'&&url.startsWith(API)){
      const readJson=response.json.bind(response);
      response.json=async function(){const data=await readJson();if(visitorIdentity!==(window.visitorIdentityVersion||0))throw new DOMException('Visitor changed.','AbortError');return data;};
    }
    return response;
  };
  async function request(path,method='GET',body,options={}){
    const headers={Accept:'application/json','Content-Type':'application/json'};
    if(staff){const session=JSON.parse(sessionStorage.getItem('ossuniserve_session')||'{}');headers.Authorization='Bearer '+(session.token||'');}
    const chat=path.match(/^\/chats\/([^/]+)/)?.[1];if(chat&&visitor){const token=sessionStorage.getItem('chat-token:'+chat);if(token)headers['X-Chat-Token']=token;}
    const feedbackId=path.match(/^\/queue\/([^/]+)\/feedback$/)?.[1];
    if(feedbackId&&visitor){const q=loadDB().queues.find(q=>q.id===feedbackId),token=q&&sessionStorage.getItem('visit-token:'+q.visitId);if(token)headers['X-Visit-Token']=token;}
    let response=await fetch(API+path,{method,headers,signal:AbortSignal.timeout(15000),...options,...(body?{body:JSON.stringify(body)}:{})});
    if(response.status===401&&chat&&visitor&&sessionStorage.getItem('chat-code:'+chat)){
      const renewed=await request('/chats/resume','POST',{code:sessionStorage.getItem('chat-code:'+chat)});
      if(renewed.chat.id===chat){sessionStorage.setItem('chat-token:'+chat,renewed.chatToken);headers['X-Chat-Token']=renewed.chatToken;response=await fetch(API+path,{method,headers,signal:AbortSignal.timeout(15000),...options,...(body?{body:JSON.stringify(body)}:{})});}
    }
    const data=await response.json();if(!response.ok){const e=Error(Object.values(data.errors||{}).flat().join(' ')||data.message||'Request failed.');e.status=response.status;throw e;}return data;
  }
  if(staff){
    let activitySentAt=0,activityPending=false;
    const recordActivity=event=>{if(event.isTrusted)activityPending=true;};
    ['pointerdown','pointermove','keydown','touchstart','scroll'].forEach(name=>document.addEventListener(name,recordActivity,{passive:true}));
    setInterval(()=>{if(sessionEnding||!activityPending||document.visibilityState==='hidden'||Date.now()-activitySentAt<45000)return;activityPending=false;activitySentAt=Date.now();request('/session/activity','POST',{}).catch(()=>{});},5000);
  }
  function cache(data){
    if(staff&&typeof sharedQueueSnapshot!=='undefined')for(const q of [...(data.queues||[]),...(data.queue?[data.queue]:[])])sharedQueueSnapshot.set(q.id,JSON.stringify(q));
    const db=loadDB();if(data.chats)db.chats=(db.chats||[]).filter(c=>!c.shared&&!data.chats.some(s=>s.id===c.id)).concat(data.chats);if(data.chat)db.chats=db.chats.filter(c=>c.id!==data.chat.id).concat(data.chat);if(data.queues)db.queues=(db.queues||[]).filter(q=>!q.shared&&!data.queues.some(s=>s.id===q.id)).concat(data.queues);if(data.queue)db.queues=db.queues.filter(q=>q.id!==data.queue.id).concat(data.queue);
    if(data.services)db.services=window.SecureState?data.services:data.services.map(service=>({...service,examples:(service.examples||[]).map(({dataUrl,...metadata})=>metadata)}));
    if(data.settings)db.systemSettings={...db.systemSettings,...data.settings};
    // Shared chats are an in-memory API snapshot, not persistent browser records.
    const persist={...db,chats:db.chats.filter(c=>!c.shared)};saveDB(persist);
    chats=db.chats;if(staff&&typeof refreshSidebarCounts==='function')refreshSidebarCounts();return data;
  }
  let chats=[],serverAudit=null;
  const originalLoad=loadDB;
  loadDB=function(){const db=originalLoad();if(chats.length)db.chats=chats;if(serverAudit)db.activityLog=serverAudit;return db;};
  const originalSave=saveDB;
  saveDB=function(db){chats=db.chats||chats;originalSave({...db,users:(db.users||[]).map(({password,password_hash,...user})=>user),chats:(db.chats||[]).filter(c=>!c.shared)});};
  async function refreshChats(){cache(await request('/chats'));}
  if(staff&&currentUser?.role==='ADMIN')refreshChats().catch(()=>{});
  let settingsRevision=0,settingsRefreshPromise=null;
  async function refreshPortalSettings(){
    if(settingsRefreshPromise)return settingsRefreshPromise;
    settingsRefreshPromise=(async()=>{
      const data=await request('/settings'),changed=data.revision!==settingsRevision;
      settingsRevision=data.revision;cache(data);return changed;
    })();
    try{return await settingsRefreshPromise;}finally{settingsRefreshPromise=null;}
  }
  document.addEventListener('visibilitychange',async()=>{
    if(document.visibilityState==='hidden'||sessionEnding)return;
    try{if(await refreshPortalSettings())window.dispatchEvent(new CustomEvent('uniserve:changed',{detail:{resource:'settings-refreshed'}}));}catch(_){}
  });
  let accessApprovalRefresh=null;
  async function refreshAccessApprovals(){
    if(!staff||currentUser?.role!=='ADMIN')return;
    if(accessApprovalRefresh)return accessApprovalRefresh;
    accessApprovalRefresh=(async()=>{
      const own=await request('/confidential/approvals');
      window.approvedAccessNotifications=(own.approvals||[]).map(item=>item.fileRequest?{...item,notificationId:'file-access:'+item.id+':'+(item.accessStatus||item.status)}:item);
      if(typeof window.refreshSidebarNotificationCount==='function'){window.refreshSidebarNotificationCount();return;}
      const badge=document.querySelector('#sidebarNotifications .notification-bell-count');
      if(badge){const previous=Number(badge.dataset.accessRequests||0);badge.textContent=Math.max(0,Number(badge.textContent||0)-previous)+window.approvedAccessNotifications.length;badge.dataset.accessRequests=String(window.approvedAccessNotifications.length);}
    })();
    try{await accessApprovalRefresh;}finally{accessApprovalRefresh=null;}
  }
  if(staff&&typeof renderNotifications==='function'){
    const originalNotifications=renderNotifications;
    let notificationDataRefresh=null;
    function refreshNotificationData(){
      if(!notificationDataRefresh)notificationDataRefresh=Promise.all([
        refreshAccessApprovals(),
        SharedAppointments.request('/appointments?metadata=1').then(SharedAppointments.cache),
        SharedAppointments.reloadRecords()
      ]).finally(()=>{notificationDataRefresh=null;});
      return notificationDataRefresh;
    }
    renderNotifications=async function(){
      try{
        await refreshNotificationData();
        if(!sessionEnding&&state_view==='notifications')originalNotifications();
      }catch(e){if(state_view==='notifications')toast(escapeHtml(e.message),'err');}
    };
    const refresh=async()=>{if(sessionEnding||document.visibilityState==='hidden'||(window.adminDashboardLoading&&state_view!=='notifications'))return;try{if(state_view==='notifications')await renderNotifications();else await refreshNotificationData();}catch(_){};};
    if(currentUser?.role==='ADMIN'){setTimeout(refresh,5000);setInterval(refresh,30000);}
    document.addEventListener('visibilitychange',()=>{if(document.visibilityState==='visible')refresh();});
  }
  let realtimeRefreshBusy=false;
  window.addEventListener('uniserve:changed',async event=>{
    if(document.visibilityState==='hidden')return;
    if(event.detail?.resource==='settings'){try{await refreshPortalSettings();}catch(_){return;}}
    if(realtimeRefreshBusy||document.visibilityState==='hidden')return;realtimeRefreshBusy=true;
    const previousView=staff?state_view:null,scrollX=window.scrollX,scrollY=window.scrollY;
    try{
      if(staff){
        await refreshAccessApprovals();
        if(document.activeElement?.matches('#content input, #content textarea, #content select') && state_view!=='queue')return;
        if(state_view==='notifications'){await renderNotifications();}
        else if(state_view==='messages'){
          await refreshChats();renderChatThreadList();const c=loadDB().chats.find(c=>c.id===activeStaffChatId),area=document.getElementById('chatMsgArea');if(c&&area)area.innerHTML=renderBubbles(c);
        }else if(state_view==='queue')await renderQueueDashboard(true);
        else if(state_view==='dashboard')await renderDashboard();
        else if(state_view==='appointments')await renderAppointments(true);
        else if(state_view==='logbook')await renderVisitorLogbook(true);
        else if(state_view==='feedback'&&typeof renderFeedback==='function')await renderFeedback();
        else if(state_view==='transactions'){if(currentUser?.role==='SUPER_ADMIN'&&typeof renderPersonnelTransactions==='function')await renderPersonnelTransactions();else if(document.getElementById('confidentialAccessBody')&&typeof openConfidentialAccess==='function')await openConfidentialAccess();else if(typeof renderTxnCard==='function'){await SharedAppointments.reloadRecords();if(state_view==='transactions'&&!document.getElementById('confidentialAccessBody'))renderTxnCard(true);}else await renderTransactions();}
        else if(state_view==='activitylog'&&typeof loadCentralAudit==='function'&&!document.getElementById('activeModal'))await loadCentralAudit(true);
        else if(state_view==='users'&&typeof renderUsers==='function')await renderUsers();
        else if(state_view==='reports'&&typeof renderReports==='function')await renderReports();
        else if(state_view==='backup'&&typeof renderServerBackups==='function')await renderServerBackups();
      }else if(visitor){
        if(['settings','settings-refreshed'].includes(event.detail?.resource)){
          if(visitorHubOpen)renderHubOfficeNotice();else if(visitorView==='visit'&&!myActiveQueueId){captureVisitorDraft();renderVisitScreen();}
        }
        if(visitorView==='chat'&&currentPublicChatId)await refreshChatIfNeeded(currentPublicChatId);
        else if(['visit','checkvisit'].includes(visitorView)&&myActiveQueueId)await renderQueueTicket(false,true);
        else if(['visit','checkvisit'].includes(visitorView)&&sessionStorage.getItem('oss_activeAppointmentId'))await refreshAppointmentPass();
      }else if(typeof renderPublicDisplay==='function'){
        await refreshPublicQueue();if(!document.getElementById('publicDisplay').hidden)await renderPublicDisplay();
      }
    }catch(_){}finally{if(staff&&state_view===previousView)window.scrollTo(scrollX,scrollY);realtimeRefreshBusy=false;}
  });
  if(staff)doLogout=function(){openModal('Log Out?','<p class="logout-confirm-copy">Are you sure you want to log out?</p>',[
    {label:'Cancel',cls:'btn-ghost',action:closeModal},
    {label:'Log Out',cls:'btn-primary',action:async()=>{try{await request('/logout','POST',{}, {keepalive:true});}catch(_){}chats=[];window.SecureState?.clear();closeModal();endSession();}}
  ]);};
  refreshPortalSettings().catch(()=>{});
  if(staff&&currentUser?.requiresPasswordChange){navigate('profile');toast('At least 12 characters with uppercase and lowercase letters, a number, and a special character.','err');}
  if(staff&&typeof SharedAppointments!=='undefined'){
    const legacy=originalLoad(),origin=localStorage.getItem('oss_legacy_origin')||crypto.randomUUID(),payload={origin};localStorage.setItem('oss_legacy_origin',origin);
    for(const key of ['transactions','appointments','chats','queues','visitorLog'])payload[key]=(legacy[key]||[]).filter(r=>{
      if(r.shared||r.restricted||typeof r.id!=='string'||!r.id.match(/^[a-zA-Z0-9_-]{1,80}$/))return false;
      if(key==='queues')return !!(r.visitId&&r.visitorType&&r.serviceLabel);
      if(key==='appointments')return !!(r.visitId&&r.email&&r.service);
      return true;
    });
    const retryKey='oss_legacy_import_after',mayImport=Date.now()>Number(localStorage.getItem(retryKey)||0);
    if(mayImport&&Object.entries(payload).some(([key,rows])=>key!=='origin'&&rows.length)){
    localStorage.setItem(retryKey,String(Date.now()+60000));
    request('/import-browser','POST',payload).then(result=>{
      const db=originalLoad();for(const key of Object.keys(payload).filter(key=>key!=='origin'))db[key]=db[key].map(row=>{if(!(result.accepted[key]||[]).includes(row.id))return row;const copy={...row,id:result.mapping[key][row.id],shared:true};for(const [field,kind] of Object.entries({queueId:'queues',appointmentId:'appointments',transactionId:'transactions'}))if(result.mapping[kind]?.[copy[field]])copy[field]=result.mapping[kind][copy[field]];return copy;});
      saveDB(db);SharedAppointments.reloadRecords();
    }).catch(e=>{if(e.status===429)localStorage.setItem(retryKey,String(Date.now()+300000));else toast('Legacy records preserved locally: '+escapeHtml(e.message),'err');});
    }
  }
  if(staff&&typeof saveSettings==='function'){
    async function overview(){
      const [result,catalog]=await Promise.all([request('/reports'),request('/services?metadata=1'),refreshPortalSettings(),typeof refreshAdmins==='function'?refreshAdmins():Promise.resolve(),state_view==='reports'&&typeof refreshSystemReportRecovery==='function'?refreshSystemReportRecovery():Promise.resolve()]);
      const db=loadDB();
      if(result.activityLog)serverAudit=result.activityLog;
      for(const key of ['activityLog','transactions','appointments','queues'])if(Array.isArray(result[key]))db[key]=result[key];
      db.feedbackSummary=result.feedbackSummary;
      db.csmSummary=result.csmSummary;
      db.services=catalog.services.map(service=>({...service,examples:(service.examples||[]).map(({dataUrl,...metadata})=>metadata)}));
      saveDB(db);
    }
    const originalDashboard=renderDashboard,originalReports=renderReports;
    renderDashboard=async function(){try{await overview();if(state_view==='dashboard')originalDashboard();}catch(e){if(state_view==='dashboard')toast(escapeHtml(e.message),'err');}};
    renderReports=async function(){try{await overview();if(state_view==='reports')originalReports();}catch(e){if(state_view==='reports')toast(escapeHtml(e.message),'err');}};
    let systemReportOutputBusy=false;
    async function systemReportOutput(render){
      if(systemReportOutputBusy)return;systemReportOutputBusy=true;
      try{await overview();await render();}catch(error){toast(escapeHtml(error.message||'Could not authorize report output.'),'err');}finally{systemReportOutputBusy=false;}
    }
    const originalSystemPrint=printReport,originalSystemExcel=downloadReportExcel;
    printReport=function(){if(window.isSystemArtaReportSelected?.())return systemReportOutput(()=>window.ArtaComplianceReport.print(window.systemArtaReportFilters()));return systemReportOutput(()=>{if(state_view==='reports'&&document.getElementById('reportSheet')){buildReport();return originalSystemPrint();}});};
    downloadReportExcel=function(){if(window.isSystemArtaReportSelected?.())return systemReportOutput(()=>window.ArtaComplianceReport.download(window.systemArtaReportFilters()));return systemReportOutput(()=>state_view==='reports'?originalSystemExcel():undefined);};
    if(typeof printAuditReport==='function'){const originalAuditPrint=printAuditReport;printAuditReport=function(){return systemReportOutput(originalAuditPrint);};}
    if(typeof exportAuditExcel==='function'){const originalAuditExcel=exportAuditExcel;exportAuditExcel=function(){return systemReportOutput(()=>{auditRowsCache=auditFiltered(loadDB());originalAuditExcel();});};}
    const oldAudit=renderActivityLog;
  renderActivityLog=async function(){if(typeof renderCentralAudit==='function'){document.getElementById('content').innerHTML='';centralAuditPage=1;await renderCentralAudit();return;}try{let result=await request('/audit');const db=loadDB();db.activityLog=result.data.map(e=>({id:e.id,actorId:e.actor_id,actorEmail:e.actor_email,user:e.actor_name,role:e.actor_role||'Unknown',action:e.action,category:e.category,target:e.target,changes:e.changes,ts:e.created_at}));saveDB(db);oldAudit();}catch(e){toast(escapeHtml(e.message),'err');}};
    const oldSettings=renderSettings;
    renderSettings=async function(){try{await overview();if(state_view==='settings')oldSettings();}catch(e){if(state_view==='settings')toast(escapeHtml(e.message),'err');}};
    saveSettings=async function(){try{const db=loadDB(),s={...db.systemSettings,orgName:document.getElementById('stOrg').value,supportEmail:document.getElementById('stEmail').value,supportPhone:document.getElementById('stPhone').value,maintenanceMode:document.getElementById('stMaint').checked,allowParallelService:document.getElementById('stParallel').checked,appointmentOffices:[...new Set(document.getElementById('stAppointmentOffices').value.split(/\r?\n/).map(v=>v.trim()).filter(Boolean))],appointmentSlotCapacity:Number(document.getElementById('stSlotCapacity').value),sessionTimeout:Number(document.getElementById('stTimeout').value),gracePeriodMinutes:Number(document.getElementById('stGraceMin').value),noShowThresholdMinutes:Number(document.getElementById('stNoShowMin').value),queuePrefixStudent:document.getElementById('stQPrefixStudent').value.toUpperCase(),queuePrefixGuest:document.getElementById('stQPrefixGuest').value.toUpperCase()};const data=await request('/settings','PUT',{settings:s,revision:settingsRevision});settingsRevision=data.revision;cache(data);if(typeof markSuperSettingsSaved==='function')markSuperSettingsSaved();toast(s.maintenanceMode?'Settings saved. Maintenance mode is on; new visits are unavailable.':'Settings saved. Maintenance mode is off.','ok');}catch(e){toast(escapeHtml(e.message),'err');}};
  }
  if(staff&&typeof renderMessages==='function'){
    if(typeof renderFeedback==='function'&&typeof loadSharedQueue==='function'){
      const originalFeedback=renderFeedback;
      renderFeedback=async function(){try{await loadSharedQueue();if(state_view==='feedback')originalFeedback();}catch(e){if(state_view==='feedback')toast(escapeHtml(e.message),'err');}};
    }
    const originalMessages=renderMessages;
    const originalStaffChat=openStaffChat;
    let staffChatSelection=0;
    openStaffChat=async function(id){const selection=++staffChatSelection;activeStaffChatId=id;renderChatThreadList();try{const result=await request('/chats/'+encodeURIComponent(id)+'/read','POST',{});if(selection!==staffChatSelection||state_view!=='messages')return;cache(result);if(!document.getElementById('chatPanel'))originalMessages();if(selection===staffChatSelection&&state_view==='messages')originalStaffChat(id);}catch(e){if(selection===staffChatSelection&&state_view==='messages')toast(escapeHtml(e.message),'err');}};
    renderMessages=async function(){staffChatSelection++;try{await refreshChats();if(state_view==='messages'&&!document.getElementById('chatPanel'))originalMessages();}catch(e){if(state_view==='messages')toast(escapeHtml(e.message),'err');}};
    window.sendStaffReply=async function(id){try{cache(await request('/chats/'+encodeURIComponent(id)+'/messages','POST',{text:document.getElementById('staffReplyBox').value.trim(),attachments:pendingStaffAttachments}));if(state_view==='messages'&&activeStaffChatId===id){pendingStaffAttachments=[];openStaffChat(id);}else renderChatThreadList();}catch(e){toast(escapeHtml(e.message),'err');}};
    window.setChatStatus=async function(id,status){try{cache(await request('/chats/'+encodeURIComponent(id),'PATCH',{status}));renderChatThreadList();if(state_view==='messages'&&activeStaffChatId===id)openStaffChat(id);}catch(e){toast(escapeHtml(e.message),'err');}};
    window.removeChatThread=async function(id){if(!await UniServeUX.confirm('Delete conversation','Delete this conversation permanently?','Delete conversation'))return;try{await request('/chats/'+encodeURIComponent(id),'DELETE');chats=chats.filter(c=>c.id!==id);if(activeStaffChatId===id){staffChatSelection++;activeStaffChatId=null;const panel=document.getElementById('chatPanel');if(panel)panel.innerHTML=emptyChatPanel();document.querySelector('.staff-messages')?.classList.remove('conversation-open');}renderChatThreadList();}catch(e){toast(escapeHtml(e.message),'err');}};
    setInterval(async()=>{if(state_view!=='messages'||window.UniServeRealtime?.connected||document.visibilityState==='hidden')return;try{await refreshChats();renderChatThreadList();if(activeStaffChatId){if(document.visibilityState==='visible')cache(await request('/chats/'+activeStaffChatId+'/read','POST',{}));const c=loadDB().chats.find(c=>c.id===activeStaffChatId),area=document.getElementById('chatMsgArea');if(c&&area){area.innerHTML=renderBubbles(c);}}}catch(_){}},4000);
  }
  if(visitor){
    let historyEntryBusy=false;
    window.openVerifiedVisitorHistory=async function(){
      if(historyEntryBusy)return;historyEntryBusy=true;
      const enter=async()=>{
        const result=await request('/history','GET',undefined,{headers:{Accept:'application/json','X-Visitor-Token':sessionStorage.getItem('ossuniserve_visitor_token')||''}});
        SharedAppointments.cache({appointments:result.appointments});cache({queues:result.queues});
        historyFlow={step:'verified',email:result.email,code:'',queues:Array.isArray(result.queues)?result.queues:[],appointments:Array.isArray(result.appointments)?result.appointments:[]};
        window.visitorHistoryGateEntering=true;
        try{navigateVisitor('history');}finally{window.visitorHistoryGateEntering=false;}
      };
      try{
        historyFlow=null;
        const token=sessionStorage.getItem('ossuniserve_visitor_token');
        if(token){
          try{await enter();return;}
          catch(e){if(e.status!==401&&e.status!==403)throw e;sessionStorage.removeItem('ossuniserve_visitor_token');}
        }
        SharedAppointments.verify(enter,{purpose:'history'});
      }catch(e){toast(escapeHtml(e.message),'err');}finally{historyEntryBusy=false;}
    };
    if(window.pendingVisitorHistory){window.pendingVisitorHistory=false;window.openVerifiedVisitorHistory();}
    let chatEntryBusy=false;
    window.openVerifiedVisitorChat=async function(){
      if(chatEntryBusy)return;chatEntryBusy=true;
      const enter=async()=>{
        await refreshChats();currentPublicChatId=chats[0]?.id||null;chatFlow=null;
        window.visitorChatGateEntering=true;
        try{navigateVisitor('chat');persistSession();}finally{window.visitorChatGateEntering=false;}
      };
      try{
        if(sessionStorage.getItem('ossuniserve_visitor_token')){
          try{await enter();return;}catch(e){if(e.status!==401&&e.status!==403)throw e;}
        }
        SharedAppointments.verify(enter,{purpose:'chat'});
      }catch(e){toast(escapeHtml(e.message),'err');}finally{chatEntryBusy=false;}
    };
    if(window.pendingVisitorChat){window.pendingVisitorChat=false;window.openVerifiedVisitorChat();}
    window.finalizeChatFlow=async function(){
      if(contactChatPending)return;contactChatPending=true;
      try{const p=chatFlow.profile,files=document.getElementById('cfFiles')?.files||[];const errors=validateAttachments(files);if(errors.length)throw Error(errors.join(' '));const result=await request('/chats','POST',{visitorName:p.name,visitorType:p.type,email:p.email,text:chatFlow.message,attachments:await readFilesAsAttachments(files)});sessionStorage.setItem('chat-token:'+result.chat.id,result.chatToken);cache(result);currentPublicChatId=result.chat.id;chatFlow=null;persistSession();renderChatScreen();}catch(e){if(e.status===401||e.status===403)SharedAppointments.verify(()=>finalizeChatFlow(),{purpose:'submission',email:chatFlow?.profile?.email||''});else toast(escapeHtml(e.message),'err');}finally{contactChatPending=false;}
    };
    window.resumeChatByCode=async function(){const code=document.getElementById('chatResumeCode').value.trim().toUpperCase().replace(/[\s-]/g,'');if(!/^[A-HJ-NP-Z2-9]{6}$/.test(code)){toast('Enter your six-character chat code.','err');return;}try{const result=await request('/chats/resume','POST',{code});if(visitorHubOpen||visitorView!=='chat')return;sessionStorage.setItem('chat-token:'+result.chat.id,result.chatToken);sessionStorage.setItem('chat-code:'+result.chat.id,code);cache(result);currentPublicChatId=result.chat.id;chatFlow=null;persistSession();renderChatScreen();}catch(e){toast(escapeHtml(e.message),'err');}};
    window.sendVisitorMessage=async function(id){try{cache(await request('/chats/'+id+'/messages','POST',{text:document.getElementById('chReply').value.trim(),attachments:await readFilesAsAttachments(document.getElementById('chReplyFiles')?.files)}));renderPublicChatThread(loadDB().chats.find(c=>c.id===id));}catch(e){toast(escapeHtml(e.message),'err');}};
    window.refreshChatIfNeeded=async function(id){try{const result=cache(await request('/chats/'+id+'/read','POST',{}));const area=document.getElementById('chatMsgArea');if(area)area.innerHTML=renderBubbles(result.chat);}catch(_){};};
    let feedbackBusy=false;
    submitVisitFeedback=async function(id,draft){
      if(feedbackBusy)return;
      const data=draft||collectCsmSurvey();if(!data)return;
      feedbackBusy=true;
      try{
        const emailLink=!!currentFeedbackLinkToken;
        cache(await request('/queue/'+encodeURIComponent(id)+'/feedback','POST',{...data,...(emailLink?{feedbackToken:currentFeedbackLinkToken}:{})}));
        closeModal();
        if(emailLink){currentFeedbackLinkToken=null;toast('Thank you. Your feedback has been recorded.','ok');}
        else {renderQueueTicket();toast('Thank you for your feedback.','ok');}
      }
      catch(e){if(e.status===401&&!currentFeedbackLinkToken)SharedAppointments.verify(()=>submitVisitFeedback(id,data));else toast(escapeHtml(e.message),'err');}
      finally{feedbackBusy=false;}
    };
    const oldLookup=lookupMyVisit;
    lookupMyVisit=async function(){const code=normVisitRef(document.getElementById('cvInput').value);const local=loadDB().queues.find(q=>q.visitId===code);if(local||sessionStorage.getItem('ossuniserve_visitor_token'))return oldLookup();SharedAppointments.verify(()=>oldLookup());};
    if(currentPublicChatId)request('/chats/'+currentPublicChatId).then(cache).then(()=>{if(visitorView==='chat')renderChatScreen();}).catch(()=>{currentPublicChatId=null;});
  }
  if(!staff&&!visitor&&typeof renderPublicDisplay==='function'){
    // The public endpoint is a complete snapshot of active entries, not a delta.
    // Entries that disappear from it have finished and must not remain cached.
    let publicQueues=[];
    const loadLandingState=loadDB,saveLandingState=saveDB;
    loadDB=function(){return {...loadLandingState(),queues:publicQueues};};
    saveDB=function(db){saveLandingState({...db,queues:loadLandingState().queues});};
    var refreshPublicQueue=async function(){
      const queue=await request('/public-queue','GET',null,{cache:'no-store'});
      publicQueues=queue.queues||[];window.UniServePublicAppointments=Array.isArray(queue.appointments)?queue.appointments:[];renderLandingLive();
    };
    request('/services').then(cache).then(()=>{renderServicesPreview();renderLandingInfo();}).catch(()=>{});
    const original=renderPublicDisplay;let loading=false;
    renderPublicDisplay=async function(){if(loading)return;loading=true;try{
      const [,settings,intake]=await Promise.all([refreshPublicQueue(),request('/settings'),request('/walk-in-capacity').catch(()=>null)]);
      cache(settings);window.UniServeWalkInCapacity=intake;await original();const el=document.getElementById('publicDisplayContent');if(el){el.dataset.uxLoaded='true';el.querySelector('.ux-refresh-warning')?.remove();}
    }catch(_){window.UniServeWalkInCapacity=null;const el=document.getElementById('publicDisplayContent');if(el){if(el.dataset.uxLoaded==='true'){if(!el.querySelector('.ux-refresh-warning'))el.insertAdjacentHTML('afterbegin','<p class="ux-refresh-warning" role="status">Live updates are temporarily unavailable. Displayed information may not be current.</p>');}else el.innerHTML='<div class="card card-pad" role="status">Live queue is temporarily unavailable. Try again shortly.</div>';}}finally{loading=false;}};
    window.addEventListener('uniserve:connection-restored',()=>{const display=document.getElementById('publicDisplay');if(!document.hidden&&display&&!display.hidden)renderPublicDisplay();});
    Promise.all([refreshPublicQueue(),request('/walk-in-capacity').catch(()=>null)]).then(([,intake])=>{window.UniServeWalkInCapacity=intake;renderLandingLive();}).catch(()=>{});
    setInterval(()=>{if(!document.hidden&&!document.getElementById('landing').hidden)refreshPublicQueue().catch(()=>{});},15000);
    document.addEventListener('visibilitychange',()=>{if(!document.hidden&&!document.getElementById('landing').hidden)refreshPublicQueue().catch(()=>{});});
  }
})();
