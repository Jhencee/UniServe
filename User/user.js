// Use the shared modal, toast and status controls before page initialization.
UniServeUX.install();
const DB_KEY = 'ossuniserve_db_v1';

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

const VISITOR_TYPES = [
  { t: 'Student', ic: 'cap', sub: 'Enrolled at PUP' },
  { t: 'Guest', ic: 'users', sub: 'Visiting the campus' },
];
const GUEST_CLASSES = [
  { t: 'Parent/Guardian of a Student', ic: 'users', sub: 'Parent or guardian of a PUP student' },
  { t: 'Alumni', ic: 'cap', sub: 'PUP graduate or former student' },
  { t: 'Senior Citizen', ic: 'idcard', sub: 'Senior citizen visitor' },
];
const VALID_ID_TYPES = [
  "Driver's License", 'Passport', 'UMID', 'PhilID (National ID)',
  'Senior Citizen ID', 'PWD ID', "Voter's ID", 'PhilHealth ID', 'Other Government-Issued ID',
];
const UX_STEPS = ['Service', 'Entry method', 'Your details'];
const UX_MAX_FILE = 5 * 1024 * 1024;
const FEEDBACK_MAX = 300;
const uxReq = '<span class="req" aria-hidden="true">*</span>';
const ALLOWED_ATTACHMENT_TYPES = ['image/', 'application/pdf'];

const QUEUE_AVG_MINUTES = 4;
const DEFAULT_GRACE_MINUTES = 15;
const DEFAULT_NOSHOW_MINUTES = 60;
const AUDIT_MAX_ENTRIES = 2000;

function isOfficeHours(d = new Date()) { return OfficeCalendar.status(d).open; }
function officeHoursLabel() { return escapeHtml(OfficeCalendar.label()); }
function nextOpeningLabel(d = new Date()) { return OfficeCalendar.status(d).nextLabel; }
function officeHoursBannerHtml(kind) {
  const action = kind === 'chat' ? 'send a message to' : 'submit a request to';
  return isOfficeHours()
    ? `<div class="info-banner success">${icon('clock', 14)} OSS is open now. ${officeHoursLabel()}</div>`
    : `<div class="info-banner warn">${icon('alert', 14)} ${escapeHtml(OfficeCalendar.status().message)}. Next opening: ${escapeHtml(nextOpeningLabel())}.</div>`;
}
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

function uid(p) {
  const c = (Number(localStorage.getItem(DB_KEY + '_uidc')) || 1000) + 1;
  localStorage.setItem(DB_KEY + '_uidc', c);
  return p + c;
}
const pad2 = n => String(n).padStart(2, '0');
const officeTimeParts = d => { if(d==null||d==='')return null;const date=new Date(d);if(!Number.isFinite(date.getTime()))return null;return Object.fromEntries(new Intl.DateTimeFormat('en-US',{timeZone:'Asia/Manila',year:'numeric',month:'2-digit',day:'2-digit',hour:'2-digit',minute:'2-digit',hourCycle:'h23'}).formatToParts(date).map(part=>[part.type,part.value])); };
const fmtDate = d => { const p=officeTimeParts(d);return p?`${p.year}-${p.month}-${p.day}`:'—'; };
const fmtTime = d => { const p=officeTimeParts(d);if(!p)return '—';const h=Number(p.hour);return `${h%12||12}:${p.minute} ${h>=12?'PM':'AM'}`; };
const fmtDateTime = d => `${fmtDate(d)} · ${fmtTime(d)}`;
function formatVisitorDateTime(value){
  if(value==null||value==='')return 'Date unavailable';
  const dateOnly=typeof value==='string'&&/^\d{4}-\d{2}-\d{2}$/.test(value);
  const parsed=new Date(dateOnly?`${value}T00:00:00Z`:value);
  if(!Number.isFinite(parsed.getTime()))return 'Date unavailable';
  const dateLabel=new Intl.DateTimeFormat('en-US',{timeZone:dateOnly?'UTC':'Asia/Manila',month:'short',day:'numeric',year:'numeric'}).format(parsed);
  return dateOnly?dateLabel:`${dateLabel} · ${fmtTime(value)}`;
}
const today = () => fmtDate(new Date());
const randCode = prefix => {
  const chars = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
  let s = ''; for (let i = 0; i < 6; i++) s += chars[Math.floor(Math.random() * chars.length)];
  return `${prefix}-${s}`;
};
function escapeHtml(s) {
  if (s == null) return '';
  return String(s).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
}
function fmtFileSize(bytes) {
  if (typeof bytes !== 'number' || !Number.isFinite(bytes) || bytes < 0) return '';
  if (bytes < 1024) return bytes + ' B';
  if (bytes < 1024 * 1024) return (bytes / 1024).toFixed(1) + ' KB';
  return (bytes / (1024 * 1024)).toFixed(1) + ' MB';
}
function fmtWaitDuration(mins) {
  if (!mins || mins <= 0) return 'a few minutes';
  if (mins < 1) { const s = Math.max(1, Math.round(mins * 60)); return `${s} second${s === 1 ? '' : 's'}`; }
  if (mins < 60) { const m = Math.round(mins); return `${m} minute${m === 1 ? '' : 's'}`; }
  const h = Math.max(1, Math.round(mins / 60));
  return `${h} hour${h === 1 ? '' : 's'}`;
}

