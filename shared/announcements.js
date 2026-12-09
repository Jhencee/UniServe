(function (root) {
  'use strict';
  const API = () => String(root.UniServeConfig?.apiBase || '').replace(/\/$/, '');
  const imageUrl = value => value ? (String(value).startsWith('http') ? value : API()+String(value)) : '';
  const esc = value => String(value ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
  const localDateTime = value => {
    if (!value) return '';
    const date = new Date(value);
    if (Number.isNaN(date.getTime())) return '';
    const parts = new Intl.DateTimeFormat('en-CA', {timeZone:'Asia/Manila',year:'numeric',month:'2-digit',day:'2-digit',hour:'2-digit',minute:'2-digit',hourCycle:'h23'}).formatToParts(date);
    const part = Object.fromEntries(parts.map(item => [item.type,item.value]));
    return `${part.year}-${part.month}-${part.day}T${part.hour}:${part.minute}`;
  };
  const nowLocal = () => localDateTime(new Date());
  const displayDateTime = value => {
    if (!value) return '—';
    let date;
    if (/^\d{4}-\d\d-\d\dT\d\d:\d\d$/.test(value)) date = new Date(`${value}:00+08:00`);
    else date = new Date(value);
    return Number.isNaN(date.getTime()) ? '—' : date.toLocaleString('en-PH',{timeZone:'Asia/Manila',month:'short',day:'numeric',year:'numeric',hour:'numeric',minute:'2-digit'});
  };
  const displayDate = value => {
    if (!value) return '—';
    const date = new Date(value);
    return Number.isNaN(date.getTime()) ? '—' : date.toLocaleDateString('en-PH',{timeZone:'Asia/Manila',month:'long',day:'numeric',year:'numeric'});
  };
  const token = () => { try { return JSON.parse(sessionStorage.getItem('ossuniserve_session') || '{}').token || ''; } catch (_) { return ''; } };
  const sessionRequest = (path, method='GET', body, signal) => root.UniServeUX.request(path,method,body,{signal});
  async function formRequest(path, method, form) {
    if(!API())throw Error('The announcement service is not configured.');
    const response = await fetch(API()+path,{method,headers:{Accept:'application/json',Authorization:'Bearer '+token()},body:form,signal:AbortSignal.timeout(30000)});
    const result=await response.json().catch(()=>({}));
    if(!response.ok){const error=Error(Object.values(result.errors||{}).flat().join(' ')||result.message||'The announcement could not be saved.');error.status=response.status;throw error;}
    return result;
  }

  const state={page:1,q:'',status:'all',rows:[],total:0,lastPage:1,request:0,timer:0,busy:false};
  const states=['draft','scheduled','published','unpublished','expired','archived'];
  let imagePreviewUrl='';

  function statusPill(status){const classes={published:'pill-ok',scheduled:'pill-info',draft:'pill-info',unpublished:'pill-warn',expired:'pill-gold',archived:''};return `<span class="pill ${classes[status]||''}">${esc(status.charAt(0).toUpperCase()+status.slice(1))}</span>`;}
  function menuId(id){return 'announcement-'+String(id).replace(/[^A-Za-z0-9_-]/g,'_');}
  function actionMenu(row){
    const id=esc(row.id),key=menuId(row.id),buttons=[`<button type="button" class="kebab-item" onclick="closeKebabs();window.viewAnnouncement('${id}')">${root.icon('eye',14)}<span>View announcement</span></button>`];
    if(row.status!=='archived')buttons.push(`<button type="button" class="kebab-item" onclick="closeKebabs();window.editAnnouncement('${id}')">${root.icon('edit',14)}<span>Edit</span></button>`);
    if(['draft','unpublished'].includes(row.status))buttons.push(`<button type="button" class="kebab-item" onclick="closeKebabs();window.changeAnnouncementStatus('${id}','publish')">${root.icon('upload',14)}<span>Publish</span></button>`);
    if(['published','scheduled'].includes(row.status))buttons.push(`<button type="button" class="kebab-item" onclick="closeKebabs();window.changeAnnouncementStatus('${id}','unpublish')">${root.icon('x',14)}<span>Unpublish</span></button>`);
    if(row.status!=='archived')buttons.push(`<button type="button" class="kebab-item" onclick="closeKebabs();window.changeAnnouncementStatus('${id}','archive')">${root.icon('folder',14)}<span>Archive</span></button>`);
    return `<div class="announcement-actions"><button type="button" class="icon-btn kebab-btn" title="Announcement actions" aria-label="Actions for ${esc(row.title)}" aria-haspopup="true" aria-expanded="false" onclick="toggleKebab(event,'${key}')">${root.icon('dots',16)}</button><div class="kebab-menu" id="kebab_${key}" hidden>${buttons.join('')}</div></div>`;
  }
  function tableRows(){
    if(!state.rows.length)return '<tr><td colspan="6" class="announcement-empty">No announcements match this view.</td></tr>';
    return state.rows.map(row=>`<tr><td><button type="button" class="announcement-title-link" onclick="window.viewAnnouncement('${esc(row.id)}')">${esc(row.title)}</button>${row.isPinned?'<span class="announcement-pin-label">Pinned</span>':''}<div class="announcement-preview">${esc(row.content.slice(0,110))}${row.content.length>110?'…':''}</div></td><td>${statusPill(row.status)}</td><td>${esc(row.publishedBy||'—')}</td><td>${displayDateTime(row.publishAt)}</td><td>${displayDateTime(row.expiresAt)}</td><td class="announcement-action-cell">${actionMenu(row)}</td></tr>`).join('');
  }
  function pageShell(){
    const host=document.getElementById('content');if(!host)return;
    host.innerHTML=`<section class="card announcement-management"><div class="card-head"><div><h3>Announcements</h3></div><button type="button" class="btn btn-primary btn-sm" onclick="window.openAnnouncementForm()">${root.icon('plus',14)} Create Announcement</button></div><div class="filter-bar staff-table-toolbar announcement-toolbar"><div class="search-box">${root.icon('search',15)}<input id="announcementSearch" type="search" placeholder="Search announcements" aria-label="Search announcements" value="${esc(state.q)}" oninput="window.queueAnnouncementSearch(this.value)"></div><label class="announcement-status-filter"><span class="ux-visually-hidden">Status</span><select id="announcementStatus" class="filter-select" aria-label="Filter announcements by status" onchange="window.applyAnnouncementStatus(this.value)"><option value="all">All statuses</option>${states.map(s=>`<option value="${s}" ${state.status===s?'selected':''}>${s[0].toUpperCase()+s.slice(1)}</option>`).join('')}</select></label></div><div class="table-wrap announcement-table-wrap"><table class="announcement-table"><thead><tr><th>Announcement</th><th>Status</th><th>Published by</th><th>Publication date</th><th>Expiration date</th><th class="announcement-actions-heading">Actions</th></tr></thead><tbody id="announcementRows"><tr><td colspan="6">Loading announcements…</td></tr></tbody></table></div><div class="audit-pagination" id="announcementPager"></div></section>`;
  }
  async function loadAnnouncements(){
    const body=document.getElementById('announcementRows');if(!body)return;
    const request=++state.request;body.closest('table')?.setAttribute('aria-busy','true');body.innerHTML=root.UniServeUX.tableSkeleton(6,5);
    const params=new URLSearchParams({page:String(state.page),perPage:'10',status:state.status});if(state.q)params.set('q',state.q);
    try{
      const result=await sessionRequest('/admin/announcements?'+params);
      if(request!==state.request||!body.isConnected)return;
      state.rows=result.data||[];state.total=Number(result.total)||0;state.page=Number(result.currentPage)||1;state.lastPage=Math.max(1,Number(result.lastPage)||1);
      body.closest('table')?.removeAttribute('aria-busy');body.innerHTML=tableRows();
      document.getElementById('announcementPager').innerHTML=`<p class="audit-pagination-info"><span>${state.total} record${state.total===1?'':'s'}</span></p><nav class="audit-pagination-buttons" aria-label="Announcement pages"><button type="button" class="pagination-icon-button" ${state.page<=1?'disabled':''} onclick="window.changeAnnouncementPage(${state.page-1})" aria-label="Previous page" title="Previous page">${root.UniServeUX.paginationIcon('previous')}</button><span class="assignment-page-number">${state.page} / ${state.lastPage}</span><button type="button" class="pagination-icon-button" ${state.page>=state.lastPage?'disabled':''} onclick="window.changeAnnouncementPage(${state.page+1})" aria-label="Next page" title="Next page">${root.UniServeUX.paginationIcon('next')}</button></nav>`;
    }catch(error){if(request===state.request&&body.isConnected){body.innerHTML=`<tr><td colspan="6" role="alert">${esc(error.message||'Could not load announcements.')} <button type="button" class="btn btn-ghost btn-sm" onclick="window.loadAnnouncements()">Retry</button></td></tr>`;}}
  }
  function renderAnnouncementsPage(){state.page=1;pageShell();loadAnnouncements();}
  function queueSearch(value){state.q=value;state.page=1;clearTimeout(state.timer);state.timer=setTimeout(loadAnnouncements,250);}
  function applyStatus(value){state.status=value;state.page=1;loadAnnouncements();}
  function changePage(page){if(page<1||page>state.lastPage)return;state.page=page;loadAnnouncements();}

  function formMarkup(row){
    const item=row||{},isEdit=!!item.id;imagePreviewUrl='';
    const imageLine=item.imageUrl?`<div class="announcement-existing-image"><span>Image attached</span><label><input id="announcementRemoveImage" type="checkbox"> Remove image</label></div>`:'';
    return `<form id="announcementForm" class="announcement-form" onsubmit="return false"><p class="announcement-form-error" id="announcementFormError" role="alert" hidden></p><div class="field"><label for="announcementTitle">Announcement title</label><input id="announcementTitle" type="text" maxlength="180" required value="${esc(item.title||'')}"></div><div class="field"><label for="announcementContent">Announcement content</label><textarea id="announcementContent" maxlength="12000" rows="6" required>${esc(item.content||'')}</textarea></div><div class="field"><label for="announcementImage">Image attachment <span class="field-hint-inline">Optional · JPG, PNG, or WebP up to 5 MB</span></label><input id="announcementImage" type="file" accept="image/jpeg,image/png,image/webp">${imageLine}<div id="announcementImagePreview" class="announcement-image-preview" hidden></div></div><div class="announcement-date-grid"><div class="field"><label for="announcementPublishAt">Publication date and time</label><input id="announcementPublishAt" type="datetime-local" required value="${esc(item.publishAt||nowLocal())}" onchange="window.updateAnnouncementPublishLabel()"></div><div class="field"><label for="announcementExpiresAt">Expiration date and time <span class="field-hint-inline">Optional</span></label><input id="announcementExpiresAt" type="datetime-local" value="${esc(item.expiresAt||'')}"></div></div><label class="announcement-pin-option"><input id="announcementPinned" type="checkbox" ${item.isPinned?'checked':''}><span>Pin announcement</span></label></form>`;
  }
  function openForm(row){
    const isEdit=!!row?.id;
    const save=(intent)=>async()=>{if(state.busy)return;const form=document.getElementById('announcementForm');if(!form?.reportValidity())return;const button=document.getElementById(intent==='publish'?'modalBtn2':'modalBtn1');state.busy=true;if(button){button.disabled=true;button.setAttribute('aria-busy','true');button.dataset.originalText=button.textContent;button.textContent=intent==='draft'?'Saving…':intent==='publish'?'Publishing…':'Saving…';}
      const payload=new FormData();payload.set('title',document.getElementById('announcementTitle').value.trim());payload.set('content',document.getElementById('announcementContent').value);payload.set('publishAt',document.getElementById('announcementPublishAt').value);payload.set('expiresAt',document.getElementById('announcementExpiresAt').value);payload.set('isPinned',document.getElementById('announcementPinned').checked?'1':'0');payload.set('intent',intent);if(isEdit)payload.set('_method','PUT');if(document.getElementById('announcementRemoveImage')?.checked)payload.set('removeImage','1');const file=document.getElementById('announcementImage').files?.[0];if(file)payload.set('image',file);
      try{await formRequest(isEdit?'/admin/announcements/'+encodeURIComponent(row.id):'/admin/announcements','POST',payload);closeModal();toast(intent==='draft'?'Draft saved.':intent==='publish'?'Announcement published or scheduled.':'Announcement updated.','ok');state.page=1;await loadAnnouncements();}
      catch(error){const target=document.getElementById('announcementFormError');if(target){target.textContent=error.message||'The announcement could not be saved.';target.hidden=false;}else toast(esc(error.message),'err');}
      finally{state.busy=false;if(button?.isConnected){button.disabled=false;button.removeAttribute('aria-busy');button.textContent=button.dataset.originalText||'Save';}}
    };
    const actions=[{label:'Cancel',cls:'btn-ghost',action:closeModal},{label:isEdit?'Save changes':'Save Draft',cls:'btn-ghost',action:save(isEdit?'save':'draft')},{label:isEdit&&['published','scheduled'].includes(row.status)?'Publish changes':'Publish or Schedule',cls:'btn-primary',action:save('publish')}];
    openModal(isEdit?'Edit announcement':'Create announcement',formMarkup(row),actions);
    updatePublishLabel();
    document.getElementById('announcementImage')?.addEventListener('change',event=>{const file=event.target.files?.[0],host=document.getElementById('announcementImagePreview');if(imagePreviewUrl)URL.revokeObjectURL(imagePreviewUrl);imagePreviewUrl='';if(!file||!host)return;const allowed=['image/jpeg','image/png','image/webp'];if(!allowed.includes(file.type)||file.size>5*1024*1024){event.target.value='';const error=document.getElementById('announcementFormError');error.textContent='Choose a JPG, PNG, or WebP image up to 5 MB.';error.hidden=false;return;}imagePreviewUrl=URL.createObjectURL(file);host.innerHTML=`<img src="${imagePreviewUrl}" alt="Selected announcement image preview">`;host.hidden=false;});
  }
  function updatePublishLabel(){const button=document.getElementById('modalBtn2'),value=document.getElementById('announcementPublishAt')?.value;if(button&&value)button.textContent=value>nowLocal()?'Schedule publication':'Publish now';}
  function openCreate(){openForm(null);}
  async function edit(id){const row=state.rows.find(item=>item.id===id);if(row)openForm(row);}
  async function view(id){const row=state.rows.find(item=>item.id===id);if(!row)return;let objectUrl='';try{if(row.imageUrl){const response=await fetch(imageUrl(row.imageUrl),{headers:{Accept:'image/*',Authorization:'Bearer '+token()},signal:AbortSignal.timeout(10000)});if(!response.ok)throw Error('The announcement image is unavailable.');objectUrl=URL.createObjectURL(await response.blob());}const image=objectUrl?`<img class="announcement-detail-image" src="${objectUrl}" alt="Announcement image">`:'';const dismiss=()=>{if(objectUrl)URL.revokeObjectURL(objectUrl);closeModal();};openModal('Announcement details',`<div class="announcement-detail"><p class="announcement-detail-date">${displayDateTime(row.publishAt)} · ${statusPill(row.status)}</p><h3>${esc(row.title)}</h3>${image}<div class="announcement-detail-content">${esc(row.content).replace(/\r?\n/g,'<br>')}</div></div>`,[{label:'Close',cls:'btn-ghost',action:dismiss},...(row.status==='archived'?[]:[{label:'Edit',cls:'btn-primary',action:()=>{dismiss();openForm(row);}}])]);}catch(error){toast(esc(error.message||'The announcement image could not be loaded.'),'err');}}
  async function changeStatus(id,action){
    const row=state.rows.find(item=>item.id===id);if(!row)return;
    const labels={publish:'Publish or schedule',unpublish:'Unpublish',archive:'Archive'};
    if(!await root.UniServeUX.confirm(labels[action]+' announcement',`${labels[action]} “${row.title}”?`,'Continue'))return;
    try{await sessionRequest('/admin/announcements/'+encodeURIComponent(id)+'/action','POST',{action});toast(action==='publish'?'Announcement published or scheduled.':action==='unpublish'?'Announcement unpublished.':'Announcement archived.','ok');await loadAnnouncements();}
    catch(error){toast(esc(error.message||'The announcement could not be updated.'),'err');}
  }

  let publicPage=1,publicLastPage=1,publicRows=[],publicRequest=0,publicLoading=false,focusPublicPage=false;
  function bulletinNode(){return document.getElementById('ossAnnouncementsBoard');}
  function hideBulletin(){const node=bulletinNode();if(node){node.hidden=true;document.querySelector('.hero')?.classList.remove('has-announcements');}}
  function bulletinPaint(){
    const node=bulletinNode();if(!node)return;
    const row=publicRows[0];if(!row){hideBulletin();return;}
    const content=String(row.content||'').trim();
    const date=displayDate(row.publishedAt);
    node.hidden=false;document.querySelector('.hero')?.classList.add('has-announcements');
    node.innerHTML=`<div class="announcement-board-hangers" aria-hidden="true"><span></span><span></span></div><div class="announcement-mobile-hangers" aria-hidden="true"><span></span><span></span></div><button type="button" class="announcement-mobile-tab" aria-label="Open office announcements" aria-haspopup="dialog" onclick="window.readPublicAnnouncement()">${root.icon('megaphone',16)}<span>Announcement</span>${root.icon('chevron-right',12)}</button><article class="announcement-board-card"><header class="announcement-board-header"><span aria-hidden="true">${root.icon('megaphone',17)}</span><h2>Office Announcement</h2></header><div class="announcement-board-content"><time datetime="${esc(row.publishedAt)}">${root.icon('calendar',14)}<span>${esc(date)}</span></time><h3>${esc(row.title)}</h3><p>${esc(content)}</p><button type="button" class="announcement-read-more" onclick="window.readPublicAnnouncement()">Read announcement ${root.icon('arrow-right',15)}</button></div>${publicLastPage>1?`<nav class="announcement-board-footer" aria-label="Announcement pages" onkeydown="window.handleAnnouncementDotKeydown(event,${publicPage})">${Array.from({length:publicLastPage},(_,index)=>`<button type="button" class="announcement-page-dot${publicPage===index+1?' is-active':''}" data-announcement-page="${index+1}" aria-label="Show announcement ${index+1} of ${publicLastPage}" ${publicPage===index+1?'aria-current="true"':''} onclick="window.changePublicAnnouncement(${index+1},true)"></button>`).join('')}</nav>`:''}</article>`;
    if(focusPublicPage){node.querySelector(`[data-announcement-page="${publicPage}"]`)?.focus();focusPublicPage=false;}
  }
  async function loadPublicAnnouncements(page=1,restorePageFocus=false){
    const node=bulletinNode();if(!node||publicLoading)return;if(!API()){hideBulletin();return;}const request=++publicRequest;publicLoading=true;node.setAttribute('aria-busy','true');
    try{const response=await fetch(API()+'/announcements?page='+encodeURIComponent(page),{headers:{Accept:'application/json'},cache:'no-store',signal:AbortSignal.timeout(7000)});if(!response.ok)throw Error('Announcements are unavailable.');const result=await response.json();if(request!==publicRequest||!node.isConnected)return;publicLoading=false;publicRows=Array.isArray(result.data)?result.data:[];publicPage=Number(result.currentPage)||1;publicLastPage=Math.max(1,Number(result.lastPage)||1);focusPublicPage=restorePageFocus;bulletinPaint();refreshOpenAnnouncementModal();}
    catch(_){if(request===publicRequest){hideBulletin();const body=document.querySelector('#activeModal .modal-body');if(body?.querySelector('.announcement-public-detail')){let error=body.querySelector('.announcement-modal-error');if(!error){error=document.createElement('p');error.className='announcement-modal-error';error.setAttribute('role','status');body.append(error);}error.textContent='The next announcement could not be loaded. Please try again.';}}}
    finally{if(request===publicRequest)publicLoading=false;if(node.isConnected)node.removeAttribute('aria-busy');}
  }
  function changePublicAnnouncement(page,restorePageFocus=false){const next=Number(page);if(next<1||next>publicLastPage||next===publicPage)return;loadPublicAnnouncements(next,restorePageFocus);}
  function handleAnnouncementDotKeydown(event,page){const target=event.key==='ArrowRight'?Number(page)+1:event.key==='ArrowLeft'?Number(page)-1:event.key==='Home'?1:event.key==='End'?publicLastPage:null;if(target===null)return;event.preventDefault();if(target>=1&&target<=publicLastPage)changePublicAnnouncement(target,true);}
  function publicAnnouncementMarkup(){const row=publicRows[0];if(!row)return '<p class="announcement-modal-empty" tabindex="-1">No current announcements are available.</p>';const image=row.imageUrl?`<img class="announcement-detail-image" src="${esc(imageUrl(row.imageUrl))}" alt="Announcement image">`:'';const paragraphs=String(row.content||'').split(/\r?\n\s*\r?\n/).map(paragraph=>`<p>${esc(paragraph).replace(/\r?\n/g,'<br>')}</p>`).join('');const pager=publicLastPage>1?`<nav class="announcement-modal-pager" aria-label="Announcement navigation"><button type="button" class="announcement-modal-page announcement-modal-page--previous" aria-label="Previous announcement" title="Previous announcement" ${publicPage<=1||publicLoading?'disabled':''} onclick="window.changePublicAnnouncement(${publicPage-1})">${root.icon('chevron-left',15)}</button><span aria-live="polite">${publicPage} of ${publicLastPage}</span><button type="button" class="announcement-modal-page announcement-modal-page--next" aria-label="Next announcement" title="Next announcement" ${publicPage>=publicLastPage||publicLoading?'disabled':''} onclick="window.changePublicAnnouncement(${publicPage+1})">${root.icon('chevron-right',15)}</button></nav>`:'';return `<article tabindex="-1" class="announcement-detail announcement-public-detail"><p class="announcement-detail-date">${root.icon('calendar',15)}<span>${esc(displayDate(row.publishedAt))}</span></p><h3>${esc(row.title)}</h3>${image}<div class="announcement-detail-content">${paragraphs}</div></article>${pager}`;}
  function refreshOpenAnnouncementModal(){const body=document.querySelector('#activeModal .modal-body');if(!body?.querySelector('.announcement-public-detail'))return;const active=body.querySelector('.announcement-modal-page--previous')===document.activeElement?'previous':body.querySelector('.announcement-modal-page--next')===document.activeElement?'next':null;body.innerHTML=publicAnnouncementMarkup();if(active){const target=body.querySelector(`.announcement-modal-page--${active}`);(target&&!target.disabled?target:body.querySelector('.announcement-modal-page:not(:disabled)')||body.querySelector('.announcement-public-detail, .announcement-modal-empty'))?.focus();}}
  function readPublicAnnouncement(){if(!publicRows[0])return;const title=`<span class="announcement-modal-title">${root.icon('megaphone',20)}<span>Office Announcement</span></span>`;openModal(title,publicAnnouncementMarkup());}
  function initializeBulletin(){if(bulletinNode())loadPublicAnnouncements();}

  Object.assign(root,{renderAnnouncementsPage,loadAnnouncements,queueAnnouncementSearch:queueSearch,applyAnnouncementStatus:applyStatus,changeAnnouncementPage:changePage,openAnnouncementForm:openCreate,editAnnouncement:edit,viewAnnouncement:view,changeAnnouncementStatus:changeStatus,changePublicAnnouncement,handleAnnouncementDotKeydown,readPublicAnnouncement,updateAnnouncementPublishLabel:updatePublishLabel});
  root.addEventListener('DOMContentLoaded',initializeBulletin,{once:true});
})(window);
