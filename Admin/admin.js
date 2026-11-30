let reportOutputActive = false;
let reportOutputBusy = false;
async function authorizedReportOutput(options, render) {
  if (reportOutputBusy) { toast('A report is already being prepared.', 'info'); return; }
  reportOutputBusy = true;
  try {
    const snapshot = await SharedAppointments.request('/report-data', 'POST', options);
    const originalLoad = loadDB, originalSave = saveDB;
    reviveDates(snapshot);
    const base = originalLoad();
    const data = {...base};
    for (const key of ['transactions','appointments','queues','visitorLog']) if (Array.isArray(snapshot[key])) data[key] = snapshot[key];
    loadDB = () => data; saveDB = () => {}; reportOutputActive = true;
    try { render(); } finally { loadDB = originalLoad; saveDB = originalSave; reportOutputActive = false; if(document.getElementById('reportSheet')) buildReport(); }
  } catch(error) { toast(error.message || 'Could not authorize report output. Please try again.', 'err'); } finally { reportOutputBusy = false; }
}
function averageReportMetric(rows, key) {
  const values = rows.map(row => row[key]).filter(value => typeof value === 'number' && Number.isFinite(value) && value >= 0);
  return values.length ? values.reduce((sum,value) => sum + value, 0) / values.length : null;
}
const DB_KEY = 'ossuniserve_db_v1';
// Use shared controls before page initialization.
UniServeUX.install();
const ROLES = { SUPER_ADMIN: { label: 'Super Admin' }, ADMIN: { label: 'Admin' }, SYSTEM: { label: 'System' }, VISITOR: { label: 'Visitor' } };
const SYSTEM_ACTOR = { fullName: 'System', role: 'SYSTEM' };
const DEFAULT_SERVICES = [
  { key: 'good_moral', label: 'Good Moral Character', icon: 'cap', desc: 'Certification of good standing for scholarships, transfers or employment.', requirements: ['Valid School ID', 'Duly accomplished request form'] },
  { key: 'student_id', label: 'Student ID-Related Requests', icon: 'idcard', desc: 'Replacement or first-time issuance of a student identification card.', requirements: ['Affidavit of Loss (if lost)', '1x1 recent ID picture'] },
  { key: 'incident_report', label: 'Incident Reports', icon: 'alert', desc: 'Report and document an incident for OSS review and action.', requirements: ['Written incident statement', 'Valid ID'] },
  { key: 'excuse_letter', label: 'Excuse Letters', icon: 'checkin', desc: 'Official excuse documentation for class or activity absences.', requirements: ['Medical certificate or proof of absence'] },
  { key: 'scholarship_txn', label: 'Scholarship Transactions', icon: 'cap', desc: 'Scholarship application, renewal or documentation requests.', requirements: ['Certificate of Grades', 'Financial assistance application form'] },
  { key: 'concern', label: 'Student Concerns/Complaints', icon: 'alert', desc: 'Raise a concern or complaint for OSS review and action.', requirements: ['Written statement of the concern'] },
  { key: 'offcampus', label: 'Off-Campus Activity Requests', icon: 'calendar', desc: 'Permission and documentation for off-campus student activities.', requirements: ['Parent/Guardian consent form', 'Activity proposal'] },
  { key: 'activity_approval', label: 'Activity Approval', icon: 'checkin', desc: 'Approval request for a planned school or student activity.', requirements: ['Activity proposal', 'Adviser/Head endorsement'] },
  { key: 'orgevent', label: 'Organization Activities/Events', icon: 'users', desc: 'Approval workflow for student organization events on or off campus.', requirements: ['Activity proposal', 'Adviser endorsement letter'] },
  { key: 'sportsevent', label: 'Sports Events', icon: 'chart', desc: 'Coordination and approval for sports competitions and away games.', requirements: ['Coach endorsement', 'Player/participant list'] },
  { key: 'lost_document', label: 'Lost Certificate/Document Requests', icon: 'folder', desc: 'Re-issuance or certification for lost school records.', requirements: ['Affidavit of Loss', 'Valid ID'] },
  { key: 'other', label: 'Other Student Services Documentation', icon: 'home', desc: 'Any other OSS request not covered by the categories above.', requirements: ['Supporting document, if applicable'] },
];
const ICON_CHOICES = ['cap', 'idcard', 'checkin', 'folder', 'alert', 'calendar', 'users', 'chart', 'home', 'chat', 'lock', 'log'];
const QUEUE_STATUS_LABEL = { Waiting: 'Waiting', Called: 'Called', Serving: 'Serving', Completed: 'Completed', Unfinished: 'Unfinished', Skipped: 'Skipped', Cancelled: 'Cancelled' };

const QUEUE_AVG_MINUTES = 4;
const DEFAULT_GRACE_MINUTES = 15;
const DEFAULT_NOSHOW_MINUTES = 60;
const AUDIT_MAX_ENTRIES = 2000;
function graceMinutes(db) { return Number(db.systemSettings.gracePeriodMinutes) || DEFAULT_GRACE_MINUTES; }
function noShowMinutes(db) { return Number(db.systemSettings.noShowThresholdMinutes) || DEFAULT_NOSHOW_MINUTES; }
function apptScheduledDate(appt) {
  if (!appt.date || !appt.time) return null;
  const m = /(\d+):(\d+)\s*(AM|PM)/i.exec(appt.time);
  if (!m) return null;
  let h = Number(m[1]) % 12;
  if (/PM/i.test(m[3])) h += 12;
  const [y, mo, da] = appt.date.split('-').map(Number);
  return new Date(y, mo - 1, da, h, Number(m[2]));
}
function evaluateArrival(db, appt) {
  const sched = apptScheduledDate(appt);
  if (!sched) return { status: 'OnTime', lateMinutes: 0 };
  const lateMinutes = Math.round((new Date() - sched) / 60000);
  if (lateMinutes <= graceMinutes(db)) return { status: 'OnTime', lateMinutes: Math.max(0, lateMinutes) };
  if (lateMinutes <= noShowMinutes(db)) return { status: 'Late', lateMinutes };
  return { status: 'PastWindow', lateMinutes };
}
function sweepNoShows(db) {
  let changed = false;
  (db.appointments || []).forEach(a => {
    if (a.shared || a.queueId || a.status !== 'Booked') return;
    if (typeof UniServeUX !== 'undefined' && UniServeUX.conflict(a)) return;
    const arr = evaluateArrival(db, a);
    if (arr.status !== 'PastWindow') return;
    Object.assign(a, { status: 'No-show', arrivalStatus: 'NoShow', lateMinutes: arr.lateMinutes, autoNoShow: true });
    logActivity(db, SYSTEM_ACTOR, `Auto-marked ${a.visitId} (${a.code}) as No-show &mdash; ${fmtMinutes(arr.lateMinutes)} past the scheduled time`, { category: 'Appointments', target: a.visitId });
    changed = true;
  });
  return changed;
}
function arrivalStatusPill(appt, compact = false) {
  if (!appt.arrivalStatus || appt.status === 'No-show') return '';
  const map = { OnTime: 'pill-ok', Late: 'pill-warn', NoShow: 'pill-danger' };
  const label = appt.arrivalStatus === 'NoShow' ? 'No-Show' : appt.arrivalStatus;
  return `<span class="pill ${map[appt.arrivalStatus] || 'pill-info'}">${label}${!compact&&appt.lateMinutes ? ` &middot; ${fmtMinutes(appt.lateMinutes)}` : ''}${!compact&&appt.status==='Booked'&&appt.arrivalStatus==='Late'?' &middot; awaiting check-in':''}</span>`;
}

function uid(p) {
  const c = (Number(localStorage.getItem(DB_KEY + '_uidc')) || 1000) + 1;
  localStorage.setItem(DB_KEY + '_uidc', c);
  return p + c;
}
const pad2 = n => String(n).padStart(2, '0');
const officeTimeParts = d => { if(d==null||d==='')return null;const date=new Date(d);if(!Number.isFinite(date.getTime()))return null;return Object.fromEntries(new Intl.DateTimeFormat('en-US',{timeZone:'Asia/Manila',year:'numeric',month:'2-digit',day:'2-digit',hour:'2-digit',minute:'2-digit',hourCycle:'h23'}).formatToParts(date).map(part=>[part.type,part.value])); };
const fmtDate = d => { const p=officeTimeParts(d);return p?`${p.year}-${p.month}-${p.day}`:'—'; };
const fmtTime = d => { const p=officeTimeParts(d);if(!p)return '—';const h=Number(p.hour);return `${h%12||12}:${p.minute} ${h>=12?'PM':'AM'}`; };
const fmtDateTime = d => `${fmtDate(d)} &middot; ${fmtTime(d)}`;
const today = () => fmtDate(new Date());
const daysAgo = n => { const d = new Date(); d.setDate(d.getDate() - n); d.setHours(0, 0, 0, 0); return d; };
const randCode = prefix => { const c = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789'; let s = ''; for (let i = 0; i < 6; i++) s += c[Math.floor(Math.random() * c.length)]; return `${prefix}-${s}`; };
const slugify = s => String(s).toLowerCase().trim().replace(/[^a-z0-9]+/g, '_').replace(/^_+|_+$/g, '') || uid('svc');
function escapeHtml(s) { if (s == null) return ''; return String(s).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c])); }
function fmtFileSize(b) { if (typeof b !== 'number' || !Number.isFinite(b) || b < 0) return ''; if (b < 1024) return b + ' B'; if (b < 1048576) return (b / 1024).toFixed(1) + ' KB'; return (b / 1048576).toFixed(1) + ' MB'; }
function fmtMinutes(m) {
 if(m==null||!Number.isFinite(Number(m))||Number(m)<0)return '&mdash;';
 const seconds=Math.round(Number(m)*60);
 const h=Math.floor(seconds/3600),n=Math.floor(seconds%3600/60),sec=seconds%60;
 return [h?h+' '+'hrs':'',n?n+' '+'mins':'',sec?sec+' '+'secs':''].filter(Boolean).join(' ')||'0 secs';
}
function fmtCompactMinutes(m) {
  if(m==null||!Number.isFinite(Number(m)))return '&mdash;';
  const total=Math.max(0,Math.round(Number(m))),h=Math.floor(total/60),mins=total%60;
  return h?`${h}h${mins?` ${mins}m`:''}`:`${total}m`;
}
function requestorLabel(name, type) {
  if (!type || String(name || '').toLowerCase().includes(String(type).toLowerCase())) return name || '';
  return `${name} (${type})`;
}

const VISIT_ID_CHARS = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
function randomVisitSuffix(len) {
  const buf = new Uint8Array(len);
  crypto.getRandomValues(buf);
  return Array.from(buf, b => VISIT_ID_CHARS[b % VISIT_ID_CHARS.length]).join('');
}
function visitIdExists(db, id) {
  return ['appointments', 'queues', 'transactions', 'visitorLog', 'chats'].some(k => (db[k] || []).some(x => String(x.visitId || '').replace(/-/g, '') === String(id).replace(/-/g, '')));
}
function nextVisitId(db) {
  let id;
  do { const s = String(crypto.getRandomValues(new Uint32Array(1))[0] % 1000000).padStart(6, '0'); id = `VIS-${s}`; } while (visitIdExists(db, id));
  return id;
}
function normVisitRef(s) {
  const raw = String(s || '').trim().toUpperCase(), c = raw.replace(/[^A-Z0-9]/g, '');
  return /^VIS[A-Z0-9]{8}$/.test(c) ? `VIS-${c.slice(3, 7)}-${c.slice(7)}` : raw;
}
const LEGACY_VISIT_ID = /^VIS-(?!\d{6}$)\d+$/;
function migrateLegacyVisitIds(db) {
  const map = {};
  let changed = false;
  ['appointments', 'queues', 'transactions', 'visitorLog', 'chats'].forEach(k => (db[k] || []).forEach(x => {
    if (x.visitId && LEGACY_VISIT_ID.test(x.visitId)) { x.visitId = map[x.visitId] || (map[x.visitId] = nextVisitId(db)); changed = true; }
  }));
  return changed;
}
function migrateVisitIds(db) {
  let changed = false;
  (db.appointments || []).forEach(a => { if (!a.visitId && !a.shared) { a.visitId = nextVisitId(db); changed = true; } });
  (db.queues || []).forEach(q => {
    if (!q.visitId) {
      const a = q.appointmentId ? (db.appointments || []).find(x => x.id === q.appointmentId) : null;
      q.visitId = a ? a.visitId : nextVisitId(db);
      changed = true;
    }
    if (q.checkedInAt == null) { q.checkedInAt = q.createdAt; changed = true; }
  });
  return changed;
}
function migrateDashEntities(db) {
  let changed = false;
  (db.transactions || []).forEach(t => { if (t.details && t.details.includes('&mdash;')) { t.details = t.details.split('&mdash;').join('—'); changed = true; } });
  return changed;
}
function migrateConfidentialAccess(db) {
  let changed = false;
  (db.users || []).forEach(u => { if (u.confidentialAccess == null) { u.confidentialAccess = (u.id === 'u2'); changed = true; } });
  return changed;
}

function freshState() {
  return {
    users: [],
    services: DEFAULT_SERVICES.map(s => ({ ...s, requirements: [...s.requirements] })),
    transactions: [], appointments: [], chats: [],
    activityLog: [], queues: [], queueCounters: {}, visitorLog: [], visitCounter: 0,
    systemSettings: { orgName: 'Office of Student Services', supportEmail: 'oss@university.edu.ph', supportPhone: '0917-000-0000', timezone: 'Asia/Manila', maintenanceMode: false, autoCloseChats: false, sessionTimeout: 30, queuePrefixStudent: 'A', queuePrefixGuest: 'G', gracePeriodMinutes: DEFAULT_GRACE_MINUTES, noShowThresholdMinutes: DEFAULT_NOSHOW_MINUTES },
  };
}
function mkLog(user, role, action, ts) { return { id: uid('L'), user, role, action, ts: ts || new Date() }; }
function mkChat(o) { return { id: uid('C'), status: 'Open', messages: [], staffUnread: 0, visitorUnread: 0, createdAt: new Date(), updatedAt: new Date(), ...o }; }
const DATE_FIELDS = ['createdAt', 'updatedAt', 'calledAt', 'servingAt', 'completedAt', 'recalledAt', 'transferredAt', 'checkedInAt', 'scheduledAt', 'skippedAt', 'cancelledAt', 'startedAt', 'escalatedAt', 'submittedAt', 'ts', 'timeIn', 'timeOut'];
function reviveDates(obj) {
  if (Array.isArray(obj)) { obj.forEach(reviveDates); return obj; }
  if (obj && typeof obj === 'object') Object.keys(obj).forEach(k => { if (DATE_FIELDS.includes(k) && obj[k]) obj[k] = new Date(obj[k]); else reviveDates(obj[k]); });
  return obj;
}
function loadDB() {
  const raw = localStorage.getItem(DB_KEY);
  if (!raw) { const s = freshState(); localStorage.setItem(DB_KEY, JSON.stringify(s)); return s; }
  try {
    const p = reviveDates(JSON.parse(raw));
    p.visitorLog = p.visitorLog || []; p.appointments = p.appointments || [];
    if (p.visitCounter == null) p.visitCounter = 0;
    if (p.systemSettings.gracePeriodMinutes == null) p.systemSettings.gracePeriodMinutes = DEFAULT_GRACE_MINUTES;
    if (p.systemSettings.noShowThresholdMinutes == null) p.systemSettings.noShowThresholdMinutes = DEFAULT_NOSHOW_MINUTES;
    const changed = [migrateVisitIds(p), migrateLegacyVisitIds(p), migrateDashEntities(p), migrateConfidentialAccess(p)].some(Boolean);
    if (changed) localStorage.setItem(DB_KEY, JSON.stringify(p));
    return p;
  } catch (e) {
    try { localStorage.setItem(DB_KEY + '_backup_' + Date.now(), raw); } catch (_) { }
    const s = freshState(); localStorage.setItem(DB_KEY, JSON.stringify(s)); return s;
  }
}
const sharedQueueSnapshot = new Map();
let arrivalNoticeInitialized=false;
const knownArrivalIds=new Set();
function notifyIncomingVisitors(queues){
  const incoming=(queues||[]).filter(q=>q.status==='Waiting'&&!knownArrivalIds.has(q.id));
  for(const q of queues||[])knownArrivalIds.add(q.id);
  if(!arrivalNoticeInitialized){arrivalNoticeInitialized=true;return;}
  if(!incoming.length)return;
  let notice=document.getElementById('incomingVisitorNotice');
  if(!notice){
    notice=document.createElement('div');notice.id='incomingVisitorNotice';notice.className='incoming-visitor-notice';notice.setAttribute('role','status');notice.setAttribute('aria-live','polite');notice.setAttribute('aria-atomic','true');
    notice.innerHTML='<span class="incoming-visitor-notice-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2M16 3a4 4 0 0 1 0 8M22 21v-2a4 4 0 0 0-3-3.87M13 7a4 4 0 1 1-8 0 4 4 0 0 1 8 0z"/></svg></span><span class="incoming-visitor-notice-copy"><strong>Queue update</strong><span class="incoming-visitor-notice-message"></span></span><button type="button" class="incoming-visitor-notice-close" aria-label="Dismiss queue update">&times;</button><span class="incoming-visitor-notice-progress" aria-hidden="true"></span>';
    notice.querySelector?.('.incoming-visitor-notice-close')?.addEventListener?.('click',()=>{clearTimeout(notice.hideTimer);notice.hidden=true;});document.body.appendChild(notice);
  }
  const message=incoming.length===1?'A student or guest has joined the queue.':`${incoming.length} students or guests have joined the queue.`;
  const messageNode=notice.querySelector?.('.incoming-visitor-notice-message');if(messageNode)messageNode.textContent=message;else notice.textContent=message;
  clearTimeout(notice.hideTimer);notice.hidden=false;notice.classList?.remove('is-visible');void notice.offsetWidth;notice.classList?.add('is-visible');
  notice.hideTimer=setTimeout(()=>{notice.hidden=true;notice.classList.remove('is-visible');},8000);
}
let sharedQueueWrites = Promise.resolve();
function saveDB(s) {
  localStorage.setItem(DB_KEY, JSON.stringify(s));
  for (const q of s.queues || []) {
    // Previous-day closure is server-owned; cached unfinished records are read-only here.
    if (!q.shared || q.status === 'Unfinished') continue;
    const snapshot = JSON.stringify(q);
    if (!sharedQueueSnapshot.has(q.id) || sharedQueueSnapshot.get(q.id) === snapshot) continue;
    const previous=JSON.parse(sharedQueueSnapshot.get(q.id));
    const writable=['status','serviceKey','serviceLabel','calledAt','servingAt','completedAt','recalledAt','transferredAt','recallCount','closureReason'];
    // Redaction, permission flags and cache metadata are not queue mutations.
    if(!writable.some(key=>Object.prototype.hasOwnProperty.call(q,key)&&JSON.stringify(q[key])!==JSON.stringify(previous[key])))continue;
    sharedQueueSnapshot.set(q.id, snapshot);
    const changes=Object.fromEntries(writable.filter(key=>Object.prototype.hasOwnProperty.call(q,key)).map(key=>[key,q[key]]));
    sharedQueueWrites = sharedQueueWrites.then(async () => {
      const response = await fetch((globalThis.UniServeConfig?.apiBase||'http://127.0.0.1:8000/api')+'/queue/' + encodeURIComponent(q.id), {
        method: 'PATCH', headers: { Accept: 'application/json', 'Content-Type': 'application/json', Authorization: 'Bearer ' + (loadSession().token || '') },
        body: JSON.stringify(changes)
      });
      const result = await response.json();
      if (!response.ok) throw new Error(result.message || 'Could not update the shared queue.');
    }).catch(error => { toast(escapeHtml(error.message || 'Cannot reach the queue service.'), 'err'); });
  }
}
let sharedQueueLoading = false;
let sharedQueueFetch = null;
function fetchSharedQueue(reuse = false) {
  const token = loadSession().token || '';
  if (reuse && sharedQueueFetch && sharedQueueFetch.token === token) return sharedQueueFetch.promise;
  const entry = { token };
  entry.promise = (async () => {
    const response = await fetch((globalThis.UniServeConfig?.apiBase||'http://127.0.0.1:8000/api')+'/queue', { signal: AbortSignal.timeout(30000), headers: { Accept: 'application/json', Authorization: 'Bearer ' + token } });
    const result = await response.json();
    if (!response.ok) { const error = new Error(result.message || 'Could not load the queue.'); error.status = response.status; throw error; }
    return result;
  })().finally(() => { if (sharedQueueFetch === entry) sharedQueueFetch = null; });
  sharedQueueFetch = entry;
  return entry.promise;
}
async function loadSharedQueue() {
  const snapshotsAtStart = new Map(sharedQueueSnapshot);
  const response = await fetchSharedQueue();
  const result = { ...response, queues: [...response.queues] };
  const db = loadDB();
  // A read started before a confirmed action must not restore its older status.
  result.queues = result.queues.map(q => {
    if (sharedQueueSnapshot.get(q.id) !== snapshotsAtStart.get(q.id)) {
      return db.queues.find(cached => cached.id === q.id) || q;
    }
    return q;
  });
  notifyIncomingVisitors(result.queues);
  db.queues = db.queues.filter(q => !q.shared && !result.queues.some(server => server.id === q.id || (server.visitId && server.visitId === q.visitId))).concat(result.queues);
  for (const q of result.queues) sharedQueueSnapshot.set(q.id, JSON.stringify(q));
  if(window.SecureState)SecureState.persist(db);else localStorage.setItem(DB_KEY,JSON.stringify(db));
}
let backgroundQueueRefresh=false;
setInterval(()=>{if(document.visibilityState!=='visible'||currentUser?.role!=='ADMIN'||state_view==='queue'||window.adminDashboardLoading||backgroundQueueRefresh||sharedQueueLoading)return;backgroundQueueRefresh=true;loadSharedQueue().catch(()=>{}).finally(()=>{backgroundQueueRefresh=false;});},15000);
function loadSession() { try { return JSON.parse(sessionStorage.getItem('ossuniserve_session') || '{}'); } catch (e) { return {}; } }
function saveSession(o) { sessionStorage.setItem('ossuniserve_session', JSON.stringify(o)); }

function queueRef(q) { return q.number || q.visitId; }
function isDue(q, now = new Date()) { return q.source !== 'Appointment' || !q.scheduledAt || new Date(q.scheduledAt) <= now; }
function queueRank(q, now) {
  if (q.source === 'Appointment') return isDue(q, now) ? ((q.isSenior || q.isPWD) ? -1 : 1) : 3;
  return (q.isSenior || q.isPWD) ? -1 : 2;
}
function queueSortKey(q) { return new Date(q.queueEnteredAt || (q.source === 'Appointment' && q.scheduledAt ? q.scheduledAt : (q.checkedInAt || q.createdAt))); }
function waitingQueueSorted(db) {
  const now = new Date();
  return db.queues.filter(q => q.status === 'Waiting').sort((a, b) => queueRank(a, now) - queueRank(b, now) || queueSortKey(a) - queueSortKey(b));
}
function callableQueue(db) { const now = new Date(); return waitingQueueSorted(db).filter(q => isDue(q, now)); }
function findService(db, key) { return db.services.find(x => x.key === key) || db.services.find(x => x.label === key); }
function serviceLabel(db, key) { const s = db.services.find(x => x.key === key); return s ? s.label : key; }
function serviceQueueLabel(db, e) { return e.serviceLabel || (e.serviceKey ? serviceLabel(db, e.serviceKey) : 'General Concern'); }
function entryMethodLabel(q) { return q.source === 'Appointment' ? 'Scheduled' : (q.source || 'Walk-in'); }
function myQueueEntries(db, adminId) { return db.queues.filter(q => q.assignedAdminId === adminId && (q.status === 'Called' || q.status === 'Serving')); }
function todaysQueue(db) { const t = today(); return db.queues.filter(q => fmtDate(q.createdAt) === t); }
function visitRequirements(db, q) {
  if (q.attachments && q.attachments.length) return q.attachments;
  const a = q.appointmentId ? db.appointments.find(x => x.id === q.appointmentId) : null;
  return (a && a.attachments) || [];
}

function visitStart(q) {
  const arrived = new Date(q.checkedInAt || q.createdAt);
  return q.source === 'Appointment' && q.scheduledAt && new Date(q.scheduledAt) > arrived ? new Date(q.scheduledAt) : arrived;
}
function timeMetricsGrid(w, s, t) {
  return `<div class="kv"><span>Waiting Time</span><span>${fmtMinutes(w)}</span></div><div class="kv"><span>Service Time</span><span>${fmtMinutes(s)}</span></div><div class="kv"><span>Total Visit Time</span><span>${fmtMinutes(t)}</span></div>`;
}
function historicalAvgMinutes(db, svcKeyOrLabel) {
  const m = db.queues.filter(q => q.status === 'Completed' && q.checkedInAt && q.servingAt && (q.serviceKey === svcKeyOrLabel || q.serviceLabel === svcKeyOrLabel));
  if (!m.length) return QUEUE_AVG_MINUTES;
  return Math.max(1, Math.round(m.reduce((s, q) => s + Math.max(1, (new Date(q.servingAt) - visitStart(q)) / 60000), 0) / m.length));
}
function queueStats(db) {
  const list = todaysQueue(db);
  const done = list.filter(q => q.status === 'Completed');
  const withWait = done.filter(q => q.calledAt);
  const avgWaitMin = withWait.length ? Math.round(withWait.reduce((s, q) => s + (new Date(q.calledAt) - visitStart(q)), 0) / withWait.length / 60000) : null;
  return {
    waiting: list.filter(q => q.status === 'Waiting').length,
    serving: list.filter(q => q.status === 'Serving').length,
    called: list.filter(q => q.status === 'Called').length,
    completedToday: done.length, avgWaitMin, next: callableQueue(db)[0] || null,
  };
}
function isServiceDelayed(db, q) {
  if (q.status !== 'Serving' || !q.servingAt) return false;
  const expected = historicalAvgMinutes(db, q.serviceKey || q.serviceLabel);
  const elapsed = (new Date() - new Date(q.servingAt)) / 60000;
  return elapsed > expected * 1.6 && elapsed > 8;
}
function peakHourWindows(db) {
  const since = daysAgo(30), counts = new Array(24).fill(0);
  db.queues.forEach(q => { const t = q.checkedInAt || q.createdAt; if (t && new Date(t) >= since) counts[new Date(t).getHours()]++; });
  const max = Math.max(...counts);
  return max === 0 ? [] : [fmtHourRange(counts.indexOf(max))];
}
function fmtHourRange(h) {
  const f = hh => `${hh % 12 || 12}:00 ${hh >= 12 ? 'PM' : 'AM'}`;
  return `${f(h)} &ndash; ${f((h + 1) % 24)}`;
}
function computeReadiness(svc, attachments) {
  const requirements=[...new Set((svc?.requirements||[]).map(label=>String(label).trim()).filter(Boolean))], required=requirements.length, files=attachments||[];
  const accepted=files.filter(file=>file.review?.status==='Accepted');
  const covered=new Set(accepted.filter(file=>!svc?.key||file.review?.serviceKey===svc.key).map(file=>file.review?.requirement).filter(label=>requirements.includes(label)));
  const mapped=files.map(file=>file.requirement||file.review?.requirement).filter(label=>requirements.includes(label));
  const uploaded=files.length&&mapped.length===files.length?new Set(mapped).size:Math.min(files.length,required);
  if(files.some(file=>file.review?.status==='Needs correction'))return {status:'INCOMPLETE',label:'Needs correction'};
  if(!required&&!files.length)return {status:'READY',label:'No uploads required'};
  if(uploaded<required)return {status:'INCOMPLETE',label:`Incomplete — ${uploaded} of ${required} requirements uploaded`};
  if(files.some(file=>file.review?.status!=='Accepted'))return {status:'FOR_REVIEW',label:'Pending review'};
  if(covered.size<required)return {status:'INCOMPLETE',label:`Incomplete — ${covered.size} of ${required} requirements covered`};
  return {status:'READY',label:`Accepted — ${accepted.length} ${accepted.length===1?'file':'files'}`};
}
function appointmentReadiness(db,appointment) {
  const queue=(db.queues||[]).find(q=>!q.restricted&&(q.id===appointment.queueId||q.appointmentId===appointment.id));
  if(queue){
    const readiness=queueRequirementState(db,queue);
    return {status:readiness.ready?'READY':'INCOMPLETE',label:readiness.ready?'Requirements complete':readiness.checked+' of '+readiness.required+' requirements checked'};
  }
  return computeReadiness(findService(db,appointment.serviceKey||appointment.service),appointment.attachments);
}
function readinessPillHtml(r, short) {
  if (!r) return '';
  const status = r.status || r;
  const label = short ? (status === 'READY' ? 'Ready' : status === 'FOR_REVIEW' ? 'For review' : 'Incomplete') : (r.label || r);
  const cls = status === 'READY' ? 'ready' : (status === 'FOR_REVIEW' ? 'review' : 'incomplete');
  return `<span class="readiness-pill ${cls}">${escapeHtml(label)}</span>`;
}
const STARS = n => '&#9733;'.repeat(n) + '&#9734;'.repeat(5 - n);
function feedbackReadoutHtml(q) {
  if (!q || !q.feedback) return '';
  return `<div class="kv"><span>Visitor Feedback</span><span class="fb-readout"><span class="stars">${STARS(q.feedback.rating)}</span>${q.feedback.comment ? ` &mdash; "${escapeHtml(q.feedback.comment)}"` : ''}</span></div>`;
}

function timelineBlockHtml(q, appt, showHeading = true) {
  const rows = [];
  if (appt && appt.date) rows.push(['Scheduled for', apptScheduledDate(appt)]);
  rows.push(['Checked in', q.checkedInAt], ['Called', q.calledAt], ['Service started', q.servingAt], ['Completed', q.completedAt]);
  if (q.skippedAt) rows.push(['Skipped', q.skippedAt]);
  if (q.cancelledAt) rows.push(['Cancelled', q.cancelledAt]);
  return (showHeading ? `<div class="divider"></div><h5 class="record-subheading">Visit timeline</h5>` : '') +
    rows.map(([l, t]) => `<div class="kv"><span>${l}</span><span class="mono">${t ? fmtDateTime(t) : '&mdash;'}</span></div>`).join('');
}
function timelinePrintRows(q, appt) {
  const rows = [];
  if (appt && appt.date) rows.push(['Scheduled For', apptScheduledDate(appt)]);
  rows.push(['Checked In', q.checkedInAt], ['Called', q.calledAt], ['Service Started', q.servingAt]);
  return rows.filter(r => r[1]).map(([l, t]) => `<tr><th>${l}</th><td>${fmtDateTime(t)}</td></tr>`).join('');
}
function feedbackStats(db) {
  const rows = db.queues.filter(q => q.feedback), n = rows.length, completed = db.queues.filter(q => q.status === 'Completed').length;
  const satisfied = rows.filter(q => q.feedback.rating >= 4).length;
  return {
    rows, n, completed, satisfied,
    avg: n ? rows.reduce((s, q) => s + q.feedback.rating, 0) / n : null,
    satPct: n ? Math.round(satisfied / n * 100) : null,
    rate: completed ? Math.round(n / completed * 100) : null,
    dist: [5, 4, 3, 2, 1].map(s => ({ label: `${s} star${s === 1 ? '' : 's'}`, count: rows.filter(q => q.feedback.rating === s).length })),
  };
}
function feedbackCommentHtml(id, text) {
  const t = escapeHtml(text);
  return `<div class="fb-comment" title="Click to read the full comment" onclick="openFeedbackComment('${id}')">${t}</div>`;
}
function openFeedbackComment(id) {
  const db = loadDB(), q = db.queues.find(x => x.id === id);
  if (!q || !q.feedback) { toast('Feedback not found.', 'err'); return; }
  const t = q.transactionId ? db.transactions.find(x => x.id === q.transactionId) : null;
  if (t && isTxnLocked(t)) { toast('This feedback belongs to a confidential record.', 'err'); return; }
  const when = q.feedback.submittedAt || q.completedAt || q.createdAt;
  openModal('Visitor Feedback', `
    <div class="kv"><span>Visit</span><span class="mono">${escapeHtml(q.visitId || q.number || '—')}</span></div>
    <div class="kv"><span>Visitor</span><span>${escapeHtml(q.name || '—')}</span></div>
    <div class="kv"><span>Service</span><span>${escapeHtml(serviceQueueLabel(db, q))}</span></div>
    <div class="kv"><span>Rating</span><span class="fb-readout"><span class="stars">${STARS(q.feedback.rating)}</span></span></div>
    <div class="kv"><span>Date</span><span class="mono">${fmtDateTime(when)}</span></div>
    <div class="divider"></div>
    <div class="fb-full">${escapeHtml(q.feedback.comment || '')}</div>`, []);
}
function feedbackDashboardHtml(db, canOpen) {
  const fs = feedbackStats(db);
  const when = q => new Date((q.feedback && q.feedback.submittedAt) || q.completedAt || 0);
  const recent = fs.rows.filter(q => q.feedback.comment).sort((a, b) => when(b) - when(a)).slice(0, 5);
  const cell = q => { const t = q.transactionId ? db.transactions.find(x => x.id === q.transactionId) : null; return t && isTxnLocked(t) ? { name: maskName(q.name), text: null } : { name: q.name || '—', text: q.feedback.comment }; };
  return `<div class="stat-grid">
        <div class="stat-card"><div class="lbl">Responses</div><div class="val">${fs.n}</div></div>
        <div class="stat-card"><div class="lbl">Average Rating</div><div class="val">${fs.avg == null ? '&mdash;' : fs.avg.toFixed(1)}</div></div>
        <div class="stat-card"><div class="lbl">Satisfied (4&ndash;5 stars)</div><div class="val">${fs.satPct == null ? '&mdash;' : fs.satPct + '%'}</div></div>
        <div class="stat-card"><div class="lbl">Response Rate</div><div class="val">${fs.rate == null ? '&mdash;' : fs.rate + '%'}</div></div></div>
    <div class="grid-2 grid-even">
    <div class="card"><div class="card-head"><div><h3>Ratings</h3><div class="desc">Stars given after completed visits</div></div>${canOpen ? `<button class="btn btn-ghost btn-sm" onclick="navigate('feedback')">View all</button>` : ''}</div>
      <div class="card-pad">${fs.n ? svgBarChart(fs.dist) : emptyChart('No feedback received yet.')}</div></div>
    <div class="card"><div class="card-head"><div><h3>Recent Comments</h3><div class="desc">Latest written feedback</div></div></div>
      <div class="table-wrap"><table><thead><tr><th>Visitor</th><th>Rating</th><th>Comment</th></tr></thead><tbody>${recent.length ? recent.map(q => { const c = cell(q); return `<tr><td>${escapeHtml(c.name)}</td><td><span class="fb-readout"><span class="stars">${STARS(q.feedback.rating)}</span></span></td><td class="fb-comment-cell">${c.text ? feedbackCommentHtml(q.id, c.text) : '<span class="muted">Hidden</span>'}</td></tr>`; }).join('') : `<tr class="empty-row"><td colspan="3">No comments yet.</td></tr>`}</tbody></table></div></div></div>`;
}

