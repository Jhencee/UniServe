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
const AUDIT_CATEGORIES = ['Confidential', 'Authentication', 'Accounts', 'Settings', 'Data', 'Transactions', 'Queue', 'Appointments', 'Messages', 'Feedback', 'System'];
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
    logActivity(db, SYSTEM_ACTOR, `Auto-marked ${a.visitId} (${a.code}) as No-show &mdash; ${fmtMinutes(arr.lateMinutes)} past the scheduled time`, { category: 'Appointments', target: a.visitId });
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
  return {
    n: summary?.responses ?? 0,
    completed: summary?.completed ?? 0,
    avg: summary?.average ?? null,
    satPct: summary?.satisfactionPercent ?? null,
    rate: summary?.responseRate ?? null,
    withComment: summary?.withComment ?? 0,
    dist: (summary?.distribution || []).map(item => ({label: item.rating + ' star' + (item.rating === 1 ? '' : 's'), count: item.count})),
  };
}
function feedbackDashboardHtml(db) {
  const fs = feedbackStats(db);
  return `<div class="stat-grid">
    <div class="stat-card"><div class="lbl">Responses</div><div class="val">${fs.n}</div></div>
    <div class="stat-card"><div class="lbl">Average Rating</div><div class="val">${fs.avg == null ? '&mdash;' : fs.avg.toFixed(1)}</div></div>
    <div class="stat-card"><div class="lbl">Satisfied (4&ndash;5 stars)</div><div class="val">${fs.satPct == null ? '&mdash;' : fs.satPct + '%'}</div></div>
    <div class="stat-card"><div class="lbl">Response Rate</div><div class="val">${fs.rate == null ? '&mdash;' : fs.rate + '%'}</div></div></div>
    <div class="grid-2 grid-even"><div class="card"><div class="card-head"><div><h3>Ratings</h3><div class="desc">Stars given after completed visits</div></div></div><div class="card-pad">${fs.n ? svgBarChart(fs.dist) : emptyChart('No feedback received yet.')}</div></div>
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
function auditIntegrityControlHtml() {
  const available=(loadDB().activityLog||[]).some(entry=>!!entry.hash);
  return `<div class="audit-integrity-control"><div><strong>Browser audit check</strong><span>${available?'Check saved browser audit entries for checksum mismatches.':'No browser audit entries with checksums are available.'}</span></div><button class="btn btn-ghost btn-sm" onclick="verifyAuditIntegrity()" ${available?'':'disabled'}>${icon('check',14)} Verify integrity</button></div>`;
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
    calendar: 'M8 2v4M16 2v4M3 9h18M5 5h14a2 2 0 012 2v12a2 2 0 01-2 2H5a2 2 0 01-2-2V7a2 2 0 012-2z',
    alert: 'M12 3l9 16H3l9-16zM12 10v4M12 17.5v.01',
    chart: 'M4 20V10M10 20V4M16 20v-7M22 20H2',
    users: 'M17 21v-2a4 4 0 00-4-4H7a4 4 0 00-4 4v2M13 7a4 4 0 11-8 0 4 4 0 018 0M23 21v-2a4 4 0 00-3-3.87M17 3.13a4 4 0 010 7.75',
    lock: 'M5 11h14v9H5v-9zM8 11V7a4 4 0 118 0v4',
    shield: 'M12 3l8 3v6c0 5-8 9-8 9s-8-4-8-9V6l8-3zM8.5 12l2.5 2.5 4.5-5',
    heartbeat: 'M3 12h4l3-8 4 16 3-8h4',
    search: 'M11 19a8 8 0 100-16 8 8 0 000 16zM21 21l-4.35-4.35',
    plus: 'M12 5v14M5 12h14',
    print: 'M6 9V2h12v7M6 18H4a1 1 0 01-1-1v-6a1 1 0 011-1h16a1 1 0 011 1v6a1 1 0 01-1 1h-2M6 14h12v8H6v-8z',
    edit: 'M12 20h9M16.5 3.5a2.12 2.12 0 013 3L7 19l-4 1 1-4 12.5-12.5z',
    trash: 'M3 6h18M8 6V4a1 1 0 011-1h6a1 1 0 011 1v2m2 0v14a1 1 0 01-1 1H7a1 1 0 01-1-1V6h12z',
    x: 'M18 6L6 18M6 6l12 12',
    check: 'M20 6L9 17l-5-5',
    home: 'M3 12l9-9 9 9M5 10v10h14V10',
    bell: 'M18 8a6 6 0 0 0-12 0c0 7-3 7-3 9h18c0-2-3-2-3-9M10 21h4',
    userc: 'M12 12a5 5 0 100-10 5 5 0 000 10zM3 21a9 9 0 0118 0',
    ticket: 'M4 8a2 2 0 012-2h12a2 2 0 012 2v2a2 2 0 000 4v2a2 2 0 01-2 2H6a2 2 0 01-2-2v-2a2 2 0 000-4V8zM10 6v2M10 11v2M10 16v2',
    log: 'M4 4h16v16H4V4zM8 8h8M8 12h8M8 16h5',
    download: 'M12 3v12M7 10l5 5 5-5M4 21h16',
    gear: 'M12 15a3 3 0 100-6 3 3 0 000 6zM19.4 15a1.65 1.65 0 00.33 1.82l.06.06a2 2 0 11-2.83 2.83l-.06-.06a1.65 1.65 0 00-1.82-.33 1.65 1.65 0 00-1 1.51V21a2 2 0 01-4 0v-.09a1.65 1.65 0 00-1-1.51 1.65 1.65 0 00-1.82.33l-.06.06a2 2 0 11-2.83-2.83l.06-.06a1.65 1.65 0 00.33-1.82 1.65 1.65 0 00-1.51-1H3a2 2 0 010-4h.09a1.65 1.65 0 001.51-1 1.65 1.65 0 00-.33-1.82l-.06-.06a2 2 0 112.83-2.83l.06.06a1.65 1.65 0 001.82.33H9a1.65 1.65 0 001-1.51V3a2 2 0 014 0v.09a1.65 1.65 0 001 1.51 1.65 1.65 0 001.82-.33l.06-.06a2 2 0 112.83 2.83l-.06.06a1.65 1.65 0 00-.33 1.82V9a1.65 1.65 0 001.51 1H21a2 2 0 010 4h-.09a1.65 1.65 0 00-1.51 1z',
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
  if (!sess.token || !fresh || fresh.role !== 'SUPER_ADMIN' || !fresh.active) {
    location.href = '../Landing/landing.html';
    throw new Error('OSS UniServe: not an authorized Super Admin session — redirecting to login.');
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
  { key: 'reports', label: 'Reports', ic: 'chart' },
  { key: 'activitylog', label: 'Audit Trail', ic: 'log' },
  { key: 'systemhealth', label: 'System Health', ic: 'heartbeat' },
  { key: 'users', label: 'Admin Management', ic: 'users' },
  { key: 'settings', label: 'System Settings', ic: 'gear' },
  { key: 'backup', label: 'Backup & Data', ic: 'download' },
  { key: 'profile', label: 'My Profile', ic: 'userc' },
  { key: 'notifications', label: 'Notifications', ic: 'bell' },
];
const TITLES = {
  dashboard: ['Dashboard', "Current accounts and activity over the last 14 days"],
  systemhealth: ['System Health', 'API, background services, configuration and recovery readiness'],
  accessreview: ['Access Review', 'Privileged accounts and account lifecycle review'],
  reports: ['Reports', 'System oversight, accounts, security and configuration summaries'],
  activitylog: ['Audit Trail', 'Tracks user actions and changes'],
  users: ['Admin Management', 'Create and manage OSS Admin accounts &mdash; Super Admin only'],
  settings: ['System Settings', 'Office details, defaults & maintenance mode &mdash; Super Admin only'],
  backup: ['Backup & Data', 'Verified server data exports and recovery history &mdash; Super Admin only'],
  profile: ['My Profile', 'Manage your account details'],
  notifications: ['Notifications', 'System updates and items that need your review'],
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
    { label: 'Overview', keys: ['dashboard'] },
    { label: 'Monitoring', keys: ['reports', 'activitylog', 'systemhealth'] },
    { label: 'Administration', keys: ['users', 'settings', 'backup'] },
    { label: 'Account', keys: ['profile', 'notifications'] }
  ];
  document.getElementById('navList').innerHTML = groups.map(group =>
    `<li class="nav-category" role="presentation">${group.label}</li>` + group.keys.map(key => {
      const n = NAV.find(item => item.key === key);
      return `<li ${key==='notifications'?'id="sidebarNotifications"':''}><button class="nav-item ${state_view === n.key ? 'active' : ''}" title="${n.label}" onclick="navigate('${n.key}')">${icon(n.ic)}<span>${n.label}</span>${key==='notifications'?'<span class="notification-bell-count" hidden>0</span>':''}</button></li>`;
    }).join('')
  ).join('');
  if(typeof window.refreshSuperNotificationBadge==='function')window.refreshSuperNotificationBadge();
}
function navigate(key) {
  if (key === 'accessreview') key = 'users';
  if (!TITLES[key]) key = 'dashboard';
  state_view = key;
  sessionStorage.setItem('uniserve_super_view:'+currentUser.id,key);
  document.getElementById('pageTitle').textContent = TITLES[key][0];
  document.getElementById('pageSub').innerHTML = TITLES[key][1];
  renderSidebar();
  document.getElementById('sidebar').classList.remove('open');
  const renderers={notifications:()=>window.renderSuperNotifications(),dashboard:()=>renderDashboard(),reports:()=>renderReports(),activitylog:()=>renderActivityLog(),users:()=>renderUsers(),settings:()=>renderSettings(),backup:()=>renderBackup(),systemhealth:()=>renderSystemHealth(),accessreview:()=>renderAccessReview(),profile:()=>renderProfile()};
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
  const metric=(label,value,note)=>'<div class="stat-card"><div class="lbl dashboard-metric-label">'+dashboardMetricIcon(label)+label+(note==='Last 14 days'?' (last 14 days)':'')+'</div><div class="val">'+value+'</div></div>';
  const chartRows=items=>items.map(([label,count])=>({label,count}));
  const roleNames=['Super Admin','Admin'];
  const roleOf=user=>user.role==='SUPER_ADMIN'?'Super Admin':'Admin';
  const roleSeries=[{label:'Active',color:'var(--super-chart-5)',values:roleNames.map(role=>users.filter(u=>roleOf(u)===role&&u.active).length)},{label:'Disabled',color:'var(--super-chart-neutral)',values:roleNames.map(role=>users.filter(u=>roleOf(u)===role&&!u.active).length)}];
  const card=(title,desc,body,footer='')=>'<div class="card"><div class="card-head"><div><h3>'+title+'</h3><div class="desc">'+desc+'</div></div></div><div class="card-pad">'+body+'</div>'+(footer?'<div class="analytics-footer">'+footer+'</div>':'')+'</div>';
  const categorySummary=auditCategories.slice(0,5);
  if(auditCategories.length>5)categorySummary.push({label:'Other activity',count:auditCategories.slice(5).reduce((sum,row)=>sum+row.count,0)});
  const settingsByWeek=[{label:'Previous 7 days',count:settings.filter(e=>new Date(e.ts)<new Date(start.getTime()+7*86400000)).length},{label:'Latest 7 days',count:settings.filter(e=>new Date(e.ts)>=new Date(start.getTime()+7*86400000)).length}];
  document.getElementById('content').innerHTML='<div class="analytics-dashboard system-overview">'+
    '<section class="dash-section" aria-label="System metrics"><h3 class="overview-section-title">Current overview</h3><div class="stat-grid analytics-metrics">'+metric('Active staff accounts',users.filter(u=>u.active).length,'Current accounts')+metric('Disabled accounts',users.filter(u=>!u.active).length,'Current accounts')+metric('Failed or denied events',failed.length,'Last 14 days')+metric('Configuration updates',settings.length,'Last 14 days')+'</div></section>'+
    '<section class="dash-section" aria-labelledby="securityChartHeading"><div class="super-dashboard-section-head"><h3 class="overview-section-title" id="securityChartHeading">Security</h3><button type="button" class="analytics-link" onclick="navigate(\'activitylog\')">Review activity</button></div><div class="dashboard-today-grid">'+card('Failed or blocked actions','Daily events &middot; Last 14 days',failed.length?superComparisonChart(trend.labels,[{label:'Failed sign-ins',values:daily(entries.filter(signInFailed)).values},{label:'Other blocked actions',values:daily(failed.filter(e=>!signInFailed(e))).values}],'line','Failed and denied events per day'):emptyChart('No failed or blocked actions recorded.'),'A failed action does not always mean an attack.')+card('Sign-ins and blocked access','Last 14 days',outcomes.some(r=>r.count)?dashboardBarChart(outcomes,'Successful sign-ins, failed sign-ins and denied access'):emptyChart('No sign-in activity recorded.'))+'</div></section>'+
    '<section class="dash-section" aria-labelledby="activityChartHeading"><h3 class="overview-section-title" id="activityChartHeading">System activity</h3><div class="dashboard-today-grid super-activity-pair">'+card('Activity over time','Daily actions &middot; Last 14 days',entries.length?svgLineChart(trend,'System audit activity','events'):emptyChart('No activity recorded.'))+card('Changes to settings','Previous 7 days and latest 7 days',(settings.length||entries.some(e=>(e.category||inferCategory(e.action))==='Accounts'))?superComparisonChart(['Previous 7 days','Latest 7 days'],[{label:'Settings',values:settingsByWeek.map(row=>row.count)},{label:'Accounts',values:[dates.slice(0,7),dates.slice(7)].map(days=>entries.filter(e=>days.includes(reportDateKey(e.ts))&&(e.category||inferCategory(e.action))==='Accounts').length)}],'grouped','Settings and account changes by week'):emptyChart('No settings changes recorded.'))+'</div></section>'+
    '<section class="dash-section" aria-labelledby="accountOverviewHeading"><div class="super-dashboard-section-head"><h3 class="overview-section-title" id="accountOverviewHeading">Staff access</h3><button type="button" class="analytics-link" onclick="navigate(\'users\')">Manage accounts</button></div><div class="super-account-summary-grid">'+card('Staff roles','Current accounts',superComparisonChart(roleNames,roleSeries,'stacked','Staff accounts by role'))+card('Confidential access','Permissions for active service staff',admins.length?dashboardChart(chartRows(access),'donut','Active service administrators by confidential access',['var(--super-chart-1)','var(--super-chart-2)','var(--super-chart-3)']):emptyChart('No active service staff.'),admins.length+' active service staff')+'</div></section>'+
    '<section class="dash-section" aria-labelledby="auditChartHeading"><div class="super-dashboard-section-head"><h3 class="overview-section-title" id="auditChartHeading">Activity breakdown</h3><button type="button" class="analytics-link" onclick="navigate(\'reports\')">View reports</button></div>'+'<div class="dashboard-today-grid">'+card('Actions by category','Recorded actions &middot; Last 14 days',categorySummary.length?dashboardBarChart(categorySummary,'Audit events by category'):emptyChart('No activity recorded.'))+card('When activity happens','Weekday and hour &middot; Philippine time &middot; Last 14 days',entries.length?superActivityHeatmap(entries):emptyChart('No activity recorded.'))+'</div></section></div>';
    const overview=document.querySelector('.system-overview');
  const comparisons=document.createElement('section');
  comparisons.className='dash-section';
  const changeDays=dates.slice(-7).map(day=>({label:day.slice(5),accounts:entries.filter(e=>reportDateKey(e.ts)===day&&(e.category||inferCategory(e.action))==='Accounts').length,access:entries.filter(e=>reportDateKey(e.ts)===day&&(e.category||inferCategory(e.action))==='Confidential').length}));
  comparisons.innerHTML=card('Account and access changes','Total events · Last 7 days',changeDays.some(r=>r.accounts||r.access)?dashboardBarChart([{label:'Account changes',count:changeDays.reduce((sum,row)=>sum+row.accounts,0)},{label:'Access events',count:changeDays.reduce((sum,row)=>sum+row.access,0)}],'Account changes and confidential access events'):emptyChart('No account or access changes in the last 7 days.'));
  overview.append(comparisons);
  const chartGrid=document.createElement('div');
  chartGrid.className='super-dashboard-grid';
  chartGrid.setAttribute('aria-label','System overview charts');
  overview.querySelectorAll(':scope > .dash-section:not([aria-label="System metrics"])').forEach(section=>chartGrid.append(section));
  const chartsHeading=document.createElement('h3');
  chartsHeading.className='overview-section-title';
  chartsHeading.textContent='Activity and system insights';
  overview.append(chartsHeading,chartGrid);
  arrangeSuperDashboardCharts();
  if(typeof ResizeObserver!=='undefined'){
    window.superDashboardTrendObserver?.disconnect();
    const plot=overview.querySelector('[data-chart="overview"] .card-pad');
    if(plot&&entries.length){
      let lastWidth=0;
      window.superDashboardTrendObserver=new ResizeObserver(()=>{
        if(!plot.isConnected){window.superDashboardTrendObserver?.disconnect();return;}
        const style=getComputedStyle(plot);
        const width=Math.round(plot.clientWidth-parseFloat(style.paddingLeft)-parseFloat(style.paddingRight));
        if(width<100||width===lastWidth)return;
        lastWidth=width;
        plot.innerHTML=svgLineChart(trend,'System audit activity','events',{width});
      });
      window.superDashboardTrendObserver.observe(plot);
    }
  }
  if(typeof mountSystemOversight==='function')mountSystemOversight();
}

function arrangeSuperDashboardCharts(){
  const names={'Activity over time':'overview','Service status':'services','Staff roles':'roles','Changes to settings':'settings','Sign-ins and blocked access':'signins','Failed or blocked actions':'security','Actions by category':'categories','Confidential access':'access','When activity happens':'heatmap','Backups saved':'backups','Account and access changes':'changes'};
  document.querySelectorAll('.super-dashboard-grid .card').forEach(card=>{
    const name=names[card.querySelector('h3')?.textContent];
    if(name)card.dataset.chart=name;
  });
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
let systemReportType='overview', systemReportRange={from:'',to:''};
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
function selectSystemReport(value){if(!SYSTEM_REPORT_TYPES[value])return;systemReportType=value;renderReports();}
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
  add('Account and access activity',['Action','Events'],groups(entries.filter(e=>['Accounts','Confidential'].includes(categoryOf(e)))),'Includes recorded access grants, requests and unlocks; case contents are excluded.');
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
  add('Current configuration',['Setting','Value'],[['Organization',settings.orgName||'Not set'],['Session timeout',`${settings.sessionTimeout||30} mins`],['Maintenance mode',settings.maintenanceMode?'On':'Off'],['Parallel service',settings.allowParallelService?'Enabled':'Disabled'],['Student queue prefix',settings.queuePrefixStudent||'A'],['Guest queue prefix',settings.queuePrefixGuest||'G']],'Current settings at generation time; these are not historical snapshots.');
 }
 return {title:SYSTEM_REPORT_TYPES[systemReportType],period:!systemReportRange.from&&!systemReportRange.to?'All recorded dates':`${systemReportRange.from||'Start'} to ${systemReportRange.to||'Today'}`,sections};
}
function renderReports(){
 document.getElementById('content').innerHTML=`<div class="card system-report-page"><section class="system-report-controls no-print"><div class="card-head"><div class="toolbar"><button class="btn btn-primary btn-sm" onclick="printReport()">${icon('print',14)} Print report</button><button class="btn btn-ghost btn-sm" onclick="downloadReportExcel()">${icon('download',14)} Download Excel</button></div></div><div class="filter-bar"><select class="filter-select" aria-label="Report type" onchange="selectSystemReport(this.value)">${Object.entries(SYSTEM_REPORT_TYPES).map(([key,label])=>`<option value="${key}" ${key===systemReportType?'selected':''}>${label}</option>`).join('')}</select><div class="date-range" role="group" aria-label="Report dates"><span class="dr-ic">${icon('calendar',15)}</span><label class="dr-field">From<input class="date-in" type="date" aria-label="Report start date" value="${systemReportRange.from}" onchange="setSystemReportDate('from',this.value)"></label><span class="dr-sep">–</span><label class="dr-field">To<input class="date-in" type="date" aria-label="Report end date" value="${systemReportRange.to}" onchange="setSystemReportDate('to',this.value)"></label><span class="dr-actions"><button class="dr-btn" onclick="setSystemReportDate('today')">Today</button><button class="dr-btn" onclick="setSystemReportDate('all')">All dates</button></span></div></div></section><div id="systemReportOverview" class="system-report-overview"></div></div><div id="reportSheet" hidden aria-hidden="true"></div>`;
 renderSystemReportOverview();
}
function renderSystemReportOverview(){
 const model=systemReportModel(loadDB());
 const card=section=>'<section class="card'+(section.headers.length>3?' system-report-wide':'')+'"><div class="card-head"><div><h3>'+escapeHtml(section.title)+'</h3>'+(section.note?'<p class="desc">'+escapeHtml(section.note)+'</p>':'')+'</div></div><div class="table-wrap"><table><thead><tr>'+section.headers.map(h=>'<th>'+escapeHtml(h)+'</th>').join('')+'</tr></thead><tbody>'+(section.rows.length?section.rows.map(row=>'<tr>'+row.map(value=>'<td>'+escapeHtml(value)+'</td>').join('')+'</tr>').join(''):'<tr><td colspan="'+section.headers.length+'">No records to show.</td></tr>')+'</tbody></table></div></section>';
 const summary=systemReportType==='overview'?model.sections[0]:null;
 const metrics=summary?'<section class="card system-report-metrics" aria-label="Period summary">'+summary.rows.map(([label,value])=>'<div><span>'+escapeHtml(label)+'</span><strong>'+escapeHtml(value)+'</strong></div>').join('')+'</section>':'';
 document.getElementById('systemReportOverview').innerHTML='<p class="system-report-period">'+escapeHtml(model.period)+'</p>'+metrics+'<div class="system-report-grid">'+model.sections.filter(section=>section!==summary).map(card).join('')+'</div>';
}
function buildReport(){
 const model=systemReportModel(loadDB());
 document.getElementById('reportSheet').innerHTML=reportLetterhead()+`<div class="report-title-block"><h2>${escapeHtml(model.title)}</h2><div class="report-meta"><span>Period: ${escapeHtml(model.period)}</span><span>Generated: ${escapeHtml(actionText(fmtDateTime(new Date())))} by ${escapeHtml(currentUser.fullName)}</span></div></div><div class="compact-office-report">`+model.sections.map(s=>`<table class="rpt-table compact-report-table"><caption>${escapeHtml(s.title)}</caption><thead><tr>${s.headers.map(h=>`<th>${escapeHtml(h)}</th>`).join('')}</tr></thead><tbody>${s.rows.length?s.rows.map(row=>`<tr>${row.map(value=>`<td>${escapeHtml(value)}</td>`).join('')}</tr>`).join(''):`<tr><td colspan="${s.headers.length}">No records to show.</td></tr>`}</tbody></table>${s.note?`<p class="doc-footnote">${escapeHtml(s.note)}</p>`:''}`).join('')+reportSignatureBlock()+'</div>';
}
function printReport(){
 const sheet=document.getElementById('reportSheet');if(!sheet)return;
 buildReport();
 printInjected(sheet.innerHTML,true);const db=loadDB();logActivity(db,currentUser,`Printed ${SYSTEM_REPORT_TYPES[systemReportType]} report`,{category:'System'});saveDB(db);
}
function downloadReportExcel(){
 const db=loadDB(),model=systemReportModel(db),rows=[['Office of Student Services'],[model.title],['Period',model.period],['Generated',actionText(fmtDateTime(new Date()))],['Generated by',currentUser.fullName],[]],headingRows=[0,1];
 for(const section of model.sections){headingRows.push(rows.length);rows.push([section.title]);if(section.note)rows.push([section.note]);headingRows.push(rows.length);rows.push(section.headers,...(section.rows.length?section.rows:[['No recorded activity for these dates.']]),[]);}
 SpreadsheetExport.download(`OSS_${systemReportType}_Report_${today()}.xlsx`,rows,[38,32,32,28,24],{sheetName:'System Report',headingRows,filter:false});
 logActivity(db,currentUser,`Downloaded ${model.title} report`,{category:'Data'});saveDB(db);toast('Report downloaded.','ok');
}


const RANGES = { audit: { from: '', to: '' } };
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
  auditState.page = 1;
  renderActivityLog();
}

let auditState = { q: '', cat: '', user: '', page: 1 };
const AUDIT_PAGE_SIZE = 25;
let auditRowsCache = [];
function auditFiltered(db) {
  const q = auditState.q.toLowerCase(), r = RANGES.audit;
  const from = r.from ? new Date(r.from + 'T00:00:00') : null, to = r.to ? new Date(r.to + 'T23:59:59') : null;
  return db.activityLog.filter(e => {
    if (auditState.cat && categoryOf(e) !== auditState.cat) return false;
    if (auditState.user && e.user !== auditState.user) return false;
    if (from && new Date(e.ts) < from) return false;
    if (to && new Date(e.ts) > to) return false;
    if (q) {
      const hay = [e.user, auditActionLabel(e.action), e.target || '', ...(e.changes || []).map(c => `${c.field} ${c.from} ${c.to}`)].join(' ').toLowerCase();
      if (!hay.includes(q)) return false;
    }
    return true;
  });
}
function renderActivityLog() {
  const db = loadDB(), users = [...new Set(db.activityLog.map(r => r.user))].sort();
  document.getElementById('content').innerHTML = `
    <div class="card audit-legacy-card">
      <div class="card-head"><div><h3>Audit Trail <span class="badge-role">Super Admin</span></h3><div class="desc" id="auditCount"></div></div>
        <div class="toolbar audit-export-actions"><button class="btn btn-primary btn-sm" onclick="printAuditReport()">${icon('print', 14)} Print report</button><button class="btn btn-ghost btn-sm" onclick="exportAuditExcel()">${icon('download', 14)} Download Excel</button></div></div>
      ${auditIntegrityControlHtml()}
      <div class="filter-bar audit-filter-layout">${dateRangeHtml('audit')}
        <select class="filter-select" aria-label="Category" onchange="auditState.cat=this.value;auditState.page=1;renderLogTable()"><option value="">All categories</option>${AUDIT_CATEGORIES.map(c => `<option ${auditState.cat === c ? 'selected' : ''}>${c}</option>`).join('')}</select>
        <select class="filter-select" aria-label="User" onchange="auditState.user=this.value;auditState.page=1;renderLogTable()"><option value="">All users</option>${users.map(u => `<option ${auditState.user === u ? 'selected' : ''}>${escapeHtml(u)}</option>`).join('')}</select>
        <div class="search-box">${icon('search', 15)}<input id="auditQ" placeholder="Search user, action, target, Visit ID" value="${escapeHtml(auditState.q)}" oninput="auditState.q=this.value;auditState.page=1;renderLogTable()"></div></div>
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
  if(path.startsWith('queue/')){const status=/(Waiting|Called|Serving|Skipped|Completed|Cancelled)\s*$/.exec(raw)?.[1];return ({Waiting:'Visitor returned to waiting',Called:'Visitor called',Serving:'Service started',Skipped:'Visitor skipped',Completed:'Service completed',Cancelled:'Visit cancelled'})[status]||'Queue entry updated';}
  if(path==='appointments')return 'Appointment requested';if(path.startsWith('appointments/'))return 'Appointment schedule updated';
  if(path.startsWith('admins'))return method==='POST'?'Admin account created':method==='DELETE'?'Admin account removed':'Admin account updated';
  if(path==='calendar')return 'Office calendar updated';if(path==='settings')return 'System settings updated';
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
  document.getElementById('logBody').innerHTML = slice.length ? slice.map(r => `<tr>
    <td class="muted mono nw">${fmtDateTime(r.ts)}</td>
    <td>${escapeHtml(r.user)}<div class="muted" style="font-size:.72rem;">${escapeHtml(ROLES[r.role]?.label || r.role)}</div></td>
    <td>${auditCatPill(categoryOf(r))}</td><td>${escapeHtml(auditActionLabel(r.action))}</td><td>${auditDetailsHtml(r)}</td></tr>`).join('')
    : `<tr class="empty-row"><td colspan="5">No matching audit entries.</td></tr>`;
  document.getElementById('auditPager').innerHTML = `
    <p class="audit-pagination-info">Page <b>${auditState.page}</b> of ${pages}<span>${total} records</span></p>
    <nav class="audit-pagination-buttons" aria-label="Audit pages"><button class="btn btn-ghost btn-sm" ${auditState.page <= 1 ? 'disabled' : ''} onclick="auditState.page--;renderLogTable()">Previous</button>
    <button class="btn btn-ghost btn-sm" ${auditState.page >= pages ? 'disabled' : ''} onclick="auditState.page++;renderLogTable()">Next</button></nav>`;
}
function verifyAuditIntegrity() {
  const db = loadDB(), r = auditIntegrity(db), bad = r.bad;
  logActivity(db, currentUser, `Checked browser audit checksums (${bad.length ? bad.length + ' problem(s)' : 'no problems'})`, { category: 'System' });
  saveDB(db);
  openModal('Browser Audit Checksum Check', `
    <div class="alert-banner ${bad.length ? 'danger' : r.total > r.unsealed ? 'success' : 'warn'}"><div><b>${bad.length ? `${bad.length} checksum problem${bad.length === 1 ? '' : 's'} found` : r.total > r.unsealed ? 'No browser checksum mismatches' : 'No sealed entries available'}</b>${r.total - r.unsealed} of ${r.total} entries checked${r.unsealed ? `; ${r.unsealed} older entr${r.unsealed === 1 ? 'y has' : 'ies have'} no browser checksum and were not verified` : ''}.</div></div>
    ${bad.slice(0, 20).map(([e, why]) => `<div class="kv"><span class="mono">${fmtDateTime(e.ts)}</span><span>${escapeHtml(e.user)}: ${escapeHtml(auditActionLabel(e.action))}<div class="muted" style="font-size:.74rem;">${why}</div></span></div>`).join('')}
    <p class="field-hint" style="margin-top:12px;">This checks only retained browser checksums. It does not verify server audit integrity or prove that history is unchanged. Use System Health for current server evidence and keep protected independent audit copies.</p>`, []);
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

// Admin Management is implemented in admin-management.js.

function watchSuperSettings() {
 const host=document.getElementById('superSettings');if(!host)return;
 host.querySelectorAll('.settings-block').forEach(block=>{
   const controls=Array.from(block.querySelectorAll('input,textarea,select'));
   const value=input=>input.type==='checkbox'?input.checked:input.value;
   const initial=controls.map(value);
   const refresh=()=>{block.classList.toggle('has-unsaved-settings',controls.some((input,i)=>value(input)!==initial[i]));
     const status=document.getElementById('settingsSaveStatus');if(status)status.textContent=host.querySelector('.has-unsaved-settings')?'Unsaved changes':'No unsaved changes';};
   controls.forEach(input=>{input.oninput=refresh;input.onchange=refresh;});
 });
}
function markSuperSettingsSaved() {
 const status=document.getElementById('settingsSaveStatus');if(status)status.textContent='All settings saved';
 document.querySelectorAll('#superSettings .has-unsaved-settings').forEach(block=>block.classList.remove('has-unsaved-settings'));
 watchSuperSettings();
}
function renderSettings() {
  const s = loadDB().systemSettings;
  document.getElementById('content').innerHTML = `
    <div class="card" id="superSettings">
      <div class="settings-block"><h4>Office Details</h4><div class="desc-txt">Shown on the landing page and the visitor portal contact details.</div>
        <div class="field"><label>Organization Name</label><input id="stOrg" value="${escapeHtml(s.orgName)}"></div>
        <div class="form-row"><div class="field"><label>Support Email</label><input id="stEmail" value="${escapeHtml(s.supportEmail)}"></div><div class="field"><label>Support Phone</label><input id="stPhone" value="${escapeHtml(s.supportPhone)}"></div></div></div>
      <div class="settings-block"><h4>Queue Numbers</h4><div class="desc-txt">Prefixes for walk-in queue numbers. Scheduled appointments get no queue number &mdash; they are identified by their Visit ID.</div>
        <div class="form-row"><div class="field"><label>Student Prefix</label><input id="stQPrefixStudent" maxlength="2" value="${escapeHtml(s.queuePrefixStudent || 'A')}"></div><div class="field"><label>Guest Prefix</label><input id="stQPrefixGuest" maxlength="2" value="${escapeHtml(s.queuePrefixGuest || 'G')}"></div></div></div>
      <div class="settings-block"><h4>Appointment Policy</h4><div class="desc-txt">A scheduled visitor is called when their time arrives. Staff reviews late arrivals. Unchecked appointments become No-show after the threshold; staff can reschedule the same request without re-entering details.</div>
        <div class="form-row"><div class="field"><label>Grace Period (minutes)</label><input id="stGraceMin" type="number" min="0" max="180" value="${s.gracePeriodMinutes ?? DEFAULT_GRACE_MINUTES}"></div><div class="field"><label>No-Show Threshold (minutes)</label><input id="stNoShowMin" type="number" min="5" max="480" value="${s.noShowThresholdMinutes ?? DEFAULT_NOSHOW_MINUTES}"></div></div>
        <div class="field-hint">Example: with a 15-minute grace period and a 60-minute threshold, a 10:00 AM appointment is On Time until 10:15, Late from 10:16&ndash;11:00, and automatically No-show after 11:00.</div></div>
      <div class="settings-block"><h4>Service capacity</h4><div class="field"><label for="stAppointmentOffices">Appointment offices</label><textarea id="stAppointmentOffices" rows="1" readonly>Office of Student Services</textarea><p class="field-hint">Appointments are handled by OSS. Slots last 30 minutes and use the office calendar.</p></div><div class="field"><label for="stSlotCapacity">Appointments per time slot</label><input id="stSlotCapacity" type="number" value="1" readonly><p class="field-hint">One appointment per office at each time. Pending requests also reserve the slot.</p></div><div class="switch-row"><div><div class="lbl">Allow parallel service</div><div class="sub">Let each Admin call or serve multiple visitors at once. This does not increase appointment slots or office capacity. Off by default.</div></div><label class="switch"><input id="stParallel" type="checkbox" ${s.allowParallelService?'checked':''}><span class="track"></span></label></div></div>
      <div class="settings-block"><h4>Session</h4><div class="desc-txt">Admin and Super Admin sessions end after this many idle minutes. API sessions also require sign-in again after one hour.</div>
        <div class="field"><label>Session Timeout (minutes)</label><input id="stTimeout" type="number" min="5" max="120" value="${Number(s.sessionTimeout) || 30}"></div></div>
      <div class="settings-block"><h4>System Maintenance</h4><div class="desc-txt">Temporarily restrict visitor-facing access while the office performs maintenance.</div>
        <div class="switch-row"><div><div class="lbl">Maintenance Mode</div><div class="sub">New visits can't be started in the Visitor Portal; checking an existing visit and staff login stay available</div></div><label class="switch"><input type="checkbox" id="stMaint" ${s.maintenanceMode ? 'checked' : ''}><span class="track"></span></label></div></div>
      <div class="modal-foot" style="border-top:1px solid var(--border);"><span id="settingsSaveStatus" class="field-hint" role="status">No unsaved changes</span><button class="btn btn-primary" onclick="saveSettings()">Save Settings</button></div>
    </div>`;
  watchSuperSettings();
}
function saveSettings() {
  const db = loadDB(), s = db.systemSettings, before = { ...s }, v = id => document.getElementById(id).value;
  s.orgName = v('stOrg').trim() || s.orgName; s.supportEmail = v('stEmail').trim(); s.supportPhone = v('stPhone').trim();
  s.sessionTimeout = Math.max(5, Number(v('stTimeout')) || 30);
  s.maintenanceMode = document.getElementById('stMaint').checked;
  s.queuePrefixStudent = (v('stQPrefixStudent').trim() || 'A').toUpperCase().slice(0, 2); s.queuePrefixGuest = (v('stQPrefixGuest').trim() || 'G').toUpperCase().slice(0, 2);
  const grace = Number(v('stGraceMin')), noShow = Number(v('stNoShowMin'));
  s.gracePeriodMinutes = Number.isFinite(grace) && grace >= 0 ? grace : DEFAULT_GRACE_MINUTES;
  s.noShowThresholdMinutes = Number.isFinite(noShow) && noShow > s.gracePeriodMinutes ? noShow : Math.max(DEFAULT_NOSHOW_MINUTES, s.gracePeriodMinutes + 15);
  const view = o => ({ ...o, maintenanceMode: o.maintenanceMode ? 'On' : 'Off' });
  logActivity(db, currentUser, 'Updated system settings', { category: 'Settings', changes: diffFields(view(before), view(s), { orgName: 'Organization name', supportEmail: 'Support email', supportPhone: 'Support phone', sessionTimeout: 'Session timeout (min)', maintenanceMode: 'Maintenance mode', queuePrefixStudent: 'Student prefix', queuePrefixGuest: 'Guest prefix', gracePeriodMinutes: 'Grace period (min)', noShowThresholdMinutes: 'No-show threshold (min)' }) });
  saveDB(db); toast('System settings saved.', 'ok'); renderSettings();
}

function renderBackup() { renderServerBackups(); }
async function exportAllData(){ await downloadSystemBackup(); }

function renderProfile() {
  const u = currentUser, initials = u.fullName.split(' ').map(s => s[0]).slice(0, 2).join('');
  document.getElementById('content').innerHTML = `
    <div class="card staff-profile-card super-profile-card">
      <div class="profile-head"><div class="profile-avatar">${initials}</div><div><div style="font-weight:700; font-size:1.05rem;">${escapeHtml(u.fullName)}</div><span class="badge-role">${ROLES[u.role].label}</span></div></div>
      <div class="card-pad staff-profile-grid"><section class="staff-profile-details" aria-label="Profile details">
        <h4 class="profile-section-title">Account details</h4><p class="profile-section-note">Keep your name and contact information up to date.</p>
        <div class="field"><label>Full Name</label><input id="pfName" value="${escapeHtml(u.fullName)}"></div>
        <div class="field"><label>Username</label><input id="pfUser" value="${escapeHtml(u.username)}"></div>
        <div class="field"><label>Email</label><input id="pfEmail" type="email" value="${escapeHtml(u.email || '')}"></div>
        </section><section class="staff-profile-password" aria-label="Password and account confirmation">
        <h4 class="profile-section-title">Password &amp; confirmation</h4><p class="profile-section-note">Enter your current password to save account changes.</p>
        <div class="field"><label>Current Password</label><div class="profile-password-input"><input id="pfCurrentPass" type="password" autocomplete="current-password"><button type="button" class="profile-pass-toggle" aria-label="Show password" aria-pressed="false" onclick="toggleProfilePassword('pfCurrentPass',this)">${profilePasswordEye(true)}</button></div></div>
        <div class="form-row"><div class="field"><label>New Password</label><div class="profile-password-input"><input id="pfPass" aria-describedby="pfPasswordHint" type="password" placeholder="&bull;&bull;&bull;&bull;&bull;&bull;"><button type="button" class="profile-pass-toggle" aria-label="Show password" aria-pressed="false" onclick="toggleProfilePassword('pfPass',this)">${profilePasswordEye(true)}</button></div></div><div class="field"><label>Confirm New Password</label><div class="profile-password-input"><input id="pfPass2" type="password" placeholder="&bull;&bull;&bull;&bull;&bull;&bull;"><button type="button" class="profile-pass-toggle" aria-label="Show password" aria-pressed="false" onclick="toggleProfilePassword('pfPass2',this)">${profilePasswordEye(true)}</button></div></div></div>
        <p id="pfPasswordHint" class="field-hint" aria-live="polite" style="margin-bottom:10px;">At least 12 characters with uppercase and lowercase letters, a number, and a special character.</p>
        <p class="field-hint" style="margin-top:10px; margin-bottom:0;">Leave the new password fields blank to keep your password.</p>
      </section></div>
      <div class="profile-save-footer"><div class="profile-save-description"><strong>Save your profile</strong><p class="field-hint">Updates account details and any new password. Your current password is required.</p></div><button type="button" class="btn btn-primary" onclick="saveProfile()">Save profile</button></div></div>
      <section class="card super-profile-security" aria-label="Account security"><div class="profile-security-heading"><h4 class="profile-section-title">Account security</h4><p class="profile-section-note">Manage how you sign in and where your account is active.</p></div><div class="security-profile-tools"><div class="profile-security-row"><div><span>Two-step sign-in</span><small>Use an authenticator for extra sign-in protection.</small></div><button type="button" onclick="openSecurityMfa()">Manage</button></div><div class="profile-security-row"><div><span>Active sessions</span><small>Review and sign out of other sessions.</small></div><button type="button" onclick="openSecuritySessions()">View sessions</button></div></div></section>`;
}
async function saveProfile() {
  const name = document.getElementById('pfName').value.trim(), uname = document.getElementById('pfUser').value.trim(), pass = document.getElementById('pfPass').value, pass2 = document.getElementById('pfPass2').value;
  if (!name || !uname) { toast('Name and username are required.', 'err'); return; }
  const db = loadDB();
  if (db.users.some(x => x.id !== currentUser.id && x.username.toLowerCase() === uname.toLowerCase())) { toast('That username is already taken.', 'err'); return; }
  if (pass || pass2) {
    if (pass.length < 12 || pass.length > 72 || !/[A-Z]/.test(pass) || !/[a-z]/.test(pass) || !/[0-9]/.test(pass) || !/[^A-Za-z0-9\s]/.test(pass)) { toast('At least 12 characters with uppercase and lowercase letters, a number, and a special character.', 'err'); return; }
    if (pass !== pass2) { toast('Passwords do not match.', 'err'); return; }
  }
  let result;
  try {
    const response = await fetch((globalThis.UniServeConfig?.apiBase||'http://127.0.0.1:8000/api')+'/profile', {
      method: 'PATCH', headers: { Accept: 'application/json', 'Content-Type': 'application/json', Authorization: 'Bearer ' + (loadSession().token || '') },
      body: JSON.stringify({ fullName: name, username: uname, email: document.getElementById('pfEmail').value.trim(),
        current_password: document.getElementById('pfCurrentPass').value,
        new_password: pass || null, new_password_confirmation: pass2 || null })
    });
    result = await response.json();
    if (!response.ok) { toast(escapeHtml(Object.values(result.errors || {}).flat().join(' ') || result.message || 'Profile update failed.'), 'err'); return; }
  } catch (_) { toast('Cannot connect to UniServe. Check your connection and try again.', 'err'); return; }
  const before = { fullName: currentUser.fullName, username: currentUser.username }, u2 = result.user;
  db.users = db.users.filter(user => user.id !== u2.id).concat(u2);
  const changes = diffFields(before, { fullName: name, username: uname }, { fullName: 'Full name', username: 'Username' });
  if (pass) changes.push({ field: 'Password', from: '', to: '(changed)' });
  logActivity(db, currentUser, 'Updated own profile', { category: 'Accounts', target: uname, changes });
  saveDB(db); currentUser = u2; saveSession({ currentUser: u2, token: result.token });
  document.getElementById('userNameLbl').textContent = u2.fullName;
  document.getElementById('avatarInit').textContent = u2.fullName.split(' ').map(s => s[0]).slice(0, 2).join('');
  renderProfile(); toast('Profile updated.', 'ok');
}

renderSidebar();
navigate(sessionStorage.getItem('uniserve_super_view:'+currentUser.id)||'dashboard');
