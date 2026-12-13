(function (root) {
  let servicePreviewRevision = 0;
  const columns = ['No.', 'Requestor', 'Date of Request', 'Date of Request Acted Upon', 'Processing Time (Provisional)'];
  // One explanation for the screen, print and Excel outputs.
  const FOOTNOTE = 'Date of Request Acted Upon is the earliest recorded request action on or after the date of request: a request-status change to an action status, a recorded service fulfillment, or a recorded acted-upon date. Visit or queue completion alone is not treated as an action. Processing Time (Provisional) is the number of calendar days from the date of request to that action date, in Philippine time. It is a provisional reporting figure only: it is not the official ARTA processing time, applies no working-day rules or approved OSS policy, and is not used for ARTA monitoring or deadlines. — means no recorded value is available.';
  const escape = value => String(value ?? '').replace(/[&<>"']/g, char => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[char]));
  const instant = value => { if (!value) return null; const date = new Date(value); return Number.isFinite(date.getTime()) ? date : null; };
  const dateKey = value => {
    const date = instant(value); if (!date) return null;
    const parts = new Intl.DateTimeFormat('en-CA', { timeZone: 'Asia/Manila', year: 'numeric', month: '2-digit', day: '2-digit' }).formatToParts(date);
    return ['year', 'month', 'day'].map(type => parts.find(part => part.type === type).value).join('-');
  };
  const displayDate = value => { const date = instant(value); return date ? new Intl.DateTimeFormat('en-PH', { timeZone: 'Asia/Manila', dateStyle: 'medium' }).format(date) : '—'; };
  const displayDateTime = value => { const date = instant(value); return date ? new Intl.DateTimeFormat('en-PH', { timeZone: 'Asia/Manila', dateStyle: 'medium', timeStyle: 'short' }).format(date) : 'Unavailable'; };
  const actionStatuses = new Set(['Under Review','Awaiting Compliance','Awaiting Requirements','In Progress','Approved','Declined','Disapproved','For Release','Ready for Release','Completed','Released']);
  function actedUpon(record) {
    const received = instant(record.receivedAt), candidates = [];
    if (Array.isArray(record.requestStatusHistory)) for (const event of record.requestStatusHistory) {
      const at = instant(event?.at); if (actionStatuses.has(event?.to) && at && (!received || at >= received)) candidates.push(at);
    }
    for (const value of [record.actedUponAt, record.serviceFulfilledAt]) {
      const at = instant(value); if (at && (!received || at >= received)) candidates.push(at);
    }
    candidates.sort((a, b) => a - b);
    return candidates[0] || null;
  }
  // Provisional calendar-day count for this report only: Manila calendar date of the action
  // minus Manila calendar date of the request. Not ARTA processing time; no working-day rules.
  // ARTA monitoring and deadlines are computed on the server and never read this value.
  const calendarDays = (from, to) => {
    const a = dateKey(from), b = dateKey(to); if (!a || !b) return null;
    const utc = key => { const [y, m, d] = key.split('-').map(Number); return Date.UTC(y, m - 1, d); };
    const days = Math.round((utc(b) - utc(a)) / 86400000);
    return days >= 0 ? days : null;
  };
  const processingTime = (receivedAt, actedUponAt) => {
    const days = calendarDays(receivedAt, actedUponAt);
    return days === null ? '—' : `${days} calendar day${days === 1 ? '' : 's'}`;
  };
  function build(records, filters) {
    const unique = new Map();
    for (const record of records || []) {
      if (!record || record.restricted && record.name !== 'Restricted record') continue;
      const key = record.assignmentKey || record.transactionId || (record.queueId ? `queue:${record.queueId}` : '') || (record.appointmentId ? `appointment:${record.appointmentId}` : '') || record.id || record.code;
      if (!key) continue;
      const existing = unique.get(key), received = instant(record.receivedAt)?.getTime() ?? Infinity, existingReceived = instant(existing?.receivedAt)?.getTime() ?? Infinity;
      if (!existing || received < existingReceived) unique.set(key, { ...record, actedUponAt: record.actedUponAt || existing?.actedUponAt, requestStatusHistory: [...(existing?.requestStatusHistory || []), ...(record.requestStatusHistory || [])], serviceFulfilledAt: record.serviceFulfilledAt || existing?.serviceFulfilledAt });
      else {
        existing.requestStatusHistory = [...(existing.requestStatusHistory || []), ...(record.requestStatusHistory || [])];
        if (!existing.actedUponAt && record.actedUponAt) existing.actedUponAt = record.actedUponAt;
        if (!existing.serviceFulfilledAt && record.serviceFulfilledAt) existing.serviceFulfilledAt = record.serviceFulfilledAt;
      }
    }
    return Array.from(unique.values())
      .filter(record => {
        if (record.service !== filters.serviceKey) return false;
        const day = dateKey(record.receivedAt);
        return !!day && day >= filters.academicYearStart && day <= filters.academicYearEnd && (!filters.from || day >= filters.from) && (!filters.to || day <= filters.to);
      })
      .sort((a, b) => (instant(b.receivedAt)?.getTime() ?? 0) - (instant(a.receivedAt)?.getTime() ?? 0))
      .map(record => {
        const actedUponAt = actedUpon(record);
        return { name: record.name || (record.restricted ? 'Restricted record' : '—'), receivedAt: instant(record.receivedAt) ? record.receivedAt : null, actedUponAt: actedUponAt ? actedUponAt.toISOString() : null, processingTime: processingTime(record.receivedAt, actedUponAt) };
      });
  }
  function table(rows) {
    return `<table class="rpt-table compact-report-table service-report-table"><thead><tr>${columns.map(column => `<th>${escape(column)}</th>`).join('')}</tr></thead><tbody>${rows.length ? rows.map((row, index) => `<tr><td>${index + 1}</td><td>${escape(row.name)}</td><td>${escape(displayDate(row.receivedAt))}</td><td>${escape(displayDate(row.actedUponAt))}</td><td>${escape(row.processingTime)}</td></tr>`).join('') : '<tr><td colspan="5">No accessible transactions match the selected filters.</td></tr>'}</tbody></table>`;
  }
  function screenTable(rows, emptyMessage = 'No records match the selected filters.') {
    const emptyRow = emptyMessage ? `<tr class="empty-row"><td colspan="5">${escape(emptyMessage)}</td></tr>` : '';
    return `<div class="table-wrap"><table><thead><tr>${columns.map(column => `<th>${escape(column)}</th>`).join('')}</tr></thead><tbody>${rows.length ? rows.map((row, index) => `<tr><td>${index + 1}</td><td>${escape(row.name)}</td><td>${escape(displayDate(row.receivedAt))}</td><td>${escape(displayDate(row.actedUponAt))}</td><td>${escape(row.processingTime)}</td></tr>`).join('') : emptyRow}</tbody></table></div>`;
  }
  function documentHtml(serviceName, academicYear, rows, signatures = '') {
    return `<div class="compact-office-report service-report-document"><h2>${escape(serviceName.toLocaleUpperCase())}</h2><p>ACADEMIC YEAR ${escape(academicYear)}</p>${table(rows)}<p class="doc-footnote">${escape(FOOTNOTE)}</p>${signatures}</div>`;
  }
  function excelRows(serviceName, academicYear, rows) {
    return [columns, ...rows.map((row, index) => [index + 1, row.name, displayDate(row.receivedAt), displayDate(row.actedUponAt), row.processingTime]), [], [FOOTNOTE]];
  }
  root.ServiceReport = { columns, build, table, screenTable, documentHtml, excelRows, processingTime, dateKey };
  root.openServiceReport = async function () {
    const content = document.getElementById('reportTypeContent'); if (!content) return;
    root.runServiceReportAction = () => toast('Academic-year configuration is unavailable. No report was printed or exported.', 'err');
    const db = loadDB(), services = (db.services || []).filter(service => service?.key && service?.label).slice().sort((a, b) => a.label.localeCompare(b.label));
    const existingDefaults = typeof reportServiceOptions !== 'undefined' ? reportServiceOptions.default : { serviceKey: '', academicYear: '' };
    if (typeof reportServiceOptions !== 'undefined') reportServiceOptions = { services, years: [], default: existingDefaults };
    const renderShell = (body = UniServeUX.loadingStatus('Loading report data')) => {
      content.innerHTML = '<div class="reports-section-head no-print"><div class="reports-section-title"><h3>Service Transaction Report</h3><span class="report-context-range">'+escape(typeof reportRangeText === 'function' ? reportRangeText(reportServiceRange) : 'All dates')+'</span></div>'+reportFilterPopoverHtml()+'</div><section class="service-report-preview" aria-label="Service Transaction Report preview"><div id="serviceReportPreview" aria-live="polite">'+body+'</div></section>';
    };
    renderShell();
    let years = [];
    try { const result = await SharedAppointments.request('/academic-years'); years = result.academicYears || []; }
    catch (error) {
      const message = error.status === 401 ? 'Your session has expired. Sign in again.' : error.status === 403 ? 'You do not have permission to view academic-year configuration.' : 'Academic-year configuration could not be loaded. Please try again later.';
      const target = document.getElementById('serviceReportPreview'); if (target) target.innerHTML = '<div class="err-box" role="alert">'+escape(message)+' <button type="button" class="btn btn-ghost btn-sm" onclick="openServiceReport()">Retry</button></div>'+screenTable([], '');
      return;
    }
    const firstService = services[0], currentYear = years.find(year => year.isCurrent) || null, defaults = { serviceKey: firstService?.key || '', academicYear: currentYear?.id || '' };
    root.serviceReportDefault = defaults;
    const storedDefaults = defaults, applied = typeof reportExtraFilters !== 'undefined' ? reportExtraFilters.service || {} : {};
    const selectedService = services.find(service => service.key === applied.serviceKey) || services.find(service => service.key === root.serviceReportSelection?.serviceKey) || services.find(service => service.key === storedDefaults.serviceKey) || firstService;
    const savedYearId = applied.academicYear || root.serviceReportSelection?.academicYear || storedDefaults.academicYear;
    const selectedYear = years.find(year => year.id === savedYearId) || currentYear;
    const resolvedDefaults = { serviceKey: storedDefaults.serviceKey || firstService?.key || '', academicYear: storedDefaults.academicYear || '' };
    if (typeof reportServiceOptions !== 'undefined') reportServiceOptions = { services, years, default: resolvedDefaults };
    if (typeof reportExtraFilters !== 'undefined' && (!reportExtraFilters.service?.serviceKey || !services.some(service => service.key === reportExtraFilters.service.serviceKey) || !years.some(year => year.id === reportExtraFilters.service.academicYear))) reportExtraFilters.service = { serviceKey: selectedService?.key || '', academicYear: selectedYear?.id || '' };
    const serviceKey = selectedService?.key || '', yearId = selectedYear?.id || '';
    renderShell();
    const filters = () => {
      const selected = typeof reportExtraFilters !== 'undefined' ? reportExtraFilters.service || {} : {};
      const academicYear = years.find(year => year.id === (selected.academicYear || yearId));
      return { serviceKey: selected.serviceKey || serviceKey, academicYearId: academicYear?.id || '', academicYear: academicYear?.label || '', academicYearStart: academicYear?.startDate || '', academicYearEnd: academicYear?.endDate || '', from: reportServiceRange.from || '', to: reportServiceRange.to || '' };
    };
    const getService = value => services.find(service => service.key === value.serviceKey) || selectedService;
    const validate = value => { if (!value.academicYearId) throw Error('Select a configured academic year.'); if (!value.serviceKey) throw Error('Select a service.'); if (value.from && value.to && value.from > value.to) throw Error('The start date must be on or before the end date.'); };
    const snapshot = value => SharedAppointments.request('/report-data', 'POST', { kind: 'service', serviceKey: value.serviceKey, academicYearId: value.academicYearId, from: value.from || null, to: value.to || null, includeConf: false });
    const prepare = async mode => {
      const revision = mode === 'preview' ? ++servicePreviewRevision : 0;
      try {
        const value = filters(), target = document.getElementById('serviceReportPreview');
        if (!services.length || !years.length) {
          if (mode === 'preview' && target) target.innerHTML = '<p class="service-report-empty" role="status">'+(!services.length ? 'No services are available for reporting.' : 'No academic year has been configured.')+'</p>'+screenTable([], '');
          else { const error = new Error(!services.length ? 'No services are available for reporting.' : 'No academic year has been configured.'); error.status = 422; throw error; }
          return;
        }
        if (!value.academicYearId && mode === 'preview' && target) { target.innerHTML = '<p class="service-report-empty" role="status">Select an academic year in Filters. No current academic year is designated.</p>'+screenTable([], ''); return; }
        validate(value);
        const data = await snapshot(value); if (mode === 'preview' && revision !== servicePreviewRevision) return;
        const rows = root.ServiceReport.build(data.transactions, value), service = getService(value), title = 'SERVICE TRANSACTION REPORT';
        const dateRange = !value.from && !value.to ? 'All dates' : `${value.from || 'Start'} to ${value.to || 'Present'}`;
        const generatedAt = displayDateTime(new Date());
        const customDateRange = value.from || value.to ? `<span>Selected date range: ${escape(dateRange)}</span>` : '';
        const html = reportLetterhead() + `<div class="service-report-generated-meta">${customDateRange}<span class="service-report-generated-at">Generated: ${escape(generatedAt)} by ${escape(currentUser.fullName)}</span></div>` + documentHtml(service.label, value.academicYear, rows, reportSignatureBlock());
        if (mode === 'preview') {
          if (target) target.innerHTML = '<section class="reports-native-section"><div class="reports-native-section-head"><h3>'+escape(service.label)+'</h3><p class="desc">Academic year '+escape(value.academicYear)+' · '+escape(dateRange)+' · '+rows.length+' record'+(rows.length === 1 ? '' : 's')+'</p></div>'+screenTable(rows)+'<p class="reports-summary-note">'+escape(FOOTNOTE)+'</p></section>';
          return;
        }
        if (mode === 'print') { printInjected(html, true); return; }
        const slug = String(service.label).normalize('NFKD').replace(/[^a-zA-Z0-9]+/g, '_').replace(/^_|_$/g, '');
        await SpreadsheetExport.download(`OSS_Service_Transaction_Report_${slug}_${value.academicYear.replace(/[^a-zA-Z0-9]+/g, '_')}.xlsx`, [['Republic of the Philippines'], ['Polytechnic University of the Philippines'], ['Office of the Vice President for Campuses'], ['Santa Maria Campus'], [title], [`Reporting period: ${dateRange} · Philippine time`], [`Generated: ${generatedAt} by ${currentUser.fullName}`], [service.label.toLocaleUpperCase()], [`ACADEMIC YEAR ${value.academicYear}`], [], ...excelRows(service.label, value.academicYear, rows), [], ['Prepared by, OSS Admin', currentUser.fullName], ['Noted by, Head, Office of Student Services', ''], [], ['Km. 38, Pulong Buhangin, Santa Maria, Bulacan, 3022'], ['Website: www.pup.edu.ph | Email: stamaria@pup.edu.ph'], ['A Leading Comprehensive Polytechnic University in Asia']], [8, 32, 24, 30, 20], { sheetName: 'Service Transaction', filter: false, headingRows: [0, 1, 4, 7, 8], tableHeaderRows: [10], tableStart: 10, reportLayout: true, fitRows: true, fitPage: true, headerIndent: 10, logoUrl: '../shared/pup.jpg', secondLogoUrl: '../shared/pilipinas.png' });
        toast('Report downloaded.', 'ok');
      } catch (error) {
        const message = error.status === 401 ? 'Your session has expired. Sign in again.' : error.status === 403 ? 'You do not have permission to access these report records.' : error.status === 422 && !years.length ? 'No academic year has been configured.' : error.status === 422 ? 'The selected service, academic year, or date range is no longer available. Review the filters and try again.' : 'The Service Transaction Report could not be loaded. Please try again later.';
        if (mode === 'preview' && revision === servicePreviewRevision) { const target = document.getElementById('serviceReportPreview'); if (target) target.innerHTML = '<p class="err-box" role="alert">'+escape(message)+'</p>'+screenTable([], ''); }
        toast(escape(message), 'err');
      }
    };
    root.runServiceReportAction = prepare;
    root.refreshServiceReportPreview = () => prepare('preview');
    root.serviceReportSelection = { serviceKey: selectedService?.key || '', academicYear: selectedYear?.id || '' };
    await prepare('preview');
  };
})(window);