function titleCaseWords(s) { return String(s || '').replace(/\S+/g, w => w.charAt(0).toUpperCase() + w.slice(1)); }
function joinName(first, last) { return [String(first || '').trim(), String(last || '').trim()].filter(Boolean).join(' '); }
function autoCapitalizeInput(el) {
  if (!el) return;
  const pos = el.selectionStart, before = el.value, after = titleCaseWords(before);
  if (before !== after) { el.value = after; try { el.setSelectionRange(pos, pos); } catch (e) { } }
}
function formatContactInput(el) {
  const before = el.value;
  const cursor = el.selectionStart;
  let digits = before.replace(/\D/g, '');
  if (digits.startsWith('63')) digits = digits.slice(2);
  digits = digits.replace(/^0+/, '');
  // The field starts as "+63", so pasting "+639171234567" or "+63 0917..." after it doubles the country code.
  if (digits.length > 10 && digits.startsWith('63')) digits = digits.slice(2).replace(/^0+/, '');
  digits = digits.slice(0, 10);
  const groups = [digits.slice(0, 3), digits.slice(3, 6), digits.slice(6)].filter(Boolean);
  const formatted = '+63' + (groups.length ? ' ' + groups.join(' ') : '');
  if (before === formatted) return;
  // Preserve the editing position by counting digits before the caret.
  const digitsBefore = cursor == null ? null : before.slice(0, cursor).replace(/\D/g, '').length;
  el.value = formatted;
  if (digitsBefore != null && cursor < before.length) {
    let position = 0, count = 0;
    const prefixDigits = before.replace(/\D/g, '').startsWith('63') ? 0 : before.replace(/\D/g, '').startsWith('0') ? 1 : 2;
    const target = Math.max(2, digitsBefore + (prefixDigits === 1 ? 1 : prefixDigits));
    while (position < formatted.length && count < target) {
      if (/\d/.test(formatted[position])) count++;
      position++;
    }
    try { el.setSelectionRange(position, position); } catch (e) { }
  }
}
const PH_CONTACT_RE = /^(09\d{2}[-\s]?\d{3}[-\s]?\d{4}|\+639\d{2}[-\s]?\d{3}[-\s]?\d{4})$/;
const STUDENT_NO_RE = /^\d{4}-\d{5}-SM-\d$/;
function isValidContact(v) { return PH_CONTACT_RE.test(String(v || '').trim()) || /^9\d{9}$/.test(String(v || '').trim()); }
function normEmail(v) { return String(v || '').trim().toLowerCase(); }
function isValidEmail(v) { return /^[^\s@]+@[^\s@]+\.[^\s@]+$/i.test(normEmail(v)); }
const GMAIL_FORMAT_MESSAGE = 'Enter a valid Gmail address: letters, numbers and periods only, without a period at the start or end, and no two periods in a row.';
function isValidGmail(v) { const match=/^([a-z0-9.]{1,30})(\+[a-z0-9._-]{1,40})?@gmail\.com$/.exec(normEmail(v));return !!match&&!match[1].startsWith('.')&&!match[1].endsWith('.')&&!match[1].includes('..'); }
function isValidVisitorEmail(v, type) { const domain=normEmail(v).split('@').pop();if(domain==='gmail.com'&&!isValidGmail(v))return false;return isValidEmail(v)&&(type==='Student'?['gmail.com','iskolarngbayan.pup.edu.ph'].includes(domain):type==='Guest'&&domain==='gmail.com'); }
function visitorEmailIssue(v, type) {
  const email=normEmail(v);
  if(!email)return 'Enter your email address.';
  if(!isValidEmail(email))return 'Enter a complete email address, for example name@gmail.com.';
  if(email.endsWith('@gmail.com')&&!isValidGmail(email))return GMAIL_FORMAT_MESSAGE;
  return isValidVisitorEmail(email,type)?'':visitorEmailPolicyMessage(type);
}
function visitorEmailPolicyMessage(type) { return type==='Student'?'Students may use a @gmail.com or @iskolarngbayan.pup.edu.ph email address.':'Guests may use a @gmail.com email address.'; }
function isValidPersonName(v) { const name=String(v || '').trim(); return name.length >= 2 && name.length <= 74 && /^[\p{L}\p{M}][\p{L}\p{M}'\u2019\u2018 .-]*$/u.test(name); }
function isValidStudentNo(v) { return STUDENT_NO_RE.test(String(v || '').trim().toUpperCase()); }
function maskStudentNo(v) {
  const d = String(v || '').replace(/\D/g, '').slice(0, 10);
  let out = d.slice(0, 4);
  if (d.length > 4) out += '-' + d.slice(4, 9);
  if (d.length > 9) out += '-SM-' + d.slice(9);
  return out;
}
function maskStudentNoInput(el) { el.value = el.value.toUpperCase(); }
function formatStudentNoOnBlur(el) { if (/^\d{10}$/.test(el.value)) el.value = maskStudentNo(el.value); }

function markField(wrapId, ok, message) {
  const wrap = document.getElementById(wrapId);
  if (!wrap) return ok;
  wrap.classList.toggle('has-error', !ok);
  const err = wrap.querySelector('.field-error');
  if (err) { if (!err.id) err.id = wrapId + 'Error'; err.textContent = ok ? '' : (message || 'Check this field.'); err.setAttribute('role', 'alert'); }
  wrap.querySelectorAll('input:not([type="checkbox"]), select, textarea').forEach(input => { input.setAttribute('aria-invalid', String(!ok)); if (err) input.setAttribute('aria-describedby', err.id); });
  return ok;
}
// One rule per visitor field, shared by live validation and submission.
function visitorFieldIssue(p, suffix, isStudent) {
  const value = (document.getElementById(p + suffix)?.value || '').trim();
  const type = isStudent ? 'Student' : 'Guest';
  if (suffix === 'First') return !value ? 'Enter your first name.' : isValidPersonName(value) ? '' : 'Enter a valid first name using letters.';
  if (suffix === 'Last') return !value ? 'Enter your last name.' : isValidPersonName(value) ? '' : 'Enter a valid last name using letters.';
  if (suffix === 'IdNum') return !value ? 'Enter your student number.' : isValidStudentNo(value.toUpperCase()) ? '' : 'Use the format 0000-00000-SM-0.';
  if (suffix === 'IdType') return value ? '' : 'Select the type of ID you will present.';
  if (suffix === 'Contact') { const digits = value.replace(/\D/g,'').replace(/^(?:63|0)/,''); return !digits ? 'Enter your mobile number.' : isValidContact('+63' + digits) ? '' : 'Enter a valid PH mobile number (e.g. +639171234567).'; }
  if (suffix === 'Email') return visitorEmailIssue(value, type);
  return '';
}
const VISITOR_FIELD_LABELS = { First: 'first name', Last: 'last name', IdNum: 'student number', IdType: 'ID type', Contact: 'mobile number', Email: 'email address' };
function visitorFieldSuffixes(isStudent) { return ['First','Last',isStudent ? 'IdNum' : 'IdType','Contact','Email']; }
function focusFirstError() {
  const el = document.querySelector('.field.has-error input, .field.has-error select, .field.has-error textarea');
  if (!el) return;
  el.focus();
  el.scrollIntoView({ block: 'center', behavior: 'smooth' });
}
function uxEnter(e, fnName) {
  if (e.key !== 'Enter' || ['TEXTAREA', 'BUTTON'].includes(e.target.tagName)) return;
  e.preventDefault();
  const submit = e.currentTarget?.querySelector?.('[data-visitor-submit]');
  if (submit?.disabled) { globalThis.VisitorFormValidation?.revealAll(submit.dataset.visitorSubmit); return; }
  window[fnName]();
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
  return /^VIS[A-Z0-9]{8}$/.test(c) && !/^VIS-[A-Z0-9]{4}-[A-Z0-9]{4}$/.test(raw) ? `VIS-${c.slice(3)}` : raw;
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
    users: [
      { id: 'u1', username: 'admin', password: 'admin123', fullName: 'System Administrator', role: 'SUPER_ADMIN', active: true, email: 'sysadmin@oss.edu.ph', confidentialAccess: false },
    ],
    services: DEFAULT_SERVICES.map(s => ({ ...s, requirements: [...s.requirements] })),
    transactions: [], appointments: [], chats: [],
    activityLog: [], queues: [], queueCounters: {}, visitorLog: [], visitCounter: 0,
    systemSettings: {
      orgName: 'Office of Student Services', supportEmail: 'oss@university.edu.ph',
      supportPhone: '0917-000-0000', timezone: 'Asia/Manila', maintenanceMode: false,
      autoCloseChats: false, sessionTimeout: 30, queuePrefixStudent: 'A', queuePrefixGuest: 'G',
      gracePeriodMinutes: DEFAULT_GRACE_MINUTES, noShowThresholdMinutes: DEFAULT_NOSHOW_MINUTES,
    },
  };
}
function mkChat(o) { return { id: uid('CH'), status: 'Open', messages: [], staffUnread: 0, visitorUnread: 0, ...o }; }
function mkQueue(o) {
  return { id: uid('Q'), visitId: null, number: null, status: 'Waiting', createdAt: new Date(), checkedInAt: new Date(), scheduledAt: null, calledAt: null, servingAt: null, completedAt: null, assignedAdminId: null, assignedAdminName: null, transactionId: null, appointmentId: null, visitorLogId: null, recallCount: 0, isSenior: false, isPWD: false, possibleDuplicate: false, feedback: null, ...o };
}
const DATE_FIELDS = ['createdAt', 'updatedAt', 'calledAt', 'servingAt', 'completedAt', 'recalledAt', 'transferredAt', 'checkedInAt', 'scheduledAt', 'skippedAt', 'cancelledAt', 'startedAt', 'escalatedAt', 'submittedAt', 'ts', 'timeIn', 'timeOut'];
function reviveDates(obj) {
  if (Array.isArray(obj)) { obj.forEach(reviveDates); return obj; }
  if (obj && typeof obj === 'object') {
    Object.keys(obj).forEach(k => { if (DATE_FIELDS.includes(k) && obj[k]) obj[k] = new Date(obj[k]); else reviveDates(obj[k]); });
  }
  return obj;
}
function loadDB() {
  const raw = localStorage.getItem(DB_KEY);
  if (!raw) { const s = freshState(); s.services.sort((a, b) => a.label.localeCompare(b.label, undefined, { sensitivity: 'base' })); localStorage.setItem(DB_KEY, JSON.stringify(s)); return s; }
  try {
    const p = reviveDates(JSON.parse(raw));
    p.services = (p.services || []).sort((a, b) => a.label.localeCompare(b.label, undefined, { sensitivity: 'base' }));
    p.visitorLog = p.visitorLog || [];
    p.appointments = p.appointments || [];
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
function mkLog(user, role, action, ts) { return { id: uid('L'), user, role, action, ts: ts || new Date() }; }
const VISITOR_ACTOR = { fullName: 'Visitor Portal', role: 'VISITOR' };

function inferCategory(action) {
  const a = String(action || '').toLowerCase();
  if (/confidential/.test(a)) return 'Confidential';
  if (/logged (in|out)|login|logout/.test(a)) return 'Authentication';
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
function peopleAheadOf(db, entryId) {
  const idx = waitingQueueSorted(db).findIndex(q => q.id === entryId);
  return idx < 0 ? 0 : idx;
}
function servingQueueEntries(db) {
  return db.queues.filter(q => q.status === 'Serving' || q.status === 'Called').sort((a, b) => new Date(a.calledAt || 0) - new Date(b.calledAt || 0));
}
function cancelQueue(db, id, actor) {
  const q = db.queues.find(x => x.id === id);
  if (!q) return;
  q.status = 'Cancelled'; q.cancelledAt = new Date();
  const a = q.appointmentId ? db.appointments.find(x => x.id === q.appointmentId) : null;
  if (a) a.status = 'Cancelled';
  if (actor) logActivity(db, actor, `Cancelled ${queueRef(q)} (${q.visitId})`, { category: 'Queue', target: q.visitId });
}
function findService(db, key) { return db.services.find(x => x.key === key) || db.services.find(x => x.label === key); }
function serviceLabel(db, key) { const s = db.services.find(x => x.key === key); return s ? s.label : key; }
function serviceQueueLabel(db, e) { return e.serviceLabel || (e.serviceKey ? serviceLabel(db, e.serviceKey) : 'General Concern'); }

function isVisitorPaymentProofRequirement(label) { return /^(proof of (?:payment|fee payment)|payment (?:proof|receipt|confirmation)|receipt of payment|official receipt)(\s*(\(|:|-).*?)?$/i.test(String(label).trim().replace(/\s+/g,' ')); }
function appointmentHasOnlyPaymentProofRequirements(svc) { const list=svc?.appointmentRequirements??svc?.requirements;if(!Array.isArray(list))return false;const required=list.map(item=>String(item).trim()).filter(Boolean);return required.length>0&&required.every(isVisitorPaymentProofRequirement); }
function serviceOptionalRequirements(svc, type) { const list=type==='appointment'?svc?.appointmentOptionalRequirements:svc?.walkinOptionalRequirements;return Array.isArray(list)?list.map(item=>String(item).trim()).filter(Boolean).filter(label=>type!=='appointment'||!isVisitorPaymentProofRequirement(label)):[]; }
function serviceRequirements(svc, type) {
  const requirements=(type==='appointment'?svc?.appointmentRequirements:svc?.walkinRequirements)??svc?.requirements??[];
  if(type!=='appointment'||!Array.isArray(requirements))return requirements;
  return requirements.filter(label=>!isVisitorPaymentProofRequirement(label));
}
function computeReadiness(svc, attachments) {
  const requirements=[...new Set(serviceRequirements(svc,'appointment').map(label=>String(label).trim()).filter(Boolean))], required=requirements.length, files=attachments||[];
  const accepted=files.filter(file=>file.review?.status==='Accepted');
  const covered=new Set(accepted.filter(file=>!svc?.key||file.review?.serviceKey===svc.key).map(file=>file.review?.requirement).filter(label=>requirements.includes(label)));
  const mapped=files.map(file=>file.requirement||file.review?.requirement).filter(label=>requirements.includes(label));
  const uploaded=files.length&&mapped.length===files.length?new Set(mapped).size:Math.min(files.length,required);
  if(files.some(file=>['Needs correction','Invalid'].includes(file.review?.status)))return {status:'INCOMPLETE',label:'For Correction'};
  if(!required&&!files.length)return {status:'READY',label:'No uploads required'};
  if(uploaded<required)return {status:'INCOMPLETE',label:`Incomplete — ${uploaded} of ${required} requirements uploaded`};
  if(files.some(file=>file.review?.status!=='Accepted'))return {status:'FOR_REVIEW',label:'Pending Verification'};
  if(covered.size<required)return {status:'INCOMPLETE',label:`Incomplete — ${covered.size} of ${required} requirements covered`};
  return {status:'READY',label:`Accepted — ${accepted.length} ${accepted.length===1?'file':'files'}`};
}
function readinessPillHtml(r) {
  if (!r) return '';
  const cls = r.status === 'READY' ? 'ready' : (r.status === 'FOR_REVIEW' ? 'review' : 'incomplete');
  return `<span class="readiness-pill ${cls}">${escapeHtml(r.label)}</span>`;
}
function findActiveDuplicate(db, idNumber, svcKeyOrLabel, email) {
  const id = String(idNumber || '').trim().toLowerCase();
  const em = normEmail(email);
  if (!id && !em) return null;
  const same = x => (id && (x.idNumber || '').trim().toLowerCase() === id) || (em && normEmail(x.email) === em);
  const q = db.queues.find(x => same(x) && ['Waiting', 'Called', 'Serving'].includes(x.status) && (x.serviceKey === svcKeyOrLabel || x.serviceLabel === svcKeyOrLabel));
  if (q) return { type: 'queue', entry: q };
  const a = db.appointments.find(x => same(x) && !x.queueId && ['Requested', 'Booked'].includes(x.status) && x.service === svcKeyOrLabel);
  return a ? { type: 'appointment', entry: a } : null;
}
function duplicateWarningHtml(dup) {
  if (!dup) return '';
  const desc = dup.type === 'queue'
    ? `You already have an active visit (${escapeHtml(queueRef(dup.entry))}) for this same service.`
    : `You already have a pending scheduled request (${escapeHtml(dup.entry.code)}) for this same service.`;
  return `<div class="dup-warn">${icon('alert', 13)} Possible duplicate visit: ${desc} Use Check My Visit to view it, or continue only if you need a separate visit. <button class="btn btn-ghost btn-sm" onclick="closeModal();navigateVisitor('checkvisit')">Check My Visit</button></div>`;
}
function visitorHistoryFor(db, email, verifiedQueues = [], verifiedAppointments = []) {
  const em = normEmail(email);
  if (!em) return [];
  const known = new Set(), knownEntities = new Set(), rows = [];
  const emailVisitIds = new Set();
  const verifiedQueueIds=new Set(verifiedQueues.map(row=>row.id).filter(Boolean)),verifiedAppointmentIds=new Set(verifiedAppointments.map(row=>row.id).filter(Boolean));
  const allQueues=[...db.queues,...verifiedQueues],allAppointments=[...db.appointments,...verifiedAppointments];
  const queuesById=new Map(allQueues.filter(row=>row.id).map(row=>[row.id,row]));
  const appointmentsById=new Map(allAppointments.filter(row=>row.id).map(row=>[row.id,row]));
  const queueVisitIds=new Map(allQueues.filter(row=>row.id&&row.visitId).map(row=>[row.id,row.visitId]));
  const appointmentVisitIds=new Map(allAppointments.filter(row=>row.id&&(row.visitId||row.requestReference||row.code)).map(row=>[row.id,row.visitId||row.requestReference||row.code]));
  [...db.queues,...db.appointments,...verifiedQueues,...verifiedAppointments].forEach(x => {
    const verified=verifiedQueueIds.has(x.id)||verifiedAppointmentIds.has(x.id);
    if ((verified||normEmail(x.email)===em)&&x.visitId) emailVisitIds.add(x.visitId);
  });
  const mine = x => normEmail(x.email) === em || (x.visitId && emailVisitIds.has(x.visitId)) || verifiedQueueIds.has(x.id) || verifiedAppointmentIds.has(x.id) || verifiedQueueIds.has(x.queueId) || verifiedAppointmentIds.has(x.appointmentId);
  const add = (row, entityKeys) => {
    if (!row.ref || known.has(row.ref) || entityKeys.some(key=>knownEntities.has(key))) return;
    known.add(row.ref);entityKeys.forEach(key=>knownEntities.add(key));rows.push(row);
  };
  db.transactions.filter(mine).forEach(t => {
    const linkedQueue=t.queueId?queuesById.get(t.queueId):null,linkedAppointment=t.appointmentId?appointmentsById.get(t.appointmentId):null;
    const appointmentQueue=linkedAppointment?.queueId?queuesById.get(linkedAppointment.queueId):null;
    const ref=linkedQueue?.visitId||appointmentQueue?.visitId||queueVisitIds.get(t.queueId)||appointmentVisitIds.get(t.appointmentId)||t.visitId||t.code;if(!ref)return;
    const queueId=linkedQueue?.id||appointmentQueue?.id||t.queueId||linkedAppointment?.queueId||null;
    const appointmentId=linkedAppointment?.id||t.appointmentId||null;
    const entityKeys=[queueId&&`queue:${queueId}`,!queueId&&appointmentId&&`appointment:${appointmentId}`,!queueId&&!appointmentId&&`transaction:${t.id||ref}`].filter(Boolean);
    add({when:linkedQueue?.createdAt||appointmentQueue?.createdAt||t.createdAt,label:linkedQueue?.serviceLabel||linkedAppointment?.service||serviceLabel(db,t.service),status:linkedQueue?.status||t.status,ref,visitId:linkedQueue?.visitId||appointmentQueue?.visitId||t.visitId,queueId,appointmentId,entryType:linkedQueue?'queue':linkedAppointment?'appointment':'transaction'},entityKeys);
  });
  db.appointments.filter(mine).forEach(a => {
    const linkedQueue=a.queueId?queuesById.get(a.queueId):null,ref=linkedQueue?.visitId||queueVisitIds.get(a.queueId)||a.visitId||a.requestReference||a.code;if(!ref)return;
    const queueId=linkedQueue?.id||a.queueId||null,entityKeys=[queueId&&`queue:${queueId}`,!queueId&&`appointment:${a.id}`].filter(Boolean);
    add({when:linkedQueue?.createdAt||a.createdAt,label:linkedQueue?.serviceLabel||a.service,status:linkedQueue?.status||a.status,ref,visitId:linkedQueue?.visitId||a.visitId,queueId,appointmentId:a.id,entryType:linkedQueue?'queue':'appointment'},entityKeys);
  });
  db.queues.filter(mine).forEach(q => {
    const ref=q.visitId||q.number;if(!ref)return;
    const entityKeys=[q.id&&`queue:${q.id}`,!q.id&&`reference:${ref}`].filter(Boolean);
    add({when:q.createdAt,label:serviceQueueLabel(db,q),status:q.status,ref,visitId:q.visitId,queueId:q.id,appointmentId:q.appointmentId,entryType:'queue'},entityKeys);
  });
  return rows.sort((a, b) => new Date(b.when) - new Date(a.when));
}

function readFileAsDataURL(file) {
  return new Promise((resolve, reject) => {
    const r = new FileReader();
    r.onload = () => resolve({ name: file.name, size: file.size, type: file.type, dataUrl: r.result });
    r.onerror = reject;
    r.readAsDataURL(file);
  });
}
async function readFilesAsAttachments(list) { return Promise.all(Array.from(list || []).map(readFileAsDataURL)); }
function attachChip(a) { const size=fmtFileSize(a.size); return `<a class="attach-chip" href="${a.dataUrl}" download="${escapeHtml(a.name)}" target="_blank" rel="noopener noreferrer">${icon('paperclip', 13)}<span class="fname">${escapeHtml(a.name)}</span>${size?`<span class="fsize">${size}</span>`:''}</a>`; }
function attachListHtml(list, emptyText) {
  if (!list || !list.length) return `<div class="no-attach">${emptyText || 'No files uploaded.'}</div>`;
  return `<div class="attach-list">${list.map(attachChip).join('')}</div>`;
}
function requirementsBoxHtml(svc) {
  return requiredRequirementsHtml(svc)+optionalRequirementsHtml(svc);
}
function optionalRequirementsHtml(svc) {
  const items=svc?.optionalRequirements||[];
  return items.length?`<div class="req-box req-box-optional"><div class="req-title">${icon('folder',16)}<span>Supporting documents (optional)</span></div><ol class="document-requirements">${items.map(item=>`<li><span class="documents-file-icon">${icon('folder',16)}</span>${UniServeUX.expandableText(item)}</li>`).join('')}</ol></div>`:'';
}
function requiredRequirementsHtml(svc) {
  return svc && svc.requirements && svc.requirements.length
    ? `<div class="req-box"><div class="req-title">${icon('folder',16)}<span>Requirements</span></div><ol class="document-requirements">${svc.requirements.map(r => `<li><span class="documents-file-icon">${icon('folder',16)}</span>${UniServeUX.expandableText(r)}</li>`).join('')}</ol>${svc.requirements.length>5?'<button type="button" class="requirements-toggle" aria-expanded="false" onclick="toggleRequirements(this)"><span>See more</span><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg></button>':''}</div>` : '';
}
function serviceDurationDisplay(standards){
 const legacyTime=Number(standards?.processingTime)||0,unit=standards?.processingUnit||'';
 const parts=standards?.processingDuration&&typeof standards.processingDuration==='object'?standards.processingDuration:{workingDays:unit==='Working Days'?legacyTime:0,hours:unit==='Hours'?legacyTime:0,minutes:unit==='Minutes'?legacyTime:0};
 return [['workingDays','working day'],['hours','hour'],['minutes','minute']].filter(([key])=>Number(parts[key])>0).map(([key,label])=>Number(parts[key])+' '+label+(Number(parts[key])===1?'':'s')).join(', ');
}
function serviceStandardsHtml(service) {
  // Present only when the server includes verified, public service standards (ApplicantResponse::service).
  const standards=service?.arta;
  if(!standards)return '';
  const lines=value=>String(value||'').split(/\r?\n/).map(line=>line.trim()).filter(Boolean);
  const period=serviceDurationDisplay(standards);
  const facts=[];
  if(standards.classification)facts.push(['Classification',escapeHtml(standards.classification)]);
  const transactionType=({G2C:'G2C — Government to Citizen',G2B:'G2B — Government to Business',G2G:'G2G — Government to Government'})[standards.transactionType];
  if(transactionType)facts.push(['Type of transaction',escapeHtml(transactionType)]);
  const whoMayAvail=lines(standards.whoMayAvail);if(whoMayAvail.length)facts.push(['Who may avail',whoMayAvail.map(line=>`<p>${escapeHtml(line)}</p>`).join('')]);
  if(period)facts.push(['Expected processing time',escapeHtml(period)]);
  const fees=lines(standards.fees);if(fees.length)facts.push(['Fees',fees.map(line=>`<p>${escapeHtml(line)}</p>`).join('')]);
  const personnel=lines(standards.personnel);if(personnel.length)facts.push(['Responsible personnel',personnel.map(line=>`<p>${escapeHtml(line)}</p>`).join('')]);
  // Structured and legacy procedures; malformed serialized records render nothing.
  const procedureRenderer=globalThis.UniServeProcedures,rawProcedure=String(standards.procedures||'');
  const steps=procedureRenderer?procedureRenderer.html(rawProcedure,{agencyLabel:'Office:'})
    :/^UniServeProcedureSteps:/i.test(rawProcedure.trim())?'':lines(rawProcedure).length?`<div class="service-procedure-text">${lines(rawProcedure).map(line=>`<p>${escapeHtml(line)}</p>`).join('')}</div>`:'';
  const svg=(name,size)=>typeof icon==='function'?icon(name,size):'';
  if(!facts.length&&!steps)return '';
  const reference=String(standards.charterReference||'').trim(),page=String(standards.charterPageReference||'').trim();
  const fullReference=page&&!reference.includes(page)?reference+'; '+page:reference;
  const effective=/^\d{4}-\d{2}-\d{2}$/.test(standards.effectiveDate||'')?new Date(standards.effectiveDate+'T12:00:00+08:00').toLocaleDateString('en-PH',{timeZone:'Asia/Manila',month:'short',day:'numeric',year:'numeric'}):'';
  const url=String(standards.charterDocument?.officialUrl||'');
  const link=/^https?:\/\//i.test(url)?`<a href="${escapeHtml(url)}" target="_blank" rel="noopener noreferrer">View Citizen’s Charter${svg('external',13)}<span class="sr-only"> (opens in a new tab)</span></a>`:'';
  const charter=fullReference||link?`<p class="service-standards-charter">${fullReference?`<span>Citizen’s Charter: ${escapeHtml(fullReference)}${effective?' · Effective '+escapeHtml(effective):''}</span>`:''}${link}</p>`:'';
  return `<section class="documents-file-card service-standards" aria-labelledby="serviceStandardsHeading"><h4 class="documents-file-heading" id="serviceStandardsHeading">${svg('clock',16)}<span>Service standards</span></h4>${facts.length?`<dl class="service-standards-facts">${facts.map(([label,value])=>`<div><dt>${label}</dt><dd>${value}</dd></div>`).join('')}</dl>`:''}${steps?`<h5 class="service-standards-subheading">Service steps</h5>${steps}`:''}${charter}</section>`;
}
function toggleRequirements(button) {
  const expanded=button.getAttribute('aria-expanded')==='true';
  button.setAttribute('aria-expanded',String(!expanded));
  button.previousElementSibling.classList.toggle('requirements-expanded',!expanded);
  button.querySelector('span').textContent=expanded?'See more':'See less';
}
function serviceFileMatchesVisit(file,visitType){return !file.visitType||file.visitType==='both'||file.visitType===visitType;}
function documentsExamplesListHtml(service,visitType){
  const files=(service?.examples||[]).map((file,index)=>({file,index})).filter(({file})=>serviceFileMatchesVisit(file,visitType));
  if(!files.length)return '';
  return `<section class="documents-file-card documents-examples"><h4 class="documents-file-heading">${icon('file',16)}<span>Filled-out examples</span></h4><p class="documents-file-hint">Use these examples as a guide when completing your forms.</p><ul class="service-example-list">${files.map(({file,index})=>{const download=file.type==='application/vnd.openxmlformats-officedocument.wordprocessingml.document'||/\.docx$/i.test(file.name),action=download?'Download':'Open';return `<li class="service-example-row"><span class="documents-file-icon">${icon('file',16)}</span><span class="service-example-name">${escapeHtml(file.name)}</span><button type="button" class="service-example-action" aria-label="${action} ${escapeHtml(file.name)}" title="${action}" data-service-key="${escapeHtml(service.key)}" data-example-index="${index}" onclick="openServiceExample(this.dataset.serviceKey,Number(this.dataset.exampleIndex))">${icon(download?'download':'eye',16)}</button></li>`;}).join('')}</ul></section>`;
}
function documentsFormsHtml(service,visitType){
 const files=(service?.templates||[]).filter(file=>serviceFileMatchesVisit(file,visitType));
 if(!files.length)return '';
 return `<section class="documents-file-card"><h4 class="documents-file-heading">${icon('file',16)}<span>Downloadable forms</span><small>${files.length} ${files.length===1?'file':'files'}</small></h4><div class="documents-file-list">${files.map(file=>{const name=String(file.name||'Form'),match=name.match(/\.([a-z0-9]+)$/i),type=match?match[1].toUpperCase():'';return `<a class="documents-file-row" href="${escapeHtml(file.dataUrl||'')}" download="${escapeHtml(name)}" target="_blank" rel="noopener noreferrer"><span class="documents-file-icon">${icon('file',16)}</span><span class="documents-file-copy"><span>${escapeHtml(name.replace(/\.[a-z0-9]+$/i,''))}</span>${type?`<small>${escapeHtml(type)} document</small>`:''}</span><span class="documents-file-download">${icon('download',16)}</span></a>`;}).join('')}</div></section>`;
}
async function openServiceExample(key,index){
  let file=findService(loadDB(),key)?.examples?.[index];
  if(file&&!file.dataUrl){
    try{const result=await SharedAppointments.request('/services');const examples=result.services.find(service=>service.key===key)?.examples||[];file=examples.find(example=>example.name===file.name);}
    catch(_){toast('Could not load this example. Check your connection and try again.','err');return;}
  }
  const match=file?.dataUrl?.match(/^data:(application\/pdf|application\/vnd\.openxmlformats-officedocument\.wordprocessingml\.document|image\/png|image\/jpeg);base64,([A-Za-z0-9+/=]+)$/);
  if(!match){toast('This example could not be opened.','err');return;}
  try{
    const bytes=Uint8Array.from(atob(match[2]),character=>character.charCodeAt(0));
    const url=URL.createObjectURL(new Blob([bytes],{type:match[1]})),link=document.createElement('a');
    link.href=url;if(match[1]==='application/vnd.openxmlformats-officedocument.wordprocessingml.document')link.download=file.name;else link.target='_blank';link.rel='noopener noreferrer';link.click();setTimeout(()=>URL.revokeObjectURL(url),60000);
  }catch(_){toast('This example could not be opened.','err');}
}
function validateAttachments(files) {
  const problems = [], seen = new Set();
  Array.from(files || []).forEach(f => {
    if (!ALLOWED_ATTACHMENT_TYPES.some(t => f.type && f.type.startsWith(t))) problems.push(`"${f.name}" is not an image or PDF file.`);
    if (seen.has(f.name.toLowerCase())) problems.push(`"${f.name}" was selected more than once.`);
    seen.add(f.name.toLowerCase());
  });
  return problems;
}
function icon(name, size = 17) {
  const p = {
    checkin: 'M9 12l2 2 4-4M5 4h14a2 2 0 012 2v12a2 2 0 01-2 2H5a2 2 0 01-2-2V6a2 2 0 012-2z',
    calendar: 'M8 2v4M16 2v4M3 9h18M5 5h14a2 2 0 012 2v12a2 2 0 01-2 2H5a2 2 0 01-2-2V7a2 2 0 012-2z',
    folder: 'M3 7a2 2 0 012-2h4l2 2h8a2 2 0 012 2v8a2 2 0 01-2 2H5a2 2 0 01-2-2V7z',
    alert: 'M12 3l9 16H3l9-16zM12 10v4M12 17.5v.01',
    cap: 'M12 3l10 5-10 5L2 8l10-5zM6 11v5c0 1.5 3 3 6 3s6-1.5 6-3v-5',
    chart: 'M4 20V10M10 20V4M16 20v-7M22 20H2',
    users: 'M17 21v-2a4 4 0 00-4-4H7a4 4 0 00-4 4v2M13 7a4 4 0 11-8 0 4 4 0 018 0M23 21v-2a4 4 0 00-3-3.87M17 3.13a4 4 0 010 7.75',
    search: 'M11 19a8 8 0 100-16 8 8 0 000 16zM21 21l-4.35-4.35',
    idcard: 'M3 5h18v14H3V5zm4 4h.01M7 15h6M14 9h6M14 12h6',
    device: 'M3 4h18v13H3zM8 21h8M12 17v4',
    x: 'M18 6L6 18M6 6l12 12',
    check: 'M20 6L9 17l-5-5',
    chat: 'M21 15a2 2 0 01-2 2H7l-4 4V5a2 2 0 012-2h14a2 2 0 012 2z',
    paperclip: 'M21 11.5V7a4 4 0 00-8 0v10a3 3 0 006 0V9',
    home: 'M3 12l9-9 9 9M5 10v10h14V10',
    lock: 'M5 11h14v9H5v-9zM8 11V7a4 4 0 118 0v4',
    log: 'M4 4h16v16H4V4zM8 8h8M8 12h8M8 16h5',
    ticket: 'M4 8a2 2 0 012-2h12a2 2 0 012 2v2a2 2 0 000 4v2a2 2 0 01-2 2H6a2 2 0 01-2-2v-2a2 2 0 000-4V8zM10 6v2M10 11v2M10 16v2',
    megaphone: 'M3 11v2a2 2 0 002 2h1l3 5 1-1-1-4h5l6 4V6l-6 4H6a2 2 0 00-2 2z',
    arrowright: 'M5 12h14M13 5l7 7-7 7',
    download: 'M12 3v12M7 10l5 5 5-5M4 21h16',
    upload: 'M12 16V4m0 0 4 4m-4-4L8 8M4 16v4h16v-4',
    trash: 'M3 6h18M8 6V4a1 1 0 011-1h6a1 1 0 011 1v2m2 0v14a1 1 0 01-1 1H7a1 1 0 01-1-1V6h12z',
    external: 'M13 5h6v6M19 5l-9 9M19 13v5a1 1 0 01-1 1H6a1 1 0 01-1-1V6a1 1 0 011-1h5',
    file: 'M6 3h8l4 4v14H6zM14 3v4h4M9 12h6M9 16h6',
    eye: 'M2 12s3.5-6 10-6 10 6 10 6-3.5 6-10 6S2 12 2 12zM12 9a3 3 0 100 6 3 3 0 000-6z',
    clock: 'M12 22a10 10 0 100-20 10 10 0 000 20zM12 6v6l4 2',
  }[name] || 'M12 2v20';
  return `<svg width="${size}" height="${size}" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">${p.split('M').filter(Boolean).map(seg => `<path d="M${seg}"/>`).join('')}</svg>`;
}
function setTheme(t) {
  localStorage.setItem('ossuniserve_theme', t);
  document.documentElement.setAttribute('data-theme', t);
  document.querySelectorAll('[data-theme-btn]').forEach(b => b.classList.toggle('active', b.dataset.themeBtn === t));
}
setTheme(localStorage.getItem('ossuniserve_theme') || 'light');

function confirmSummaryHtml({ intro, notice, sections }) {
  const secs = (sections || []).map(s => {
    const rows = s.rows.filter(r => r[1]);
    if (!rows.length) return '';
    return `<section class="cf-sec"><h4 class="cf-sec-h">${escapeHtml(s.title)}</h4><dl class="cf-list">${rows.map(([l, v, strong]) => `<div class="cf-row${strong ? ' strong' : ''}"><dt>${escapeHtml(l)}</dt><dd>${escapeHtml(v)}</dd></div>`).join('')}</dl></section>`;
  }).join('');
  return `<div class="cf-sum">${intro ? `<p class="cf-intro">${intro}</p>` : ''}${secs}${notice ? `<p class="cf-notice">${icon('clock', 14)}<span>${notice}</span></p>` : ''}</div>`;
}
function confirmAction(title, bodyHtml, confirmLabel, onConfirm, onCancel, cancelLabel) {
  openModal(title, bodyHtml, [
    { label: cancelLabel || 'Cancel', cls: 'btn-ghost' + (cancelLabel === 'Edit details' ? ' edit-details-button' : ''), action: () => { closeModal(); if (onCancel) onCancel(); } },
    { label: confirmLabel || 'Confirm', cls: 'btn-primary', action: () => { closeModal(); onConfirm(); } },
  ]);
}

function visitorTermsHtml(prefix) {
  return `<div class="visitor-terms"><div class="visitor-terms-row"><input type="checkbox" id="${prefix}TermsAccepted" aria-required="true" aria-describedby="${prefix}TermsStatus" onchange="document.getElementById('${prefix}TermsStatus').textContent='';if(this.checked){this.checked=false;openVisitorTerms('${prefix}');}"><span><label for="${prefix}TermsAccepted">I accept the </label><button type="button" class="visitor-terms-link" onclick="openVisitorTerms('${prefix}')">Terms &amp; Conditions</button>. <span class="req" aria-hidden="true">*</span><span class="sr-only">(required)</span></span></div><p class="field-hint" id="${prefix}TermsStatus" role="status"></p></div>`;
}

async function openVisitorTerms(prefix) {
  const checkbox = document.getElementById(prefix + 'TermsAccepted');
  if (!checkbox) return;
  try {
    const response = await fetch('../Landing/terms.html');
    if (!response.ok) throw new Error('Terms unavailable');
    const page = new DOMParser().parseFromString(await response.text(), 'text/html');
    const article = page.querySelector('.terms-body');
    if (!article || !checkbox.isConnected) throw new Error('Terms unavailable');
    // Keep the policy inside this dialog rather than navigating away from the form.
    article.querySelectorAll('a').forEach(link => link.replaceWith(document.createTextNode(link.textContent)));
    const decide = accepted => {
      checkbox.checked = accepted;
      document.getElementById(prefix + 'TermsStatus').textContent = accepted
        ? ''
        : 'Terms declined. You must accept before submitting a visit.';
      closeModal();
      globalThis.VisitorFormValidation?.refresh();
    };
    openModal('Terms &amp; Conditions', `<div class="visitor-terms-content"><p>Please read these portal usage guidelines before submitting your visit.</p>${article.innerHTML}</div>`, [
      { label: 'No, I decline', cls: 'btn-ghost', action: () => decide(false) },
      { label: 'Yes, I accept', cls: 'btn-primary', action: () => decide(true) },
    ]);
  } catch (error) {
    toast('Could not load the Terms & Conditions. Please try again.', 'err');
  }
}

function requireVisitorTerms(prefix) {
  if (document.getElementById(prefix + 'TermsAccepted')?.checked) return true;
  const status = document.getElementById(prefix + 'TermsStatus');
  if (status) status.textContent = 'Please accept the Terms & Conditions before continuing.';
  toast('Please read and accept the Terms & Conditions before continuing.', 'err');
  openVisitorTerms(prefix);
  return false;
}

function isSeniorFromClassification(type, guestClass) { return type === 'Guest' && guestClass === 'Senior Citizen'; }
function visitorTypeLabel(type, guestClass) { const label=guestClass==='Parent/Guardian'?'Parent/Guardian of a Student':guestClass;return label ? `${type} (${label})` : type; }
function idTypeSelectHtml(id) {
  return `<select id="${id}"><option value="" disabled selected>Select ID type</option>${VALID_ID_TYPES.map(t => `<option value="${escapeHtml(t)}">${escapeHtml(t)}</option>`).join('')}</select>`;
}
function findVisitByRef(db, ref) {
  ref = normVisitRef(ref);
  if (!ref) return null;
  return db.queues.find(q => (q.visitId || '').toUpperCase() === ref) || db.appointments.find(a => (a.visitId || '').toUpperCase() === ref) || null;
}

document.getElementById('crestSlotF').innerHTML = `<img class="uniserve-app-logo" src="../Landing/uniserve.png" alt="UniServe logo" style="width:44px;height:44px;object-fit:contain;">`;

const VISITOR_NAV = [
  { key: 'visit', label: 'Start a Visit', ic: 'ticket' },
  { key: 'checkvisit', label: 'Check My Visit', ic: 'search' },
  { key: 'history', label: 'Visit History', ic: 'log' },
  { key: 'documents', label: 'Requirements & Forms', ic: 'log' },
  { key: 'chat', label: 'Chat with OSS', ic: 'chat' },
];
const VISITOR_TITLES = {
  visit: ['Start Your Visit', 'Choose a service and how you want to visit'],
  checkvisit: ['Check My Visit', 'Track your appointment, visit, or document pickup'],
  history: ['Visit History', 'Verify your email to see your past visits'],
  documents: ['Requirements & Forms', 'View requirements and filled-out examples'],
  chat: ['Chat with OSS', 'Send a message to the office'],
};

let visitorView = 'visit';
let visitorHubOpen = true;
let visitorNavigationVersion = 0;
let visitStep = sessionStorage.getItem('oss_visitStep') || 'pick';
let visitVisitorType = sessionStorage.getItem('oss_visitVisitorType') || 'Student';
let visitGuestClass = sessionStorage.getItem('oss_visitGuestClass') || null;
if(visitGuestClass==='Parent/Guardian')visitGuestClass='Parent/Guardian of a Student';
let visitSelectedService = (() => {
  try { const k = JSON.parse(sessionStorage.getItem('oss_visitSelectedService') || 'null'); const key = k && typeof k === 'object' ? k.key : k; return key ? findService(loadDB(), key) || null : null; }
  catch (e) { return null; }
})();
let myActiveQueueId = sessionStorage.getItem('oss_myActiveQueueId') || null;
let currentPublicChatId = sessionStorage.getItem('oss_chat_id') || null;
let ticketPollTimer = null;
let chatPollTimer = null;
let scheduleAttachments = [];
let feedbackStars = 0;
let chatFlow = null;

function persistSession() {
  sessionStorage.setItem('oss_visitStep', visitStep);
  sessionStorage.setItem('oss_visitVisitorType', visitVisitorType);
  sessionStorage.setItem('oss_visitGuestClass', visitGuestClass || '');
  sessionStorage.setItem('oss_visitSelectedService', JSON.stringify(visitSelectedService ? visitSelectedService.key : null));
  sessionStorage.setItem('oss_myActiveQueueId', myActiveQueueId || '');
  sessionStorage.setItem('oss_chat_id', currentPublicChatId || '');
}
// A different visitor verified in this tab: forget the previous visitor's open pass so it cannot block or leak into the new visit.
window.addEventListener('uniserve:visitor-verified',event=>{const ids=event.detail?.queueIds||[];if(myActiveQueueId&&!ids.includes(myActiveQueueId)){myActiveQueueId=null;if(visitStep==='ticket')visitStep='pick';persistSession();}});
function resetVisit() {
  clearVisitorDraft(); sessionStorage.removeItem('oss_activeAppointmentId'); scheduleAttachments = [];
  myActiveQueueId = null; visitStep = 'pick'; visitSelectedService = null;
  persistSession();
  navigateVisitor('visit');
}

(function initFromUrl() {
  const flow = new URLSearchParams(location.search).get('flow');
  if (flow && VISITOR_TITLES[flow]) visitorView = flow;
})();

let portalWasOpen = isOfficeHours();
function hideClosedScreen() { const el = document.getElementById('closedScreen'); if (el) el.remove(); document.body.style.overflow = ''; }
function visitTrackingAvailable() { return ["visit", "checkvisit", "history", "documents", "chat"].includes(visitorView); }
function renderClosedScreen() {
  if (visitorHubOpen) { hideClosedScreen(); return; }
  if (visitTrackingAvailable()) { hideClosedScreen(); return; }
  closeModal();
  stopTicketPolling(); stopAppointmentPassPolling(); stopChatPolling();
  hideClosedScreen();
  const el = document.createElement('div');
  el.id = 'closedScreen';
  el.setAttribute('role', 'status');
  el.innerHTML = `
    <div class="closed-card">
      <span class="closed-notice-icon" aria-hidden="true">${icon('clock', 20)}</span>
      <h2>${escapeHtml(OfficeCalendar.status().message)}</h2>
      <p>Walk-ins and visitor messages are available during office hours. Appointment requests and visit tracking remain available.</p>
      <div class="closed-next-opening"><span>Next opening</span><strong>${escapeHtml(nextOpeningLabel())}</strong></div>
      <div class="visit-pass-actions"><button class="btn btn-primary" onclick="navigateVisitor('visit');setVisitMethod('appointment')">Request an appointment</button><button class="btn btn-ghost" onclick="navigateVisitor('checkvisit')">Check my visit</button></div>
    </div>`;
  document.getElementById('visitorContent').replaceChildren(el);
}
function checkPortalHours() {
  const open = isOfficeHours();
  renderHubOfficeNotice();
  if (open === portalWasOpen) return;
  portalWasOpen = open;
  closeModal();
  if (open) toast('OSS is now open. Welcome!', 'ok');
  if(visitorHubOpen)return;
  if (sessionStorage.getItem('oss_activeAppointmentId')) { refreshAppointmentPass(); return; }
  if (myActiveQueueId) { renderQueueTicket(); return; }
  // Re-render the same page after an open/closed change; keep the service a visitor had opened
  // on Requirements & Forms instead of sending them back to the service list.
  navigateVisitor(visitorView, visitorView==='documents'?documentsServiceKey:'');
}
setInterval(checkPortalHours, 15000);
document.addEventListener('visibilitychange', () => { if (!document.hidden) checkPortalHours(); });

function maintenanceOn() { return !!loadDB().systemSettings.maintenanceMode; }
function renderMaintenanceNotice() {
  document.getElementById('visitorContent').innerHTML = `
    <div class="card card-pad visitor-page-wrap">
      <div class="visitor-maint-banner" role="status">
        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" aria-hidden="true" focusable="false"><circle cx="12" cy="12" r="9"/><path d="M12 11v5"/><circle cx="12" cy="7.5" r=".75" fill="currentColor" stroke="none"/></svg>
        <span class="visitor-maint-desktop">Visitor Portal is temporarily closed for maintenance.</span>
        <span class="visitor-maint-mobile">Visitor Portal under maintenance.</span>
      </div>
      <p style="font-size:.9rem; line-height:1.6; color:var(--text-soft); margin-bottom:16px;">New visits are paused. You can still check your visit or history. For help, contact the front desk.</p>
    </div>`;
}

function setVisitorHubState(open) {
  visitorHubOpen=open;
  const hub=document.getElementById('visitorHub'),content=document.getElementById('visitorContent'),bar=document.getElementById('visitorSectionBar');
  if(hub)hub.hidden=!open;
  if(content)content.hidden=open;
  if(bar)bar.hidden=open;
}
function renderHubOfficeNotice() {
  const notice = document.getElementById('visitorHubOfficeNotice');
  if (!notice) return;
  notice.hidden = false;
  const state=OfficeCalendar.status(), officers=OfficeCalendar.dutyOfficers();
  notice.innerHTML = `<div class="visitor-office-status"><span class="visitor-office-status-label">Office status</span><strong class="visitor-office-state">${state.open?'Open':state.lunch?'On Break':'Closed'}</strong>${state.open?'':`<span class="visitor-office-next">Next opening: ${escapeHtml(state.nextLabel)}</span>`}</div>${state.open||state.lunch?`<div class="visitor-office-duty"><span class="visitor-office-duty-label">Personnel on duty</span>${officers.length?`<ol>${officers.map(name=>`<li>${escapeHtml(name)}</li>`).join('')}</ol>`:'<span>Not assigned</span>'}</div>`:''}`;
}
function updateVisitorBackButton() {
  const button=document.querySelector('#visitorSectionBar button');
  if(button){const label=window.historyVisitOpen?'Back to records':'Back to services';button.setAttribute('aria-label',label);button.title=label;}
}
function visitorSectionBack() {
  if(visitorView==='documents'&&documentsServiceKey){openDocumentService('');updateVisitorBackButton();return;}
  if(window.historyVisitOpen){
    window.historyVisitOpen=false;stopTicketPolling();myActiveQueueId=null;
    sessionStorage.removeItem('oss_activeAppointmentId');persistSession();updateVisitorBackButton();navigateVisitor('history');
  }else {
    if(visitorView==='chat')clearChatSelection();
    const leavingTicket=!!myActiveQueueId;
    if(leavingTicket || visitStep==='pass'){
      myActiveQueueId=null;visitStep='pick';visitSelectedService=null;
      sessionStorage.removeItem('oss_activeAppointmentId');persistSession();
    }
    if(leavingTicket){navigateVisitor('visit');return;}
    showVisitorHub();
  }
}
function clearChatSelection() {
  if(currentPublicChatId){sessionStorage.removeItem('chat-token:'+currentPublicChatId);sessionStorage.removeItem('chat-code:'+currentPublicChatId);}
  currentPublicChatId=null;chatFlow=null;persistSession();
}
function showVisitorHub() {
  visitorNavigationVersion++;
  window.historyVisitOpen=false;updateVisitorBackButton();
  // Leaving the visit flow abandons any unsubmitted details.
  clearVisitorDraft();scheduleAttachments=[];documentsChecklist.clear();stopTicketPolling();stopChatPolling();closeModal();hideClosedScreen();
  if(visitorView==='visit'&&!myActiveQueueId&&visitStep!=='pass'){
    visitEntryMethod='';visitStep=visitSelectedService?'choose':'pick';persistSession();
  }
  setVisitorHubState(true);
  renderHubOfficeNotice();
  document.getElementById('visitorContent').innerHTML='';
  renderVisitorSidebar();
}
let activeWalkInLookupNavigation = null;
async function resumeActiveWalkIn() {
  const navigation = visitorNavigationVersion;
  const response = await fetch((globalThis.UniServeConfig?.apiBase || 'http://127.0.0.1:8000/api') + '/visits/active', {headers:{Accept:'application/json'},cache:'no-store'});
  if (!response.ok) throw new Error('Could not check your existing visits. Please try again.');
  const result = await response.json();
  if (visitorNavigationVersion !== navigation || visitorHubOpen || visitorView !== 'visit') return true;
  if (!result.queue) return false;
  showActiveWalkInNotice();
  return true;
}
function showActiveWalkInNotice() {
  openModal('Active walk-in', '<p>You already have an active walk-in visit. Use Check My Visit to view your Visit Pass.</p>', [
    {label:'Stay here',cls:'btn-ghost',action:closeModal},
    {label:'Check My Visit',cls:'btn-primary',action:()=>{closeModal();navigateVisitor('checkvisit');}}
  ]);
  document.querySelector('#activeModal .modal')?.classList.add('visit-instructions-modal');
}
function showVisitPassInstructions(kind,emailStatus='queued') {
  const delivery=emailStatus==='queued'?'A copy has been queued for delivery to your provided email address.':emailStatus==='sent'?'A copy has been sent to your provided email address.':emailStatus==='failed'||emailStatus==='unavailable'?'Your visit is saved, but the ticket email could not be delivered.': '';
  const text=kind==='walkin'
    ? `${delivery} Keep your Visit ID. To view your pass later, enter it in Check My Visit.`
    : `${delivery} Your request reference is available in Check My Visit. Wait for OSS confirmation before travelling.`;
  openModal(kind==='walkin'?'Visit pass reminder':'Appointment request submitted', `<p>${text}</p>`, [{label:'Got it',cls:'btn-primary',action:closeModal}]);
  document.querySelector('#activeModal .modal')?.classList.add('visit-instructions-modal');
}
function navigateVisitor(key,serviceKey='') {
  if(key!=='chat' && visitorView==='chat')clearChatSelection();
  if(key==='history'&&typeof window!=='undefined'&&!window.visitorHistoryGateEntering){
    if(typeof window.openVerifiedVisitorHistory==='function')window.openVerifiedVisitorHistory();
    else {window.pendingVisitorHistory=true;showVisitorHub();}
    return;
  }
  visitorNavigationVersion++;
  if(typeof setVisitorHubState==='function')setVisitorHubState(false);
  if(key==='visit')captureVisitorDraft();else {clearVisitorDraft();scheduleAttachments=[];}
  stopTicketPolling(); stopChatPolling();
  if (key === 'checkvisit') {
    myActiveQueueId = null;
    sessionStorage.removeItem('oss_activeAppointmentId');
    persistSession();
  }
  visitorView = key;
  document.getElementById('visitorPageTitle').textContent = VISITOR_TITLES[key][0];
  document.getElementById('visitorPageSub').textContent = VISITOR_TITLES[key][1];
  renderVisitorSidebar();
  portalWasOpen = isOfficeHours();
  if (!portalWasOpen && !visitTrackingAvailable()) { renderClosedScreen(); return; }
  hideClosedScreen();
  ({ visit: renderVisitScreen, checkvisit: renderCheckVisitScreen, history: renderHistoryScreen, documents: ()=>openDocumentsPage(serviceKey), chat: renderChatScreen })[key]();
}
function renderVisitorSidebar() {
  const db = loadDB();
  const unread = currentPublicChatId ? (db.chats.find(c => c.id === currentPublicChatId)?.visitorUnread || 0) : 0;
  const descriptions={visit:'Join the queue or request an appointment.',checkvisit:'Track your current transaction.',history:'View your previous transactions.',documents:'Find service requirements, forms, and filled-out examples.',chat:'Ask a question or follow up with OSS.'};
  const order=['documents','visit','checkvisit','history','chat'];
  document.getElementById('visitorNavList').innerHTML = order.map(key => {
    const n=VISITOR_NAV.find(item=>item.key===key);
    const badge = n.key === 'chat' ? unread : 0;
    const step=n.key==='documents'||n.key==='visit';
    const heading=n.key==='documents'?'<li class="visitor-hub-heading"><h2>Get started</h2></li>':n.key==='checkvisit'?'<li class="visitor-hub-heading visitor-manage-heading"><h2>Manage your visits</h2></li>':'';
    const marker=step?`<span class="visitor-step-caption"><span class="visitor-step-number">${n.key==='documents'?'1':'2'}</span>${n.key==='documents'?'Prepare your requirements':'Ready to proceed?'}</span>`:`<span class="visitor-hub-icon">${icon(n.ic,16)}</span>`;
    const action=step?`<span class="visitor-step-action">${n.key==='documents'?'Browse Services':'Start Transaction'}<svg class="visitor-step-arrow" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m12 5 7 7-7 7M19 12H5"/></svg></span>`:'';
    return `${heading}<li class="visitor-nav-${n.key}"><button data-service="${n.key}" class="nav-item ${!visitorHubOpen&&visitorView === n.key ? 'active' : ''}" ${!visitorHubOpen&&visitorView===n.key?'aria-current="page"':''} onclick="navigateVisitor('${n.key}')">${marker}<span class="visitor-hub-label"><b>${n.key==='chat'?'Need help?':n.label}</b><small>${descriptions[n.key]}</small></span>${badge ? `<span class="nav-badge">${badge}</span>` : ''}${action}</button></li>`;
  }).join('');
}

let documentsServiceKey='', documentsVisitType='walkin';
const documentsChecklist=new Map();
function updateDocumentsChecklist(input) {
  const key=input.dataset.serviceKey,checked=documentsChecklist.get(key)||new Set();
  if(input.checked)checked.add(input.value);else checked.delete(input.value);
  documentsChecklist.set(key,checked);
  globalThis.VisitorFormValidation?.refresh();
}
function documentsChecklistHtml(service) {
  if(!service.requirements?.length)return '';
  const checked=documentsChecklist.get(service.key)||new Set();
  const optional=service.optionalRequirements||[];
  // Walk-in requirements are information only: staff verify each document at the counter.
  return `<section class="documents-checklist" id="qRequirementList" aria-labelledby="qRequirementListTitle"><h4 class="documents-checklist-title" id="qRequirementListTitle">Requirements to bring</h4><p class="field-hint">Bring these to the counter. OSS staff will check them when your number is called.</p><ul class="documents-checklist-list">${service.requirements.map(requirement=>`<li class="documents-checklist-item">${escapeHtml(requirement)}</li>`).join('')}</ul>${optional.length?`<div class="documents-checklist-info"><p class="field-hint">Optional supporting documents (bring them if available):</p><ul>${optional.map(item=>`<li>${escapeHtml(item)}</li>`).join('')}</ul></div>`:''}</section>`;
}
function renderDocumentsPage() {
  const services=loadDB().services||[],service=services.find(s=>s.key===documentsServiceKey);
  const list=`<div class="visit-entry-heading"><h3>Requirements &amp; Forms</h3><p>Select a service to view its requirements and filled-out examples.</p></div><div class="ux-search">${icon('search',18)}<input type="search" placeholder="Search services" aria-label="Search services" oninput="filterDocumentServices(this.value)"></div><div class="documents-service-list" id="documentsServiceList">${services.map(s=>`<button type="button" class="svc-item" data-key="${escapeHtml(s.key)}" data-search="${escapeHtml((s.label+' '+(s.desc||'')).toLowerCase())}" onclick="openDocumentService(this.dataset.key)"><span class="svc-item-ic">${icon(s.icon||'home',18)}</span><span class="svc-item-tx"><b>${escapeHtml(s.label)}</b><small>${escapeHtml(s.desc||'')}</small></span><span class="svc-item-go" aria-hidden="true">${icon('arrowright',16)}</span></button>`).join('')}</div><p id="documentsServiceEmpty" class="field-hint" ${services.length?'hidden':''}>${services.length?'No services match your search.':'No services are available.'}</p>`;
  const selectedService=service?{...service,requirements:serviceRequirements(service,documentsVisitType),optionalRequirements:serviceOptionalRequirements(service,documentsVisitType)}:null;
  const details=service?`<div class="documents-service-heading"><h3>${escapeHtml(service.label)}</h3>${String(service.desc||'').trim()?`<p class="documents-service-description">${escapeHtml(String(service.desc).trim())}</p>`:'<p>Requirements and forms for this service.</p>'}</div><fieldset class="documents-visit-type"><legend>Visit type</legend><div class="documents-visit-options">${[['walkin','Walk-in'],['appointment','Appointment']].map(([value,label])=>`<label><input type="radio" name="documentsVisitType" value="${value}" ${documentsVisitType===value?'checked':''} onchange="documentsVisitType=this.value;renderDocumentsPage()"><span>${label}</span></label>`).join('')}</div></fieldset>${requirementsBoxHtml(selectedService)||'<p class="field-hint">No requirements listed for this visit type.</p>'}${documentsFormsHtml(service,documentsVisitType)}${documentsExamplesListHtml(service,documentsVisitType)}${serviceStandardsHtml(service)}`:list;
  document.getElementById('visitorContent').innerHTML=`<section class="visitor-page-wrap documents-page">${details}</section>`;
}
function openDocumentService(key){documentsServiceKey=key;renderDocumentsPage();const button=document.querySelector('#visitorSectionBar button');if(button){const label=key?'Back to all services':'Back to services';button.setAttribute('aria-label',label);button.title=label;}}
function filterDocumentServices(value){const rows=[...document.querySelectorAll('#documentsServiceList .svc-item')];rows.forEach(row=>row.hidden=!UniServeUX.matchesSearch(row.dataset.search||'',value));const empty=document.getElementById('documentsServiceEmpty');if(empty){empty.hidden=rows.some(row=>!row.hidden);empty.textContent=rows.length?'No services match your search.':'No services are available.';}}
async function openDocumentsPage(serviceKey='') {
  documentsServiceKey=serviceKey;renderDocumentsPage();
  const navigation=visitorNavigationVersion;
  try {
    if(!window.SharedAppointments)await new Promise(resolve=>document.addEventListener('DOMContentLoaded',resolve,{once:true}));
    if(visitorNavigationVersion!==navigation||visitorHubOpen||visitorView!=='documents')return;
    const result=await window.SharedAppointments.request('/services');const db=loadDB();db.services=result.services;saveDB(db);if(visitorNavigationVersion===navigation&&!visitorHubOpen&&visitorView==='documents')renderDocumentsPage();
  }
  catch(e){if(!visitorHubOpen&&visitorView==='documents')toast('Could not refresh documents. Please try again.','err');}
}

function stepperHtml(n) {
  return `<nav class="stepper" aria-label="Progress">${UX_STEPS.map((label, i) => {
    const s = i + 1, cls = s < n ? 'done' : (s === n ? 'current' : '');
    const inner = `<span class="stepper-n">${s < n ? icon('check', 11) : s}</span><span class="stepper-l">${label}</span>`;
    const attrs = s < n ? `onclick="uxGoStep(${s})"` : `disabled ${s === n ? 'aria-current="step"' : ''}`;
    return `<button type="button" class="stepper-i ${cls}" ${attrs}>${inner}</button>`;
  }).join('<span class="stepper-sep"></span>')}</nav>`;
}
function uxGoStep(s) { captureVisitorDraft(); visitStep = s === 1 ? 'pick' : 'choose'; persistSession(); renderVisitScreen(); }

function renderVisitScreen() {
  if(visitorHubOpen)return;
  if(activeWalkInLookupNavigation === visitorNavigationVersion)return;
  hideClosedScreen();
  if (myActiveQueueId) {
    if (loadDB().queues.some(x => x.id === myActiveQueueId)) { visitStep = 'ticket'; persistSession(); renderQueueTicket(); return; }
    myActiveQueueId = null; persistSession();
  }
  if (maintenanceOn()) { renderMaintenanceNotice(); return; }
  if (visitStep === 'pass' && sessionStorage.getItem('oss_activeAppointmentId')) { refreshAppointmentPass(); return; }
  if (visitStep === 'choose' && visitSelectedService) renderVisitChoose();
  else if (visitStep === 'walkin' && visitSelectedService) renderVisitWalkinForm();
  else if (visitStep === 'schedule' && visitSelectedService) renderVisitScheduleForm();
  else { visitStep = 'pick'; renderVisitPicker(); }
}
let visitEntryMethod = new URLSearchParams(location.search).get('entry') || '';
function setVisitMethod(method) { captureVisitorDraft(); visitEntryMethod=method; visitStep='pick'; visitSelectedService=null; persistSession(); renderVisitPicker(); }
function renderVisitPicker() {
  const db = loadDB();
  document.getElementById('visitorContent').innerHTML = `
    <section class="visit-start-page" aria-label="Start your visit">
    ${stepperHtml(1)}
    <div class="visit-entry-heading visitor-page-wrap"><h3>What brings you here?</h3><p>Select your visitor type, then choose one service for your visit.</p></div>
    <div class="ux-filters">
      <div class="ux-field">
        <span class="ux-label" id="vtLbl">I am a</span>
        <div class="seg" id="vtChooser" role="radiogroup" aria-labelledby="vtLbl">
          ${VISITOR_TYPES.map(o => `<button type="button" class="seg-btn ${visitVisitorType === o.t ? 'active' : ''}" role="radio" aria-checked="${visitVisitorType === o.t}" data-type="${o.t}" title="${escapeHtml(o.sub)}" onclick="setVisitorType('${o.t}')">${icon(o.ic, 16)}<span>${o.t}</span></button>`).join('')}
        </div>
      </div>
      <div class="ux-field" id="vtGuestClassBlock" ${visitVisitorType === 'Guest' ? '' : 'hidden'}>
        <label class="ux-label" for="guestClassSel">Guest type <em>(optional)</em></label>
        <select class="ux-select" id="guestClassSel" onchange="setGuestClassSel(this.value)">
          <option value="">Not applicable</option>
          ${GUEST_CLASSES.map(o => `<option value="${o.t}" ${visitGuestClass === o.t ? 'selected' : ''}>${o.t}</option>`).join('')}
        </select>
      </div>
    </div>
    <div class="ux-search">${icon('search', 18)}<input id="svcSearch" type="search" placeholder="Search services (e.g. good moral, ID, scholarship)" autocomplete="off" aria-label="Search services" oninput="filterServices(this.value)"></div>
    <div class="svc-list" id="svcList">
      ${db.services.map(s => `
        <button type="button" class="svc-item" data-q="${escapeHtml((s.label + ' ' + (s.desc || '')).toLowerCase())}" onclick="pickVisitService('${s.key}')">
          <span class="svc-item-ic">${icon(s.icon || 'home', 20)}</span>
          <span class="svc-item-tx"><b>${escapeHtml(s.label)}</b><small>${escapeHtml(s.desc || '')}</small></span>
          <span class="svc-item-go" aria-hidden="true">${icon('arrowright',16)}</span>
        </button>`).join('')}
    </div>
    <div class="cvx-empty" id="svcEmpty" hidden>No service matches your search. Try &ldquo;Other Student Services Documentation&rdquo; for anything not listed.</div>
    </section>`;
}
function filterServices(v) {
  let shown = 0;
  document.querySelectorAll('#svcList .svc-item').forEach(el => { const ok = UniServeUX.matchesSearch(el.dataset.q || '', v || ''); el.hidden = !ok; if (ok) shown++; });
  const empty = document.getElementById('svcEmpty');
  if (empty) empty.hidden = shown > 0;
}
function setVisitorType(t) {
  captureVisitorDraft();
  visitVisitorType = t;
  if (t !== 'Guest') visitGuestClass = null;
  persistSession();
  document.querySelectorAll('#vtChooser .seg-btn').forEach(b => { const on = b.dataset.type === t; b.classList.toggle('active', on); b.setAttribute('aria-checked', String(on)); });
  const block = document.getElementById('vtGuestClassBlock');
  if (block) { block.hidden = t !== 'Guest'; const sel = document.getElementById('guestClassSel'); if (sel) sel.value = visitGuestClass || ''; }
}
function setGuestClassSel(v) { visitGuestClass = v || null; persistSession(); }
function pickVisitService(key) {
  if (visitSelectedService?.key !== key) scheduleAttachments = [];
  visitSelectedService = findService(loadDB(), key);
  visitStep = 'choose';
  persistSession();
  if(visitEntryMethod==='appointment')startSchedule(); else if(visitEntryMethod==='walkin')startWalkIn(); else renderVisitChoose();
}
function renderVisitChoose() {
  const svc = visitSelectedService, db = loadDB();
  document.getElementById('visitorContent').innerHTML = `
    <section class="visit-choose-page" aria-label="Choose how to visit">
    ${stepperHtml(2)}
    <div class="svc-selected-bar">
      <div class="lbl">${escapeHtml(svc.label)}<small>${escapeHtml(visitorTypeLabel(visitVisitorType, visitGuestClass))} &middot; Selected service</small></div>
      <button class="btn btn-ghost btn-sm change-service-button" onclick="uxGoStep(1)">Change service</button>
    </div>
    ${serviceNoticeHtml(svc)}
    <div class="visit-entry-heading visitor-page-wrap"><h3>How would you like to visit?</h3><p>Choose an entry method to continue.</p></div>
    <div class="entry-method-grid">
      <button id="walkInEntryButton" class="svc-card entry-method-card" onclick="startWalkIn()" disabled aria-describedby="walkInEntryStatus">
        <span class="svc-ic">${icon('ticket', 22)}</span><h3>Walk in today</h3>
        <p>Get your Visit Pass and queue number now.</p>
        <span id="walkInEntryStatus" class="svc-go" role="status">${isOfficeHours()?'':'Only appointment requests are available at this time.'}</span>
      </button>
      <button class="svc-card entry-method-card" onclick="startSchedule()">
        <span class="svc-ic">${icon('calendar', 22)}</span><h3>Request an appointment</h3>
        <p>Choose your preferred date and an available slot. Staff approve or reschedule your request.</p>
        <span class="svc-go">Request an appointment</span>
      </button>
    </div><div class="visitor-page-wrap visit-calendar-link"><span class="field-hint">Planning an appointment? Check opening days.<button type="button" class="visit-calendar-icon" onclick="UniServeUX.visitorCalendar()" aria-label="View office availability" title="View office availability">${icon('calendar', 16)}</button></span></div>
    </section>`;
  refreshWalkInEntryAvailability();
}
async function refreshWalkInEntryAvailability() {
  const button=document.getElementById('walkInEntryButton'),status=document.getElementById('walkInEntryStatus');
  if(!button||!status||!isOfficeHours())return;
  try {
    const capacity=await UniServeUX.request('/walk-in-capacity');
    if(document.getElementById('walkInEntryButton')!==button)return;
    button.disabled=!capacity.accepting;
    const slots=n=>`${n} walk-in ${n===1?'slot':'slots'}`;
    // Say how many walk-in slots are still open, not "X of Y", which reads like a queue position.
    status.textContent=capacity.accepting?(capacity.dailyLimit?(capacity.remainingToday<=5?`Get a queue number · Only ${slots(capacity.remainingToday)} left today`:`Get a queue number · ${slots(capacity.remainingToday)} still open today`):'Get a queue number'):(capacity.message||'Only appointment requests are available at this time.');
  } catch (_) {
    if(document.getElementById('walkInEntryButton')===button){button.disabled=true;status.textContent='Walk-in availability could not be verified. Please try again later.';}
  }
}
function selectedBarHtml(title, svc) {
  return `<div class="svc-selected-bar">
      <div class="lbl">${title}<small>${escapeHtml(visitorTypeLabel(visitVisitorType, visitGuestClass))} &middot; ${escapeHtml(svc.label)}</small></div>
      <button class="btn btn-ghost btn-sm" onclick="uxGoStep(2)">Change entry method</button>
    </div>`;
}
function visitorFieldsHtml(p, isStudent) {
  const P = p.charAt(0).toUpperCase() + p.slice(1);
  return `
    <div class="form-row">
      <div class="field" id="fw${P}First"><label for="${p}First">First name ${uxReq}</label><input id="${p}First" placeholder="Juan" autocomplete="given-name" oninput="autoCapitalizeInput(this)"><div class="field-error"></div></div>
      <div class="field" id="fw${P}Last"><label for="${p}Last">Last name ${uxReq}</label><input id="${p}Last" placeholder="Dela Cruz" autocomplete="family-name" oninput="autoCapitalizeInput(this)"><div class="field-error"></div></div>
    </div>
    ${isStudent
      ? `<div class="field" id="fw${P}IdNum"><label for="${p}IdNum">Student number ${uxReq}</label><input id="${p}IdNum" maxlength="15" placeholder="0000-00000-SM-0" autocomplete="off" autocapitalize="characters" oninput="maskStudentNoInput(this)" onblur="formatStudentNoOnBlur(this)"><div class="field-error"></div></div>`
      : `<div class="field" id="fw${P}IdType"><label for="${p}IdType">Valid ID type ${uxReq}</label>${idTypeSelectHtml(p + 'IdType')}<div class="field-error"></div></div>`}`;
}
function validateVisitorFields(p, isStudent) {
  const P = p.charAt(0).toUpperCase() + p.slice(1);
  const v = id => document.getElementById(p + id).value.trim();
  const first = v('First'), last = v('Last'), contact = '+63' + v('Contact').replace(/\D/g,'').replace(/^(?:63|0)/,'');
  const idType = isStudent ? '' : document.getElementById(p + 'IdType').value;
  const idNumber = isStudent ? v('IdNum').toUpperCase() : '';
  const email = normEmail(v('Email'));
  let ok = true;
  visitorFieldSuffixes(isStudent).forEach(suffix => { const issue = visitorFieldIssue(p, suffix, isStudent); ok = markField(`fw${P}${suffix}`, !issue, issue) && ok; });
  if (!ok) { toast('Please fix the highlighted fields.', 'err'); focusFirstError(); return null; }
  return { first, last, idType, idNumber, contact, email, isPWD: !!document.getElementById(p + 'PWD')?.checked };
}

async function startWalkIn() {
  if(!isOfficeHours()){visitStep='choose';renderVisitChoose();return;}
  try{const capacity=await UniServeUX.request('/walk-in-capacity');if(!capacity.accepting){visitStep='choose';renderVisitChoose();return;}}catch(e){toast(escapeHtml(e.message),'err');return;} captureVisitorDraft(); visitStep = 'walkin'; persistSession(); renderVisitWalkinForm(); }
function renderVisitWalkinForm() {
  const svc = visitSelectedService, db = loadDB(), isStudent = visitVisitorType === 'Student';
  document.getElementById('visitorContent').innerHTML = `
    ${stepperHtml(3)}
    ${selectedBarHtml('Walk in today', svc)}
    <div class="card card-pad visitor-page-wrap visit-details-form" onkeydown="uxEnter(event,'confirmWalkInPrompt')"><div class="chat-contact-head"><h3>Your details</h3><p>Complete your information, then review it before getting your queue number.</p></div>
      <fieldset class="visitor-form-section"><legend>Personal details</legend>${visitorFieldsHtml('q', isStudent)}
      ${disabilityPriorityHtml('q')}</fieldset>
      <fieldset class="visitor-form-section"><legend>Contact details</legend><div class="form-row">
      <div class="field" id="fwQContact"><label for="qContact">Contact number ${uxReq}</label><div class="ph-phone-input"><span class="ph-phone-prefix" title="Philippines (+63)"><span class="ph-phone-flag" aria-hidden="true"><svg viewBox="0 0 30 20" width="24" height="16"><path fill="#0038a8" d="M0 0h30v10H0z"/><path fill="#ce1126" d="M0 10h30v10H0z"/><path fill="#fff" d="M0 0l17 10L0 20z"/><g fill="#fcd116"><circle cx="5.5" cy="10" r="2.2"/><path d="M5 6h1v8H5zM1.5 9.5h8v1h-8zM2.3 7.3l.7-.7 5.7 5.7-.7.7zM2.3 12.7L8 7l.7.7L3 13.4z"/><circle cx="2.4" cy="3.2" r=".8"/><circle cx="2.4" cy="16.8" r=".8"/><circle cx="13" cy="10" r=".8"/></g></svg></span><span class="sr-only">Philippines country code +63</span></span><input id="qContact" type="tel" inputmode="tel" autocomplete="tel" maxlength="24" placeholder="+63 917 123 4567" aria-label="Philippine mobile number, country code +63" onfocus="if (!this.value) this.value='+63'" oninput="formatContactInput(this)"></div><div class="field-error"></div></div>
      <div class="field" id="fwQEmail"><label for="qEmail">Email address ${uxReq}</label><input id="qEmail" type="email" autocomplete="email" placeholder="name@example.com" required><div class="field-error"></div></div>
      </div></fieldset>${documentsChecklistHtml({...svc,requirements:serviceRequirements(svc,'walkin'),optionalRequirements:serviceOptionalRequirements(svc,'walkin')})}<p class="field-hint" style="margin-bottom:14px;">* Required fields. Watch for your number and go to the assigned counter when called.</p>
      ${visitorTermsHtml('q')}
      <button class="btn btn-gold btn-block" id="qSubmitBtn" data-visitor-submit="q" onclick="confirmWalkInPrompt()">${icon('check', 16)} Review details</button>
    </div>`;
  restoreVisitorDraft('q');
  globalThis.VisitorFormValidation?.refresh();
}
async function checkRequiredFeedback(){
  const result=await SharedAppointments.request('/feedback-required');
  if(!result.pending)return false;
  openModal('Feedback required','<p class="feedback-required-message">Submit feedback after your visit to start another.</p>',[
    {label:'Close',cls:'btn-ghost',action:closeModal},
    {label:'View visit history',cls:'btn-primary',action:()=>{closeModal();navigateVisitor('history');}}
  ]);
  return true;
}
async function confirmWalkInPrompt() {
  if (!requireVisitorTerms('q')) return;
  if (!isOfficeHours()) { toast(`Walk-in queue numbers can only be issued ${officeHoursLabel()}.`, 'err'); renderClosedScreen(); return; }
  if (maintenanceOn()) { toast('The visitor portal is closed for maintenance.', 'err'); renderMaintenanceNotice(); return; }
  const svc = visitSelectedService, isStudent = visitVisitorType === 'Student';
  const vals = validateVisitorFields('q', isStudent);
  if (!vals) return;
  if (!requireRequirementAcknowledgments()) return;
  try { if(!await SharedAppointments.ensureEmail(vals.email,confirmWalkInPrompt,visitVisitorType)) return; }
  catch(error) { toast(escapeHtml(error.message),'err'); return; }
  try { if (await resumeActiveWalkIn()) return; }
  catch(error) { toast(escapeHtml(error.message),'err'); return; }
  const isSenior = isSeniorFromClassification(visitVisitorType, visitGuestClass);
  const name = joinName(vals.first, vals.last);
  const dup = findActiveDuplicate(loadDB(), vals.idNumber, svc.key, vals.email);
  const body = duplicateWarningHtml(dup) + confirmSummaryHtml({
    intro: 'Please check your details before you get your queue number.',
    sections: [
      { title: 'Your visit', rows: [['Service', svc.label, true], ['Entry method', 'Walk-in'], ['Priority', [isSenior ? 'Senior citizen' : '', vals.isPWD ? 'Person with disability' : ''].filter(Boolean).join(' / ')]] },
      { title: 'About you', rows: [['Name', name, true], ['Visitor type', visitorTypeLabel(visitVisitorType, visitGuestClass)], ['ID type', vals.idType], [isStudent ? 'Student number' : 'ID number', vals.idNumber], ['Contact number', vals.contact], ['Email', vals.email, true]] },
    ],
    notice: 'Your queue number is issued right after you confirm.',
  });
  confirmAction('Review your walk-in', body, 'Get My Queue Number', () => confirmWalkIn(!!dup, vals, name, isSenior), null, 'Edit details');
}
function requireRequirementAcknowledgments() {
  const acks = [...document.querySelectorAll('#qRequirementAcks [data-requirement-ack]')];
  const ok = acks.every(input => input.checked);
  markField('qRequirementAcks', ok, 'Confirm each requirement before continuing.');
  if (!ok) { toast('Confirm each requirement before continuing.', 'err'); document.getElementById('qRequirementAcks')?.scrollIntoView({ block: 'center' }); }
  return ok;
}
let walkInPending = false;
async function confirmWalkIn(possibleDuplicate, vals, name, isSenior) {
  if (!requireVisitorTerms('q')) return;
  try { if(!await SharedAppointments.ensureEmail(vals.email,()=>confirmWalkIn(possibleDuplicate,vals,name,isSenior),visitVisitorType)) return; }
  catch(error) { toast(escapeHtml(error.message),'err'); return; }
  if (walkInPending) return;
  if (!isOfficeHours()) { toast(`Walk-in queue numbers can only be issued ${officeHoursLabel()}.`, 'err'); renderClosedScreen(); return; }
  const svc = visitSelectedService, db = loadDB();
  let entry, existing = false;
  let ticketEmailStatus='unavailable';
  walkInPending = true;
  try {
    const response = await fetch((globalThis.UniServeConfig?.apiBase||'http://127.0.0.1:8000/api')+'/visits', {
      method: 'POST', headers: { Accept: 'application/json', 'Content-Type': 'application/json' },
      body: JSON.stringify({
    visitorType: visitVisitorType, serviceKey: svc.key, serviceLabel: svc.label, source: 'Walk-in',
    name, idNumber: vals.idNumber, idType: vals.idType, guestClass: visitGuestClass, contact: vals.contact, email: vals.email,
    isSenior, isPWD: !!vals.isPWD, possibleDuplicate,
      })
    });
    const result = await response.json();
    if (!response.ok) throw new Error(Object.values(result.errors || {}).flat().join(' ') || result.message || 'Could not start the visit.');
    entry = result.queue; existing = !!result.existing;ticketEmailStatus=result.ticketEmailStatus||'unavailable';
  } catch (error) { toast(escapeHtml(error instanceof TypeError ? 'We could not start your visit. Check your connection and try again.' : error.message), 'err'); return; }
  finally { walkInPending = false; }
  if(existing){showActiveWalkInNotice();return;}
  db.queues = db.queues.filter(q => q.id !== entry.id).concat(entry);
  if (!existing) logActivity(db, VISITOR_ACTOR, `Joined queue ${entry.number} (${entry.visitId}) &mdash; walk-in, ${entry.serviceLabel}`, { category: 'Queue', target: entry.visitId });
  saveDB(db);
  clearVisitorDraft();
  myActiveQueueId = entry.id; visitStep = 'ticket'; persistSession();
  toast(`Visit ${entry.visitId} started &mdash; queue number ${entry.number}.`, 'ok');
  await renderQueueTicket();
  if(myActiveQueueId===entry.id && !visitorHubOpen)showVisitPassInstructions('walkin',ticketEmailStatus);
}

function startSchedule() { captureVisitorDraft(); visitStep = 'schedule'; persistSession(); renderVisitScheduleForm(); }
function renderVisitScheduleForm() {
  const svc = visitSelectedService, isStudent = visitVisitorType === 'Student', reqs = serviceRequirements(svc,'appointment');
  document.getElementById('visitorContent').innerHTML = `
    ${stepperHtml(3)}
    ${selectedBarHtml('Request an appointment', svc)}
    <div class="card card-pad visitor-page-wrap visit-details-form" onkeydown="uxEnter(event,'confirmSchedulePrompt')"><div class="chat-contact-head"><h3>Your appointment details</h3><p>Choose a date and time. OSS will confirm or reschedule your request.</p></div>
      <fieldset class="visitor-form-section"><legend>Schedule</legend><input id="bkOffice" type="hidden" value="">
      <div class="form-row"><div class="field"><label for="bkDate">Preferred date ${uxReq}</label><input id="bkDate" type="text" placeholder="Choose an open date" readonly aria-haspopup="dialog" onclick="UniServeUX.visitorCalendar('bkDate')" onkeydown="if(event.key==='Enter'||event.key===' '){event.preventDefault();event.stopPropagation();UniServeUX.visitorCalendar('bkDate')}" onchange="refreshBookingSlots()" required></div><div class="field"><label for="bkTime">Available time slot ${uxReq}</label><select id="bkTime" required disabled><option value="">Choose a date first</option></select></div></div><p id="bkSlotStatus" class="field-hint" role="status" aria-live="polite"></p>
      </fieldset><fieldset class="visitor-form-section"><legend>Personal details</legend>${visitorFieldsHtml('bk', isStudent)}
      ${disabilityPriorityHtml('bk')}</fieldset>
      <fieldset class="visitor-form-section"><legend>Contact details</legend>
      <div class="form-row">
        <div class="field" id="fwBkContact"><label for="bkContact">Contact number ${uxReq}</label><div class="ph-phone-input"><span class="ph-phone-prefix" title="Philippines (+63)"><span class="ph-phone-flag" aria-hidden="true"><svg viewBox="0 0 30 20" width="24" height="16"><path fill="#0038a8" d="M0 0h30v10H0z"/><path fill="#ce1126" d="M0 10h30v10H0z"/><path fill="#fff" d="M0 0l17 10L0 20z"/><g fill="#fcd116"><circle cx="5.5" cy="10" r="2.2"/><path d="M5 6h1v8H5zM1.5 9.5h8v1h-8zM2.3 7.3l.7-.7 5.7 5.7-.7.7zM2.3 12.7L8 7l.7.7L3 13.4z"/><circle cx="2.4" cy="3.2" r=".8"/><circle cx="2.4" cy="16.8" r=".8"/><circle cx="13" cy="10" r=".8"/></g></svg></span><span class="sr-only">Philippines country code +63</span></span><input id="bkContact" type="tel" inputmode="tel" autocomplete="tel" maxlength="24" placeholder="+63 917 123 4567" aria-label="Philippine mobile number, country code +63" onfocus="if (!this.value) this.value='+63'" oninput="formatContactInput(this)"></div><div class="field-error"></div></div>
        <div class="field" id="fwBkEmail"><label for="bkEmail">Email address ${uxReq}</label><input id="bkEmail" type="email" autocomplete="email" placeholder="name@example.com"><div class="field-error"></div></div>
      </div>
      </fieldset><fieldset class="visitor-form-section"><legend>Upload requirements ${reqs.length||(!Array.isArray(svc.appointmentRequirements)&&!appointmentHasOnlyPaymentProofRequirements(svc))?'<span class="req" aria-hidden="true">*</span>':'(optional)'}</legend>
      <div class="field">
        ${reqs.length ? '<p class="field-hint">Upload at least one file for each requirement. OSS will review each file.</p><div id="bkRequirementUploads"></div>' : appointmentHasOnlyPaymentProofRequirements(svc) ? '<p class="field-hint">No supporting documents need to be uploaded for this appointment.</p>' : `
        <span class="visit-upload-label">Supporting documents ${Array.isArray(svc.appointmentRequirements)||appointmentHasOnlyPaymentProofRequirements(svc)?'(optional)':'<span aria-hidden="true">*</span>'}</span>
      <label class="dropzone" for="bkFiles" ondragover="event.preventDefault(); this.classList.add('drag')" ondragleave="this.classList.remove('drag')" ondrop="uxDropFiles(event)">
          ${icon('upload',20)}<span><b>Choose files</b> or drag them here</span><small>PDF, JPG or PNG &middot; 5 MB each, 40 MB total</small>
        </label>
        <input id="bkFiles" type="file" multiple hidden accept="application/pdf,image/png,image/jpeg" onchange="handleScheduleFilesChange(this)">`}
        <div id="bkReadiness"></div><div id="bkAttachPreview"></div>
      </div>
      </fieldset><p class="field-hint" style="margin-bottom:14px;">* Required fields. We will email you when OSS approves or reschedules your request.</p>
      ${visitorTermsHtml('bk')}
      <button class="btn btn-primary btn-block" id="bkSubmitBtn" data-visitor-submit="bk" onclick="confirmSchedulePrompt()">Review details</button>
    </div>`;
  restoreVisitorDraft('bk');
  loadBookingOffices();
  updateScheduleAttachUI();
  globalThis.VisitorFormValidation?.refresh();
}
let bookingSlotVersion=0;
async function loadBookingOffices(){
  const input=document.getElementById('bkOffice');
  try{const result=await SharedAppointments.request('/appointment-offices');if(!input.isConnected)return;input.value=result.offices.includes('Office of Student Services')?'Office of Student Services':(result.offices[0]||'');await refreshBookingSlots();}
  catch(error){if(input.isConnected){document.getElementById('bkSlotStatus').textContent='Could not load appointment availability. Please try again.';toast(escapeHtml(error.message),'err');}}
}
async function refreshBookingSlots(){
  const version=++bookingSlotVersion,office=document.getElementById('bkOffice')?.value,date=document.getElementById('bkDate')?.value,input=document.getElementById('bkTime'),status=document.getElementById('bkSlotStatus');
  if(!input)return;input.disabled=true;input.innerHTML='<option value="">'+(office&&date?'Loading available slots...':'Choose a date first')+'</option>';globalThis.VisitorFormValidation?.refresh();
  if(!office||!date)return;
  try{const result=await SharedAppointments.request('/appointment-slots?'+new URLSearchParams({office,date,serviceKey:visitSelectedService?.key||''}));if(version!==bookingSlotVersion||!input.isConnected)return;input.innerHTML='<option value="">'+(result.slots.length?'Select a time':'No available slots')+'</option>'+result.slots.map(time=>'<option value="'+time+'">'+escapeHtml(UniServeUX.timeLabel(time))+'</option>').join('');input.disabled=!result.slots.length;const daily=result.dailyCapacity||{};status.textContent=daily.configured===false?'Appointment booking is not available right now. Please contact OSS or try again later.':daily.paused?'New appointment requests are paused for this date. Choose another date or try again later.':daily.full?'Appointments for this date are fully booked. Choose another date.':!result.slots.length?'No slots available for this office and date. Choose another date.':daily.limit?`${daily.remaining} of ${daily.limit} appointment ${daily.limit===1?'place':'places'} left for this date.`:'';globalThis.VisitorFormValidation?.refresh();}
  catch(error){if(version!==bookingSlotVersion||!input.isConnected)return;status.textContent=error.message;input.innerHTML='<option value="">Availability could not be loaded</option>';}
}
function missingAppointmentRequirements(service,files) {
  return [...new Set(serviceRequirements(service,'appointment').map(r=>String(r).trim()).filter(Boolean))].filter(requirement=>!files.some(file=>String(file.requirement||'').trim()===requirement));
}
function uxDropFiles(e) { e.preventDefault(); e.currentTarget.classList.remove('drag'); addScheduleFiles(e.dataTransfer.files); }
function handleScheduleFilesChange(inputEl) { const files = Array.from(inputEl.files || []); inputEl.value = ''; return addScheduleFiles(files); }
function handleRequirementFilesChange(inputEl) { const files=Array.from(inputEl.files||[]),requirement=serviceRequirements(visitSelectedService,'appointment')[Number(inputEl.dataset.index)];inputEl.value='';if(requirement)return addScheduleFiles(files,requirement); }
async function addScheduleFiles(fileList,requirement='') {
  const accepted = [];
  for (const f of Array.from(fileList || [])) {
    if(scheduleAttachments.length+accepted.length>=60){toast('You can upload up to 60 files.','err');break;}
    if(requirement && scheduleAttachments.filter(a=>a.requirement===requirement).length+accepted.length>=2){toast('You can upload up to 2 files per requirement.','err');break;}
    const name = f.name.toLowerCase();
    if (!['application/pdf','image/png','image/jpeg'].includes(f.type)) { toast(`"${escapeHtml(f.name)}" must be a PDF, PNG or JPEG.`, 'err'); continue; }
    if (f.size > UX_MAX_FILE) { toast(`"${escapeHtml(f.name)}" is over 5 MB.`, 'err'); continue; }
    if (scheduleAttachments.reduce((sum,a)=>sum+(a.size||0),0)+accepted.reduce((sum,a)=>sum+a.size,0)+f.size>40*1024*1024) { toast('Files must be no more than 40 MB in total.', 'err'); continue; }
    if (scheduleAttachments.some(a => a.name.toLowerCase() === name && (a.requirement||'')===requirement) || accepted.some(a => a.name.toLowerCase() === name)) { toast(`"${escapeHtml(f.name)}" is already attached to this requirement.`, 'err'); continue; }
    accepted.push(f);
  }
  if (!accepted.length) return;
  try { scheduleAttachments = scheduleAttachments.concat((await readFilesAsAttachments(accepted)).map(file=>({...file,...(requirement?{requirement}: {})}))); }
  catch (e) { toast('Could not read one of the uploaded files.', 'err'); }
  updateScheduleAttachUI();
}
function removeScheduleFile(i) { scheduleAttachments.splice(i, 1); updateScheduleAttachUI(); }
function updateScheduleAttachUI() {
  const prev = document.getElementById('bkAttachPreview');
  if (!prev) return;
  const requirementUploads=document.getElementById('bkRequirementUploads');
  if(requirementUploads){
    requirementUploads.innerHTML=serviceRequirements(visitSelectedService,'appointment').map((requirement,index)=>{const files=scheduleAttachments.map((file,i)=>({file,i})).filter(item=>item.file.requirement===requirement);return `<div class="appointment-requirement-upload"><div class="appointment-requirement-title"><span class="appointment-requirement-label"><span>${escapeHtml(requirement)}</span></span><span class="appointment-upload-status${files.length?'':' is-missing'}">${files.length?'File added':'Required'}</span></div>${files.map(({file,i})=>`<div class="attach-row">${attachChip(file)}<button type="button" class="service-file-remove attach-remove" aria-label="Remove ${escapeHtml(file.name)}" onclick="removeScheduleFile(${i})">${icon('trash',15)}</button></div>`).join('')}${files.length<2?`<button type="button" class="service-file-add appointment-upload-button" data-index="${index}" aria-label="Add file for ${escapeHtml(requirement)}" onclick="document.getElementById('bkRequirementFile'+this.dataset.index).click()">${icon('upload',14)} Add file</button><input id="bkRequirementFile${index}" type="file" multiple hidden accept="application/pdf,image/png,image/jpeg" data-index="${index}" onchange="handleRequirementFilesChange(this)">`:''}</div>`;}).join('')+'<p class="field-hint">PDF, JPG or PNG. Up to 2 files per requirement, 5 MB each and 40 MB total.</p>';
  }
  prev.innerHTML = !requirementUploads&&scheduleAttachments.length
    ? `<div class="attach-list">${scheduleAttachments.map((a, i) => `<div class="attach-row">${attachChip(a)}<button type="button" class="service-file-remove attach-remove" aria-label="Remove ${escapeHtml(a.name)}" onclick="removeScheduleFile(${i})">${icon('trash', 15)}</button></div>`).join('')}</div>` : '';
  const svc = visitSelectedService, r = document.getElementById('bkReadiness');
  if (r) r.innerHTML = '';
  globalThis.VisitorFormValidation?.refresh();
}
async function confirmSchedulePrompt() {
  if (!requireVisitorTerms('bk')) return;
  if (maintenanceOn()) { toast('The visitor portal is closed for maintenance.', 'err'); renderMaintenanceNotice(); return; }
  const svc = visitSelectedService, isStudent = visitVisitorType === 'Student';
  const vals = validateVisitorFields('bk', isStudent);
  if (!vals) return;
  const office=document.getElementById('bkOffice').value,date=document.getElementById('bkDate').value,time=document.getElementById('bkTime').value;
  if(!office||!date||!time){toast('Choose your date and an available time slot.','err');return;}
  if(!scheduleAttachments.length&&!Array.isArray(svc.appointmentRequirements)&&!appointmentHasOnlyPaymentProofRequirements(svc)){toast('Upload at least one supporting document.','err');document.getElementById('bkRequirementUploads')?.scrollIntoView({block:'center'});return;}
  const missingRequirements=missingAppointmentRequirements(svc,scheduleAttachments);
  if(missingRequirements.length){toast('Upload a file for each requirement: '+escapeHtml(missingRequirements.join(', '))+'.','err');document.getElementById('bkRequirementUploads')?.scrollIntoView({block:'center'});return;}
  Object.assign(vals,{office,date,time});
  try { if(!await SharedAppointments.ensureEmail(vals.email,confirmSchedulePrompt,visitVisitorType)) return; }
  catch(error) { toast(escapeHtml(error.message),'err'); return; }
  const isSenior = isSeniorFromClassification(visitVisitorType, visitGuestClass);
  const name = joinName(vals.first, vals.last);
  const dup = findActiveDuplicate(loadDB(), vals.idNumber, svc.label, vals.email);
  const readiness = computeReadiness(svc, scheduleAttachments);
  const files = scheduleAttachments.length ? scheduleAttachments.map(f => f.name).join(', ') : 'No files uploaded';
  const body = duplicateWarningHtml(dup) + confirmSummaryHtml({
    intro: 'Please check your request before you send it to OSS.',
    sections: [
      { title: 'Your visit', rows: [['Service', svc.label, true], ['Office', vals.office], ['Preferred schedule', vals.date+' '+UniServeUX.timeLabel(vals.time)], ['Entry method', 'Appointment request'], ['Priority', [isSenior ? 'Senior citizen' : '', vals.isPWD ? 'Person with disability' : ''].filter(Boolean).join(' / ')]] },
      { title: 'About you', rows: [['Name', name, true], ['Visitor type', visitorTypeLabel(visitVisitorType, visitGuestClass)], ['ID type', vals.idType], [isStudent ? 'Student number' : 'ID number', vals.idNumber]] },
      { title: 'How we reach you', rows: [['Contact number', vals.contact], ['Email', vals.email, true]] },
      { title: 'Requirements', rows: [['Files', files], ['Status', readiness.label]] },
    ],
    notice: 'Your selected slot will be reserved while staff review your request. Wait for approval or a rescheduled time and your Visit ID before travelling. On arrival, show that Visit ID to the Admin for check-in.',
  });
  confirmAction('Review your appointment request', body, 'Submit Request', () => confirmSchedule(!!dup, readiness.status, vals, name, isSenior), null, 'Edit details');
}
async function confirmSchedule(possibleDuplicate, readinessStatus, vals, name, isSenior) {
  if (!requireVisitorTerms('bk')) return;
  try { if(!await SharedAppointments.ensureEmail(vals.email,()=>confirmSchedule(possibleDuplicate,readinessStatus,vals,name,isSenior),visitVisitorType)) return; }
  catch(error) { toast(escapeHtml(error.message),'err'); return; }
  if (maintenanceOn()) { renderMaintenanceNotice(); return; }
  const svc = visitSelectedService, btn = document.getElementById('bkSubmitBtn');
  if (btn) { btn.dataset.busy = '1'; btn.disabled = true; btn.textContent = 'Submitting...'; }
  const db = loadDB();
  let appt,ticketEmailStatus='unavailable';
  try {
    const submissionKey=sessionStorage.getItem('oss_appointment_submission')||crypto.randomUUID();sessionStorage.setItem('oss_appointment_submission',submissionKey);
    const result = await SharedAppointments.request('/appointments', 'POST', {submissionKey,
      name, type: visitVisitorType, guestClass: visitGuestClass, idNumber: vals.idNumber,
      idType: vals.idType, contact: vals.contact, email: vals.email, serviceKey: svc.key,
      office:vals.office, date:vals.date, time:vals.time, isSenior, isPWD: !!vals.isPWD, attachments: scheduleAttachments
    });
    SharedAppointments.cache(result); appt = result.appointment;ticketEmailStatus=result.ticketEmailStatus||'unavailable';sessionStorage.removeItem('oss_appointment_submission');
  } catch (error) {
    toast(escapeHtml(error.message), 'err');
    if(error.status===409){sessionStorage.removeItem('oss_appointment_submission');await refreshBookingSlots();}
    if (btn) { delete btn.dataset.busy; btn.textContent='Review details'; btn.disabled=false; globalThis.VisitorFormValidation?.refresh(); }
    return;
  }
  scheduleAttachments = [];
  toast('Appointment request submitted.', 'ok');
  clearVisitorDraft(); visitStep = 'pass'; persistSession();
  showPassModalReadonly(appt, true);
  showVisitPassInstructions('appointment',ticketEmailStatus);
}
function ticketScheduleLabel(date, time) {
  if (!date) return 'Pending';
  const [year, month, day] = date.split('-');
  const formattedDate = month + '/' + day + '/' + year.slice(-2);
  return time ? formattedDate + ' - ' + UniServeUX.timeLabel(time) : formattedDate;
}
function maskedAppointmentName(name) {
  const parts=String(name||'').trim().split(/\s+/u).filter(Boolean);
  if(!parts.length)return 'Visitor';
  const initial=parts.length>1?parts[parts.length-1].match(/^\p{L}/u)?.[0]:null;
  return parts[0]+(initial?' '+initial+'.':'');
}
function appointmentPassHtml(appt) {
  if (appt.ticketHtml) return `<div class="printable-ticket">${appt.ticketHtml.replace(/ style="[^"]*"/g, '')}</div>`;
  const slot = escapeHtml(ticketScheduleLabel(appt.date, appt.time));
  const seniorNote = (appt.isSenior && appt.guestClass !== 'Senior Citizen' ? ' &middot; Senior' : '') + (appt.isPWD ? ' &middot; PWD priority' : '');
  return `
    <div class="printable-ticket">
      <div class="ticket-v2-card">
        <div class="ticket-v2-main">
          <div class="ticket-v2-top">
            <div class="ticket-v2-header">
              <div class="ticket-v2-issued">Requested<br>${fmtDateTime(appt.createdAt)}</div>
            </div>
            <div class="ticket-v2-body">
              <div class="ticket-v2-number">${escapeHtml(appt.visitId)}</div>
              <div class="ticket-v2-service">${escapeHtml(appt.service)}</div>
              <div class="ticket-v2-type">${icon(appt.type === 'Student' ? 'cap' : 'users', 13)} ${escapeHtml(visitorTypeLabel(appt.type, appt.guestClass))}${seniorNote}</div>
            </div>
          </div>
          <div class="ticket-v2-seam"></div>
          <div class="ticket-v2-bottom">
            <div class="ticket-v2-grid">
              <div class="ticket-v2-field"><span class="tvf-lbl">${icon('calendar', 13)} Scheduled</span><span class="tvf-val">${slot}</span></div>
              <div class="ticket-v2-field"><span class="tvf-lbl">${icon('ticket', 13)} Reference</span><span class="tvf-val">${escapeHtml(appt.code)}</span></div>
              <div class="ticket-v2-field"><span class="tvf-lbl">${icon('users', 13)} Visitor</span><span class="tvf-val">${escapeHtml(maskedAppointmentName(appt.name))}</span></div>
              <div class="ticket-v2-field"><span class="tvf-lbl">${icon('checkin', 13)} Status</span><span class="tvf-val">${escapeHtml(UniServeUX.appointmentStatus(appt))}</span></div>
            </div>
            <p class="ticket-v2-fine-print">${appt.queueNumber ? `Your appointment queue number is <b>${escapeHtml(appt.queueNumber)}</b>. ` : ''}Show this Visit ID at the front desk &mdash; you are called when your scheduled time arrives, ahead of walk-ins.</p>
          </div>
        </div>
        <div class="ticket-v2-stub"><div class="ticket-v2-stub-inner"><span class="ticket-v2-stub-lbl">Visit ID</span><span class="ticket-v2-stub-num">${escapeHtml(appt.visitId)}</span><span class="ticket-v2-stub-id">${escapeHtml(appt.code)}</span></div></div>
      </div>
    </div>`;
}
window.replacementFiles = new Map();
window.replacementPickerVisit = null;
function replacementFileKey(id,index) { return JSON.stringify([String(id),String(index)]); }
function beginReplacementPicker(input) {
  window.replacementPickerVisit=input.dataset.visitId;
  window.addEventListener('focus',()=>setTimeout(()=>{window.replacementPickerVisit=null;},1000),{once:true});
}
function rememberReplacementFile(input) {
  const file=input.files?.[0],key=replacementFileKey(input.dataset.visitId,input.dataset.index);
  if(file)window.replacementFiles.set(key,file);
  const name=document.getElementById('replacementName'+input.dataset.index);
  if(name)name.textContent=window.replacementFiles.get(key)?.name||'';
  window.replacementPickerVisit=null;
}
function requirementsBlockHtml(db, appt) {
  const svc = findService(db, appt.service) || { requirements: [] };
  const files = appt.attachments || [];
  const rows = files.map((file,index) => {
    const review = file.review || {}, status = review.status || 'Pending review';
    const tone = status === 'Accepted' ? 'pill-ok' : ['Needs correction','Invalid'].includes(status) ? 'pill-danger' : 'pill-warn';
    return `<li class="requirement-file"><div class="requirement-file-row">${attachChip(file)}<span class="pill ${tone}">${escapeHtml(UniServeUX.statusLabel(status))}</span></div>${review.reason ? `<p class="requirement-feedback">${escapeHtml(review.reason)}</p>` : ''}${review.reviewedAt ? `<p class="requirement-reviewed">Reviewed ${escapeHtml(String(fmtDateTime(review.reviewedAt)).replace(/&middot;/g, '\u00b7'))}</p>` : ''}${['Needs correction','Invalid'].includes(status)&&['Requested','Booked'].includes(appt.status)?`<div class="field requirement-replacement"><span class="requirement-replacement-label">Corrected document</span><label class="service-file-add appointment-upload-button" for="replacement${index}" onclick="beginReplacementPicker(document.getElementById('replacement${index}'))">${icon('upload',14)} Add file</label><input id="replacement${index}" class="requirement-replacement-input" type="file" accept="application/pdf,image/png,image/jpeg" data-visit-id="${escapeHtml(appt.id)}" data-index="${index}" onchange="rememberReplacementFile(this)" oncancel="window.replacementPickerVisit=null"><span id="replacementName${index}" class="requirement-replacement-name" aria-live="polite">${escapeHtml(window.replacementFiles.get(replacementFileKey(appt.id,index))?.name||'')}</span><button type="button" class="btn btn-ghost btn-sm" data-visit-id="${escapeHtml(appt.id)}" data-index="${index}" onclick="replaceVisitDocument(this)">Submit replacement</button></div>`:''}</li>`;
  }).join('');
  const missing=(appt.missingRequirements||[]).map((name,index)=>`<li class="requirement-file"><div class="requirement-file-row"><span>${escapeHtml(name)}</span><span class="pill pill-danger">Missing</span></div><div class="field"><label for="missingRequirement${index}">Upload requirement</label><input type="file" id="missingRequirement${index}" accept="application/pdf,image/png,image/jpeg"><button type="button" class="btn btn-ghost btn-sm" data-visit-id="${escapeHtml(appt.id)}" data-requirement="${escapeHtml(name)}" onclick="submitMissingRequirement(this)">Submit requirement</button></div></li>`).join('');
  return `<section class="appointment-requirements" aria-label="Uploaded requirements"><div class="requirements-heading"><h4>Uploaded requirements</h4>${readinessPillHtml(computeReadiness(svc, files))}</div>${files.length||missing ? `<ul class="requirement-files">${rows}${missing}</ul>` : '<p class="requirements-note">No files uploaded with this booking.</p>'}${additionalRequirementHtml(appt)}</section>`;
}
function processingDeadlineHtml(record) {
  const timing=record?.processingDeadline;
  if(!timing)return '';
  const rows=[];
  if(timing?.status==='calculated'&&timing.deadline){
    const operational=timing.deadlineBasis==='office_operational_policy';
    const label=timing.extended?'Updated processing status':'Processing status';
    rows.push(`<p class="processing-deadline"><strong>${label}:</strong> ${escapeHtml(String(fmtDateTime(timing.deadline)).replace(/&middot;/g,' '+String.fromCharCode(183)+' '))}</p>`);
    if(operational)rows.push('<p class="field-hint">Calculated from the office working calendar for operational monitoring; this is not an official ARTA interpretation or statutory compliance decision.</p>');
  } else {
    const reasons={not_started:'Waiting for document checking. Processing starts once the office confirms that all required documents and payments have been submitted.',under_review:'The office is verifying the processing timeline.',ended:'Not applicable. This request is no longer being processed.',not_available:'Not available for this service yet. Contact the office for timing information.'};
    rows.push(`<p class="processing-deadline"><strong>Processing status:</strong> ${escapeHtml(reasons[timing.unavailableReason]||reasons.not_available)}</p>`);
  }
  const assessment=timing.statutoryLimitAssessment;
  if(assessment){
    const labels={within_limit:'Within statutory working-day limit',within_cap:'Within statutory working-day limit',exceeds_cap:'Exceeds statutory working-day limit',not_assessed:'Not yet checked'};
    const local=assessment.scope==='local_test_only'?' (local testing only; not official)':assessment.scope==='unresolved_operational'?' (operational deadline; statutory compliance not assessed)':'';
    rows.push(`<p><strong>Compliance review:</strong> ${escapeHtml((labels[assessment.status]||'Not yet checked')+local)}</p>`);
  }
  return rows.join('');
}

function applicantServiceStatusHtml(record,db){
  const rawStatus=record?.transactionStatus||record?.requestStatus||'';
  const status=({'Awaiting Compliance':'Awaiting Requirements','For Release':'Ready for Release','Released':'Completed','Declined':'Disapproved'})[rawStatus]||rawStatus;
  const service=findService(db,record?.serviceKey||record?.serviceLabel||record?.service),standard=service?.arta;
  const period=standard?serviceDurationDisplay(standard):'';
  const rows=[];
  if(status&&status!=='Pending')rows.push(`<p><strong>Service status:</strong> ${statusPill(status)}</p>`);
  if(period)rows.push(`<p><strong>Expected processing time:</strong> ${escapeHtml(period)}</p>`);
  if(status==='Awaiting Requirements'&&Array.isArray(record.missingRequirements)&&record.missingRequirements.length)rows.push(`<p><strong>Missing requirements:</strong> ${record.missingRequirements.map(escapeHtml).join(', ')}. Submit these using the upload controls below.</p>`);
  if(status==='Disapproved'){const reason=record.requestStatusReason||record.declineReason;if(reason)rows.push(`<p><strong>Reason:</strong> ${escapeHtml(reason)}</p>`);}
  if(status==='Completed'&&record.completedAt)rows.push(`<p><strong>Service completed:</strong> ${escapeHtml(String(fmtDateTime(record.completedAt)).replace(/&middot;/g,' '+String.fromCharCode(183)+' '))}</p>`);
  const deadlineHtml=processingDeadlineHtml(record);if(deadlineHtml)rows.push(deadlineHtml);
  return rows.length?`<div class="visitor-service-status" aria-label="Service transaction information">${rows.join('')}</div>`:'';
}

function timelineStepsHtml(q, appointment = null) {
  const steps = [
    ...(appointment ? [{ lbl: 'Requested', ic: 'calendar', ts: appointment.createdAt }, ...(appointment.scheduledConfirmedAt ? [{ lbl: 'Schedule Confirmed', ic: 'calendar', ts: appointment.scheduledConfirmedAt }] : [])] : []),
    { lbl: 'Checked In', ic: 'checkin', ts: q.checkedInAt },
    { lbl: 'Called', ic: 'megaphone', ts: q.calledAt },
    { lbl: 'Service Started', ic: 'clock', ts: q.servingAt },
    { lbl: 'Completed', ic: 'check', ts: q.completedAt, completed: q.status === 'Completed' },
  ];
  let lastDone = -1;
  steps.forEach((s, i) => { if (s.ts || s.completed) lastDone = i; });
  const allDone = lastDone === steps.length - 1;
  return `<div class="vjt-v">${steps.map((s, i) => {
    const done = !!s.ts || !!s.completed, cur = !allDone && i === lastDone;
    return `<div class="vjt-v-step ${done ? 'done' : ''} ${cur ? 'current' : ''}">
      <div class="vjt-v-dotcol"><div class="vjt-v-dot">${icon(done ? 'check' : s.ic, 15)}</div>${i < steps.length - 1 ? '<div class="vjt-v-line"></div>' : ''}</div>
      <div class="vjt-v-body"><div class="vjt-v-lbl">${s.lbl}</div><div class="vjt-v-ts">${s.ts ? fmtDateTime(s.ts) : s.completed ? 'Completed' : 'Pending'}</div></div></div>`;
  }).join('')}</div>`;
}
function visitProgressHtml(q, appointment = null) {
  const progress=q.pickupProgress;
  if(!progress) return timelineStepsHtml(q,appointment);
  const isSoftCopy=q.deliveryFormat==='digital', deliveryStatus=q.digitalDeliveryStatus;
  const formatLabel=isSoftCopy?'Soft copy by email':q.deliveryFormat==='hard'?'Hard copy at OSS':'';
  const documentStatus=progress.documentStatus==='Preparing'?'In Progress':progress.documentStatus==='Claimed'?'Released':deliveryStatus==='Sent'?'Sent by email':progress.documentStatus==='Ready'?'For Release':'Pending';
  const nextStep=progress.documentStatus==='Preparing'?'Your document is being prepared.':progress.documentStatus==='Ready'?(isSoftCopy?(deliveryStatus==='Sent'?'Check your verified email for the document.':deliveryStatus==='Failed'?'Delivery failed — contact OSS.':'OSS will send your soft copy to your verified email.'):q.deliveryFormat==='hard'?'Join the pickup queue when you are ready.':'Choose hard or soft copy in Check My Visit.'):'No document delivery progress recorded.';
  const deliveryTimeline=()=>{
    const steps=[
      {lbl:isSoftCopy?'Soft copy selected':'Hard copy selected',ic:'checkin',ts:q.deliveryFormatUpdatedAt,done:!!q.deliveryFormat},
      {lbl:'Email queued',ic:'clock',ts:q.digitalDeliveryQueuedAt,done:isSoftCopy&&!!(q.digitalDeliveryQueuedAt||['Queued','Processing','Uncertain','Sent','Failed'].includes(deliveryStatus))},
      {lbl:deliveryStatus==='Uncertain'?'Delivery needs review — contact OSS':deliveryStatus==='Failed'?'Delivery failed — contact OSS':'Sent by email',ic:['Failed','Uncertain'].includes(deliveryStatus)?'alert':'check',ts:['Failed','Uncertain'].includes(deliveryStatus)?(q.digitalDeliveryFailedAt||q.digitalDeliveryReviewAt):q.digitalDeliverySentAt,failed:isSoftCopy&&['Failed','Uncertain'].includes(deliveryStatus),done:isSoftCopy&&deliveryStatus==='Sent'},
    ].filter((step,index)=>isSoftCopy||index===0);
    let lastDone=-1;steps.forEach((step,index)=>{if(step.done)lastDone=index;});
    return '<div class="vjt-v">'+steps.map((step,index)=>'<div class="vjt-v-step '+(step.done?'done':'')+' '+(step.failed?'failed':'')+' '+(lastDone===index&&lastDone<steps.length-1?'current':'')+'"><div class="vjt-v-dotcol"><div class="vjt-v-dot">'+icon(step.done?'check':step.ic,15)+'</div>'+(index<steps.length-1?'<div class="vjt-v-line"></div>':'')+'</div><div class="vjt-v-body"><div class="vjt-v-lbl">'+escapeHtml(step.lbl)+'</div><div class="vjt-v-ts">'+(step.ts?fmtDateTime(step.ts):step.failed?'Failed':step.done?'Completed':'Pending')+'</div></div></div>').join('')+'</div>';
  };
  return '<section class="pickup-progress-group"><h4>First visit</h4>'+timelineStepsHtml(progress.original,appointment)+'</section>'+
    '<section class="pickup-progress-group"><h4>Document delivery</h4>'+(formatLabel?'<p class="pickup-progress-note">'+escapeHtml(formatLabel)+'</p>':'')+'<p class="pickup-progress-status">'+escapeHtml(documentStatus)+'</p>'+
    (isSoftCopy?deliveryTimeline()+(progress.documentStatus==='Ready'?'<p class="pickup-progress-note">'+escapeHtml(nextStep)+'</p>':''):progress.pickup?timelineStepsHtml(progress.pickup,appointment):'<p class="pickup-progress-note">'+escapeHtml(nextStep)+'</p>')+'</section>';
}
function hasActivePickup(q) {
  return ['Waiting','Called','Serving','Skipped'].includes(q.pickupProgress?.pickup?.status);
}
function pickupSummaryHtml(q) {
  const status=q.pickupStatus||q.pickupProgress?.documentStatus;
  const label={Preparing:'In Progress',Ready:q.digitalDeliveryStatus==='Sent'?'Sent by email':'For Release',Claimed:'Released'}[status];
  const deliveryNote=status==='Ready'&&q.deliveryFormat==='digital'?({Queued:'Email delivery queued',Processing:'Email delivery in progress',Uncertain:'Delivery needs review — contact OSS',Sent:'Sent by email',Failed:'Delivery failed — contact OSS'}[q.digitalDeliveryStatus]||'Ready for digital delivery'):'';
  if(!label)return '';
  let action='';
  if(!q.pickupOfVisitId&&q.status==='Completed'&&['Preparing','Ready'].includes(status)&&!['Queued','Processing','Uncertain','Sent'].includes(q.digitalDeliveryStatus)){
    // Mirrors PickupController: a disapproved service request (requestStatus Declined) or a service with no
    // document output cannot choose delivery or join pickup. An existing pickup visit stays viewable.
    const deliveryClosed=q.requestStatus==='Declined'||q.documentOutputSnapshot==='none';
    if(hasActivePickup(q)) action='<button type="button" class="btn btn-primary btn-sm pickup-summary-action" onclick="joinDocumentPickup()">View pickup queue</button>';
    else if(deliveryClosed) action='';
    else if(status==='Ready'&&q.deliveryFormat==='hard') {const open=isOfficeHours();action='<button type="button" class="btn btn-primary btn-sm pickup-summary-action" onclick="joinDocumentPickup()" '+(open?'':'disabled aria-describedby="pickupClosedNotice"')+'>Join pickup queue</button><button type="button" class="btn btn-ghost btn-sm pickup-summary-action" onclick="chooseDocumentDelivery()">Change delivery</button>'+(open?'':'<span class="pickup-closed-notice" id="pickupClosedNotice">Pickup queue is available during OSS office hours.</span>');}
    else action='<button type="button" class="btn btn-primary btn-sm pickup-summary-action" onclick="chooseDocumentDelivery()">'+(q.deliveryFormat?'Change delivery':'Choose delivery')+'</button>';
  }
  return '<div class="visit-document-status"><span class="visit-status-caption">Document status</span><h4>'+escapeHtml(label)+'</h4>'+(deliveryNote?'<p>'+escapeHtml(deliveryNote)+'</p>':'')+(action?'<div class="pickup-summary-actions">'+action+'</div>':'')+'</div>';
}
function feedbackSectionHtml(q) {
  if (q.pickupOfVisitId || q.pickupTransactionId) return '';
  if (q.status !== 'Completed') return '';
  if (q.feedback) {
    return `<p class="feedback-acknowledgement" role="status">${icon('check', 15)}<span>Thank you for sharing your feedback.</span></p>`;
  }
  if (q.evaluationEligible !== true) return '';
  return `<button type="button" class="btn btn-primary btn-sm feedback-action" data-queue-id="${escapeHtml(q.id)}" onclick="openVisitFeedback(this)">${icon('chat', 15)}<span>Share Feedback</span></button>`;
}
let currentFeedbackLinkToken = null;
const CSM_AGREEMENT_OPTIONS = [['1','Strongly Disagree'],['2','Disagree'],['3','Neutral'],['4','Agree'],['5','Strongly Agree'],['na','N/A']];
const CSM_QUESTIONS = [
  'I am satisfied with the service that I availed.',
  'I spent a reasonable amount of time for my transaction.',
  'The office followed the transaction’s requirements and steps based on the information provided.',
  'The steps (including payment) I needed to do for my transaction were easy and simple.',
  'I easily found information about my transaction from the office’s website.',
  'I paid a reasonable amount of fees for my transaction. If the service was free, select N/A.',
  'I am confident my online transaction was secure.',
  'The office’s online support was available, and (if asked questions) online support was quick to respond.',
  'I got what I needed from the government office, or (if denied) denial of request was sufficiently explained to me.'
];
function csmSelect(id,label,options,required=true){
  return `<div class="field csm-field"><label for="${id}">${label}${required?' <span class="csm-required-mark" aria-hidden="true">*</span>':''}</label><select id="${id}" ${required?'required':''} ${id==='csmCc1'?'onchange="syncCsmCharterAnswers()"':''}><option value="">Select an answer</option>${options.map(([value,text])=>`<option value="${escapeHtml(value)}">${escapeHtml(text)}</option>`).join('')}</select><span class="csm-validation-message" hidden></span></div>`;
}
function csmSmileySvg(score){
  const mouths={1:'M7 17 Q12 11 17 17',2:'M7 16 Q12 13 17 16',3:'M8 15 H16',4:'M7 14 Q12 18 17 14',5:'M6.5 13 Q12 20 17.5 13'};
  return `<svg viewBox="0 0 24 24" width="22" height="22" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle class="csm-face" cx="12" cy="12" r="9.25"/><path class="csm-face-details" d="M8.5 9.2h.01M15.5 9.2h.01 ${mouths[score]}"/></svg>`;
}
function csmRatingField(index,question){
  const id=`csmSqd${index}`;
  const options=CSM_AGREEMENT_OPTIONS.map(([value,label])=>{
    const score=Number(value),isNa=value==='na';
    return `<label class="csm-rating-option${isNa?' csm-rating-option-na':''}"><input type="radio" name="${id}" value="${value}" required><span class="csm-rating-visual">${isNa?'<span class="csm-na-mark" aria-hidden="true">N/A</span>':csmSmileySvg(score)}<span class="csm-rating-label">${label}</span></span></label>`;
  }).join('');
  return `<fieldset class="csm-rating-field" aria-describedby="${id}-error"><legend>${escapeHtml(question)} <span class="csm-required-mark" aria-hidden="true">*</span></legend><div class="csm-rating-options">${options}</div><span class="csm-validation-message csm-question-error" id="${id}-error" hidden></span></fieldset>`;
}
function feedbackFormHtml(queueId,serviceName='Office of Student Services') {
  const clientTypes=[['Citizen','Citizen'],['Business','Business'],['Government','Government (employee or another agency)']];
  const sexOptions=[['Male','Male'],['Female','Female']];
  const cc1Options=[['1','I know what a Citizen\u2019s Charter (CC) is and I saw this office\u2019s CC.'],['2','I know what a CC is but I did not see this office\u2019s CC.'],['3','I learned of the CC only when I saw this office\u2019s CC.'],['4','I do not know what a CC is and I did not see one in this office. (Answer N/A on the remaining questions)']];
  const cc2Options=[['1','Easy to see'],['2','Somewhat easy to see'],['3','Difficult to see'],['4','Not visible at all'],['5','N/A']];
  const cc3Options=[['1','Helped very much'],['2','Somewhat helped'],['3','Did not help'],['4','N/A']];
  return `<form class="feedback-modal-form" id="csmSurveyForm" onsubmit="event.preventDefault();submitVisitFeedback('${escapeHtml(queueId)}')" oninput="clearCsmFieldError(event.target)" onchange="clearCsmFieldError(event.target)">
    <div class="csm-intro"><h4>Client Satisfaction Measurement</h4><p class="fb-card-sub">Your participation is voluntary. Personal information shared will be kept confidential.</p></div>
    <div class="csm-step-progress" id="csmStepProgress" aria-live="polite"><span class="csm-step-progress-label">Step 1 of 2 \u2014 Citizen\u2019s Charter</span><span class="csm-step-progress-track" aria-hidden="true"><span class="is-current"></span><span></span></span></div>
    <section class="csm-step" data-csm-step="1" aria-labelledby="csmStep1Title"><h5 id="csmStep1Title" tabindex="-1">Citizen\u2019s Charter</h5>
      <div class="csm-context"><span>Service availed</span><strong>${escapeHtml(serviceName||'Service')}</strong><span>Date</span><strong>${escapeHtml(new Intl.DateTimeFormat('en-PH',{timeZone:'Asia/Manila',dateStyle:'medium'}).format(new Date()))}</strong></div>
      ${csmSelect('csmCc1','Which statement best describes your awareness of the Citizen\u2019s Charter?',cc1Options)}
      ${csmSelect('csmCc2','If you are aware of the Charter, would you say this office\u2019s Charter was...',cc2Options)}
      ${csmSelect('csmCc3','If you are aware of the Charter, how much did it help with your transaction?',cc3Options)}
    </section>
    <section class="csm-step" data-csm-step="2" aria-labelledby="csmStep2Title" hidden><h5 id="csmStep2Title" tabindex="-1">Service experience</h5>
      <div class="csm-rating-list"><div class="csm-rating-section-label">Overall satisfaction</div>${csmRatingField(0,CSM_QUESTIONS[0])}<div class="csm-rating-section-label">Service quality</div>${CSM_QUESTIONS.slice(1).map((question,index)=>csmRatingField(index+1,question)).join('')}</div>
      <div class="field csm-field"><label for="fbComment">Suggestions for improving services (optional)</label><textarea id="fbComment" maxlength="${FEEDBACK_MAX}"></textarea><span class="csm-validation-message" hidden></span></div>
      <details class="csm-client-info"><summary><span>Additional client information</span><svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg></summary><div class="csm-client-info-content"><div class="csm-client-info-inner"><div class="csm-demographics">
        ${csmSelect('csmClientType','Client type',clientTypes,false)}
        ${csmSelect('csmSex','Sex',sexOptions,false)}
        <div class="field csm-field"><label for="csmAge">Age</label><input type="number" id="csmAge" min="1" max="120" inputmode="numeric"><span class="csm-validation-message" hidden></span></div>
        <div class="field csm-field"><label for="csmRegion">Region of residence</label><input type="text" id="csmRegion" maxlength="100"><span class="csm-validation-message" hidden></span></div>
      </div></div></div></details>
      <div class="field csm-field"><label for="csmEmail">Email address (optional)</label><input type="email" id="csmEmail" maxlength="120" autocomplete="email"><span class="csm-validation-message" hidden></span></div>
    </section>
    <div class="csm-step-error" role="alert" aria-live="polite" hidden></div>
    <div class="csm-step-controls"><button type="button" class="btn btn-ghost btn-sm" id="csmBackButton" onclick="navigateCsmStep(-1)" hidden>Back</button><button type="button" class="btn btn-primary btn-sm" id="csmContinueButton" onclick="navigateCsmStep(1)">Continue</button><button type="submit" class="btn btn-primary btn-sm" id="csmSubmitButton" hidden>Submit Feedback</button></div></form>`;
}
let currentCsmStep=1;
function setCsmStep(step){
  const form=document.getElementById('csmSurveyForm');if(!form)return;
  currentCsmStep=Math.max(1,Math.min(2,step));
  form.querySelectorAll('.csm-step').forEach(panel=>{const active=Number(panel.dataset.csmStep)===currentCsmStep;panel.hidden=!active;panel.setAttribute('aria-hidden',String(!active));});
  form.querySelector('#csmStepProgress .csm-step-progress-label').textContent=`Step ${currentCsmStep} of 2 \u2014 ${currentCsmStep===1?'Citizen\u2019s Charter':'Service Experience'}`;
  form.querySelectorAll('.csm-step-progress-track span').forEach((node,index)=>node.classList.toggle('is-current',index+1===currentCsmStep));
  form.querySelector('#csmBackButton').hidden=currentCsmStep===1;
  form.querySelector('#csmContinueButton').hidden=currentCsmStep===2;
  form.querySelector('#csmSubmitButton').hidden=currentCsmStep!==2;
  const error=form.querySelector('.csm-step-error');error.hidden=true;error.textContent='';
  form.querySelector(`[data-csm-step="${currentCsmStep}"] h5`)?.focus({preventScroll:true});
}
function validateCsmStep(step){
  const form=document.getElementById('csmSurveyForm'),panel=form?.querySelector(`[data-csm-step="${step}"]`);if(!panel)return false;
  form.querySelectorAll('.csm-validation-message').forEach(message=>{message.hidden=true;message.textContent='';});
  form.querySelectorAll('[aria-invalid="true"]').forEach(control=>control.removeAttribute('aria-invalid'));
  const invalid=[];
  panel.querySelectorAll('.csm-field input,.csm-field select,.csm-field textarea').forEach(control=>{if(!control.disabled&&!control.checkValidity())invalid.push(control);});
  panel.querySelectorAll('.csm-rating-field').forEach(field=>{const radios=[...field.querySelectorAll('input[type="radio"]')];if(radios.length&&!radios.some(radio=>radio.checked))invalid.push(radios[0]);});
  if(!invalid.length)return true;
  const first=invalid[0];
  for(const control of invalid){
    control.setAttribute('aria-invalid','true');
    const host=control.closest('.csm-rating-field')||control.closest('.csm-field'),message=host?.querySelector('.csm-validation-message');
    if(host?.classList.contains('csm-rating-field'))host.setAttribute('aria-invalid','true');
    if(message){message.textContent=control.type==='email'?'Enter a valid email address.':'Please complete this response.';message.hidden=false;}
  }
  const error=form.querySelector('.csm-step-error');error.textContent='Please review the highlighted response before continuing.';error.hidden=false;
  const disclosure=first.closest('details');if(disclosure)disclosure.open=true;
  first.focus();if(first.type!=='radio')first.reportValidity?.();return false;
}
function clearCsmFieldError(control){
  const host=control?.closest?.('.csm-rating-field')||control?.closest?.('.csm-field');if(!host)return;
  const valid=control.type==='radio'?[...host.querySelectorAll('input[type="radio"]')].some(radio=>radio.checked):control.checkValidity();
  if(!valid)return;
  host.removeAttribute('aria-invalid');host.querySelectorAll('[aria-invalid="true"]').forEach(input=>input.removeAttribute('aria-invalid'));
  const message=host.querySelector('.csm-validation-message');if(message){message.hidden=true;message.textContent='';}
  const form=host.closest('form'),error=form?.querySelector('.csm-step-error');if(error&&!form.querySelector('[aria-invalid="true"]')){error.hidden=true;error.textContent='';}
}
function navigateCsmStep(direction){
  const next=currentCsmStep+direction;
  if(direction>0&&!validateCsmStep(currentCsmStep))return;
  setCsmStep(next);
}
function openVisitFeedback(button) {
  const id=button?.dataset?.queueId,queue=loadDB().queues.find(q=>q.id===id);
  if(!queue||queue.status!=='Completed'||queue.evaluationEligible!==true||queue.feedback)return;
  currentFeedbackLinkToken=null;
  currentCsmStep=1;
  openModal('Share feedback',feedbackFormHtml(queue.id,queue.serviceLabel||queue.service||'Office of Student Services'));
}
async function openFeedbackFromEmailLink(token){
  currentFeedbackLinkToken=token;
  try{
    const result=await SharedAppointments.request('/feedback-link','POST',{token});
    const queue=result.queue||{};
    currentCsmStep=1;
    openModal('Share feedback',feedbackFormHtml(queue.id,queue.service||'Service'));
  }catch(error){currentFeedbackLinkToken=null;openModal('Feedback link unavailable',`<p role="status">${escapeHtml(error.message||'This feedback link is invalid, expired, or no longer available.')}</p>`,[{label:'Close',cls:'btn-ghost',action:closeModal}]);}
}
function syncCsmCharterAnswers(){
  const unknown=document.getElementById('csmCc1')?.value==='4';
  const cc2=document.getElementById('csmCc2'),cc3=document.getElementById('csmCc3');
  if(cc2){cc2.disabled=unknown;cc2.closest('.csm-field').hidden=unknown;if(unknown)cc2.value='5';else if(cc2.value==='5')cc2.value='';}
  if(cc3){cc3.disabled=unknown;cc3.closest('.csm-field').hidden=unknown;if(unknown)cc3.value='4';else if(cc3.value==='4')cc3.value='';}
}
function collectCsmSurvey(){
  const form=document.getElementById('csmSurveyForm');if(!form)return null;
  const data={clientType:form.querySelector('#csmClientType').value,sex:form.querySelector('#csmSex').value||null,age:form.querySelector('#csmAge').value||null,region:form.querySelector('#csmRegion').value.trim()||null,cc1:form.querySelector('#csmCc1').value,cc2:form.querySelector('#csmCc2').value,cc3:form.querySelector('#csmCc3').value,sqd:{},suggestions:form.querySelector('#fbComment').value.trim(),email:form.querySelector('#csmEmail').value.trim()};
  for(const number of Array.from({length:9},(_,index)=>index))data.sqd[number]=form.querySelector(`input[name="csmSqd${number}"]:checked`)?.value||'';
  if(!validateCsmStep(currentCsmStep)||!form.reportValidity())return null;
  return data;
}
function setFeedbackStars(n) { feedbackStars = n; document.querySelectorAll('#fbStars .fb-star').forEach(b => b.classList.toggle('on', Number(b.dataset.n) <= n)); }
function submitVisitFeedback(queueId) {
  toast('The evaluation service is unavailable. Please try again later.', 'err');
}
let sharedTicketLoading = false;
let lastTicketRender = {id:null,status:null};
let lastTicketSnapshot = '';
async function renderQueueTicket(queueAlreadyRefreshed = false, background = false) {
  if (sharedTicketLoading) return;
  const selectedQueueId=myActiveQueueId,navigation=typeof visitorNavigationVersion==='undefined'?0:visitorNavigationVersion;
  const local = loadDB().queues.find(q => q.id === selectedQueueId);
  let publicQueue = null;
  if (local?.shared) {
    sharedTicketLoading = true;
    try {
      const api=globalThis.UniServeConfig?.apiBase||'http://127.0.0.1:8000/api';
      const [response,capacity,board]=await Promise.all([queueAlreadyRefreshed?Promise.resolve(null):fetch(api+'/visits/'+encodeURIComponent(local.visitId),{headers:{Accept:'application/json'},cache:'no-store',signal:AbortSignal.timeout(15000)}),fetch(api+'/walk-in-capacity',{signal:AbortSignal.timeout(15000)}).then(r=>r.ok?r.json():null).catch(()=>null),fetch(api+'/public-queue',{cache:'no-store',signal:AbortSignal.timeout(15000)}).then(r=>r.ok?r.json():null).catch(()=>null)]);
      window.UniServeWalkInCapacity=capacity;
      if (Array.isArray(board?.queues)) publicQueue=board.queues;
      const result = response?.ok ? await response.json() : null;
      if (result?.queue) {
        const latest = loadDB();
        latest.queues = latest.queues.filter(q => q.id !== result.queue.id).concat(result.queue);
        saveDB(latest);
      }
    } catch (_) { /* Keep the last known ticket until the next poll. */ }
    finally { sharedTicketLoading = false; }
    if (!['visit', 'checkvisit'].includes(visitorView)) return;
  }
  if(myActiveQueueId!==selectedQueueId||(typeof visitorNavigationVersion!=='undefined'&&visitorNavigationVersion!==navigation)||(typeof visitorHubOpen!=='undefined'&&visitorHubOpen))return;
  const db = loadDB(), q = db.queues.find(x => x.id === selectedQueueId);
  if (!q) { resetVisit(); return; }
  const snapshot=JSON.stringify([q,window.UniServeWalkInCapacity,publicQueue]);
  if(background && (snapshot===lastTicketSnapshot || document.activeElement?.matches('#visitorContent input, #visitorContent textarea, #visitorContent select') || document.querySelector('#activeModal')))return;
  const scrollX=window.scrollX,scrollY=window.scrollY;
  const feedbackDraft=document.getElementById('fbComment')?.value;
  const isAppt = q.source === 'Appointment';
  const due = isDue(q);
  const ahead = q.status === 'Waiting' ? (window.UniServeWalkInCapacity?.peopleAhead?.[q.id] ?? null) : 0;
  if(q.status==='Waiting'&&isDue(q)&&Number.isFinite(ahead)&&ahead<=2)notifyNearTurn(q,ahead);
  const etaMin = window.UniServeWalkInCapacity?.waitEstimates?.[q.id];
  const linkedAppt = q.appointment || (q.appointmentId ? db.appointments.find(a => a.id === q.appointmentId) : null);
  const slotText = q.scheduledAt ? fmtTime(q.scheduledAt) : '';
  const ref = queueRef(q);

  let topLine = '';
  if (q.status === 'Called') topLine = `<div class="ticket-v2-line ticket-v2-callout">${icon('megaphone', 15)} It's your turn &mdash; proceed to ${escapeHtml(q.assignedAdminName || 'the OSS Admin')}</div>`;
  else if (q.status === 'Serving') topLine = `<div class="ticket-v2-line">Currently being assisted by ${escapeHtml(q.assignedAdminName || 'the OSS Admin')}</div>`;
  else if (q.status === 'Unfinished') topLine = `<div class="ticket-v2-line ticket-v2-warn">This visit was not completed. Check the next step below for how to continue.</div>`;
  else if (q.status === 'Skipped') topLine = `<div class="ticket-v2-line ticket-v2-warn">${icon('alert', 13)} We called you but couldn't reach you &mdash; please see the front desk.</div>`;
  else if (q.status === 'Cancelled') topLine = `<div class="ticket-v2-line ticket-v2-warn">${icon('x', 13)} This visit was cancelled.${q.closureReason?' '+escapeHtml(q.closureReason):''}</div>`;

  let waitBanner = '';
  if (q.status === 'Waiting') {
    if (isAppt && !due) waitBanner = `<div class="wait-estimate">Your slot is at ${slotText} &mdash; you will be called when it arrives</div>`;
    else if (!Number.isFinite(ahead)) waitBanner = '<div class="wait-estimate">Queue estimate temporarily unavailable. Stay near OSS and watch for your call.</div>';
    else waitBanner = `<div class="wait-estimate"><div class="wait-estimate-copy"><span class="wait-estimate-label">${ahead} ${ahead === 1 ? 'person' : 'people'} ahead of you</span><strong>Estimated wait: ${Number.isFinite(etaMin) ? fmtWaitDuration(etaMin) : 'unavailable'}</strong><span class="wait-estimate-note">Timing may change as priority visits arrive.</span></div></div>`;
  }

  const finished = ['Completed', 'Skipped', 'Cancelled', 'Unfinished'].includes(q.status), isDone = q.status === 'Completed';
  const justCompleted=isDone&&lastTicketRender.id===q.id&&lastTicketRender.status!=='Completed';
  const seniorNote = (q.isSenior && q.guestClass !== 'Senior Citizen' ? ' &middot; Senior' : '') + (q.isPWD ? ' &middot; PWD priority' : '');
  const dupBadge = q.possibleDuplicate ? `<div class="qt-source-note ticket-v2-dup">${icon('alert', 11)} Flagged for OSS review as a possible duplicate visit</div>` : '';
  const firstField = isAppt
    ? `<span class="tvf-lbl">${icon('calendar', 13)} Scheduled</span><span class="tvf-val">${q.scheduledAt ? escapeHtml((()=>{const slot=OfficeCalendar.parts(new Date(q.scheduledAt));return ticketScheduleLabel(slot.date,slot.time);})()) : '&mdash;'}</span>`
    : `<span class="tvf-lbl">${icon('ticket', 13)} Visit ID</span><span class="tvf-val">${escapeHtml(q.visitId)}</span>`;
  const serving = publicQueue ? servingQueueEntries({queues:publicQueue}) : [];
  const nowServing = `<div class="qt-nowserving"><div class="qt-nowserving-head"><span class="qt-live-dot"></span><div class="qt-nowserving-lbl">Now Serving</div></div>
    <div class="qt-nowserving-row">${serving.length ? serving.map(e => `<span class="pill ${e.id === q.id ? 'pill-gold' : 'pill-info'}">${escapeHtml(queueRef(e))}</span>`).join('') : `<span class="qt-empty">${publicQueue ? 'No one has been called yet.' : 'Live queue temporarily unavailable.'}</span>`}</div></div>`;
  const followUpData=Object.prototype.hasOwnProperty.call(q,'followUpTasks')?{followUpTasks:q.followUpTasks}:Object.prototype.hasOwnProperty.call(q,'followUpTask')?{followUpTasks:q.followUpTask?[q.followUpTask]:[]}:{};
  const reqSection = linkedAppt ? `<div class="card card-pad">${visitExtrasHtml({...linkedAppt,...followUpData})}${requirementsBlockHtml(db,linkedAppt)}</div>` : ((q.followUpTasks?.length||q.followUpTask)?`<div class="card card-pad">${visitExtrasHtml(q)}</div>`:'');
  const another = `<button class="btn btn-primary" onclick="resetVisit()">Start another visit</button>`;
  const pickupStatus=q.pickupStatus||q.pickupProgress?.documentStatus;
  const activePickup=hasActivePickup(q);
  const nextStep = isDone ? (pickupStatus==='Preparing'?'Wait for OSS to prepare your document.':pickupStatus==='Ready'?(q.deliveryFormat==='digital'?(q.digitalDeliveryStatus==='Sent'?'Check your verified email for your document.':q.digitalDeliveryStatus==='Failed'?'Delivery failed — contact OSS.':q.digitalDeliveryStatus==='Uncertain'?'Delivery needs review — contact OSS.':'Wait for OSS to send your soft copy to your verified email.'):activePickup?'View your pickup queue and bring a valid ID.':q.deliveryFormat==='hard'?'Join the pickup queue before coming to OSS.':'Choose how to receive your document.'):pickupStatus==='Claimed'?'Your document has been released.':(q.pickupOfVisitId||q.pickupTransactionId)?'Your pickup visit is complete.':'Your visit is complete.') : q.status==='Called' ? 'Proceed to '+(q.assignedAdminName || 'the OSS counter')+' now and show your Visit ID.' : q.status==='Serving' ? 'Your service is in progress. Follow the instructions from OSS staff.' : q.status==='Skipped' ? 'Speak with the OSS front desk to review your missed call.' : q.status==='Cancelled' ? 'Start another visit if you still need assistance.' : q.status==='Unfinished' ? (q.returnPlan==='walkin' ? 'Return to OSS with your requirements when walk-ins are available. Show your Visit ID to an Admin.' : 'Your visit is unfinished. Contact OSS about your return appointment.') : 'Stay near OSS and watch for your queue number to be called.';
  const completedNextStep=isDone?(q.feedback?'Your service is complete.':q.evaluationEligible===true?'Your service is complete. Share your feedback about your experience with the OSS.':nextStep):nextStep;
  const nextStepText=q.status==='Waiting'?(isAppt&&!due?'Wait for your scheduled time. You will be called when it arrives.':'Stay near the OSS and wait for your queue number to be called.'):completedNextStep;
  const progressOpen=lastTicketRender.id===q.id ? (document.querySelector('.queue-visit-journey')?.open ?? !isDone) : !isDone;
  document.getElementById('visitorContent').innerHTML = `
    <div class="visitor-page-wrap"><div class="card card-pad queue-record"><h3>Your Visit Pass</h3><p class="field-hint">Keep your Visit ID to access your pass through Check My Visit.</p><section class="visit-status-summary" aria-label="Queue and service status"><span class="visit-status-caption">Queue status</span><h4>${statusPill(UniServeUX.visitStatus(q))}</h4>${pickupSummaryHtml(q)}<div class="visit-next-step"><strong>What's next?</strong><p>${escapeHtml(nextStepText)}</p>${isDone?feedbackSectionHtml(q):''}</div>${applicantServiceStatusHtml(q,db)}</section><div class="queue-ticket-wrap">
      ${waitBanner}
      <div class="qt-layout">
        <div class="qt-main ${isDone ? 'qt-main-complete' : ''}">
          <div class="printable-ticket">
            <div class="ticket-v2-card ${isDone ? 'is-complete' : ''}">
              <div class="ticket-v2-main">
                <div class="ticket-v2-top">
                  <div class="ticket-v2-header">
                    <div class="ticket-v2-issued">Issued<br>${fmtDateTime(q.createdAt)}</div>
                  </div>
                  <div class="ticket-v2-body">
                    ${topLine}
                    <div class="ticket-v2-number">${escapeHtml(ref)}</div>
                    <div class="ticket-v2-service">${escapeHtml(serviceQueueLabel(db, q))}</div>
                    <div class="ticket-v2-type">${icon(q.visitorType === 'Student' ? 'cap' : 'users', 13)} ${escapeHtml(visitorTypeLabel(q.visitorType, q.guestClass))}${seniorNote}</div>
                    ${dupBadge}
                  </div>
                </div>
                <div class="ticket-v2-seam"></div>
                <div class="ticket-v2-bottom">
                  ${isDone?'<div class="ticket-completion-mark"><div class="ticket-v2-stamp" role="img" aria-label="Visit completed"><span class="ticket-stamp-caption">OSS &middot; Visit record</span><strong>Completed</strong>'+(q.completedAt?'<span class="ticket-stamp-date">'+escapeHtml(fmtDate(q.completedAt))+'</span>':'')+'</div></div>':''}
                  <div class="ticket-v2-grid">
                    <div class="ticket-v2-field">${firstField}</div>
                    <div class="ticket-v2-field"><span class="tvf-lbl">${icon('folder', 13)} Service</span><span class="tvf-val">${escapeHtml(serviceQueueLabel(db, q))}</span></div>
                    <div class="ticket-v2-field"><span class="tvf-lbl">${icon('checkin', 13)} Checked In</span><span class="tvf-val">${q.checkedInAt ? fmtTime(q.checkedInAt) : '&mdash;'}</span></div>
                    <div class="ticket-v2-field"><span class="tvf-lbl">${icon(isAppt ? 'calendar' : 'ticket', 13)} Entry Method</span><span class="tvf-val">${isAppt ? 'Scheduled' : 'Walk-in'}</span></div>
                  </div>
                  <p class="ticket-v2-fine-print">${isDone ? 'This visit is complete &mdash; this pass has been used and is no longer valid.' : (isAppt ? "This pass is valid for your scheduled visit only and is non-transferable. You are called when your scheduled time arrives." : "This pass is valid for today's visit only and is non-transferable. Please present it at the counter when your number is called.")}</p>
                </div>
              </div>
              <div class="ticket-v2-stub"><div class="ticket-v2-stub-inner"><span class="ticket-v2-stub-lbl">${q.number ? 'Queue No.' : 'Visit ID'}</span><span class="ticket-v2-stub-num">${escapeHtml(ref)}</span><span class="ticket-v2-stub-id">${escapeHtml(q.number ? q.visitId : (slotText || ''))}</span></div></div>
            </div>
          </div>
        </div>
        <div class="qt-side">
          <details class="visit-journey queue-visit-journey" ${progressOpen?'open':''}><summary><span class="visit-journey-title">Visit progress</span><span class="visit-journey-status">${escapeHtml(UniServeUX.visitStatus(q))}</span><svg aria-hidden="true" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7"><path d="m6 9 6 6 6-6"/></svg></summary><div class="queue-journey-body">${visitProgressHtml(q, q.appointmentProgress || linkedAppt)}</div></details>
          ${isDone ? '' : nowServing}
          ${q.caseStatus?`<div class="card card-pad"><h3>Case follow-up</h3><p>Visit: Completed &middot; Case: ${escapeHtml(q.caseStatus)}</p><p class="field-hint">${q.caseStatus==='Resolved'?'Your concern has been resolved.':'Your visit is complete. Your concern remains under review.'}</p></div>`:''}
        </div>
      </div>
      ${reqSection}
      ${typeof flowServiceHistory==='function'?flowServiceHistory(q.serviceHistory):''}
      <div class="appointment-pass-actions">
        <div class="pass-actions-main">${finished?another:''}</div>
        <div class="pass-actions-secondary">${q.status==='Unfinished'&&linkedAppt?'<button type="button" class="btn btn-ghost" onclick="showPassModalReadonly(loadDB().appointments.find(a=>a.id===loadDB().queues.find(q=>q.id===myActiveQueueId).appointmentId),true)">View appointment</button>':''}</div>
        ${!finished&&q.status!=='Serving'?'<div class="pass-actions-footer"><button type="button" class="btn btn-danger-ghost" onclick="confirmCancelQueuePrompt()">Cancel visit</button></div>':''}
      </div>
    </div></div></div>`;
  lastTicketRender={id:q.id,status:q.status};
  lastTicketSnapshot=snapshot;
  if(feedbackDraft!==undefined && document.getElementById('fbComment'))document.getElementById('fbComment').value=feedbackDraft;
  if(background)window.scrollTo(scrollX,scrollY);
  if(justCompleted)document.querySelector('.queue-record')?.scrollIntoView({block:'start',behavior:'smooth'});
  if (finished && !['Preparing', 'Ready'].includes(pickupStatus)) stopTicketPolling(); else startTicketPolling();
}
function joinDocumentPickup() {
  const queue=loadDB().queues.find(q=>q.id===myActiveQueueId);if(!queue?.visitId)return;
  if(!hasActivePickup(queue)&&!isOfficeHours()){toast('The pickup queue is available during OSS office hours.','err');return;}
  openModal('Join pickup queue','<p class="field-hint">Join the walk-in queue before coming to OSS when you are ready to collect your document. Bring your Visit ID and a valid ID for the identity check.</p>',[
    {label:'Cancel',cls:'btn-ghost',action:closeModal},
    {label:'Join pickup queue',cls:'btn-primary',action:async()=>{try{closeModal();const result=await SharedAppointments.visitorRequest('/visits/'+encodeURIComponent(queue.visitId)+'/pickup','POST',{});if(!result)return;if(result.visitToken)sessionStorage.setItem('visit-token:'+result.queue.visitId,result.visitToken);myActiveQueueId=result.queue.id;persistSession();renderQueueTicket();}catch(e){toast(escapeHtml(e.message),'err');}}}
  ]);
}
function selectDeliveryFormat(input){
  if(input?.checked)document.querySelectorAll('input[name="deliveryFormatChoice"]').forEach(option=>{if(option!==input)option.checked=false;});
}
function chooseDocumentDelivery(){
  const q=loadDB().queues.find(item=>item.id===myActiveQueueId);if(!q?.visitId)return;
  if(hasActivePickup(q)){joinDocumentPickup();return;}
  // Offer only the copies the office confirmed for this service; unconfirmed services offer both, as before.
  const output=q.documentOutputSnapshot,allowHard=!['none','digital'].includes(output),allowDigital=!['none','physical'].includes(output);
  const choice=q.deliveryFormat||(allowHard!==allowDigital?(allowHard?'hard':'digital'):'');
  const options=`<fieldset class="delivery-format-options"><legend>Choose how to receive your document</legend>${allowHard?`<label class="delivery-format-option"><input type="checkbox" name="deliveryFormatChoice" value="hard" ${choice==='hard'?'checked':''} onchange="selectDeliveryFormat(this)"><span><strong>Hard copy at OSS</strong><small>Pick up your document in person.</small></span></label>`:''}${allowDigital?`<label class="delivery-format-option"><input type="checkbox" name="deliveryFormatChoice" value="digital" ${choice==='digital'?'checked':''} onchange="selectDeliveryFormat(this)"><span><strong>Soft copy by email</strong><small>Receive it at your verified email address.</small></span></label>`:''}</fieldset>`;
  openModal('Document delivery',options,[
    {label:'Cancel',cls:'btn-ghost',action:closeModal},
    {label:'Save',cls:'btn-primary',action:async()=>{const format=document.querySelector('input[name="deliveryFormatChoice"]:checked')?.value;if(!format){toast('Choose a delivery format.','err');return;}try{const result=await SharedAppointments.visitorRequest('/visits/'+encodeURIComponent(q.visitId)+'/delivery','PATCH',{format});if(!result)return;closeModal();await renderQueueTicket();if(format==='hard'&&q.pickupStatus==='Ready'&&isOfficeHours())joinDocumentPickup();else toast(format==='digital'?'OSS will process your soft-copy request.':(q.pickupStatus==='Ready'?'Hard-copy pickup selected. Join the pickup queue during OSS office hours.':'Hard-copy pickup selected.'),'ok');}catch(e){toast(escapeHtml(e.message),'err');}}}
  ]);
}
function confirmCancelQueuePrompt() {
  const db = loadDB(), q = db.queues.find(x => x.id === myActiveQueueId);
  if (!q) return;
  const body = confirmSummaryHtml({
    intro: 'Are you sure you want to cancel? This cannot be undone and you will need to start a new visit.',
    sections: [{ title: 'Visit to cancel', rows: [['Visit ID', q.visitId, true], ['Queue number', q.number || ''], ['Scheduled', q.scheduledAt ? fmtDateTime(q.scheduledAt).replace('&middot;', '·') : ''], ['Service', serviceQueueLabel(db, q)], ['Name', q.name]] }],
  });
  confirmAction('Cancel this visit?', body, 'Yes, cancel it', cancelMyQueue, null, 'Keep my visit');
}
async function cancelMyQueue() {
  const pendingDb = loadDB(), pendingQueue = pendingDb.queues.find(q=>q.id===myActiveQueueId), appointment = pendingDb.appointments.find(a=>a.id===pendingQueue?.appointmentId);
  if(appointment?.notificationCancelToken){try{await UniServeUX.request('/notifications/cancel-token','POST',{token:appointment.notificationCancelToken});}catch(error){toast(escapeHtml(error.message),'err');return;}}
  const db = loadDB();
  const entry = db.queues.find(q => q.id === myActiveQueueId);
  if (entry?.shared) {
    try {
      const response = await fetch((globalThis.UniServeConfig?.apiBase||'http://127.0.0.1:8000/api')+'/visits/' + encodeURIComponent(entry.visitId) + '/cancel', { method: 'POST', headers: { Accept: 'application/json' } });
      const result = await response.json();
      if (!response.ok) { toast(escapeHtml(result.message || 'Cannot cancel this visit.'), 'err'); return; }
    } catch (_) { toast('Cannot reach the queue service. Please try again.', 'err'); return; }
  }
  if (myActiveQueueId) { cancelQueue(db, myActiveQueueId, VISITOR_ACTOR); saveDB(db); }
  toast('Visit cancelled.', 'ok');
  resetVisit();
}
function startTicketPolling() {
  stopTicketPolling();
  // Socket subscriptions can survive a missed event or a phone going to sleep.
  // Keep a server check active even while realtime reports a connection.
  ticketPollTimer = setInterval(refreshActiveVisitorTicket, 10000);
}
function stopTicketPolling() { if (ticketPollTimer) { clearInterval(ticketPollTimer); ticketPollTimer = null; } }
function refreshActiveVisitorTicket() {
  if (document.visibilityState === 'hidden') return;
  if ((visitorView === 'visit' || visitorView === 'checkvisit') && myActiveQueueId && !visitorHubOpen) renderQueueTicket(false,true);
}
document.addEventListener('visibilitychange', refreshActiveVisitorTicket);
window.addEventListener('pageshow', refreshActiveVisitorTicket);

function renderCheckVisitScreen() {
  document.getElementById('visitorContent').innerHTML=`<div class="card card-pad visitor-page-wrap"><div class="chat-contact-head"><h3>Find your visit</h3><p>Enter your Visit ID or appointment request reference to check your status and document pickup updates.</p></div><div class="field"><label for="cvInput">Visit ID or request reference</label><input id="cvInput" class="upper" placeholder="VIS-123456 or APT-K7M29Q" autocomplete="off" aria-describedby="visitorLookupError" onkeydown="if(event.key==='Enter')lookupMyVisit()"><div class="field-error" id="visitorLookupError" role="alert" hidden></div></div><button class="btn btn-primary btn-block" onclick="lookupMyVisit()">View Visit Pass</button><details class="visitor-form-help"><summary>Where do I find my Visit ID or request reference?</summary><p>For a walk-in, find your <b>Visit ID</b> on your <b>Visit Pass</b>. For an appointment, use your <b>request reference</b> while it is pending. Once confirmed, find your <b>Visit ID</b> on your Visit Pass or appointment confirmation email. For document pickup, use the original visit's ID to check its status.</p></details></div>`;
}

async function lookupMyVisit() {
  const code = normVisitRef(document.getElementById('cvInput').value);
  if (!code) { visitorFormError('Enter your Visit ID or request reference.', 'visitorLookupError'); return; }
  const db = loadDB();
  const savedAppointment = db.appointments.find(a => (a.visitId || a.requestReference || a.code || '').toUpperCase().replace(/[^A-Z0-9]/g, '') === code.replace(/[^A-Z0-9]/g, ''));
  if (savedAppointment && !savedAppointment.queueId) {showPassModalReadonly(savedAppointment, true);return;}
  const q = db.queues.find(x => (x.visitId || '').toUpperCase().replace(/[^A-Z0-9]/g, '') === code.replace(/[^A-Z0-9]/g, ''));
  if (q) { myActiveQueueId = q.id; persistSession(); renderQueueTicket(); return; }
  try {
    const response = await fetch((globalThis.UniServeConfig?.apiBase||'http://127.0.0.1:8000/api')+'/visits/' + encodeURIComponent(code), { headers: { Accept: 'application/json' } });
    if (response.ok) {
      const result = await response.json();
      db.queues.push(result.queue); saveDB(db);
      myActiveQueueId = result.queue.id; persistSession(); renderQueueTicket(); return;
    }
  } catch (_) { visitorFormError('Cannot reach the queue service. Please try again.', 'visitorLookupError'); return; }
  const appt = db.appointments.find(x => (x.visitId || '').toUpperCase().replace(/[^A-Z0-9]/g, '') === code.replace(/[^A-Z0-9]/g, ''));
  if (!appt) { visitorFormError('No visit found with that Visit ID.', 'visitorLookupError'); return; }
  if (appt.queueId && db.queues.some(x => x.id === appt.queueId)) { myActiveQueueId = appt.queueId; persistSession(); renderQueueTicket(); return; }
  showPassModalReadonly(appt, true);
}
function showPassModalReadonly(apptIn, embedded = false) {
  if(embedded&&window.replacementPickerVisit===apptIn.id)return;
  const db = loadDB();
  const appt = db.appointments.find(x => x.id === apptIn.id) || apptIn;
  const linked = appt.queueId && ['Checked-in','Completed'].includes(appt.status) ? db.queues.find(q => q.id === appt.queueId) : null;
  if(embedded&&linked?.status==='Completed'){
    visitorView='checkvisit';visitStep='ticket';myActiveQueueId=linked.id;
    if(typeof setVisitorHubState==='function')setVisitorHubState(false);
    stopAppointmentPassPolling();sessionStorage.removeItem('oss_activeAppointmentId');persistSession();renderVisitorSidebar();renderQueueTicket();return;
  }
  const bookingConflict = UniServeUX.conflict(appt);
  const canCheckIn = !linked && appt.status === 'Booked' && !bookingConflict && appt.date === OfficeCalendar.parts().date;
  const arrival = canCheckIn ? evaluateArrival(db, appt) : null;
  const sched = apptScheduledDate(appt);
  let banner = '';
  if (canCheckIn && sched && sched > new Date()) banner = `<div class="info-banner">${icon('clock', 13)} Your slot is at ${fmtTime(sched)}. Show your Visit ID at the OSS counter when you arrive.</div>`;
  else if (arrival && arrival.status === 'Late') banner = `<div class="info-banner warn">${icon('alert', 13)} You're about ${arrival.lateMinutes} minutes past your scheduled time. Please speak with OSS staff so they can review your arrival.</div>`;
  else if (arrival && arrival.status === 'PastWindow') banner = `<div class="info-banner danger">${icon('alert', 13)} This appointment's window has passed (${arrival.lateMinutes} minutes late). Please speak with the front desk &mdash; they'll confirm whether you can still be served today.</div>`;

  if (bookingConflict) banner = `<div class="info-banner warn"><span><b>Your appointment needs rescheduling.</b><br>${escapeHtml(bookingConflict)}. Contact OSS to confirm a new date and time. Your booking has not been cancelled.</span></div>`;
  const notes = {
    Cancelled: 'This scheduled visit has been cancelled. Start a new visit if you still need the service.',
    Declined: appt.declineReason?'Reason: '+escapeHtml(appt.declineReason):'This appointment request was declined. Contact OSS if you need assistance.',
    'No-show': 'You missed this appointment. Request a new schedule below; your details and uploads are retained.',
    Unfinished: appt.returnPlan==='walkin' ? 'Return to OSS with your requirements when walk-ins are available. Show your Visit ID to an Admin.' : 'Your visit was not finished. Request a new schedule or show this Visit ID to OSS to resume it.',
    Requested: 'Please wait for an email from the OSS confirming your appointment schedule before visiting the office.',
  };
  notes.Completed = 'Your visit is complete. Open your visit to leave feedback about the service.';
  notes['Checked-in'] = 'You are checked in. Follow your queue status and wait for OSS to call you.';
  const note = bookingConflict ? 'Contact OSS before travelling to the office; your scheduled slot is unavailable.' : appt.needsRescheduling ? 'Your previous requested time is no longer available. Contact OSS to arrange a new schedule.' : linked ? (linked.status === 'Completed' ? notes.Completed : linked.status === 'Unfinished' ? notes.Unfinished : linked.status === 'Cancelled' ? notes.Cancelled : notes['Checked-in']) : (notes[appt.status] || (UniServeUX.appointmentStatus(appt)==='Rescheduled'?'Your appointment has been rescheduled. Show your Visit ID at the OSS counter at the confirmed time.':appt.status === 'Booked' && !canCheckIn ? 'Show your Visit ID at the OSS counter on your appointment day. An Admin will check you in when you arrive.':'Show your Visit ID at the OSS counter. An Admin will check you in when you arrive.'));
  const ticketAvailable=Boolean(appt.visitId||appt.requestReference||appt.code);
  const buttons = [];
  if (appt.shared && ['Requested','Booked'].includes(appt.status)) buttons.push({label:'Cancel appointment',cls:'btn-danger-ghost',action:()=>cancelSharedAppointment(appt.id)});
  if(appt.shared&&['Requested','Booked','No-show','Unfinished'].includes(appt.status)) buttons.push({label:appt.rescheduleRequested?'Update reschedule request':'Request new schedule',cls:'btn-ghost',action:()=>requestNewSchedule(appt.id)});
  if (bookingConflict) buttons.push({label:'Contact OSS',cls:'btn-primary',action:()=>navigateVisitor('chat')});
  if (linked) buttons.push({ label: linked.status === 'Completed' ? 'View visit' : 'View live queue', cls: 'btn-primary', action: () => { closeModal(); myActiveQueueId = linked.id; persistSession(); renderQueueTicket(); } });

  const statusLabel = UniServeUX.appointmentStatus(appt);
  const queueStatus = linked ? '<p><strong>Queue status:</strong> '+statusPill(UniServeUX.visitStatus(linked))+'</p>' : '';
  const summary = '<section class="visit-status-summary appointment-status-summary" aria-label="Appointment and service status"><span class="visit-status-caption">Appointment status</span><h4>'+statusPill(statusLabel)+'</h4>'+queueStatus+((bookingConflict||appt.needsRescheduling)?'<p class="appointment-action-note">Needs rescheduling</p>':'')+'<div class="visit-next-step"><strong>What\'s next?</strong><p>'+note+'</p></div>'+applicantServiceStatusHtml(appt,db)+'</section>';
  const body = `${summary}${banner}${appt.rescheduleRequested?'<div class="reschedule-pending-note" role="status"><span class="reschedule-note-icon" aria-hidden="true"><svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"><circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/></svg></span><div><strong>Schedule change requested</strong><p>'+ (appt.needsRescheduling?'The previous requested slot has been released. Wait for OSS to confirm a new time.':appt.status==='No-show'?'Your missed appointment is not confirmed again. Wait for OSS to arrange a new time.':'Waiting for OSS confirmation. Your current appointment stays the same for now.') +'</p></div></div>':''}${ticketAvailable?appointmentPassHtml(appt):(appt.visitId||appt.requestReference||appt.code?`<div class="appointment-reference"><span>${appt.visitId?'Visit ID':'Request reference'}</span><strong>${escapeHtml(appt.visitId||appt.requestReference||appt.code)}</strong></div>`:'')}${appointmentJourneyHtml(appt)}${visitExtrasHtml(appt)}${requirementsBlockHtml(db, appt)}`;
  if (embedded) {
    visitorView = 'checkvisit';
    if (typeof setVisitorHubState === 'function') setVisitorHubState(false);
    renderVisitorSidebar();
    visitStep = 'pass';
    stopTicketPolling();
    persistSession();
    if(typeof myActiveQueueId!=='undefined'){myActiveQueueId=null;persistSession();}
    closeModal(); sessionStorage.setItem('oss_activeAppointmentId', appt.id);
    window.dispatchEvent(new CustomEvent('uniserve:visit-selected'));
    visitorPassActions = [...buttons];
    const primaryAction = visitorPassActions.findIndex(button=>button.cls==='btn-primary');
    const primaryIndex = primaryAction < 0 ? visitorPassActions.length-1 : primaryAction;
    const actionButton = (button,i)=>button?`<button type="button" class="btn ${button.cls}" ${button.disabled ? 'disabled title="Available after OSS approves your schedule"' : ''} onclick="runVisitorPassAction(${i})">${button.label}</button>`:'';
    const secondaryActions = visitorPassActions.map((button,i)=>i!==primaryIndex&&!button.cls.includes('danger')?actionButton(button,i):'').join('');
    const cancelActions = visitorPassActions.map((button,i)=>button.cls.includes('danger')?actionButton(button,i):'').join('');
    document.getElementById('visitorContent').innerHTML = `<div class="visitor-page-wrap"><div class="card card-pad"><h3>${appt.status === 'Requested' ? 'Awaiting Schedule Confirmation' : bookingConflict ? 'Needs rescheduling' : 'Your Visit Pass'}</h3>${body}<div class="appointment-pass-actions">${primaryIndex>=0?`<div class="pass-actions-main">${actionButton(visitorPassActions[primaryIndex],primaryIndex)}</div>`:''}${secondaryActions?`<div class="pass-actions-secondary">${secondaryActions}</div>`:''}<div class="pass-actions-footer"><button type="button" class="btn btn-ghost" aria-label="${window.historyVisitOpen?'Back to records':'Check another Visit ID'}" title="${window.historyVisitOpen?'Back to records':'Check another Visit ID'}" onclick="if(window.historyVisitOpen){visitorSectionBack();}else{sessionStorage.removeItem('oss_activeAppointmentId');navigateVisitor('checkvisit');}">${window.historyVisitOpen?'<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m12 5-7 7 7 7M5 12h14"/></svg>':'Check another Visit ID'}</button>${cancelActions}</div></div></div></div>`;
    startAppointmentPassPolling();
  } else {
    openModal(`Visit Pass &mdash; ${escapeHtml(appt.visitId || appt.code)}`, body, buttons);
    if(buttons[0]?.disabled)document.getElementById('modalBtn0')?.setAttribute('disabled','');
  }
}
const HISTORY_RESEND_COOLDOWN_MS = 60 * 1000;
let historyFlow = null;


function renderHistoryScreen() {
  if(window.visitorHistoryGateEntering&&historyFlow?.step==='verified'){renderHistoryStep();return;}
  if(sessionStorage.getItem('ossuniserve_visitor_token')&&typeof window.openVerifiedVisitorHistory==='function'){window.openVerifiedVisitorHistory();return;}
  historyFlow = { step: 'email', email: '', code: '', expiresAt: 0, sentAt: 0, attempts: 0 };
  renderHistoryStep();
}
function renderHistoryStep() {
  const f=historyFlow,wrap=document.getElementById('visitorContent');
  const head=f.step!=='verified' ? `<div class="modal-head"><h3>Verify your email</h3><button type="button" class="close-x" aria-label="Cancel verification" onclick="${f.step==='code'?'changeHistoryEmail()':'visitorSectionBack()'}">&times;</button></div>` : `<div class="chat-contact-head"><h3>Your visit history</h3><p>Visits associated with ${escapeHtml(f.email)}</p></div>`;
  const error='<div class="field-error" id="historyInlineError" role="alert" hidden></div>';
  let body='';
  if(f.step==='email')body=`<div class="modal-body"><p class="field-hint">Verify your email to view your past visits.</p><div class="field"><label for="hsEmail">Email</label><input id="hsEmail" type="email" autocomplete="email" placeholder="name@example.com" value="${escapeHtml(f.email)}" aria-describedby="historyInlineError" onkeydown="if(event.key==='Enter')sendHistoryCode()">${error}</div><p class="field-hint">Use the email address you provided when starting your visit.</p></div>${window.VisitorTurnstile?VisitorTurnstile.markup('historySecurity'):''}<div class="modal-foot"><button type="button" class="btn btn-ghost" onclick="visitorSectionBack()">Cancel</button><button type="button" id="historySendCodeButton" class="btn btn-primary" onclick="sendHistoryCode()">Send Code</button></div>`;
  else if(f.step==='code')body=`<div class="modal-body"><div class="history-code-note"><p>A verification code has been requested for ${escapeHtml(f.email)}.</p></div><div class="field history-code-field"><label class="verification-code-label" for="hsCode">Verification code</label><input id="hsCode" class="verification-code-input" inputmode="numeric" maxlength="6" autocomplete="one-time-code" placeholder="000000" aria-describedby="historyInlineError" oninput="clearHistoryCodeError(this)" onkeydown="if(event.key==='Enter')verifyHistoryCode()">${error}</div><div class="history-resend-row"><button class="btn btn-ghost btn-sm resend-text" onclick="resendHistoryCode()">Resend code</button></div></div><div class="modal-foot"><button class="btn btn-ghost" onclick="changeHistoryEmail()">Cancel</button><button id="hsVerifyButton" class="btn btn-primary history-verify-button" onclick="verifyHistoryCode()">Verify</button></div>`;
  else {
    const db=loadDB(),rows=visitorHistoryFor(db,f.email,f.queues||[],f.appointments||[]);
    body=rows.length?`<div class="visitor-history-list">${rows.map(r=>{
      const appt=db.appointments.find(a=>(r.appointmentId&&a.id===r.appointmentId)||(a.visitId||a.requestReference||a.code)===r.ref),queue=db.queues.find(q=>(r.queueId&&q.id===r.queueId)||q.visitId===r.ref);
      const appointmentVisit=!!appt||r.entryType==='appointment'||!!r.appointmentId;
      return `<article class="visitor-history-item"><div class="visitor-history-icon" aria-hidden="true">${icon(appointmentVisit?'calendar':'ticket',18)}</div><div class="visitor-history-detail"><div class="visitor-history-title"><b>${escapeHtml(r.label)}</b>${statusPill(r.status)}</div><div class="visitor-history-meta"><span>${escapeHtml(formatVisitorDateTime(r.when))}</span><span class="visitor-history-ref">${escapeHtml(r.ref)}</span><span>${appointmentVisit?'Appointment':'Walk-in'}</span></div></div><div class="visitor-history-actions"><button class="btn btn-ghost btn-sm" onclick="openHistoryVisit('${escapeHtml(r.ref)}','${escapeHtml(r.queueId||'')}','${escapeHtml(r.appointmentId||'')}')">View visit</button></div></article>`;
    }).join('')}</div>`:'<div class="field-hint visitor-history-empty" role="status"><strong>No existing visits or records found</strong><p>No appointment or walk-in visits are linked to this verified email yet. If you have visited before, check that you verified the same email address you used at the time.</p></div>';
    body+='<div class="visitor-history-footer"><div class="visitor-history-footer-actions"><button class="btn btn-ghost btn-sm" onclick="openVisitorSessions()">Manage sessions</button><button class="btn btn-ghost btn-sm" onclick="changeHistoryEmail()">Use a different email</button></div></div>';
  }
  wrap.innerHTML=`<div class="card card-pad visitor-page-wrap history-page${f.step!=='verified'?' history-code-page':''}">${head}${body}</div>`;
  if(f.step==='code')window.CodeCooldown?.bind(document.querySelector('#visitorContent button[onclick="resendHistoryCode()"]'),'visitor:'+f.email);
  if(f.step==='email')window.VisitorTurnstile?.mount('historySecurity');
  document.getElementById(f.step==='code'?'hsCode':'hsEmail')?.focus();
}
async function visitorSessionRequest(path,method='GET') {
  const response=await fetch((globalThis.UniServeConfig?.apiBase||'http://127.0.0.1:8000/api')+path,{method,headers:{Accept:'application/json','X-Visitor-Token':sessionStorage.getItem('ossuniserve_visitor_token')||''}});
  const data=await response.json();if(!response.ok)throw Error(data.message||'Could not manage sessions.');return data;
}
async function openVisitorSessions(){
  try{
    const data=await visitorSessionRequest('/visitor/sessions'),sessions=Array.isArray(data.sessions)?data.sessions:[];
    sessions.sort((a,b)=>Number(b.current===true)-Number(a.current===true));
    // This endpoint returns only unexpired sessions whose server-side session record is still active.
    const content=sessions.length?`<div class="visitor-session-list">${sessions.map(s=>`<article class="visitor-session-row"><span class="visitor-session-icon" aria-hidden="true">${icon('device',18)}</span><div class="visitor-session-info"><div class="visitor-session-label-row"><strong>${s.current?'This session':'Other session'}</strong><span class="visitor-session-active"><i aria-hidden="true"></i>Active</span></div><span class="visitor-session-date">${escapeHtml(formatVisitorDateTime(s.started))}</span></div><button type="button" class="btn btn-danger-ghost btn-sm visitor-session-end" aria-label="${s.current?'End this session':'End other session'}" title="End session" onclick="endVisitorSession('${escapeHtml(s.id)}',${s.current?'true':'false'})">End session</button></article>`).join('')}</div>`:'<p class="field-hint">No active sessions.</p>';
    openModal('Active email sessions',content);
  }catch(error){toast(escapeHtml(error.message),'err');}
}
async function endVisitorSession(id,current){
  try{await visitorSessionRequest('/visitor/sessions/'+encodeURIComponent(id),'DELETE');if(current){changeHistoryEmail();toast('Session ended.','ok');}else{toast('Session ended.','ok');await openVisitorSessions();}}catch(error){toast(escapeHtml(error.message),'err');}
}

let historyRequestBusy = false;
async function issueHistoryCode(securityId='historySecurity') {
  if (historyRequestBusy) return false;
  const remaining=window.CodeCooldown?.remaining('visitor:'+historyFlow.email)||0;
  if(remaining){visitorFormError(`Please wait ${remaining} seconds before requesting a new code.`, 'historyInlineError');return false;}
  historyRequestBusy = true; const f = historyFlow;
  const buttons=Array.from(document.querySelectorAll('#visitorContent button'));
  const labels=buttons.map(button=>button.textContent);buttons.forEach(button=>button.disabled=true);
  const sendButton=document.getElementById('historySendCodeButton');
  if(sendButton)sendButton.textContent='Preparing code...';
  try {
    const turnstileToken=window.VisitorTurnstile?await VisitorTurnstile.getToken(securityId):'';
    let result;
    try { result=await UniServeUX.request('/history/code','POST',{email:f.email,turnstileToken}); }
    finally { window.VisitorTurnstile?.reset(securityId); }
    if (historyFlow !== f) return false;
    f.challengeId = result.challengeId; f.expiresAt = Date.now()+result.expiresIn*1000; f.sentAt = Date.now(); f.attempts=0;
    window.CodeCooldown?.start('visitor:'+f.email);
    return true;
  } catch(error) {visitorFormError(escapeHtml(error.message), 'historyInlineError');return false;}
  finally {historyRequestBusy=false;buttons.forEach((button,index)=>{button.disabled=false;button.textContent=labels[index];});}
}
async function sendHistoryCode() {
  if (historyRequestBusy) return;
  const email = normEmail(document.getElementById('hsEmail').value);
  if (!email) { visitorFormError('Enter your email address.', 'historyInlineError'); return; }
  if (email.endsWith('@gmail.com') && !isValidGmail(email)) { visitorFormError(GMAIL_FORMAT_MESSAGE, 'historyInlineError'); return; }
  if (!isValidVisitorEmail(email,'Student')) { visitorFormError('Use a @gmail.com address, or a @iskolarngbayan.pup.edu.ph address if you are a student.', 'historyInlineError'); return; }
  historyFlow.email = email;
  if (!await issueHistoryCode()) return;
  historyFlow.step = 'code';
  toast(`A verification code has been requested for ${escapeHtml(email)}.`, 'ok');
  renderHistoryStep();
}
async function resendHistoryCode() {
  const f=historyFlow,wait=f.sentAt+HISTORY_RESEND_COOLDOWN_MS-Date.now();
  if(wait>0){visitorFormError(`Please wait ${Math.ceil(wait/1000)} seconds before requesting a new code.`,'historyInlineError');return;}
  openModal('Resend verification code', '<p class="field-hint">Send a new code to '+escapeHtml(f.email)+'. Your previous code will stop working.</p>'+(window.VisitorTurnstile?VisitorTurnstile.markup('historyResendSecurity'):'')+'<p class="field-error" id="historyResendError" role="alert"></p>',[
    {label:'Cancel',cls:'btn-ghost',action:closeModal},
    {label:'Send code',cls:'btn-primary',action:async()=>{
      if(historyFlow!==f)return;
      if(!await issueHistoryCode('historyResendSecurity')){const inline=document.getElementById('historyInlineError'),target=document.getElementById('historyResendError');if(target&&inline)target.textContent=inline.textContent;return;}
      closeModal();toast('A new verification code has been requested for '+escapeHtml(f.email)+'.','ok');renderHistoryStep();
    }}
  ]);
  window.VisitorTurnstile?.mount('historyResendSecurity');
}
function clearVisitorIdentity() {
  window.replacementFiles?.clear();window.replacementPickerVisit=null;
  window.visitorIdentityVersion=(window.visitorIdentityVersion||0)+1;
  visitorNavigationVersion++;
  stopTicketPolling();stopChatPolling();closeModal();
  for(const key of Object.keys(sessionStorage))if(/^(?:ossuniserve_visitor_token|visit-token:|chat-token:|chat-code:|oss_(?:visit|visitor|myActiveQueueId|chat_id|activeAppointmentId|appointment_submission))/.test(key))sessionStorage.removeItem(key);
  sessionStorage.removeItem('ossuniserve_visitor_token');
  if(typeof clearVisitorDraft==='function')clearVisitorDraft();
  window.SecureState?.clear();window.SharedAppointments?.clearPrivateCache?.();
  const db=loadDB();
  for(const key of ['appointments','queues','transactions','visitorLog','chats','activityLog'])db[key]=[];
  saveDB(db);
  myActiveQueueId=null;currentPublicChatId=null;chatFlow=null;historyFlow=null;
  visitStep='pick';visitSelectedService=null;visitVisitorType='Student';visitGuestClass=null;
  scheduleAttachments=[];visitorPassActions=[];feedbackStars=0;window.historyVisitOpen=false;
  window.dispatchEvent(new Event('uniserve:visitor-identity-cleared'));
}
function changeHistoryEmail() {
  if(typeof clearVisitorIdentity==='function')clearVisitorIdentity();
  else sessionStorage.removeItem('ossuniserve_visitor_token');
  historyFlow = { step: 'email', email: '', code: '', expiresAt: 0, sentAt: 0, attempts: 0 };
  renderHistoryStep();
}
async function verifyHistoryCode() {
  if (historyRequestBusy) return;
  const f=historyFlow, entered=(document.getElementById('hsCode').value||'').trim();
  if (!/^\d{6}$/.test(entered)) {visitorFormError('Enter the 6-digit code.', 'historyInlineError');return;}
  historyRequestBusy=true;
  const verifyButton=document.getElementById('hsVerifyButton');
  if(verifyButton){verifyButton.disabled=true;verifyButton.textContent='Verifying…';}
  try {
    const result=await UniServeUX.request('/history/verify','POST',{challengeId:f.challengeId,code:entered});
    if(historyFlow!==f)return;
    if(result.visitorToken) sessionStorage.setItem('ossuniserve_visitor_token',result.visitorToken); if(result.appointments) SharedAppointments.cache({appointments:result.appointments});const db=loadDB();for(const queue of result.queues){db.queues=db.queues.filter(q=>q.id!==queue.id).concat(queue);}saveDB(db);
    f.queues=Array.isArray(result.queues)?result.queues:[];f.appointments=Array.isArray(result.appointments)?result.appointments:[];
    f.step='verified';f.code='';renderHistoryStep();
  }catch(error){if(historyFlow===f)visitorFormError(error.message||'Could not verify the code. Please try again.', 'historyInlineError');}
  finally{historyRequestBusy=false;if(verifyButton){verifyButton.disabled=false;verifyButton.textContent='Verify';}}
}

function submitChatFlowText() {
  const raw = (document.getElementById('cfText').value || '').trim();
  if (!raw) { toast('Please type a message.', 'err'); return; }
  chatFlow.message = raw;
  chatFlow.bubbles.push({ sender: 'visitor', text: raw });
  finalizeChatFlow();
}
function renderChatFlowInput(openNow) {
  const isMessage = chatFlow.step === 'message';
  return `<div class="chx-composer-row">
    ${isMessage ? `<label class="chx-attach" for="cfFiles" title="Attach files"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m21 11-8.4 8.4a5.5 5.5 0 0 1-7.8-7.8l8.4-8.4a3.5 3.5 0 0 1 5 5l-8.5 8.5a1.5 1.5 0 0 1-2.1-2.1l7.8-7.8"/></svg><span class="chx-attach-count" id="cfAttachCount"></span></label>
      <input id="cfFiles" type="file" multiple hidden onchange="var n=this.files.length; var b=document.getElementById('cfAttachCount'); b.textContent=n; b.classList.toggle('on', n>0)">` : ''}
    <textarea id="cfText" rows="1" placeholder="${isMessage ? 'Type your message...' : 'VIS-123456'}" ${openNow ? '' : 'disabled'} ${isMessage ? '' : 'style="text-transform:uppercase"'} onkeydown="if(event.key==='Enter' &amp;&amp; !event.shiftKey){event.preventDefault(); submitChatFlowText();}"></textarea>
    <button type="button" class="chx-send" aria-label="Send message" title="Send message" ${openNow ? '' : 'disabled'} onclick="submitChatFlowText()"><svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 4l16 8-16 8 3-8-3-8zm3 8h13"/></svg></button></div>`;
}
function chatOfficeHoursHtml() {
  return '<button type="button" class="chat-calendar-button" onclick="UniServeUX.visitorCalendar()" aria-label="View office availability" title="Office availability"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="5" width="18" height="16" rx="3"/><path d="M7 3v4m10-4v4M3 11h18m-11 4h4"/></svg></button>';
}
function renderChatFlowScreen() {
  const openNow = isOfficeHours();
  document.getElementById('visitorContent').innerHTML = `
    <div class="chx-window chs-start">
      <header class="chx-win-head">
        <div class="chx-win-who"><span class="chx-avatar">${icon('chat', 20)}</span><div><h3>Office of Student Services</h3>
          <div class="chs-sub"><span class="chs-dot ${openNow ? 'open' : 'closed'}"></span>${openNow ? 'Open now' : 'Closed'} · Questions and concerns</div></div></div>
      </header>
      <div class="chat-messages chx-msgs" id="chatFlowMsgs">${chatFlow.bubbles.map(b => `<div class="bubble ${b.sender}"><div class="who">${b.sender === 'staff' ? 'OSS UniServe' : 'You'}</div><div>${escapeHtml(b.text)}</div></div>`).join('')}</div>
      <div class="chx-composer">${openNow ? '' : officeHoursBannerHtml('chat')}${renderChatFlowInput(openNow)}</div>
    </div>`;
  const area = document.getElementById('chatFlowMsgs');
  if (area) area.scrollTop = area.scrollHeight;
  const inp = document.getElementById('cfText');
  if (inp) inp.focus();
}
function renderChatScreen() {
  if (currentPublicChatId) {
    const c = loadDB().chats.find(x => x.id === currentPublicChatId);
    if (c) { renderPublicChatThread(c); return; }
    currentPublicChatId = null; persistSession();
  }
  if (!chatFlow) initChatFlow(); else if (chatFlow.step === 'identity') renderChatIdentity(); else renderChatFlowScreen();
}
function renderBubbles(c) {
  if (!c.messages.length) return `<div class="muted" style="font-size:.8rem; padding:10px;">No messages yet.</div>`;
  const intro = `<div class="bubble staff"><div class="who">OSS</div><div>Hi ${escapeHtml((c.visitorName || 'there').split(' ')[0])}! What would you like to ask or report to OSS?</div></div>`;
  const codeReply = c.chatCodeEmailed ? `<div class="bubble staff"><div class="who">Automatic message</div><div>Your chat code will be emailed to you. Save it and keep it private. Please wait for an OSS reply; you can use the code to return later.</div></div>` : '';
  return intro + c.messages.map((m,i) => `<div class="bubble ${m.sender}"><div class="who">${m.sender === 'staff' ? 'OSS Staff' : 'Visitor'}</div><div>${escapeHtml(m.text)}</div>${m.attachments && m.attachments.length ? `<div class="attach-list">${m.attachments.map(attachChip).join('')}</div>` : ''}<div class="ts">${fmtDateTime(m.ts)}</div></div>${i===0 ? codeReply : ''}`).join('');
}
function renderPublicChatThread(c) {
  const db = loadDB(), fresh = db.chats.find(x => x.id === c.id);
  if (fresh) { fresh.visitorUnread = 0; saveDB(db); c = fresh; }
  renderVisitorSidebar();
  const openNow = isOfficeHours();
  document.getElementById('visitorContent').innerHTML = `
    <div class="chx-window" data-chat-status="${c.status}">
      <header class="chx-win-head">
        <div class="chx-win-who"><span class="chx-avatar">${icon('chat', 20)}</span><div><h3>Your conversation</h3><div class="chx-win-code">${escapeHtml(c.email || c.visitorName || '')}</div></div></div>
        <div class="chx-win-actions">${statusPill(c.status)}<button class="btn btn-ghost btn-sm" onclick="currentPublicChatId=null; persistSession(); renderChatScreen(); renderVisitorSidebar();">New conversation</button></div>
      </header>
      <div class="chat-messages chx-msgs" id="chatMsgArea">${renderBubbles(c)}</div>
      ${c.status === 'Open' ? `<div class="chx-composer">${openNow ? '' : officeHoursBannerHtml('chat')}
        <div class="chx-composer-row">
          <label class="chx-attach" for="chReplyFiles" title="Attach files"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m21 11-8.4 8.4a5.5 5.5 0 0 1-7.8-7.8l8.4-8.4a3.5 3.5 0 0 1 5 5l-8.5 8.5a1.5 1.5 0 0 1-2.1-2.1l7.8-7.8"/></svg><span class="chx-attach-count" id="chAttachCount"></span></label>
          <input id="chReplyFiles" type="file" multiple hidden onchange="var n=this.files.length; var b=document.getElementById('chAttachCount'); b.textContent=n; b.classList.toggle('on', n>0)">
          <textarea id="chReply" rows="1" placeholder="Type a message..." onkeydown="if(event.key==='Enter' &amp;&amp; !event.shiftKey){event.preventDefault(); sendVisitorMessage('${c.id}');}"></textarea>
          <button type="button" class="chx-send" id="chReplyBtn" aria-label="Send message" title="Send message" ${openNow ? '' : 'disabled'} onclick="sendVisitorMessage('${c.id}')"><svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 4l16 8-16 8 3-8-3-8zm3 8h13"/></svg></button>
        </div></div>` : `<p class="chx-closed">This conversation has been closed by OSS staff.</p>`}
    </div>
    `;
  const area = document.getElementById('chatMsgArea');
  if (area) area.scrollTop = area.scrollHeight;
  startChatPolling(c.id);
}
function startChatPolling(chatId) {
  stopChatPolling();
  chatPollTimer = setInterval(() => { if (!window.UniServeRealtime?.connected && visitorView === 'chat' && currentPublicChatId === chatId) refreshChatIfNeeded(chatId); }, 4000);
}
function stopChatPolling() { if (chatPollTimer) { clearInterval(chatPollTimer); chatPollTimer = null; } }


['input', 'change'].forEach(evt => document.addEventListener(evt, e => {
  const f = e.target.closest && e.target.closest('.field.has-error');
  if (f) f.classList.remove('has-error');
}));

function visitorFormError(message,id) {
  const error=document.getElementById(id||'visitorLookupError');
  if(error){error.textContent=message;error.hidden=false;const field=error.closest('.field');field?.classList.add('has-error');field?.querySelector('input')?.setAttribute('aria-invalid','true');}else toast(escapeHtml(message),'err');
}
function clearHistoryCodeError(input){
  input.value=input.value.replace(/[^0-9]/g,'');input.removeAttribute('aria-invalid');input.closest('.field')?.classList.remove('has-error');
  const error=document.getElementById('historyInlineError');if(error){error.hidden=true;error.textContent='';}
}
async function openHistoryVisit(ref, queueId='', appointmentId='') {
  window.historyVisitOpen=true;updateVisitorBackButton();
  const db=loadDB(),queue=(queueId&&db.queues.find(q=>q.id===queueId))||db.queues.find(q=>q.visitId===ref),appt=(appointmentId&&db.appointments.find(a=>a.id===appointmentId))||db.appointments.find(a=>(a.visitId||a.requestReference||a.code)===ref);
  if(queue){myActiveQueueId=queue.id;visitorView='checkvisit';persistSession();renderVisitorSidebar();renderQueueTicket();}
  else if(appt)showPassModalReadonly(appt,true);
  else {
    try {
      const result=await UniServeUX.request('/visits/'+encodeURIComponent(queueId||ref));
      if(!result.queue)throw new Error('This visit is no longer available.');
      const updated=loadDB();updated.queues=updated.queues.filter(q=>q.id!==result.queue.id).concat(result.queue);saveDB(updated);
      myActiveQueueId=result.queue.id;visitorView='checkvisit';persistSession();renderVisitorSidebar();renderQueueTicket();
    } catch(error) { toast(escapeHtml(error.message||'Could not open this visit.'),'err'); }
  }
}

const initialVisitorParams = new URLSearchParams(location.search);
const initialServiceKey = initialVisitorParams.get('service');
const initialVisitorFlow = initialVisitorParams.get('flow');
const initialFeedbackToken = new URLSearchParams(location.hash.slice(1)).get('feedback_token');
if (initialFeedbackToken) {
  // The bearer token is intentionally carried in the fragment and removed before
  // any API request or page interaction can copy it into a referrer or later URL.
  history.replaceState(null,'',location.pathname+location.search);
  navigateVisitor('checkvisit');
  document.addEventListener('DOMContentLoaded',()=>openFeedbackFromEmailLink(initialFeedbackToken),{once:true});
} else if (initialServiceKey) {
  navigateVisitor('documents',initialServiceKey);
} else if (initialVisitorFlow && Object.prototype.hasOwnProperty.call(VISITOR_TITLES, initialVisitorFlow)) {
  navigateVisitor(initialVisitorFlow);
} else if (sessionStorage.getItem('oss_activeAppointmentId')) {
  visitorView = 'checkvisit';
  setVisitorHubState(false);
  document.getElementById('visitorContent').innerHTML = '<div class="visitor-page-wrap">'+UniServeUX.loadingStatus('Loading your visit status')+'</div>';
  const navigation = visitorNavigationVersion;
  document.addEventListener('DOMContentLoaded', () => {
    if (visitorNavigationVersion === navigation && !visitorHubOpen && sessionStorage.getItem('oss_activeAppointmentId')) refreshAppointmentPass();
  }, {once:true});
} else {
  showVisitorHub();
}

window.addEventListener('office-calendar-change', () => { renderHubOfficeNotice(); if (!isOfficeHours()) renderClosedScreen(); else checkPortalHours(); });

function disabilityPriorityHtml(prefix) { return '<div class="field disability-priority"><label for="'+prefix+'PWD"><input type="checkbox" id="'+prefix+'PWD"> Person with disability (PWD)</label></div>'; }