function inferCategory(action) {
  const a = String(action || '').toLowerCase();
  if (/confidential/.test(a)) return 'Confidential';
  if (/logged (in|out)|login|logout|timed out/.test(a)) return 'Authentication';
  if (/setting/.test(a)) return 'Settings';
  if (/export|reset|backup|demo/.test(a)) return 'Data';
  if (/account|profile|password/.test(a)) return 'Accounts';
  if (/no-show|appointment/.test(a)) return 'Appointments';
  if (/queue|called|began|skipped|recalled|cancelled|checked in|joined|transferred|completed visit/.test(a)) return 'Queue';
  if (/transaction|printed|incident|scholarship|escalation|service/.test(a)) return 'Transactions';
  return 'System';
}
function h53(str, seed = 0) {
  let h1 = 0xdeadbeef ^ seed, h2 = 0x41c6ce57 ^ seed;
  for (let i = 0, ch; i < str.length; i++) { ch = str.charCodeAt(i); h1 = Math.imul(h1 ^ ch, 2654435761); h2 = Math.imul(h2 ^ ch, 1597334677); }
  h1 = Math.imul(h1 ^ (h1 >>> 16), 2246822507) ^ Math.imul(h2 ^ (h2 >>> 13), 3266489909);
  h2 = Math.imul(h2 ^ (h2 >>> 16), 2246822507) ^ Math.imul(h1 ^ (h1 >>> 13), 3266489909);
  return 4294967296 * (2097151 & h2) + (h1 >>> 0);
}
function auditDigest(e) { return h53(JSON.stringify([e.prev || '', e.id, e.user, e.role, e.action, new Date(e.ts).toISOString(), e.category || '', e.target || '', e.changes || []])).toString(16).padStart(14, '0'); }
function sealEntry(e, prevHash) { e.prev = prevHash || ''; e.hash = auditDigest(e); }
function sealPending(db) {
  const log = db.activityLog;
  let changed = false;
  for (let i = log.length - 1; i >= 0; i--) {
    if (!log[i].hash) { const older = log[i + 1]; sealEntry(log[i], (older && older.hash) || ''); log[i].sealedLate = true; changed = true; }
  }
  if (changed && log[0]) db.auditHead = { hash: log[0].hash };
  return changed;
}
function logActivity(db, user, action, extra) {
  if (!user) return;
  sealPending(db);
  const e = mkLog(user.fullName, user.role, action, new Date());
  e.userId = user.id || null;
  e.category = (extra && extra.category) || inferCategory(action);
  e.target = (extra && extra.target) || null;
  e.changes = (extra && extra.changes) || [];
  sealEntry(e, (db.activityLog[0] && db.activityLog[0].hash) || '');
  db.activityLog.unshift(e);
  if (typeof UniServeUX !== 'undefined') UniServeUX.auditRecord(e);
  db.auditHead = { hash: e.hash };
  if (db.activityLog.length > AUDIT_MAX_ENTRIES) db.activityLog.length = AUDIT_MAX_ENTRIES;
}

