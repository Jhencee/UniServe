(function () {
  const API=(globalThis.UniServeConfig?.apiBase||'http://127.0.0.1:8000/api');
  const attachmentCache=new Map(), privateRecords=new Map();
  const originalLoad=loadDB, originalSave=saveDB;
  loadDB=function(){const db=originalLoad();db.transactions=(db.transactions||[]).map(t=>privateRecords.get(t.id)||t);for(const a of [...db.appointments||[],...db.transactions||[]])if(attachmentCache.has(a.id))a.attachments=attachmentCache.get(a.id);return db;};
  function snapshot(db) {
    const copy=JSON.parse(JSON.stringify(db));
    for(const record of [...copy.appointments||[],...copy.transactions||[]]) {
      if(!record.shared)continue;
      const confidential=copy.services?.find(service=>service.key===(record.serviceKey||record.service))?.confidential ?? ['incident_report','concern','scholarship_txn','excuse_letter'].includes(record.serviceKey||record.service);
      if(record.restricted||confidential)attachmentCache.delete(record.id);
      if(!record.restricted&&!confidential&&attachmentCache.has(record.id)){
        const previous=attachmentCache.get(record.id);
        attachmentCache.set(record.id,(record.attachments||[]).map((file,index)=>({...file,...(!file.dataUrl&&previous[index]?.name===file.name&&previous[index]?.dataUrl?{dataUrl:previous[index].dataUrl}:{})})));
      }
      if(!confidential&&(record.attachments||[]).some(file=>file.dataUrl))attachmentCache.set(record.id,record.attachments);
      delete record.documentVersions;
      record.attachments=(record.attachments||[]).map(({dataUrl,...metadata})=>metadata);
    }
    const safeFields=new Set(['id','code','service','status','caseStatus','pickupStatus','createdAt','completedAt','waitingTimeMin','serviceTimeMin','totalTimeMin','shared']);
    for(const record of copy.transactions||[]) {
      const confidential=copy.services?.find(service=>service.key===record.service)?.confidential ?? ['incident_report','concern','scholarship_txn','excuse_letter'].includes(record.service);
      if(!record.shared||!confidential)continue;
      if(record.restricted)privateRecords.delete(record.id);
      else privateRecords.set(record.id,{...record,attachments:(record.attachments||[]).map(({dataUrl,...metadata})=>metadata)});
      for(const field of Object.keys(record))if(!safeFields.has(field))delete record[field];
      Object.assign(record,{name:'Restricted record',type:'',restricted:true});
    }
    return copy;
  }
  saveDB=function(db){originalSave(snapshot(db));};
  async function request(path,method='GET',body,options={}) {
    const session=JSON.parse(sessionStorage.getItem('ossuniserve_session')||'{}');
    const headers={Accept:'application/json','Content-Type':'application/json'};
    if(typeof visitorView==='undefined') headers.Authorization='Bearer '+(session.token||'');
    else headers['X-Visitor-Token']=sessionStorage.getItem('ossuniserve_visitor_token')||'';
    const response=await fetch(API+path,{method,headers,...(options.signal?{signal:options.signal}:{}),...(body?{body:JSON.stringify(body)}:{})});
    const result=await response.json();
    if(!response.ok){const e=Error(Object.values(result.errors||{}).flat().join(' ')||result.message||'Request failed.');e.status=response.status;throw e;}
    return result;
  }
  function cache(result) {
    if(typeof visitorView==='undefined'&&typeof sharedQueueSnapshot!=='undefined')for(const q of [...(result.queues||[]),...(result.queue?[result.queue]:[])])sharedQueueSnapshot.set(q.id,JSON.stringify(q));
    const db=loadDB();
    if(result.appointments) db.appointments=db.appointments.filter(a=>!a.shared).concat(result.appointments);
    if(result.appointment) db.appointments=db.appointments.filter(a=>a.id!==result.appointment.id&&(!result.appointment.visitId||a.visitId!==result.appointment.visitId)).concat(result.appointment);
    if(result.queue) db.queues=db.queues.filter(q=>q.id!==result.queue.id).concat(result.queue);
    // API snapshots are cached directly; never enqueue another write for a read.
    (window.SecureState?SecureState.persist(snapshot(db)):localStorage.setItem(DB_KEY,JSON.stringify(snapshot(db))));
    if(typeof refreshSidebarCounts==='function')refreshSidebarCounts();
    if(typeof window.refreshSidebarNotificationCount==='function')window.refreshSidebarNotificationCount();
    return result;
  }
  function verify(onSuccess, context={}) {
    const description=context.purpose==='submission'?'Verify the email in your details before submitting. We will email you a six-digit code.':context.purpose==='cancellation'?'To cancel your appointment, verify its email address. We will email you a six-digit verification code.':context.purpose==='chat'?'Verify your email to send a question or concern to OSS, or reopen your conversation.':'Verify your email to securely access your visits and requests.';
    openModal('Verify your email', `<p class="field-hint">${description}</p><div class="field"><label for="appointmentEmail">Email</label><input id="appointmentEmail" type="email" autocomplete="email" placeholder="name@example.com" value="${escapeHtml(context.email||'')}" ${context.purpose==='submission'?'readonly':''} required><p id="appointmentEmailStatus" class="field-hint" role="status" aria-live="polite"></p></div>${window.VisitorTurnstile?VisitorTurnstile.markup('appointmentSecurity'):''}`,[
      {label:'Cancel',cls:'btn-ghost',action:closeModal},
      {label:'Send Code',cls:'btn-primary',action:async()=>{
        const input=document.getElementById('appointmentEmail');
        const status=document.getElementById('appointmentEmailStatus');
        const button=document.getElementById('modalBtn1');
        const email=input.value.trim();
        const visitorType=context.visitorType||'Student';
        if(!allowedVisitorEmail(email,visitorType)){
          status.textContent=visitorEmailError(visitorType,email);
          input.setAttribute('aria-invalid','true');input.focus();return;
        }
        input.removeAttribute('aria-invalid');
        const cooldownKey='visitor:'+email;
        if(window.CodeCooldown?.remaining(cooldownKey)){
          window.CodeCooldown.bind(button,cooldownKey,'Send Code');return;
        }
        window.CodeCooldown?.unbind(button);
        button.disabled=true;button.textContent='Sending…';
        status.textContent='Requesting your verification code…';
        try {
          const turnstileToken=window.VisitorTurnstile?await VisitorTurnstile.getToken('appointmentSecurity'):'';
          let challenge;
          try { challenge=await request('/history/code','POST',{email,turnstileToken}); }
          finally { window.VisitorTurnstile?.reset('appointmentSecurity'); }
          window.CodeCooldown?.start(cooldownKey);
          openModal('Verify your email', `<p class="field-hint">A verification code has been requested for ${escapeHtml(email)}.</p><div class="field"><label class="verification-code-label" for="appointmentCode">Verification code</label><input id="appointmentCode" class="verification-code-input" placeholder="000000" inputmode="numeric" maxlength="6" autocomplete="one-time-code"></div><div id="appointmentResend" style="display:flex;justify-content:center;margin-top:12px"></div>`,[
            {label:'Cancel',cls:'btn-ghost',action:closeModal},
            {label:'Verify',cls:'btn-primary',action:async()=>{
              try {const result=await request('/history/verify','POST',{challengeId:challenge.challengeId,code:document.getElementById('appointmentCode').value.trim()});sessionStorage.setItem('ossuniserve_visitor_token',result.visitorToken);cache(result);window.dispatchEvent(new CustomEvent('uniserve:visitor-verified',{detail:{queueIds:(result.queues||[]).map(q=>q.id)}}));closeModal();await onSuccess();}catch(e){toast(escapeHtml(e.message),'err');}
            }},
            {label:'Resend code',cls:'btn-ghost resend-text',action:()=>{
              if(window.CodeCooldown?.remaining(cooldownKey))return;
              // A fresh security check is required for every code, so reopen the
              // request step instead of sending automatically.
              verify(onSuccess,{...context,email});
              const reopened=document.getElementById('appointmentEmailStatus');if(reopened)reopened.textContent='Complete the security check, then select Send Code for a new code. Your previous code will stop working.';
            }}
          ]);
          const resendButton = document.getElementById('modalBtn2');
          document.getElementById('appointmentResend').appendChild(resendButton);
          window.CodeCooldown?.bind(resendButton,cooldownKey);
        }catch(e){status.textContent=e.message==='Failed to fetch'?'Cannot reach the server. Check your connection and try again.':e.message;}
        finally{if(button.isConnected){button.disabled=false;button.textContent='Send Code';}}
      }}
    ]);
    const emailInput=document.getElementById('appointmentEmail');
    const sendButton=document.getElementById('modalBtn1'),status=document.getElementById('appointmentEmailStatus');
    const updateSendState=()=>{
      const email=emailInput.value.trim(),valid=allowedVisitorEmail(email,context.visitorType||'Student'),key='visitor:'+email;
      if(!valid){window.CodeCooldown?.unbind(sendButton);sendButton.disabled=true;sendButton.textContent='Send Code';emailInput.setAttribute('aria-invalid',email?'true':'false');status.textContent=email?visitorEmailError(context.visitorType||'Student',email):'';return;}
      emailInput.removeAttribute('aria-invalid');status.textContent='';
      if(window.CodeCooldown?.remaining(key))window.CodeCooldown.bind(sendButton,key,'Send Code');
      else{window.CodeCooldown?.unbind(sendButton);sendButton.disabled=false;sendButton.textContent='Send Code';}
    };
    emailInput.addEventListener('input',updateSendState);updateSendState();
    window.VisitorTurnstile?.mount('appointmentSecurity');
  }
  function allowedVisitorEmail(email,type){
    if(typeof isValidVisitorEmail==='function')return isValidVisitorEmail(email,type);
    const value=String(email||'').trim().toLowerCase();
    return /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(value)&&(type==='Student'?['gmail.com','iskolarngbayan.pup.edu.ph'].includes(value.split('@').pop()):value.endsWith('@gmail.com'));
  }
  function visitorEmailError(type,email){
    if(typeof visitorEmailIssue==='function'&&email!==undefined)return visitorEmailIssue(email,type)||'';
    // Same wording as the Visitor Portal when its helpers are not loaded on this page.
    const value=String(email??'').trim().toLowerCase();
    if(email!==undefined&&!value)return 'Enter your email address.';
    if(email!==undefined&&!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(value))return 'Enter a complete email address, for example name@gmail.com.';
    return typeof visitorEmailPolicyMessage==='function'?visitorEmailPolicyMessage(type):type==='Student'?'Students may use a @gmail.com or @iskolarngbayan.pup.edu.ph email address.':'Guests may use a @gmail.com email address.';
  }
  async function visitorRequest(path,method='GET',body) {
    try{return cache(await request(path,method,body));}
    catch(e){if(e.status===401){verify(async()=>{
      let result;
      try{result=cache(await request(path,method,body));}
      catch(error){
        // The pass kept in this tab belongs to another email (e.g. a shared OSS device): forget it instead of showing an error page.
        if(error.status===403&&typeof myActiveQueueId!=='undefined'&&/^\/visits\//.test(path)){myActiveQueueId=null;if(typeof visitStep!=='undefined'&&visitStep==='ticket')visitStep='pick';persistSession();toast('The previous visit pass on this device belongs to another email and was closed.','warn');if(typeof navigateVisitor==='function')navigateVisitor(typeof visitorView!=='undefined'?visitorView:'visit');return;}
        throw error;
      }
      if(result.queue){myActiveQueueId=result.queue.id;persistSession();renderQueueTicket();}
      else if(result.appointment)showPassModalReadonly(result.appointment,true);
      else if(result.cancelled){const id=decodeURIComponent(path.split('/')[2]),a=loadDB().appointments.find(a=>a.id===id);if(a){const updated=cache(await request('/appointments/visit/'+encodeURIComponent(a.visitId||a.id)));showPassModalReadonly(updated.appointment,true);}}
    });return null;}throw e;}
  }
  async function ensureEmail(email, onVerified, visitorType='Student') {
    try { await request('/history/session','POST',{email}); return true; }
    catch(e) {
      if(e.status===401 || e.status===403) { verify(onVerified,{purpose:'submission',email,visitorType}); return false; }
      throw e;
    }
  }
  const correctionOptions=['Upload a clearer copy.','Upload the complete document, including all pages.','Upload the correct document for this service.','Add the required signature.','Correct the details to match your ID.','Bring the original document to OSS.'];
  window.toggleDocumentCorrection=function(select){
    const field=document.getElementById(select.id+'OtherField');
    field.hidden=select.value!=='Other';
    if(!field.hidden)field.querySelector('textarea').focus();
  };
  function correctionSelectHtml(index,reason=''){
    const selected=correctionOptions.includes(reason)?reason:reason?'Other':'';
    return '<div class="field"><label for="documentReason'+index+'">Correction instructions</label><select id="documentReason'+index+'" onchange="toggleDocumentCorrection(this)"><option value="">Select an instruction</option>'+correctionOptions.concat('Other').map(option=>'<option'+(selected===option?' selected':'')+'>'+escapeHtml(option)+'</option>').join('')+'</select></div><div class="field" id="documentReason'+index+'OtherField"'+(selected==='Other'?'':' hidden')+'><label for="documentReason'+index+'Other">Other instruction</label><textarea id="documentReason'+index+'Other" maxlength="1000" rows="2" placeholder="Explain what needs to be corrected.">'+escapeHtml(selected==='Other'?reason:'')+'</textarea></div>';
  }
  function documentRequirementSelect(a,index,review) {
    const db=loadDB(),service=(db.services||[]).find(s=>s.key===(a.serviceKey||a.service)||s.label===a.service);
    const requirements=[...new Set((service?.appointmentRequirements??service?.requirements??[]).map(label=>String(label).trim()).filter(Boolean))];
    if(!requirements.length)return '';
    return '<div class="field"><label for="documentRequirement'+index+'">Requirement covered</label><select id="documentRequirement'+index+'"><option value="">Select a requirement</option>'+requirements.map(label=>'<option value="'+escapeHtml(label)+'"'+(review.requirement===label&&review.serviceKey===service.key?' selected':'')+'>'+escapeHtml(label)+'</option>').join('')+'</select></div>';
  }
  function documentReviewSummary(a) {
    const files=a.attachments||[],accepted=files.filter(f=>f.review?.status==='Accepted').length,corrections=files.filter(f=>['Needs correction','Invalid'].includes(f.review?.status)).length,pending=files.length-accepted-corrections;
    return '<div class="document-review-summary"><p><strong>'+accepted+' of '+files.length+' verified</strong> &middot; '+pending+' pending &middot; '+corrections+' require replacement</p></div>';
  }
  async function loadRequirementFile(button) {
    const id=button.dataset.visitId, index=Number(button.dataset.index), expected=button.dataset.name;
    const result=await request('/appointments/visit/'+encodeURIComponent(id));
    const file=result.appointment?.attachments?.[index];
    if(!file || (expected && file.name!==expected)) throw Error('The document list changed. Reopen the appointment to see the current files.');
    const match=typeof file.dataUrl==='string'&&file.dataUrl.match(/^data:(application\/pdf|image\/png|image\/jpeg);base64,([A-Za-z0-9+/=]+)$/);
    if(!match)throw Error('This file is unavailable.');
    return {file,match};
  }
  window.downloadRequirementFile=async function(button){
    if(button.disabled)return;button.disabled=true;
    try{
      const {file,match}=await loadRequirementFile(button);
      const bytes=Uint8Array.from(atob(match[2]),character=>character.charCodeAt(0));
      const url=URL.createObjectURL(new Blob([bytes],{type:match[1]})),link=document.createElement('a');
      link.href=url;link.download=file.name||'document';document.body.appendChild(link);link.click();link.remove();setTimeout(()=>URL.revokeObjectURL(url),60000);
    }catch(error){toast(escapeHtml(error.message||'Could not download this file. Please try again.'),'err');}
    finally{button.disabled=false;}
  };
  window.previewRequirementPdf=async function(button){
    if(button.disabled)return;button.disabled=true;
    const viewer=window.open('','_blank');
    if(!viewer){button.disabled=false;toast('Allow pop-ups for this site to view the file.','warn');return;}
    try{
      viewer.opener=null;
      const {match}=await loadRequirementFile(button);
      const bytes=Uint8Array.from(atob(match[2]),character=>character.charCodeAt(0));
      const url=URL.createObjectURL(new Blob([bytes],{type:match[1]}));viewer.location.replace(url);setTimeout(()=>URL.revokeObjectURL(url),300000);
    }catch(error){viewer.close();toast(escapeHtml(error.message||'Could not open this file. Please try again.'),'err');}
    finally{button.disabled=false;}
  };
  window.markRequirementMissing=async function(button){
    const id=button.dataset.visitId,requirement=button.dataset.requirement,a=loadDB().appointments.find(record=>record.id===id);if(!a||button.disabled)return;
    button.disabled=true;try{cache(await request('/appointments/'+encodeURIComponent(id)+'/missing-requirement','POST',{requirement,revision:a.revision}));toast('Requirement marked Missing.','ok');if(typeof reviewAppointmentRequirements==='function')await reviewAppointmentRequirements(id);}catch(error){toast(escapeHtml(error.message),'err');}finally{button.disabled=false;}
  };
  window.submitMissingRequirement=async function(button){
    const id=button.dataset.visitId,requirement=button.dataset.requirement,input=button.parentElement.querySelector('input[type=file]'),file=input?.files?.[0];
    if(!file){toast('Choose a file.','err');return;}if(file.size>5*1024*1024||!['application/pdf','image/png','image/jpeg'].includes(file.type)){toast('Choose a PDF, PNG or JPEG file up to 5 MB.','err');return;}
    button.disabled=true;try{const latest=await visitorRequest('/appointments/visit/'+encodeURIComponent(id));if(!latest)return;const [attachment]=await readFilesAsAttachments([file]);const result=await visitorRequest('/appointments/'+encodeURIComponent(id)+'/documents','POST',{name:attachment.name,dataUrl:attachment.dataUrl,requirement,revision:latest.appointment.revision});if(result){showPassModalReadonly(result.appointment,true);toast('Requirement submitted for verification.','ok');}}catch(error){toast(escapeHtml(error.message),'err');}finally{button.disabled=false;}
  };
  window.documentReviewHtml=function(a,editable=false){
    if(!a)return '';
    const canEdit=editable&&a.shared&&!a.restricted&&['Requested','Booked','Checked-in','Completed'].includes(a.status);
    const svc=(loadDB().services||[]).find(item=>item.key===(a.serviceKey||a.service)||item.label===a.service);
    const required=svc?.appointmentRequirements??svc?.requirements??[], files=a.attachments||[], missing=a.missingRequirements||[];
    const missingHtml=typeof state_view!=='undefined'?required.filter(name=>!files.some(file=>file.review?.requirement===name)).map(name=>'<div class="document-review-item"><div class="document-review-heading"><span>'+escapeHtml(name)+'</span>'+(missing.includes(name)?'<span class="pill pill-danger">Missing</span>':canEdit?'<button type="button" class="btn btn-ghost btn-sm" data-visit-id="'+escapeHtml(a.id)+'" data-requirement="'+escapeHtml(name)+'" onclick="markRequirementMissing(this)">Mark as Missing</button>':'')+'</div></div>').join(''):'';
    const historyButton=editable?'<button type="button" class="btn btn-ghost btn-sm document-history-action" data-visit-id="'+escapeHtml(a.id)+'" onclick="openDocumentHistory(this.dataset.visitId)"><span>Previous document versions</span></button>':'';
    return '<section class="document-review"><h4 class="document-review-title">Uploaded requirements</h4>'+(typeof state_view!=='undefined'?documentReviewSummary(a):'')+missingHtml+(a.attachments||[]).map((f,i)=>{
      const review=f.review||{},status=review.status||'Pending review';
      const cls=status==='Accepted'?'pill-ok':['Needs correction','Invalid'].includes(status)?'pill-danger':'pill-warn';
      const fileLink=f.confidentialFile?'<button type="button" class="attach-chip requirement-pdf-preview" data-visit-id="'+escapeHtml(a.id)+'" data-reference="'+escapeHtml(a.visitId||a.code||'')+'" data-name="'+escapeHtml(f.name||'')+'" onclick="openConfidentialFilePicker(\'appointment\',this.dataset.visitId,this.dataset.reference)" title="Request access to confidential file">'+icon('lock',13)+'<span class="fname">'+escapeHtml(f.name)+'</span><span class="fsize">Request Access</span></button>':typeof state_view!=='undefined'&&(['application/pdf','image/png','image/jpeg'].includes(f.type)||/^data:(application\/pdf|image\/png|image\/jpeg);base64,/.test(f.dataUrl||''))?'<button type="button" class="attach-chip requirement-pdf-preview" data-visit-id="'+escapeHtml(a.id)+'" data-index="'+i+'" data-name="'+escapeHtml(f.name||'')+'" onclick="previewRequirementPdf(this)" title="Preview file">'+icon('paperclip',13)+'<span class="fname">'+escapeHtml(f.name)+'</span><span class="fsize">'+fmtFileSize(f.size)+'</span></button>':attachChip(f);
      const downloadButton=typeof state_view!=='undefined'&&a.shared&&!a.restricted&&!f.confidentialFile?'<button type="button" class="btn btn-ghost btn-sm requirement-download" data-visit-id="'+escapeHtml(a.id)+'" data-index="'+i+'" data-name="'+escapeHtml(f.name||'')+'" onclick="downloadRequirementFile(this)" title="Download" aria-label="Download '+escapeHtml(f.name||'document')+'">'+icon('download',16)+'</button>':'';
      return '<div class="document-review-item"><div class="document-review-heading"><div class="document-review-file">'+fileLink+'</div>'+downloadButton+(!canEdit?'<span class="pill '+cls+'">'+escapeHtml(UniServeUX.statusLabel(status))+'</span>':'')+'</div>'+
        (!canEdit&&review.requirement?'<p class="field-hint">Requirement: '+escapeHtml(review.requirement)+'</p>':'')+
        (!canEdit&&review.reason?'<p class="field-hint">'+escapeHtml(review.reason)+'</p>':'')+
        (!canEdit&&review.reviewedAt?'<p class="field-hint">Reviewed '+escapeHtml(String(fmtDateTime(review.reviewedAt)).replace(/&middot;/g, '\u00b7'))+'</p>':'')+
        (!editable&&typeof visitorView!=='undefined'&&['Needs correction','Invalid'].includes(status)&&['Requested','Booked'].includes(a.status)?'<div class="field"><label for="replacement'+i+'">Corrected document</label><input id="replacement'+i+'" type="file" accept="application/pdf,image/png,image/jpeg"><button type="button" class="btn btn-ghost btn-sm" data-visit-id="'+escapeHtml(a.id)+'" data-index="'+i+'" onclick="replaceVisitDocument(this)">Submit replacement</button></div>':'')+
        (canEdit?'<div class="document-review-form" oninput="markDocumentReadinessUnsaved(this)" onchange="markDocumentReadinessUnsaved(this)">'+documentRequirementSelect(a,i,review)+'<div class="field"><label for="documentStatus'+i+'">Readiness decision</label><select id="documentStatus'+i+'" data-review-index="'+i+'" onchange="toggleDocumentReviewCorrection(this)">'+['Pending review','Accepted','Needs correction','Invalid'].map(decision=>'<option value="'+escapeHtml(decision)+'"'+(decision===status?' selected':'')+'>'+UniServeUX.statusLabel(decision)+'</option>').join('')+'</select></div><div id="documentCorrection'+i+'"'+(['Needs correction','Invalid'].includes(status)?'':' hidden')+'>'+correctionSelectHtml(i,review.reason||'')+'</div><button type="button" class="btn btn-primary btn-sm" data-review-id="'+escapeHtml(a.id)+'" data-review-index="'+i+'" onclick="saveDocumentReview(this)"'+(review.reviewedAt?' disabled':'')+'>Save readiness</button><p class="field-hint document-save-state" role="status" aria-live="polite" data-state="'+(review.reviewedAt?'saved':'unsaved')+'">'+(review.reviewedAt?'Saved &middot; '+escapeHtml(String(fmtDateTime(review.reviewedAt)).replace(/&middot;/g,' / ')):'Not saved yet')+'</p></div>':'')+'</div>';
    }).join('')+historyButton+'</section>';
  };
  window.additionalRequirementHtml=function(a){
    if(!a?.shared||!['Requested','Booked','Checked-in','Completed'].includes(a.status))return '';
    const tasks=a.followUpTasks||(a.followUpTask?[a.followUpTask]:[]);
    const pendingTask=tasks.find(task=>{
      if(task.completed||String(task.text||'').trim().toLowerCase()!=='submit missing requirements')return false;
      const taskTime=Date.parse(task.updatedAt||'');
      return !(a.attachments||[]).some(file=>file.additional&&(file.followUpTaskId?file.followUpTaskId===(task.id||'legacy'):(!Number.isFinite(taskTime)||Date.parse(file.uploadedAt||'')>=taskTime)));
    });
    if(!pendingTask)return '';
    const count=(a.attachments||[]).length;
    if(count>=60)return '<p class="requirements-note">The maximum of 60 uploaded files has been reached. Contact OSS for help.</p>';
    return '<div class="additional-requirement field"><span class="additional-requirement-label">Submit a missing requirement</span><label class="dropzone" for="additionalRequirement" ondragover="event.preventDefault();this.classList.add(\'drag\')" ondragleave="this.classList.remove(\'drag\')" ondrop="dropAdditionalRequirement(event)"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m21 11-8.4 8.4a5.5 5.5 0 0 1-7.8-7.8l8.4-8.4a3.5 3.5 0 0 1 5 5l-8.5 8.5a1.5 1.5 0 0 1-2.1-2.1l7.8-7.8"/></svg><span><b>Choose a file</b> or drag it here</span><small>PDF, JPG or PNG &middot; up to 5 MB</small></label><input id="additionalRequirement" type="file" hidden accept="application/pdf,image/png,image/jpeg" onchange="showAdditionalRequirementFile(this)"><p id="additionalRequirementName" role="status">OSS will review your submission.</p><button type="button" class="btn btn-ghost btn-sm" data-visit-id="'+escapeHtml(a.id)+'" data-task-id="'+escapeHtml(pendingTask.id||'legacy')+'" onclick="submitAdditionalRequirement(this)">Submit requirement</button></div>';
  };
  window.showAdditionalRequirementFile=function(input){
    const status=document.getElementById('additionalRequirementName');
    if(status)status.textContent=input.files?.[0]?.name||'OSS will review your submission.';
  };
  window.dropAdditionalRequirement=function(event){
    event.preventDefault();event.currentTarget.classList.remove('drag');
    const input=document.getElementById('additionalRequirement'),files=event.dataTransfer?.files;
    if(!input||!files?.length)return;
    if(files.length!==1){toast('Choose one file at a time.','err');return;}
    input.files=files;showAdditionalRequirementFile(input);
  };
  window.submitAdditionalRequirement=async function(button){
    const id=button.dataset.visitId,file=document.getElementById('additionalRequirement')?.files?.[0];
    if(!file){toast('Choose a document to submit.','err');return;}
    if(file.size>5*1024*1024){toast('Each file must be at most 5 MB.','err');return;}
    if(!['application/pdf','image/png','image/jpeg'].includes(file.type)){toast('Use a PDF, PNG or JPEG file.','err');return;}
    button.disabled=true;
    try{
      const latest=await visitorRequest('/appointments/visit/'+encodeURIComponent(id));if(!latest)return;
      const [attachment]=await readFilesAsAttachments([file]);
      const result=await visitorRequest('/appointments/'+encodeURIComponent(id)+'/documents','POST',{name:attachment.name,dataUrl:attachment.dataUrl,revision:latest.appointment.revision,taskId:button.dataset.taskId});
      if(result){cache(result);if(myActiveQueueId)await renderQueueTicket();else showPassModalReadonly(result.appointment,true);toast('Requirement submitted for OSS review.','ok');}
    }catch(e){toast(escapeHtml(e.message),'err');}finally{button.disabled=false;}
  };
  window.replaceVisitDocument=async function(button){
    const id=button.dataset.visitId,index=button.dataset.index,a=loadDB().appointments.find(a=>a.id===id),input=document.getElementById('replacement'+index),key=JSON.stringify([String(id),String(index)]),file=window.replacementFiles?.get(key)||input?.files?.[0];
    if(!a||!file){toast('Choose a corrected document.','err');return;}
    if(file.size>5*1024*1024){toast('Each file must be at most 5 MB.','err');return;}
    button.disabled=true;
    try{const latest=await visitorRequest('/appointments/visit/'+encodeURIComponent(id));if(!latest)return;const [attachment]=await readFilesAsAttachments([file]);const result=await visitorRequest('/appointments/'+encodeURIComponent(id)+'/documents/'+index,'PUT',{name:attachment.name,dataUrl:attachment.dataUrl,revision:latest.appointment.revision});if(result){window.replacementFiles?.delete(key);cache(result);showPassModalReadonly(result.appointment,true);toast('Replacement submitted for staff review.','ok');}}catch(e){toast(escapeHtml(e.message),'err');}finally{button.disabled=false;}
  };
  window.markDocumentReadinessUnsaved=function(form){
    const note=form.querySelector('.document-save-state'),button=form.querySelector('button[data-review-id]');
    note.textContent='Unsaved changes';note.dataset.state='unsaved';button.disabled=false;
  };
  window.toggleDocumentReviewCorrection=function(select){
    const field=document.getElementById('documentCorrection'+select.dataset.reviewIndex);
    field.hidden=!['Needs correction','Invalid'].includes(select.value);
  };
  window.saveDocumentReview=async function(button){
    const id=button.dataset.reviewId,index=Number(button.dataset.reviewIndex),a=loadDB().appointments.find(a=>a.id===id);
    if(!a)return;
    const status=document.getElementById('documentStatus'+index).value,choice=document.getElementById('documentReason'+index).value;
    const reason=['Needs correction','Invalid'].includes(status)?(choice==='Other'?document.getElementById('documentReason'+index+'Other').value.trim():choice):'';
    if(['Needs correction','Invalid'].includes(status)&&!reason){toast('Explain what the visitor needs to correct.','err');document.getElementById('documentReason'+index).focus();return;}
    const requirementField=document.getElementById('documentRequirement'+index),requirement=requirementField?.value||'';
    if(status==='Accepted'&&requirementField&&!requirement){toast('Select the requirement this document covers.','err');requirementField.focus();return;}
    const form=button.closest('.document-review-form'),saveState=form.querySelector('.document-save-state');
    const fields=[...form.querySelectorAll('select,textarea,input,button')];
    fields.forEach(field=>field.disabled=true);button.textContent='Saving...';saveState.textContent='Saving readiness...';saveState.dataset.state='saving';
    try{const result=cache(await request('/appointments/'+encodeURIComponent(id)+'/documents/'+index,'PATCH',{status,reason,requirement,revision:a.revision}));const updated=document.createElement('div');updated.innerHTML=documentReviewHtml(result.appointment,true);const summary=button.closest('.document-review')?.querySelector('.document-review-summary');if(summary&&updated.querySelector('.document-review-summary'))summary.replaceWith(updated.querySelector('.document-review-summary'));button.closest('.document-review-item').replaceWith(updated.querySelectorAll('.document-review-item')[index]);if(typeof state_view!=='undefined'&&state_view==='appointments'&&typeof renderApptTable==='function')renderApptTable();toast('Readiness saved.','ok');}
    catch(e){saveState.textContent='Not saved. '+(e.status===409?'This record changed. Reopen requirements to review the latest version.':'Try saving again.');saveState.dataset.state='unsaved';toast(escapeHtml(e.message),'err');if(e.status===409){try{cache(await request('/appointments'));}catch{}}}
    finally{fields.forEach(field=>field.disabled=false);button.textContent='Save readiness';}
  };
  window.SharedAppointments={request,cache,verify,visitorRequest,ensureEmail,clearPrivateCache:()=>{attachmentCache.clear();privateRecords.clear();}};
  window.addEventListener('uniserve:session-ended',()=>window.SharedAppointments.clearPrivateCache());
  window.requestNewSchedule=function(id){
    openModal('Request a new schedule','<p class="field-hint">Your details and uploads will be retained. OSS must confirm a new date and time; your current booking remains until then.</p>'+reasonSelectHtml('rescheduleReason',['Class or exam conflict','Work schedule conflict','Illness or medical appointment','Family emergency','Travel or transportation difficulty','Additional time to prepare requirements'])+'',[
      {label:'Back',cls:'btn-ghost',action:closeModal},
      {label:'Send request',cls:'btn-primary',action:async()=>{
        try{const result=await visitorRequest('/appointments/'+encodeURIComponent(id)+'/reschedule-request','POST',{reason:readSelectedReason('rescheduleReason')});if(result)showPassModalReadonly(result.appointment,true);}catch(e){toast(escapeHtml(e.message),'err');}
      }}
    ]);
  };
  async function services(metadata=false){const result=await request(metadata?'/services?metadata=1':'/services'),db=loadDB();db.services=result.services;(window.SecureState?SecureState.persist(snapshot(db)):localStorage.setItem(DB_KEY,JSON.stringify(snapshot(db))));}
  services(typeof visitorView==='undefined').then(()=>{if(typeof visitorView!=='undefined' && visitorView==='visit' && visitStep==='pick')renderVisitScreen();}).catch(()=>{});
  window.cancelSharedAppointment=async function(id){
    try {
      const a=loadDB().appointments.find(a=>a.id===id);
      if(typeof visitorView==='undefined'){
        if(!await UniServeUX.confirm('Cancel appointment?','Cancel this appointment and stop its pending reminder emails?','Cancel appointment'))return;
        await request('/appointments/'+encodeURIComponent(id)+'/cancel','POST',{});closeModal();await renderAppointments(true);
      }
      else {
        if(!a)throw Error('Appointment not found. Open your visit again.');
        verify(async()=>{
          if(!await UniServeUX.confirm('Cancel appointment?','Are you sure you want to cancel appointment '+(a.visitId||'')+'? You will need to start a new visit if you still need this service.','Yes, cancel appointment'))return;
          await request('/appointments/'+encodeURIComponent(id)+'/cancel','POST',{});
          const updated=cache(await request('/appointments/visit/'+encodeURIComponent(a.visitId||a.id)));
          showPassModalReadonly(updated.appointment,true);
        },{purpose:'cancellation',email:a.email});
      }
    }catch(e){toast(escapeHtml(e.message),'err');}
  };
  if(document.body?.dataset.portal==='admin') {
    const originalCalendar=renderCalendar;
    renderCalendar=async function(){try{cache(await request('/appointments?metadata=1'));if(state_view==='calendar')originalCalendar();}catch(e){if(state_view==='calendar')toast(escapeHtml(e.message),'err');}};
    const originalServices=renderServicesManage;
    renderServicesManage=async function(){const editorOpens=typeof svcEditorOpenCount==='number'?svcEditorOpenCount:0;try{await services(true);if(state_view==='services'&&editorOpens===(typeof svcEditorOpenCount==='number'?svcEditorOpenCount:0))originalServices();}catch(e){if(state_view==='services')toast(escapeHtml(e.message),'err');}};
    let recordRefreshPromise=null;
    async function records() {
      if(recordRefreshPromise)return recordRefreshPromise;
      recordRefreshPromise=(async()=>{
        const result=await request('/service-records','GET',undefined,{signal:AbortSignal.timeout(30000)}),db=loadDB();
        window.UniServeLifecycleIntegration=result.lifecycleIntegration===true;
        window.UniServeDigitalDeliveryAvailable=result.digitalDeliveryAvailable!==false;
        db.transactions=db.transactions.filter(t=>!t.shared && !result.transactions.some(s=>s.id===t.id||s.visitId&&s.visitId===t.visitId)).concat(result.transactions);
        db.visitorLog=db.visitorLog.filter(l=>!l.shared && !result.visitorLog.some(s=>s.id===l.id||s.visitId&&s.visitId===l.visitId)).concat(result.visitorLog);
        (window.SecureState?SecureState.persist(snapshot(db)):localStorage.setItem(DB_KEY,JSON.stringify(snapshot(db))));
        if(typeof refreshSidebarCounts==='function')refreshSidebarCounts();
        if(typeof window.refreshSidebarNotificationCount==='function')window.refreshSidebarNotificationCount();
      })();
      try{await recordRefreshPromise;}finally{recordRefreshPromise=null;}
    }
    SharedAppointments.reloadRecords=async function(){
      // Authorization changes must not reuse a read started before the refresh.
      if(recordRefreshPromise){try{await recordRefreshPromise;}catch(_){}}
      await records();
    };
    window.addEventListener('uniserve:changed',event=>{
      if(event.detail?.resource!=='visits')return;
      records().then(()=>{
        if(state_view==='notifications')renderNotifications();
        else if(state_view==='transactions')renderTxnTable();
      }).catch(()=>{});
    });
    const originalTransactions=renderTransactions, originalLog=renderVisitorLogbook;
    const originalDashboard=renderDashboard;
    let dashboardFetchVersion=0;
    renderDashboard=async function(){
      const version=++dashboardFetchVersion,availability={queue:'loading',appointments:'loading',records:'loading'};
      window.adminDashboardRequestVersion=version;
      window.adminDashboardAvailability=availability;
      window.adminDashboardLoading=true;
      const hasSnapshot=!!document.querySelector?.('.staff-page-snapshot');
      const update=(finished=false)=>{if(state_view==='dashboard'&&version===dashboardFetchVersion&&(!hasSnapshot||finished))originalDashboard();};
      update();
      const settle=async(key,operation)=>{try{await operation();availability[key]='ready';}catch(_){availability[key]='failed';}update();};
      try { await Promise.all([
        settle('records',()=>records()),
        settle('appointments',async()=>cache(await request('/appointments?metadata=1','GET',undefined,{signal:AbortSignal.timeout(30000)}))),
        settle('queue',async()=>{try{await loadSharedQueue();}catch(_){await loadSharedQueue();}})
      ]); } finally { if(version===dashboardFetchVersion){window.adminDashboardLoading=false;if(hasSnapshot)update(true);} }
    };
    const originalReports=renderReports;
    renderReports=async function(){const queueRefresh=loadSharedQueue().then(()=>true,()=>false);try{await Promise.all([records(),request('/appointments?metadata=1').then(cache)]);if(state_view==='reports')await originalReports(queueRefresh);}catch(e){if(state_view==='reports')toast(escapeHtml(e.message),'err');}};
    renderTransactions=async function(){try{await records();if(state_view==='transactions')originalTransactions();}catch(e){if(state_view==='transactions')toast(escapeHtml(e.message),'err');}};
    renderVisitorLogbook=async function(keep,initial=false){
      const pending=initial||!document.getElementById('logBody');
      if(pending&&state_view==='logbook'&&!document.querySelector?.('.staff-page-snapshot'))originalLog(keep,true);
      try{await records();if(state_view==='logbook')originalLog(keep);}
      catch(e){if(state_view==='logbook'){if(pending)document.getElementById('content').innerHTML='<div class="card card-pad"><p role="alert">Could not refresh visitor records.</p><button type="button" class="btn btn-primary btn-sm" onclick="renderVisitorLogbook(false,true)">Retry</button></div>';else toast('Could not refresh visitor records. Please try again.','err');}}
    };
    if(state_view==='logbook')renderVisitorLogbook(true,true);
    handleCompleteQueue=async function(id){
      if(typeof queueRequirementSaving!=='undefined'&&queueRequirementSaving.has(id)){toast('Wait for the checklist to finish saving.','warn');return;}
      try{
        await loadSharedQueue();
        const db=loadDB(),q=db.queues.find(q=>q.id===id);
        if(q&&typeof queueRequirementState==='function'&&!queueRequirementState(db,q).ready){toast('Check all requirements before completing this visit.','warn');return;}
        const complete=async(documentPreparation=false)=>{const outcome=document.getElementById('queueServiceOutcome')?.value||'',reason=document.getElementById('queueOutcomeReason')?.value.trim()||'',confirmation=document.getElementById('queueFulfillmentConfirm');if(outcome==='Completed'&&!confirmation?.checked){toast('Confirm that the service has been fulfilled.','err');return;}if(outcome==='Disapproved'&&(!document.getElementById('queueSupervisorId')?.value||(document.getElementById('queueSupervisorApprovalReference')?.value||'').trim().length<8)){toast('Select the authorized immediate supervisor and enter the written approval reference.','err');return;}try{cache(await request('/queue/'+encodeURIComponent(id),'PATCH',{status:'Completed',documentPreparation,...(outcome?{serviceOutcome:outcome,outcomeReason:reason,...(outcome==='Completed'?{fulfillmentConfirmed:confirmation.checked}:{}),...(outcome==='Disapproved'?{supervisorId:document.getElementById('queueSupervisorId')?.value||'',supervisorApprovalReference:(document.getElementById('queueSupervisorApprovalReference')?.value||'').trim()}:{})}:{})}));sessionStorage.removeItem('uniserve_document_preparation:'+id);closeModal();await records();await renderQueueDashboard();renderSidebar();toast(documentPreparation?'Visit completed. Document is being prepared for delivery.':'Visit completed and logged.','ok');}catch(e){toast(escapeHtml(e.message),'err');}};
        if(q&&!q.pickupTransactionId){const preparation=q.requestStatus!=='Declined'&&q.documentOutputSnapshot!=='none'&&typeof documentPreparationSelected==='function'&&documentPreparationSelected(id);let supervisors=[];if(window.UniServeLifecycleIntegration&&!q.restricted){try{supervisors=(await request('/arta-authorities/immediate-supervisors')).supervisors||[];}catch(_){supervisors=[];}}
const supervisorFields='<div id="queueSupervisorApprovalFields" hidden><div class="field"><label for="queueSupervisorId">Immediate supervisor</label><select id="queueSupervisorId"><option value="">Select designated supervisor</option>'+supervisors.map(u=>'<option value="'+escapeHtml(u.id)+'">'+escapeHtml(u.full_name+' ('+u.arta_authority_designation+')')+'</option>').join('')+'</select></div><div class="field"><label for="queueSupervisorApprovalReference">Written approval evidence reference</label><input id="queueSupervisorApprovalReference" maxlength="500" placeholder="Official record or document reference"></div></div>';
const outcome=window.UniServeLifecycleIntegration&&!q.restricted?'<div class="field"><label for="queueServiceOutcome">Service request outcome</label><select id="queueServiceOutcome"><option value="">No status change</option>'+queueOutcomeOptions(q.requestStatus,preparation)+'</select></div><div class="field" id="queueFulfillmentField" hidden><label class="queue-requirement-row fulfillment-confirm-row" for="queueFulfillmentConfirm"><input type="checkbox" id="queueFulfillmentConfirm"><span>I confirm that the service has been fulfilled.</span></label></div><div class="field"><label for="queueOutcomeReason">Reason or note</label><textarea id="queueOutcomeReason" maxlength="1000" placeholder="Add an optional note."></textarea></div>'+supervisorFields:'';openModal('Complete visit','<p class="field-hint">'+(preparation?'Complete this visit and mark the document as being prepared for delivery.':'Complete this visit and save the service record. The service request may continue.')+'</p>'+outcome,[{label:'Cancel',cls:'btn-ghost',action:closeModal},{label:'Complete visit',cls:'btn-primary',action:()=>complete(preparation)}]);const statusControl=document.getElementById('queueServiceOutcome'),fulfillmentField=document.getElementById('queueFulfillmentField'),fulfillmentControl=document.getElementById('queueFulfillmentConfirm'),note=document.getElementById('queueOutcomeReason');if(statusControl&&fulfillmentField&&fulfillmentControl){const saveButton=document.getElementById('modalBtn1');const supervisorBlock=document.getElementById('queueSupervisorApprovalFields');const update=()=>{const fulfillmentSelected=statusControl.value==='Completed';fulfillmentField.hidden=!fulfillmentSelected;if(supervisorBlock)supervisorBlock.hidden=statusControl.value!=='Disapproved';if(!fulfillmentSelected)fulfillmentControl.checked=false;if(saveButton)saveButton.disabled=fulfillmentSelected&&!fulfillmentControl.checked;if(note)note.placeholder=fulfillmentSelected?'Optional note about service fulfillment.':statusControl.value==='Awaiting Requirements'?'Explain what requirements remain outstanding.':statusControl.value==='Disapproved'?'Required: provide the reason for disapproval.':'Add an optional note.';};statusControl.addEventListener('change',update);fulfillmentControl.addEventListener('change',update);update();}return;}
        await complete();}catch(e){toast(escapeHtml(e.message),'err');}
    };
    // Only outcomes the request lifecycle allows from its current status (TransactionLifecycleService::EDGES).
    const QUEUE_OUTCOME_EDGES={'Pending':['Under Review','Awaiting Compliance','In Progress','Completed','Declined'],'Under Review':['Awaiting Compliance','In Progress','Approved','Completed','Declined'],'Awaiting Compliance':['Under Review','Declined'],'In Progress':['Awaiting Compliance','Approved','Completed','Declined'],'Approved':['In Progress','Completed','Declined'],'For Release':['Completed'],'Released':[],'Resolved':[],'Completed':[],'Declined':[],'Cancelled':[]};
    const queueOutcomeOptions=(status,preparation)=>{const allowed=QUEUE_OUTCOME_EDGES[status];return [['Under Review','Under Review','Under review'],['Awaiting Requirements','Awaiting Compliance','Awaiting requirements'],['In Progress','In Progress','In progress'],['Approved','Approved','Approved'],['Completed','Completed','Service fulfilled'],['Disapproved','Declined','Disapproved']].filter(([value,next])=>(!allowed||allowed.includes(next))&&!(preparation&&['Completed','Disapproved'].includes(value))).map(([value,,label])=>'<option value="'+value+'">'+label+'</option>').join('');};
    const original=renderAppointments;
    renderAppointments=async function(keep){
      const content=state_view==='appointments'?document.getElementById('content'):null;
      const hadConfidentialDetails=!!content?.querySelector('.confidential-appointment-row');
      // Keep the panel in place; hide only confidential row details (shown as loading bars) until access is re-verified.
      const maskConfidentialRows=()=>content.querySelectorAll('.confidential-appointment-row').forEach(row=>{row.classList.add('is-verifying-access');row.querySelectorAll('td').forEach((cell,index)=>{cell.innerHTML=index===0&&window.UniServeUX?.spinner?UniServeUX.spinner('Verifying appointment access',14):'<span class="ux-skeleton-bar" aria-hidden="true" style="--ux-skeleton-width:'+(index%2?60:80)+'%"></span>';});row.querySelectorAll('button,a,input,select').forEach(control=>{control.disabled=true;control.tabIndex=-1;});});
      if(hadConfidentialDetails){content.setAttribute('aria-busy','true');maskConfidentialRows();}
      try{await Promise.all([request('/appointments?metadata=1').then(cache),typeof loadSharedQueue==='function'?loadSharedQueue():Promise.resolve()]);if(state_view==='appointments')original(keep);}
      catch(e){if(state_view==='appointments'){if(hadConfidentialDetails){maskConfidentialRows();content.querySelectorAll('.confidential-appointment-row .ux-spinner').forEach(spin=>spin.remove());toast('Could not verify current appointment access. Confidential details stay hidden until the next refresh.','err');}else toast(escapeHtml(e.message),'err');}}
      finally{content?.removeAttribute('aria-busy');}
    };
    adminCheckInAppointment=async function(id){
      const a=loadDB().appointments.find(a=>a.id===id);
      if(!a?.shared){toast('This legacy appointment must be migrated before check-in.','err');return;}
      const now=Date.now(),at=new Date(a.date+'T'+a.time+':00+08:00').getTime(),late=a.arrivalPolicy?.lateMinutes||60;
      if(now<at-30*60000||now>=at+late*60000){
        openModal('Review arrival time','<p class="field-hint">Check-in opens 30 minutes before the appointment. Review early or late arrivals before overriding the window. Scheduled visitors are called when their appointment time arrives.</p>'+reasonSelectHtml('arrivalOverrideReason',['Transportation delay','Class or work schedule conflict','Medical or accessibility assistance','Visitor arrived early and staff approved check-in','Office instructed a different arrival time']).replace('>Reason</label>','>Override reason</label>')+'',[{label:'Back',cls:'btn-ghost',action:closeModal},{label:'Confirm check-in',cls:'btn-primary',action:async()=>{let reason;try{reason=readSelectedReason('arrivalOverrideReason');}catch(e){toast(escapeHtml(e.message),'err');return;}try{cache(await request('/appointments/'+encodeURIComponent(id)+'/check-in','POST',{arrivalOverrideReason:reason}));closeModal();if(state_view==='queue'&&typeof renderQueueDashboard==='function')renderQueueDashboard();await renderAppointments(true);renderSidebar();toast('Checked in. Override recorded.','ok');}catch(e){toast(escapeHtml(e.message),'err');}}}]);return;
      }
      try{cache(await request('/appointments/'+encodeURIComponent(id)+'/check-in','POST',{}));closeModal();if(state_view==='queue'&&typeof renderQueueDashboard==='function')renderQueueDashboard();await renderAppointments(true);renderSidebar();toast('Checked in.','ok');}catch(e){toast(escapeHtml(e.message),'err');}
    };

  } else if(typeof visitorView!=='undefined') {
    // Visitor portal only: Super Admin loads this file without data-portal="admin" and has no visitorView.
    let appointmentRefreshBusy=false;
    setInterval(async()=>{
      if(appointmentRefreshBusy||window.UniServeRealtime?.connected||document.visibilityState==='hidden'||document.getElementById('activeModal'))return;
      if(typeof visitorHubOpen!=='undefined'&&visitorHubOpen)return;
      if(!['visit','checkvisit'].includes(visitorView)||!sessionStorage.getItem('oss_activeAppointmentId'))return;
      appointmentRefreshBusy=true;
      try{await refreshAppointmentPass();}finally{appointmentRefreshBusy=false;}
    },5000);
    refreshAppointmentPass=async function(){
      if(typeof visitorHubOpen!=='undefined'&&visitorHubOpen)return;
      const navigation=typeof visitorNavigationVersion==='undefined'?0:visitorNavigationVersion;
      const stillViewing=()=>sessionStorage.getItem('oss_activeAppointmentId')===id&&(typeof visitorNavigationVersion==='undefined'||visitorNavigationVersion===navigation)&&(typeof visitorHubOpen==='undefined'||!visitorHubOpen);
      const id=sessionStorage.getItem('oss_activeAppointmentId'),a=loadDB().appointments.find(a=>a.id===id);
      if(!id)return;
      // The appointment ID stays stable while its pending reference becomes a Visit ID.
      // Cached Visit IDs from older browser versions may no longer match the server.
      if(a?.shared)showPassModalReadonly(a,true);
      try{
        const result=await visitorRequest('/appointments/visit/'+encodeURIComponent(id));
        if(!stillViewing())return;
        if(result){showPassModalReadonly(result.appointment,true);return true;}
      }catch(e){
        if(!stillViewing())return;
        if(!a?.shared&&typeof document!=='undefined'){
          const content=document.getElementById('visitorContent');
          if(content)content.innerHTML='<div class="visitor-page-wrap"><div class="card card-pad"><p role="alert">Could not load your visit status. Please try again.</p><button type="button" class="btn btn-primary" onclick="refreshAppointmentPass()">Retry</button><button type="button" class="btn btn-ghost" onclick="navigateVisitor(\'checkvisit\')">Check another visit</button></div></div>';
        }
        if(e.status===404){
          toast(a?.shared?'Could not refresh this appointment. Your saved ticket is still shown; use Visit History to check your records.':'Could not find this appointment. Use Visit History to check your records.','err');
        }else toast(escapeHtml(e.message),'err');
      }
    };
    lookupMyVisit=async function(){
      const code=normVisitRef(document.getElementById('cvInput').value).replace(/[^A-Z0-9]/g,'').replace(/^(VIS|APT)/,'$1-');
      if(!code){visitorFormError('Enter your Visit ID.','visitorLookupError');return;}
      try{const result=await visitorRequest('/appointments/visit/'+encodeURIComponent(code));if(!result)return;if(result.queue){myActiveQueueId=result.queue.id;persistSession();renderQueueTicket();}else showPassModalReadonly(result.appointment,true);}
      catch(e){
        if(e.status!==404){visitorFormError(escapeHtml(e.message),'visitorLookupError');return;}
        try{const result=await visitorRequest('/visits/'+encodeURIComponent(code));if(result?.queue){myActiveQueueId=result.queue.id;persistSession();renderQueueTicket();}}
        catch(error){visitorFormError(error.status===404?'No visit found with that Visit ID.':escapeHtml(error.message),'visitorLookupError');}
      }
    };
  }
})();

let staffSlotVersion=0;
function selectStaffAppointmentSlot(input) {
 if(!input||input.disabled)return;
 if(typeof calendarAppointmentWarning==='function')calendarAppointmentWarning();
 if(typeof updateStaffScheduleAction==='function')updateStaffScheduleAction();
}
function staffAppointmentSlotsHtml(result) {
 const slots=result.availability||result.slots.map(time=>({time,available:true,status:'available'}));
 const available=slots.filter(slot=>slot.available).length;
 return {slots,available,options:slots.map(slot=>{
  const remaining=slot.remaining!==undefined&&slot.remaining!==null&&Number.isFinite(Number(slot.remaining))?Number(slot.remaining):null;
  const label=UniServeUX.timeLabel(slot.time)+(slot.available&&remaining!==null?' \u00B7 '+remaining+' available':'');
  return '<option value="'+escapeHtml(slot.time)+'" '+(!slot.available?'disabled':'')+'>'+escapeHtml(label)+'</option>';
 }).join('')};
}
async function refreshStaffAppointmentSlots(){
 const version=++staffSlotVersion,input=document.getElementById('mApptTime'),date=document.getElementById('mApptDate')?.value,host=document.getElementById('staffSlotChoices');
 if(!input)return;input.disabled=true;input.dataset.loading=date?'true':'false';input.dataset.placeholder=date?'Loading available times':'Choose a date first';input.innerHTML='<option value="">'+escapeHtml(input.dataset.placeholder)+'</option>';UniServeUX.refreshSelect?.(input);
 if(host){host.textContent='';host.setAttribute('role','status');}
 if(!date){if(typeof updateStaffScheduleAction==='function')updateStaffScheduleAction();return;}
 try{
  const result=await SharedAppointments.request('/appointment-slots?'+new URLSearchParams({date,office:input.dataset.office,exclude:input.dataset.appointmentId}));
  if(version!==staffSlotVersion||!input.isConnected)return;
  const options=staffAppointmentSlotsHtml(result);input.dataset.loading='false';input.dataset.placeholder=options.available?'Select an available time':'No available times';input.innerHTML='<option value="">'+escapeHtml(input.dataset.placeholder)+'</option>'+options.options;input.value='';input.disabled=!options.available;UniServeUX.refreshSelect?.(input);
  if(host)host.textContent=options.available?options.available+' available '+(options.available===1?'time':'times'):'No available times for this date. Choose another date.';
  if(typeof calendarAppointmentWarning==='function')calendarAppointmentWarning();
  if(typeof updateStaffScheduleAction==='function')updateStaffScheduleAction();
 }catch(error){
  if(version!==staffSlotVersion||!input.isConnected)return;
  input.dataset.loading='false';input.dataset.placeholder='Availability could not be loaded';input.innerHTML='<option value="">Availability could not be loaded</option>';input.disabled=true;UniServeUX.refreshSelect?.(input);
  if(host){host.textContent='Could not load times.';host.setAttribute('role','alert');const retry=document.createElement('button');retry.type='button';retry.className='btn btn-ghost btn-sm';retry.textContent='Retry';retry.onclick=()=>refreshStaffAppointmentSlots();host.append(' ',retry);}
  if(typeof updateStaffScheduleAction==='function')updateStaffScheduleAction();
  toast(escapeHtml(error.message),'err');
 }
}
