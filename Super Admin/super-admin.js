// Use the shared modal, toast and status controls before page initialization.
UniServeUX.install();
const DB_KEY = 'ossuniserve_db_v1';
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

const QUEUE_AVG_MINUTES = 4;
const DEFAULT_GRACE_MINUTES = 15;
const DEFAULT_NOSHOW_MINUTES = 60;
const AUDIT_CATEGORIES = ['Confidential', 'Authentication', 'Accounts', 'Settings', 'Data', 'Transactions', 'Queue', 'Appointments', 'Messages', 'Feedback', 'Announcements', 'System'];
const AUDIT_MAX_ENTRIES = 2000;
const CONFIDENTIAL_SERVICES = ['incident_report', 'concern', 'scholarship_txn', 'excuse_letter'];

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
    const arr = evaluateArrival(db, a);
    if (arr.status !== 'PastWindow') return;
    Object.assign(a, { status: 'No-show', arrivalStatus: 'NoShow', lateMinutes: arr.lateMinutes, autoNoShow: true });
    logActivity(db, SYSTEM_ACTOR, `Auto-marked ${a.visitId} (${a.code}) as No-Show &mdash; ${fmtMinutes(arr.lateMinutes)} past the scheduled time`, { category: 'Appointments', target: a.visitId });
    changed = true;
  });
  return changed;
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
function escapeHtml(s) { if (s == null) return ''; return String(s).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c])); }
function fmtMinutes(m) {
 if(m==null)return '&mdash;';
 const seconds=Math.max(0,Math.round(Number(m)*60));
 const h=Math.floor(seconds/3600),n=Math.floor(seconds%3600/60),sec=seconds%60;
 return [h?h+' '+'hrs':'',n?n+' '+'mins':'',sec?sec+' '+'secs':''].filter(Boolean).join(' ')||'0 secs';
}
function actionText(s) { return String(s == null ? '' : s).replace(/&mdash;/g, '—').replace(/&middot;/g, '·').replace(/&ndash;/g, '–'); }
function diffFields(before, after, labels) {
  return Object.keys(labels).filter(k => String(before[k] ?? '') !== String(after[k] ?? '')).map(k => ({ field: labels[k], from: before[k] ?? '', to: after[k] ?? '' }));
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
  (db.users || []).forEach(u => { if (u.manageServiceConfidentiality == null) { u.manageServiceConfidentiality = false; changed = true; } });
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
function mkQueue(o) {
  return { id: uid('Q'), visitId: null, number: null, status: 'Waiting', createdAt: new Date(), checkedInAt: new Date(), scheduledAt: null, calledAt: null, servingAt: null, completedAt: null, assignedAdminId: null, assignedAdminName: null, transactionId: null, appointmentId: null, visitorLogId: null, recallCount: 0, isSenior: false, isPWD: false, possibleDuplicate: false, feedback: null, ...o };
}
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
function saveDB(s) { localStorage.setItem(DB_KEY, JSON.stringify(s)); }
function loadSession() { try { return JSON.parse(sessionStorage.getItem('ossuniserve_session') || '{}'); } catch (e) { return {}; } }
function saveSession(o) { sessionStorage.setItem('ossuniserve_session', JSON.stringify(o)); }

function queueRef(q) { return q.number || q.visitId || '\u2014'; }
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
function todaysQueue(db) { const t = today(); return db.queues.filter(q => fmtDate(q.createdAt) === t); }
function visitStart(q) {
  const arrived = new Date(q.checkedInAt || q.createdAt);
  return q.source === 'Appointment' && q.scheduledAt && new Date(q.scheduledAt) > arrived ? new Date(q.scheduledAt) : arrived;
}
function serviceLabel(db, key) { const s = db.services.find(x => x.key === key); return s ? s.label : key; }
function serviceQueueLabel(db, e) { return e.serviceLabel || (e.serviceKey ? serviceLabel(db, e.serviceKey) : 'General Concern'); }
function queueStats(db) {
  const list = todaysQueue(db);
  const done = list.filter(q => q.status === 'Completed');
  const withWait = done.filter(q => q.calledAt);
  const avgWaitMin = withWait.length ? Math.round(withWait.reduce((s, q) => s + (new Date(q.calledAt) - visitStart(q)), 0) / withWait.length / 60000) : null;
  return {
    waiting: list.filter(q => q.status === 'Waiting').length,
    serving: list.filter(q => q.status === 'Serving' || q.status === 'Called').length,
    completedToday: done.length, avgWaitMin, next: callableQueue(db)[0] || null,
  };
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

const STARS = n => '&#9733;'.repeat(n) + '&#9734;'.repeat(5 - n);
function feedbackStats(db) {
  const summary = db.feedbackSummary;
  const csm = db.csmSummary || {};
  return {
    n: summary?.responses ?? 0,
    completed: summary?.completed ?? 0,
    avg: summary?.average ?? null,
    satPct: summary?.satisfactionPercent ?? null,
    rate: summary?.responseRate ?? null,
    withComment: summary?.withComment ?? 0,
    dist: (summary?.distribution || []).map(item => ({label: item.rating + ' star' + (item.rating === 1 ? '' : 's'), count: item.count})),
    csm: {responses: Number(csm.responses)||0,score:csm.overallScore??null,rating:csm.overallRating||'Not measurable',valid:Number(csm.overallValidAnswers)||0,responseRate:csm.responseRate??null},
  };
}
function feedbackDashboardHtml(db) {
  const fs = feedbackStats(db);
  return `<div class="card"><div class="card-head"><div><h3>Service evaluations</h3><div class="desc">Review ARTA CSM v2 results and historical generic feedback separately.</div></div></div></div>
    <div class="card"><div class="card-head"><div><h3>ARTA CSM v2</h3><div class="desc">MC 2023-05 questionnaire summary; N/A responses are excluded from agreement scoring.</div></div></div><div class="stat-grid"><div class="stat-card"><div class="lbl">Responses</div><div class="val">${fs.csm.responses}</div></div><div class="stat-card"><div class="lbl">Overall SQD1–8</div><div class="val">${fs.csm.score==null?'&mdash;':fs.csm.score+'%'}</div></div><div class="stat-card"><div class="lbl">Rating band</div><div class="val">${escapeHtml(fs.csm.rating)}</div></div><div class="stat-card"><div class="lbl">Response rate</div><div class="val">${fs.csm.responseRate==null?'&mdash;':fs.csm.responseRate+'%'}</div></div></div></div>
    <div class="card"><div class="card-head"><div><h3>Historical generic feedback</h3><div class="desc">Legacy three-criterion ratings and comments.</div></div></div></div><div class="stat-grid">
    <div class="stat-card"><div class="lbl">Legacy responses</div><div class="val">${fs.n}</div></div>
    <div class="stat-card"><div class="lbl">Average Rating</div><div class="val">${fs.avg == null ? '&mdash;' : fs.avg.toFixed(1)}</div></div>
    <div class="stat-card"><div class="lbl">Satisfied (4&ndash;5 stars)</div><div class="val">${fs.satPct == null ? '&mdash;' : fs.satPct + '%'}</div></div>
    <div class="stat-card"><div class="lbl">Response Rate</div><div class="val">${fs.rate == null ? '&mdash;' : fs.rate + '%'}</div></div></div>
    <div class="grid-2 grid-even"><div class="card"><div class="card-head"><div><h3>Legacy ratings</h3><div class="desc">Historical generic ratings after completed visits</div></div></div><div class="card-pad">${fs.n ? svgBarChart(fs.dist) : emptyChart('No historical generic feedback.')}</div></div>
    <div class="card"><div class="card-head"><div><h3>Written feedback</h3><div class="desc">Responses that include a comment</div></div></div><div class="card-pad"><div class="stat-card"><div class="lbl">Comments received</div><div class="val">${fs.withComment}</div></div><p class="field-hint">Comment details are available to authorized OSS Admins.</p></div></div></div>`;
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
function auditIntegrity(db) {
  const log = db.activityLog, bad = [];
  let unsealed = 0;
  for (let i = log.length - 1; i >= 0; i--) {
    const e = log[i], older = log[i + 1];
    if (!e.hash) { unsealed++; continue; }
    if (auditDigest(e) !== e.hash) bad.push([e, 'The entry was changed after it was recorded']);
    else if (older && older.hash && e.prev !== older.hash) bad.push([e, 'The link to the previous entry is broken (an entry was removed, inserted or reordered)']);
  }
  return { total: log.length, unsealed, bad };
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
function reportSignatureBlock() {
  return `<div class="rpt-signature-block">
    <div class="rpt-sign-col"><div class="rpt-sign-line"></div><div class="rpt-sign-name">${escapeHtml(currentUser.fullName)}</div><div class="rpt-sign-role">Prepared by, Super Admin</div></div>
    <div class="rpt-sign-col"><div class="rpt-sign-line"></div><div class="rpt-sign-name">&nbsp;</div><div class="rpt-sign-role">Noted by, Head, Office of Student Services</div></div></div>`;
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

function buildTrendBuckets(items, start) {
  const day = 86400000, rangeDays = Math.max(1, Math.round((new Date() - start) / day));
  const unit = rangeDays <= 14 ? 'day' : 'week', bucketMs = unit === 'day' ? day : day * 7;
  const n = Math.max(1, Math.ceil(rangeDays / (bucketMs / day)));
  const buckets = Array.from({ length: n }, (_, i) => ({ start: new Date(start.getTime() + i * bucketMs), count: 0 }));
  items.forEach(t => { const i = Math.min(n - 1, Math.floor((t.createdAt - start) / bucketMs)); if (i >= 0) buckets[i].count++; });
  return { labels: buckets.map(b => fmtDate(b.start).slice(5)), values: buckets.map(b => b.count), unit };
}
function truncateLabel(s, n) { return s.length > n ? s.slice(0, n - 1) + '…' : s; }
function svgLineChart(trend, label, unit = 'transactions', options = {}) { return dashboardTrendChart(trend,label,unit,options); }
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
    eye: 'M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8zM12 15a3 3 0 100-6 3 3 0 000 6z',
    'eye-off': 'M3 9c2 4 5 6 9 6s7-2 9-6M5 12l-2 3M9 14.5l-1 3.5M15 14.5l1 3.5M19 12l2 3',
    dashboard: 'M4 13h6V4H4v9zm0 7h6v-5H4v5zm10 0h6V11h-6v9zm0-16v5h6V4h-6z',
    checkin: 'M9 12l2 2 4-4M5 4h14a2 2 0 012 2v12a2 2 0 01-2 2H5a2 2 0 01-2-2V6a2 2 0 012-2z',
    calendar: 'M8 2v4M16 2v4M3 9h18M5 5h14a2 2 0 012 2v12a2 2 0 01-2 2H5a2 2 0 01-2-2V7a2 2 0 012-2z',
    folder: 'M3 7a2 2 0 012-2h4l2 2h8a2 2 0 012 2v8a2 2 0 01-2 2H5a2 2 0 01-2-2V7z',
    layers: 'M12 2 2 7l10 5 10-5-10-5zM2 12l10 5 10-5M2 17l10 5 10-5',
    star: 'M12 2l3.09 6.26L22 9.27l-5 4.87 1.18 6.88L12 17.77l-6.18 3.25L7 14.14 2 9.27l6.91-1.01L12 2z',
    alert: 'M12 3l9 16H3l9-16zM12 10v4M12 17.5v.01',
    cap: 'M12 3l10 5-10 5L2 8l10-5zM6 11v5c0 1.5 3 3 6 3s6-1.5 6-3v-5',
    idcard: 'M3 5h18v14H3V5zm4 4h.01M7 15h6M14 9h6M14 12h6',
    chart: 'M4 20V10M10 20V4M16 20v-7M22 20H2',
    users: 'M17 21v-2a4 4 0 00-4-4H7a4 4 0 00-4 4v2M13 7a4 4 0 11-8 0 4 4 0 018 0M23 21v-2a4 4 0 00-3-3.87M17 3.13a4 4 0 010 7.75',
    lock: 'M5 11h14v9H5v-9zM8 11V7a4 4 0 118 0v4',
    shield: 'M12 3l8 3v6c0 5-8 9-8 9s-8-4-8-9V6l8-3zM8.5 12l2.5 2.5 4.5-5',
    heartbeat: 'M3 12h4l3-8 4 16 3-8h4',
    search: 'M11 19a8 8 0 100-16 8 8 0 000 16zM21 21l-4.35-4.35',
    sliders: 'M21 4h-7M10 4H3M21 12h-9M8 12H3M21 20h-5M12 20H3M14 2v4M8 10v4M16 18v4',
    plus: 'M12 5v14M5 12h14',
    'chevron-right': 'M9 18l6-6-6-6',
    'chevron-left': 'M15 18l-6-6 6-6',
    'check-circle': 'M22 11.08V12a10 10 0 11-5.93-9.14M9 11l3 3L22 4',
    'circle-alert': 'M12 8v4M12 16h.01M22 12a10 10 0 11-20 0 10 10 0 0120 0z',
    info: 'M12 11v5M12 8h.01M22 12a10 10 0 11-20 0 10 10 0 0120 0z',
    print: 'M6 9V2h12v7M6 18H4a1 1 0 01-1-1v-6a1 1 0 011-1h16a1 1 0 011 1v6a1 1 0 01-1 1h-2M6 14h12v8H6v-8z',
    edit: 'M12 20h9M16.5 3.5a2.12 2.12 0 013 3L7 19l-4 1 1-4 12.5-12.5z',
    trash: 'M3 6h18M8 6V4a1 1 0 011-1h6a1 1 0 011 1v2m2 0v14a1 1 0 01-1 1H7a1 1 0 01-1-1V6h12z',
    x: 'M18 6L6 18M6 6l12 12',
    check: 'M20 6L9 17l-5-5',
    home: 'M3 12l9-9 9 9M5 10v10h14V10',
    bell: 'M18 8a6 6 0 0 0-12 0c0 7-3 7-3 9h18c0-2-3-2-3-9M10 21h4',
    chat: 'M21 15a2 2 0 01-2 2H7l-4 4V5a2 2 0 012-2h14a2 2 0 012 2z',
    userc: 'M12 12a5 5 0 100-10 5 5 0 000 10zM3 21a9 9 0 0118 0',
    ticket: 'M4 8a2 2 0 012-2h12a2 2 0 012 2v2a2 2 0 000 4v2a2 2 0 01-2 2H6a2 2 0 01-2-2v-2a2 2 0 000-4V8zM10 6v2M10 11v2M10 16v2',
    'clipboard-list': 'M16 4h2a2 2 0 012 2v14a2 2 0 01-2 2H6a2 2 0 01-2-2V6a2 2 0 012-2h2M9 2h6v4H9zM8 11h.01M12 11h4M8 16h.01M12 16h4',
    megaphone: 'M3 11v2a2 2 0 002 2h1l3 5 1-1-1-4h5l6 4V6l-6 4H6a2 2 0 00-2 2z',
    log: 'M4 4h16v16H4V4zM8 8h8M8 12h8M8 16h5',
    download: 'M12 3v12M7 10l5 5 5-5M4 21h16',
    upload: 'M12 16V4M7 9l5-5 5 5M4 20h16',
    gear: 'M12 15a3 3 0 100-6 3 3 0 000 6zM19.4 15a1.65 1.65 0 00.33 1.82l.06.06a2 2 0 11-2.83 2.83l-.06-.06a1.65 1.65 0 00-1.82-.33 1.65 1.65 0 00-1 1.51V21a2 2 0 01-4 0v-.09a1.65 1.65 0 00-1-1.51 1.65 1.65 0 00-1.82.33l-.06.06a2 2 0 11-2.83-2.83l.06-.06a1.65 1.65 0 00.33-1.82 1.65 1.65 0 00-1.51-1H3a2 2 0 010-4h.09a1.65 1.65 0 001.51-1 1.65 1.65 0 00-.33-1.82l-.06-.06a2 2 0 112.83-2.83l.06.06a1.65 1.65 0 001.82.33H9a1.65 1.65 0 001-1.51V3a2 2 0 014 0v.09a1.65 1.65 0 001 1.51 1.65 1.65 0 001.82-.33l.06-.06a2 2 0 112.83 2.83l-.06.06a1.65 1.65 0 00-.33 1.82V9a1.65 1.65 0 001.51 1H21a2 2 0 010 4h-.09a1.65 1.65 0 00-1.51 1z',
    dots: 'M12 5v.01M12 12v.01M12 19v.01',
  }[name] || 'M12 2v20';
  return `<svg width="${size}" height="${size}" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">${p.split('M').filter(Boolean).map(seg => `<path d="M${seg}"/>`).join('')}</svg>`;
}
function setTheme(t) { localStorage.setItem('ossuniserve_theme', t); document.documentElement.setAttribute('data-theme', t); document.querySelectorAll('[data-theme-btn]').forEach(b => b.classList.toggle('active', b.dataset.themeBtn === t)); }
setTheme(localStorage.getItem('ossuniserve_theme') || 'light');

const cachedStaffSession = loadSession();
let currentUser = cachedStaffSession.currentUser || { id: '', fullName: '', role: 'SUPER_ADMIN', active: false };
window.staffSessionReady = (async function guard() {
  const verified = await window.UniServeStaffPageAuth.requireRole('SUPER_ADMIN');
  if (!verified) return false;
  currentUser = verified;
  const db = loadDB();
  db.users = db.users.filter(user => user.id !== verified.id).concat(verified);
  saveDB(db);
  document.documentElement.classList.remove('staff-auth-pending');
  return true;
})();
window.UniServeStaffPageAuth.protectHistory('SUPER_ADMIN', verified => {
  currentUser = verified;
  const db = loadDB();
  db.users = db.users.filter(user => user.id !== verified.id).concat(verified);
  saveDB(db);
});
function endSession(reason) {
  sessionStorage.removeItem('ossuniserve_session');
  sessionStorage.removeItem('uniserve_staff_navigation_started');
  sessionStorage.removeItem('uniserve_pending_staff_module');
  if (reason) sessionStorage.setItem('ossuniserve_notice', reason);
  location.replace('../Landing/landing.html#staff-login');
}
function doLogout() {
  openModal('Log Out?', '<p class="logout-confirm-copy">Are you sure you want to log out?</p>', [
    { label: 'Cancel', cls: 'btn-ghost', action: closeModal },
    { label: 'Log Out', cls: 'btn-primary', action: () => {
      const db = loadDB();
      logActivity(db, currentUser, 'Logged out', { category: 'Authentication' });
      saveDB(db);
      closeModal();
      endSession();
    } }
  ]);
}
function validateSession() {
  const fresh = loadDB().users.find(u => u.id === currentUser.id);
  if (!fresh || fresh.role !== 'SUPER_ADMIN' || !fresh.active) { endSession('Your account is no longer active.'); return false; }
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

function isConfidentialTxn(t) { return !!t && CONFIDENTIAL_SERVICES.includes(t.service); }
function isTxnLocked(t) { return isConfidentialTxn(t); }
function maskName(name) {
  const p = String(name || '').trim().split(/\s+/).filter(Boolean);
  return p.length < 2 ? (p[0] || '—') : `${p[0]} ${p[p.length - 1][0].toUpperCase()}.`;
}
const NAV = [
  { key: 'dashboard', label: 'Dashboard', ic: 'dashboard' },
  { key: 'services', label: 'Service Management', ic: 'layers' },
  { key: 'transactions', label: 'Transaction Management', ic: 'folder' },
  { key: 'users', label: 'Admin Management', ic: 'users' },
  { key: 'announcements', label: 'Announcements', ic: 'megaphone' },
  { key: 'reports', label: 'Reports', ic: 'chart' },
  { key: 'feedback', label: 'Feedback', ic: 'star' },
  { key: 'activitylog', label: 'Audit Trail', ic: 'clipboard-list' },
  { key: 'settings', label: 'System Settings', ic: 'gear' },
  { key: 'backup', label: 'Backup & Data', ic: 'download' },
  { key: 'profile', label: 'My Profile', ic: 'userc' },
];
const TITLES = {
  dashboard: ['Dashboard', "Current accounts and activity over the last 14 days"],
  accessreview: ['Access Review', 'Privileged accounts and account lifecycle review'],
  reports: ['Reports', 'System, security and ARTA monitoring reports'],
  feedback: ['Feedback', 'Client satisfaction responses and comments.'],
  transactions: ['Transaction Management', 'Review and manage assigned service transactions'],
  activitylog: ['Audit Trail', 'Tracks user actions and changes'],
  services: ['Service Management', 'Configure official ARTA service information'],
  users: ['Admin Management', 'Create and manage OSS Admin accounts &mdash; Super Admin only'],
  settings: ['System Settings', 'Office details, defaults & maintenance mode &mdash; Super Admin only'],
  backup: ['Backup & Data', 'Verified server data exports and recovery history &mdash; Super Admin only'],
  profile: ['My Profile', 'Manage your account details'],
  notifications: ['Notifications', 'System updates and items that need your review'],
  announcements: ['Announcements', 'Create and manage OSS announcements'],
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
function renderSidebar() {
  const groups = [
    { label: 'OVERVIEW', keys: ['dashboard'] },
    { label: 'MANAGEMENT', keys: ['services', 'transactions', 'users', 'announcements'] },
    { label: 'MONITORING', keys: ['reports', 'feedback', 'activitylog'] },
    { label: 'SYSTEM', keys: ['settings', 'backup'] },
    { label: 'ACCOUNT', keys: ['profile'] }
  ];
  document.getElementById('navList').innerHTML = groups.map(group =>
    `<li class="nav-category" role="presentation">${group.label}</li>` + group.keys.map(key => {
      const n = NAV.find(item => item.key === key);
      return `<li><button class="nav-item ${state_view === n.key ? 'active' : ''}" title="${n.label}" onclick="navigate('${n.key}',{fromSidebar:true})">${icon(n.ic)}<span>${n.label}</span></button></li>`;
    }).join('')
  ).join('');
  if(typeof window.refreshSuperNotificationBadge==='function')window.refreshSuperNotificationBadge();
}
let staffModuleHistoryReady=false;
function initializeStaffModuleHistory(key) {
  const state=history.state||{};
  if(!state.uniserveStaffModuleHistory)history.replaceState({uniserveStaffModuleHistory:true,module:key},'');
  staffModuleHistoryReady=true;
}
window.addEventListener('popstate',event=>{
  const entry=event.state;
  if(!staffModuleHistoryReady||!entry?.uniserveStaffModuleHistory||!TITLES[entry.module])return;
  navigate(entry.module,{fromPopstate:true});
});
function navigate(key, options={}) {
  UniServeUX.closeStaffPopovers?.();
  if (key === 'accessreview') key = 'users';
  if (!TITLES[key]) key = 'dashboard';
  if(options.fromSidebar&&sessionStorage.getItem('uniserve_staff_navigation_started')!=='1'){
    sessionStorage.setItem('uniserve_staff_navigation_started','1');
    sessionStorage.setItem('uniserve_pending_staff_module',key);
    history.back();
    return;
  }
  const changed=key!==state_view;
  if(options.fromSidebar)sessionStorage.setItem('uniserve_staff_navigation_started','1');
  if(staffModuleHistoryReady&&!options.initial&&!options.fromPopstate&&(changed||options.forceHistoryEntry)&&sessionStorage.getItem('uniserve_staff_navigation_started')==='1'){
    history.pushState({uniserveStaffModuleHistory:true,module:key},'',location.pathname+location.search+'#staff-view='+encodeURIComponent(key));
  }
  if (key === 'transactions' && state_view !== 'transactions' && typeof clearPersonnelTxnContextFilters === 'function') clearPersonnelTxnContextFilters();
  state_view = key;
  sessionStorage.setItem('uniserve_super_view:'+currentUser.id,key);
  document.getElementById('pageTitle').textContent = TITLES[key][0];
  document.getElementById('pageSub').innerHTML = TITLES[key][1];
  renderSidebar();
  document.getElementById('sidebar').classList.remove('open');
  const renderers={services:()=>renderArtaServices(),transactions:()=>renderPersonnelTransactions(),announcements:()=>window.renderAnnouncementsPage(),notifications:()=>window.renderSuperNotifications(),dashboard:()=>renderDashboard(),reports:()=>renderReports(),feedback:()=>window.renderFeedbackRecords?.('content'),activitylog:()=>renderActivityLog(),users:()=>renderUsers(),settings:()=>renderSettings(),backup:()=>renderBackup(),accessreview:()=>renderAccessReview(),profile:()=>renderProfile()};
  renderers[key]?.();
}
function escalationPill(status) {
  if (!status || status === 'Normal') return '';
  return `<span class="pill ${{ 'For Review': 'pill-warn', Escalated: 'pill-danger', Resolved: 'pill-ok' }[status] || 'pill-info'}">${escapeHtml(status)}</span>`;
}

function renderDashboard() {
  const db=loadDB(),users=db.users||[],logs=db.activityLog||[];
  const now=new Date(),start=new Date(new Date(reportDateKey(now)+'T00:00:00+08:00').getTime()-13*86400000);
  const entries=logs.filter(e=>new Date(e.ts)>=start&&new Date(e.ts)<=now);
  const dates=Array.from({length:14},(_,i)=>reportDateKey(new Date(start.getTime()+i*86400000)));
  const trend={labels:dates.map(d=>d.slice(5)),values:dates.map(d=>entries.filter(e=>reportDateKey(e.ts)===d).length)};
  const failed=entries.filter(e=>/failed|blocked|denied|wrong password|incorrect|too many attempts/i.test(auditActionLabel(e.action)));
  const settings=entries.filter(e=>(e.category||inferCategory(e.action))==='Settings');
  const daily=list=>({labels:dates.map(d=>d.slice(5)),values:dates.map(d=>list.filter(e=>reportDateKey(e.ts)===d).length)});
  const signInFailed=e=>/sign[- ]?in failed|failed (sign[- ]?in|login)|login failed|wrong password|incorrect.*password/i.test(auditActionLabel(e.action));
  const outcomes=[{label:'Signed in',count:entries.filter(e=>/^(signed in|logged in)\b/i.test(auditActionLabel(e.action))).length},{label:'Sign-in failed',count:entries.filter(signInFailed).length},{label:'Access denied',count:entries.filter(e=>!signInFailed(e)&&/denied|blocked|too many attempts/i.test(auditActionLabel(e.action))).length}];
  const categoryCounts=new Map();for(const entry of entries){const category=entry.category||inferCategory(entry.action);categoryCounts.set(category,(categoryCounts.get(category)||0)+1);}
  const auditCategories=[...categoryCounts].map(([label,count])=>({label,count})).sort((a,b)=>b.count-a.count);
  const admins=users.filter(u=>u.role==='ADMIN'&&u.active);
  const roles=[['Super Admin',users.filter(u=>u.role==='SUPER_ADMIN').length],['Admin',users.filter(u=>u.role==='ADMIN').length]];
  const access=[['Handles confidential visits',admins.filter(u=>u.confidentialAccess).length],['Standard service access',admins.filter(u=>!u.confidentialAccess).length]];
  const metric=(label,value,note)=>'<div class="stat-card"><div class="lbl dashboard-metric-label">'+dashboardMetricIcon(label)+label+'</div><div class="val">'+value+'</div></div>';
  const chartRows=items=>items.map(([label,count])=>({label,count}));
  const roleNames=['Super Admin','Admin'];
  const roleOf=user=>user.role==='SUPER_ADMIN'?'Super Admin':'Admin';
  const roleSeries=[{label:'Active',color:'var(--super-chart-5)',values:roleNames.map(role=>users.filter(u=>roleOf(u)===role&&u.active).length)},{label:'Disabled',color:'var(--super-chart-neutral)',values:roleNames.map(role=>users.filter(u=>roleOf(u)===role&&!u.active).length)}];
  const card=(title,desc,body,footer='',extraClass='')=>'<div class="card'+(extraClass?' '+extraClass:'')+'"><div class="card-head"><div><h3>'+title+'</h3><div class="desc">'+desc+'</div></div></div><div class="card-pad">'+body+'</div>'+(footer?'<div class="analytics-footer">'+footer+'</div>':'')+'</div>';
  const emptyChart=(message='No matching activity recorded.')=>'<p class="super-dashboard-empty field-hint" role="status">'+message+'</p>';
  const activityChart=width=>{const chart=svgLineChart(trend,'System audit activity','events',width?{width}:{});return entries.length?chart:chart.replace('<div class="trend-chart-scroll">','<p class="super-activity-empty field-hint" role="status">No activity recorded.</p><div class="trend-chart-scroll">');};
  const categorySummary=auditCategories.slice(0,5);
  if(auditCategories.length>5)categorySummary.push({label:'Other activity',count:auditCategories.slice(5).reduce((sum,row)=>sum+row.count,0)});
  const settingsByWeek=[{label:'Previous 7 days',count:settings.filter(e=>new Date(e.ts)<new Date(start.getTime()+7*86400000)).length},{label:'Latest 7 days',count:settings.filter(e=>new Date(e.ts)>=new Date(start.getTime()+7*86400000)).length}];
  document.getElementById('content').innerHTML='<div class="analytics-dashboard system-overview super-dashboard">'+
    // Hierarchy: what needs action first (clickable counts), then current numbers, then security trends and service performance.
    '<section class="dash-section staff-attention" aria-labelledby="superAttentionHeading"><h3 class="overview-section-title" id="superAttentionHeading">Needs attention</h3>'+
      '<div class="card staff-attention-strip" role="group" aria-label="Processing deadlines and security"><div id="artaCurrentDeadlines" aria-live="polite"><div class="staff-attention-set"><p class="field-hint" role="status">Loading current deadlines</p></div></div>'+(typeof dashboardAttentionTiles==='function'?dashboardAttentionTiles([['Failed or denied (14 days)',failed.length,"navigate('activitylog')",'danger'],['Configuration updates (14 days)',settings.length,"navigate('activitylog')"]]):'')+'</div>'+
    '</section>'+
    '<section class="dash-section super-overview-metrics" aria-label="Accounts"><h3 class="overview-section-title">Accounts</h3><div class="stat-grid analytics-metrics">'+metric('Active staff accounts',users.filter(u=>u.active).length,'Current accounts')+metric('Disabled accounts',users.filter(u=>!u.active).length,'Current accounts')+metric('Handles confidential visits',access[0][1],'Active Admins')+'</div></section>'+
    '<section class="dash-section super-security-section" aria-labelledby="securityChartHeading"><div class="super-dashboard-section-head"><h3 class="overview-section-title" id="securityChartHeading">Security and Access</h3><button type="button" class="analytics-link" onclick="navigate(\'activitylog\')">Review activity</button></div><div class="super-security-grid">'+
      card('Activity over time','Daily actions &middot; Last 14 days',activityChart(),'','super-activity-chart-card')+
      card('Sign-ins and blocked access','Last 14 days',outcomes.some(r=>r.count)?dashboardBarChart(outcomes,'Successful sign-ins, failed sign-ins and denied access'):emptyChart('No sign-in or access events recorded.'))+
    '</div></section>'+
    '<section class="dash-section super-service-insights" id="superServiceInsights" aria-label="Transaction, ARTA compliance, and service evaluation insights"><div id="artaPerformanceSlot"></div></section></div>';
  const overview=document.querySelector('.system-overview');
  if(typeof ResizeObserver!=='undefined'){
    window.superDashboardTrendObserver?.disconnect();
    const plot=overview.querySelector('.super-activity-chart-card .card-pad');
    if(plot){
      let lastWidth=0;
      window.superDashboardTrendObserver=new ResizeObserver(()=>{
        if(!plot.isConnected){window.superDashboardTrendObserver?.disconnect();return;}
        const style=getComputedStyle(plot);
        const width=Math.round(plot.clientWidth-parseFloat(style.paddingLeft)-parseFloat(style.paddingRight));
        if(width<100||width===lastWidth)return;
        lastWidth=width;
        plot.innerHTML=activityChart(width);
      });
      window.superDashboardTrendObserver.observe(plot);
    }
  }
  if(typeof window!=='undefined'&&typeof window.mountArtaDashboard==='function')window.mountArtaDashboard('super');
}

let reportPeriod = 'Daily';
function periodStart(p) { const d = new Date(); if (p === 'Daily') d.setHours(0, 0, 0, 0); else d.setDate(d.getDate() - ({ Weekly: 7, Monthly: 30 }[p] || 90)); return d; }
const categoryOf = e => e.category || inferCategory(e.action);
function reportChangesHtml(entry) {
  const changes=entry.changes||[];
  if(!changes.length)return '<p class="report-change-empty">No field changes recorded.</p>';
  const value=v=>escapeHtml(v===''||v==null?'Not set':String(v));
  return '<table class="report-diff-table"><colgroup><col style="width:34%"><col style="width:33%"><col style="width:33%"></colgroup><thead><tr><th>Field</th><th>Before</th><th>After</th></tr></thead><tbody>'+changes.map(change=>`<tr><th scope="row">${escapeHtml(change.field)}</th><td>${value(change.from)}</td><td>${value(change.to)}</td></tr>`).join('')+'</tbody></table>';
}
const changesText = e => (e.changes || []).map(c => `${c.field}: ${c.from === '' || c.from == null ? '(empty)' : c.from} → ${c.to === '' || c.to == null ? '(empty)' : c.to}`).join('; ');
const SYSTEM_REPORT_TYPES = {overview:'System overview',accounts:'Accounts and access',security:'Security and audit',configuration:'Configuration changes',recovery:'Backup and recovery'};
 let systemReportType='overview', systemReportRange={from:'',to:''}, systemReportDraftRange={from:'',to:''},systemReportRenderRevision=0,systemCsmService='',systemCsmDraftService='',systemArtaIntake='',systemArtaDraftIntake='';
let systemReportRecovery=null;
async function refreshSystemReportRecovery() {
 systemReportRecovery=null;
 try { systemReportRecovery=await UniServeUX.request('/backup/history'); }
 catch (_) { systemReportRecovery={unavailable:true}; }
}
function systemReportValue(value) {
 if(value===null||value===undefined||value==='')return 'Not set';
 if(typeof value==='boolean')return value?'Yes':'No';
 if(typeof value==='string'){try{const parsed=JSON.parse(value);if(parsed!==null&&typeof parsed==='object')return systemReportValue(parsed);}catch(_){}return value;}
 if(Array.isArray(value))return value.map((item,index)=>{
  if(item&&typeof item==='object'&&'open' in item)return (['Sun','Mon','Tue','Wed','Thu','Fri','Sat'][index]||'Day '+(index+1))+': '+(item.open?(item.start||'Not set')+' to '+(item.end||'Not set'):'Closed');
  return systemReportValue(item);
 }).join('; ')||'None';
 if(typeof value==='object')return Object.entries(value).map(([key,v])=>key+': '+systemReportValue(v)).join('; ');
 return String(value);
}

function reportDateKey(value){
 const date=new Date(value);if(Number.isNaN(+date))return '';
 return new Intl.DateTimeFormat('en-CA',{timeZone:'Asia/Manila',year:'numeric',month:'2-digit',day:'2-digit'}).format(date);
}
function setSystemReportDate(key,value){
 if(key==='today')systemReportRange={from:today(),to:today()};
 else if(key==='all')systemReportRange={from:'',to:''};
 else {systemReportRange[key]=value;if(systemReportRange.from&&systemReportRange.to&&systemReportRange.from>systemReportRange.to)systemReportRange[key==='from'?'to':'from']=value;}
 renderReports();
}
function syncSystemReportFilterDraft(){systemReportDraftRange={...systemReportRange};systemCsmDraftService=systemCsmService;systemArtaDraftIntake=systemArtaIntake;const intake=document.getElementById('systemReportDraftIntake');if(intake)intake.value=systemArtaDraftIntake;const from=document.getElementById('systemReportDraftFrom'),to=document.getElementById('systemReportDraftTo');if(from)from.value=systemReportDraftRange.from;if(to)to.value=systemReportDraftRange.to;const service=document.getElementById('systemReportDraftCsmService');if(service)service.value=systemCsmDraftService;}
function resetSystemReportFilterDraft(){systemReportDraftRange={from:'',to:''};systemCsmDraftService='';systemArtaDraftIntake='';const intake=document.getElementById('systemReportDraftIntake');if(intake)intake.value='';const from=document.getElementById('systemReportDraftFrom'),to=document.getElementById('systemReportDraftTo');if(from)from.value='';if(to)to.value='';const service=document.getElementById('systemReportDraftCsmService');if(service)service.value='';}
function applySystemReportFilters(){const from=document.getElementById('systemReportDraftFrom')?.value||'',to=document.getElementById('systemReportDraftTo')?.value||'';if(from&&to&&from>to){toast('The start date must be on or before the end date.','err');return;}systemReportRange={from,to};if(systemReportType==='csm')systemCsmService=document.getElementById('systemReportDraftCsmService')?.value||'';if(systemReportType==='arta')systemArtaIntake=document.getElementById('systemReportDraftIntake')?.value||'';const popover=document.querySelector('.system-report-filter-popover');if(popover)popover.open=false;renderReports();}
function selectSystemReport(value){if(!SYSTEM_REPORT_TYPES[value])return;UniServeUX.closeStaffPopovers?.();systemReportType=value;renderReports();}

function systemReportFilterPopoverHtml(){const active=Boolean(systemReportRange.from||systemReportRange.to)||Boolean(systemCsmService)||(systemReportType==='arta'&&Boolean(systemArtaIntake)),services=systemReportType==='csm'?(loadDB().services||[]):[];return `<details class="staff-filter-popover report-filter-popover system-report-filter-popover" ontoggle="if(this.open)syncSystemReportFilterDraft()"><summary class="staff-filter-trigger"><span>${icon('sliders',16)} Filters</span><span class="staff-filter-count"${active?'':' hidden'}>${active?'1':''}</span></summary><div class="staff-filter-panel"><div class="staff-filter-fields"><div class="staff-filter-date-label report-filter-full">Date range</div><label class="staff-filter-field"><span>From</span><input id="systemReportDraftFrom" type="date" aria-label="Report start date"></label><label class="staff-filter-field"><span>To</span><input id="systemReportDraftTo" type="date" aria-label="Report end date"></label>${systemReportType==='csm'?`<label class="staff-filter-field staff-filter-field-full"><span>Service</span><select id="systemReportDraftCsmService"><option value="">All services</option>${services.map(item=>`<option value="${escapeHtml(item.key)}" ${item.key===systemCsmService?'selected':''}>${escapeHtml(item.label)}</option>`).join('')}</select></label>`:''}${systemReportType==='arta'?`<label class="staff-filter-field staff-filter-field-full"><span>Transaction type</span><select id="systemReportDraftIntake"><option value="">Walk-ins and appointments</option><option value="walk-in" ${systemArtaIntake==='walk-in'?'selected':''}>Walk-in</option><option value="appointment" ${systemArtaIntake==='appointment'?'selected':''}>Appointment</option></select></label>`:''}</div><div class="staff-filter-actions"><button type="button" class="btn btn-ghost btn-sm" onclick="resetSystemReportFilterDraft()">Reset</button><button type="button" class="btn btn-primary btn-sm" onclick="applySystemReportFilters()">Apply</button></div></div></details>`;}
function systemArtaReportFilters(){return {from:systemReportRange.from||null,to:systemReportRange.to||null,transactionType:systemArtaIntake||null};}
window.isSystemArtaReportSelected=()=>systemReportType==='arta';
window.systemArtaReportFilters=systemArtaReportFilters;
function readableSystemReportRange(){let value=!systemReportRange.from&&!systemReportRange.to?'All dates':`${systemReportRange.from||'Start'} to ${systemReportRange.to||'Today'}`;try{value=decodeURIComponent(value);}catch(_){}return value.replace(/&amp;/g,'&').replace(/&#39;/g,"'").replace(/&quot;/g,'"').replace(/&lt;/g,'<').replace(/&gt;/g,'>');}
function systemReportModel(db){
 const entries=(db.activityLog||[]).filter(e=>{const day=reportDateKey(e.ts);return day&&(!systemReportRange.from||day>=systemReportRange.from)&&(!systemReportRange.to||day<=systemReportRange.to);});
 const count=category=>entries.filter(e=>categoryOf(e)===category).length;
 const groups=list=>{const counts=new Map();for(const e of list){const label=auditActionLabel(e.action);counts.set(label,(counts.get(label)||0)+1);}return [...counts].sort((a,b)=>b[1]-a[1]);};
 const users=db.users||[],settings=db.systemSettings||{},sections=[];
 const add=(title,headers,rows,note='')=>sections.push({title,headers,rows,note});
 if(systemReportType==='overview'){
  add('Period summary',['Measure','Total'],[['Audit events',entries.length],['Sign-ins',entries.filter(e=>/^(logged in|signed in)\b/i.test(auditActionLabel(e.action))).length],['Account changes',count('Accounts')],['Access events',count('Confidential')],['Configuration changes',count('Settings')]]);
  add('Activity by category',['Category','Events'],AUDIT_CATEGORIES.map(c=>[c,count(c)]).filter(row=>row[1]));
  const daily=new Map();for(const e of entries){const key=reportDateKey(e.ts);daily.set(key,(daily.get(key)||0)+1);}
  add('Daily activity trend',['Date','Events'],[...daily].sort((a,b)=>a[0].localeCompare(b[0])),'Counts represent recorded system activity, not completed visits.');
 }else if(systemReportType==='accounts'){
  add('Account snapshot',['Measure','Total'],[['Accounts',users.length],['Active',users.filter(u=>u.active).length],['Disabled',users.filter(u=>!u.active).length]],'Current accounts at generation time; date filters apply to activity summaries below.');
  add('Staff accounts',['Name','Role','Status','Access'],users.map(u=>[u.fullName,ROLES[u.role]?.label||u.role,u.active?'Active':'Disabled',u.role==='ADMIN'?(u.confidentialAccess?'Intake access':'No confidential access'):'System administration']));
  add('Account and access activity',['Action','Events'],groups(entries.filter(e=>['Accounts','Confidential'].includes(categoryOf(e)))),'Includes recorded case assignments and file access requests, approvals, views, downloads and revocations.');
 }else if(systemReportType==='security'){
  const failed=entries.filter(e=>/failed|blocked|denied|wrong password|incorrect|too many attempts/i.test(auditActionLabel(e.action)));
  add('Security summary',['Measure','Total'],[['Failed or denied events',failed.length],['Authentication events',count('Authentication')],['Confidential access events',count('Confidential')],['Export and data events',count('Data')]]);
  add('Sensitive activity summary',['Action','Events'],groups(entries.filter(e=>['Confidential','Data'].includes(categoryOf(e))||failed.includes(e))));
  add('Audit verification limits',['Check','Result'],[['Source','Retained server audit records'],['Authenticity / tamper verification','Not performed'],['Completeness','Limited to retained records returned by the API']],'Event counts do not prove that records are complete or unchanged. Browser checksums are not server audit verification.');
 }else if(systemReportType==='recovery'){
  const recovery=systemReportRecovery;
  const inPeriod=value=>{const day=reportDateKey(value);return day&&(!systemReportRange.from||day>=systemReportRange.from)&&(!systemReportRange.to||day<=systemReportRange.to);};
  if(!recovery||recovery.unavailable){
   add('Backup history unavailable',['Status','Next step'],[['Not loaded','Check the system connection and try loading backup history again.']],'Unavailable history does not mean that no backups exist.');
  }else{
   const backups=(recovery.backups||[]).filter(b=>inPeriod(b.savedAt)),restores=(recovery.restores||[]).filter(r=>inPeriod(r.created_at));
   add('Saved backups',['Saved','Kind','Tables / rows','File status','Restore test'],backups.map(b=>[new Date(b.savedAt).toLocaleString('en-PH',{timeZone:'Asia/Manila'}),b.kind,b.tables+' tables / '+b.rows+' rows',b.fileAvailable?'Available':'Missing',b.restoreTested?'Recorded':'Not recorded']),'History includes at most the latest 20 server backup records. Availability is not an off-server copy or proof of recoverability.');
   add('Successful restore events',['When','Performed by','Action'],restores.map(r=>[new Date(r.created_at).toLocaleString('en-PH',{timeZone:'Asia/Manila'}),r.actor_name,r.action]),'Retained successful restore audit events within the selected dates.');
  }
  add('Recovery assurance',['Requirement','Verification'],[['Off-server backup copy','Must be checked separately'],['Original application key','Must be preserved separately'],['Isolated restore rehearsal','Must be recorded after testing']],'A verified export is not a completed restore test.');
 }else{
  const changes=new Map();
  for(const e of entries.filter(e=>categoryOf(e)==='Settings'))for(const c of e.changes||[]){if(['area','result'].includes(String(c.field).toLowerCase())||systemReportValue(c.from)===systemReportValue(c.to))continue;const key=String(c.field);const existing=changes.get(key);if(!existing||new Date(e.ts)>new Date(existing.ts))changes.set(key,{...c,ts:e.ts,user:e.user});}
  add('Configuration activity',['Action','Events'],groups(entries.filter(e=>categoryOf(e)==='Settings')));
  add('Latest change by field',['Field','Before','After','Changed by','Date'],[...changes.values()].map(c=>[c.field,systemReportValue(c.from),systemReportValue(c.to),c.user,reportDateKey(c.ts)]),'Latest recorded change per field within the selected dates. Full history is available in Audit Trail.');
  add('Current configuration',['Setting','Value'],[['Organization',settings.orgName||'Not set'],['Session timeout',`${settings.sessionTimeout||30} mins`],['Maintenance mode',settings.maintenanceMode?'On':'Off'],['Visitors per Admin','Up to 2'],['Queue numbering','Appointments A-###, walk-ins W-###'],['Standing walk-in limit',settings.walkInDailyLimit||'None (automatic capacity)'],['Standing appointment limit',settings.appointmentDailyLimit||'None (automatic capacity)'],['Default walk-in counters',settings.intakeCapacity?.walkInCounters||'Not configured'],['Standard walk-in service minutes',settings.intakeCapacity?.walkInServiceMinutes||'Not configured'],['Appointments served',settings.intakeCapacity?.appointmentCounterMode==='shared'?'At the walk-in counters':settings.intakeCapacity?.appointmentCounterMode==='separate'?'By separate staff':'Not configured'],['Appointment slot',settings.intakeCapacity?.appointmentSlotMinutes?settings.intakeCapacity.appointmentSlotMinutes+' minutes, '+(settings.intakeCapacity.appointmentsPerSlot??'?')+' per slot':'Not configured']],'Current settings at generation time; these are not historical snapshots.');
 }
 return {title:SYSTEM_REPORT_TYPES[systemReportType],period:readableSystemReportRange(),sections};
}
function renderReports(){
 document.getElementById('content').innerHTML=`<div class="card system-report-page"><section class="system-report-controls no-print"><div class="system-report-toolbar-row"><div class="system-report-type-select-container"><select class="filter-select system-report-type-select" aria-label="Report type" onchange="selectSystemReport(this.value)">${Object.entries(SYSTEM_REPORT_TYPES).map(([key,label])=>`<option value="${key}" ${key===systemReportType?'selected':''}>${label}</option>`).join('')}</select></div><div class="system-report-toolbar-actions"><button type="button" class="btn btn-primary btn-sm" onclick="UniServeUX.runButtonAction(this,'Preparing report…',printReport)">${icon('print',14)} Print Report</button><button type="button" class="btn btn-ghost btn-sm" onclick="UniServeUX.runButtonAction(this,'Preparing Excel…',downloadReportExcel)">${icon('download',14)} Download Excel</button></div></div></section><div id="systemReportOverview" class="system-report-overview"></div></div><div id="reportSheet" hidden aria-hidden="true"></div>`;
 renderSystemReportOverview();
}
function renderSystemReportOverview(){
 const revision=++systemReportRenderRevision;
 if(systemReportType==='csm'){
  const range=readableSystemReportRange(),overview=document.getElementById('systemReportOverview'),service=(loadDB().services||[]).find(item=>item.key===systemCsmService)?.label||'';
  overview.innerHTML='<div class="system-report-section-context no-print"><div><h3>Client Satisfaction Measurement Report</h3><span>'+escapeHtml(range)+(service?' · '+escapeHtml(service):'')+'</span></div>'+(window.CsmReport?window.CsmReport.toggleHtml('renderSystemReportOverview()'):'')+systemReportFilterPopoverHtml()+'</div><div id="systemCsmReportPreview" aria-live="polite"><p class="field-hint" role="status">Loading CSM report…</p></div>';
  if(!window.CsmReport){document.getElementById('systemCsmReportPreview').innerHTML='<p class="err-box" role="alert">The CSM report is unavailable.</p>';return;}
  window.CsmReport.model({...systemReportRange,service:systemCsmService}).then(data=>{if(revision!==systemReportRenderRevision||systemReportType!=='csm')return;const target=document.getElementById('systemCsmReportPreview');if(target)target.innerHTML=window.CsmReport.preview(data,range,service);}).catch(error=>{if(revision!==systemReportRenderRevision)return;const target=document.getElementById('systemCsmReportPreview');if(target)target.innerHTML='<p class="err-box" role="alert">'+escapeHtml(error.message||'The CSM report could not be loaded.')+'</p>';});
  return;
 }
 if(systemReportType==='arta'){
  const range=readableSystemReportRange(),overview=document.getElementById('systemReportOverview');
  overview.innerHTML='<div class="system-report-section-context no-print"><div><h3>Performance Summary</h3><span>'+escapeHtml(range)+(systemArtaIntake?' · '+(systemArtaIntake==='walk-in'?'Walk-ins':'Appointments'):'')+'</span></div>'+systemReportFilterPopoverHtml()+'</div><div id="systemArtaReportPreview" class="system-report-arta-preview" aria-live="polite"><p class="field-hint" role="status">Loading report data…</p></div>';
  if(!window.ArtaComplianceReport){document.getElementById('systemArtaReportPreview').innerHTML='<p class="err-box" role="alert">The ARTA Monitoring Report is unavailable.</p>';return;}
  window.ArtaComplianceReport.request(systemArtaReportFilters(),'preview').then(data=>{
   if(revision!==systemReportRenderRevision||systemReportType!=='arta')return;
   const target=document.getElementById('systemArtaReportPreview');if(target)target.innerHTML=window.ArtaComplianceReport.preview(data);
  }).catch(error=>{
   if(revision!==systemReportRenderRevision||systemReportType!=='arta')return;
   const target=document.getElementById('systemArtaReportPreview');if(!target)return;
   const message=error.status===401?'Your session has expired. Sign in again.':error.status===403?'You do not have permission to view this report.':error.status===422?'The selected date range is invalid. Review it and try again.':'The ARTA Monitoring Report could not be loaded. Please try again later.';
   target.innerHTML='<p class="err-box" role="alert">'+escapeHtml(message)+'</p>';
  });
  return;
 }
 const model=systemReportModel(loadDB());
 const card=section=>'<section class="card'+(section.headers.length>3?' system-report-wide':'')+'"><div class="card-head"><div><h3>'+escapeHtml(section.title)+'</h3>'+(section.note?'<p class="desc">'+escapeHtml(section.note)+'</p>':'')+'</div></div><div class="table-wrap"><table><thead><tr>'+section.headers.map(h=>'<th>'+escapeHtml(h)+'</th>').join('')+'</tr></thead><tbody>'+(section.rows.length?section.rows.map(row=>'<tr>'+row.map(value=>'<td>'+escapeHtml(value)+'</td>').join('')+'</tr>').join(''):'<tr><td colspan="'+section.headers.length+'">No records to show.</td></tr>')+'</tbody></table></div></section>';
 const summary=systemReportType==='overview'?model.sections[0]:null;
 const firstSection=summary||model.sections[0];
 const range=readableSystemReportRange();
 const context=firstSection?'<div class="system-report-section-context no-print"><div><h3>'+escapeHtml(firstSection.title)+'</h3><span>'+escapeHtml(range)+'</span></div>'+systemReportFilterPopoverHtml()+'</div>':'';
 const metrics=summary?'<section class="card system-report-metrics" aria-label="Period summary">'+summary.rows.map(([label,value])=>'<div><span>'+escapeHtml(label)+'</span><strong>'+escapeHtml(value)+'</strong></div>').join('')+'</section>':'';
 document.getElementById('systemReportOverview').innerHTML=context+metrics+'<div class="system-report-grid">'+model.sections.filter(section=>section!==summary).map(card).join('')+'</div>';
}
function buildReport(){
 const model=systemReportModel(loadDB());
 document.getElementById('reportSheet').innerHTML=reportLetterhead()+`<div class="report-title-block"><h2>${escapeHtml(model.title)}</h2><div class="report-meta"><span>Period: ${escapeHtml(model.period)}</span><span>Generated: ${escapeHtml(actionText(fmtDateTime(new Date())))} by ${escapeHtml(currentUser.fullName)}</span></div></div><div class="compact-office-report">`+model.sections.map(s=>`<table class="rpt-table compact-report-table"><caption>${escapeHtml(s.title)}</caption><thead><tr>${s.headers.map(h=>`<th>${escapeHtml(h)}</th>`).join('')}</tr></thead><tbody>${s.rows.length?s.rows.map(row=>`<tr>${row.map(value=>`<td>${escapeHtml(value)}</td>`).join('')}</tr>`).join(''):`<tr><td colspan="${s.headers.length}">No records to show.</td></tr>`}</tbody></table>${s.note?`<p class="doc-footnote">${escapeHtml(s.note)}</p>`:''}`).join('')+reportSignatureBlock()+'</div>';
}
function printReport(){
 if(systemReportType==='arta'){if(!window.ArtaComplianceReport)return toast('The ARTA Monitoring Report is unavailable.','err');return window.ArtaComplianceReport.print(systemArtaReportFilters()).catch(error=>toast(escapeHtml(error.message||'The ARTA Monitoring Report could not be printed.'),'err'));}
 if(systemReportType==='csm'){const period=readableSystemReportRange(),service=(loadDB().services||[]).find(item=>item.key===systemCsmService)?.label||'';return window.CsmReport.model({...systemReportRange,service:systemCsmService}).then(data=>{printInjected(reportLetterhead()+window.CsmReport.documentHtml(data,period+(service?' · '+service:''),actionText(fmtDateTime(new Date()))+' by '+currentUser.fullName)+reportSignatureBlock(),true);const db=loadDB();logActivity(db,currentUser,'Printed Client Satisfaction Measurement Report'+(data.demonstration?' (demonstration data)':''),{category:'Feedback'});saveDB(db);}).catch(error=>toast(escapeHtml(error.message||'The CSM report could not be printed.'),'err'));}
 const sheet=document.getElementById('reportSheet');if(!sheet)return;
 buildReport();
 printInjected(sheet.innerHTML,true);const db=loadDB();logActivity(db,currentUser,`Printed ${SYSTEM_REPORT_TYPES[systemReportType]} report`,{category:'System'});saveDB(db);
}
async function downloadReportExcel(){
 if(systemReportType==='arta'){if(!window.ArtaComplianceReport)return toast('The ARTA Monitoring Report is unavailable.','err');return window.ArtaComplianceReport.download(systemArtaReportFilters()).catch(error=>toast(escapeHtml(error.message||'The ARTA Monitoring Report could not be exported.'),'err'));}
 if(systemReportType==='csm'){const period=readableSystemReportRange(),service=(loadDB().services||[]).find(item=>item.key===systemCsmService)?.label||'',db=loadDB();return window.CsmReport.model({...systemReportRange,service:systemCsmService}).then(async data=>{await window.CsmReport.excel(`OSS_CSM_Report_${today()}.xlsx`,data,period+(service?' · '+service:''),actionText(fmtDateTime(new Date()))+' by '+currentUser.fullName);logActivity(db,currentUser,'Downloaded Client Satisfaction Measurement Report'+(data.demonstration?' (demonstration data)':''),{category:'Data'});saveDB(db);toast('Report downloaded.','ok');}).catch(error=>toast(escapeHtml(error.message||'The CSM report could not be exported.'),'err'));}
 const db=loadDB(),model=systemReportModel(db),rows=[['Republic of the Philippines'],['Polytechnic University of the Philippines'],['Office of the Vice President for Campuses'],['Santa Maria Campus'],[model.title],['Period',model.period],['Generated',actionText(fmtDateTime(new Date()))],['Generated by',currentUser.fullName],[]],headingRows=[0,1,4],sectionRows=[],tableHeaderRows=[],noteRows=[];
 for(const section of model.sections){sectionRows.push(rows.length);rows.push([section.title]);tableHeaderRows.push(rows.length);rows.push(section.headers,...(section.rows.length?section.rows:[['No records to show.'] ]));if(section.note){noteRows.push(rows.length);rows.push([section.note]);}rows.push([]);}
 await SpreadsheetExport.download(`OSS_${systemReportType}_Report_${today()}.xlsx`,rows,[38,32,32,28,24],{sheetName:'System Report',headingRows,sectionRows,tableHeaderRows,noteRows,tableStart:9,reportLayout:true,filter:false,logoUrl:'../shared/pup.jpg',secondLogoUrl:'../shared/pilipinas.png'});
 logActivity(db,currentUser,`Downloaded ${model.title} report`,{category:'Data'});saveDB(db);toast('Report downloaded.','ok');
}


const RANGES = { audit: { from: '', to: '' } };
function rangeLabel(r) { return !r.from && !r.to ? 'All dates' : (r.from === r.to ? r.from : `${r.from || 'start'} to ${r.to || 'today'}`); }
function auditDateBoundary(day, endOfDay) { return day ? new Date(`${day}T${endOfDay ? '23:59:59.999' : '00:00:00.000'}+08:00`) : null; }
function dateRangeHtml(which) {
  const r = RANGES[which];
  const active = (r.from || r.to) ? ' is-set' : '';
  return `<div class="date-range${active}" role="group" aria-label="Date range">
    <span class="dr-ic">${icon('calendar', 15)}</span>
    <label class="dr-field"><span>From</span><input type="date" class="date-in" value="${r.from}" max="${r.to || ''}" aria-label="From date" onchange="setRange('${which}','from',this.value)"></label>
    <span class="dr-sep" aria-hidden="true">&ndash;</span>
    <label class="dr-field"><span>To</span><input type="date" class="date-in" value="${r.to}" min="${r.from || ''}" aria-label="To date" onchange="setRange('${which}','to',this.value)"></label>
  </div>`;
}
function setRange(which, k, v) {
  const r = RANGES[which];
  if (k === 'all') { r.from = ''; r.to = ''; } else if (k === 'today') { r.from = r.to = today(); } else r[k] = v;
  if (r.from && r.to && r.from > r.to) { if (k === 'from') r.to = r.from; else r.from = r.to; }
  auditState.page = 1;
  renderActivityLog();
}

let auditState = { q: '', cat: '', user: '', page: 1 };
let auditFilterDraft = { from: '', to: '', cat: '', user: '' };
const AUDIT_PAGE_SIZE = 25;
let auditRowsCache = [];
function auditAppliedFilterCount(){return Number(Boolean(RANGES.audit.from||RANGES.audit.to))+Number(Boolean(auditState.cat))+Number(Boolean(auditState.user));}
function updateAuditFilterCount(){const badge=document.getElementById('auditFilterCount');if(!badge)return;const count=auditAppliedFilterCount();badge.textContent=String(count);badge.hidden=!count;}
function syncAuditFilterDraft(){auditFilterDraft={from:RANGES.audit.from||'',to:RANGES.audit.to||'',cat:auditState.cat||'',user:auditState.user||''};const fields=[['auditDraftFrom',auditFilterDraft.from],['auditDraftTo',auditFilterDraft.to],['auditDraftCategory',auditFilterDraft.cat],['auditDraftUser',auditFilterDraft.user]];for(const[id,value]of fields){const field=document.getElementById(id);if(field)field.value=value;}syncAuditDraftDateBounds();}
function syncAuditDraftDateBounds(changed){const from=document.getElementById('auditDraftFrom'),to=document.getElementById('auditDraftTo');if(!from||!to)return;if(from.value&&to.value&&from.value>to.value){if(changed==='from')to.value=from.value;else from.value=to.value;}from.max=to.value||'';to.min=from.value||'';}
function resetAuditFilterDraft(){for(const id of ['auditDraftFrom','auditDraftTo']){const field=document.getElementById(id);if(field)field.value='';}const category=document.getElementById('auditDraftCategory'),user=document.getElementById('auditDraftUser');if(category)category.value='';if(user)user.value='';syncAuditDraftDateBounds();}
function applyAuditFilters(){const from=document.getElementById('auditDraftFrom'),to=document.getElementById('auditDraftTo');if(!from||!to)return;syncAuditDraftDateBounds();RANGES.audit={from:from.value||'',to:to.value||''};auditState.cat=document.getElementById('auditDraftCategory')?.value||'';auditState.user=document.getElementById('auditDraftUser')?.value||'';auditState.page=1;const popover=document.querySelector('.audit-filter-popover');if(popover)popover.open=false;updateAuditFilterCount();renderLogTable();}
function auditFilterPopoverHtml(users){const count=auditAppliedFilterCount();return `<details class="staff-filter-popover txn-filter-popover super-transaction-filter-popover audit-filter-popover" ontoggle="if(this.open)syncAuditFilterDraft()"><summary class="staff-filter-trigger"><span>${icon('sliders',16)} Filters</span><span id="auditFilterCount" class="staff-filter-count"${count?'':' hidden'}>${count}</span></summary><div class="staff-filter-panel"><div class="staff-filter-fields"><div class="staff-filter-date-label">Date range</div><label class="staff-filter-field"><span>From</span><input id="auditDraftFrom" type="date" aria-label="From date" onchange="syncAuditDraftDateBounds('from')"></label><label class="staff-filter-field"><span>To</span><input id="auditDraftTo" type="date" aria-label="To date" onchange="syncAuditDraftDateBounds('to')"></label><label class="staff-filter-field staff-filter-field-full"><span>Category</span><select id="auditDraftCategory" aria-label="Category"><option value="">All categories</option>${AUDIT_CATEGORIES.map(c=>`<option value="${escapeHtml(c)}">${escapeHtml(c)}</option>`).join('')}</select></label><label class="staff-filter-field staff-filter-field-full"><span>User</span><select id="auditDraftUser" aria-label="User"><option value="">All users</option>${users.map(u=>`<option value="${escapeHtml(u)}">${escapeHtml(u)}</option>`).join('')}</select></label></div><div class="staff-filter-actions"><button type="button" class="btn btn-ghost btn-sm" onclick="resetAuditFilterDraft()">Reset</button><button type="button" class="btn btn-primary btn-sm" onclick="applyAuditFilters()">Apply</button></div></div></details>`;}
function auditFiltered(db) {
  const q = UniServeUX.searchTerms(auditState.q), r = RANGES.audit;
  const from = auditDateBoundary(r.from, false), to = auditDateBoundary(r.to, true);
  return db.activityLog.filter(e => {
    if (auditState.cat && categoryOf(e) !== auditState.cat) return false;
    if (auditState.user && e.user !== auditState.user) return false;
    if (from && new Date(e.ts) < from) return false;
    if (to && new Date(e.ts) > to) return false;
    if (q.length && !UniServeUX.matchesSearch([e.user, auditActionLabel(e.action), e.target || '', ...(e.changes || []).map(c => `${c.field} ${c.from ?? ''} ${c.to ?? ''}`)], q)) return false;
    return true;
  }).sort((a,b)=>(Date.parse(b.ts)||0)-(Date.parse(a.ts)||0));
}
function renderActivityLog() {
  const db = loadDB(), users = [...new Set(db.activityLog.map(r => r.user))].sort();
  document.getElementById('content').innerHTML = `
    <div class="card audit-legacy-card">
      <div class="card-head"><div><h3>Audit Trail</h3><div class="desc">Monitor administrative activities and record changes.</div><div class="field-hint" id="auditCount"></div></div>
        <div class="toolbar audit-export-actions"><button class="btn btn-primary btn-sm" onclick="printAuditReport()">${icon('print', 14)} Print Report</button><button class="btn btn-ghost btn-sm" onclick="exportAuditExcel()">${icon('download', 14)} Download Excel</button></div></div>
      <div class="filter-bar txn-filter-row-primary super-transaction-toolbar"><div class="search-box">${icon('search', 15)}<input id="auditQ" type="search" aria-label="Search user, action, target, Visit ID" placeholder="Search user, action, target, Visit ID" value="${escapeHtml(auditState.q)}" oninput="auditState.q=this.value;auditState.page=1;renderLogTable()"></div>${auditFilterPopoverHtml(users)}</div>
      <div class="table-wrap"><table><thead><tr><th>Timestamp</th><th>User</th><th>Category</th><th>Action</th><th>Details</th></tr></thead><tbody id="logBody"></tbody></table></div>
      <div class="audit-pager" id="auditPager"></div>
    </div>`;
  renderLogTable();
}
function auditCatPill(cat) {
  const map = { Confidential: 'pill-danger', Authentication: 'pill-info', Accounts: 'pill-gold', Settings: 'pill-warn', Data: 'pill-ok', Transactions: 'pill-info', Queue: 'pill-info', Appointments: 'pill-info', System: 'pill-danger' };
  return `<span class="pill ${map[cat] || 'pill-info'}">${escapeHtml(cat)}</span>`;
}
function auditDetailsHtml(r) {
  const parts = [];
  if (r.target && /^(VIS-|OSS-)/.test(r.target)) parts.push(`<div class="audit-record-ref">Visit / record: <span class="mono">${escapeHtml(r.target)}</span></div>`);
  if((r.changes||[]).length) parts.push(`<details class="audit-extra"><summary><span class="audit-view-label">View details</span><span class="audit-hide-label">Hide details</span></summary><dl class="audit-change-values">${r.changes.map(c=>`<div><dt>${escapeHtml(c.field)}</dt><dd><span><small>Before</small>${escapeHtml(c.from==null||c.from===''?'Not set':String(c.from))}</span><span><small>After</small>${escapeHtml(c.to==null||c.to===''?'Not set':String(c.to))}</span></dd></div>`).join('')}</dl></details>`);

  if(r.target && !/^(VIS-|OSS-|\/?api\/)/.test(r.target))parts.push(`<div class="muted">Record: ${escapeHtml(r.target)}</div>`);
  return parts.join('') || '<span class="muted">&mdash;</span>';
}
function auditActionLabel(value){
  const raw=actionText(value);
  const sync=/^Imported (\d+) legacy browser records$/i.exec(raw);
  if(sync)return Number(sync[1])?'Saved records synchronized ('+sync[1]+')':'Saved records checked';
  if(/^Denied (GET|POST|PUT|PATCH|DELETE) /.test(raw))return 'Access denied';
  const match=/^(GET|POST|PUT|PATCH|DELETE)\s+(?:\/)?api\/([^\s]+)/.exec(raw);if(!match)return raw;
  const method=match[1],path=match[2];
  if(path==='login')return 'Signed in';if(path==='logout')return 'Signed out';
  if(path==='password')return 'Password changed';if(path==='profile')return 'Profile updated';
  if(path==='visits'&&method==='POST')return 'Walk-in registered';
  if(path.endsWith('/feedback'))return 'Visitor feedback submitted';
  if(path.endsWith('/check-in'))return 'Appointment checked in';
  if(path.endsWith('/cancel'))return 'Visit cancelled';
  if(path==='queue/call-next')return 'Next visitor called';
  if(path.startsWith('queue/')){const status=/(Waiting|Called|Serving|Skipped|Completed|Cancelled)\s*$/.exec(raw)?.[1];return ({Waiting:'Visitor returned to waiting',Called:'Visitor called',Serving:'Service started',Skipped:'Visitor skipped',Completed:'Visit completed',Cancelled:'Visit cancelled'})[status]||'Queue entry updated';}
  if(path==='appointments')return 'Appointment requested';if(path.startsWith('appointments/'))return 'Appointment schedule updated';
  if(path.startsWith('admins'))return method==='POST'?'Admin account created':method==='DELETE'?'Admin account removed':'Admin account updated';
  if(path==='calendar')return 'Office availability updated';if(path==='settings')return 'System settings updated';
  if(path.startsWith('services'))return method==='DELETE'?'Service removed':'Service updated';
  if(path.startsWith('service-records'))return 'Transaction updated';
  if(path.startsWith('chats'))return method==='DELETE'?'Conversation deleted':path.endsWith('/messages')?'Message sent':path.endsWith('/read')?'Conversation marked as read':method==='POST'?'Conversation started':'Conversation updated';
  if(path.startsWith('confidential'))return path.endsWith('/unlock')?'Confidential record unlocked':path.startsWith('confidential/requests')?'Confidential access request updated':'Confidential case updated';
  if(path.startsWith('notifications'))return method==='DELETE'?'Pending emails cancelled':'Appointment email queued';
  if(path==='import-browser')return 'Saved records synchronized';
  return 'Record updated';
}
function renderLogTable() {
  const db = loadDB();
  auditRowsCache = auditFiltered(db);
  const total = auditRowsCache.length, pages = Math.max(1, Math.ceil(total / AUDIT_PAGE_SIZE));
  auditState.page = Math.min(auditState.page, pages);
  const slice = auditRowsCache.slice((auditState.page - 1) * AUDIT_PAGE_SIZE, auditState.page * AUDIT_PAGE_SIZE);
  document.getElementById('auditCount').textContent = `${total} of ${db.activityLog.length} entries`;
  updateAuditFilterCount();
  document.getElementById('logBody').innerHTML = slice.length ? slice.map(r => `<tr>
    <td class="muted mono nw">${fmtDateTime(r.ts)}</td>
    <td>${escapeHtml(r.user)}<div class="muted" style="font-size:.72rem;">${escapeHtml(ROLES[r.role]?.label || r.role)}</div></td>
    <td>${auditCatPill(categoryOf(r))}</td><td>${escapeHtml(auditActionLabel(r.action))}</td><td>${auditDetailsHtml(r)}</td></tr>`).join('')
    : `<tr class="empty-row"><td colspan="5">No matching audit entries.</td></tr>`;
  document.getElementById('auditPager').innerHTML = `
    <p class="audit-pagination-info"><span>${total} records</span></p>
    <nav class="audit-pagination-buttons" aria-label="Audit pages"><button type="button" class="pagination-icon-button" ${auditState.page <= 1 ? 'disabled' : ''} onclick="auditState.page--;renderLogTable()" aria-label="Previous page" title="Previous page">${UniServeUX.paginationIcon('previous')}</button><span class="assignment-page-number">${auditState.page} / ${pages}</span><button type="button" class="pagination-icon-button" ${auditState.page >= pages ? 'disabled' : ''} onclick="auditState.page++;renderLogTable()" aria-label="Next page" title="Next page">${UniServeUX.paginationIcon('next')}</button></nav>`;
}
function verifyAuditIntegrity() {
  const db = loadDB(), r = auditIntegrity(db), bad = r.bad;
  logActivity(db, currentUser, `Checked browser audit checksums (${bad.length ? bad.length + ' problem(s)' : 'no problems'})`, { category: 'System' });
  saveDB(db);
  openModal('Browser Audit Checksum Check', `
    <div class="alert-banner ${bad.length ? 'danger' : r.total > r.unsealed ? 'success' : 'warn'}"><div><b>${bad.length ? `${bad.length} checksum problem${bad.length === 1 ? '' : 's'} found` : r.total > r.unsealed ? 'No browser checksum mismatches' : 'No sealed entries available'}</b>${r.total - r.unsealed} of ${r.total} entries checked${r.unsealed ? `; ${r.unsealed} older entr${r.unsealed === 1 ? 'y has' : 'ies have'} no browser checksum and were not verified` : ''}.</div></div>
    ${bad.slice(0, 20).map(([e, why]) => `<div class="kv"><span class="mono">${fmtDateTime(e.ts)}</span><span>${escapeHtml(e.user)}: ${escapeHtml(auditActionLabel(e.action))}<div class="muted" style="font-size:.74rem;">${why}</div></span></div>`).join('')}
    <p class="field-hint" style="margin-top:12px;">This checks only retained browser checksums. It does not verify server audit integrity or prove that history is unchanged. Check current server evidence in your hosting environment and keep protected independent audit copies.</p>`, []);
}
function exportAuditExcel() {
  const rows = [['Timestamp', 'User', 'Role', 'Category', 'Action', 'Target', 'Changes']];
  auditRowsCache.forEach(r => rows.push([`${fmtDate(r.ts)} ${fmtTime(r.ts)}`, r.user, ROLES[r.role]?.label || r.role, categoryOf(r), auditActionLabel(r.action), r.target || '', changesText(r)]));
  SpreadsheetExport.download(`oss-audit-trail-${today()}.xlsx`,rows,[24,24,18,18,36,24,60]);
  const db = loadDB();
  logActivity(db, currentUser, `Exported audit trail (${auditRowsCache.length} entries)`, { category: 'Data' });
  saveDB(db);
  toast('Audit trail exported.', 'ok');
}
function printAuditReport() {
  const db = loadDB(), rows = auditFiltered(db), total = rows.length;
  if (!total) { toast('There are no audit entries to print for these filters.', 'err'); return; }
  const people = new Set(rows.map(r => r.user)).size, cats = new Set(rows.map(categoryOf)).size;
  const first = rows[rows.length - 1], last = rows[0];
  const filters = [
    ['Date range', rangeLabel(RANGES.audit)],
    ['Category', auditState.cat || 'All categories'],
    ['User', auditState.user || 'All users'],
    ['Search', auditState.q || 'None'],
  ];
  printInjected(`${reportLetterhead()}
    <div class="report-title-block"><h2>Audit Trail Report</h2><div class="report-meta"><span>Entries: ${total}</span><span>Generated: ${actionText(fmtDateTime(new Date()))} by ${escapeHtml(currentUser.fullName)}</span></div></div>
    <div class="rpt-section"><h3 class="rpt-h">Summary</h3><div class="stat-grid rpt-stat-grid">
      <div class="rpt-stat"><div class="rpt-stat-lbl">Entries</div><div class="rpt-stat-val">${total}</div></div>
      <div class="rpt-stat"><div class="rpt-stat-lbl">Accounts</div><div class="rpt-stat-val">${people}</div></div>
      <div class="rpt-stat"><div class="rpt-stat-lbl">Categories</div><div class="rpt-stat-val">${cats}</div></div>
      <div class="rpt-stat"><div class="rpt-stat-lbl">Coverage</div><div class="rpt-stat-val" style="font-size:.95rem;">${fmtDate(first.ts)}<br>to ${fmtDate(last.ts)}</div></div></div>
      <table class="doc-form-table"><caption>Filters applied</caption><colgroup><col style="width:28%"><col style="width:72%"></colgroup>
        ${filters.map(([l, v]) => `<tr><th>${l}</th><td>${escapeHtml(v)}</td></tr>`).join('')}</table></div>
    <div class="rpt-section"><h3 class="rpt-h">Audit Entries</h3><div class="rpt-desc">${total} entr${total === 1 ? 'y' : 'ies'}, newest first</div>
      <div class="rpt-table-wrap"><table class="rpt-table"><colgroup><col style="width:4%"><col style="width:12%"><col style="width:13%"><col style="width:11%"><col style="width:27%"><col style="width:11%"><col style="width:22%"></colgroup>
        <thead><tr><th>#</th><th>Timestamp</th><th>User</th><th>Category</th><th>Action</th><th>Target</th><th>Changes</th></tr></thead>
        <tbody>${rows.map((r, i) => `<tr><td>${i + 1}</td><td class="mono nw">${fmtDate(r.ts)}<br>${fmtTime(r.ts)}</td><td>${escapeHtml(r.user)}<br>${escapeHtml(ROLES[r.role]?.label || r.role)}</td><td>${escapeHtml(categoryOf(r))}</td><td>${escapeHtml(auditActionLabel(r.action))}</td><td class="mono">${escapeHtml(r.target || '—')}</td><td>${(r.changes||[]).length ? (r.changes||[]).length+' field change'+((r.changes||[]).length===1?'':'s') : 'No field changes'}</td></tr>${(r.changes||[]).length?`<tr class="report-change-detail"><td colspan="7">${reportChangesHtml(r)}</td></tr>`:''}`).join('')}</tbody></table></div></div>
    ${reportSignatureBlock()}
    <p class="doc-footnote">This report was generated by the OSS UniServe system.</p>`);
  logActivity(db, currentUser, `Printed audit trail report (${total} entr${total === 1 ? 'y' : 'ies'})`, { category: 'System' });
  saveDB(db);
}

function closeKebabs() { document.querySelectorAll('.kebab-menu').forEach(m => { m.hidden = true;UniServeUX.restoreActionMenu(m); });document.querySelectorAll('.kebab-btn[aria-expanded="true"],.txn-detail-actions-trigger[aria-expanded="true"]').forEach(button=>button.setAttribute('aria-expanded','false'));document.querySelectorAll('[data-kebab-title]').forEach(button=>{button.setAttribute('title',button.dataset.kebabTitle);delete button.dataset.kebabTitle;}); }
function positionKebabMenu(trigger,menu){
  UniServeUX.positionActionMenu(trigger,menu);
}
function toggleKebab(ev, id) {
  ev.stopPropagation();
  const menu = document.getElementById('kebab_' + id), wasOpen = !!menu && !menu.hidden;
  closeKebabs();
  if (!menu || wasOpen) return;
  menu.hidden = false;
  ev.currentTarget.setAttribute('aria-expanded','true');
  if(ev.currentTarget.hasAttribute('title')){ev.currentTarget.dataset.kebabTitle=ev.currentTarget.getAttribute('title');ev.currentTarget.removeAttribute('title');}
  positionKebabMenu(ev.currentTarget,menu);
}
document.addEventListener('click', closeKebabs);
window.addEventListener('scroll', closeKebabs, true);
window.addEventListener('resize', closeKebabs);

// Admin Management is implemented in admin-management.js.

function watchSuperSettings() {
 const host=document.getElementById('superSettings');if(!host)return;
 host.querySelectorAll('[data-settings-pane]').forEach(pane=>{
   pane.querySelectorAll('input,textarea,select').forEach(input=>{
     if(input.type==='hidden'||input.readOnly||input.disabled)return;
     if(!input.dataset.settingsBaseline)input.dataset.settingsBaseline=settingsFieldValue(input);
     if(input.dataset.settingsWatcher==='true')return;
     input.dataset.settingsWatcher='true';
     input.addEventListener('input',()=>refreshSettingsDirty(pane));
     input.addEventListener('change',()=>refreshSettingsDirty(pane));
   });
   refreshSettingsDirty(pane);
 });
}
function settingsFieldValue(input){return input.type==='checkbox'?(input.checked?'1':'0'):input.value;}
function refreshSettingsDirty(pane){
 if(!pane)return;
 const dirty=[...pane.querySelectorAll('input,textarea,select')].some(input=>input.dataset.settingsBaseline!==undefined&&input.dataset.settingsBaseline!==settingsFieldValue(input));
 pane.classList.toggle('has-unsaved-settings',dirty);
 pane.querySelectorAll('.settings-block').forEach(block=>{const blockDirty=[...block.querySelectorAll('input,textarea,select')].some(input=>input.dataset.settingsBaseline!==undefined&&input.dataset.settingsBaseline!==settingsFieldValue(input));block.classList.toggle('has-unsaved-settings',blockDirty);});
 const status=pane.querySelector('[data-settings-status]');if(status)status.textContent=dirty?'Unsaved changes':'No unsaved changes';
}
function markSuperSettingsSaved(section){
 const pane=document.querySelector(`#superSettings [data-settings-pane="${section}"]`);if(!pane)return;
 pane.querySelectorAll('input,textarea,select').forEach(input=>{if(input.type!=='hidden'&&!input.readOnly&&!input.disabled)input.dataset.settingsBaseline=settingsFieldValue(input);});
 refreshSettingsDirty(pane);
}
function activateSettingsTab(tabName){
 const host=document.getElementById('superSettings');if(!host)return;
 // Floating panels are positioned outside their pane; close them so none stays over the newly shown tab.
 UniServeUX.closeStaffPopovers?.();
 host.querySelectorAll('[data-settings-tab]').forEach(button=>{const selected=button.dataset.settingsTab===tabName;button.setAttribute('aria-selected',String(selected));button.tabIndex=selected?0:-1;});
 host.querySelectorAll('[data-settings-pane]').forEach(pane=>{pane.hidden=pane.dataset.settingsPane!==tabName;});
}
function handleSettingsTabKey(event,button){
 const tabs=[...document.querySelectorAll('#superSettings [data-settings-tab]')],index=tabs.indexOf(button);
 let next=index;if(event.key==='ArrowRight')next=(index+1)%tabs.length;else if(event.key==='ArrowLeft')next=(index-1+tabs.length)%tabs.length;else if(event.key==='Home')next=0;else if(event.key==='End')next=tabs.length-1;else return;
 event.preventDefault();tabs[next].focus();activateSettingsTab(tabs[next].dataset.settingsTab);
}
let savingSettingsSections=new Set();
async function saveSystemSettingsSection(section){
 const pane=document.querySelector(`#superSettings [data-settings-pane="${section}"]`);if(!pane||savingSettingsSections.has(section))return;
 const fields=[...pane.querySelectorAll('input,select,textarea')].filter(input=>input.type!=='hidden'&&!input.readOnly&&!input.disabled);
 for(const field of fields)if(!field.reportValidity()){field.focus();return;}
 const saveButton=pane.querySelector('[data-save-settings]'),restoreSaveButton=saveButton?UniServeUX.setButtonLoading(saveButton,'Saving…'):()=>{};
 savingSettingsSections.add(section);
 try{
   const latest=await UniServeUX.request('/settings');
   if(!latest?.settings||!Number.isInteger(Number(latest.revision)))throw new Error('Current settings could not be loaded. No changes were saved.');
   const current=latest.settings,patch={};
   const value=id=>document.getElementById(id)?.value;
   if(section==='general'){
     patch.orgName=value('stOrg').trim()||current.orgName;patch.supportEmail=value('stEmail').trim()||null;patch.supportPhone=value('stPhone').trim()||null;patch.maintenanceMode=document.getElementById('stMaint').checked;
   }else if(section==='operations'){
     patch.gracePeriodMinutes=Number(value('stGraceMin'));patch.noShowThresholdMinutes=Number(value('stNoShowMin'));
   }else if(section==='security')patch.sessionTimeout=Number(value('stTimeout'));
   else throw new Error('This settings section is not saved here.');
   if(section==='general'&&Boolean(current.maintenanceMode)!==patch.maintenanceMode){
     const message=patch.maintenanceMode?'Turn on maintenance mode? New visits will be unavailable in the Visitor Portal.':'Turn off maintenance mode and allow new Visitor Portal visits?';
     if(!await UniServeUX.confirm('Confirm maintenance mode',message,patch.maintenanceMode?'Enable maintenance':'Disable maintenance'))return;
   }
   const settings={...current,...patch},result=await UniServeUX.request('/settings','PUT',{settings,revision:Number(latest.revision)});
   const db=loadDB();db.systemSettings={...db.systemSettings,...(result.settings||settings)};saveDB(db);markSuperSettingsSaved(section);
   window.dispatchEvent(new CustomEvent('uniserve:changed',{detail:{resource:'settings'}}));
   toast(section==='general'?(settings.maintenanceMode?'Settings saved. Maintenance mode is on; new visits are unavailable.':'Settings saved. Maintenance mode is off.'):'Settings saved.','ok');
 }catch(error){toast(escapeHtml(error.message||'Settings could not be saved.'),'err');}
 finally{savingSettingsSections.delete(section);if(saveButton?.isConnected)restoreSaveButton();}
}
function settingsFieldValue(input){return input.type==='checkbox'?(input.checked?'1':'0'):input.value;}
let managedAcademicYears=[];
let editingAcademicYearId='';
let citizenCharterRevision=null;
let configuredCitizenCharter=null;
let citizenCharterSaving=false;
let citizenCharterEditBaseline=null;
function hasSavedCitizenCharter(charter=configuredCitizenCharter){
 return Boolean(charter&&typeof charter==='object'&&String(charter.documentTitle||'').trim()&&String(charter.edition||'').trim()&&String(charter.effectiveDate||'').trim());
}
function citizenCharterFieldValues(charter=configuredCitizenCharter){
 return {documentTitle:String(charter?.documentTitle||''),edition:String(charter?.edition||''),effectiveDate:String(charter?.effectiveDate||''),officialUrl:String(charter?.officialUrl||''),verified:charter?.verified===true};
}
function displayCitizenCharterDate(value){
 const match=/^(\d{4})-(\d{2})-(\d{2})$/.exec(String(value||''));
 if(!match)return 'Not provided';
 const date=new Date(Date.UTC(Number(match[1]),Number(match[2])-1,Number(match[3]),12));
 if(Number.isNaN(date.getTime()))return 'Not provided';
 return date.toLocaleDateString('en-PH',{timeZone:'Asia/Manila',month:'short',day:'numeric',year:'numeric'});
}
function displayCharterVerificationDate(value){
 if(!value)return '';
 const date=new Date(value);if(Number.isNaN(date.getTime()))return '';
 return date.toLocaleDateString('en-PH',{timeZone:'Asia/Manila',month:'short',day:'numeric',year:'numeric'});
}
function safeCharterUrl(value){
 try{const url=new URL(String(value||''));return ['http:','https:'].includes(url.protocol)?url.href:'';}catch{return '';}
}
function citizenCharterStatusLabel(charter){
 if(!charter)return 'Not configured';
 if(charter.verified!==true||!displayCharterVerificationDate(charter.verifiedAt))return 'Verification required';
 const parts=new Intl.DateTimeFormat('en-CA',{timeZone:'Asia/Manila',year:'numeric',month:'2-digit',day:'2-digit'}).formatToParts(new Date());
 const today=`${parts.find(part=>part.type==='year')?.value}-${parts.find(part=>part.type==='month')?.value}-${parts.find(part=>part.type==='day')?.value}`;
 return charter.effectiveDate>today?'Verified; not yet effective':'Verified';
}
function renderCitizenCharterSummary(){
 const host=document.getElementById('citizenCharterContent');if(!host)return;
 const charter=configuredCitizenCharter||{},verified=citizenCharterStatusLabel(charter).startsWith('Verified'),url=safeCharterUrl(charter.officialUrl),verificationDate=displayCharterVerificationDate(charter.verifiedAt);
 const verification=verified?`<div class="citizen-charter-verification-status">${icon('check-circle',18)}<span>${escapeHtml(citizenCharterStatusLabel(charter))}</span></div>${verificationDate?`<p class="citizen-charter-verified-date">Verified on ${escapeHtml(verificationDate)}</p>`:''}`:'<div class="citizen-charter-verification-status citizen-charter-unverified"><span>Verification required</span></div>';
 host.innerHTML=`<div class="citizen-charter-view-heading"><div><h4>Citizen's Charter</h4><p class="desc-txt">Current approved document details used when service standards are verified.</p></div><button type="button" class="btn btn-ghost btn-sm citizen-charter-edit" onclick="editCitizenCharterSettings()">${icon('edit',15)}<span>Edit</span></button></div><div class="citizen-charter-summary"><div class="citizen-charter-summary-title"><span class="citizen-charter-label">Document title</span><strong>${escapeHtml(charter.documentTitle||'Not provided')}</strong></div><div class="citizen-charter-summary-grid"><div><span class="citizen-charter-label">Edition or year</span><span>${escapeHtml(charter.edition||'Not provided')}</span></div><div><span class="citizen-charter-label">Effective date</span><span>${escapeHtml(displayCitizenCharterDate(charter.effectiveDate))}</span></div></div><div class="citizen-charter-summary-link"><span class="citizen-charter-label">Official document link</span>${url?`<a href="${escapeHtml(url)}" target="_blank" rel="noopener noreferrer">${escapeHtml(charter.officialUrl)}</a>`:'<span>Not provided</span>'}</div><div class="citizen-charter-verification">${verification}</div></div>`;
}
function renderCitizenCharterForm({showCancel=hasSavedCitizenCharter()}={}){
 const host=document.getElementById('citizenCharterContent');if(!host)return;
 const value=citizenCharterFieldValues(configuredCitizenCharter);
 citizenCharterEditBaseline={...value};
 host.innerHTML=`<div class="citizen-charter-form-heading"><h4>Citizen's Charter</h4><p class="desc-txt">Current approved document details used when service standards are verified.</p></div><form id="citizenCharterForm" class="citizen-charter-form" onsubmit="saveCitizenCharterSettings(event)"><div class="field"><label for="charterDocumentTitle">Document title</label><input id="charterDocumentTitle" maxlength="200" required value="${escapeHtml(value.documentTitle)}"></div><div class="form-row"><div class="field"><label for="charterEdition">Edition or year</label><input id="charterEdition" maxlength="80" required value="${escapeHtml(value.edition)}"></div><div class="field"><label for="charterEffectiveDate">Effective date</label><input id="charterEffectiveDate" type="date" required value="${escapeHtml(value.effectiveDate)}"></div></div><div class="field"><label for="charterOfficialUrl">Official document link <span class="muted">(optional)</span></label><input id="charterOfficialUrl" type="url" maxlength="1000" placeholder="https://" value="${escapeHtml(value.officialUrl)}"></div><label class="charter-verification-row"><input type="checkbox" id="charterVerified" ${value.verified?'checked':''}><span>I confirm these details match the current approved Citizen’s Charter.</span></label><div class="citizen-charter-actions">${showCancel?'<button type="button" class="btn btn-ghost btn-sm" onclick="cancelCitizenCharterEdit()">Cancel</button>':'<span></span>'}<button type="submit" class="btn btn-primary" disabled>Save Changes</button></div></form>`;
 const form=document.getElementById('citizenCharterForm'),verification=document.getElementById('charterVerified');
 form?.querySelectorAll('input').forEach(input=>input.addEventListener(input.type==='date'?'change':'input',()=>{
  if(input.id!=='charterVerified'&&verification)verification.checked=false;
  updateCitizenCharterSaveButton();
 }));
 verification?.addEventListener('change',updateCitizenCharterSaveButton);
 updateCitizenCharterSaveButton();
}
function updateCitizenCharterSaveButton(){
 const form=document.getElementById('citizenCharterForm'),button=form?.querySelector('button[type="submit"]');if(!form||!button)return;
 const changed=['charterDocumentTitle','charterEdition','charterEffectiveDate','charterOfficialUrl'].some((id,index)=>{
  const keys=['documentTitle','edition','effectiveDate','officialUrl'];return String(document.getElementById(id)?.value||'').trim()!==String(citizenCharterEditBaseline?.[keys[index]]||'').trim();
 })||Boolean(document.getElementById('charterVerified')?.checked)!==Boolean(citizenCharterEditBaseline?.verified);
 const required=['charterDocumentTitle','charterEdition','charterEffectiveDate'].every(id=>{const input=document.getElementById(id);return Boolean(input?.value.trim())&&input.checkValidity();});
 const url=document.getElementById('charterOfficialUrl');
 button.disabled=citizenCharterSaving||!changed||!required||!url?.checkValidity();
}
function editCitizenCharterSettings(){if(!hasSavedCitizenCharter())return;renderCitizenCharterForm({showCancel:true});}
function cancelCitizenCharterEdit(){
 if(!hasSavedCitizenCharter())return;
 renderCitizenCharterSummary();
}
async function loadCitizenCharterSettings(){
 const host=document.getElementById('citizenCharterContent');if(!host)return;
 try{
  const result=await UniServeUX.request('/settings');if(!result?.settings||result.revision===undefined)throw new Error('Citizen’s Charter settings could not be confirmed by the server.');configuredCitizenCharter=result.settings.citizensCharter||null;citizenCharterRevision=result.revision;
  if(hasSavedCitizenCharter())renderCitizenCharterSummary();else renderCitizenCharterForm({showCancel:false});
  markSuperSettingsSaved('charter');
 }catch(error){host.innerHTML=`<div class="citizen-charter-view-heading"><div><h4>Citizen's Charter</h4><p class="desc-txt">Current approved document details used when service standards are verified.</p></div></div><div class="citizen-charter-load-error" role="alert"><span>${escapeHtml(error.message||'Citizen’s Charter settings could not be loaded.')}</span><button type="button" class="btn btn-ghost btn-sm" onclick="loadCitizenCharterSettings()">Try again</button></div>`;}
}
async function saveCitizenCharterSettings(event){
 event?.preventDefault();
 const form=document.getElementById('citizenCharterForm');if(!form||citizenCharterSaving)return;
 const button=form.querySelector('button[type="submit"]');updateCitizenCharterSaveButton();if(button?.disabled||!form.reportValidity())return;
 const restoreButton=button?UniServeUX.setButtonLoading(button,'Saving…'):()=>{};citizenCharterSaving=true;updateCitizenCharterSaveButton();
 try{const latest=await UniServeUX.request('/settings');if(!Number.isInteger(Number(latest.revision)))throw new Error('Current settings could not be loaded. No changes were saved.');const data={revision:Number(latest.revision),documentTitle:document.getElementById('charterDocumentTitle').value.trim(),edition:document.getElementById('charterEdition').value.trim(),effectiveDate:document.getElementById('charterEffectiveDate').value,officialUrl:document.getElementById('charterOfficialUrl').value.trim()||null,verified:document.getElementById('charterVerified').checked};const result=await UniServeUX.request('/settings/citizens-charter','PUT',data);configuredCitizenCharter=result.settings?.citizensCharter||null;citizenCharterRevision=result.revision;if(!hasSavedCitizenCharter(configuredCitizenCharter))throw new Error('The save response did not include the current Citizen’s Charter verification details. Reload the settings to confirm the saved state.');renderCitizenCharterSummary();markSuperSettingsSaved('charter');if(data.verified&&(configuredCitizenCharter.verified!==true||!configuredCitizenCharter.verifiedAt))toast(configuredCitizenCharter.localMockData?'The details were saved, but this server runs on local test data and cannot record official verification.':'The details were saved, but the server did not record the verification. Reload the settings and try again.','err');else toast('Citizen Charter configuration saved.','ok');}
 catch(error){toast(escapeHtml(error.message||'Citizen Charter configuration could not be saved.'),'err');}
 finally{citizenCharterSaving=false;if(button?.isConnected){restoreButton();updateCitizenCharterSaveButton();}}
}
async function loadAcademicYearSettings(){
 const host=document.getElementById('academicYearRows');if(!host)return;
  try{
    const result=await SharedAppointments.request('/academic-years');
    managedAcademicYears=result.academicYears||[];
    host.innerHTML=managedAcademicYears.length
      ? '<div class="table-wrap academic-year-table-wrap"><table class="academic-year-table"><thead><tr><th>Academic year</th><th>Start date</th><th>End date</th><th>Status</th><th class="act-cell">Actions</th></tr></thead><tbody>'+managedAcademicYears.map(year=>{
          const menuKey='academic-year-'+String(year.id).replace(/[^A-Za-z0-9_-]/g,'_');
          return '<tr><td>'+escapeHtml(year.label)+'</td><td>'+escapeHtml(displayAcademicYearDate(year.startDate))+'</td><td>'+escapeHtml(displayAcademicYearDate(year.endDate))+'</td><td>'+(year.isCurrent?'<span class="pill pill-ok">Current</span>':'Previous')+'</td><td class="act-cell"><button type="button" class="icon-btn kebab-btn" title="Academic year actions" aria-label="Actions for '+escapeHtml(year.label)+'" aria-haspopup="true" onclick="toggleKebab(event,\''+menuKey+'\')">'+icon('dots',16)+'</button><div class="kebab-menu" id="kebab_'+menuKey+'" hidden><button type="button" class="kebab-item" onclick="closeKebabs();editAcademicYear(\''+escapeHtml(year.id)+'\')">'+icon('edit',14)+' Edit</button><button type="button" class="kebab-item" onclick="closeKebabs();deleteAcademicYear(\''+escapeHtml(year.id)+'\')">'+icon('trash',14)+' Delete</button></div></td></tr>';
        }).join('')+'</tbody></table></div>'
      : '<div class="helper-empty academic-year-empty">'+icon('calendar',22)+'<p>No academic years configured.</p></div>';
 }catch(error){host.innerHTML='<p class="err-box academic-year-table-status" role="alert">'+escapeHtml(error.message||'Academic years could not be loaded.')+'</p>';}
}
function displayAcademicYearDate(value){
 const match=/^(\d{4})-(\d{2})-(\d{2})$/.exec(String(value||''));
 if(!match)return '—';
 const date=new Date(Date.UTC(Number(match[1]),Number(match[2])-1,Number(match[3]),12));
 if(Number.isNaN(date.getTime()))return '—';
 return date.toLocaleDateString('en-PH',{timeZone:'Asia/Manila',month:'short',day:'numeric',year:'numeric'});
}
function resetAcademicYearForm(){editingAcademicYearId='';closeModal();}
function openAcademicYearForm(id=''){
 const year=id?managedAcademicYears.find(item=>String(item.id)===String(id)):null;if(id&&!year)return;editingAcademicYearId=year?String(year.id):'';
 const body=`<form id="academicYearForm" class="academic-year-modal-form" onsubmit="event.preventDefault();saveAcademicYear()"><div class="field"><label for="academicYearLabel">Academic year</label><input id="academicYearLabel" maxlength="80" placeholder="For example, 2026–2027" value="${escapeHtml(year?.label||'')}" required></div><div class="form-row"><div class="field"><label for="academicYearStart">Start date</label><input id="academicYearStart" type="date" value="${escapeHtml(year?.startDate||'')}" required></div><div class="field"><label for="academicYearEnd">End date</label><input id="academicYearEnd" type="date" value="${escapeHtml(year?.endDate||'')}" required></div></div><p class="field-hint academic-year-rules">Date ranges cannot overlap. Periods with recorded requests cannot have their dates changed or be deleted.</p><label class="switch-row academic-year-current"><span><span class="lbl">Current academic year</span><span class="sub">Use this year as the default in Admin reports.</span></span><span class="switch"><input type="checkbox" id="academicYearCurrent" ${year?.isCurrent?'checked':''}><span class="track"></span></span></label></form>`;
 openModal(year?'Edit academic year':'Add academic year',body,[{label:'Cancel',cls:'btn-ghost',action:closeModal},{label:year?'Save changes':'Add academic year',cls:'btn-primary',action:saveAcademicYear}]);
}
function editAcademicYear(id){openAcademicYearForm(id);}
async function saveAcademicYear(){const form=document.getElementById('academicYearForm');if(!form?.reportValidity())return;const label=document.getElementById('academicYearLabel').value.trim(),startDate=document.getElementById('academicYearStart').value,endDate=document.getElementById('academicYearEnd').value,isCurrent=document.getElementById('academicYearCurrent').checked;if(startDate>endDate){toast('The start date must be on or before the end date.','err');return;}try{await SharedAppointments.request(editingAcademicYearId?'/academic-years/'+encodeURIComponent(editingAcademicYearId):'/academic-years',editingAcademicYearId?'PUT':'POST',{label,startDate,endDate,isCurrent});closeModal();await loadAcademicYearSettings();toast('Academic year saved.','ok');}catch(error){toast(escapeHtml(error.message||'The academic year could not be saved.'),'err');}}
async function deleteAcademicYear(id){const year=managedAcademicYears.find(item=>item.id===id);if(!year)return;if(!await UniServeUX.confirm('Delete academic year','Delete '+year.label+'? Academic years containing recorded requests are protected.','Delete academic year'))return;try{await SharedAppointments.request('/academic-years/'+encodeURIComponent(id),'DELETE');await loadAcademicYearSettings();toast('Academic year deleted.','ok');}catch(error){toast(escapeHtml(error.message||'The academic year could not be deleted.'),'err');}}
function renderSettings() {
  const s = loadDB().systemSettings || {};
  document.getElementById('content').innerHTML = `
    <div class="card super-system-settings" id="superSettings">
      <div class="settings-tabs" role="tablist" aria-label="System settings sections">
        <button type="button" role="tab" id="settingsTabGeneral" data-settings-tab="general" aria-controls="settingsPaneGeneral" aria-selected="true" onclick="activateSettingsTab('general')" onkeydown="handleSettingsTabKey(event,this)">General</button>
        <button type="button" role="tab" id="settingsTabOperations" data-settings-tab="operations" aria-controls="settingsPaneOperations" aria-selected="false" tabindex="-1" onclick="activateSettingsTab('operations')" onkeydown="handleSettingsTabKey(event,this)">Operations</button>
        <button type="button" role="tab" id="settingsTabSecurity" data-settings-tab="security" aria-controls="settingsPaneSecurity" aria-selected="false" tabindex="-1" onclick="activateSettingsTab('security')" onkeydown="handleSettingsTabKey(event,this)">Security</button>
        <button type="button" role="tab" id="settingsTabCharter" data-settings-tab="charter" aria-controls="settingsPaneCharter" aria-selected="false" tabindex="-1" onclick="activateSettingsTab('charter')" onkeydown="handleSettingsTabKey(event,this)">Citizen's Charter</button>
        <button type="button" role="tab" id="settingsTabAcademicYears" data-settings-tab="academic-years" aria-controls="settingsPaneAcademicYears" aria-selected="false" tabindex="-1" onclick="activateSettingsTab('academic-years')" onkeydown="handleSettingsTabKey(event,this)">Academic Years</button>
      </div>
      <section class="settings-pane" id="settingsPaneGeneral" role="tabpanel" aria-labelledby="settingsTabGeneral" data-settings-pane="general">
        <div class="settings-block"><h4>Office details</h4><p class="desc-txt">Manage the contact information displayed in the Visitor Portal.</p>
          <div class="field"><label for="stOrg">Organization name</label><input id="stOrg" value="${escapeHtml(s.orgName||'')}" maxlength="150" required></div>
          <div class="form-row"><div class="field"><label for="stEmail">Support email</label><input id="stEmail" type="email" value="${escapeHtml(s.supportEmail||'')}" maxlength="120"></div><div class="field"><label for="stPhone">Support phone</label><input id="stPhone" value="${escapeHtml(s.supportPhone||'')}" maxlength="30"></div></div>
        </div>
        <div class="settings-block"><h4>System maintenance</h4><div class="switch-row"><div><div class="lbl">Maintenance mode</div><div class="sub">New visits are unavailable while existing visit checks and staff sign-in remain available.</div></div><label class="switch"><input type="checkbox" id="stMaint" ${s.maintenanceMode?'checked':''}><span class="track"></span></label></div></div>
        <div class="settings-save-row"><span class="field-hint" role="status" data-settings-status>No unsaved changes</span><button type="button" class="btn btn-primary" data-save-settings onclick="saveSystemSettingsSection('general')">Save Changes</button></div>
      </section>
      <section class="settings-pane" id="settingsPaneOperations" role="tabpanel" aria-labelledby="settingsTabOperations" data-settings-pane="operations" hidden>
        <div class="settings-block queue-capacity-block"><div class="settings-block-head"><h4>Queue numbers and daily capacity</h4><button type="button" class="btn btn-ghost btn-sm" onclick="DailyCapacityUI.open()">${icon('users',14)} Manage daily capacity</button></div><div class="settings-facts"><div><span>Appointments</span><strong>A-001, A-002&hellip;</strong></div><div><span>Walk-ins</span><strong>W-001, W-002&hellip;</strong></div></div><p class="field-hint">Issued automatically. Each sequence restarts every operating day; numbers are never reused.</p></div>
        <div class="settings-block"><h4>Appointment policy</h4><div class="form-row"><div class="field"><label for="stGraceMin">Grace period (minutes)</label><input id="stGraceMin" type="number" min="0" max="180" value="${s.gracePeriodMinutes??DEFAULT_GRACE_MINUTES}" required></div><div class="field"><label for="stNoShowMin">No-show threshold (minutes)</label><input id="stNoShowMin" type="number" min="5" max="480" value="${s.noShowThresholdMinutes??DEFAULT_NOSHOW_MINUTES}" required></div></div><p class="field-hint" id="appointmentPolicyExample" aria-live="polite"></p></div>
        <div class="settings-block"><h4>Service capacity</h4><div class="settings-facts"><div><span>Appointment office</span><strong>Office of Student Services</strong></div><div><span>Appointments per time slot</span><strong>${escapeHtml(String(s.intakeCapacity?.appointmentsPerSlot??'Not configured'))}</strong></div><div><span>Slot duration</span><strong>${s.intakeCapacity?.appointmentSlotMinutes?escapeHtml(String(s.intakeCapacity.appointmentSlotMinutes))+' minutes':'Not configured'}</strong></div><div><span>Walk-in counters (default)</span><strong>${escapeHtml(String(s.intakeCapacity?.walkInCounters??'Not configured'))}</strong></div><div><span>Parallel visitor handling</span><strong>Up to 2 per Admin</strong></div></div><p class="field-hint">Office hours and these values determine capacity. Change them under Queue numbers and daily capacity &rarr; Manage daily capacity. Pending requests reserve their selected slot.</p></div>
        <div class="settings-save-row"><span class="field-hint" role="status" data-settings-status>No unsaved changes</span><button type="button" class="btn btn-primary" data-save-settings onclick="saveSystemSettingsSection('operations')">Save Changes</button></div>
      </section>
      <section class="settings-pane" id="settingsPaneSecurity" role="tabpanel" aria-labelledby="settingsTabSecurity" data-settings-pane="security" hidden>
        <div class="settings-block"><h4>Session settings</h4><div class="field"><label for="stTimeout">Session timeout (minutes)</label><input id="stTimeout" type="number" min="5" max="120" value="${Number(s.sessionTimeout)||30}" required><p class="field-hint">Admin and Super Admin sessions end after this period of inactivity. API sessions also require sign-in again after one hour.</p></div></div>
        <div class="settings-save-row"><span class="field-hint" role="status" data-settings-status>No unsaved changes</span><button type="button" class="btn btn-primary" data-save-settings onclick="saveSystemSettingsSection('security')">Save Changes</button></div>
      </section>
      <section class="settings-pane" id="settingsPaneCharter" role="tabpanel" aria-labelledby="settingsTabCharter" data-settings-pane="charter" hidden>
        <div class="settings-block citizen-charter-settings"><div id="citizenCharterContent" aria-live="polite"><p class="field-hint">Loading Citizen's Charter settings…</p></div></div>
      </section>
      <section class="settings-pane" id="settingsPaneAcademicYears" role="tabpanel" aria-labelledby="settingsTabAcademicYears" data-settings-pane="academic-years" hidden>
        <div class="settings-block academic-year-settings"><div class="settings-section-heading"><div><h4>Academic Years</h4><p class="desc-txt">Manage academic year periods for office records.</p></div><button type="button" class="btn btn-primary btn-sm" onclick="openAcademicYearForm()">${icon('plus',15)} Add Academic Year</button></div></div><div id="academicYearRows" class="academic-year-table-section" aria-live="polite"><p class="field-hint academic-year-table-status">Loading academic years&hellip;</p></div>
      </section>
    </div>`;
  watchSuperSettings();
  updateAppointmentPolicyExample();
  ['stGraceMin','stNoShowMin'].forEach(id=>document.getElementById(id)?.addEventListener('input',updateAppointmentPolicyExample));
  loadCitizenCharterSettings();
  loadAcademicYearSettings();
}
function updateAppointmentPolicyExample(){
 const grace=Number(document.getElementById('stGraceMin')?.value),threshold=Number(document.getElementById('stNoShowMin')?.value),example=document.getElementById('appointmentPolicyExample');
 if(!example)return;
 if(!Number.isFinite(grace)||!Number.isFinite(threshold)){example.textContent='Enter valid appointment timing values.';return;}
 example.textContent=`Late-arrival grace period: ${grace} minutes. Unchecked appointments become No-Show after ${threshold} minutes.`;
}
function renderBackup() { renderServerBackups(); }
async function exportAllData(){ await downloadSystemBackup(); }

function profilePasswordMeetsPolicy(password) {
  return password.length >= 12 && password.length <= 72 && /[A-Z]/.test(password) && /[a-z]/.test(password) && /[0-9]/.test(password) && /[^A-Za-z0-9\s]/.test(password);
}
function profilePasswordFormReady() {
  const current = document.getElementById('pfCurrentPass')?.value || '';
  const password = document.getElementById('pfPass')?.value || '';
  const confirmation = document.getElementById('pfPass2')?.value || '';
  return Boolean(current && password && confirmation && profilePasswordMeetsPolicy(password) && password === confirmation);
}
function updateProfilePasswordButtonState() {
  const button = document.getElementById('saveProfilePassword');
  if (button) button.disabled = profilePasswordSaving || !profilePasswordFormReady();
}

function renderProfile() {
  const u = currentUser, initials = u.fullName.split(' ').map(s => s[0]).slice(0, 2).join('');
  document.getElementById('content').innerHTML = `
    <div class="profile-page">
    <section class="card profile-main-card" aria-label="Profile and account details">
      <div class="profile-head"><div class="profile-avatar">${escapeHtml(initials)}</div><div class="profile-identity"><strong>${escapeHtml(u.fullName)}</strong><span>${ROLES[u.role].label}</span></div></div>
      <form class="profile-account-section" id="superProfileForm" novalidate onsubmit="event.preventDefault();submitProfileAccount()">
        <h4 class="profile-section-title">Account details</h4>
        <div class="profile-edit-grid">
          <div class="field profile-edit-field profile-edit-field-full"><label for="pfName">Full name</label><input id="pfName" name="fullName" autocomplete="name" maxlength="120" value="${escapeHtml(u.fullName)}" required></div>
          <div class="field profile-edit-field profile-edit-field-full"><label for="pfEmail">Email address</label><input id="pfEmail" name="email" type="email" autocomplete="email" maxlength="120" value="${escapeHtml(u.email || '')}" required></div>
        </div>
        <div class="profile-account-footer"><span id="profileEditStatus" class="field-hint" role="status" aria-live="polite">No unsaved changes</span><div class="profile-account-actions"><button type="button" class="btn btn-ghost" onclick="resetProfileEdits()">Cancel</button><button id="saveProfileChanges" type="submit" class="btn btn-primary" disabled>Save Changes</button></div></div>
      </form>
    </section>
    <section class="card profile-password-card" aria-label="Change password">
      <div class="profile-panel-heading"><h4 class="profile-section-title">Change password</h4></div>
      <form class="profile-password-body" id="superPasswordForm" novalidate onsubmit="event.preventDefault();saveProfilePassword()">
        <div class="field"><label for="pfCurrentPass">Current Password</label><div class="profile-password-input"><input id="pfCurrentPass" type="password" autocomplete="current-password" value=""><button type="button" class="profile-pass-toggle" aria-label="Show password" aria-pressed="false" onclick="toggleProfilePassword('pfCurrentPass',this)">${profilePasswordEye(true)}</button></div></div>
        <div class="profile-password-new-row"><div class="field"><label for="pfPass">New Password</label><div class="profile-password-input"><input id="pfPass" aria-describedby="pfPasswordHint" type="password" autocomplete="new-password" value="" placeholder="&bull;&bull;&bull;&bull;&bull;&bull;"><button type="button" class="profile-pass-toggle" aria-label="Show password" aria-pressed="false" onclick="toggleProfilePassword('pfPass',this)">${profilePasswordEye(true)}</button></div></div><div class="field"><label for="pfPass2">Confirm New Password</label><div class="profile-password-input"><input id="pfPass2" type="password" autocomplete="new-password" value="" placeholder="&bull;&bull;&bull;&bull;&bull;&bull;"><button type="button" class="profile-pass-toggle" aria-label="Show password" aria-pressed="false" onclick="toggleProfilePassword('pfPass2',this)">${profilePasswordEye(true)}</button></div></div></div>
        <p id="pfPasswordHint" class="field-hint profile-password-requirements" aria-live="polite">At least 12 characters with uppercase and lowercase letters, a number, and a special character.</p>
        <div class="profile-password-actions"><button id="saveProfilePassword" type="submit" class="btn btn-primary" disabled>Change Password</button></div>
      </form>
    </section>
      <section class="card profile-security-card" aria-label="Account security"><div class="profile-panel-heading"><h4 class="profile-section-title">Account security</h4></div><div class="profile-security-row"><div><span>Active sessions</span><small>Review and sign out of other sessions.</small></div><button type="button" class="btn btn-ghost btn-sm profile-security-view" onclick="openSecuritySessions()">View sessions</button></div><div class="profile-security-row profile-security-mfa"><div><span>Two-step sign-in</span></div><button type="button" class="profile-security-manage" onclick="openSecurityMfa()">Manage</button></div></section>
    </div>`;
  ['pfName','pfEmail'].forEach(id=>document.getElementById(id)?.addEventListener('input',updateProfileEditState));
  ['pfCurrentPass','pfPass','pfPass2'].forEach(id=>document.getElementById(id)?.addEventListener('input',updateProfilePasswordButtonState));
  updateProfileEditState();
  updateProfilePasswordButtonState();
}
// Account details and password are independent: separate forms, state, validation and requests.
let profileSaving = false, profilePasswordSaving = false;
function profileFormValues(){return {fullName:document.getElementById('pfName')?.value.trim()||'',email:document.getElementById('pfEmail')?.value.trim()||''};}
function profileAccountChanged(values=profileFormValues()){return values.fullName!==currentUser.fullName||values.email!==(currentUser.email||'');}
// Staff sign in with their email address; the internal username is not editable. Email rules apply only when it changes.
function profileAccountInvalidField(values=profileFormValues()){
  if(!values.fullName)return 'pfName';
  const email=document.getElementById('pfEmail');
  if(!values.email||(values.email.toLowerCase()!==(currentUser.email||'').trim().toLowerCase()&&email&&!email.checkValidity()))return 'pfEmail';
  return '';
}
function updateProfileEditState(){
  const form=document.getElementById('superProfileForm');if(!form)return;
  const changed=profileAccountChanged(),valid=!profileAccountInvalidField();
  const button=document.getElementById('saveProfileChanges'),status=document.getElementById('profileEditStatus');
  if(button)button.disabled=profileSaving||!changed||!valid;
  if(status)status.textContent=changed?'Unsaved changes':'No unsaved changes';
}
function resetProfileEdits(){
  const name=document.getElementById('pfName'),email=document.getElementById('pfEmail');
  if(name)name.value=currentUser.fullName;if(email)email.value=currentUser.email||'';
  updateProfileEditState();
}
function submitProfileAccount(){
  if(profileSaving)return;
  const form=document.getElementById('superProfileForm'),values=profileFormValues();
  if(!form||!profileAccountChanged(values))return;
  if(!values.fullName||!values.email){toast('Full name and email address are required.','err');return;}
  const invalidField=profileAccountInvalidField(values);
  if(invalidField){const invalid=document.getElementById(invalidField);toast(invalid?.id==='pfEmail'?'Enter a valid email address.':'Complete the account details.','err');invalid?.focus();return;}
  const db=loadDB();
  if(db.users.some(x=>x.id!==currentUser.id&&String(x.email||'').toLowerCase()===values.email.toLowerCase())){toast('That email address is already in use.','err');return;}
  // The sign-in email address is sensitive: confirm with the current password in a separate dialog.
  if(values.email.toLowerCase()===(currentUser.email||'').trim().toLowerCase()){saveProfileAccount(values,null);return;}
  openModal('Confirm account change',`<form id="profileConfirmForm" novalidate onsubmit="event.preventDefault();confirmProfileAccountChange()"><div class="field"><label for="pfConfirmPass">Current Password</label><div class="profile-password-input"><input id="pfConfirmPass" type="password" autocomplete="current-password" value="" required><button type="button" class="profile-pass-toggle" aria-label="Show password" aria-pressed="false" onclick="toggleProfilePassword('pfConfirmPass',this)">${profilePasswordEye(true)}</button></div></div></form>`,[
    {label:'Cancel',cls:'btn-ghost',action:closeModal},
    {label:'Confirm',cls:'btn-primary',action:confirmProfileAccountChange}
  ]);
  setTimeout(()=>document.getElementById('pfConfirmPass')?.focus(),0);
}
function confirmProfileAccountChange(){
  const input=document.getElementById('pfConfirmPass');if(!input)return;
  if(!input.value){toast('Enter your current password to confirm this change.','err');input.focus();return;}
  saveProfileAccount(profileFormValues(),input.value);
}
async function saveProfileAccount(values,currentPassword){
  if(profileSaving)return;
  const db=loadDB(),before={fullName:currentUser.fullName,email:currentUser.email||''};
  profileSaving=true;updateProfileEditState();
  const button=currentPassword?[...document.querySelectorAll('#activeModal .modal-foot .btn-primary')].pop():document.getElementById('saveProfileChanges');
  const restore=button?UniServeUX.setButtonLoading(button,'Saving…'):()=>{};
  try{
    const response=await fetch((globalThis.UniServeConfig?.apiBase||'http://127.0.0.1:8000/api')+'/profile',{
      method:'PATCH',headers:{Accept:'application/json','Content-Type':'application/json',Authorization:'Bearer '+(loadSession().token||'')},
      body:JSON.stringify({fullName:values.fullName,email:values.email,...(currentPassword?{current_password:currentPassword}:{})})
    });
    const result=await response.json().catch(()=>({}));
    if(!response.ok){toast(escapeHtml(Object.values(result.errors||{}).flat()[0]||result.message||'Account details could not be saved.'),'err');document.getElementById('pfConfirmPass')?.select();return;}
    const u2=result.user;
    db.users=db.users.filter(user=>user.id!==u2.id).concat(u2);
    logActivity(db,currentUser,'Updated own profile',{category:'Accounts',target:u2.email||u2.fullName,changes:diffFields(before,{fullName:u2.fullName,email:u2.email||''},{fullName:'Full name',email:'Email address'})});
    saveDB(db);currentUser=u2;saveSession({currentUser:u2,token:result.token});
    const initials=u2.fullName.split(' ').map(s=>s[0]).slice(0,2).join('');
    document.getElementById('userNameLbl').textContent=u2.fullName;document.getElementById('avatarInit').textContent=initials;
    // Refresh only the account section; anything typed in Change Password is left untouched.
    const identity=document.querySelector('.profile-identity strong'),avatar=document.querySelector('.profile-avatar');
    if(identity)identity.textContent=u2.fullName;if(avatar)avatar.textContent=initials;
    if(currentPassword)closeModal();
    resetProfileEdits();toast('Account details updated.','ok');
  }catch(_){toast('Cannot connect to UniServe. Check your connection and try again.','err');}
  finally{profileSaving=false;if(button?.isConnected)restore();updateProfileEditState();}
}
async function saveProfilePassword(){
  if(profilePasswordSaving)return;
  const currentInput=document.getElementById('pfCurrentPass'),currentPassword=currentInput?.value||'',pass=document.getElementById('pfPass')?.value||'',pass2=document.getElementById('pfPass2')?.value||'';
  if(!currentPassword){toast('Enter your current password.','err');currentInput?.focus();return;}
  if(!pass||!pass2){toast('Complete all password fields.','err');return;}
  if(!profilePasswordMeetsPolicy(pass)){toast('At least 12 characters with uppercase and lowercase letters, a number, and a special character.','err');return;}
  if(pass!==pass2){toast('Passwords do not match.','err');return;}
  profilePasswordSaving=true;updateProfilePasswordButtonState();
  const button=document.getElementById('saveProfilePassword'),restore=button?UniServeUX.setButtonLoading(button,'Saving…'):()=>{};
  try{
    const response=await fetch((globalThis.UniServeConfig?.apiBase||'http://127.0.0.1:8000/api')+'/password',{
      method:'POST',headers:{Accept:'application/json','Content-Type':'application/json',Authorization:'Bearer '+(loadSession().token||'')},
      body:JSON.stringify({current_password:currentPassword,new_password:pass,new_password_confirmation:pass2})
    });
    const result=await response.json().catch(()=>({}));
    if(!response.ok){toast(escapeHtml(Object.values(result.errors||{}).flat().join(' ')||result.message||'Password update failed.'),'err');return;}
    const db=loadDB(),u2=result.user;
    db.users=db.users.filter(user=>user.id!==u2.id).concat(u2);
    logActivity(db,currentUser,'Changed own password',{category:'Accounts',target:u2.email||u2.fullName,changes:[{field:'Password',from:'',to:'(changed)'}]});
    saveDB(db);currentUser=u2;saveSession({currentUser:u2,token:result.token});
    ['pfCurrentPass','pfPass','pfPass2'].forEach(id=>{const input=document.getElementById(id);if(input)input.value='';});
    toast('Password updated.','ok');
  }catch(_){toast('Cannot connect to UniServe. Check your connection and try again.','err');}
  finally{profilePasswordSaving=false;if(button?.isConnected)restore();updateProfilePasswordButtonState();}
}

renderSidebar();
document.addEventListener('DOMContentLoaded',async()=>{if(await window.staffSessionReady){const pending=sessionStorage.getItem('uniserve_pending_staff_module');sessionStorage.removeItem('uniserve_pending_staff_module');const initial=TITLES[pending]?pending:currentUser.requiresPasswordChange?'profile':sessionStorage.getItem('uniserve_super_view:'+currentUser.id)||'dashboard';initializeStaffModuleHistory(pending?'dashboard':initial);navigate(initial,pending?{fromSidebar:true,forceHistoryEntry:true}:{initial:true});}},{once:true});