function readFileAsDataURL(file) { return new Promise((res, rej) => { const r = new FileReader(); r.onload = () => res({ name: file.name, size: file.size, type: file.type, dataUrl: r.result }); r.onerror = rej; r.readAsDataURL(file); }); }
async function readFilesAsAttachments(list) { return Promise.all(Array.from(list || []).map(readFileAsDataURL)); }
function attachChip(a) { const size=fmtFileSize(a.size); return `<a class="attach-chip" href="${a.dataUrl}" download="${escapeHtml(a.name)}" target="_blank" rel="noopener noreferrer">${icon('paperclip', 13)}<span class="fname">${escapeHtml(a.name)}</span>${size?`<span class="fsize">${size}</span>`:''}</a>`; }
function attachListHtml(list, emptyText) { if (!list || !list.length) return `<div class="no-attach">${emptyText || 'No files uploaded.'}</div>`; return `<div class="attach-list">${list.map(attachChip).join('')}</div>`; }
function csvEscape(v) { v = v == null ? '' : String(v); return /[",\n]/.test(v) ? '"' + v.replace(/"/g, '""') + '"' : v; }
function downloadCSV(filename, rows) {
  const blob = new Blob(['\uFEFF' + rows.map(r => r.map(csvEscape).join(',')).join('\r\n')], { type: 'text/csv;charset=utf-8;' });
  const url = URL.createObjectURL(blob), a = document.createElement('a');
  a.href = url; a.download = filename;
  document.body.appendChild(a); a.click(); a.remove();
  URL.revokeObjectURL(url);
}
function reportLetterhead() {
  return `<div class="report-header">
      <span class="report-logo-left"><img src="../shared/pup.jpg" alt="PUP Seal"></span>
      <div class="report-org-text"><div class="org-country">Republic of the Philippines</div><div class="org-univ">Polytechnic University of the Philippines</div><div class="org-office">Office of the Vice President for Campuses</div><div class="org-campus">Santa Maria Campus</div></div>
      <span class="report-logo-right"><img src="../shared/pilipinas.png" alt="Bagong Pilipinas"></span></div>`;
}
function reportFooter() {
  return `<div class="print-footer"><div class="pf-text"><div class="pf-addr">Km. 38, Pulong Buhangin, Santa Maria, Bulacan, 3022</div><div class="pf-addr">Website: www.pup.edu.ph | Email: stamaria@pup.edu.ph</div><div class="pf-tag">A Leading Comprehensive Polytechnic University in Asia</div></div><img class="pf-badges" src="../shared/badge.png" alt=""></div>`;
}
function reportSignatureBlock(role1, role2) {
  return `<div class="rpt-signature-block">
    <div class="rpt-sign-col"><div class="rpt-sign-line"></div><div class="rpt-sign-name">${escapeHtml(currentUser.fullName)}</div><div class="rpt-sign-role">${escapeHtml(role1 || 'Prepared by, OSS Admin')}</div></div>
    <div class="rpt-sign-col"><div class="rpt-sign-line"></div><div class="rpt-sign-name">&nbsp;</div><div class="rpt-sign-role">${escapeHtml(role2 || 'Noted by, Head, Office of Student Services')}</div></div></div>`;
}
function printInjected(html, report = false) {
  document.querySelectorAll('.print-inject').forEach(n => n.remove());
  const wrap = document.createElement('div');
  wrap.id = 'printArea'; wrap.className = 'print-inject' + (report ? ' report-portrait' : '');
  wrap.innerHTML = `<table class="print-sheet"><tbody><tr><td>${html}</td></tr></tbody><tfoot><tr><td><div class="print-footer-space"></div></td></tr></tfoot></table>${reportFooter()}`;
  document.body.appendChild(wrap);
  window.prepareStaffReport?.(wrap);
  const cleanup = () => { wrap.remove(); window.removeEventListener('afterprint', cleanup); };
  window.addEventListener('afterprint', cleanup);
  const imgs = Array.from(wrap.querySelectorAll('img')).map(img => img.complete ? Promise.resolve() : new Promise(r => { img.onload = r; img.onerror = r; }));
  Promise.all([...imgs, document.fonts && document.fonts.ready ? document.fonts.ready : Promise.resolve()]).then(() => {
    window.print();
    setTimeout(() => { if (document.body.contains(wrap)) wrap.remove(); }, 8000);
  });
}

function buildTrendBuckets(txns, start) {
  const day = 86400000, rangeDays = Math.max(1, Math.round((new Date() - start) / day));
  const unit = rangeDays <= 14 ? 'day' : 'week', bucketMs = unit === 'day' ? day : day * 7;
  const n = Math.max(1, Math.ceil(rangeDays / (bucketMs / day)));
  const buckets = Array.from({ length: n }, (_, i) => ({ start: new Date(start.getTime() + i * bucketMs), count: 0 }));
  txns.forEach(t => { const i = Math.min(n - 1, Math.floor((t.createdAt - start) / bucketMs)); if (i >= 0) buckets[i].count++; });
  return { labels: buckets.map(b => fmtDate(b.start).slice(5)), values: buckets.map(b => b.count), unit };
}
function truncateLabel(s, n) { return s.length > n ? s.slice(0, n - 1) + '…' : s; }
function svgLineChart(trend, label, options = {}) {
  const { labels, values } = trend;
  const gradientId = `trend-fill-${svgLineChart.gradientSequence = (svgLineChart.gradientSequence || 0) + 1}`;
  const w = options.width || 480, h = 220, padL = 42, padR = 24, padT = 20, padB = 34, innerW = w - padL - padR, innerH = h - padT - padB;
  const max = Math.max(1, ...values), stepX = values.length > 1 ? innerW / (values.length - 1) : 0;
  const pts = values.map((v, i) => ({ x: padL + (values.length > 1 ? i * stepX : innerW / 2), y: padT + innerH - (v / max) * innerH, v }));
  const line = pts.map((p, i) => {
    if (!i) return `M${p.x.toFixed(1)},${p.y.toFixed(1)}`;
    const previous = pts[i - 1], middle = (previous.x + p.x) / 2;
    return `C${middle.toFixed(1)},${previous.y.toFixed(1)} ${middle.toFixed(1)},${p.y.toFixed(1)} ${p.x.toFixed(1)},${p.y.toFixed(1)}`;
  }).join(' ');
  const area = pts.length > 1 ? `${line} L${pts[pts.length - 1].x.toFixed(1)},${(padT + innerH).toFixed(1)} L${pts[0].x.toFixed(1)},${(padT + innerH).toFixed(1)} Z` : '';
  const tickCount = Math.min(5, max) + 1;
  const grid = Array.from({length:tickCount},(_,i)=>i/(tickCount-1)).map(f => { const y = padT + innerH - f * innerH; return `<line x1="${padL}" y1="${y.toFixed(1)}" x2="${w - padR}" y2="${y.toFixed(1)}" stroke="var(--text)" stroke-opacity="0.05"/><text x="${padL - 8}" y="${(y + 3).toFixed(1)}" font-size="10" text-anchor="end" fill="var(--text)">${Math.round(max * f)}</text>`; }).join('');
  const xl = pts.map((p, i) => (i===pts.length-1||i%Math.max(1,Math.ceil(pts.length/Math.max(2,Math.floor(innerW/60))))===0)?`<text x="${p.x.toFixed(1)}" y="${h - 10}" font-size="10" text-anchor="middle" fill="var(--text)">${escapeHtml(labels[i])}</text>`:'').join('');
  const dots = pts.map(p => `<g class="cl-point-group"><circle class="cl-dot" cx="${p.x.toFixed(1)}" cy="${p.y.toFixed(1)}" r="3.5" stroke-width="2"/><text class="cl-val-label" x="${p.x.toFixed(1)}" y="${(p.y - 9).toFixed(1)}" font-size="10" text-anchor="middle" fill="var(--text)">${p.v}</text></g>`).join('');
  const total = values.reduce((sum, value) => sum + value, 0);
  const average = values.length ? (total / values.length).toFixed(1) : '0';
  const peak = values.length ? Math.max(...values) : 0;
  return `<div class="trend-summary"><span>Total <strong>${total}</strong></span><span>Daily average <strong>${average}</strong></span><span>Busiest day <strong>${peak} ${peak===1?'transaction':'transactions'}</strong></span></div><div class="trend-chart-scroll"><svg viewBox="0 0 ${w} ${h}" style="width:100%; height:auto; max-height:240px;" role="img" aria-label="Transaction trend chart"><defs><linearGradient id="${gradientId}" x1="0" y1="0" x2="0" y2="1"><stop offset="0%" stop-color="var(--trend-color, #800000)" stop-opacity="0.38"/><stop offset="100%" stop-color="var(--trend-color, #800000)" stop-opacity="0.025"/></linearGradient></defs>${grid}${area ? `<path class="cl-area" style="--trend-fill:url(#${gradientId})" d="${area}" stroke="none"/>` : ''}<path class="cl-line" pathLength="1000" d="${line}" fill="none" stroke-width="2.5"/>${dots}${xl}</svg></div>`;
}

function svgBarChart(rows, opts) {
  opts = opts || {};
  const w = 380, rowH = 30, h = opts.height || rows.length * rowH + 20, max = Math.max(1, ...rows.map(r => r.count)), labelW = 120, barW = w - labelW - 50;
  const bars = rows.map((r, i) => {
    const y = 10 + i * rowH, bw = (r.count / max) * barW;
    return `<g class="chart-bar-row"><text class="cb-label" x="0" y="${y + rowH / 2 + 4}" font-size="11" fill="var(--text)">${escapeHtml(truncateLabel(r.label, 18))}</text>
      <rect x="${labelW}" y="${y + 4}" width="${barW}" height="${rowH - 14}" fill="var(--text)" fill-opacity="0.05"/>
      <rect class="cb-rect animated" style="animation-delay:${i * 45}ms" x="${labelW}" y="${y + 4}" width="${bw.toFixed(1)}" height="${rowH - 14}"/>
      <text class="cb-value" x="${labelW + barW + 8}" y="${y + rowH / 2 + 4}" font-size="11" fill="var(--text)" font-weight="600">${r.count}</text></g>`;
  }).join('');
  return `<svg viewBox="0 0 ${w} ${h}" style="width:100%; height:auto;" role="img" aria-label="Bar chart">${bars}</svg>`;
}
const emptyChart = msg => `<div class="helper-empty" style="padding:20px 10px;">${icon('chart', 26)}<p>${msg}</p></div>`;

function icon(name, size = 17) {
  const p = {
    dashboard: 'M4 13h6V4H4v9zm0 7h6v-5H4v5zm10 0h6V11h-6v9zm0-16v5h6V4h-6z',
    checkin: 'M9 12l2 2 4-4M5 4h14a2 2 0 012 2v12a2 2 0 01-2 2H5a2 2 0 01-2-2V6a2 2 0 012-2z',
    calendar: 'M8 2v4M16 2v4M3 9h18M5 5h14a2 2 0 012 2v12a2 2 0 01-2 2H5a2 2 0 01-2-2V7a2 2 0 012-2z',
    folder: 'M3 7a2 2 0 012-2h4l2 2h8a2 2 0 012 2v8a2 2 0 01-2 2H5a2 2 0 01-2-2V7z',
    alert: 'M12 3l9 16H3l9-16zM12 10v4M12 17.5v.01',
    cap: 'M12 3l10 5-10 5L2 8l10-5zM6 11v5c0 1.5 3 3 6 3s6-1.5 6-3v-5',
    chart: 'M4 20V10M10 20V4M16 20v-7M22 20H2',
    users: 'M17 21v-2a4 4 0 00-4-4H7a4 4 0 00-4 4v2M13 7a4 4 0 11-8 0 4 4 0 018 0M23 21v-2a4 4 0 00-3-3.87M17 3.13a4 4 0 010 7.75',
    absent: 'M15 21v-2a4 4 0 00-4-4H7a4 4 0 00-4 4v2M13 7a4 4 0 11-8 0 4 4 0 018 0M17 8l5 5M22 8l-5 5',
    lock: 'M5 11h14v9H5v-9zM8 11V7a4 4 0 118 0v4',
    search: 'M11 19a8 8 0 100-16 8 8 0 000 16zM21 21l-4.35-4.35',
    plus: 'M12 5v14M5 12h14',
    print: 'M6 9V2h12v7M6 18H4a1 1 0 01-1-1v-6a1 1 0 011-1h16a1 1 0 011 1v6a1 1 0 01-1 1h-2M6 14h12v8H6v-8z',
    edit: 'M12 20h9M16.5 3.5a2.12 2.12 0 013 3L7 19l-4 1 1-4 12.5-12.5z',
    trash: 'M3 6h18M8 6V4a1 1 0 011-1h6a1 1 0 011 1v2m2 0v14a1 1 0 01-1 1H7a1 1 0 01-1-1V6h12z',
    idcard: 'M3 5h18v14H3V5zm4 4h.01M7 15h6M14 9h6M14 12h6',
    x: 'M18 6L6 18M6 6l12 12',
    clock: 'M12 3a9 9 0 1 0 0 18 9 9 0 0 0 0-18 M12 7v5l3 2',
    check: 'M20 6L9 17l-5-5',
    chat: 'M21 15a2 2 0 01-2 2H7l-4 4V5a2 2 0 012-2h14a2 2 0 012 2z',
    paperclip: 'M21 11.5V7a4 4 0 00-8 0v10a3 3 0 006 0V9',
    home: 'M3 12l9-9 9 9M5 10v10h14V10',
    userc: 'M12 12a5 5 0 100-10 5 5 0 000 10zM3 21a9 9 0 0118 0',
    ticket: 'M4 8a2 2 0 012-2h12a2 2 0 012 2v2a2 2 0 000 4v2a2 2 0 01-2 2H6a2 2 0 01-2-2v-2a2 2 0 000-4V8zM10 6v2M10 11v2M10 16v2',
    megaphone: 'M3 11v2a2 2 0 002 2h1l3 5 1-1-1-4h5l6 4V6l-6 4H6a2 2 0 00-2 2z',
    arrowright: 'M5 12h14M13 5l7 7-7 7',
    swap: 'M7 3l4 4-4 4M17 21l-4-4 4-4M3 7h11M21 17H10',
    log: 'M4 4h16v16H4V4zM8 8h8M8 12h8M8 16h5',
    star: 'M12 2l3.09 6.26L22 9.27l-5 4.87 1.18 6.88L12 17.77l-6.18 3.25L7 14.14 2 9.27l6.91-1.01L12 2z',
    download: 'M12 3v12M7 10l5 5 5-5M4 21h16',
    eye: 'M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8zM12 15a3 3 0 100-6 3 3 0 000 6z',
    dots: 'M12 5v.01M12 12v.01M12 19v.01',
  }[name] || 'M12 2v20';
  return `<svg width="${size}" height="${size}" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">${p.split('M').filter(Boolean).map(seg => `<path d="M${seg}"/>`).join('')}</svg>`;
}
function setTheme(t) { localStorage.setItem('ossuniserve_theme', t); document.documentElement.setAttribute('data-theme', t); document.querySelectorAll('[data-theme-btn]').forEach(b => b.classList.toggle('active', b.dataset.themeBtn === t)); }
setTheme(localStorage.getItem('ossuniserve_theme') || 'light');

let currentUser = null;
(function guard() {
  const sess = loadSession(), db = loadDB();
  const fresh = sess.currentUser ? db.users.find(u => u.id === sess.currentUser.id) : null;
  if (!fresh || fresh.role !== 'ADMIN' || !fresh.active) {
    location.href = '../Landing/landing.html';
    throw new Error('OSS UniServe: not an authorized Admin session — redirecting to login.');
  }
  currentUser = fresh;
})();
function endSession(reason) {
  sessionStorage.removeItem('ossuniserve_session');
  if (reason) sessionStorage.setItem('ossuniserve_notice', reason);
  location.href = '../Landing/landing.html';
}
function doLogout() {
  openModal('Log Out?', '<p class="logout-confirm-copy">Are you sure you want to log out?</p>', [
    { label: 'Cancel', cls: 'btn-ghost', action: closeModal },
    { label: 'Log Out', cls: 'btn-primary', action: () => {
      const db = loadDB();
      logActivity(db, currentUser, 'Logged out');
      saveDB(db);
      closeModal();
      endSession();
    } }
  ]);
}
function validateSession() {
  const fresh = loadDB().users.find(u => u.id === currentUser.id);
  if (!fresh || fresh.role !== 'ADMIN' || !fresh.active) { endSession('Your account is no longer active.'); return false; }
  currentUser = fresh;
  return true;
}
let lastActivity = Date.now();
['click', 'keydown', 'mousemove', 'touchstart'].forEach(ev => document.addEventListener(ev, () => { lastActivity = Date.now(); }, { passive: true }));
setInterval(() => {
  if (!validateSession()) return;
  const mins = Number(loadDB().systemSettings.sessionTimeout) || 30;
  if (Date.now() - lastActivity > mins * 60000) {
    const db = loadDB();
    logActivity(db, currentUser, 'Session timed out (idle)', { category: 'Authentication' });
    saveDB(db);
    endSession('You were signed out after being idle.');
  }
}, 30000);

const NAV = [
  { key: 'dashboard', label: 'Dashboard', ic: 'dashboard' },
  { key: 'queue', label: 'Queue', ic: 'ticket' },
  { key: 'appointments', label: 'Appointments', ic: 'calendar' },
  { key: 'calendar', label: 'Office Availability', ic: 'clock' },
  { key: 'logbook', label: 'Visitor Log', ic: 'log' },
  { key: 'messages', label: 'Messages', ic: 'chat' },
  { key: 'transactions', label: 'Transactions', ic: 'folder' },
  { key: 'feedback', label: 'Feedback', ic: 'star' },
  { key: 'services', label: 'Manage Services', ic: 'plus' },
  { key: 'reports', label: 'Reports', ic: 'chart' },
  { key: 'profile', label: 'My Profile', ic: 'userc' },
];
const TITLES = {
  notifications: ['Notifications', 'Appointment requests, earlier openings and follow-up tasks'],
  calendar: ['Office Availability', 'Office hours, lunch breaks, holidays and closures'],
  dashboard: ['Dashboard', "Overview of today's activity"],
  queue: ['Queue', "Today's active service line — call, serve and complete visits."],
  appointments: ['Appointments', 'Scheduled visits awaiting check-in — set date and time, then check visitors in'],
  logbook: ['Visitor Log', 'Visitors and their check-in and check-out times'],
  transactions: ['Transactions', 'Service history and records — including Incident Reports and Scholarship Transactions'],
  messages: ['Messages', 'Chat conversations with students and guests'],
  feedback: ['Feedback', 'Ratings and comments left by visitors after their visit'],
  services: ['Manage Services', 'Create and edit the services students & guests can request'],
  reports: ['Reports', 'Generate downloadable office reports'],
  profile: ['My Profile', 'Manage your account details'],
};
document.getElementById('avatarInit').textContent = currentUser.fullName.split(' ').map(s => s[0]).slice(0, 2).join('');
document.getElementById('userNameLbl').textContent = currentUser.fullName;
document.getElementById('userRoleLbl').textContent = ROLES[currentUser.role].label;
function tickClock() { const d = new Date(), l = document.getElementById('clockLbl'); if (l) l.textContent = `${fmtDate(d)}  ${fmtTime(d)}`; }
setInterval(tickClock, 20000); tickClock();

const SIDEBAR_KEY = 'ossuniserve_sidebar_collapsed';
function toggleSidebar() {
  if (window.matchMedia('(min-width:881px)').matches) {
    const c = document.getElementById('app').classList.toggle('collapsed');
    localStorage.setItem(SIDEBAR_KEY, c ? '1' : '0');
  } else document.getElementById('sidebar').classList.toggle('open');
}
document.getElementById('app').classList.toggle('collapsed', localStorage.getItem(SIDEBAR_KEY) === '1');

let state_view = 'dashboard';
let txnServiceFilter;
function totalStaffUnread() { return loadDB().chats.reduce((s, c) => s + (c.staffUnread || 0), 0); }
function countTxnForService(db, key) { return db.transactions.filter(t => t.service === key).length; }
function renderSidebar() {
  const db = loadDB();
  const requests = db.transactions.filter(t => t.status === 'Pending' || (t.caseStatus && !['Resolved','Closed'].includes(t.caseStatus))).length;
  const appointments = db.appointments.filter(a => a.status === 'Requested' || a.rescheduleRequested || a.calendarReview).length;
  const groups = [
    { label: 'Overview', keys: ['dashboard'] },
    { label: 'Visits & scheduling', keys: ['queue', 'appointments', 'calendar', 'logbook'] },
    { label: 'Student services', keys: ['transactions', 'messages', 'feedback'] },
    { label: 'Management', keys: ['services', 'reports'] },
    { label: 'Account', keys: ['profile'] }
  ];
  document.getElementById('navList').innerHTML = groups.map(group => {
    const items = group.keys.map(key => NAV.find(n => n.key === key)).filter(Boolean);
    if (!items.length) return '';
    return `<li class="nav-category" role="presentation">${group.label}</li>` + items.map(n => {
    const badge = n.key === 'messages' ? totalStaffUnread() : n.key === 'transactions' ? requests : n.key === 'appointments' ? appointments : n.key === 'queue' ? (window.UniServeQueueAlerts?.count||0) : 0;
    return `<li><button class="nav-item ${state_view === n.key ? 'active' : ''}" title="${n.label}" onclick="navigate('${n.key}')">${icon(n.ic)}<span>${n.label}</span>${n.key === 'queue' ? `<span id="queueWaitingBadge" class="nav-badge" ${badge ? '' : 'hidden'} aria-label="${badge} visitors ready to call">${badge}</span>` : ['messages','transactions','appointments'].includes(n.key) ? `<span class="nav-badge" data-sidebar-count="${n.key}" ${badge ? '' : 'hidden'}>${badge}</span>` : ''}</button></li>`;
    }).join('');
  }).join('')+'<li id="sidebarNotifications" class="sidebar-notifications"></li>';
  const cases=db.transactions.filter(t=>t.caseStatus&&!['Resolved','Closed'].includes(t.caseStatus)).length;
  if(document.getElementById('sidebarNotifications'))workloadSummaryHtml(db,`<section class="dashboard-attention"><div class="dashboard-attention-heading"><span class="dashboard-attention-icon" aria-hidden="true">${icon('clock',20)}</span><div><h3>Appointment requests and cases</h3><p>Review items waiting for your next step.</p></div></div><div class="dashboard-attention-actions"><button type="button" class="btn btn-ghost btn-sm" onclick="navigate('appointments')">Appointment requests <span class="dashboard-attention-count">${appointments}</span></button><button type="button" class="btn btn-ghost btn-sm" onclick="navigate('transactions')">Case follow-ups <span class="dashboard-attention-count">${cases}</span></button></div></section>`);
}
function refreshSidebarCounts() {
  const db = loadDB();
  const counts = {
    messages: totalStaffUnread(),
    transactions: db.transactions.filter(t => t.status === 'Pending' || (t.caseStatus && !['Resolved','Closed'].includes(t.caseStatus))).length,
    appointments: db.appointments.filter(a => a.status === 'Requested' || a.rescheduleRequested || a.calendarReview).length
  };
  for (const badge of document.querySelectorAll('[data-sidebar-count]')) {
    const count = counts[badge.dataset.sidebarCount] ?? 0;
    badge.textContent = String(count); badge.hidden = count === 0;
  }
}
const staffViewMemory={};
function rememberStaffView() {
  const fields={};
  document.querySelectorAll('#content input[id], #content select[id]').forEach(input=>{ if(input.type!=='password'&&input.type!=='file')fields[input.id]=input.value; });
  staffViewMemory[state_view]={fields,apptFilter,txnFilter,txnServiceFilter};
}
function organizeStaffToolbar(searchId) {
  const input=document.getElementById(searchId),card=input?.closest('.card');
  if(!card)return;
  const bar=card.querySelector('.filter-bar');
  if(bar)bar.classList.add('staff-table-toolbar');
}
function restoreStaffView(key) {
  const saved=staffViewMemory[key];if(!saved)return;
  Object.entries(saved.fields).forEach(([id,value])=>{const field=document.getElementById(id);if(field)field.value=value;});
  if(key==='appointments'&&document.getElementById('apptBody')){renderApptTable();renderTodayArrivals();}
  if(key==='logbook'&&document.getElementById('logBody'))renderLogbookTable();
  if(key==='transactions'&&document.getElementById('txnBody'))renderTxnTable();
}
let staffNavigationVersion=0;
// Keep only previously rendered page HTML in this tab, never in browser storage.
const staffPageSnapshots=new Map();
function saveStaffPageSnapshot(key,content) {
  if(!['dashboard','queue','appointments','calendar','logbook','transactions','messages','feedback','services','reports','notifications'].includes(key))return;
  // Do not retain screens while confidential records are unlocked.
  if(typeof confUnlocked!=='undefined'&&confUnlocked.size){staffPageSnapshots.clear();return;}
  if(!content.cloneNode||content.querySelector('.staff-page-pending, [role="alert"], .err-box'))return;
  const clone=content.cloneNode(true);
  // An inactive copy must not be mistaken for the active page by renderers.
  clone.querySelectorAll('[id]').forEach(element=>element.removeAttribute('id'));
  staffPageSnapshots.set(key,clone.innerHTML);
}
function showStaffPageSnapshot(key) {
  if(typeof confUnlocked!=='undefined'&&confUnlocked.size){staffPageSnapshots.clear();return false;}
  const html=staffPageSnapshots.get(key);if(!html)return false;
  document.getElementById('content').innerHTML='<div class="staff-page-pending staff-page-snapshot"><span class="staff-refresh-indicator" role="status" aria-label="Previously loaded data is being updated" title="Previously loaded data is being updated">&#8635;</span><div inert>'+html+'</div></div>';
  return true;
}
function showStaffPagePending(key) {
  const bar=(size='medium')=>'<span class="staff-skeleton staff-skeleton--'+size+'" aria-hidden="true"></span>';
  const card=(title,body='')=>'<section class="card"><div class="card-head"><h3>'+title+'</h3></div><div class="card-pad">'+body+'<div class="staff-skeleton-lines">'+bar('wide')+bar('medium')+'</div></div></section>';
  const stats=labels=>'<div class="stat-grid">'+labels.map(label=>'<div class="stat-card"><div class="lbl">'+label+'</div>'+bar('short')+'</div>').join('')+'</div>';
  const table=labels=>'<div class="table-wrap"><table><thead><tr>'+labels.map(label=>'<th>'+label+'</th>').join('')+'</tr></thead><tbody><tr>'+labels.map(()=>'<td>'+bar('cell')+'</td>').join('')+'</tr></tbody></table></div>';
  const search=placeholder=>'<div class="filter-bar"><div class="search-box"><input type="search" placeholder="'+placeholder+'" disabled></div></div>';
  const button=label=>'<button type="button" class="btn btn-ghost btn-sm" disabled>'+label+'</button>';
  const layouts={
    queue:stats(['Currently Waiting','Currently Serving','Completed Today','Average Wait'])+card('My Queue',button('Assisted walk-in')+' '+button('Walk-in intake')+' '+button('Call Next'))+card('Waiting',table(['Ticket','Visitor','Service','Requirements','Entry','Actions'])),
    appointments:'<section class="card arrival-checkin"><div class="arrival-toolbar"><div class="arrival-heading"><span class="arrival-heading-icon" aria-hidden="true">'+icon('checkin',19)+'</span><div><h3>Check in today</h3><p>Find a scheduled visitor and confirm their arrival.</p></div></div><div class="arrival-lookup"><span class="arrival-search-icon" aria-hidden="true">'+icon('search',16)+'</span><input type="search" aria-label="Find visitor by Visit ID or name" placeholder="Visit ID or name" disabled><button type="button" class="btn btn-ghost" disabled>Search</button></div></div><div class="arrival-list"><div class="staff-skeleton-lines">'+bar('wide')+bar('medium')+'</div></div></section>'+card('Scheduled Visits',button('Approve')+search('Name, code or visit ID')+'<div class="subnav">'+['All','Requested','Booked','Reschedule','Checked-in','Completed','Unfinished'].map(button).join(' ')+'</div>'+table(['Visit ID','Requestor','Service','Date','Time','Requirements','Visit status','Arrival','Actions'])),
    calendar:card('Daily hours','<div class="calendar-week">'+['Sun','Mon','Tue','Wed','Thu','Fri','Sat'].map(day=>'<div class="calendar-weekday"><span class="calendar-weekday-name">'+day+'</span><div class="calendar-weekday-hours">&mdash;</div></div>').join('')+'</div><div class="calendar-lunch">Lunch break &mdash;</div>')+'<div class="calendar-layout">'+card('Office calendar',button('Previous month')+' '+button('Today')+' '+button('Next month'))+card('Coming up')+'</div>',
    transactions:card('All Transactions',search('Search transactions')+table(['Code','Requestor','Service','Visit','Document status','Visit status','Logged','Actions'])),
    messages:'<div class="staff-messages"><div class="chat-shell"><div class="chat-thread-list"><div class="thread-list-head"><span class="lbl">Conversations</span></div>'+search('Search conversations')+'</div><div class="chat-panel"><div class="staff-chat-empty"><h4>Your conversations</h4><p>Select a conversation to read and reply.</p></div></div></div></div>',
    feedback:stats(['Responses','Average Rating','Satisfied (4–5 stars)'])+card('Visitor Feedback',table(['Visit','Visitor','Service','Rating','Comment','Date'])),
    services:card('Service Catalog',button('Create service')+'<div class="svc-manage-grid"></div>'),
    reports:card('Report period',['Daily','Weekly','Monthly','Quarterly'].map(button).join(' ')+' '+button('Print report')+' '+button('Download Excel'))+card('Transaction overview',stats(['Transactions','Completed','Pending / processing','Completion rate']))+card('Document pickup')+card('Visit timing'),
    notifications:card('Notifications',search('Search notifications'))
  };
  if(!layouts[key])return;
  document.getElementById('content').innerHTML='<div class="staff-page-pending" role="status" aria-busy="true" aria-label="Loading page"><div inert>'+layouts[key]+'</div></div>';
}
async function navigate(key) {
  const navigation=++staffNavigationVersion;
  rememberStaffView();
  if (!TITLES[key]) key = 'dashboard';
  if (key !== 'queue') stopAdminQueuePolling();
  if (key !== 'messages') { stopMessagesPolling(); activeStaffChatId = null; }
  state_view = key; sessionStorage.setItem('uniserve_admin_view:'+currentUser.id,key); txnServiceFilter = staffViewMemory[key]?.txnServiceFilter;
  document.getElementById('pageTitle').textContent = TITLES[key][0];
  document.getElementById('pageSub').innerHTML = TITLES[key][1];
  renderSidebar();
  document.getElementById('sidebar').classList.remove('open');
  if(!showStaffPageSnapshot(key))showStaffPagePending(key);
  try { await ({ notifications: renderNotifications, calendar: renderCalendar, dashboard: renderDashboard, queue: renderQueueDashboard, appointments: renderAppointments, logbook: renderVisitorLogbook, messages: renderMessages, transactions: renderTransactions, feedback: renderFeedback, services: renderServicesManage, reports: renderReports, profile: renderProfile })[key](); }
  catch (_) { /* Keep the selected page and offer a retry. */ }
  if(state_view!==key||navigation!==staffNavigationVersion)return;
  const content=document.getElementById('content');
  if(content.querySelector('.staff-page-snapshot')){const status=content.querySelector('.staff-page-snapshot [role="status"]');if(status)status.remove();content.insertAdjacentHTML('afterbegin','<div class="card card-pad"><p role="alert">Could not update the data. Previously loaded data is shown below.</p><button type="button" class="btn btn-primary btn-sm" onclick="navigate(state_view)">Retry</button></div>');return;}
  if(content.querySelector('.staff-page-pending')){content.innerHTML='<div class="card card-pad"><p role="alert">Could not retrieve current data.</p><button type="button" class="btn btn-primary btn-sm" onclick="navigate(state_view)">Retry</button></div>';return;}
  restoreStaffView(key);
  saveStaffPageSnapshot(key,content);
}
let notificationStatusFilter='all';
let notificationCategoryFilter='all';
let notificationSelectionMode=false;
const selectedNotificationKeys=new Set();
function notificationPreferences() {
  try { return JSON.parse(localStorage.getItem('uniserve-notifications:'+currentUser.id)||'{}')||{}; } catch (_) { return {}; }
}
function notificationPreferenceKey(n) {
  return JSON.stringify([n.kind,n.category,String(n.id),n.title]);
}
function notificationPreference(n,preferences) {
  const preference=preferences[notificationPreferenceKey(n)]||{};
  if(n.kind!=='important'||typeof preference.read==='boolean')return preference;
  try {
    const seen=JSON.parse(sessionStorage.getItem('important-seen:'+currentUser.id)||'[]');
    return {...preference,read:Array.isArray(seen)&&seen.includes(n.id)};
  } catch (_) { return preference; }
}
function markImportantNotificationRead(item) {
  const preferences=notificationPreferences();
  const key=notificationPreferenceKey({kind:'important',category:item.kind==='case'?'followups':'requests',id:item.id,title:item.title});
  preferences[key]={...preferences[key],read:true};
  localStorage.setItem('uniserve-notifications:'+currentUser.id,JSON.stringify(preferences));
  if(typeof refreshSidebarNotificationCount==='function')refreshSidebarNotificationCount();
  if(state_view==='notifications')renderNotifications();
}
function changeNotificationState(button,action) {
  const row=button.closest('.notification-entry'), preferences=notificationPreferences();
  const entry=preferences[row.dataset.key]||{};
  if(action==='read'||action==='unread')entry.read=action==='read';
  if(action==='archive'||action==='restore')entry.archived=action==='archive';
  preferences[row.dataset.key]=entry;
  selectedNotificationKeys.clear();
  localStorage.setItem('uniserve-notifications:'+currentUser.id,JSON.stringify(preferences));
  renderNotifications();
}
function markNotificationOpened(button) {
  changeNotificationState(button,'read');
}
function notificationMatchesStatus(pref) {
  if(pref.deleted)return false;
  if(notificationStatusFilter==='archived')return !!pref.archived;
  return !pref.archived&&(notificationStatusFilter==='all'||(notificationStatusFilter==='read'?!!pref.read:!pref.read));
}
function filterNotificationStatus(value) { notificationStatusFilter=value; selectedNotificationKeys.clear(); renderNotifications(); }
function updateNotificationSelection(input) {
  if(input.checked)selectedNotificationKeys.add(input.value);else selectedNotificationKeys.delete(input.value);
  syncNotificationSelectionUi();
}
function toggleAllNotificationSelection(input) {
  const rows=[...document.querySelectorAll('#notificationTabPanel .notification-entry:not([hidden])')];
  rows.forEach(row=>{const checkbox=row.querySelector('.notification-select');if(!checkbox)return;checkbox.checked=input.checked;if(input.checked)selectedNotificationKeys.add(checkbox.value);else selectedNotificationKeys.delete(checkbox.value);});
  syncNotificationSelectionUi();
}
function syncNotificationSelectionUi() {
  const toolbar=document.querySelector('.notification-bulk-toolbar'),page=toolbar?.closest('.notifications-page');if(!toolbar)return;
  const rows=[...document.querySelectorAll('#notificationTabPanel .notification-entry:not([hidden])')];
  const selected=rows.filter(row=>selectedNotificationKeys.has(row.dataset.key)).length;
  notificationSelectionMode=selected>0;
  page.classList.toggle('is-selecting',notificationSelectionMode);
  const all=toolbar.querySelector('.notification-select-all');if(all){all.checked=rows.length>0&&selected===rows.length;all.indeterminate=selected>0&&selected<rows.length;}
  const count=toolbar.querySelector('.notification-selected-count');if(count)count.textContent=selected+' selected';
  toolbar.querySelector('.notification-select-all-label').hidden=!notificationSelectionMode;
  toolbar.querySelector('.notification-selected-count').hidden=!notificationSelectionMode;
  page.querySelector('.notification-bulk-action').hidden=!notificationSelectionMode;
  toolbar.hidden=!rows.length||!notificationSelectionMode;
}
function handleNotificationBulkActionChange(select) { if(select.value)applyNotificationBulkAction();else syncNotificationSelectionUi(); }
function applyNotificationBulkAction() {
  const page=document.querySelector('.notifications-page'),action=page?.querySelector('.notification-bulk-action')?.value;
  if(!action)return;
  const preferences=notificationPreferences(),keys=[...selectedNotificationKeys];if(!keys.length)return;
  if(action==='delete'&&!window.confirm('Delete '+keys.length+' selected notification'+(keys.length===1?'':'s')+' from your notification list?'))return;
  keys.forEach(key=>{const entry=preferences[key]||{};if(action==='read')entry.read=true;else if(action==='unread')entry.read=false;else if(action==='archive')entry.archived=true;else if(action==='restore')entry.archived=false;else if(action==='delete')entry.deleted=true;preferences[key]=entry;});
  selectedNotificationKeys.clear();notificationSelectionMode=false;localStorage.setItem('uniserve-notifications:'+currentUser.id,JSON.stringify(preferences));renderNotifications();
}
function staffNotificationItems(db=loadDB()) {
  const appointments=(db.appointments||[]).filter(a=>!a.restricted);
  const todayDate=OfficeCalendar.parts().date;
  const notifications=[];
  (window.importantNotifications||[]).forEach(n=>notifications.push({category:n.kind==='case'?'followups':'requests',title:n.title,detail:n.detail,id:n.id,action:'View update',kind:'important'}));
  (window.approvedAccessNotifications||[]).forEach(r=>notifications.push({category:'requests',title:'Access request approved',detail:r.code+' ? '+(r.scope==='print'?'View and Print':'View'),id:r.id,action:'Open record',kind:'approval'}));
  appointments.forEach(a=>{
    const reference=a.visitId||a.requestReference||a.code||'Appointment';
    const detail=[reference,a.service].filter(Boolean).join(' ? ');
    if(a.status==='Requested'||a.rescheduleRequested||a.calendarReview)notifications.push({category:'requests',title:a.calendarReview?'Appointment needs rescheduling':a.rescheduleRequested?'Schedule change requested':'Appointment awaiting review',detail,id:a.id,action:'Review',kind:'appointment'});
    if(['Requested','Booked'].includes(a.status)&&a.earlierSlotOptIn)notifications.push({category:'waitlist',title:'Earlier appointment requested',detail,id:a.id,action:'Review schedule',kind:'appointment'});
    if(a.status!=='Cancelled')(a.followUpTasks||(a.followUpTask?[a.followUpTask]:[])).filter(t=>!t.completed&&t.dueDate<todayDate).forEach(t=>notifications.push({category:'followups',title:'Follow-up overdue',detail:detail+' · Due '+t.dueDate+(t.ownerName?' · '+t.ownerName:''),id:a.id,action:'View task',kind:'appointment'}));
  });
  (db.transactions||[]).filter(t=>t.caseStatus&&!['Resolved','Closed'].includes(t.caseStatus)).forEach(t=>notifications.push({category:'followups',title:'Case needs follow-up',detail:[t.code||t.id,t.caseStatus].filter(Boolean).join(' ? '),id:t.id,action:'View case',kind:'case'}));
  (db.transactions||[]).filter(t=>t.pickupStatus==='Preparing').forEach(t=>notifications.push({category:'followups',title:'Document needs preparation',detail:t.code||'Service record',id:t.id,action:'View pending',kind:'document'}));
  (db.transactions||[]).filter(t=>!t.restricted&&t.pickupStatus==='Ready').forEach(t=>{
    const format=t.deliveryFormat==='digital'?'Soft copy':t.deliveryFormat==='hard'?'Hard copy':'Format not selected';
    notifications.push({category:'delivery',title:'Document ready',detail:[t.visitId||t.code,format,serviceLabel(db,t.service)].filter(Boolean).join(' ? '),id:'ready-'+String(t.id)+'-'+String(t.pickupUpdatedAt||'ready'),targetId:t.id,action:'View transaction',kind:'delivery'});
  });
  (db.transactions||[]).filter(t=>!t.restricted&&t.deliveryFormat&&t.deliveryFormatUpdatedAt).forEach(t=>{
    const digital=t.deliveryFormat==='digital';
    notifications.push({category:'delivery',title:digital?'Visitor chose soft copy by email':'Visitor chose hard copy at OSS',detail:[t.visitId||t.code,serviceLabel(db,t.service)].filter(Boolean).join(' ? '),id:String(t.id)+'-'+String(t.deliveryFormatUpdatedAt),targetId:t.id,action:'View transaction',kind:'delivery'});
  });
  return notifications;
}
function refreshSidebarNotificationCount() {
  const preferences=notificationPreferences();
  const count=staffNotificationItems().filter(n=>{const p=notificationPreference(n,preferences);return !p.deleted&&!p.archived&&!p.read;}).length;
  const badge=document.querySelector('#sidebarNotifications .notification-bell-count');
  if(badge){badge.textContent=String(count);badge.hidden=count===0;}
  const inbox=document.querySelector('.staff-notification-button');
  const headerBadge=inbox?.querySelector?.('.staff-notification-count');
  if(headerBadge){headerBadge.textContent=count>99?'99+':String(count);headerBadge.hidden=count===0;}
  inbox?.setAttribute?.('aria-label',count?'Notifications, '+count+' unread':'Notifications, no unread updates');
  window.refreshStaffNotificationPopover?.();
}
function renderNotifications() {
  selectedNotificationKeys.clear();
  const db=loadDB();
  const content=document.getElementById('content');
  const tabs=[['all','All'],['requests','Requests'],['waitlist','Waitlist'],['followups','Follow-ups'],['delivery','Document updates']];
  content.innerHTML='<section class="notifications-page" aria-label="Notifications"><div class="notification-tabs" role="tablist" aria-label="Notification categories">'+tabs.map(([key,label],i)=>'<button type="button" class="notification-tab" id="notification-tab-'+key+'" role="tab" aria-selected="'+(i===0)+'" tabindex="'+(i===0?0:-1)+'" aria-controls="notificationTabPanel" data-category="'+key+'" onclick="selectNotificationTab(this)" onkeydown="notificationTabKeydown(event,this)">'+label+'</button>').join('')+'</div><div class="notifications-page-feed" id="notificationTabPanel" role="tabpanel" aria-labelledby="notification-tab-all"></div></section>';
  const notifications=staffNotificationItems(db);
  refreshSidebarNotificationCount();
  const categoryLabels={requests:'Request',waitlist:'Earlier appointment',followups:'Follow-up',delivery:'Document updates'};
  const preferences=notificationPreferences();
  const rows=notifications.map(n=>{
    const key=notificationPreferenceKey(n),pref=notificationPreference(n,preferences);if(pref.deleted)return '';
    const action=n.kind==='important'?'openImportantNotification(this.dataset.id)':n.kind==='approval'?'openApprovedAccessRequest(this.dataset.id)':n.kind==='document'?'openPendingDocuments()':n.kind==='case'?'openTxnDetail(this.dataset.id)':n.kind==='delivery'?'openTxnDetail(this.dataset.targetId)':n.category==='followups'?'openAppointmentFollowUps(this.dataset.id)':'openApptDetail(this.dataset.id,true)';
    return '<article class="notification-entry" data-key="'+escapeHtml(key)+'" data-read="'+!!pref.read+'" data-archived="'+!!pref.archived+'" data-category="'+n.category+'"><label class="notification-select-control"><input class="notification-select" type="checkbox" value="'+escapeHtml(key)+'" aria-label="Select notification: '+escapeHtml(n.title)+'" onchange="updateNotificationSelection(this)"></label><span class="notification-unread-dot" aria-hidden="true"></span><div class="notification-entry-copy"><p>'+escapeHtml(n.title)+'</p><span>'+escapeHtml(n.detail.replace(/ \? /g,' ? '))+'</span><small class="notification-entry-label">'+categoryLabels[n.category]+' &middot; '+(pref.read?'Read':'Unread')+'</small></div><div class="notification-entry-controls"><button type="button" class="notification-entry-action" data-id="'+escapeHtml(String(n.id))+'" data-target-id="'+escapeHtml(String(n.targetId||n.id))+'" onclick="markNotificationOpened(this);'+action+'">'+n.action+'</button><div class="notification-state-actions"><button type="button" data-action="'+(pref.read?'unread':'read')+'" onclick="changeNotificationState(this,this.dataset.action)">Mark '+(pref.read?'unread':'read')+'</button><button type="button" data-action="'+(pref.archived?'restore':'archive')+'" onclick="changeNotificationState(this,this.dataset.action)">'+(pref.archived?'Restore':'Archive')+'</button></div></div></article>';
  }).join('');
  content.querySelector('.notifications-page-feed').innerHTML='<div class="notification-bulk-toolbar"><label class="notification-select-all-label" hidden><input class="notification-select-all" type="checkbox" onchange="toggleAllNotificationSelection(this)"> Select all visible</label><span class="notification-selected-count" hidden>0 selected</span><select class="notification-bulk-action" aria-label="Action for selected notifications" onchange="handleNotificationBulkActionChange(this)" hidden><option value="">Choose action</option><option value="read">Mark read</option><option value="unread">Mark unread</option><option value="archive">Archive</option><option value="restore">Restore</option><option value="delete">Delete</option></select></div><div class="dashboard-notifications-items">'+rows+'</div><p class="notification-empty"'+(rows?' hidden':'')+'>No notifications.</p>';
  content.querySelector('.notification-tabs').insertAdjacentHTML('beforebegin','<div class="notification-status-filter"><label for="notificationStatus">Show</label><select id="notificationStatus" onchange="filterNotificationStatus(this.value)"><option value="all">All active</option><option value="unread">Unread</option><option value="read">Read</option><option value="archived">Archived</option></select></div>');
  content.querySelector('#notificationStatus').value=notificationStatusFilter;
  content.querySelectorAll('.notification-tab').forEach(tab=>{
    const count=notifications.filter(n=>notificationMatchesStatus(notificationPreference(n,preferences))&&(tab.dataset.category==='all'||n.category===tab.dataset.category)).length;
    tab.innerHTML+=' <span class="notification-tab-count">'+count+'</span>';
  });
  content.querySelector('.notification-empty').textContent=notificationStatusFilter==='unread'?'No unread notifications in this category.':notificationStatusFilter==='archived'?'No archived notifications in this category.':notificationStatusFilter==='read'?'No read notifications in this category.':'No active notifications in this category.';

  selectNotificationTab(content.querySelector('[data-category="'+notificationCategoryFilter+'"].notification-tab')||content.querySelector('.notification-tab'));
}
function selectNotificationTab(button) {
  selectedNotificationKeys.clear();
  notificationCategoryFilter=button.dataset.category;
  const page=button.closest('.notifications-page');
  page.querySelectorAll('.notification-select').forEach(input=>input.checked=false);
  const bulkAction=page.querySelector('.notification-bulk-action');if(bulkAction)bulkAction.value='';
  page.querySelectorAll('[role="tab"]').forEach(tab=>{
    const selected=tab===button;
    tab.setAttribute('aria-selected',String(selected));
    tab.tabIndex=selected?0:-1;
  });
  page.querySelector('[role="tabpanel"]').setAttribute('aria-labelledby',button.id);
  page.querySelectorAll('.dashboard-notifications-items > [data-category]').forEach(item=>{
    item.hidden=!notificationMatchesStatus({read:item.dataset.read==='true',archived:item.dataset.archived==='true'})||(button.dataset.category!=='all'&&item.dataset.category!==button.dataset.category);
  });
  const empty=page.querySelector('.notification-empty');
  if(empty)empty.hidden=Array.from(page.querySelectorAll('.notification-entry')).some(item=>!item.hidden);
  syncNotificationSelectionUi();
}
function notificationTabKeydown(event,button) {
  const tabs=Array.from(button.parentElement.querySelectorAll('[role="tab"]'));
  const index=tabs.indexOf(button);
  const next=event.key==='ArrowRight'?(index+1)%tabs.length:event.key==='ArrowLeft'?(index+tabs.length-1)%tabs.length:event.key==='Home'?0:event.key==='End'?tabs.length-1:null;
  if(next===null)return;
  event.preventDefault();
  tabs[next].focus();
  selectNotificationTab(tabs[next]);
}
function queueStatusPill(status) { return statusPill(QUEUE_STATUS_LABEL[status] || status); }
function dueTagHtml(q) { return q.source === 'Appointment' && !isDue(q) ? `<span class="pill pill-info">Due ${fmtTime(q.scheduledAt)}</span>` : ''; }

function renderDashboard() {
  const db=loadDB(), date=OfficeCalendar.parts().date;
  const availability=window.adminDashboardAvailability||{queue:window.adminDashboardQueueAvailable===false?'failed':'ready',appointments:'ready',records:'ready'};
  const queueAvailable=availability.queue==='ready', appointmentsAvailable=availability.appointments==='ready', recordsAvailable=availability.records==='ready';
  const queueMessage='Queue data is unavailable. Open Queue to retry.';
  const visible=db.queues.filter(q=>!q.restricted);
  const waiting=visible.filter(q=>q.status==='Waiting');
  const called=visible.filter(q=>q.status==='Called').length;
  const serving=visible.filter(q=>q.status==='Serving').length;
  const completed=visible.filter(q=>q.status==='Completed'&&q.completedAt&&OfficeCalendar.parts(new Date(q.completedAt)).date===date).length;
  const requests=db.appointments.filter(a=>!a.restricted&&a.status==='Requested').length;
  const changes=db.appointments.filter(a=>!a.restricted&&a.status!=='Cancelled'&&(a.rescheduleRequested||a.calendarReview)).length;
  const unfinished=visible.filter(q=>q.status==='Unfinished').length;
  const pending=db.transactions.filter(t=>!t.restricted&&t.status==='Pending').length;
  const preparingDocuments=db.transactions.filter(t=>!t.restricted&&t.pickupStatus==='Preparing').length;
  const readyDocuments=db.transactions.filter(t=>!t.restricted&&t.pickupStatus==='Ready').length;
  const dates=adminAnalyticsDates(date);
  const txns=db.transactions.filter(t=>!t.restricted&&t.createdAt&&dates.includes(OfficeCalendar.parts(new Date(t.createdAt)).date));
  const hourly=dates.length===1;
  const trend=hourly?{labels:Array.from({length:24},(_,i)=>String(i).padStart(2,'0')+':00'),values:Array.from({length:24},(_,i)=>txns.filter(t=>Number(OfficeCalendar.parts(new Date(t.createdAt)).time.slice(0,2))===i).length)}:{labels:dates.map(d=>d.slice(5)),values:dates.map(d=>txns.filter(t=>OfficeCalendar.parts(new Date(t.createdAt)).date===d).length)};
  const metric=(label,value)=>'<div class="stat-card"><div class="lbl dashboard-metric-label">'+dashboardMetricIcon(label)+label+'</div><div class="val">'+value+'</div></div>';
  document.getElementById('content').innerHTML='<div class="analytics-dashboard staff-overview admin-service-dashboard">'+
    '<section class="dash-section" aria-labelledby="adminLiveHeading"><h3 class="overview-section-title" id="adminLiveHeading">Current overview</h3><div class="stat-grid analytics-metrics">'+
    (availability.queue==='failed'?'<p class="field-hint" role="status">'+queueMessage+'</p>':'')+
    metric('Waiting',queueAvailable?waiting.length:'&mdash;')+
    metric('Called',queueAvailable?called:'&mdash;')+
    metric('Serving',queueAvailable?serving:'&mdash;')+
    metric('Completed today',queueAvailable?completed:'&mdash;')+'</div></section>'+
    '<section class="dash-section" aria-label="Today and open work charts"><div class="dashboard-today-grid">'+
    '<div class="card"><div class="card-head"><div><h3>Queue status</h3><div class="desc">Current queue and visits completed today</div></div></div><div class="card-pad">'+(queueAvailable?dashboardChart([{label:'Waiting',count:waiting.length},{label:'Called',count:called},{label:'Serving',count:serving},{label:'Completed today',count:completed}],'donut','Queue status: waiting '+waiting.length+', called '+called+', serving '+serving+', completed today '+completed):availability.queue==='failed'?emptyChart(queueMessage):'')+'</div></div>'+
    '<div class="card"><div class="card-head"><div><h3>Open work</h3><div class="desc">Current items across all dates</div></div></div><div class="card-pad">'+(appointmentsAvailable||recordsAvailable||queueAvailable?dashboardBarChart([...(appointmentsAvailable?[{label:'Appointment requests',count:requests},{label:'Schedule changes',count:changes}]:[]),...(queueAvailable?[{label:'Unfinished visits',count:unfinished}]:[]),...(recordsAvailable?[{label:'Preparing documents',count:preparingDocuments},{label:'Ready for pickup',count:readyDocuments},{label:'Pending transactions',count:pending}]:[])],'Open work by category'):'')+(availability.appointments==='failed'||availability.records==='failed'?'<p class="field-hint">Some data could not be loaded.</p>':'')+'</div></div></div></section>'+
    '<h3 class="overview-section-title">Activity and performance</h3>'+adminAnalyticsTabs()+'<section class="card admin-activity-card"><div class="card-head"><div><h3>Transaction activity</h3><div class="desc">'+dates[0]+' to '+dates[dates.length-1]+' &middot; '+(hourly?'Hourly':'Daily')+' records</div></div><button type="button" class="analytics-link" onclick="navigate(\'reports\')">Open reports</button></div><div class="card-pad">'+(recordsAvailable?(txns.length?svgLineChart(trend,'Transactions in the selected period'):emptyChart('No transactions recorded in this period.')):(availability.records==='failed'?emptyChart('Transaction data is unavailable.') : ''))+'</div></section>'+(queueAvailable&&recordsAvailable?adminOfficeInsightsHtml(db,dates):'')+(availability.queue==='failed'||availability.records==='failed'||availability.appointments==='failed'?'<button type="button" class="btn btn-ghost btn-sm" onclick="renderDashboard()">Retry unavailable data</button>':'')+'</div>';
  window.adminDashboardTrendObserver?.disconnect();
  const plot=document.querySelector?.('.admin-activity-card .card-pad');
  if(plot&&recordsAvailable&&txns.length){
    let lastWidth=0;
    const resize=()=>{
      if(!plot.isConnected){window.adminDashboardTrendObserver?.disconnect();return;}
      const style=getComputedStyle(plot);
      const width=Math.round(plot.clientWidth-parseFloat(style.paddingLeft)-parseFloat(style.paddingRight));
      if(width<280||width===lastWidth)return;
      lastWidth=width;plot.innerHTML=svgLineChart(trend,'Daily transactions',{width});
    };
    resize();
    if(typeof ResizeObserver!=='undefined'){
      window.adminDashboardTrendObserver=new ResizeObserver(resize);
      window.adminDashboardTrendObserver.observe(plot);
    }
  }
}
let adminQueuePollTimer = null;
let adminServiceClockTimer = null;
function updateAdminServiceClocks() {
  document.querySelectorAll('[data-serving-since]').forEach(el => {
    const started = Number(el.dataset.servingSince);
    if (!Number.isFinite(started)) return;
    const seconds = Math.max(0, Math.floor((Date.now() - started) / 1000));
    el.textContent = `${Math.floor(seconds / 60)}:${String(seconds % 60).padStart(2, '0')}`;
  });
}
function startAdminQueuePolling() {
  stopAdminQueuePolling();
  updateAdminServiceClocks();
  adminServiceClockTimer = setInterval(updateAdminServiceClocks, 1000);
  adminQueuePollTimer = setInterval(() => { if (state_view === 'queue' && !window.UniServeRealtime?.connected && document.visibilityState !== 'hidden') renderQueueDashboard(true); }, 10000);
}
function stopAdminQueuePolling() {
  if (adminQueuePollTimer) { clearInterval(adminQueuePollTimer); adminQueuePollTimer = null; }
  if (adminServiceClockTimer) { clearInterval(adminServiceClockTimer); adminServiceClockTimer = null; }
}
async function manageWalkInIntake(){try{const status=await UniServeUX.request('/walk-in-capacity');openModal('Walk-in intake',`<div class="intake-settings"><div class="intake-summary"><div><span>Normal cutoff</span><strong>${escapeHtml(status.cutoff||'Before closing')}</strong></div><p>Queued visitors can still be served during office hours.</p></div>${status.officeOpen===false?'<p class="field-hint intake-hours-notice">'+escapeHtml(status.officeMessage||status.message)+'. Extra walk-ins override the intake cutoff only. To extend hours today, update Office Availability.</p>':''}<div class="field intake-counter-field"><label for="intakeCounters">Counters serving today</label><input id="intakeCounters" type="number" min="1" max="20" value="${status.counters||1}"></div><div class="field"><label for="intakeMode">Intake today</label><select id="intakeMode" onchange="toggleIntakeTime()"><option value="automatic" ${!status.manualCutoff&&!status.scheduledCutoff&&!status.override?'selected':''}>Use automatic cutoff</option><option value="closed" ${status.manualCutoff?'selected':''}>Close walk-in intake now</option><option value="scheduled" ${status.scheduledCutoff&&!status.manualCutoff?'selected':''}>Schedule cutoff today</option><option value="extra" ${status.override?'selected':''}>Override cutoff until closing</option></select></div><div class="field intake-time-field" id="intakeTimeField" ${status.scheduledCutoff&&!status.manualCutoff?'':'hidden'}><label for="intakeTime">Cutoff time </label><input id="intakeTime" type="time" value="${escapeHtml(status.cutoffTime||'')}"><p class="field-hint">Walk-in intake may close earlier if the queue reaches capacity.</p>${status.closedTime?`<p class="field-hint">Intake closed at ${escapeHtml(status.closedTime)}.</p>`:''}</div></div>`,[{label:'Cancel',cls:'btn-ghost',action:closeModal},{label:'Save changes',cls:'btn-primary',action:async()=>{try{const updated=await UniServeUX.request('/walk-in-capacity/override','POST',{counters:Number(document.getElementById('intakeCounters').value),mode:document.getElementById('intakeMode').value,cutoffTime:document.getElementById('intakeTime').value||null});closeModal();toast(updated.accepting?'Walk-in intake updated. Walk-ins are available.':'Intake settings saved. '+escapeHtml(updated.message||'Walk-in intake remains closed.'),updated.accepting?'ok':'warn');}catch(e){toast(escapeHtml(e.message),'err');}}}]);}catch(e){toast(escapeHtml(e.message),'err');}}
async function reviewRemainingVisits(status){
  try{await loadSharedQueue();const rows=loadDB().queues.filter(q=>status?q.status===status:['Waiting','Called','Serving','Skipped','Unfinished'].includes(q.status));
    openModal('Review remaining visits',`<div class="remaining-visits"><p class="remaining-visits-hint">Review an open visit to finish service, schedule a follow-up, or close the record.</p><div class="flow-review-list">${rows.length?rows.map(q=>`<div class="flow-review-row remaining-visit-row"><span class="remaining-visit-icon" aria-hidden="true">${icon('ticket',18)}</span><div class="remaining-visit-details"><div class="remaining-visit-title"><b>${escapeHtml(queueRef(q))}</b>${queueStatusPill(q.status)}</div><span class="remaining-visit-service">${escapeHtml(serviceQueueLabel(loadDB(),q))}</span>${queueRequirementsBadge(loadDB(),q)}</div><button class="btn btn-ghost btn-sm remaining-visit-action" onclick="openQueueVisitDetail('${q.id}')">Review</button></div>`).join(''):'<p class="remaining-visits-hint">No remaining visits.</p>'}</div><p class="remaining-visits-footnote">Previous-day visits are kept for review.</p></div>`,[]);
  }catch(e){toast(escapeHtml(e.message),'err');}
}
function arrangeFollowUp(id){
  openModal('Arrange another visit','<div class="field"><label for="followUpReturnMode">Return option</label><select id="followUpReturnMode"><option value="walkin">Return as walk-in when ready</option><option value="appointment">Schedule an appointment</option></select></div>'+reasonSelectHtml('followUpReason',['Additional requirements needed','Follow-up consultation','Further case review','Referred to another service','Visitor requested another visit'])+'',[
    {label:'Back',cls:'btn-ghost',action:()=>openQueueVisitDetail(id)},
    {label:'Arrange another visit',cls:'btn-primary',action:async()=>{try{const returnMode=document.getElementById('followUpReturnMode').value;const result=await SharedAppointments.request('/queue/'+encodeURIComponent(id)+'/follow-up','POST',{reason:readSelectedReason('followUpReason'),returnMode});SharedAppointments.cache(result);closeModal();if(returnMode==='appointment'){await navigate('appointments');toast('Details retained. Confirm a new schedule.','ok');}else{await renderQueueDashboard();toast('Visit saved as unfinished. The visitor can return as a walk-in.','ok');}}catch(e){toast(escapeHtml(e.message),'err');}}}
  ]);
  const closeButton=document.getElementById('modalCloseX');if(closeButton)closeButton.hidden=true;
}
function openReturnVisitor() {
  openModal('Return visitor','<p class="field-hint">Enter the visitor’s Visit ID to find their unfinished walk-in return.</p><div class="field"><label for="returnVisitId">Visit ID</label><input id="returnVisitId" type="search" autocomplete="off" placeholder="VIS-123456"></div>',[
    {label:'Cancel',cls:'btn-ghost',action:closeModal},
    {label:'Find visit',cls:'btn-primary',action:async()=>{
      const reference=document.getElementById('returnVisitId').value.trim().toUpperCase();
      if(!reference){toast('Enter a Visit ID.','err');return;}
      try{
        await loadSharedQueue();const q=loadDB().queues.find(row=>String(row.visitId||'').toUpperCase()===reference);
        if(!q){toast('No visit found with that Visit ID.','err');return;}
        if(q.restricted){const caseId=q.pickupTransactionId||q.transactionId||(q.appointmentId?'appointment:'+q.appointmentId:'queue:'+q.id);await requireConfUnlock({id:caseId,code:q.visitId,service:q.serviceKey},async()=>{await loadSharedQueue();const updated=loadDB().queues.find(row=>row.id===q.id);if(updated&&!updated.restricted)confirmReturnVisitor(updated);},'view',false);return;}
        confirmReturnVisitor(q);
      }catch(e){toast(escapeHtml(e.message),'err');}
    }}
  ]);
}
function confirmReturnVisitor(q){
  if(q.status!=='Unfinished'||q.returnPlan!=='walkin'){toast('This visit is not waiting to return as a walk-in. Review its current status or appointment.','err');return;}
  openModal('Return visitor','<p class="field-hint">Confirm this visitor is ready to rejoin the walk-in queue.</p><div class="kv"><span>Visit ID</span><strong>'+escapeHtml(q.visitId)+'</strong></div><div class="kv"><span>Visitor</span><strong>'+escapeHtml(q.name||'Visitor')+'</strong></div><div class="kv"><span>Service</span><strong>'+escapeHtml(q.serviceLabel||'')+'</strong></div>',[
    {label:'Back',cls:'btn-ghost',action:openReturnVisitor},
    {label:'Add to queue',cls:'btn-primary',action:async()=>{try{const result=await SharedAppointments.request('/queue/'+encodeURIComponent(q.id)+'/return-walkin','POST',{});SharedAppointments.cache(result);closeModal();await renderQueueDashboard();toast('Visitor added to the walk-in queue.','ok');}catch(e){toast(escapeHtml(e.message),'err');}}}
  ]);
}
function closeUnservedVisit(id){
  openModal('Close as not served','<div class="field"><label for="unservedReasonChoice">Reason</label><select id="unservedReasonChoice" onchange="document.getElementById(\'unservedOtherField\').hidden=this.value!==\'Other\';if(this.value===\'Other\')document.getElementById(\'unservedReason\').focus()"><option value="">Select a reason</option><option>Visitor left before service</option><option>Visitor did not respond when called</option><option>Visitor requested cancellation</option><option>Incomplete requirements</option><option>Duplicate visit</option><option>Other</option></select></div><div class="field" id="unservedOtherField" hidden><label for="unservedReason">Other reason</label><textarea id="unservedReason" minlength="5" maxlength="500" placeholder="Please specify the reason."></textarea></div>',[
    {label:'Back',cls:'btn-ghost',action:()=>openQueueVisitDetail(id)},
    {label:'Close visit',cls:'btn-danger-o',action:async()=>{try{const choice=document.getElementById('unservedReasonChoice').value;const reason=choice==='Other'?document.getElementById('unservedReason').value.trim():choice;if(!reason||reason.length<5){toast(choice==='Other'?'Enter at least 5 characters for the other reason.':'Select a reason.','err');document.getElementById(choice==='Other'?'unservedReason':'unservedReasonChoice').focus();return;}await UniServeUX.request('/queue/'+id,'PATCH',{status:'Cancelled',closureReason:reason});closeModal();await renderQueueDashboard();toast('Visit closed as not served.','ok');}catch(e){toast(escapeHtml(e.message),'err');}}}
  ]);
}
let lastQueueSnapshot='';
async function renderQueueDashboard(background=false) {
  if (sharedQueueLoading) return;
  sharedQueueLoading = true;
  let queueError = '';
  try { await loadSharedQueue(); }
  catch (_) { queueError = 'Cannot connect to UniServe. Please retry before changing a visit.'; }
  finally { sharedQueueLoading = false; }
  if (state_view !== 'queue' || document.querySelector('.ux-secondary-actions[open], .kebab-menu:not([hidden])')) return;
  if (queueError) {
    document.getElementById('content').innerHTML = '<div class="card card-pad"><p role="alert">Cannot retrieve the current queue. Please retry before changing a visit.</p><button type="button" class="btn btn-primary btn-sm" onclick="renderQueueDashboard()">Retry</button></div>';
    startAdminQueuePolling();
    return;
  }
  const db = loadDB(), stats = queueStats(db), mine = myQueueEntries(db, currentUser.id), waiting = waitingQueueSorted(db), nextUp = stats.next;
  const snapshot=JSON.stringify([stats,mine,waiting,queueError,db.systemSettings?.allowParallelService,db.queues.filter(q=>['Waiting','Called','Serving','Skipped','Unfinished'].includes(q.status)).length]);
  if(background&&(snapshot===lastQueueSnapshot||document.activeElement?.matches('#content input, #content select, #content textarea')||document.querySelector('#activeModal')))return;
  const scrollX=window.scrollX,scrollY=window.scrollY;
  document.getElementById('content').innerHTML = `
    ${queueError ? '<div class="err-box">' + queueError + '<button class="btn btn-ghost btn-sm" onclick="renderQueueDashboard()">Retry</button></div>' : ''}
    <div class="stat-grid">
      <div class="stat-card"><div class="lbl">Currently Waiting</div><div class="val">${stats.waiting}</div></div>
      <div class="stat-card"><div class="lbl">Currently Serving</div><div class="val">${stats.serving}</div></div>
      <div class="stat-card"><div class="lbl">Completed Today</div><div class="val">${stats.completedToday}</div></div>
      <div class="stat-card"><div class="lbl">Average Wait</div><div class="val">${fmtCompactMinutes(stats.avgWaitMin)}</div></div>
    </div>
    ${db.queues.some(q=>q.status==='Skipped')?`<section class="queue-absent" aria-label="Absent visitors"><span class="queue-service-notice-icon" aria-hidden="true">${icon('absent',18)}</span><div class="queue-absent-heading"><h3>Absent visitors</h3><p>When they return, rejoin them at the end of their priority group using their return time.</p></div><div class="queue-absent-list"><button type="button" class="btn btn-ghost queue-absent-action" onclick="reviewRemainingVisits('Skipped')"><span class="queue-absent-label">Review / return</span><span class="queue-absent-number dashboard-attention-count">${db.queues.filter(q=>q.status==='Skipped').length}</span></button></div></section>`:''}
    <div class="admin-queue-layout">
      <div class="card">
        <div class="card-head"><div><h3>My Queue</h3><div class="desc">${escapeHtml(currentUser.fullName)} &mdash; OSS Admin</div></div>
          <div class="toolbar queue-actions"><div class="queue-intake-actions" role="group" aria-label="Walk-in actions"><button type="button" class="btn btn-ghost btn-sm" onclick="openAssistedIntake()">${icon('plus',14)} Assisted walk-in</button><button type="button" class="btn btn-ghost btn-sm" onclick="openReturnVisitor()">${icon('users',14)} Return visitor</button><button type="button" class="btn btn-ghost btn-sm" onclick="manageWalkInIntake()">${icon('calendar',14)} Walk-in intake</button></div><button type="button" class="btn btn-primary btn-sm queue-call-next" onclick="handleCallNext()" ${!nextUp||mine.length>=2 ? 'disabled' : ''}><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M18 8a6 6 0 0 0-12 0c0 7-3 7-3 9h18c0-2-3-2-3-9M10 21h4"/></svg> Call Next</button></div></div>
        <div class="card-pad">
          ${mine.length>=2?'<p class="queue-call-guidance">You have two active visitors. Finish, transfer, or mark one absent before calling another.</p>':''}
          ${mine.length ? mine.map(q => renderMyQueueCard(db, q)).join('') : `<div class="helper-empty" style="padding:30px 10px;">${icon('ticket', 30)}<p>${waiting.length && !nextUp ? 'Everyone waiting is scheduled for a later time.' : "You're not currently serving anyone. Click Call Next to bring up the next visit."}</p></div>`}
          ${nextUp ? `<div class="divider"></div><div class="lbl" style="font-size:.72rem; text-transform:uppercase; letter-spacing:.6px; color:var(--text-soft); font-weight:600; margin-bottom:8px;">Next</div>
            <div class="qd-next-row"><span class="pill pill-gold">${escapeHtml(queueRef(nextUp))}</span><span class="muted" style="font-size:.82rem;">${escapeHtml(nextUp.name || nextUp.visitorType)} &middot; ${escapeHtml(serviceQueueLabel(db, nextUp))} &middot; ${escapeHtml(entryMethodLabel(nextUp))}</span>${nextUp.isSenior ? ' <span class="pill pill-gold">Senior</span>' : ''}${nextUp.isPWD ? ' <span class="pill pill-gold">PWD</span>' : ''}${nextUp.possibleDuplicate ? ' <span class="pill pill-warn">Possible Dup.</span>' : ''}</div>` : ''}
        </div>
      </div>
      <div class="card">
        <div class="card-head"><div><h3>Waiting</h3><div class="desc">${waiting.length} in line &mdash; seniors and PWDs, then scheduled visits by time, then walk-ins</div></div><button type="button" class="queue-sound-toggle" onclick="window.UniServeQueueAlerts?.toggle()" aria-pressed="${!!window.UniServeQueueAlerts?.enabled}" aria-label="Queue sound: ${window.UniServeQueueAlerts?.enabled?'on':'off'}" title="Queue sound: ${window.UniServeQueueAlerts?.enabled?'on':'off'}"><svg viewBox="0 0 24 24" width="19" height="19" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 9v6h4l5 4V5L8 9H4z"/><path class="queue-sound-waves" d="M16 9a4 4 0 0 1 0 6M19 6a8 8 0 0 1 0 12"/><path class="queue-sound-muted" d="m16 9 5 6m0-6-5 6"/></svg></button></div>
        <div class="table-wrap"><table><thead><tr><th>#</th><th>Ticket</th><th>Visitor</th><th>Service</th><th>Requirements</th><th>Entry</th><th class="appointment-action-heading">Actions</th></tr></thead>
          <tbody>${waiting.length ? waiting.map((q, i) => `<tr><td class="row-num">${i + 1}</td>
            <td class="mono">${escapeHtml(queueRef(q))}${q.isSenior ? ' <span class="pill pill-gold">Senior</span>' : ''}${q.isPWD ? ' <span class="pill pill-gold">PWD</span>' : ''}${UniServeUX.previousDay(q) ? ' <span class="pill pill-warn">Previous day</span>' : ''}${q.possibleDuplicate ? ' <span class="pill pill-warn">Dup?</span>' : ''}${q.number ? `<div class="muted" style="font-size:.68rem;">${escapeHtml(q.visitId || '')}</div>` : ''}</td>
            <td>${escapeHtml(q.name || '—')}<div class="muted" style="font-size:.72rem;">${escapeHtml(q.visitorType)}</div></td>
            <td>${escapeHtml(serviceQueueLabel(db, q))}</td>
            <td>${queueRequirementsBadge(db,q)}</td>
            <td>${q.source === 'Appointment' ? (dueTagHtml(q) || `<span class="pill pill-info">Scheduled</span>`) : `<span class="muted" style="font-size:.76rem;">Walk-in</span>`}</td>
            <td class="act-cell appointment-action-cell">${q.restricted?`<button type="button" class="icon-btn kebab-btn" data-queue-id="${escapeHtml(q.id)}" onclick="unlockConfidentialQueue(this.dataset.queueId)" aria-label="Unlock assigned confidential visit" title="Unlock assigned confidential visit">${icon('lock',16)}</button>`:`<button type="button" class="icon-btn kebab-btn" data-queue-id="${escapeHtml(q.id)}" aria-label="Actions for ${escapeHtml(queueRef(q))}" title="Visit actions" aria-haspopup="true" onclick="toggleKebab(event,'queue_'+this.dataset.queueId)">${icon('dots',16)}</button><div class="kebab-menu" id="kebab_queue_${escapeHtml(q.id)}" hidden><button type="button" class="kebab-item" data-queue-id="${escapeHtml(q.id)}" onclick="closeKebabs();openQueueVisitDetail(this.dataset.queueId)">${icon('eye',14)} View details</button><button type="button" class="kebab-item" data-queue-id="${escapeHtml(q.id)}" onclick="closeKebabs();arrangeFollowUp(this.dataset.queueId)">${icon('calendar',14)} Arrange another visit</button><button type="button" class="kebab-item" data-queue-id="${escapeHtml(q.id)}" onclick="closeKebabs();callWaitingVisit(this.dataset.queueId)">${icon('megaphone',14)} Call Now</button><button type="button" class="kebab-item appointment-cancel-item" data-queue-id="${escapeHtml(q.id)}" onclick="closeKebabs();closeUnservedVisit(this.dataset.queueId)">${icon('x',14)} Close as not served</button></div>`}</td>
            </tr>`).join('') : `<tr class="empty-row"><td colspan="7">Queue is empty.</td></tr>`}</tbody></table></div>
      </div>
    </div>`;
  lastQueueSnapshot=snapshot;
  if(background)window.scrollTo(scrollX,scrollY);
  startAdminQueuePolling();
}
const queueRequirementSaving = new Set();
const pickupIdentityDrafts = new Map();
function documentPreparationSelected(id) { return sessionStorage.getItem('uniserve_document_preparation:'+id)==='1'; }
function setDocumentPreparation(input) {
  const id=input.dataset.queueId;
  if(input.checked)sessionStorage.setItem('uniserve_document_preparation:'+id,'1');else sessionStorage.removeItem('uniserve_document_preparation:'+id);
}
function rememberPickupIdentity(select) {
  const id=select.closest('.queue-requirements')?.dataset.queueId;if(!id)return;
  pickupIdentityDrafts.set(id,select.value);
  document.querySelectorAll('.queue-requirements').forEach(host=>{if(host.dataset.queueId===id){const other=host.querySelector('#pickupQueueIdType');if(other&&other!==select)other.value=select.value;}});
}
function queueRequirementState(db,q) {
  if(q.requirementReadiness)return q.requirementReadiness;
  const labels=[...new Set((findService(db,q.serviceKey)?.requirements||[]).map(r=>String(r).trim()).filter(Boolean))];
  const appointment=(db.appointments||[]).find(a=>a.id===q.appointmentId&&(a.serviceKey||a.service)===q.serviceKey);
  const accepted=(appointment?.attachments||[]).filter(f=>f.review?.status==='Accepted'&&f.review.serviceKey===q.serviceKey).map(f=>f.review.requirement);
  const items=labels.map(label=>{const source=accepted.includes(label)?'upload':(q.requirementChecks||[]).some(c=>c.serviceKey===q.serviceKey&&c.requirement===label&&c.checked)?'counter':null;return {label,source,checked:!!source};});
  const checked=items.filter(item=>item.checked).length;
  return {items,checked,required:items.length,ready:checked===items.length};
}
function queueRequirementsBadge(db,q) {
  if(q.restricted)return '<span class="muted">&mdash;</span>';
  const state=queueRequirementState(db,q);
  return '<span class="queue-requirements-table" data-queue-id="'+escapeHtml(q.id)+'">'+readinessPillHtml({status:state.ready?'READY':'INCOMPLETE',label:state.ready?'Requirements complete':'Incomplete requirements'},true)+(state.required?'<small>'+state.checked+' of '+state.required+' checked</small>':'')+'</span>';
}
function syncQueueRequirementControls(id) {
  const db=loadDB(),q=db.queues.find(row=>row.id===id);if(!q)return;
  for(const button of document.querySelectorAll('.queue-complete-action'))if(button.dataset.queueId===id)button.disabled=queueRequirementSaving.has(id)||!queueRequirementState(db,q).ready;
  for(const badge of [...document.querySelectorAll('.queue-requirements-table')])if(badge.dataset.queueId===id)badge.outerHTML=queueRequirementsBadge(db,q);
}
function queueRequirementsHtml(db, q) {
  if(q.restricted)return '';
  const state=queueRequirementState(db,q),editable=q.status==='Serving'&&q.assignedAdminId===currentUser.id,saving=queueRequirementSaving.has(q.id);
  return '<section class="queue-requirements" data-queue-id="'+escapeHtml(q.id)+'" aria-label="Visit requirements"><div class="queue-requirements-head"><h4>Requirements</h4><span>'+state.checked+' of '+state.required+' checked</span></div>'+
    (state.required?state.items.map((item,index)=>{const row='<label class="queue-requirement-row"><input type="checkbox" data-index="'+index+'" data-upload="'+(item.source==='upload')+'" data-service-key="'+escapeHtml(q.serviceKey)+'" data-requirement="'+escapeHtml(item.label)+'" '+(item.checked?'checked ':'')+(!editable||saving||item.source==='upload'||(q.pickupClaimed&&item.checked)?'disabled ':'')+'onchange="saveQueueRequirement(this)"><span>'+escapeHtml(item.label)+(item.source==='upload'?'<small>Accepted upload</small>':'')+'</span></label>';return q.pickupTransactionId&&item.label==='Identity verified'?'<div class="queue-pickup-identity">'+row+(item.checked?'<div class="field"><label for="pickupQueueIdType">ID checked</label><select id="pickupQueueIdType" onchange="rememberPickupIdentity(this)" '+(!editable||saving||q.pickupClaimed?'disabled':'')+'><option value="">Select ID checked</option>'+['Student ID checked','Government-issued ID checked','Authorized representative ID and authorization checked'].map(value=>'<option '+((q.pickupIdentityCheck||pickupIdentityDrafts.get(q.id))===value?'selected':'')+'>'+escapeHtml(value)+'</option>').join('')+'</select></div>':'')+'</div>':row;}).join(''):'<p class="field-hint">No requirements listed for this service.</p>')+
    '<p class="queue-requirement-status field-hint" role="status" aria-live="polite">'+(saving?'Saving...':state.required?(editable?(state.ready?'All requirements checked.':'Check the remaining requirements before completing service.') :['Waiting','Called'].includes(q.status)?'Start service to check the requirements.':'Saved checklist is read only.'):'')+'</p>'+(q.appointmentId?'<p class="field-hint queue-upload-note">Accepted uploads cover the requirements matched during document review. Check any remaining items at the counter.</p>':'')+'</section>';
}
async function saveQueueRequirement(input) {
  const host=input.closest('.queue-requirements'),id=host.dataset.queueId,q=loadDB().queues.find(q=>q.id===id);
  if(!q||queueRequirementSaving.has(id))return;
  const checked=input.checked,index=input.dataset.index,identityCheck=host.querySelector('#pickupQueueIdType')?.value;
  if(input.dataset.requirement==='Document claimed'&&checked&&!identityCheck){input.checked=false;toast(q.pickupIdentityVerified?'Select the ID checked.':'Verify the visitor’s identity first.','err');return;}
  queueRequirementSaving.add(id);syncQueueRequirementControls(id);
  const hosts=()=>[...document.querySelectorAll('.queue-requirements')].filter(el=>el.dataset.queueId===id);
  for(const el of hosts()){el.querySelectorAll('input').forEach(field=>field.disabled=true);el.querySelector('[role="status"]').textContent='Saving...';}
  try {
    const result=await UniServeUX.request('/queue/'+encodeURIComponent(id)+'/requirements','PATCH',{serviceKey:input.dataset.serviceKey,requirement:input.dataset.requirement,checked,identityCheck});
    if(result.queue.pickupClaimed)pickupIdentityDrafts.delete(id);
    SharedAppointments.cache(result);
    queueRequirementSaving.delete(id);
    for(const el of hosts())el.outerHTML=queueRequirementsHtml(loadDB(),result.queue);
    if(identityCheck&&!result.queue.pickupClaimed)for(const el of hosts()){const select=el.querySelector('#pickupQueueIdType');if(select)select.value=identityCheck;}
    for(const el of hosts())el.querySelector('[role="status"]').textContent='Checklist saved.';
    const focus=hosts().find(el=>el.closest('#activeModal'))||hosts()[0];
    focus?.querySelector('input[data-index="'+index+'"]')?.focus({preventScroll:true});
  } catch(error) {
    input.checked=!checked;
    toast(escapeHtml(error.message||'Could not save the checklist. Try again.'),'err');
    for(const el of hosts())el.querySelector('[role="status"]').textContent='Not saved. Please try again.';
  } finally {
    queueRequirementSaving.delete(id);
    const latest=loadDB().queues.find(row=>row.id===id);
    for(const el of hosts())el.querySelectorAll('input').forEach(field=>field.disabled=field.dataset.upload==='true'||!latest||latest.restricted||latest.status!=='Serving'||latest.assignedAdminId!==currentUser.id||(latest.pickupClaimed&&field.checked));
    syncQueueRequirementControls(id);
  }
}
function renderMyQueueCard(db, q) {
  const called = q.status === 'Called', reqCount = visitRequirements(db, q).length, delayed = isServiceDelayed(db, q);
  return `<div class="qd-serving-card"><div class="qd-serving-top">
      <div><div class="qd-serving-number">${escapeHtml(queueRef(q))}${q.isSenior ? ' <span class="pill pill-gold">Senior</span>' : ''}${q.isPWD ? ' <span class="pill pill-gold">PWD</span>' : ''}${q.possibleDuplicate ? ' <span class="pill pill-warn">Dup?</span>' : ''}</div>
        <div class="muted" style="font-size:.8rem;">${escapeHtml(q.name || q.visitorType)} &middot; ${escapeHtml(serviceQueueLabel(db, q))} &middot; ${escapeHtml(entryMethodLabel(q))}</div>
        <div class="muted mono" style="font-size:.7rem; margin-top:2px;">${q.number ? escapeHtml(q.visitId || '') : (q.scheduledAt ? 'Scheduled ' + fmtTime(q.scheduledAt) : '')}${reqCount ? ` &middot; ${reqCount} requirement(s)` : ''}</div>
        </div>
      <div class="qd-serving-status">${delayed ? `<span class="pill delay-pill">Delayed</span>` : (called ? `<span class="pill pill-warn">Called &mdash; awaiting arrival</span>` : `<span class="pill pill-ok">Processing</span>`)}
        ${!called && q.servingAt ? `<div class="qd-service-clock" data-serving-since="${new Date(q.servingAt).getTime()}" aria-label="Service time elapsed">0:00</div>` : ''}</div>
    </div>
    ${queueRequirementsHtml(db,q)}
    ${!called&&!q.pickupTransactionId&&!q.restricted?`<div class="queue-preparation-option"><label class="queue-requirement-row"><input type="checkbox" data-queue-id="${escapeHtml(q.id)}" onchange="setDocumentPreparation(this)" ${documentPreparationSelected(q.id)?'checked':''}><span>Prepare document for delivery</span></label></div>`:''}
    <div class="qd-serving-actions">
      <button class="btn btn-ghost btn-sm" onclick="openQueueVisitDetail('${q.id}')">View visit</button>
      ${called ? `<button class="btn btn-primary btn-sm" onclick="handleBeginServing('${q.id}')">Start service</button>
        <div class="qd-more-actions"><div class="qd-secondary-actions" aria-label="Other visit actions"><button class="btn btn-ghost btn-sm" onclick="handleRecall('${q.id}')">Recall</button><button class="btn btn-ghost btn-sm" onclick="handleSkip('${q.id}')">Mark absent</button><button class="btn btn-ghost btn-sm" onclick="openTransferModal('${q.id}')">Transfer</button><button class="btn btn-danger-o btn-sm" onclick="adminCancelQueue('${q.id}')">Cancel visit</button></div></div>`
      : `<button class="btn btn-primary btn-sm queue-complete-action" data-queue-id="${escapeHtml(q.id)}" ${!queueRequirementState(db,q).ready||queueRequirementSaving.has(q.id)?'disabled':''} onclick="handleCompleteQueue('${q.id}')">Complete service</button>
        <div class="qd-more-actions"><div class="qd-secondary-actions" aria-label="Other visit actions"><button class="btn btn-ghost btn-sm" onclick="openTransferModal('${q.id}')">Transfer</button></div></div>`}
    </div></div>`;
}
async function handleCallNext(){try{const result=await UniServeUX.request('/queue/call-next','POST',{});await renderQueueDashboard();toast('Visitor called.','ok');}catch(e){toast(escapeHtml(e.message),'err');}}
async function callWaitingVisit(id){try{await UniServeUX.request('/queue/'+encodeURIComponent(id),'PATCH',{status:'Called'});closeModal();await renderQueueDashboard();toast('Visitor called.','ok');}catch(e){toast(escapeHtml(e.message),'err');}}
async function handleBeginServing(id){try{await UniServeUX.request('/queue/'+id,'PATCH',{status:'Serving'});await renderQueueDashboard();toast('Service started.','ok');}catch(e){toast(escapeHtml(e.message),'err');}}
async function handleSkip(id){try{await UniServeUX.request('/queue/'+id,'PATCH',{status:'Skipped'});await renderQueueDashboard();}catch(e){toast(escapeHtml(e.message),'err');}}
async function handleRecall(id) { const q=loadDB().queues.find(q=>q.id===id);if(!q)return;try{await UniServeUX.request('/queue/'+id,'PATCH',{status:'Called',recallCount:(q.recallCount||0)+1});await renderQueueDashboard();toast('Recalled on the public display.','ok');}catch(e){toast(escapeHtml(e.message),'err');} }
async function adminCancelQueue(id){if(!await UniServeUX.confirm('Cancel visit','Cancel this visit and its pending reminders?','Cancel visit'))return;try{await UniServeUX.request('/queue/'+id,'PATCH',{status:'Cancelled'});await renderQueueDashboard();toast('Visit cancelled.','ok');}catch(e){toast(escapeHtml(e.message),'err');}}
function openTransferModal(id) {
  const db = loadDB(), q = db.queues.find(x => x.id === id);
  if (!q) return;
  openModal(`Transfer ${escapeHtml(queueRef(q))}`, `<p class="field-hint" style="margin-bottom:12px;">Move this visit back into the queue under a different OSS service. The Visit ID and uploaded requirements stay with it.</p>
    <div class="field"><label>New Service</label><select id="mTransferSvc">${db.services.map(s => `<option value="${s.key}" ${s.key === q.serviceKey ? 'selected' : ''}>${s.label}</option>`).join('')}</select></div>`,
    [{ label: 'Cancel', cls: 'btn-ghost', action: closeModal },
     { label: 'Transfer', cls: 'btn-primary', action: async () => {try{await UniServeUX.request('/queue/'+id,'PATCH',{status:'Waiting',serviceKey:document.getElementById('mTransferSvc').value,transferredAt:new Date().toISOString()});closeModal();await renderQueueDashboard();toast('Visit transferred.','ok');}catch(e){toast(escapeHtml(e.message),'err');}} }]);
}
function openQueueVisitDetail(id) {
  const db = loadDB(), q = db.queues.find(x => x.id === id);
  if (!q) { toast('Visit not found.', 'err'); return; }
  const linkedAppt = q.appointmentId ? db.appointments.find(a => a.id === q.appointmentId) : null;
  const reqs = visitRequirements(db, q), mine = q.assignedAdminId === currentUser.id;
  const txn = q.transactionId ? db.transactions.find(t => t.id === q.transactionId) : null;
  const buttons = [];
  if(['Called','Serving','Skipped','Unfinished'].includes(q.status)&&(!['Called','Serving'].includes(q.status)||mine))buttons.push({label:'Arrange another visit',cls:'btn-ghost',action:()=>arrangeFollowUp(q.id)});
  if(q.status==='Unfinished') {
    buttons.push({label:'Resume today',cls:'btn-primary',action:async()=>{try{await UniServeUX.request('/queue/'+q.id,'PATCH',{status:'Waiting'});closeModal();await renderQueueDashboard();toast('Visitor returned to the queue.','ok');}catch(e){toast(escapeHtml(e.message),'err');}}});
    buttons.push({label:'Close as not served',cls:'btn-danger-o',action:()=>closeUnservedVisit(q.id)});
  }
  if (q.status === 'Skipped') buttons.push({label:'Return to queue',cls:'btn-primary',action:async()=>{try{await UniServeUX.request('/queue/'+q.id,'PATCH',{status:'Waiting'});closeModal();await renderQueueDashboard();toast('Visitor returned to queue.','ok');}catch(e){toast(escapeHtml(e.message),'err');}}});
  if (q.status === 'Called' && mine) buttons.push({ label: 'Start service', cls: 'btn-primary', action: () => { closeModal(); handleBeginServing(q.id); } });
  else if (q.status === 'Serving' && mine) buttons.push({ label: 'Complete service', cls: 'btn-primary queue-complete-action', action: () => handleCompleteQueue(q.id) });
  if(['Called','Serving','Skipped'].includes(q.status)&&(!['Called','Serving'].includes(q.status)||mine))buttons.push({label:'Close as not served',cls:'btn-danger-o',action:()=>closeUnservedVisit(q.id)});

  openModal(`Visit &mdash; ${escapeHtml(q.visitId || q.number)}`, `
    <div class="record-detail-clean"><div class="staff-record-context"><strong>${escapeHtml(q.name || 'Visitor')}</strong><span class="mono">${escapeHtml(q.visitId || q.number || q.id)}</span><span>${queueStatusPill(q.status)}</span></div>
    ${q.possibleDuplicate ? `<div class="dup-warn">${icon('alert', 13)} Flagged by the visitor portal as a possible duplicate active visit for this ID number or Gmail and service. Review before proceeding if unsure.</div>` : ''}
    ${isServiceDelayed(db, q) ? `<div class="alert-banner danger"><b>${icon('alert', 13)} Service Delay Alert</b>This visit has been in service noticeably longer than usual for this service. Informational only.</div>` : ''}

    ${(q.caseStatus||txn?.caseStatus)?`<div class="kv"><span>Case status</span><span>${escapeHtml(q.caseStatus||txn.caseStatus)}</span></div>`:''}<section class="staff-detail-section"><h4>Visitor details</h4>
    ${q.number ? `<div class="kv"><span>Queue Number</span><span><span class="pill pill-gold">${escapeHtml(q.number)}</span></span></div>` : ''}
    <div class="kv"><span>Type</span><span>${escapeHtml(q.guestClass ? `${q.visitorType} (${q.guestClass})` : q.visitorType)}</span></div>
    ${q.idNumber ? `<div class="kv"><span>${q.idType ? escapeHtml(q.idType) : 'ID Number'}</span><span>${escapeHtml(q.idNumber)}</span></div>` : (q.idType ? `<div class="kv"><span>ID Type</span><span>${escapeHtml(q.idType)}</span></div>` : '')}
    ${q.contact ? `<div class="kv"><span>Contact</span><span>${escapeHtml(q.contact)}</span></div>` : ''}
    ${q.email ? `<div class="kv"><span>Gmail</span><span>${escapeHtml(q.email)}</span></div>` : ''}
    </section><section class="staff-detail-section"><h4>Service details</h4><div class="kv"><span>Service</span><span>${escapeHtml(serviceQueueLabel(db, q))}</span></div>${q.pickupTransactionId?`<div class="kv"><span>Original visit</span><span>${escapeHtml(q.pickupOfVisitId)} <button type="button" class="btn btn-ghost btn-sm" data-pickup-record="${escapeHtml(q.pickupTransactionId)}" onclick="openPickupTransaction(this.dataset.pickupRecord)">Open record</button></span></div>`:''}
    <div class="kv"><span>Entry Method</span><span>${q.source === 'Appointment' ? 'Scheduled Appointment' : 'Walk-In'}</span></div>
    ${q.scheduledAt ? `<div class="kv"><span>Scheduled For</span><span>${fmtDateTime(q.scheduledAt)} ${dueTagHtml(q)}</span></div>` : ''}

    ${q.isSenior ? `<div class="kv"><span>Priority</span><span><span class="pill pill-gold">Senior Citizen</span></span></div>` : ''}
    ${q.isPWD ? '<div class="kv"><span>Priority</span><span><span class="pill pill-gold">Person with disability</span></span></div>' : ''}
    ${linkedAppt ? `<div class="kv"><span>Appointment</span><span>${escapeHtml(linkedAppt.code)}</span></div>` : ''}
    ${linkedAppt && linkedAppt.arrivalStatus ? `<div class="kv"><span>Arrival</span><span>${arrivalStatusPill(linkedAppt)}</span></div>` : ''}
    ${q.assignedAdminName ? `<div class="kv"><span>OSS Admin</span><span>${escapeHtml(q.assignedAdminName)}</span></div>` : ''}
    ${txn ? `<div class="kv"><span>Transaction</span><span class="mono">${escapeHtml(txn.code)}</span></div>` : ''}
    </section>${queueRequirementsHtml(db,q)}<section class="staff-detail-section"><h4>Documents</h4>
    <div class="field"><label>Uploaded Requirements</label>${attachListHtml(reqs, q.source === 'Appointment' ? 'No files uploaded with this appointment.' : 'No files uploaded &mdash; walk-in visitors bring physical documents to the counter.')}</div>
    </section><section class="staff-detail-section record-history"><h4>History</h4>
    ${feedbackReadoutHtml(q)}
    ${timelineBlockHtml(q, linkedAppt)}
    ${typeof flowServiceHistory==='function'?flowServiceHistory(q.serviceHistory):''}
    </section></div>`, buttons);
  const complete=document.querySelector("#activeModal .queue-complete-action");if(complete){complete.dataset.queueId=q.id;syncQueueRequirementControls(q.id);}
}

let apptFilter = 'all';
let appointmentView = 'list';
let visitorMonth = '';
let visitorDay = '';
function appointmentViewSwitchHtml() {
  const listIcon = '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" aria-hidden="true"><path d="M8 6h12M8 12h12M8 18h12M4 6h.01M4 12h.01M4 18h.01"/></svg>';
  const calendarIcon = '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" aria-hidden="true"><rect x="3" y="5" width="18" height="16" rx="2"/><path d="M16 3v4M8 3v4M3 11h18M8 15h2M14 15h2"/></svg>';
  return `<div class="schedule-view-switch" role="group" aria-label="Schedule view">${[['list', 'List view', listIcon], ['calendar', 'Calendar view', calendarIcon]].map(([view, label, svg]) => `<button type="button" class="btn btn-ghost" title="${label}" aria-label="${label}" aria-pressed="${appointmentView === view}" onclick="setAppointmentView('${view}')">${svg}</button>`).join('')}</div>`;
}
function visitorTimeSort(a, b) {
  return String(UniServeUX.appointmentTime(a.time) || '99:99').localeCompare(String(UniServeUX.appointmentTime(b.time) || '99:99'));
}
function setAppointmentView(view) {
  appointmentView = view; renderAppointments(true);
}
function moveVisitorMonth(delta) {
  const date = new Date(visitorMonth + '-01T12:00:00Z'); date.setUTCMonth(date.getUTCMonth() + delta);
  visitorMonth = date.toISOString().slice(0, 7); visitorDay = visitorMonth + '-01'; renderVisitorCalendar();
}
function renderVisitorCalendar() {
  const host = document.getElementById('visitorSchedule'); if (!host) return;
  const now = OfficeCalendar.parts().date;
  visitorMonth = visitorMonth || now.slice(0, 7); visitorDay = visitorDay || now;
  const first = new Date(visitorMonth + '-01T12:00:00Z');
  const count = new Date(first.getUTCFullYear(), first.getUTCMonth() + 1, 0).getUTCDate();
  const records = loadDB().appointments.filter(a => !a.restricted && a.date && ['Requested', 'Booked', 'Scheduled', 'Checked-in', 'Completed', 'Unfinished', 'No-show'].includes(a.status));
  const rows = records.filter(a => a.date === visitorDay).sort(visitorTimeSort);
  host.innerHTML = `<div class="visitor-schedule-toolbar"><div><h3>${first.toLocaleDateString('en-PH', {month:'long', year:'numeric', timeZone:'UTC'})}</h3><p class="muted">Select a date to see visitors. Requests are awaiting approval.</p></div><div class="toolbar calendar-month-controls"><button type="button" class="btn btn-ghost btn-sm" title="Previous month" aria-label="Previous month" onclick="moveVisitorMonth(-1)"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m14 6-6 6 6 6"/></svg></button><button class="btn btn-ghost btn-sm" onclick="visitorMonth='';visitorDay='';renderVisitorCalendar()">Today</button><button class="btn btn-ghost btn-sm" aria-label="Next month" onclick="moveVisitorMonth(1)"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m10 6 6 6-6 6"/></svg></button>${appointmentViewSwitchHtml()}</div></div><div class="visitor-schedule-layout"><div class="calendar-grid visitor-calendar">${['Sun','Mon','Tue','Wed','Thu','Fri','Sat'].map(d => `<span class="calendar-heading">${d}</span>`).join('')}${'<span class="calendar-empty"></span>'.repeat(first.getUTCDay())}${Array.from({length:count}, (_, i) => {
    const date = visitorMonth + '-' + String(i + 1).padStart(2, '0'), visits = records.filter(a => a.date === date);
    const pending = visits.filter(a => a.status === 'Requested').length;
    return `<button type="button" class="calendar-day visitor-calendar-day ${date === now ? 'cal-today' : ''} ${date === visitorDay ? 'visitor-day-selected' : ''}" aria-pressed="${date === visitorDay}" aria-label="${date}, ${visits.length} visits, ${pending} requests" onclick="visitorDay='${date}';renderVisitorCalendar()"><span class="calendar-day-number">${i + 1}</span>${visits.length ? `<span class="visitor-day-count">${visits.length} visit${visits.length === 1 ? '' : 's'}</span>${pending ? `<small>${pending} requested</small>` : ''}` : ''}</button>`;
  }).join('')}</div><section class="visitor-day-agenda" aria-live="polite"><h3>${new Date(visitorDay + 'T12:00:00Z').toLocaleDateString('en-PH', {weekday:'long', month:'long', day:'numeric', year:'numeric', timeZone:'UTC'})}</h3><p class="muted">${rows.length} scheduled visit${rows.length === 1 ? '' : 's'}</p>${rows.length ? rows.map(arrivalVisitorHtml).join('') : '<p class="arrival-empty">No visitors scheduled for this date.</p>'}</section></div>`;
}
let arrivalLookupQuery = '';
function renderAppointments(keep) {
  const db0 = loadDB(), prev = keep ? (document.getElementById('apptSearch')?.value || '') : '';
  const approvalDate=keep?(document.getElementById('approvalDate')?.value||''):'';
  const previousArrival=keep?(document.getElementById('arrivalVisitId')?.value||''):'';
  const affectedBookings=db0.appointments.filter(a=>!a.restricted&&['Requested','Booked'].includes(a.status)&&(a.calendarReview||UniServeUX.conflict(a)));
  const arrivalFocused=document.activeElement?.id==='arrivalVisitId';
  if (sweepNoShows(db0)) saveDB(db0);
  if (!keep) {apptFilter = staffViewMemory.appointments?.apptFilter || 'all';arrivalLookupQuery='';}
  document.getElementById('content').innerHTML = `
    ${affectedBookings.length?'<section class="staff-scheduling-notice" aria-label="Affected appointments"><div><strong>'+affectedBookings.length+' appointment(s) need schedule review</strong><p>Calendar changes may affect existing bookings. Confirm a new schedule with each visitor.</p></div><button type="button" class="btn btn-ghost btn-sm" onclick="showAppointmentReviewFilter(\'Needs rescheduling\')">Review bookings</button></section>':''}
    <section class="card arrival-checkin" aria-labelledby="arrivalLookupTitle">
      <div class="arrival-toolbar"><div class="arrival-heading"><span class="arrival-heading-icon" aria-hidden="true">${icon('checkin', 19)}</span><div><h3 id="arrivalLookupTitle">Check in today</h3><p>Find a scheduled visitor and confirm their arrival.</p></div></div>
        <form class="arrival-lookup" onsubmit="event.preventDefault();findArrivalVisitor(this)">
          <span class="arrival-search-icon" aria-hidden="true">${icon('search', 16)}</span>
          <input id="arrivalVisitId" type="search" aria-label="Find visitor by Visit ID or name" placeholder="Visit ID or name" value="${escapeHtml(previousArrival)}" autocomplete="off" oninput="arrivalLookupQuery=this.value.trim().toLowerCase();renderTodayArrivals()">
          <button type="submit" class="btn btn-ghost">Search</button>
        </form>
      </div>
      <div id="todayArrivalsList" class="arrival-list" aria-live="polite"></div>
    </section>
    <div class="card scheduled-visits-card">
      <div class="card-head scheduled-visits-head"><div class="scheduled-visits-title"><h3>Scheduled Visits</h3><div class="desc">Choose a date to see requests for that day.</div></div>${appointmentView === 'list' ? `<div class="scheduled-approval-controls"><div class="approval-date-control"><label for="approvalDate">Approve requests <span>Choose a date</span></label><div class="approval-date-field"><input type="date" id="approvalDate" value="${escapeHtml(approvalDate)}" onchange="setApprovalDate(this.value)"></div></div><button type="button" class="btn btn-primary btn-sm scheduled-approve-button" aria-label="Approve selected appointment requests" onclick="bulkApproveAppointments()">Approve</button></div>` : ''}</div>
      <div id="visitorSchedule" class="card-pad" ${appointmentView === 'calendar' ? '' : 'hidden'}></div>
      <div ${appointmentView === 'list' ? '' : 'hidden'}>
      ${approvalDate&&apptFilter==='Requested'?'<p class="field-hint">Automatic times are estimates and may change when requests are approved or availability changes.</p>':''}
      <div class="filter-bar">${dateRangeHtml('appt')}${appointmentViewSwitchHtml()}<div class="search-box">${icon('search', 15)}<input id="apptSearch" placeholder="Name, code or visit ID" value="${escapeHtml(prev)}" oninput="renderApptTable()"></div></div>
      <div class="subnav tab-row">${['all', 'Requested', 'Booked', 'Needs rescheduling', 'Checked-in', 'Completed', 'Unfinished', 'No-show', 'Cancelled'].map(f => `<button class="${apptFilter === f ? 'active' : ''}" onclick="setApptFilter('${f}',this)">${f === 'all' ? 'All' : f === 'Needs rescheduling' ? 'Reschedule' : f}</button>`).join('')}</div>
      <div class="table-wrap"><table><thead><tr><th class="appointment-select-cell"><input type="checkbox" id="selectAllAppointments" aria-label="Select all eligible requests shown" title="Select all eligible requests shown" onchange="selectAllAppointments(this.checked)" hidden></th><th>Visit ID</th><th>Requestor</th><th>Service</th><th>Date</th><th>Time</th><th>Requirements</th><th>Visit status</th><th>Arrival</th><th class="appointment-action-heading">Actions</th></tr></thead><tbody id="apptBody"></tbody></table></div>
      </div>
    </div>`;
  organizeStaffToolbar('apptSearch');
  window.requestAnimationFrame(()=>alignApprovalDateWithToolbar());
  renderTodayArrivals();
  renderApptTable();
  if (appointmentView === 'calendar') renderVisitorCalendar();
  if(arrivalFocused)document.getElementById('arrivalVisitId').focus();
}
function alignApprovalDateWithToolbar(){
  const card=document.querySelector('.scheduled-visits-card'),head=card?.querySelector('.scheduled-visits-head'),controls=head?.querySelector('.scheduled-approval-controls'),title=head?.querySelector('.scheduled-visits-title'),divider=card?.querySelector('.filter-bar .date-range .dr-actions');
  if(!head||!controls||!title||!divider)return;
  head.classList.remove('approval-aligned');
  const headRect=head.getBoundingClientRect(),titleRect=title.getBoundingClientRect(),dividerRect=divider.getBoundingClientRect();
  const left=dividerRect.left-headRect.left,available=headRect.right-dividerRect.left-8;
  if(dividerRect.left>=titleRect.right+12&&available>=controls.offsetWidth){head.style.setProperty('--approval-control-left',`${left}px`);head.classList.add('approval-aligned');}
}
window.addEventListener('resize',()=>window.requestAnimationFrame(alignApprovalDateWithToolbar));
function arrivalVisitorHtml(r, options = {}) {
  const canCheckIn=r.shared&&r.status==='Booked'&&r.date===today()&&OfficeCalendar.status().open&&!UniServeUX.conflict(r);
  const note=r.status==='Booked'?(r.date!==today()?'Check in on the appointment day.':!OfficeCalendar.status().open?'Check-in is available during office hours.':UniServeUX.conflict(r)?'This appointment needs rescheduling.':'Confirm the visitor has arrived before checking in.'):r.status==='Requested'?'Staff approval is required before check-in.':r.status==='Checked-in'?'Already checked in.':'Check-in is unavailable for this visit.';
  return '<article class="arrival-visitor"><div class="arrival-visitor-details"><strong>'+escapeHtml(r.name)+'</strong><span class="mono">'+escapeHtml(r.visitId||r.code||r.id)+'</span><span>'+escapeHtml(r.service||'')+'</span><span>'+escapeHtml(r.date===today()?(r.time?UniServeUX.timeLabel(r.time):'Time not set'):(r.date||'Not scheduled')+' · '+(r.time?UniServeUX.timeLabel(r.time):'Time not set'))+'</span>'+(!canCheckIn?'<small>'+escapeHtml(note)+'</small>':'')+'</div><div class="arrival-visitor-actions">'+(!canCheckIn || options.readOnly?statusPill(r.status):'')+(options.readOnly?'':'<button type="button" class="btn '+(canCheckIn?'btn-primary':'btn-ghost')+'" data-arrival-id="'+escapeHtml(r.id)+'" onclick="openApptDetail(this.dataset.arrivalId'+(canCheckIn?'':',false,true')+')">'+(canCheckIn?'Check in':'Details')+'</button>')+'</div></article>';
}
function renderTodayArrivals() {
  const container=document.getElementById('todayArrivalsList');if(!container)return;
  const query=(document.getElementById('arrivalVisitId')?.value||'').trim().toLowerCase();
  if(query){renderArrivalMatches(query,container);return;}
  const rows=loadDB().appointments.filter(r=>!r.restricted&&r.date===today()&&r.status==='Booked').sort((a,b)=>String(a.time||'').localeCompare(String(b.time||'')));
  container.innerHTML=rows.length?rows.map(arrivalVisitorHtml).join(''):'<p class="arrival-empty">No visitors awaiting check-in today.</p>';
}
function renderArrivalMatches(query,results) {
    const records=loadDB().appointments.filter(r=>!r.restricted);
    const exact=records.filter(r=>[r.visitId,r.code,r.id].some(value=>String(value||'').toLowerCase()===query));
    const matches=exact.length?exact:records.filter(r=>String(r.name||'').toLowerCase().includes(query));
    results.innerHTML=matches.length?matches.slice(0,10).map(arrivalVisitorHtml).join('')+(matches.length>10?'<p class="arrival-empty">More than 10 matches. Enter the full Visit ID or a more specific name.</p>':''):'<p class="arrival-empty">No matching visitor found. Check the Visit ID on their ticket or search by name.</p>';
}
let arrivalLookupVersion=0;
async function findArrivalVisitor(form) {
  const query=document.getElementById('arrivalVisitId').value.trim().toLowerCase();
  const version=++arrivalLookupVersion,button=form.querySelector('button[type="submit"]'),results=document.getElementById('todayArrivalsList');
  button.disabled=true;results.textContent='Finding visitor...';
  try {
    SharedAppointments.cache(await SharedAppointments.request('/appointments'));
    if(version!==arrivalLookupVersion||!results.isConnected)return;
    arrivalLookupQuery=query;
    renderTodayArrivals();renderApptTable();
  } catch(error) {if(version===arrivalLookupVersion&&results.isConnected)results.textContent=error.message||'Could not find the visitor. Please try again.';}
  finally {if(button.isConnected)button.disabled=false;}
}
function resetStaffTableFilters(kind) {
 if(kind==='appt'){if(staffViewMemory.appointments)staffViewMemory.appointments.apptFilter='all';apptFilter='all';RANGES.appt={from:'',to:''};renderAppointments(false);}
 if(kind==='log'){RANGES.log={from:'',to:''};renderVisitorLogbook(false);}
 if(kind==='txn'){txnFilter='all';txnServiceFilter=undefined;RANGES.txn={from:'',to:''};renderTxnCard(false);}
}
function showAppointmentReviewFilter(filter) {
 apptFilter=filter;RANGES.appt={from:'',to:''};
 const search=document.getElementById('apptSearch');if(search)search.value='';
 renderAppointments(true);
}
function setApptFilter(f, el) { apptFilter = f; document.querySelectorAll('.subnav button').forEach(b => b.classList.remove('active')); el.classList.add('active'); renderApptTable(); }
function setApprovalDate(date){
  if(date){
    apptFilter='Requested';RANGES.appt={from:'',to:''};
    const search=document.getElementById('apptSearch');if(search)search.value='';
    renderAppointments(true);
  }else renderApptTable();
}
function renderApptTable() {
  const body=document.getElementById('apptBody');
  if(!body)return;
  const db = loadDB(), q = (document.getElementById('apptSearch')?.value || '').toLowerCase();
  const approvalDate=document.getElementById('approvalDate')?.value||'';
  const approvalSelectionEnabled=!!approvalDate&&apptFilter==='Requested';
  const selectAll=document.getElementById('selectAllAppointments');
  if(selectAll)selectAll.hidden=!approvalSelectionEnabled;
  let rows = [...db.appointments].sort((a,b)=>apptFilter==='Requested'?(new Date(a.createdAt).getTime()||0)-(new Date(b.createdAt).getTime()||0):(new Date(b.createdAt).getTime()||0)-(new Date(a.createdAt).getTime()||0));
  if (apptFilter !== 'all') rows = rows.filter(r => apptFilter === 'Needs rescheduling' ? !!(UniServeUX.conflict(r)||r.rescheduleRequested||r.calendarReview) : r.status === apptFilter);
  if (apptFilter === 'Requested' && approvalDate) rows = rows.filter(r => r.date === approvalDate);
  rows = rows.filter(r => inRange(r.date ? new Date(r.date + 'T00:00:00') : r.createdAt, RANGES.appt));
  if (q) rows = rows.filter(r => r.name.toLowerCase().includes(q) || r.code.toLowerCase().includes(q) || (r.visitId || '').toLowerCase().includes(q));
  body.innerHTML = rows.length ? rows.map((r, i) => {
    const linkedQ = r.queueId ? db.queues.find(x => x.id === r.queueId) : null;
    const readiness=appointmentReadiness(db,r);
    const attentionClass=r.restricted?'':r.status==='Requested'?'appointment-awaiting-review':r.status==='Booked'&&readiness.status!=='READY'?'appointment-requirements-attention':'';
    return `<tr${attentionClass ? ' class="'+attentionClass+'"' : ''}><td class="row-num appointment-select-cell">${approvalSelectionEnabled&&r.shared&&!r.restricted&&r.status==='Requested'&&r.date===approvalDate?`<input type="checkbox" class="bulk-appointment" data-id="${escapeHtml(r.id)}" data-revision="${Number(r.revision)}" data-date="${escapeHtml(r.date)}" aria-label="Select appointment ${escapeHtml(r.code)}" onchange="syncAppointmentSelection()">`:i+1}</td>
    <td class="mono">${escapeHtml(r.visitId || '—')}${r.isSenior ? ' <span class="pill pill-gold">Senior</span>' : ''}${r.isPWD ? ' <span class="pill pill-gold">PWD</span>' : ''}${r.possibleDuplicate ? ' <span class="pill pill-warn">Dup?</span>' : ''}<div class="muted" style="font-size:.68rem;">${escapeHtml(r.code)}</div></td>
    <td>${r.restricted?'&mdash;':`${escapeHtml(r.name)}<div class="muted" style="font-size:.72rem;">${escapeHtml(r.email || '')}</div>`}</td>
    <td>${escapeHtml(r.service)}</td><td class="mono">${r.date ? r.date : '<span class="muted" style="font-size:.76rem;">Not set</span>'}</td><td class="mono">${r.time ? escapeHtml(UniServeUX.timeLabel(r.time)) : '&mdash;'}${approvalSelectionEnabled&&r.shared&&!r.restricted&&r.status==='Requested'?`<div class="field-hint" data-approval-preview="${escapeHtml(r.id)}">Checking automatic time...</div>`:''}</td>
    <td>${r.restricted?'&mdash;':readinessPillHtml(readiness, true)}</td>
    <td><div class="appointment-status-list">${r.status==='Requested'&&(UniServeUX.conflict(r)||r.rescheduleRequested||r.calendarReview)?'':statusPill(r.status)} ${r.earlierSlotOptIn?'<span class="appointment-status-note">Earlier slot requested</span>':''} ${UniServeUX.conflict(r)||r.rescheduleRequested||r.calendarReview ? '<span class="pill pill-warn">Needs rescheduling</span>' : ''}</div></td><td>${arrivalStatusPill(r,true)||'&mdash;'}</td>
    <td class="act-cell appointment-action-cell">${appointmentActionsHtml(r)}</td></tr>`;
  }).join('') : `<tr class="empty-row"><td colspan="10">${db.appointments.length?'No appointments match these filters.':'No appointments yet.'}</td></tr>`;
  syncAppointmentSelection();
  if(approvalSelectionEnabled)previewApprovalTimes(approvalDate);
}
async function previewApprovalTimes(date){
  const cells=[...document.querySelectorAll('[data-approval-preview]')];
  for(let i=0;i<cells.length;i+=100){
    const batch=cells.slice(i,i+100);
    try{
      const result=await SharedAppointments.request('/appointments/approval-preview','POST',{date,ids:batch.map(cell=>cell.dataset.approvalPreview)});
      for(const item of result.results||[]){const cell=batch.find(node=>node.dataset.approvalPreview===item.id);if(!cell?.isConnected)continue;cell.textContent=item.unavailable?'Time unavailable':item.time?'Auto: '+UniServeUX.timeLabel(item.time)+' (estimate)':'No time available';}
    }catch(_){batch.forEach(cell=>{if(cell.isConnected)cell.textContent='Could not check time';});}
  }
}
function syncAppointmentSelection(){
  const toggle=document.getElementById('selectAllAppointments');if(!toggle)return;
  if(toggle.hidden){toggle.checked=false;toggle.indeterminate=false;}
  const date=document.getElementById('approvalDate')?.value||'';
  const boxes=[...document.querySelectorAll('#apptBody .bulk-appointment')];
  boxes.forEach(box=>{box.disabled=!!date&&box.dataset.date!==date;if(box.disabled)box.checked=false;});
  const eligible=boxes.filter(box=>!box.disabled),checked=eligible.filter(box=>box.checked).length;
  toggle.disabled=eligible.length===0;toggle.checked=eligible.length>0&&checked===eligible.length;toggle.indeterminate=checked>0&&checked<eligible.length;
}
function selectAllAppointments(checked){
  document.querySelectorAll('#apptBody .bulk-appointment').forEach(box=>{if(!box.disabled)box.checked=checked;});syncAppointmentSelection();
}
async function bulkApproveAppointments(){
  const selected=[...document.querySelectorAll('.bulk-appointment:checked')];
  if(!selected.length){toast('Select the requests you want to approve.','err');return;}
  if(new Set(selected.map(input=>input.dataset.date)).size!==1){toast('Select requests for the same day.','err');return;}
  const requests=selected.map(input=>({id:input.dataset.id,revision:Number(input.dataset.revision)}));
  try{
    const result=await SharedAppointments.request('/appointments/bulk-approve','POST',{requests});
    const approved=result.results.filter(item=>item.approved).length;
    const failures=result.results.filter(item=>!item.approved);
    await renderAppointments(true);
    openModal('Approval results',`<p>${approved} of ${requests.length} requests approved.</p>${failures.length?`<ul>${failures.map(item=>`<li>${escapeHtml(item.id)}: ${escapeHtml(item.message||'Could not approve.')}</li>`).join('')}</ul>`:''}`,[{label:'Done',cls:'btn-primary',action:closeModal}]);
  }catch(error){toast(escapeHtml(error.message),'err');}
}
function appointmentActionsHtml(r){
  if(r.restricted)return `<button type="button" class="icon-btn kebab-btn" aria-label="Confidential access required" title="Confidential access required" data-appointment-id="${escapeHtml(r.id)}" onclick="showAppointmentAccess(this.dataset.appointmentId)">${icon('lock', 16)}</button>`;
  const buttons=[`<button class="btn btn-ghost btn-sm" onclick="openAppointmentVisit('${r.id}')">View details</button>`];
  if(r.shared&&!['Cancelled','Completed','No-show'].includes(r.status))buttons.push(`<button class="btn btn-ghost btn-sm" onclick="openFollowUpAction('${r.id}')">Follow-up tasks</button>`);
  const editable=['Requested','Booked','No-show','Unfinished'].includes(r.status);
  if(r.shared&&r.attachments?.length&&(['Requested','Booked'].includes(r.status)||(['Checked-in','Completed'].includes(r.status)&&r.attachments.some(f=>!f.review||f.review.status==='Pending review')))){const pending=r.attachments.some(f=>!f.review||f.review.status==='Pending review');buttons.push(`<button class="btn btn-ghost btn-sm" onclick="reviewAppointmentRequirements('${r.id}')">${pending?'Review requirements':'View requirements'}</button>`);}
  if(editable&&r.status==='Requested')buttons.push(`<button class="btn btn-ghost btn-sm" onclick="openApptDetail('${r.id}',true)">Review request</button>`);
  if(editable&&r.status==='Booked'){
    buttons.push(`<button class="btn btn-ghost btn-sm" onclick="openApptDetail('${r.id}',true)">Reschedule</button>`);
  }
  if(editable&&['No-show','Unfinished'].includes(r.status))buttons.push(`<button class="btn btn-ghost btn-sm" onclick="openApptDetail('${r.id}',true)">Reschedule</button>`);
  if(r.shared&&r.status!=='Cancelled'&&(r.date||r.status==='Completed'))buttons.push(`<button class="btn btn-ghost btn-sm" onclick="UniServeUX.notificationStatus(loadDB().appointments.find(a=>a.id==='${r.id}'))">Email details</button>`);
  if(r.status==='Completed')buttons.push(`<button class="btn btn-ghost btn-sm" onclick="printAppointmentRecord('${r.id}')">Print</button>`);
  if(r.shared&&editable)buttons.push(`<button class="btn btn-danger-o btn-sm" onclick="cancelSharedAppointment('${r.id}')">Cancel</button>`);
  const actionIcons={'View details':'eye','Follow-up tasks':'log','Review requirements':'checkin','View requirements':'eye','Review request':'eye','Reschedule':'calendar','Email details':'chat','Print':'print','Cancel':'x'};
  const items=buttons.map(button=>{const label=button.match(/">([^<]+)<\/button>$/)?.[1],withIcon=button.replace(/">([^<]+)<\/button>$/,`">${icon(actionIcons[label]||'log',14)} $1</button>`);return withIcon.replace(/class="btn btn-[^"]+"/,button.includes('btn-danger-o')?'class="kebab-item appointment-cancel-item"':'class="kebab-item"').replace('onclick="','onclick="closeKebabs(); ');});
  return `<button class="icon-btn kebab-btn" title="Appointment actions" aria-label="Appointment actions" aria-haspopup="true" onclick="toggleKebab(event,'appt_${r.id}')">${icon('dots',16)}</button><div class="kebab-menu" id="kebab_appt_${r.id}" hidden>${items.join('')}</div>`;
}
function showAppointmentAccess(id) {
  const db=loadDB(), appointment=db.appointments.find(a=>a.id===id);
  if(!appointment)return;
  const record=appointment.confidentialCase ? {...appointment.confidentialCase,service:appointment.serviceKey} : {id:'appointment:'+appointment.id,code:appointment.visitId || appointment.code,service:appointment.serviceKey};
  const actions=[{label:'Close',cls:'btn-ghost',action:closeModal}];
  if(record && typeof requireConfUnlock==='function') actions.push({label:'Request access',cls:'btn-primary',action:()=>requireConfUnlock(record,async()=>{await SharedAppointments.reloadRecords();if(state_view==='appointments')await renderAppointments(true);},'view')});
  openModal('Confidential access required', '<p class="field-hint">Request access to this confidential appointment, or unlock it if access has already been granted.</p>', actions);
}
async function openFollowUpAction(id){
  let appointment=loadDB().appointments.find(record=>record.id===id);
  if(!appointment)return;
  if(appointment.restricted){toast('Confidential access required.','err');return;}
  try{
    const result=await SharedAppointments.request('/appointments/visit/'+encodeURIComponent(id));
    SharedAppointments.cache(result);
    appointment=result.appointment;
  }catch(error){toast(escapeHtml(error.message||'Could not load follow-up tasks.'),'err');return;}
  if(!(appointment.followUpTasks?.length||appointment.followUpTask)&&appointment.permissions?.editFollowUp===true&&appointment.status!=='Cancelled')return editVisitTask(id,null);
  openAppointmentFollowUps(id);
}
function openAppointmentFollowUps(id){
  const appointment=loadDB().appointments.find(record=>record.id===id);
  if(!appointment)return;
  if(appointment.restricted){toast('Confidential access required.','err');return;}
  const content=visitExtrasHtml(appointment,true,'tasks')||'<p class="field-hint">No follow-up tasks yet.</p>';
  openModal('Visit follow-up',`<div class="appointment-detail-panel"><p class="field-hint">${escapeHtml(appointment.name)} &middot; ${escapeHtml(appointment.service)}</p>${content}</div>`,[]);
}
async function reviewAppointmentRequirements(id){
  if(!await loadAppointmentDetailsIfNeeded(id))return;
  const appointment=loadDB().appointments.find(record=>record.id===id);
  if(!appointment)return;
  if(appointment.restricted){toast('Confidential access required.','err');return;}
  const editable=appointment.shared&&['Requested','Booked','Checked-in','Completed'].includes(appointment.status);
  const pending=appointment.attachments?.some(file=>!file.review||file.review.status==='Pending review');
  openModal(pending?'Review requirements':'View requirements',`<div class="appointment-detail-panel"><p class="field-hint">${escapeHtml(appointment.name)} &middot; ${escapeHtml(appointment.service)}<br>Open each file to check it, choose a review result, then save the review for that file.</p>${appointment.attachments?.length?documentReviewHtml(appointment,editable):'<p class="field-hint">No requirements uploaded.</p>'}</div>`,[]);
}
async function openAppointmentVisit(id){
  try{await loadSharedQueue();if(typeof SharedAppointments!=='undefined'){const result=await SharedAppointments.request('/appointments/visit/'+encodeURIComponent(id));SharedAppointments.cache(result);}openApptDetail(id,false,true);}catch(error){toast(escapeHtml(error.message),'err');}
}
async function loadAppointmentDetailsIfNeeded(id) {
  const appointment=loadDB().appointments.find(record=>record.id===id);
  if(!appointment||appointment.restricted)return !!appointment;
  if(!appointment.detailsIncomplete)return true;
  try{const result=await SharedAppointments.request('/appointments/visit/'+encodeURIComponent(id));SharedAppointments.cache(result);return true;}
  catch(error){toast(escapeHtml(error.message||'Could not load appointment details. Please try again.'),'err');return false;}
}
async function openApptDetail(id, editSchedule = false, viewOnly = false) {
  if(!await loadAppointmentDetailsIfNeeded(id))return;
  const db = loadDB(), r = db.appointments.find(x => x.id === id);
  if (!r) return;
  const linkedVisit=(db.queues||[]).find(q=>q.id===r.queueId||q.appointmentId===r.id);
  const visitSummary=linkedVisit&&!linkedVisit.restricted?'<section class="appointment-summary"><h4>Visit and service</h4><div class="appointment-summary-grid"><div class="kv"><span>Queue status</span><span>'+statusPill(linkedVisit.status)+'</span></div><div class="kv"><span>Handled by</span><span>'+escapeHtml(linkedVisit.assignedAdminName||'Not assigned')+'</span></div>'+[['Arrival',linkedVisit.checkedInAt],['Called',linkedVisit.calledAt],['Service started',linkedVisit.servingAt],['Completed',linkedVisit.completedAt]].map(([label,value])=>'<div class="kv"><span>'+label+'</span><span>'+(value?escapeHtml(String(fmtDateTime(value)).replace(/&middot;/g,' / ')):'&mdash;')+'</span></div>').join('')+'</div>'+(linkedVisit.serviceHistory?.length&&typeof flowServiceHistory==='function'?flowServiceHistory(linkedVisit.serviceHistory):'')+'</section>':'';
  const inQueue = !!r.queueId && ['Checked-in','Completed','Cancelled'].includes(r.status), canSetSchedule = !inQueue && ['Requested','Booked','No-show','Unfinished'].includes(r.status);
  const showSchedule = !viewOnly && canSetSchedule && (['Requested','No-show','Unfinished'].includes(r.status) || editSchedule);
  const canCheckIn = !inQueue && r.status === 'Booked' && r.date === today() && OfficeCalendar.status().open && !UniServeUX.conflict(r);
  const readiness = appointmentReadiness(db,r), arrival = canCheckIn ? evaluateArrival(db, r) : null;
  const scheduleBody=showSchedule?`
    <div class="reschedule-editor">
      <div class="reschedule-visitor"><strong>${escapeHtml(r.name)}</strong><span>${escapeHtml(r.service)} &middot; ${escapeHtml(r.office||'Office of Student Services')}</span><small>${escapeHtml(r.visitId||r.code||'')}</small></div>
      <div class="reschedule-current"><span>${r.status==='Requested'?'Requested schedule':'Current schedule'}</span><strong>${r.date?escapeHtml(r.date)+' &middot; '+escapeHtml(UniServeUX.timeLabel(r.time)):'Not scheduled'}</strong></div>
      ${UniServeUX.conflict(r)?'<p class="reschedule-notice" role="note">'+escapeHtml(UniServeUX.conflict(r))+'</p>':''}
      ${r.rescheduleRequested?'<p class="reschedule-notice reschedule-reason"><strong>Visitor requested a change</strong><span>'+escapeHtml(r.rescheduleReason||'Please arrange another visit.')+'</span></p>':''}
      ${r.preferredDate?'<p class="reschedule-preference">Preferred date: '+escapeHtml(r.preferredDate)+'</p>':''}
      <section class="reschedule-fields"><h4>${r.status==='Requested'?'Choose a schedule':'New schedule'}</h4><div class="form-row">
        <div class="field"><label for="mApptDate">Date</label><input onchange="refreshStaffAppointmentSlots()" id="mApptDate" type="date" value="${r.date||''}" min="${today()}"></div>
        <div class="field" hidden><label for="mApptTime">Time</label><select id="mApptTime" data-appointment-id="${escapeHtml(r.id)}" data-office="${escapeHtml(r.office||'Office of Student Services')}" data-current="${escapeHtml(UniServeUX.appointmentTime(r.time)||'')}" disabled><option value="">Loading slots...</option></select></div>
      </div><div id="staffSlotChoices" class="staff-slot-choices"><p class="field-hint" role="status">Choose a date to see appointment times.</p></div><p id="calendarApptWarning" role="alert" class="field-hint"></p></section>
      <p class="reschedule-help">Choose a time during office hours. The visitor will receive the confirmed schedule by email.</p>
    </div>`:'';
  openModal(showSchedule ? (r.status === 'Requested' ? 'Approve or reschedule request' : 'Reschedule appointment') : 'Appointment details', showSchedule ? scheduleBody : `
    <div class="appointment-detail-panel record-detail-clean">
    ${UniServeUX.conflict(r) ? `<div class="alert-banner warn"><b>Needs rescheduling</b>${escapeHtml(UniServeUX.conflict(r))}. Set a new date and time below.</div>` : ''}
    ${r.rescheduleRequested ? `<div class="info-banner warn"><b>New schedule requested</b><p>${escapeHtml(r.rescheduleReason||'Please arrange another visit.')}</p></div>` : ''}
    ${r.noShowHistory?.length ? `<div class="info-banner warn"><b>No-show record</b>${r.noShowHistory.map(item=>`<p>${escapeHtml(item.reason||'No check-in recorded.')} Marked: ${escapeHtml(String(fmtDateTime(item.markedAt)).replace(/&middot;/g,' / '))}</p>`).join('')}</div>` : ''}
    ${r.possibleDuplicate ? `<div class="dup-warn">${icon('alert', 13)} Flagged as a possible duplicate active visit for this ID number or Gmail and service.</div>` : ''}
    ${arrival && arrival.status !== 'OnTime' ? `<div class="alert-banner ${arrival.status === 'PastWindow' ? 'danger' : 'warn'}"><b>${icon('alert', 13)} ${arrival.status === 'PastWindow' ? 'Past Appointment Window' : 'Late Arrival'}</b>Scheduled time has passed by ${fmtMinutes(arrival.lateMinutes)}${arrival.status === 'PastWindow' ? ' — beyond the configured no-show threshold.' : ', still within the no-show threshold.'}</div>` : ''}
    <div class="appointment-detail-identity"><div><strong>${escapeHtml(r.name || 'Visitor')}</strong><span class="mono">${escapeHtml(r.visitId || r.code || r.id)}</span></div><div class="appointment-detail-status">${statusPill(r.status)} ${arrivalStatusPill(r)}</div></div><section class="appointment-summary"><h4>Visitor details</h4><div class="appointment-summary-grid">
    <div class="kv"><span>Reference Code</span><span class="mono">${escapeHtml(r.code)}</span></div>
    <div class="kv"><span>Visitor type</span><span>${escapeHtml(r.guestClass ? `${r.type}, ${r.guestClass}` : r.type)}</span></div>
    ${r.idNumber ? `<div class="kv"><span>${r.idType ? escapeHtml(r.idType) : 'ID Number'}</span><span>${escapeHtml(r.idNumber)}</span></div>` : `<div class="kv"><span>ID Type</span><span>${escapeHtml(r.idType || '—')}</span></div>`}
    <div class="kv"><span>Contact</span><span>${escapeHtml(r.contact || '—')}</span></div>
    <div class="kv"><span>Email</span><span>${escapeHtml(r.email || '—')}</span></div>
    </div></section><section class="appointment-summary"><h4>Service details</h4><div class="appointment-summary-grid"><div class="kv"><span>Office</span><span>${escapeHtml(r.office||'Office of Student Services')}</span></div><div class="kv"><span>Service</span><span>${escapeHtml(r.service)}</span></div>
    <div class="kv"><span>Appointment</span><span>${r.date ? `${r.date} &middot; ${escapeHtml(UniServeUX.timeLabel(r.time))}` : 'Not yet set'}</span></div>
    ${r.preferredDate ? `<div class="kv"><span>Preferred date</span><span>${escapeHtml(r.preferredDate)}</span></div>` : ''}
    <div class="kv"><span>Requirements</span><span>${readinessPillHtml(readiness)}</span></div>
    <div class="kv"><span>Requested</span><span>${r.createdAt ? fmtDateTime(r.createdAt) : '&mdash;'}</span></div>
    ${r.isSenior ? `<div class="kv"><span>Priority</span><span><span class="pill pill-gold">Senior Citizen</span></span></div>` : ''}
    ${r.isPWD ? '<div class="kv"><span>Priority</span><span><span class="pill pill-gold">Person with disability</span></span></div>' : ''}
    </div></section>

    ${canCheckIn && !showSchedule ? '<p class="field-hint">Check in only after the visitor arrives at the OSS counter. This adds the appointment to the waiting queue.</p>' : ''}
    ${r.status === 'Booked' && !canCheckIn && !showSchedule ? '<p class="field-hint">Check-in is available at the counter on the appointment day during office hours.</p>' : ''}
    ${showSchedule ? `<section class="appointment-schedule-section"><h4>Choose a schedule</h4><p class="field-hint">Select an available date and time for this visit.</p><div class="form-row">
      <div class="field"><label for="mApptDate">Date</label><input onchange="calendarAppointmentWarning()" id="mApptDate" type="date" value="${r.date || ''}" min="${today()}"></div>
      <div class="field"><label for="mApptTime">Time</label><input onchange="calendarAppointmentWarning()" id="mApptTime" type="time" value="${UniServeUX.appointmentTime(r.time) || '09:00'}"></div></div>
      <p id="calendarApptWarning" role="alert" class="field-hint"></p></section>` : ''}
    ${visitSummary}
    <h4 class="staff-detail-heading">Documents</h4>${r.attachments?.length ? documentReviewHtml(r, !viewOnly) : '<p class="field-hint">No requirements uploaded.</p>'}
    <h4 class="staff-detail-heading">History</h4><div class="appointment-detail-extras">${r.scheduleHistory?.length ? `<details class="schedule-history"><summary><span>Previous schedules</span><span class="schedule-history-count">${r.scheduleHistory.length}</span><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg></summary><ol>${r.scheduleHistory.map(s=>`<li><div class="schedule-history-details"><span class="schedule-history-date">${escapeHtml(s.date||'Not yet scheduled')}${s.time ? ` &middot; ${escapeHtml(UniServeUX.timeLabel(s.time))}` : ''}</span>${s.changedAt ? `<span class="schedule-history-updated">Updated ${escapeHtml(String(fmtDateTime(s.changedAt)).replace(/&middot;/g,String.fromCharCode(183)))}</span>` : ''}</div><span class="schedule-history-status">${escapeHtml(s.status||'Previous')}</span></li>`).join('')}</ol></details>` : ''}${visitExtrasHtml(r,true,'notasks')}</div></div>`, [
    ...(canCheckIn&&!showSchedule&&!viewOnly ? [{label:'Check in',cls:'btn-primary',action:()=>adminCheckInAppointment(r.id)}] : []),
    ...(inQueue&&r.status==='Checked-in'&&!viewOnly ? [{label:'Open queue',cls:'btn-primary',action:()=>{closeModal();navigate('queue');}}] : []),
    ...(showSchedule ? [{ label: r.status==='Requested'?'Approve schedule':'Save new schedule', cls: 'btn-primary', action: async () => {
      const dateVal = document.getElementById('mApptDate').value, timeVal = document.getElementById('mApptTime').value;
      if (!dateVal || !timeVal) { toast('Please set both a date and a time.', 'err'); return; }
      if (!await OfficeCalendar.refresh()) {toast('Cannot verify office hours. Please try again.', 'err'); return;}
      const availability = OfficeCalendar.at(dateVal, timeVal);
      if (!availability.open) {toast(escapeHtml(availability.reason) + '. Choose an open time outside lunch.', 'err'); return;}
      const appointment = loadDB().appointments.find(x => x.id === id);
      if (!appointment.shared) {toast('This legacy request must be migrated before scheduling.', 'err');return;}
      try {
        const result=await SharedAppointments.request('/appointments/'+encodeURIComponent(id),'PATCH',{date:dateVal,time:timeVal,revision:appointment.revision});
        SharedAppointments.cache(result);closeModal();await renderAppointments(true);toast('Visit booked. Confirmation and reminder emails queued.','ok');
      }catch(error){
        if(error.status===409){
          try{SharedAppointments.cache(await SharedAppointments.request('/appointments/visit/'+encodeURIComponent(id)));}catch(_){}
          const timeInput=document.getElementById('mApptTime');if(timeInput)timeInput.dataset.current='';
          await refreshStaffAppointmentSlots();
          const notice=document.getElementById('calendarApptWarning');if(notice)notice.textContent='The appointment or slot availability changed. Review the refreshed times and choose again. Your changes were not saved.';
        }
        toast(escapeHtml(error.message),'err');
      }
    } }] : [])]);
  if(showSchedule)refreshStaffAppointmentSlots();
}

function completedVisitPrintDetails(db,q,transaction) {
  if(!q||q.restricted)return '<p class="doc-footnote">Linked visit details are unavailable. No service times or requirement checks could be verified.</p>';
  const row=(label,value)=>'<tr><th>'+escapeHtml(label)+'</th><td>'+escapeHtml(String(value??'Not recorded'))+'</td></tr>';
  const stamp=value=>value?String(fmtDateTime(value)).replace(/&middot;/g,' / '):'Not recorded';
  const table=(title,body)=>'<table class="doc-form-table"><caption>'+title+'</caption><colgroup><col style="width:32%"><col style="width:68%"></colgroup>'+body+'</table>';
  const readiness=queueRequirementState(db,q);
  const duration=(start,end)=>{const seconds=Math.round((new Date(end)-new Date(start))/1000);return start&&end&&Number.isFinite(seconds)&&seconds>=0?Math.floor(seconds/60)+' min '+seconds%60+' sec':'Not recorded';};
  return table('Visit and service outcome',row('Final visit status',q.status)+row('Handled by',transaction?.servedBy||q.assignedAdminName)+row('Actual check-in',stamp(q.checkedInAt))+row('Called',stamp(q.calledAt))+row('Service started',stamp(q.servingAt))+row('Completed',stamp(q.completedAt||transaction?.completedAt))+row('Notes',transaction?.details||q.notes||q.details||q.closeReason||'None recorded'))+
    table('Visit duration',row('Waiting time',duration(q.checkedInAt,q.servingAt))+row('Service time',duration(q.servingAt,q.completedAt))+row('Total visit time',duration(q.checkedInAt,q.completedAt)))+
    table('Requirement readiness',row('Readiness',readiness.ready?'Requirements complete':'Incomplete requirements')+(readiness.items||[]).map(item=>row(item.label,item.checked?(item.source==='upload'?'Accepted upload':'Checked at counter'):'Not checked')).join(''))+
    (q.serviceHistory?.length?table('Service history',q.serviceHistory.map((step,index)=>row('Service '+(index+1),[step.serviceLabel||step.serviceKey,step.outcome,step.adminName,'Started: '+stamp(step.servingAt),'Ended: '+stamp(step.endedAt)].filter(Boolean).join(' / '))).join('')):'');
}

async function printAppointmentRecord(id, unlocked=false) {
  try {
    let r=loadDB().appointments.find(record=>record.id===id);
    if(!r){toast('This appointment is unavailable.','err');return;}
    if(isConfidentialTxn({...r,service:r.serviceKey||r.service})&&!unlocked){
      const linked=loadDB().transactions.find(t=>t.visitId===r.visitId&&isConfidentialTxn(t));
      if(linked)return requireConfUnlock(linked,()=>printAppointmentRecord(id,true),'print');
      openModal('Unlock appointment printing','<div class="field"><label for="appointmentPrintPassword">Your password</label><input id="appointmentPrintPassword" type="password" autocomplete="current-password"></div>',[{label:'Unlock and print',cls:'btn-primary',action:async()=>{try{await SharedAppointments.request('/confidential/cases/'+encodeURIComponent('apt:'+id)+'/unlock','POST',{password:document.getElementById('appointmentPrintPassword').value,reason:'Print appointment record',scope:'print'});closeModal();await printAppointmentRecord(id,true);}catch(error){toast(error.message,'err');}}}]);return;
    }
    let reportDb=loadDB();
    if(r.shared){const result=await SharedAppointments.request('/report-data','POST',{kind:'appointment',id,includeConf:isConfidentialTxn({...r,service:r.serviceKey||r.service})});r=result.appointments[0];reportDb={...reportDb,appointments:result.appointments,queues:result.queues||[],transactions:result.transactions||[]};}
    if(!r||r.restricted){toast('This appointment is unavailable or requires confidential access.','err');return;}
    const rows=items=>items.map(([label,value])=>'<tr><th>'+escapeHtml(label)+'</th><td>'+escapeHtml(String(value??'?'))+'</td></tr>').join('');
    const columns='<colgroup><col style="width:32%"><col style="width:68%"></colgroup>';
    const linkedVisit=(reportDb.queues||[]).find(q=>q.id===r.queueId||q.appointmentId===r.id);
    printInjected(reportLetterhead()+'<div class="doc-title-block"><h2>'+(r.status==='Completed'?'Completed Visit Record':'Appointment Record')+'</h2></div>'+
      '<table class="doc-form-table"><caption>I. Visitor details</caption>'+columns+rows([['Name',r.name],['Visitor type',r.type],['ID number',r.idNumber],['Contact',r.contact],['Email',r.email]])+'</table>'+
      '<table class="doc-form-table"><caption>II. Appointment details</caption>'+columns+rows([['Visit ID',r.visitId],['Request reference',r.code||r.requestReference],['Office',r.office||'Office of Student Services'],['Service',r.service],['Date',r.date||'Not scheduled'],['Time',r.time?UniServeUX.timeLabel(r.time):'Not scheduled'],['Status',r.status],['Requested',r.createdAt?String(fmtDateTime(r.createdAt)).replace(/&middot;/g,' ? '):'?']])+'</table>'+
      completedVisitPrintDetails(reportDb,linkedVisit)+
      '<table class="doc-form-table"><caption>III. Supporting documents</caption>'+columns+rows((r.attachments||[]).length?r.attachments.map((file,index)=>['Document '+(index+1),[file.name,file.review?.status||'Pending review',file.review?.requirement,file.review?.reason,file.review?.reviewedAt?String(fmtDateTime(file.review.reviewedAt)).replace(/&middot;/g,' / '):null].filter(Boolean).join(' / ')]):[['Documents','No documents uploaded']])+'</table>'+
      (r.scheduleHistory?.length?'<table class="doc-form-table"><caption>IV. Schedule history</caption>'+columns+rows(r.scheduleHistory.map((entry,index)=>['Previous schedule '+(index+1),(entry.date||'Not scheduled')+(entry.time?' ? '+UniServeUX.timeLabel(entry.time):'')+' ? '+(entry.status||'')]))+'</table>':'')+
      '<p class="doc-footnote">Printed '+escapeHtml(String(fmtDateTime(new Date())).replace(/&middot;/g,' ? '))+'</p>');
  } catch(error){toast(error.message||'Could not print the appointment record. Please try again.','err');}
}

const RANGES = { log: { from: today(), to: today() }, appt: { from: '', to: '' }, txn: { from: '', to: '' }, fb: { from: '', to: '' } };
function inRange(d, r) { if (!d) return !r.from && !r.to; const k = fmtDate(d); return (!r.from || k >= r.from) && (!r.to || k <= r.to); }
function rangeLabel(r) { return !r.from && !r.to ? 'All recorded dates' : (r.from === r.to ? r.from : `${r.from || 'start'} to ${r.to || 'today'}`); }
function dateRangeHtml(which) {
  const r = RANGES[which];
  const active = (r.from || r.to) ? ' is-set' : '';
  return `<div class="date-range${active}" role="group" aria-label="Date range">
    <span class="dr-ic">${icon('calendar', 15)}</span>
    <label class="dr-field"><span>From</span><input type="date" class="date-in" value="${r.from}" max="${r.to || ''}" aria-label="From date" onchange="setRange('${which}','from',this.value)"></label>
    <span class="dr-sep" aria-hidden="true">&ndash;</span>
    <label class="dr-field"><span>To</span><input type="date" class="date-in" value="${r.to}" min="${r.from || ''}" aria-label="To date" onchange="setRange('${which}','to',this.value)"></label>
    <span class="dr-actions"><button type="button" class="dr-btn" onclick="setRange('${which}','today')">Today</button><button type="button" class="dr-btn" onclick="setRange('${which}','all')">All dates</button></span></div>`;
}
function setRange(which, k, v) {
  const r = RANGES[which];
  if (k === 'all') { r.from = ''; r.to = ''; } else if (k === 'today') { r.from = r.to = today(); } else r[k] = v;
  if (r.from && r.to && r.from > r.to) { if (k === 'from') r.to = r.from; else r.from = r.to; }
  ({ log: () => renderVisitorLogbook(true), appt: () => renderAppointments(true), txn: () => renderTxnCard(true), fb: renderFeedback })[which]();
}

function queueNumberForVisit(db, visitId) {
  const q = visitId ? db.queues.find(x => x.visitId === visitId && x.number) : null;
  return q ? q.number : '';
}
function logEmail(db, r) {
  if (r.email) return r.email;
  const q = db.queues.find(x => x.visitId && x.visitId === r.visitId);
  return (q && q.email) || '';
}
function logContact(db, r) {
  if (r.contact) return r.contact;
  const q = db.queues.find(x => x.visitId && x.visitId === r.visitId);
  return (q && q.contact) || '';
}
function logIdentity(db, r) {
  if(r.restricted)return '';
  if(r.type==='Student')return r.idNumber||'';
  if(r.idType)return r.idType;
  const queue=db.queues.find(q=>r.visitId&&q.visitId===r.visitId&&!q.restricted);
  return queue?.idType||'';
}
function renderVisitorLogbook(keep, loading=false) {
  const db = loadDB(), prev = keep ? (document.getElementById('logSearch')?.value || '') : '';
  const rows = loading?[]:logbookRows(db, false), inside = rows.filter(r => !r.timeOut).length;
  const visitDurations = rows.filter(r => r.timeOut).map(r => (new Date(r.timeOut) - new Date(r.timeIn)) / 60000).filter(m => Number.isFinite(m) && m >= 0);
  const averageDuration = visitDurations.length ? visitDurations.reduce((sum, m) => sum + m, 0) / visitDurations.length : null;
  document.getElementById('content').innerHTML = `
    <div class="stat-grid">
      <div class="stat-card"><div class="lbl">Logged</div><div class="val">${loading?'&mdash;':rows.length}</div></div>
      <div class="stat-card"><div class="lbl">Currently Inside</div><div class="val">${loading?'&mdash;':inside}</div></div>
      <div class="stat-card"><div class="lbl">Checked Out</div><div class="val">${loading?'&mdash;':rows.length - inside}</div></div>
      <div class="stat-card"><div class="lbl">Average Visit Duration</div><div class="val">${loading?'&mdash;':fmtCompactMinutes(averageDuration)}</div></div>
    </div>
    <div class="card visitor-log-card"><div class="card-head"><div><h3>Visitor Log</h3><div class="desc">${escapeHtml(rangeLabel(RANGES.log))}</div></div>
      <div class="toolbar"><button class="btn btn-primary btn-sm" onclick="printVisitorLog()">${icon('print', 14)} Print report</button>
        <button class="btn btn-ghost btn-sm" onclick="downloadLogbook()">${icon('download', 14)} Download CSV</button></div></div>
      <div class="filter-bar">${dateRangeHtml('log')}<div class="search-box">${icon('search', 15)}<input id="logSearch" placeholder="Name, student number, ID type or Gmail" value="${escapeHtml(prev)}" oninput="renderLogbookTable()"></div></div>
      <div class="table-wrap visitor-log-table-wrap"><table class="visitor-log-table"><thead><tr><th>#</th><th>Name</th><th>Type</th><th>Entry</th><th>Student Number</th><th>ID Type</th><th>Contact</th><th>Gmail</th><th>Purpose</th><th>Date</th><th>Time In</th><th>Time Out</th></tr></thead><tbody id="logBody"></tbody></table></div></div>`;
  organizeStaffToolbar('logSearch');
  if(loading){document.querySelector('.visitor-log-card').inert=true;document.getElementById('logBody').innerHTML='<tr><td colspan="12"><span class="staff-skeleton staff-skeleton--wide" role="status" aria-label="Loading visitor records"></span></td></tr>';}
  else renderLogbookTable();
}
function logbookRows(db, ascending) {
  return [...db.visitorLog].sort((a, b) => ascending ? a.timeIn - b.timeIn : b.timeIn - a.timeIn).filter(r => inRange(r.timeIn, RANGES.log));
}
function renderLogbookTable() {
  const db = loadDB(), q = (document.getElementById('logSearch')?.value || '').toLowerCase();
  let rows = logbookRows(db, false);
  if (q) rows = rows.filter(r => r.name.toLowerCase().includes(q) || logIdentity(db, r).toLowerCase().includes(q) || logEmail(db, r).toLowerCase().includes(q));
  document.getElementById('logBody').innerHTML = rows.length ? rows.map((r, i) => `<tr><td class="row-num">${i + 1}</td>
    <td>${r.restricted?(r.confidentialCaseId?'<button type="button" class="log-unlock-link" data-case-id="'+escapeHtml(r.confidentialCaseId)+'" onclick="unlockVisitorLogEntry(this.dataset.caseId)">Request access</button>':'&mdash;'):escapeHtml(r.name)}${r.visitId ? `<div class="muted mono" style="font-size:.68rem;">${escapeHtml(r.visitId)}</div>` : ''}</td><td>${r.restricted?'&mdash;':escapeHtml(r.type)}</td>
    <td>${r.restricted?'&mdash;':r.source === 'Appointment' ? '<span class="pill pill-info">Scheduled</span>' : '<span class="pill pill-gold">Walk-in</span>'}</td>
    <td class="mono">${r.type === 'Student' && r.idNumber ? escapeHtml(r.idNumber) : '&mdash;'}</td><td>${r.type !== 'Student' && logIdentity(db, r) ? escapeHtml(logIdentity(db, r)) : '&mdash;'}</td><td class="mono">${logContact(db, r) ? escapeHtml(logContact(db, r)) : '&mdash;'}</td><td class="mono" style="overflow-wrap:anywhere;">${logEmail(db, r) ? escapeHtml(logEmail(db, r)) : '&mdash;'}</td><td>${r.purpose ? (r.purpose.startsWith('Document pickup · ') ? `<span title="${escapeHtml(r.purpose)}">Document pickup</span>` : escapeHtml(r.purpose)) : '&mdash;'}</td>
    <td class="mono log-timestamp">${fmtDate(r.timeIn)}</td><td class="mono log-timestamp">${fmtTime(r.timeIn)}</td><td class="mono log-timestamp">${r.timeOut ? fmtTime(r.timeOut) : '&mdash;'}</td></tr>`).join('') : `<tr class="empty-row"><td colspan="12">${db.visitorLog.length?'No visitor entries match these filters.':'No visitor entries logged yet.'}</td></tr>`;
}
function downloadLogbook() {
  if (!reportOutputActive) return authorizedReportOutput({kind:'logbook',includeConf:false},downloadLogbook);
  const db = loadDB(), rows = logbookRows(db, true);
  downloadCSV(`Visitor_Logbook_${RANGES.log.from || 'start'}_${RANGES.log.to || 'all'}.csv`, [
    ['Visit ID', 'Name', 'Type', 'Student Number', 'ID Type', 'Contact', 'Gmail', 'Queue No.', 'Entry Method', 'Purpose', 'Date', 'Time In', 'Time Out'],
    ...rows.map(r => [r.visitId || '', r.name, r.type, r.type === 'Student' ? r.idNumber || '' : '', r.type !== 'Student' ? logIdentity(db, r) : '', logContact(db, r), logEmail(db, r), queueNumberForVisit(db, r.visitId), r.source || 'Walk-in', r.purpose || '', fmtDate(r.timeIn), fmtTime(r.timeIn), r.timeOut ? fmtTime(r.timeOut) : '']),
  ]);
  logActivity(db, currentUser, 'Downloaded visitor log'); saveDB(db);
  toast('Logbook downloaded.', 'ok');
}
function printVisitorLog(includeConf=false) {
  if (!reportOutputActive) return authorizedReportOutput({kind:'logbook',includeConf:!!includeConf},()=>printVisitorLogSnapshot(includeConf));
  return printVisitorLogSnapshot(includeConf);
}
function printVisitorLogSnapshot(includeConf=false) {
  const auditDb=loadDB();logActivity(auditDb,currentUser,'Opened visitor log print report',{category:'Data'});saveDB(auditDb);
  const db = loadDB(), sourceRows = logbookRows(db, true), rows=sourceRows.map(r=>r.confidentialCaseId&&!includeConf?{id:r.id,timeIn:r.timeIn,timeOut:r.timeOut,name:'Restricted record',type:'',restricted:true}:r);
  const period = escapeHtml(rangeLabel(RANGES.log));
  const total = rows.length, inside = rows.filter(r => !r.timeOut).length, appts = rows.filter(r => r.source === 'Appointment').length;
  printInjected(`${reportLetterhead()}
    <div class="report-title-block"><h2>Visitor Logbook Report</h2><div class="report-meta"><span>Period: ${period}</span><span>Generated: ${fmtDateTime(new Date())} by ${escapeHtml(currentUser.fullName)}</span></div></div>
    ${sourceRows.some(r=>r.confidentialCaseId||r.restricted)?'<p class="doc-footnote"><strong>Confidential access: '+(includeConf?'Unlocked for authorized printing.':'Locked. Confidential identities and details are excluded.')+'</strong></p>':''}
    <div class="rpt-section"><h3 class="rpt-h">Summary</h3><div class="stat-grid rpt-stat-grid">
      <div class="rpt-stat"><div class="rpt-stat-lbl">Total Entries</div><div class="rpt-stat-val">${total}</div></div>
      <div class="rpt-stat"><div class="rpt-stat-lbl">Currently Inside</div><div class="rpt-stat-val">${inside}</div></div>
      <div class="rpt-stat"><div class="rpt-stat-lbl">Checked Out</div><div class="rpt-stat-val">${total - inside}</div></div>
      <div class="rpt-stat"><div class="rpt-stat-lbl">Walk-in / Sched.</div><div class="rpt-stat-val" style="font-size:1.15rem;">${total - appts} / ${appts}</div></div></div></div>
    <div class="rpt-section"><h3 class="rpt-h">Visitor Entries</h3><div class="rpt-desc">${total} record${total === 1 ? '' : 's'} &mdash; ${period}, sorted by Time In</div>
      <div class="rpt-table-wrap"><table class="rpt-table">

        <thead><tr><th>#</th><th>Visit ID</th><th>Name</th><th>Type</th><th>Student Number</th><th>ID Type</th><th>Contact</th><th>Gmail</th><th>Queue No.</th><th>Entry</th><th>Purpose</th><th>Date</th><th>Time In</th><th>Time Out</th></tr></thead>
        <tbody>${rows.length ? rows.map((r, i) => `<tr><td class="mono">${i + 1}</td><td class="mono">${escapeHtml(r.visitId || '—')}</td><td>${escapeHtml(r.name)}</td><td class="nw">${escapeHtml(r.type || '—')}</td><td class="mono">${r.type === 'Student' && r.idNumber ? escapeHtml(r.idNumber) : '&mdash;'}</td><td>${r.type !== 'Student' && logIdentity(db, r) ? escapeHtml(logIdentity(db, r)) : '&mdash;'}</td><td class="mono">${logContact(db, r) ? escapeHtml(logContact(db, r)) : '&mdash;'}</td><td class="mono" style="overflow-wrap:anywhere;">${logEmail(db, r) ? escapeHtml(logEmail(db, r)) : '&mdash;'}</td><td class="mono nw">${escapeHtml(queueNumberForVisit(db, r.visitId) || '—')}</td><td class="nw">${r.source === 'Appointment' ? 'Scheduled' : 'Walk-in'}</td><td>${r.purpose ? escapeHtml(r.purpose) : '&mdash;'}</td><td class="mono nw">${fmtDate(r.timeIn)}</td><td class="mono nw">${fmtTime(r.timeIn)}</td><td class="mono nw">${r.timeOut ? fmtTime(r.timeOut) : '&mdash;'}</td></tr>`).join('') : `<tr class="empty-row"><td colspan="14">No visitor entries recorded for this period.</td></tr>`}</tbody></table></div></div>
    ${reportSignatureBlock()}`);
}

let activeStaffChatId = null, pendingStaffAttachments = [], messagesPollTimer = null;
function renderMessages() {
  document.getElementById('content').innerHTML = `<div class="staff-messages">
    <div class="chat-shell"><div class="chat-thread-list" id="chatThreadList"><div class="thread-list-head"><span class="lbl">Conversations</span></div><div class="thread-search"><input id="chatCodeSearch" aria-label="Search conversations by name" placeholder="Search conversations" autocomplete="off" oninput="renderChatThreadList()"></div><div id="chatThreadBody"></div></div><div class="chat-panel" id="chatPanel">${emptyChatPanel()}</div></div></div>`;
  renderChatThreadList();
  startMessagesPolling();
}
function emptyChatPanel() { return `<div class="staff-chat-empty">${icon('chat', 26)}<h4>Your conversations</h4><p>Select a conversation to read and reply.</p></div>`; }
function copyText(t) {
  const ok = () => toast('Copied.', 'ok'), bad = () => toast('Could not copy.', 'err');
  if (navigator.clipboard && navigator.clipboard.writeText) { navigator.clipboard.writeText(t).then(ok, bad); return; }
  const ta = document.createElement('textarea'); ta.value = t; document.body.appendChild(ta); ta.select();
  try { document.execCommand('copy'); ok(); } catch (e) { bad(); }
  ta.remove();
}
function findVisitByRef(db, ref) {
  ref = normVisitRef(ref);
  if (!ref) return null;
  return db.queues.find(q => (q.visitId || '').toUpperCase() === ref) || db.appointments.find(a => (a.visitId || '').toUpperCase() === ref) || null;
}
function renderChatThreadList() {
  const db = loadDB(), body = document.getElementById('chatThreadBody');
  if (!body) return;
  const q = (document.getElementById('chatCodeSearch')?.value || '').trim().toLowerCase();
  const chatTime = c => { const time = new Date(c.updatedAt || c.createdAt || 0).getTime(); return Number.isNaN(time) ? 0 : time; };
  let rows = [...db.chats].sort((a, b) => chatTime(b) - chatTime(a) || String(a.id).localeCompare(String(b.id)));
  if (q) rows = rows.filter(c => String(c.visitorName || '').toLowerCase().includes(q));
  body.innerHTML = rows.length ? rows.map(c => {
    const last = c.messages[c.messages.length - 1];
    return `<div class="chat-thread-item ${activeStaffChatId === c.id ? 'active' : ''}" style="cursor:pointer;" onclick="openStaffChat('${c.id}')">
      <span class="staff-thread-avatar" aria-hidden="true">${escapeHtml((c.visitorName||'Visitor').trim().split(/\s+/).map(part=>part[0]).slice(0,2).join('').toUpperCase())}</span>
      <div class="ttl"><span class="thread-identity"><span class="thread-name">${escapeHtml(c.visitorName || 'Visitor')}</span></span><span class="thread-actions">${c.staffUnread ? '<span class="unread-dot"></span>' : ''}<button class="icon-btn" title="Delete conversation" onclick="event.stopPropagation(); removeChatThread('${c.id}')">${icon('trash', 13)}</button></span></div>
      <div class="meta-row"><div class="prev">${last ? escapeHtml(last.text) : 'No messages yet'}</div>${statusPill(c.status)}</div></div>`;
  }).join('') : `<div class="helper-empty" style="padding:40px 16px;"><p>${q ? 'No conversations match your search. Try another name.' : 'No conversations yet. New visitor messages will appear here.'}</p></div>`;
}


function openStaffChat(id) {
  activeStaffChatId = id; pendingStaffAttachments = [];
  const db = loadDB(), c = db.chats.find(x => x.id === id);
  if (!c) return;
  c.staffUnread = 0; saveDB(db);
  renderChatThreadList(); renderSidebar();
  document.querySelector('.staff-messages')?.classList.add('conversation-open');
  const closed = c.status === 'Closed';
  document.getElementById('chatPanel').innerHTML = `
    <div class="chat-panel-head"><button type="button" class="staff-chat-back" aria-label="Back to conversations" onclick="document.querySelector('.staff-messages').classList.remove('conversation-open')"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m12 5-7 7 7 7M5 12h14"/></svg></button><span class="staff-chat-header-avatar" aria-hidden="true">${escapeHtml((c.visitorName||'Visitor').trim().split(/\s+/).map(part=>part[0]).slice(0,2).join('').toUpperCase())}</span><div class="staff-chat-person"><div style="display:flex; align-items:center; gap:8px; flex-wrap:wrap;"><b class="staff-chat-name">${escapeHtml(c.visitorName || 'Visitor')}</b>${c.visitId ? `<button class="btn btn-ghost btn-sm" onclick="copyText('${escapeHtml(c.visitId)}')">Copy Visit ID</button>` : ''}</div>
      ${c.visitorType ? `<div class="muted" style="font-size:.76rem; margin-top:3px;">${escapeHtml(c.visitorType)}</div>` : ''}
      ${c.messages.some(m => m.sender === 'visitor') ? '' : `<div class="field-hint" style="margin-top:4px;">The visitor opens this chat in the portal with their Visit ID.</div>`}</div>
      <div class="chat-status-toggle"><button class="cst-btn ok ${c.status === 'Open' ? 'active' : ''}" onclick="setChatStatus('${c.id}','Open')">${icon('check', 12)}<span>Open</span></button><button class="cst-btn danger ${closed ? 'active' : ''}" onclick="setChatStatus('${c.id}','Closed')">${icon('x', 12)}<span>Closed</span></button></div></div>
    <div class="chat-messages" id="chatMsgArea">${renderBubbles(c)}</div>
    <div id="staffAttachPreview" style="padding:${closed ? '0' : '10px 18px 0'};"></div>
    <div class="chat-input-row">
      <input type="file" id="staffAttachInput" multiple style="display:none" onchange="handleStaffFileSelect(this)" ${closed ? 'disabled' : ''}>
      <button class="icon-btn" aria-label="Attach files" title="Attach files" onclick="document.getElementById('staffAttachInput').click()" ${closed ? 'disabled' : ''}><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m21 11-8.4 8.4a5.5 5.5 0 0 1-7.8-7.8l8.4-8.4a3.5 3.5 0 0 1 5 5l-8.5 8.5a1.5 1.5 0 0 1-2.1-2.1l7.8-7.8"/></svg></button>
      <textarea id="staffReplyBox" aria-label="Message" rows="1" placeholder="${closed ? 'Conversation is closed' : 'Write a message'}" ${closed ? 'disabled' : ''}></textarea>
      <button type="button" class="staff-chat-send" aria-label="Send message" title="Send message" onclick="sendStaffReply('${c.id}')" ${closed ? 'disabled' : ''}><svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 4l16 8-16 8 3-8-3-8zm3 8h13"/></svg></button></div>`;
  const area = document.getElementById('chatMsgArea');
  if (area) area.scrollTop = area.scrollHeight;
}
function renderBubbles(c) {
  if (!c.messages.length) return `<div class="muted" style="font-size:.8rem; padding:10px;">No messages yet.</div>`;
  return c.messages.map(m => `<div class="bubble ${m.sender}"><div class="who">${escapeHtml(m.senderName || (m.sender === 'staff' ? 'OSS Staff' : 'Visitor'))}</div><div>${escapeHtml(m.text)}</div>${m.attachments && m.attachments.length ? `<div class="attach-list">${m.attachments.map(attachChip).join('')}</div>` : ''}<div class="ts">${fmtDateTime(m.ts)}</div></div>`).join('');
}
function renderStaffAttachPreview() {
  const w = document.getElementById('staffAttachPreview');
  if (w) w.innerHTML = pendingStaffAttachments.map((a, i) => `<span class="attach-preview-chip">${icon('paperclip', 11)}<span class="fname">${escapeHtml(a.name)}</span><span class="fsize">${fmtFileSize(a.size)}</span><button onclick="removeStaffAttachment(${i})" title="Remove">${icon('x', 11)}</button></span>`).join('');
}
async function handleStaffFileSelect(el) {
  if (!el.files || !el.files.length) return;
  pendingStaffAttachments.push(...await readFilesAsAttachments(el.files));
  el.value = ''; renderStaffAttachPreview();
}
function removeStaffAttachment(i) { pendingStaffAttachments.splice(i, 1); renderStaffAttachPreview(); }
function startMessagesPolling() {
  stopMessagesPolling();
  messagesPollTimer = setInterval(() => {
    if (state_view !== 'messages') return;
    renderChatThreadList();
    if (activeStaffChatId) {
      const c = loadDB().chats.find(x => x.id === activeStaffChatId), area = document.getElementById('chatMsgArea');
      if (c && area && c.messages.length !== area.querySelectorAll('.bubble').length) { area.innerHTML = renderBubbles(c); area.scrollTop = area.scrollHeight; }
    }
  }, 4000);
}
function stopMessagesPolling() { if (messagesPollTimer) { clearInterval(messagesPollTimer); messagesPollTimer = null; } }

const CONFIDENTIAL_SERVICES = ['incident_report', 'concern', 'scholarship_txn', 'excuse_letter'];
const confUnlocked = new Map(), confTimers = {};
function isConfidentialTxn(t) { return !!t && (loadDB().services.find(s=>s.key===t.service)?.confidential ?? CONFIDENTIAL_SERVICES.includes(t.service)); }
function isTxnLocked(t) {
  if (!isConfidentialTxn(t)) return false;
  const exp = confUnlocked.get(t.id);
  if (exp && exp > Date.now()) return false;
  if (exp) confUnlocked.delete(t.id);
  return true;
}
function lockConfTxn(id) {
  confUnlocked.delete(id);
  if(typeof staffPageSnapshots!=='undefined')staffPageSnapshots.clear();
  if (confTimers[id]) { clearTimeout(confTimers[id]); delete confTimers[id]; }
  const m = document.getElementById('activeModal');
  if (m && m.dataset.conf === id) closeModal();
  if (state_view === 'queue' || (id.startsWith('appointment:') && state_view === 'appointments')) {
    showStaffPagePending(state_view);
    if(state_view==='queue')renderQueueDashboard();else renderAppointments(true);
    return;
  }
  if (state_view === 'transactions') renderTxnTable();
  if (state_view === 'dashboard') renderDashboard();
  if (state_view === 'logbook') renderVisitorLogbook(true);
}
function maskName(name) {
  const p = String(name || '').trim().split(/\s+/).filter(Boolean);
  return p.length < 2 ? (p[0] || '—') : `${p[0]} ${p[p.length - 1][0].toUpperCase()}.`;
}
let txnFilter = 'all';
const TXN_STATUSES = ['Pending', 'Processing', 'Approved', 'Completed'];
const ESCALATABLE_SERVICES = ['incident_report', 'concern'];
function txnRequirements(db, t) {
  if (t.attachments && t.attachments.length) return t.attachments;
  const a = t.appointmentId ? db.appointments.find(x => x.id === t.appointmentId) : null;
  return (a && a.attachments) || [];
}
function escalationPill(status) {
  if (!status || status === 'Normal') return '';
  return `<span class="pill ${{ 'For Review': 'pill-warn', Escalated: 'pill-danger', Resolved: 'pill-ok' }[status] || 'pill-info'}">${escapeHtml(status)}</span>`;
}
function txnScope(db) { return db.transactions.filter(t => (!txnServiceFilter || t.service === txnServiceFilter) && inRange(t.createdAt, RANGES.txn)); }
function serviceSelectOptions(db) {
  const counts = {}; db.services.forEach(s => counts[s.key] = 0);
  db.transactions.forEach(t => { counts[t.service] = (counts[t.service] || 0) + 1; });
  return `<option value="">All Transactions (${db.transactions.length})</option>` + db.services.map(s => `<option value="${s.key}" ${txnServiceFilter === s.key ? 'selected' : ''}>${escapeHtml(s.label)} (${counts[s.key] || 0})</option>`).join('');
}
function pickupEmailLabel(status) {
  return ({pending:'Email queued',sending:'Email sending',sent:'Email sent',retrying:'Email retrying',failed:'Email failed',paused:'Email paused',cancelled:'Email cancelled',superseded:'Email no longer needed'})[status]||'';
}
function documentPickupLabel(status) { return ({Preparing:'For preparation',Ready:'Ready for pickup',Claimed:'Claimed'})[status]||'—'; }
function documentDeliveryFormatCell(record,locked=false) {
  if(locked)return '<span class="muted">&mdash;</span>';
  if(!record.deliveryFormat)return '<span class="muted">Not selected</span>';
  const digital=record.deliveryFormat==='digital',choice=digital?'Soft copy':'Hard copy';
  return `<span class="pill ${digital?'pill-info':'pill-gold'}">${choice}</span>`;
}
function documentDeliveryStatusCell(record,locked=false) {
  if(locked)return '<span class="muted">&mdash;</span>';
  const digital=record.deliveryFormat==='digital';
  const emailStatus=digital?(String(record.digitalDeliveryStatus||'').toLowerCase()==='sent'?'Sent':pickupEmailLabel(String(record.digitalDeliveryStatus||'').toLowerCase())):'';
  const status=emailStatus||(record.pickupStatus==='Ready'?'Ready':record.pickupStatus==='Preparing'?'Preparing':record.pickupStatus?documentPickupLabel(record.pickupStatus):record.deliveryFormat?'Preference selected':'\u2014');
  if(status==='\u2014')return '<span class="muted">&mdash;</span>';
  const tone=['Ready','Sent','Claimed'].includes(status)?'pill-ok':/failed|cancelled|no longer/i.test(status)?'pill-danger':/queued|sending|retrying/i.test(status)?'pill-info':'pill-warn';
  return `<span class="pill ${tone} document-delivery-status">${escapeHtml(status)}</span>`;
}
function documentPickupCounts(records) { return ['Preparing','Ready','Claimed'].map(status=>[documentPickupLabel(status),records.filter(record=>record.pickupStatus===status).length]); }
function renderTransactions() { txnFilter = staffViewMemory.transactions?.txnFilter || 'all'; renderTxnCard(false); }
function renderTxnCard(keepSearch) {
  const db = loadDB(), prev = keepSearch ? (document.getElementById('txnSearch')?.value || '') : '';
  const svc = txnServiceFilter ? findService(db, txnServiceFilter) : null, scope = txnScope(db);
  const tabs = [['all', 'All', scope.length], ...TXN_STATUSES.map(s => [s, s, scope.filter(t => t.status === s).length]), ['preparing','Preparing',scope.filter(t=>t.pickupStatus==='Preparing').length], ['ready','Ready',scope.filter(t=>t.pickupStatus==='Ready').length]];
  const title = txnServiceFilter ? serviceLabel(db, txnServiceFilter) : 'All Transactions';
  document.getElementById('content').innerHTML = `
    <div class="card"><div class="card-head"><div><h3>${escapeHtml(title)}</h3><div class="desc">${svc && svc.desc ? escapeHtml(svc.desc) : 'Every service record logged by the office, newest first.'}</div></div>
      <div class="toolbar"><button class="btn btn-primary btn-sm" onclick="printTxnReport(txnServiceFilter || null, 'txn')" title="Print a report of ${escapeHtml(title)} for the selected dates">${icon('print', 14)} Print ${txnServiceFilter ? 'Service' : 'Transactions'} Report</button></div></div>
      <div class="filter-bar">${dateRangeHtml('txn')}<select id="txnSvcSelect" class="filter-select" aria-label="Service" onchange="setTxnService(this.value || null)">${serviceSelectOptions(db)}</select>
        <div class="search-box">${icon('search', 15)}<input id="txnSearch" placeholder="Name, code or visit ID" value="${escapeHtml(prev)}" oninput="renderTxnTable()"></div></div>
      <div class="subnav tab-row" id="txnStatusNav">${tabs.map(([f, label, n]) => `<button data-f="${f}" class="${txnFilter === f ? 'active' : ''}" onclick="setTxnFilter('${f}')">${label}<span class="cnt">${n}</span></button>`).join('')}</div>
      <div class="table-wrap"><table><thead><tr><th>#</th><th>Code</th><th>Requestor</th><th>ID number</th>${txnServiceFilter ? '' : '<th>Service</th>'}<th>Visit</th><th>Files</th><th>Format</th><th>Document status</th><th>Visit status</th><th>Logged</th><th class="appointment-action-heading">Actions</th></tr></thead><tbody id="txnBody"></tbody></table></div></div>`;
  organizeStaffToolbar('txnSearch');
  renderTxnTable();
}
function setTxnService(key) { txnServiceFilter = key || undefined; txnFilter = 'all'; renderTxnCard(true); }
function setTxnFilter(f) { txnFilter = f; document.querySelectorAll('#txnStatusNav button').forEach(b => b.classList.toggle('active', b.dataset.f === f)); renderTxnTable(); }
async function openPendingDocuments() { navigate('transactions'); RANGES.txn={from:'',to:''};txnServiceFilter=undefined;staffViewMemory.transactions={fields:{},txnFilter:'preparing',txnServiceFilter:undefined};await renderTransactions();setTxnFilter('preparing'); }
function renderTxnTable() {
  const body = document.getElementById('txnBody');
  if (!body) return;
  const db = loadDB(), q = (document.getElementById('txnSearch')?.value || '').toLowerCase(), showService = !txnServiceFilter;
  let rows = [...txnScope(db)].sort((a, b) => b.createdAt - a.createdAt);
  if (txnFilter !== 'all') rows = rows.filter(r => txnFilter==='preparing'?r.pickupStatus==='Preparing':txnFilter==='ready'?r.pickupStatus==='Ready':r.status === txnFilter);
  if (q) rows = rows.filter(r => isTxnLocked(r) ? r.code.toLowerCase().includes(q) : (r.name.toLowerCase().includes(q) || r.code.toLowerCase().includes(q) || (r.visitId || '').toLowerCase().includes(q)));
  body.innerHTML = rows.length ? rows.map((r, i) => {
    const locked = isTxnLocked(r), files = txnRequirements(db, r);
    return `<tr><td class="row-num">${i + 1}</td>
    <td class="mono">${r.code}</td>
    <td class="transaction-requestor">${locked ? '&mdash;' : escapeHtml(r.name)}</td>
    <td class="mono">${locked||!r.idNumber?'&mdash;':escapeHtml(r.idNumber)}</td>
    ${showService ? `<td>${serviceLabel(db, r.service)}</td>` : ''}
    <td>${locked ? '<span class="muted">&mdash;</span>' : (r.visitId ? `<span class="mono" style="font-size:.72rem;">${escapeHtml(r.visitId)}</span>${r.queueNumber ? `<div class="muted" style="font-size:.68rem;">${escapeHtml(r.queueNumber)} &middot; ${escapeHtml(r.entryMethod || '')}</div>` : (r.entryMethod ? `<div class="muted" style="font-size:.68rem;">${escapeHtml(r.entryMethod)}</div>` : '')}` : '<span class="muted" style="font-size:.76rem;">&mdash;</span>')}</td>
    <td>${locked ? '<span class="muted">&mdash;</span>' : (files.length ? `<span class="pill pill-gold">${files.length}</span>` : '<span class="muted" style="font-size:.76rem;">&mdash;</span>')}</td>
    <td>${documentDeliveryFormatCell(r,locked)}</td><td>${documentDeliveryStatusCell(r,locked)}</td><td>${statusPill(r.status)} ${escalationPill(r.escalation)}</td><td class="muted">${fmtDateTime(r.createdAt)}</td>
    <td class="act-cell appointment-action-cell">${locked ? `<button type="button" class="icon-btn kebab-btn" title="Request or unlock confidential access" aria-label="Request or unlock confidential access" data-record-id="${escapeHtml(r.id)}" onclick="openTxnDetail(this.dataset.recordId)">${icon('lock',16)}</button>` : `<button class="icon-btn kebab-btn" title="Actions" aria-haspopup="true" onclick="toggleKebab(event,'${r.id}')">${icon('dots', 16)}</button>
      <div class="kebab-menu" id="kebab_${r.id}" hidden>
        <button class="kebab-item" onclick="closeKebabs();openTxnDetail('${r.id}')">${icon('eye',14)} View</button>${r.shared && r.status==='Completed' && r.permissions?.editCase===true && r.pickupStatus!=='Ready' && r.pickupStatus!=='Claimed' ? `<button class="kebab-item" data-pickup-id="${escapeHtml(r.id)}" onclick="closeKebabs();pickupRecordAction(this.dataset.pickupId,'Ready')">${icon('checkin',14)} Mark ready</button>` : ''}${r.shared && r.status==='Completed' && r.permissions?.editCase===true && r.pickupStatus==='Ready' && r.deliveryFormat==='digital' && !['Queued','Sent'].includes(r.digitalDeliveryStatus) ? `<button class="kebab-item" data-record-id="${escapeHtml(r.id)}" onclick="closeKebabs();sendDigitalDocument(this.dataset.recordId)">${icon('download',14)} ${r.digitalDeliveryStatus==='Failed'?'Retry sending':'Send soft copy'}</button>` : ''}<button class="kebab-item" onclick="closeKebabs();printTransaction('${r.id}')">${icon('print',14)} Print report</button></div>`}</td></tr>`;
  }).join('') : `<tr class="empty-row"><td colspan="${showService ? 12 : 11}">${db.transactions.length?'No transactions match these filters.':'No transactions yet.'}</td></tr>`;
}
function closeKebabs() { document.querySelectorAll('.kebab-menu').forEach(m => { m.hidden = true; }); }
function toggleKebab(ev, id) {
  ev.stopPropagation();
  const menu = document.getElementById('kebab_' + id), wasOpen = !!menu && !menu.hidden;
  closeKebabs();
  if (!menu || wasOpen) return;
  menu.hidden = false;
  const b = ev.currentTarget.getBoundingClientRect(), h = menu.offsetHeight, w = menu.offsetWidth;
  menu.style.left = Math.max(8, b.right - w) + 'px';
  menu.style.top = (b.bottom + h + 8 > window.innerHeight ? Math.max(8, b.top - h - 4) : b.bottom + 4) + 'px';
}
document.addEventListener('click', closeKebabs);
window.addEventListener('scroll', closeKebabs, true);
window.addEventListener('resize', closeKebabs);
function openTxnDetail(id) {
  const db = loadDB(), r = db.transactions.find(x => x.id === id);
  if (!r) return;
  if (isTxnLocked(r)) { requireConfUnlock(r, () => openTxnDetail(id)); return; }
  const sensitive = isConfidentialTxn(r), linkedQueue = r.queueId ? db.queues.find(x => x.id === r.queueId) : null, linkedAppt = r.appointmentId ? db.appointments.find(x => x.id === r.appointmentId) : null;
  const files = txnRequirements(db, r), isVisit = !!(linkedQueue || r.visitId), canEscalate = r.permissions?.editCase===true && ESCALATABLE_SERVICES.includes(r.service);
  const buttons = [
    ...(sensitive ? [{ label: 'Lock Again', cls: 'btn-ghost', action: () => { lockConfTxn(id); toast('Record locked.', 'ok'); } }] : []),
    ...(canEscalate ? [{ label: 'Save', cls: 'btn-primary', action: async () => {
      const db2 = loadDB(), r2 = db2.transactions.find(x => x.id === id), notesField=document.getElementById('caseNotesField');
      const caseStatus=document.getElementById('mTxCaseStatus').value,finished=['Resolved','Closed'].includes(caseStatus),actionChoice=document.getElementById('caseAction').value,nextAction=finished?'':actionChoice==='__other__'?document.getElementById('caseActionOther').value.trim():actionChoice;
      if(!finished&&!nextAction){toast('Select or enter the next action.','err');return;}
      const reasonChoice=notesField.hidden?'':document.getElementById('caseNotesChoice').value,notes=notesField.hidden?(r2.caseNotes||''):reasonChoice==='__other__'?document.getElementById('caseNotes').value.trim():reasonChoice;
      if(!notesField.hidden&&!notes){toast('Select or enter a reason.','err');return;}
      if(r2.shared){try{await SharedAppointments.request('/service-records/'+encodeURIComponent(id),'PATCH',{escalation:r2.escalation||'Normal',caseStatus,ownerId:document.getElementById('caseOwner').value,dueDate:finished?null:document.getElementById('caseDue').value,nextAction:nextAction||null,notes,revision:r.caseRevision||0});await SharedAppointments.reloadRecords();}catch(e){toast(escapeHtml(e.message),'err');return;}}else {toast('Migrate this legacy record before editing.','err');return;}
      closeModal();renderTxnTable();toast('Record updated.','ok');
    } }] : [])];
  openModal(`${r.code}`, `
    <div class="transaction-detail"><div class="staff-record-context"><strong>${escapeHtml(r.name || 'Visitor')}</strong><span class="mono">${escapeHtml(r.visitId || r.code || r.id)}</span><span>${statusPill(r.status)}</span></div>
    ${sensitive ? `<p class="field-hint" style="margin-bottom:12px;">Access expires automatically after 5 minutes.</p>` : ''}
    ${r.possibleDuplicate ? `<div class="dup-warn">${icon('alert', 13)} This visit was originally flagged as a possible duplicate active visit.</div>` : ''}
    ${r.caseStatus?`<div class="kv"><span>Case status</span><span>${escapeHtml(r.caseStatus)}</span></div>`:''}
    ${linkedQueue&&linkedQueue.status!==r.status?`<div class="kv"><span>Visit status</span><span>${queueStatusPill(linkedQueue.status)}</span></div>`:''}
    <h4 class="staff-detail-heading">Visitor details</h4>
    <div class="kv"><span>Requestor</span><span>${escapeHtml(requestorLabel(r.name, r.type))}</span></div>
    ${r.idNumber ? `<div class="kv"><span>ID Number</span><span>${escapeHtml(r.idNumber)}</span></div>` : ''}
    ${r.section ? `<div class="kv"><span>Section / Org</span><span>${escapeHtml(r.section)}</span></div>` : ''}
    <h4 class="staff-detail-heading">Service details</h4><div class="kv"><span>Service</span><span>${serviceLabel(db, r.service)}</span></div>
    ${r.pickupStatus ? `<div class="kv"><span>Document pickup</span><span>${escapeHtml(r.pickupStatus==='Preparing'?'For preparation':r.pickupStatus==='Ready'?'Ready for pickup':'Claimed')}</span></div>` : ''}
    ${r.deliveryFormat?`<div class="kv"><span>Delivery format</span><span>${r.deliveryFormat==='digital'?'Soft copy by email':'Hard copy at OSS'}</span></div>`:''}
    ${r.digitalDeliveryStatus?`<div class="kv"><span>Soft-copy delivery</span><span>${escapeHtml(r.digitalDeliveryStatus)}</span></div>`:''}
    ${r.pickupStatus==='Ready' ? `<div class="kv"><span>Pickup notification</span><span>${escapeHtml(pickupEmailLabel(r.pickupEmailStatus)||(r.email?'Email not queued':'No email address'))}</span></div>` : ''}
    ${!isVisit && r.details ? `<div class="kv"><span>Details</span><span style="max-width:260px; text-align:right;">${escapeHtml(r.details)}</span></div>` : ''}



    ${r.escalation && r.escalation !== 'Normal' ? `<div class="kv"><span>Escalation</span><span>${escalationPill(r.escalation)}${r.escalatedBy ? ` <span class="muted" style="font-size:.72rem;">by ${escapeHtml(r.escalatedBy)}</span>` : ''}</span></div>` : ''}
    <div class="kv"><span>Logged</span><span>${fmtDateTime(r.createdAt)}</span></div>
    ${r.completedAt ? `<div class="kv"><span>Completed</span><span class="mono">${fmtDateTime(r.completedAt)}</span></div>` : ''}
    ${r.servedBy ? `<div class="kv"><span>Served By</span><span>${escapeHtml(r.servedBy)}</span></div>` : ''}

    ${linkedQueue ? `<div class="kv"><span>Entry Method</span><span>${linkedQueue.number ? `<span class="pill pill-info">${escapeHtml(linkedQueue.number)}</span> ` : ''}${escapeHtml(entryMethodLabel(linkedQueue))}</span></div>` : ''}
    ${linkedAppt ? `<div class="kv"><span>Appointment</span><span>${escapeHtml(linkedAppt.code)}${linkedAppt.date ? ` &middot; ${linkedAppt.date} ${escapeHtml(UniServeUX.timeLabel(linkedAppt.time))}` : ''}</span></div>` : ''}
    <h4 class="staff-detail-heading">Documents</h4>
    <div class="field"><label>Uploaded Requirements</label>${attachListHtml(files)}</div>
    <h4 class="staff-detail-heading">History</h4>
    ${typeof flowServiceHistory==='function'?flowServiceHistory(r.serviceHistory):''}
    ${feedbackReadoutHtml(linkedQueue)}
    ${r.firstVisit ? `<h5 class="record-subheading">First visit</h5>${timelineBlockHtml(r.firstVisit,linkedAppt,false)}` : linkedQueue ? timelineBlockHtml(linkedQueue, linkedAppt) : ''}
    ${r.pickupStatus?`<h5 class="record-subheading">Pickup visit</h5>${r.pickupVisit?`<div class="kv"><span>Visit ID</span><span class="mono">${escapeHtml(r.pickupVisit.visitId||'—')}</span></div><div class="kv"><span>Queue number</span><span class="mono">${escapeHtml(r.pickupVisit.number||'—')}</span></div><div class="kv"><span>Visit status</span><span>${escapeHtml(r.pickupVisit.status||'—')}</span></div>${timelineBlockHtml(r.pickupVisit,null,false)}${r.pickupStatus==='Claimed'&&r.pickupClaimedBy?`<div class="kv"><span>Released by</span><span>${escapeHtml(r.pickupClaimedBy)}</span></div>`:''}${r.pickupStatus==='Claimed'&&r.pickupIdentityCheck?`<div class="kv"><span>ID checked</span><span>${escapeHtml(r.pickupIdentityCheck)}</span></div>`:''}`:'<p class="field-hint">No pickup visit recorded.</p>'}`:''}
    ${r.waitingTimeMin != null || r.serviceTimeMin != null || r.totalTimeMin != null ? timeMetricsGrid(r.waitingTimeMin, r.serviceTimeMin, r.totalTimeMin) : ''}

    ${caseWorkflowHtml(r,canEscalate)}
    </div>`, buttons);
  if(canEscalate)loadVisitOwners('caseOwner',r.caseOwnerId||currentUser.id);
  if (sensitive) { const m = document.getElementById('activeModal'); if (m) m.dataset.conf = id; }
}
function sendDigitalDocument(id){
  const record=loadDB().transactions.find(t=>t.id===id);if(!record)return;
  openModal(record.digitalDeliveryStatus==='Failed'?'Retry sending soft copy':'Send soft copy','<p class="field-hint">'+(record.digitalDeliveryStatus==='Failed'?'Select the document again to retry delivery. ':'')+'The document will be sent to the verified email associated with this visit.</p><div class="field"><label for="digitalDocument">Document</label><input type="file" id="digitalDocument" accept="application/pdf,image/png,image/jpeg"><p class="field-hint">PDF, PNG or JPEG, up to 5 MB.</p></div>',[
    {label:'Cancel',cls:'btn-ghost',action:closeModal},
    {label:'Send document',cls:'btn-primary',action:async()=>{const file=document.getElementById('digitalDocument')?.files?.[0];if(!file){toast('Choose a document.','err');return;}if(file.size>5*1024*1024||!['application/pdf','image/png','image/jpeg'].includes(file.type)){toast('Use a PDF, PNG or JPEG up to 5 MB.','err');return;}const button=document.getElementById('modalBtn1');if(button)button.disabled=true;try{const attachment=await readFileAsDataURL(file);await SharedAppointments.request('/service-records/'+encodeURIComponent(id)+'/digital-document','POST',{name:attachment.name,dataUrl:attachment.dataUrl});await SharedAppointments.reloadRecords();closeModal();renderTxnCard(true);toast('Soft-copy email queued.','ok');}catch(e){toast(escapeHtml(e.message),'err');if(button)button.disabled=false;}}}
  ]);
}
function pickupRecordAction(id,status) {
  const record=loadDB().transactions.find(t=>t.id===id);if(!record)return;
  if(!['Preparing','Ready'].includes(status))return;
  openModal(status==='Preparing'?'For preparation':'Ready for pickup',status==='Preparing'?'<p class="field-hint">Add this document to pending documents. Mark it ready when it can be collected.</p>':'<p class="field-hint">Confirm the document is ready. The visitor will be notified by email if an address is available.</p>',[
    {label:'Cancel',cls:'btn-ghost',action:closeModal},
    {label:status==='Preparing'?'Add to pending':'Mark ready',cls:'btn-primary',action:async()=>{try{const result=await SharedAppointments.request('/service-records/'+encodeURIComponent(id)+'/pickup','PATCH',{status});await SharedAppointments.reloadRecords();closeModal();if(state_view==='transactions')renderTxnCard(true);const message=status==='Preparing'?'Document added to preparation.':(result.emailQueued?'Document ready. Notification email queued.':result.emailAvailable?'Document ready. No new email was queued.':'Document ready. No email address is available; notify the visitor another way.');toast(message,status==='Ready'&&!result.emailAvailable?'warn':'ok');}catch(e){toast(escapeHtml(e.message),'err');}}}
  ]);
}
async function openPickupTransaction(id) {
  try { await SharedAppointments.reloadRecords(); if(!loadDB().transactions.some(t=>t.id===id))throw Error('The original record is unavailable.'); closeModal(); openTxnDetail(id); }
  catch(e) { toast(escapeHtml(e.message),'err'); }
}
function printTransaction(id) {
  if (!reportOutputActive) return authorizedReportOutput({kind:'transaction',id,includeConf:isConfidentialTxn(loadDB().transactions.find(t=>t.id===id))},()=>printTransactionSnapshot(id));
  return printTransactionSnapshot(id);
}
function printTransactionSnapshot(id) {
  const db = loadDB(), r = db.transactions.find(x => x.id === id);
  if (!r) { toast('Transaction not found.', 'err'); return; }
  if (isTxnLocked(r)) { requireConfUnlock(r, () => printTransaction(id)); return; }
  const sensitive = isConfidentialTxn(r), linkedQueue = r.queueId ? db.queues.find(x => x.id === r.queueId) : null, linkedAppt = r.appointmentId ? db.appointments.find(x => x.id === r.appointmentId) : null;
  const files = txnRequirements(db, r), isVisit = !!(linkedQueue || r.visitId), cg = '<colgroup><col style="width:32%"><col style="width:68%"></colgroup>';
  printInjected(`
    ${reportLetterhead()}
    <div class="doc-title-block"><h2>Transaction Report</h2></div>
    <table class="doc-meta-table"><colgroup><col style="width:17%"><col style="width:33%"><col style="width:17%"><col style="width:33%"></colgroup>
      <tr><th>Transaction No.</th><td>${escapeHtml(r.code)}</td><th>Date Generated</th><td>${fmtDateTime(new Date())}</td></tr></table>
    <table class="doc-form-table"><caption>I. Requestor Details</caption>${cg}
      <tr><th>Full Name</th><td>${escapeHtml(r.name)}</td></tr><tr><th>Type</th><td>${escapeHtml(r.type || '—')}</td></tr><tr><th>ID Number</th><td>${escapeHtml(r.idNumber || '—')}</td></tr>
      ${r.section ? `<tr><th>Section / Org</th><td>${escapeHtml(r.section)}</td></tr>` : ''}</table>
    <table class="doc-form-table"><caption>II. Service Details</caption>${cg}
      <tr><th>Service</th><td>${escapeHtml(serviceLabel(db, r.service))}</td></tr>
      ${!isVisit && r.details ? `<tr><th>Details</th><td>${escapeHtml(r.details)}</td></tr>` : ''}
      <tr><th>Status</th><td>${escapeHtml(r.status)}</td></tr>
      ${r.pickupStatus?`<tr><th>Document pickup</th><td>${escapeHtml(documentPickupLabel(r.pickupStatus))}</td></tr>${r.pickupUpdatedAt?`<tr><th>Document status updated</th><td>${fmtDateTime(r.pickupUpdatedAt)}</td></tr>`:''}${r.pickupStatus==='Claimed'&&r.pickupClaimedBy?`<tr><th>Released by</th><td>${escapeHtml(r.pickupClaimedBy)}</td></tr>`:''}${r.pickupStatus==='Claimed'&&r.pickupIdentityCheck?`<tr><th>Identity check</th><td>${escapeHtml(r.pickupIdentityCheck)}</td></tr>`:''}`:''}
      ${r.visitId ? `<tr><th>Visit ID</th><td>${escapeHtml(r.visitId)}</td></tr>` : ''}
      ${linkedQueue ? `<tr><th>Entry</th><td>${linkedQueue.number ? escapeHtml(linkedQueue.number) + ' ' : ''}(${escapeHtml(entryMethodLabel(linkedQueue))})</td></tr>` : ''}
      ${linkedAppt ? `<tr><th>Appointment</th><td>${escapeHtml(linkedAppt.code)}${linkedAppt.date ? ` &middot; ${linkedAppt.date} ${escapeHtml(UniServeUX.timeLabel(linkedAppt.time))}` : ''}</td></tr>` : ''}
      <tr><th>Served By</th><td>${escapeHtml(r.servedBy || '—')}</td></tr><tr><th>Logged</th><td>${fmtDateTime(r.createdAt)}</td></tr>
      ${linkedQueue ? timelinePrintRows(linkedQueue, linkedAppt) : ''}
      ${r.completedAt ? `<tr><th>Completed</th><td>${fmtDateTime(r.completedAt)}</td></tr>` : ''}
      ${r.waitingTimeMin != null ? `<tr><th>Waiting Time</th><td>${fmtMinutes(r.waitingTimeMin)}</td></tr>` : ''}
      ${r.serviceTimeMin != null ? `<tr><th>Service Time</th><td>${fmtMinutes(r.serviceTimeMin)}</td></tr>` : ''}
      ${r.totalTimeMin != null ? `<tr><th>Total Visit Time</th><td>${fmtMinutes(r.totalTimeMin)}</td></tr>` : ''}</table>
    ${r.pickupStatus?`<table class="doc-form-table"><caption>Pickup visit</caption>${cg}${r.pickupVisit?`<tr><th>Visit ID</th><td>${escapeHtml(r.pickupVisit.visitId||'—')}</td></tr><tr><th>Queue number</th><td>${escapeHtml(r.pickupVisit.number||'—')}</td></tr><tr><th>Visit status</th><td>${escapeHtml(r.pickupVisit.status||'—')}</td></tr>${[['Checked in',r.pickupVisit.checkedInAt],['Called',r.pickupVisit.calledAt],['Service started',r.pickupVisit.servingAt],['Completed',r.pickupVisit.completedAt]].map(([label,time])=>`<tr><th>${label}</th><td>${time?fmtDateTime(time):'—'}</td></tr>`).join('')}`:'<tr><th>Pickup visit</th><td>No pickup visit recorded.</td></tr>'}</table>`:''}
    <table class="doc-form-table"><caption>III. Uploaded Requirements</caption>${cg}
      ${files.length ? files.map((f, i) => `<tr><th>File ${i + 1}</th><td>${escapeHtml(f.name)} &mdash; ${fmtFileSize(f.size)}</td></tr>`).join('') : `<tr><th>Files</th><td><em>No files were uploaded with this visit.</em></td></tr>`}</table>
    ${completedVisitPrintDetails(db,linkedQueue,r)}
    ${reportSignatureBlock('Served by', 'Verified by, Head, Office of Student Services')}
    <p class="doc-footnote">This report was generated by the OSS UniServe system.</p>`);
  const db2 = loadDB();
  logActivity(db2, currentUser, `Printed ${sensitive ? 'confidential ' : ''}transaction report ${r.code}`);
  saveDB(db2);
}

function askIncludeConf(confCount, cb, reportGate) {
  const buttons = [{label:'Print report',cls:'btn-primary',action:()=>{closeModal();cb(false);}}];
  openModal('Print report', '<div class="log-print-options"><p>This report hides confidential names and personal details. Totals include all transactions.</p><p class="field-hint">With approved access, you can print confidential details separately.</p></div>', buttons);
}
function printTxnReport(serviceKey, which, includeConf) {
  const db = loadDB(), range = which === 'txn' ? RANGES.txn : { from: '', to: '' }, svc = serviceKey ? findService(db, serviceKey) : null;
  const title = svc ? svc.label : 'All Services', period = escapeHtml(rangeLabel(range));
  const gated = !!serviceKey && (loadDB().services.find(s=>s.key===serviceKey)?.confidential ?? CONFIDENTIAL_SERVICES.includes(serviceKey));
  if (includeConf === undefined) {
    const n = db.transactions.filter(t => (!serviceKey || t.service === serviceKey) && inRange(t.createdAt, range) && isConfidentialTxn(t)).length;
    askIncludeConf(n, inc => printTxnReport(serviceKey, which, inc), gated ? {id:'svc:'+serviceKey,code:title,service:serviceKey} : undefined); return;
  }
  if (!reportOutputActive) return authorizedReportOutput({kind:serviceKey?'service':'combined',serviceKey:serviceKey||null,includeConf:!!includeConf},()=>printTxnReport(serviceKey,which,includeConf));
  const all = db.transactions.filter(t => (!serviceKey || t.service === serviceKey) && inRange(t.createdAt, range)).sort((a, b) => a.createdAt - b.createdAt);
  const listAll = !!includeConf, confCount = listAll ? 0 : all.filter(isConfidentialTxn).length, rows = listAll ? all : all.filter(t => !isConfidentialTxn(t)), total = all.length;
  const ORDER = ['Completed', 'Approved', 'Processing', 'Pending', 'Rejected'], sc = {}; ORDER.forEach(s => sc[s] = 0);
  all.forEach(t => { if (sc[t.status] !== undefined) sc[t.status]++; });
  const pct = n => total ? Math.round(n / total * 100) : 0, rate = pct(sc.Completed);
  const walkIns = all.filter(t => t.entryMethod && t.entryMethod !== 'Scheduled').length, sched = all.filter(t => t.entryMethod === 'Scheduled').length;
  const avgOf = k => averageReportMetric(all,k);
  const byService = db.services.map(s => ({ label: s.label, count: all.filter(t => t.service === s.key).length })).filter(r => r.count).sort((a, b) => b.count - a.count);
  const cg = '<colgroup>'+Array.from({length:13},()=>'<col>').join('')+'</colgroup>';
  printInjected(`${reportLetterhead()}
    <div class="report-title-block"><h2>Transaction Report &mdash; ${escapeHtml(title)}</h2><div class="report-meta"><span>Period: ${period}</span><span>Generated: ${fmtDateTime(new Date())} by ${escapeHtml(currentUser.fullName)}</span></div></div>
    ${all.some(isConfidentialTxn)?'<p class="doc-footnote"><strong>Confidential access: '+(listAll?'Unlocked for this authorized report.':'Locked. Private details are excluded; confidential records are counted only.')+'</strong></p>':''}
    ${svc ? `<div class="rpt-section"><h3 class="rpt-h">Service Information</h3>
      <table class="doc-form-table"><colgroup><col style="width:24%"><col style="width:76%"></colgroup>
        <tr><th>Service</th><td>${escapeHtml(svc.label)}</td></tr>
        ${svc.desc ? `<tr><th>Description</th><td>${escapeHtml(svc.desc)}</td></tr>` : ''}
        <tr><th>Requirements</th><td>${svc.requirements && svc.requirements.length ? svc.requirements.map(escapeHtml).join('; ') : 'None required'}</td></tr></table></div>` : ''}
    <div class="rpt-section"><h3 class="rpt-h">Summary</h3><div class="stat-grid rpt-stat-grid">
      <div class="rpt-stat"><div class="rpt-stat-lbl">Total Transactions</div><div class="rpt-stat-val">${total}</div></div>
      <div class="rpt-stat"><div class="rpt-stat-lbl">Completed</div><div class="rpt-stat-val">${sc.Completed}</div></div>
      <div class="rpt-stat"><div class="rpt-stat-lbl">Pending / Processing</div><div class="rpt-stat-val">${sc.Pending + sc.Processing}</div></div>
      <div class="rpt-stat"><div class="rpt-stat-lbl">Completion Rate</div><div class="rpt-stat-val">${rate}%</div></div></div>
      <div class="stat-grid rpt-stat-grid">
      <div class="rpt-stat"><div class="rpt-stat-lbl">Walk-in / Scheduled</div><div class="rpt-stat-val" style="font-size:1.15rem;">${walkIns} / ${sched}</div></div>
      <div class="rpt-stat"><div class="rpt-stat-lbl">Avg. Waiting Time</div><div class="rpt-stat-val" style="font-size:1.15rem;">${reportDuration(avgOf('waitingTimeMin'))}</div></div>
      <div class="rpt-stat"><div class="rpt-stat-lbl">Avg. Service Time</div><div class="rpt-stat-val" style="font-size:1.15rem;">${reportDuration(avgOf('serviceTimeMin'))}</div></div>
      <div class="rpt-stat"><div class="rpt-stat-lbl">Avg. Total Visit</div><div class="rpt-stat-val" style="font-size:1.15rem;">${reportDuration(avgOf('totalTimeMin'))}</div></div></div></div>
    <div class="rpt-section rpt-grid-2"><div class="rpt-table-wrap"><h3 class="rpt-h">Status Breakdown</h3><table class="rpt-table"><colgroup><col style="width:50%"><col style="width:25%"><col style="width:25%"></colgroup><thead><tr><th>Status</th><th>Count</th><th>%</th></tr></thead>
        <tbody>${ORDER.map(s => `<tr><td>${s}</td><td>${sc[s]}</td><td>${pct(sc[s])}%</td></tr>`).join('')}<tr class="rpt-total-row"><td>Total</td><td>${total}</td><td>${total ? '100%' : '0%'}</td></tr></tbody></table></div>
      ${!svc ? `<div class="rpt-table-wrap"><h3 class="rpt-h">By Service</h3><table class="rpt-table"><colgroup><col style="width:64%"><col style="width:18%"><col style="width:18%"></colgroup><thead><tr><th>Service</th><th>Count</th><th>%</th></tr></thead>
        <tbody>${byService.length ? byService.map(r => `<tr><td>${escapeHtml(r.label)}</td><td>${r.count}</td><td>${pct(r.count)}%</td></tr>`).join('') : '<tr class="empty-row"><td colspan="3">No transactions.</td></tr>'}</tbody></table></div>` : '<div></div>'}</div>
    <div class="rpt-section"><h3 class="rpt-h">Document pickup</h3><p class="rpt-desc">Current document status for transactions logged in this period.</p><div class="rpt-table-wrap"><table class="rpt-table"><thead><tr><th>Status</th><th>Documents</th></tr></thead><tbody>${documentPickupCounts(all).map(([label,count])=>`<tr><td>${escapeHtml(label)}</td><td>${count}</td></tr>`).join('')}</tbody></table></div></div>
    <div class="rpt-section"><h3 class="rpt-h">Detailed Transaction Log</h3>
      <div class="rpt-desc">${rows.length} record${rows.length === 1 ? '' : 's'} itemized &mdash; ${period}, sorted by date logged${confCount ? ` &mdash; ${confCount} record${confCount === 1 ? '' : 's'} counted in the totals above but not listed` : ''}</div>
      <div class="rpt-table-wrap"><table class="rpt-table">${cg}
        <thead><tr><th>#</th><th>Code</th><th>Name</th><th>Type</th><th>ID Number</th><th>Visit ID</th><th>Queue No.</th><th>Entry</th><th>Status</th><th>Document</th><th>Served By</th><th>Logged</th><th>Total Time</th></tr></thead>
        <tbody>${rows.length ? rows.map((t, i) => `<tr><td class="mono">${i + 1}</td><td class="mono">${escapeHtml(t.code)}</td><td>${escapeHtml(t.name)}</td><td class="nw">${escapeHtml(t.type || '—')}</td><td class="mono">${escapeHtml(t.idNumber || '—')}${t.section ? `<br>${escapeHtml(t.section)}` : ''}</td><td class="mono">${escapeHtml(t.visitId || '—')}</td><td class="mono nw">${escapeHtml(t.queueNumber || '—')}</td><td class="nw">${escapeHtml(t.entryMethod || '—')}</td><td class="nw">${escapeHtml(t.status)}</td><td>${escapeHtml(documentPickupLabel(t.pickupStatus))}</td><td>${escapeHtml(t.servedBy || '—')}</td><td class="mono">${fmtDate(t.createdAt)}<br>${fmtTime(t.createdAt)}</td><td>${fmtMinutes(t.totalTimeMin)}</td></tr>`).join('') : `<tr class="empty-row"><td colspan="13">${confCount ? 'The records in this period are not listed.' : 'No transactions recorded for this period.'}</td></tr>`}</tbody></table></div></div>
    ${reportSignatureBlock()}
    <p class="doc-footnote">This report was generated by the OSS UniServe system.</p>`);
  logActivity(db, currentUser, `Printed transaction report &mdash; ${escapeHtml(title)} (${total} record${total === 1 ? '' : 's'}${includeConf ? ', confidential records listed by name' : ''})`, { category: 'Transactions' });
  saveDB(db);
}

function renderFeedback() {
  const db = loadDB(), when = q => new Date(q.completedAt || q.createdAt);
  const rows = feedbackStats(db).rows.filter(q => inRange(when(q), RANGES.fb)).sort((a, b) => when(b) - when(a));
  const avg = rows.length ? (rows.reduce((s, q) => s + q.feedback.rating, 0) / rows.length).toFixed(1) : '—';
  document.getElementById('content').innerHTML = `
    <div class="stat-grid">
      <div class="stat-card"><div class="lbl">Responses</div><div class="val">${rows.length}</div></div>
      <div class="stat-card"><div class="lbl">Average Rating</div><div class="val">${avg}</div></div>
      <div class="stat-card"><div class="lbl">Satisfied (4&ndash;5 stars)</div><div class="val">${rows.filter(q => q.feedback.rating >= 4).length}</div></div></div>
    <div class="card"><div class="card-head"><div><h3>Visitor Feedback</h3><div class="desc">${escapeHtml(rangeLabel(RANGES.fb))}</div></div></div>
      <div class="filter-bar">${dateRangeHtml('fb')}</div>
      <div class="table-wrap"><table><thead><tr><th>#</th><th>Visit</th><th>Visitor</th><th>Service</th><th>Rating</th><th>Comment</th><th>Date</th></tr></thead>
      <tbody>${rows.length ? rows.map((q, i) => {
        const txn = q.transactionId ? db.transactions.find(t => t.id === q.transactionId) : null, locked = !!txn && isTxnLocked(txn);
        return `<tr><td class="row-num">${i + 1}</td><td class="mono">${escapeHtml(q.visitId || q.number)}</td><td>${escapeHtml(locked ? maskName(q.name) : (q.name || '—'))}</td><td>${escapeHtml(serviceQueueLabel(db, q))}</td>
          <td><span class="fb-readout"><span class="stars">${STARS(q.feedback.rating)}</span></span></td>
          <td class="fb-comment-cell">${locked ? '<span class="muted">Hidden</span>' : (q.feedback.comment ? feedbackCommentHtml(q.id, q.feedback.comment) : '<span class="muted">&mdash;</span>')}</td><td class="muted nw">${fmtDateTime(when(q))}</td></tr>`;
      }).join('') : '<tr class="empty-row"><td colspan="7">No feedback in this date range.</td></tr>'}</tbody></table></div></div>`;
}

function renderServicesManage() {
  document.getElementById('content').innerHTML = `<div class="card"><div class="card-head"><div><h3>Service Catalog</h3></div><button class="btn btn-primary btn-sm" onclick="openServiceForm()">${icon('plus', 14)} Create service</button></div><div class="card-pad"><div class="svc-manage-grid" id="svcManageGrid"></div></div></div>`;
  renderSvcManageGrid();
}
function renderSvcManageGrid() {
  const db = loadDB(), grid = document.getElementById('svcManageGrid');
  if (!db.services.length) { grid.innerHTML = `<div class="helper-empty">${icon('folder', 30)}<p>No services yet. Create one to get started.</p></div>`; return; }
  grid.innerHTML = db.services.map(s => `<div class="svc-manage-card">
    <div class="top"><span class="ic">${icon(s.icon || 'home', 18)}</span><div style="display:flex; gap:6px;"><button class="icon-btn" title="Edit" onclick="openServiceForm('${s.key}')">${icon('edit', 14)}</button><button class="icon-btn" title="Delete" onclick="deleteService('${s.key}')">${icon('trash', 14)}</button></div></div>
    <h4>${escapeHtml(s.label)}</h4><div class="desc-txt">${escapeHtml(s.desc || '')}</div>
    <div class="req-mini">${s.requirements && s.requirements.length ? s.requirements.length + ' requirement(s): ' + s.requirements.map(escapeHtml).join(', ') : 'No requirements set'}</div>
    ${(s.templates || []).length ? `<div class="req-mini">${icon('paperclip', 11)} ${s.templates.length} downloadable form(s)</div>` : ''}
    ${(s.examples || []).length ? `<div class="req-mini">${icon('paperclip', 11)} ${s.examples.length} filled-out example(s)</div>` : ''}
    <div class="req-mini mono">${countTxnForService(db, s.key)} transaction(s) logged</div></div>`).join('');
}
let svcFormTemplates = [];
let svcFormExamples = [];
const TPL_MAX = 2 * 1024 * 1024;
async function handleTemplateFiles(el) {
  const files = Array.from(el.files || []);
  el.value = '';
  for (const f of files) {
    if (f.size > TPL_MAX) { toast(`"${escapeHtml(f.name)}" is over 2 MB.`, 'err'); continue; }
    if (svcFormTemplates.some(t => t.name.toLowerCase() === f.name.toLowerCase())) { toast(`"${escapeHtml(f.name)}" is already added.`, 'err'); continue; }
    try { svcFormTemplates.push(await readFileAsDataURL(f)); } catch (e) { toast('Could not read that file.', 'err'); }
  }
  renderSvcTplList();
}
function removeSvcTpl(i) { svcFormTemplates.splice(i, 1); renderSvcTplList(); }
function renderSvcTplList() {
  const w = document.getElementById('svcTplList');
  if (w) w.innerHTML = svcFormTemplates.map((t, i) => `<span class="attach-preview-chip">${icon('paperclip', 11)}<span class="fname">${escapeHtml(t.name)}</span>${Number.isFinite(t.size)?`<span class="fsize">${fmtFileSize(t.size)}</span>`:''}<button type="button" onclick="removeSvcTpl(${i})" aria-label="Remove ${escapeHtml(t.name)}">${icon('x', 11)}</button></span>`).join('');
}
async function handleServiceExamples(el) {
  const files=Array.from(el.files||[]);el.value='';
  for(const file of files){
    if(svcFormExamples.length>=10){toast('You can add up to 10 examples.','err');break;}
    const docx=/\.docx$/i.test(file.name)&&['','application/zip','application/vnd.openxmlformats-officedocument.wordprocessingml.document'].includes(file.type);
    if(file.size>TPL_MAX||(!docx&&!['application/pdf','image/png','image/jpeg'].includes(file.type))){toast('Use a PDF, DOCX, PNG or JPEG up to 2 MB.','err');continue;}
    if(svcFormExamples.some(item=>item.name.toLowerCase()===file.name.toLowerCase())){toast('That example is already added.','err');continue;}
    try{const example=await readFileAsDataURL(file);if(docx)example.dataUrl=example.dataUrl.replace(/^data:[^;]*;base64,/,'data:application/vnd.openxmlformats-officedocument.wordprocessingml.document;base64,');svcFormExamples.push(example);}catch(_){toast('Could not read that example.','err');}
  }
  renderServiceExamples();
}
function removeServiceExample(index){svcFormExamples.splice(index,1);renderServiceExamples();}
function renderServiceExamples(){
  const list=document.getElementById('svcExampleList');if(!list)return;
  list.innerHTML=svcFormExamples.map((file,index)=>`<span class="attach-preview-chip">${icon('paperclip',11)}<span class="fname">${escapeHtml(file.name)}</span>${Number.isFinite(file.size)?`<span class="fsize">${fmtFileSize(file.size)}</span>`:''}<button type="button" onclick="removeServiceExample(${index})" aria-label="Remove ${escapeHtml(file.name)}">${icon('x',11)}</button></span>`).join('');
}
function numberServiceRequirements(textarea) {
  const value=textarea.value;
  if(!value)return;
  const caret=textarea.selectionStart,before=value.slice(0,caret),lineIndex=before.split('\n').length-1;
  const oldLine=before.split('\n').pop(),oldPrefix=oldLine.match(/^\s*\d+[.)]\s*/)?.[0].length||0;
  const contentColumn=Math.max(0,oldLine.length-oldPrefix);
  const lines=value.split('\n').map(line=>line.replace(/^\s*\d+[.)]\s*/,''));
  const numbered=lines.map((line,index)=>(index+1)+'. '+line);
  textarea.value=numbered.join('\n');
  const nextCaret=numbered.slice(0,lineIndex).reduce((sum,line)=>sum+line.length+1,0)+String(lineIndex+1).length+2+contentColumn;
  textarea.setSelectionRange(nextCaret,nextCaret);
}
async function openServiceForm(key) {
  const db = loadDB();
  let editing = null;
  if(key){
    if(!db.services.some(s=>s.key===key)){toast('Service not found. Refresh the service list.','err');return;}
    try{
      const result=await SharedAppointments.request('/services/'+encodeURIComponent(key));
      editing=result.service;
      if(!editing||editing.key!==key||['templates','examples'].some(field=>!Array.isArray(editing[field]??[])||(editing[field]??[]).some(file=>typeof file.dataUrl!=='string'||!file.dataUrl)))throw Error('Service files could not be loaded. Please try again.');
      if(state_view!=='services')return;
    }catch(error){toast(escapeHtml(error.message||'Could not load the service. Please try again.'),'err');return;}
  }
  svcFormTemplates = editing && editing.templates ? editing.templates.map(t => ({ ...t })) : [];
  svcFormExamples = editing && editing.examples ? editing.examples.map(t => ({ ...t })) : [];
  openModal(editing ? 'Edit service' : 'Create service', `
    <div class="field"><label>Service Name</label><input id="mSvcLabel" value="${editing ? escapeHtml(editing.label) : ''}" placeholder="e.g. Good Moral Character"></div>
    <div class="field"><label>Short Description</label><textarea id="mSvcDesc" placeholder="Shown as the card blurb on the visitor portal">${editing ? escapeHtml(editing.desc || '') : ''}</textarea></div>
    <div class="field"><label for="mSvcNotice">Service announcement</label><textarea id="mSvcNotice" maxlength="1000" placeholder="Optional notice or deadline for visitors">${escapeHtml(editing?.announcement || '')}</textarea></div>
    <div class="field"><label>Requirements</label><textarea id="mSvcReq" placeholder="1. Valid School ID">${editing ? escapeHtml((editing.requirements || []).map((requirement,index)=>(index+1)+'. '+requirement).join('\n')) : ''}</textarea></div>
    <div class="field"><label>Downloadable forms <span class="muted" style="font-weight:400;">(optional)</span></label>
      <input type="file" id="mSvcFiles" multiple accept=".pdf,.doc,.docx,.xls,.xlsx,image/*" onchange="handleTemplateFiles(this)">
      <div id="svcTplList"></div><div class="field-hint">PDF, DOC, DOCX, XLS, XLSX, or image files. Up to 2 MB each.</div></div>
    <div class="field"><label for="mSvcExamples">Filled-out examples <span class="muted" style="font-weight:400;">(optional)</span></label>
      <input type="file" id="mSvcExamples" multiple accept=".pdf,.docx,.png,.jpg,.jpeg,application/pdf,application/vnd.openxmlformats-officedocument.wordprocessingml.document,image/png,image/jpeg" onchange="handleServiceExamples(this)">
      <div id="svcExampleList"></div><div class="field-hint">PDF, DOCX, PNG, or JPEG files. Up to 2 MB each.</div><div class="field-hint">Up to 10 examples.</div></div>
    ${currentUser.confidentialAccess ? `<div class="field service-privacy-field"><label class="service-privacy-control" for="mSvcConfidential"><input id="mSvcConfidential" type="checkbox" aria-describedby="mSvcPrivacyHint" ${(editing?.confidential ?? CONFIDENTIAL_SERVICES.includes(key)) ? "checked" : ""}> <span>Confidential service</span></label><div id="mSvcPrivacyHint" class="field-hint">Protect existing and new records. Authorized staff only.</div></div>` : ""}
    <div class="field"><label>Icon</label><div class="icon-picker">${ICON_CHOICES.map(ic => `<label><input type="radio" name="mSvcIcon" value="${ic}" ${(editing ? editing.icon : ICON_CHOICES[0]) === ic ? 'checked' : ''}><span>${icon(ic, 18)}</span></label>`).join('')}</div></div>`, [
    { label: 'Cancel', cls: 'btn-ghost', action: closeModal },
    { label: editing ? 'Save changes' : 'Create service', cls: 'btn-primary', action: async () => {
      const label = document.getElementById('mSvcLabel').value.trim();
      if (!label) { toast('Service name is required.', 'err'); return; }
      const privacyInput=document.getElementById('mSvcConfidential'),confidential=privacyInput?privacyInput.checked:(editing?.confidential ?? CONFIDENTIAL_SERVICES.includes(key));
      if(editing && privacyInput && confidential!==(editing.confidential ?? CONFIDENTIAL_SERVICES.includes(key)) && !await UniServeUX.confirm('Change service privacy', confidential?'Protect existing and new records for this service?':'Allow normal staff access to existing and new records for this service?', 'Confirm change'))return;
      const announcement=document.getElementById('mSvcNotice').value.trim();
      const desc = document.getElementById('mSvcDesc').value.trim(), reqs = document.getElementById('mSvcReq').value.split('\n').map(s => s.replace(/^\s*\d+[.)]\s*/, '').trim()).filter(Boolean);
      const iconEl = document.querySelector('input[name="mSvcIcon"]:checked'), iconVal = iconEl ? iconEl.value : 'home', db2 = loadDB();
      if (editing) {
        Object.assign(db2.services.find(s => s.key === editing.key), { label, desc, announcement, requirements: reqs, icon: iconVal, templates: svcFormTemplates, examples:svcFormExamples, confidential });
        logActivity(db2, currentUser, `Updated service "${label}"`);
      } else {
        const k = slugify(label);
        if (db2.services.some(s => s.key === k)) { toast('A service with a similar name already exists.', 'err'); return; }
        db2.services.push({ key: k, label, desc, announcement, requirements: reqs, icon: iconVal, templates: svcFormTemplates, examples:svcFormExamples, confidential });
        logActivity(db2, currentUser, `Created service "${label}"`);
      }
      try { await SharedAppointments.request('/services/'+encodeURIComponent(editing ? editing.key : slugify(label)), 'PUT', {label,desc,announcement,requirements:reqs,icon:iconVal,templates:svcFormTemplates,examples:svcFormExamples,...(privacyInput?{confidential}:{})});saveDB(db2); } catch (e) { toast(escapeHtml(e.message), 'err'); return; }
      closeModal(); renderSvcManageGrid(); renderSidebar();
    } }]);
  document.getElementById('mSvcReq').addEventListener('input',event=>numberServiceRequirements(event.currentTarget));
  renderSvcTplList();
  renderServiceExamples();
}
async function deleteService(key) {
  const db = loadDB(), s = db.services.find(x => x.key === key);
  if (!s) return;
  const used = countTxnForService(db, key);
  if (!await UniServeUX.confirm('Delete service', `Delete "${s.label}"?${used ? ` ${used} existing transaction(s) will keep the label for reference.` : ''}`, 'Delete service')) return;
  try {await SharedAppointments.request('/services/'+encodeURIComponent(key),'DELETE');} catch(error){toast(escapeHtml(error.message),'err');return;}
  db.services = db.services.filter(x => x.key !== key);
  logActivity(db, currentUser, `Deleted service "${s.label}"`);
  if (txnServiceFilter === key) txnServiceFilter = undefined;
  saveDB(db); renderSvcManageGrid(); renderSidebar(); toast('Service deleted.', 'ok');
}

let reportPeriod = 'Daily';
async function renderReports(queueRefresh) {
  const reportDb = loadDB(); if (sweepNoShows(reportDb)) saveDB(reportDb);
  let reportRefreshFailed = false;
  try { if(queueRefresh){if(!await queueRefresh)reportRefreshFailed=true;}else await loadSharedQueue(); } catch (_) { reportRefreshFailed = true; }
  if (state_view !== 'reports') return;
  document.getElementById('content').innerHTML = `
    <div class="card reports-page"><section class="reports-controls no-print"><div class="reports-filter"><span class="reports-filter-label">Report period</span><div class="subnav" aria-label="Report period">${['Daily', 'Weekly', 'Monthly', 'Quarterly'].map(p => `<button class="${p===reportPeriod?'active':''}" aria-pressed="${p===reportPeriod}" onclick="setReportPeriod('${p}',this)">${p}</button>`).join('')}</div><p id="reportRange" class="field-hint"></p></div><div class="reports-heading"><div class="toolbar"><button class="btn btn-primary btn-sm" onclick="printReport()">${icon('print', 14)} Print report</button><button class="btn btn-ghost btn-sm" onclick="downloadReportExcel()">${icon('download', 14)} Download Excel</button></div></div></section>
    <div id="reportOverview" class="reports-overview"></div></div>
    <div id="reportSheet" hidden aria-hidden="true">${reportLetterhead()}
      <div class="report-title-block"><h2 id="repTitle">Daily Transaction Report</h2><div class="report-meta"><span id="repPeriodLbl"></span><span id="repGenLbl"></span></div></div>
      <div id="repBody"></div></div>`;
  renderReportOverview();
  if(reportRefreshFailed)document.getElementById('reportOverview').insertAdjacentHTML('afterbegin','<div class="err-box">Shared queue could not be refreshed. Showing available records. <button class="btn btn-ghost btn-sm" onclick="renderReports()">Retry</button></div>');
}
function reportDuration(minutes) {
  if(typeof minutes!=='number'||!Number.isFinite(minutes)||minutes<0)return 'No timed records';
  const seconds=Math.round(minutes*60);return Math.floor(seconds/60)+' min '+String(seconds%60).padStart(2,'0')+' sec';
}
function reportAppointmentSummary(db,startDate,endDate) {
  const appointments=(db.appointments||[]).filter(a=>a.date&&a.date>=startDate&&a.date<=endDate);
  const rows=[['Awaiting approval','Requested'],['Confirmed','Booked'],['Checked in','Checked-in'],['Completed','Completed'],['Cancelled','Cancelled'],['No-shows','No-show']];
  const unscheduled=(db.appointments||[]).filter(a=>a.status==='Requested'&&!a.date).length;
  return '<section class="card"><div class="card-head"><div><h3>Appointment summary</h3><div class="desc">Scheduled within the selected period</div></div></div><dl class="reports-timing reports-appointments">'+rows.map(([label,status])=>'<div><dt>'+label+'</dt><dd>'+appointments.filter(a=>a.status===status).length+'</dd></div>').join('')+'</dl><p class="reports-note">Unscheduled requests: <strong>'+unscheduled+'</strong> · All dates</p></section>';
}
function renderReportOverview() {
  const db=loadDB(),start=periodStart(reportPeriod),end=new Date();
  const records=db.transactions.filter(t=>new Date(t.createdAt)>=start&&new Date(t.createdAt)<=end);
  const completed=records.filter(t=>t.status==='Completed').length;
  const pending=records.filter(t=>['Pending','Processing'].includes(t.status)).length;
  const services=db.services.map(s=>({label:s.label,count:records.filter(t=>t.service===s.key).length}));
  for(const key of new Set(records.map(t=>t.service)))if(!db.services.some(s=>s.key===key))services.push({label:serviceLabel(db,key),count:records.filter(t=>t.service===key).length});
  services.sort((a,b)=>b.count-a.count||a.label.localeCompare(b.label));
  document.getElementById('reportRange').textContent=fmtDate(start)+' to '+today();
  document.getElementById('reportOverview').innerHTML=`<section class="card reports-summary-card"><div class="card-head"><div><h3>Transaction overview</h3><div class="desc">Transactions logged in the selected period</div></div></div><div class="reports-summary" aria-label="Transaction summary">${[['Transactions',records.length],['Completed',completed],['Pending / processing',pending],['Completion rate',records.length?Math.round(completed/records.length*100)+'%':'—']].map(([label,value])=>`<div><span>${label}</span><strong>${value}</strong></div>`).join('')}</div><p class="reports-summary-note">Completion rate uses transactions logged in this period. Confidential records are included in totals.</p></section>
    <div class="reports-columns"><section class="card"><div class="card-head"><div><h3>Document pickup</h3><div class="desc">Current status for transactions in this period</div></div></div><dl class="reports-timing reports-appointments">${documentPickupCounts(records).map(([label,count])=>`<div><dt>${escapeHtml(label)}</dt><dd>${count}</dd></div>`).join('')}</dl></section>
    <section class="card"><div class="card-head"><div><h3>Visit timing</h3><div class="desc">Recorded times for transactions in this period</div></div></div><dl class="reports-timing">${[['Average wait','waitingTimeMin'],['Average service','serviceTimeMin'],['Average total visit','totalTimeMin']].map(([label,key])=>{const samples=records.filter(t=>typeof t[key]==='number'&&Number.isFinite(t[key])&&t[key]>=0);return `<div><dt>${label}<small>${samples.length} timed record${samples.length===1?'':'s'}</small></dt><dd>${reportDuration(averageReportMetric(records,key))}</dd></div>`;}).join('')}</dl></section>
    ${reportAppointmentSummary(db,fmtDate(start),today())}<section class="card reports-services"><div class="card-head"><div><h3>Service totals</h3><div class="desc">Transactions logged in the selected period</div></div></div><div class="table-wrap"><table><thead><tr><th>Service</th><th class="reports-count">Transactions</th></tr></thead><tbody>${services.map(s=>`<tr><td>${escapeHtml(s.label)}</td><td class="reports-count">${s.count}</td></tr>`).join('')||'<tr><td colspan="2">No services configured.</td></tr>'}</tbody></table></div></section></div>`;
}
let reportIncludeConf = false;
function printReport(includeConf) {
  const sheet = document.getElementById('reportSheet');
  if (!sheet) return;
  if (includeConf === undefined) {
    const start = periodStart(reportPeriod), n = loadDB().transactions.filter(t => t.createdAt >= start && isConfidentialTxn(t)).length;
    askIncludeConf(n, inc => printReport(inc)); return;
  }
  if (!reportOutputActive) return authorizedReportOutput({kind:'combined',includeConf:!!includeConf},()=>printReport(includeConf));
  reportIncludeConf = !!includeConf; buildReport();
  printInjected(sheet.innerHTML, true);
  reportIncludeConf = false; buildReport();
  const db = loadDB(); logActivity(db, currentUser, `Printed ${reportPeriod} report${includeConf ? ' (confidential records listed by name)' : ''}`); saveDB(db);
}
function setReportPeriod(p, el) { reportPeriod = p; document.querySelectorAll('.reports-controls .subnav button').forEach(b => {b.classList.remove('active');b.setAttribute('aria-pressed','false');}); el.classList.add('active');el.setAttribute('aria-pressed','true');renderReportOverview(); }
function periodStart(p) { const d=new Date(today()+'T00:00:00+08:00'),calendar=new Date(today()+'T00:00:00Z');if(p==='Weekly')calendar.setUTCDate(calendar.getUTCDate()-((calendar.getUTCDay()+6)%7));else if(p==='Monthly')calendar.setUTCDate(1);else if(p==='Quarterly'){calendar.setUTCDate(1);calendar.setUTCMonth(Math.floor(calendar.getUTCMonth()/3)*3);}return p==='Daily'?d:new Date(calendar.toISOString().slice(0,10)+'T00:00:00+08:00'); }
function buildReport() {
  const db=loadDB(),start=periodStart(reportPeriod),end=new Date();
  const records=db.transactions.filter(t=>new Date(t.createdAt)>=start&&new Date(t.createdAt)<=end).sort((a,b)=>new Date(a.createdAt)-new Date(b.createdAt));
  const visible=reportIncludeConf?records:records.filter(t=>!isConfidentialTxn(t)),hidden=records.length-visible.length;
  const completed=records.filter(t=>t.status==='Completed').length,pending=records.filter(t=>['Pending','Processing'].includes(t.status)).length;
  const cell=value=>escapeHtml(String(value??'?'));
  const table=(title,headers,rows)=>'<table class="rpt-table compact-report-table"><caption>'+cell(title)+'</caption><thead><tr>'+headers.map(h=>'<th>'+cell(h)+'</th>').join('')+'</tr></thead><tbody>'+rows.map(row=>'<tr>'+row.map(v=>'<td>'+cell(v)+'</td>').join('')+'</tr>').join('')+'</tbody></table>';
  const services=db.services.map(s=>({key:s.key,label:s.label}));
  for(const key of new Set(records.map(t=>t.service)))if(!services.some(s=>s.key===key))services.push({key,label:serviceLabel(db,key)});
  const servicesRows=services.map(s=>[s.label,records.filter(t=>t.service===s.key).length]);
  const statusRows=[...new Set(['Completed','Approved','Processing','Pending','Rejected',...records.map(t=>t.status)])].map(status=>[status,records.filter(t=>t.status===status).length]);
  const scheduled=(db.appointments||[]).filter(a=>a.date&&a.date>=fmtDate(start)&&a.date<=today());
  document.getElementById('repTitle').textContent=reportPeriod+' Transaction Report';
  document.getElementById('repPeriodLbl').textContent='Period: '+fmtDate(start)+' to '+today();
  document.getElementById('repGenLbl').textContent='Generated: '+String(fmtDateTime(end)).replace(/&middot;/g,' / ')+' by '+currentUser.fullName;
  document.getElementById('repBody').innerHTML='<div class="compact-office-report">'+
    table('Summary',['Metric','Value','Metric','Value'],[
      ['Transactions logged',records.length,'Completed',completed],
      ['Pending / processing',pending,'Completion rate',records.length?Math.round(completed/records.length*100)+'%':'?'],
      ['Average waiting time',reportDuration(averageReportMetric(records,'waitingTimeMin')),'Average service time',reportDuration(averageReportMetric(records,'serviceTimeMin'))],
      ['Average total visit',reportDuration(averageReportMetric(records,'totalTimeMin')),'Confidential records',records.filter(isConfidentialTxn).length]
    ])+'<p class="doc-footnote">Completion rate uses transactions logged in this period. Timing averages use valid recorded durations for each metric.'+(hidden?' '+hidden+' confidential record(s) included in totals; identities excluded.':'')+'</p>'+
    table('Service totals',['Service','Transactions'],servicesRows)+
    table('Transaction status',['Status','Transactions'],statusRows)+
    table('Document pickup — current status of transactions logged in this period',['Status','Documents'],documentPickupCounts(records))+
    table('Appointments scheduled in this period',['Status','Appointments'],[['Awaiting approval','Requested'],['Confirmed','Booked'],['Checked in','Checked-in'],['Completed','Completed'],['Cancelled','Cancelled'],['No-shows','No-show']].map(([label,status])=>[label,scheduled.filter(a=>a.status===status).length]))+
    table('Transaction records',['Reference','Visitor','Service','Visit status','Document','Logged','Completed','Handled by'],visible.length?visible.map(t=>[t.code,t.name,serviceLabel(db,t.service),t.status,documentPickupLabel(t.pickupStatus),String(fmtDateTime(t.createdAt)).replace(/&middot;/g,' / '),t.completedAt?String(fmtDateTime(t.completedAt)).replace(/&middot;/g,' / '):'?',t.servedBy||'Not recorded']):[['No accessible transaction records in this period.','','','','','','','']])+
    reportSignatureBlock()+'</div>';
}
function downloadReportExcel() {
  if (!reportOutputActive) return authorizedReportOutput({kind:'combined',includeConf:false},downloadReportExcel);
  const db = loadDB(), start = periodStart(reportPeriod), end = new Date(), txns = db.transactions.filter(t => new Date(t.createdAt) >= start && new Date(t.createdAt) <= end), counts = {};
  db.services.forEach(s => counts[s.key] = 0);
  txns.forEach(t => { counts[t.service] = (counts[t.service] || 0) + 1; });
  const rows = [
    ['Polytechnic University of the Philippines - Santa Maria Campus'], ['Office of Student Services'], [`${reportPeriod} Transaction Report`], [`Period: ${fmtDate(start)} to ${today()}`],
    [`Generated: ${fmtDateTime(new Date()).replace('&middot;', '-')} by ${currentUser.fullName}`], [],
    ['Summary'], ['Total Transactions', txns.length], ['Completed', txns.filter(t => t.status === 'Completed').length], ['Pending', txns.filter(t => t.status === 'Pending').length],
    ['Records not listed (count only)', txns.filter(isConfidentialTxn).length], ['Chat Conversations Started', db.chats.filter(c => new Date(c.createdAt) >= start && new Date(c.createdAt) <= end).length], [],
    ['Breakdown by Service'], ['Service', 'Count'], ...db.services.map(s => [s.label, counts[s.key] || 0]), [],
    ['Document pickup — current status of transactions logged in this period'], ['Status','Documents'], ...documentPickupCounts(txns), [],
    ['Detailed Transaction Log'], ['Code','Name','Visitor type','ID number','Visit ID','Queue number','Service','Visit status','Document','Logged'],
    ...txns.filter(t=>!isConfidentialTxn(t)).map(t=>[t.code,t.name,t.type||'',t.idNumber||'',t.visitId||'',t.queueNumber||'',serviceLabel(db,t.service),t.status,documentPickupLabel(t.pickupStatus),fmtDateTime(t.createdAt)]),
  ];
  const headings=new Set(['Summary','Breakdown by Service','Service','Document pickup — current status of transactions logged in this period','Detailed Transaction Log','Code']);
  SpreadsheetExport.download(`OSS_${reportPeriod}_Report_${today()}.xlsx`,rows,[24,28,20,26,24,20,36,20,22,28],{sheetName:'Admin Report',filter:false,headingRows:rows.flatMap((row,index)=>index===0||headings.has(row[0])?[index]:[])});
  logActivity(db, currentUser, `Downloaded ${reportPeriod} report`); saveDB(db);
  toast('Report downloaded.', 'ok');
}

function renderProfile() {
  const u = currentUser, initials = u.fullName.split(' ').map(s => s[0]).slice(0, 2).join('');
  document.getElementById('content').innerHTML = `
    <div class="card staff-profile-card super-profile-card">
      <div class="profile-head"><div class="profile-avatar">${initials}</div><div><div style="font-weight:700; font-size:1.05rem;">${escapeHtml(u.fullName)}</div><span class="pill pill-gold">${ROLES[u.role].label}</span></div></div>
      <div class="card-pad staff-profile-grid"><section class="staff-profile-details" aria-label="Profile details"><h4 class="profile-section-title">Account details</h4><p class="profile-section-note">Your account information is managed by your Super Admin.</p>
        <div class="field"><label>Full Name</label><input value="${escapeHtml(u.fullName)}" disabled></div>
        <div class="field"><label>Username</label><input value="${escapeHtml(u.username)}" disabled></div>
        <div class="field"><label>Email</label><input value="${escapeHtml(u.email || 'Not set — ask your Super Admin to add one')}" disabled></div>
        <div class="field-hint" style="margin-top:-8px; margin-bottom:14px;">Full name, username and email are managed by your Super Admin.</div>
        </section><section class="staff-profile-password" aria-label="Change password"><h4 class="profile-section-title">Change password</h4><p class="profile-section-note">Use your current password to confirm a new password.</p>
        <div class="field"><label>Current Password</label><div class="profile-password-input"><input id="pfCurrentPass" type="password" autocomplete="current-password"><button type="button" class="profile-pass-toggle" aria-label="Show password" aria-pressed="false" onclick="toggleProfilePassword('pfCurrentPass',this)">${profilePasswordEye(true)}</button></div></div>
        <div class="form-row"><div class="field"><label>New Password</label><div class="profile-password-input"><input id="pfPass" aria-describedby="pfPasswordHint" type="password" placeholder="&bull;&bull;&bull;&bull;&bull;&bull;"><button type="button" class="profile-pass-toggle" aria-label="Show password" aria-pressed="false" onclick="toggleProfilePassword('pfPass',this)">${profilePasswordEye(true)}</button></div></div><div class="field"><label>Confirm New Password</label><div class="profile-password-input"><input id="pfPass2" type="password" placeholder="&bull;&bull;&bull;&bull;&bull;&bull;"><button type="button" class="profile-pass-toggle" aria-label="Show password" aria-pressed="false" onclick="toggleProfilePassword('pfPass2',this)">${profilePasswordEye(true)}</button></div></div></div>
        <p id="pfPasswordHint" class="field-hint" aria-live="polite" style="margin-bottom:10px;">At least 12 characters with uppercase and lowercase letters, a number, and a special character.</p>
        <div class="profile-section-action"><button type="button" class="btn btn-primary" onclick="saveProfile()">Update password</button></div>
      </section></div></div>
<section class="card super-profile-security" aria-label="Account security"><div class="profile-security-heading"><h4 class="profile-section-title">Account security</h4><p class="profile-section-note">Manage how you sign in and where your account is active.</p></div><div class="security-profile-tools"><div class="profile-security-row"><div><span>Active sessions</span><small>Review and sign out of other sessions.</small></div><button type="button" onclick="openSecuritySessions()">View sessions</button></div></div></section>`;
}
async function saveProfile() {
  const pass = document.getElementById('pfPass').value, pass2 = document.getElementById('pfPass2').value;
  if (!pass && !pass2) { toast('Enter a new password to save changes.', 'err'); return; }
  if (pass.length < 12 || pass.length > 72 || !/[A-Z]/.test(pass) || !/[a-z]/.test(pass) || !/[0-9]/.test(pass) || !/[^A-Za-z0-9\s]/.test(pass)) { toast('At least 12 characters with uppercase and lowercase letters, a number, and a special character.', 'err'); return; }
  if (pass !== pass2) { toast('Passwords do not match.', 'err'); return; }
  const db = loadDB(), u2 = db.users.find(x => x.id === currentUser.id);
  try {
    const response = await fetch((globalThis.UniServeConfig?.apiBase||'http://127.0.0.1:8000/api')+'/password', {
      method: 'POST', headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
      body: JSON.stringify({ username: currentUser.username, password: document.getElementById('pfCurrentPass').value, new_password: pass })
    });
    const result = await response.json();
    if (!response.ok) { toast(escapeHtml(Object.values(result.errors||{}).flat().join(' ')||result.message||'Password update failed.'), 'err'); return; }
    Object.assign(u2,result.user);saveSession({...loadSession(),token:result.token,currentUser:result.user});
  } catch (_) { toast('Cannot reach the login service.', 'err'); return; }
  delete u2.password;
  logActivity(db, currentUser, 'Changed own password');
  saveDB(db); currentUser = u2; saveSession({...loadSession(), currentUser: u2 });
  document.getElementById('pfPass').value = ''; document.getElementById('pfPass2').value = '';
  document.getElementById('pfCurrentPass').value = '';
  toast('Password updated.', 'ok');
}

renderSidebar();
document.addEventListener('DOMContentLoaded',()=>{if(!staffNavigationVersion)navigate(sessionStorage.getItem('uniserve_admin_view:'+currentUser.id)||'dashboard');},{once:true});


function toggleIntakeTime() {
  const scheduled = document.getElementById('intakeMode').value === 'scheduled';
  document.getElementById('intakeTimeField').hidden = !scheduled;
  document.getElementById('intakeTime').required = scheduled;
}
