const test=require('node:test'),assert=require('node:assert/strict'),fs=require('node:fs'),path=require('node:path'),vm=require('node:vm');
// Contexts get browser defaults they lack (real UniServeUX, window, document queries); test values win.
const {realUniServeUX,prepareContext}=require('./support/ux.cjs');
const admin=fs.readFileSync(path.resolve(__dirname,'../../../Admin/admin.js'),'utf8');
const assignments=fs.readFileSync(path.resolve(__dirname,'../../../Admin/personnel-assignments.js'),'utf8');
// The real shared timing helper, so the plain processing-status markup is checked as rendered.
const realArtaTiming=(()=>{const w={};vm.runInNewContext(fs.readFileSync(path.resolve(__dirname,'../../../shared/arta-timing.js'),'utf8'),{window:w});return w.ArtaTiming;})();

test('transaction section tabs toggle panels and keep accessible selection state',()=>{
 const buttons=['all','assignments'].map(tab=>({id:'txn-tab-'+tab,classList:{toggle(name,on){this[name]=on;}},setAttribute(name,value){this[name]=value;},click(){c.setTxnPrimaryTab(tab);},focus(){this.focused=true;}})),panels={all:{},assignments:{}};
 const c={txnPrimaryTab:'all',document:{querySelectorAll:()=>buttons,getElementById:id=>panels[id==='txn-panel-all'?'all':'assignments']},renderStaffAssignments(){}};
 vm.createContext(prepareContext(c));vm.runInContext(admin.slice(admin.indexOf('function setTxnPrimaryTab('),admin.indexOf('function setTxnService(')),c);
 c.setTxnPrimaryTab('assignments');assert.equal(panels.all.hidden,true);assert.equal(panels.assignments.hidden,false);assert.equal(buttons[1]['aria-selected'],'true');
 c.setTxnPrimaryTab('all');assert.equal(panels.all.hidden,false);assert.equal(panels.assignments.hidden,true);
 let prevented=false;c.txnPrimaryTabKeydown({key:'ArrowRight',target:buttons[0],preventDefault(){prevented=true;}});assert.equal(prevented,true);assert.equal(panels.assignments.hidden,false);assert.equal(buttons[1].focused,true);
});

test('assignment filters, search, Processing Status pill, and pagination work independently',()=>{
 const body={innerHTML:''},pagination={innerHTML:''},search={value:''},counts={all:{},mine:{},unassigned:{}};
 const c={currentUser:{id:'admin-1'},assignmentFilter:'all',assignmentPage:1,assignmentSearchValue:'',assignmentServiceFilter:'',assignmentArtaFilter:'all',ASSIGNMENT_PAGE_SIZE:10,artaFilter:'all',ArtaTiming:{...realArtaTiming,label:s=>s,duration:()=> '1h'},escapeHtml:String,icon:(name,size)=>`<svg data-icon="${name}" width="${size}"></svg>`,artaItem:()=>({state:'within_deadline'}),document:{getElementById:id=>({staffAssignmentRows:body,staffAssignmentPagination:pagination,assignmentSearch:search})[id]||null,querySelector:s=>{const m=s.match(/data-assignment-count="(.*?)"/);return m?counts[m[1]]:null;},querySelectorAll:()=>[]}};
 vm.createContext(prepareContext(c));vm.runInContext(assignments,c);
 vm.runInContext("staffAssignments=Array.from({length:13},(_,i)=>({kind:'appointment',id:'a'+i,reference:'APT-'+i,service:'Service',source:'Appointment',assignedId:i<4?'admin-1':i<8?'admin-2':null,assignedName:i<4?'Current Admin':i<8?'Other Admin':null,revision:3}))",c);
 vm.runInContext("artaMonitor={transactions:staffAssignments.map(t=>({kind:t.kind,id:t.id,state:'within_deadline'})),notifications:[]}",c);
 assert.equal(c.assignmentArtaCell({state:'unavailable'}),'<span class="muted assignment-processing-unavailable">Unavailable</span>');assert.equal(c.assignmentArtaCell(null),'<span class="muted assignment-processing-unavailable">Unavailable</span>');assert.match(c.assignmentArtaCell({state:'overdue',timing:{overdueWorkingSeconds:3600}}),/status-text is-danger/);
 c.renderStaffAssignmentTable();assert.equal((body.innerHTML.match(/<tr>/g)||[]).length,10);assert.ok(pagination.innerHTML.includes('10 of 13'));assert.match(body.innerHTML,/status-text is-ok/);assert.equal(counts.all.textContent,'13');
 c.changeAssignmentPage(2);assert.equal((body.innerHTML.match(/<tr>/g)||[]).length,3);assert.ok(pagination.innerHTML.includes('13 of 13'));
 c.setAssignmentFilter('mine');assert.equal((body.innerHTML.match(/<tr>/g)||[]).length,4);assert.doesNotMatch(body.innerHTML,/Other Admin/);
 c.setAssignmentFilter('unassigned');assert.equal((body.innerHTML.match(/<tr>/g)||[]).length,5);assert.match(body.innerHTML,/acceptStaffAssignmentAt/);
 search.value='APT-12';c.renderStaffAssignmentTable();assert.equal((body.innerHTML.match(/<tr>/g)||[]).length,1);
});

test('Accept keeps using the existing assignment endpoint and revision payload',async()=>{
 const calls=[],c={SharedAppointments:{request:async(...args)=>{calls.push(args);return{};}},closeModal(){},refreshStaffAssignments:async()=>{},toast(){},escapeHtml:String,document:{getElementById:()=>null}};
 vm.createContext(prepareContext(c));vm.runInContext(assignments,c);c.refreshStaffAssignments=async()=>{};await c.acceptStaffAssignment('appointment','APT-7',4);
 assert.equal(JSON.stringify(calls),JSON.stringify([['/personnel-assignments/appointment/APT-7','POST',{revision:4}]]));
});

test('Active Assignments combines service and processing filters and includes transaction records',()=>{
 const search={value:''},c={currentUser:{id:'admin-1'},assignmentFilter:'all',assignmentSearchValue:'',assignmentServiceFilter:'Service A',assignmentArtaFilter:'overdue',document:{getElementById:id=>id==='assignmentSearch'?search:null}};
 vm.createContext(prepareContext(c));vm.runInContext(assignments,c);
 vm.runInContext("staffAssignments=[{kind:'transaction',id:'tx-1',key:'transaction:tx-1',reference:'TX-1',service:'Service A',transactionStatus:'In Progress'},{kind:'appointment',id:'ap-1',key:'appointment:ap-1',reference:'AP-1',service:'Service B',status:'Requested'},{kind:'queue',id:'q-1',key:'queue:q-1',reference:'Q-1',service:'Service A',status:'Completed'}];artaMonitor={transactions:[{kind:'transaction',id:'tx-1',key:'transaction:tx-1',state:'overdue'},{kind:'appointment',id:'ap-1',key:'appointment:ap-1',state:'within_deadline'},{kind:'queue',id:'q-1',key:'queue:q-1',state:'overdue'}]}",c);
 assert.deepEqual(JSON.parse(JSON.stringify(c.assignmentRowsForFilters().map(({t})=>t.id))),['tx-1']);
 c.setAssignmentArtaFilter('within_deadline');vm.runInContext("assignmentServiceFilter='Service B'",c);assert.equal(vm.runInContext('assignmentArtaFilter',c),'within_deadline');assert.equal(c.artaItem('appointment','ap-1')?.state,'within_deadline');assert.deepEqual(JSON.parse(JSON.stringify(c.assignmentRowsForFilters().map(({t})=>t.id))),['ap-1']);
});

test('All Transactions combines transaction/document status and processing filters',()=>{
 const records=[{id:'t1',requestStatus:'Pending',pickupStatus:'Preparing'},{id:'t2',requestStatus:'Approved',pickupStatus:'Ready'},{id:'t3',requestStatus:'Pending',pickupStatus:null}];
 const c={txnStatusFilter:'transaction:Pending',artaFilter:'overdue',currentUser:{id:'admin-1'},TXN_STATUSES:['Pending','Approved'],txnScope:db=>db.transactions,requestStatusLabel:r=>r.requestStatus,assignmentForTransaction:id=>id==='t1'?{assignedId:'admin-1'}:{assignedId:'admin-2'},artaItem:(kind,id)=>({state:id==='t1'?'overdue':'within_deadline'}),escapeHtml:String,document:{getElementById:()=>({value:''})}};
 vm.createContext(prepareContext(c));vm.runInContext(admin.slice(admin.indexOf('function txnFilteredRows('),admin.indexOf('function setTxnService(')),c);
 assert.deepEqual(JSON.parse(JSON.stringify(c.txnFilteredRows({transactions:records}).map(r=>r.id))),['t1']);
 vm.runInContext("txnStatusFilter='document:ready';artaFilter='all';",c);assert.deepEqual(JSON.parse(JSON.stringify(c.txnFilteredRows({transactions:records}).map(r=>r.id))),['t2']);
 const options=c.transactionStatusOptions({transactions:records});assert.match(options,/optgroup label="Transaction status"/);assert.match(options,/optgroup label="Document status"/);
});

test('All Transactions stages filters until Apply and Reset restores defaults',()=>{
 const el=(value='')=>({value,hidden:false,textContent:'',max:'',min:''}),controls={txnDraftFrom:el(''),txnDraftTo:el(''),txnSvcSelect:el(''),txnStatusSelect:el('all'),txnArtaSelect:el('all'),txnFilterCount:el(),txnFilterPopover:{open:true}};
 const c={RANGES:{txn:{from:'2026-12-01',to:'2026-12-04'}},txnServiceFilter:'Licensing',txnStatusFilter:'transaction:Pending',artaFilter:'overdue',txnPage:4,today:()=> '2026-12-08',document:{getElementById:id=>controls[id]||null,querySelector:()=>controls.txnFilterPopover},renderTxnTable(){this.rendered=(this.rendered||0)+1;c.updateTxnFilterCount();}};
 vm.createContext(prepareContext(c));vm.runInContext(admin.slice(admin.indexOf('function txnAppliedFilterCount('),admin.indexOf('function setTxnService(')),c);
 c.syncTxnFilterDraft();assert.equal(controls.txnDraftFrom.value,'2026-12-01');assert.equal(controls.txnSvcSelect.value,'Licensing');
 controls.txnDraftFrom.value='2026-12-02';controls.txnDraftTo.value='2026-12-08';controls.txnSvcSelect.value='Records';controls.txnStatusSelect.value='document:ready';controls.txnArtaSelect.value='due_today';
 assert.deepEqual(JSON.parse(JSON.stringify(c.RANGES.txn)),{from:'2026-12-01',to:'2026-12-04'});assert.equal(c.txnServiceFilter,'Licensing');
 c.applyTxnFilters();assert.deepEqual(JSON.parse(JSON.stringify(c.RANGES.txn)),{from:'2026-12-02',to:'2026-12-08'});assert.equal(c.txnServiceFilter,'Records');assert.equal(c.txnStatusFilter,'document:ready');assert.equal(c.artaFilter,'due_today');assert.equal(c.txnPage,1);assert.equal(controls.txnFilterPopover.open,false);assert.equal(controls.txnFilterCount.textContent,'4');
 controls.txnFilterPopover.open=true;c.resetTxnFilterDraft();assert.equal(controls.txnDraftFrom.value,'');assert.equal(controls.txnDraftTo.value,'');assert.equal(controls.txnSvcSelect.value,'');assert.equal(controls.txnStatusSelect.value,'all');assert.equal(controls.txnArtaSelect.value,'all');assert.equal(controls.txnFilterCount.textContent,'4');
 c.applyTxnFilters();assert.deepEqual(JSON.parse(JSON.stringify(c.RANGES.txn)),{from:'',to:''});assert.equal(c.txnServiceFilter,undefined);assert.equal(c.txnStatusFilter,'all');assert.equal(c.artaFilter,'all');assert.equal(controls.txnFilterCount.hidden,true);
});

test('Active Assignments stages service and Processing Status filters until Apply',()=>{
 const el=(value='')=>({value,hidden:false,textContent:''}),controls={assignmentServiceFilter:el(''),assignmentArtaFilter:el('all'),assignmentFilterCount:el(),assignmentFilterPopover:{open:true}};
 const c={assignmentServiceFilter:'Service A',assignmentArtaFilter:'overdue',assignmentPage:3,document:{getElementById:id=>controls[id]||null,querySelector:()=>controls.assignmentFilterPopover},renderStaffAssignmentTable(){this.rendered=(this.rendered||0)+1;c.updateAssignmentFilterCount();}};
 vm.createContext(prepareContext(c));vm.runInContext(assignments.slice(assignments.indexOf('function assignmentAppliedFilterCount('),assignments.indexOf('function assignmentRowsForFilters(')),c);
 c.syncAssignmentFilterDraft();assert.equal(controls.assignmentServiceFilter.value,'Service A');assert.equal(controls.assignmentArtaFilter.value,'overdue');
 controls.assignmentServiceFilter.value='Service B';controls.assignmentArtaFilter.value='due_today';assert.equal(c.assignmentServiceFilter,'Service A');assert.equal(c.assignmentArtaFilter,'overdue');
 c.applyAssignmentFilters();assert.equal(c.assignmentServiceFilter,'Service B');assert.equal(c.assignmentArtaFilter,'due_today');assert.equal(c.assignmentPage,1);assert.equal(controls.assignmentFilterPopover.open,false);assert.equal(controls.assignmentFilterCount.textContent,'2');
 controls.assignmentFilterPopover.open=true;c.resetAssignmentFilterDraft();assert.equal(controls.assignmentServiceFilter.value,'');assert.equal(controls.assignmentArtaFilter.value,'all');assert.equal(controls.assignmentFilterCount.textContent,'2');c.applyAssignmentFilters();assert.equal(c.assignmentServiceFilter,'');assert.equal(c.assignmentArtaFilter,'all');assert.equal(controls.assignmentFilterCount.hidden,true);
});

test('notification destinations activate the matching transaction section before opening existing details',async()=>{
 const calls=[],fields={txnSearch:{value:'old'},apptSearch:{value:'old'}},db={transactions:[{id:'TX-42',code:'C-42',visitId:'V-42'}],appointments:[{id:'APT-7',visitId:'V-7'}]};
 const c={state_view:'notifications',txnPage:4,navigate:async key=>{calls.push(['navigate',key]);c.state_view=key;},setTxnPrimaryTab:tab=>calls.push(['tab',tab]),resetStaffTableFilters:kind=>calls.push(['reset',kind]),loadDB:()=>db,isTxnLocked:()=>false,document:{getElementById:id=>fields[id]||null},renderTxnTable:()=>calls.push(['search',fields.txnSearch.value]),renderApptTable:()=>calls.push(['search',fields.apptSearch.value]),toast:message=>calls.push(['toast',message]),openTxnDetail:id=>calls.push(['transaction',id]),openApptDetail:(id,edit)=>calls.push(['appointment',id,edit]),openAppointmentFollowUps:id=>calls.push(['followups',id]),openQueueVisitDetail:id=>calls.push(['queue',id])};
 vm.createContext(prepareContext(c));vm.runInContext(admin.slice(admin.indexOf('async function openTransactionTabFromNotification('),admin.indexOf('function setTxnService(')),c);
 await c.openTransactionFromNotification('TX-42');await c.openAssignmentFromNotification('appointment','APT-7');await c.openAssignmentFromNotification('queue','Q-9');
 assert.deepEqual(calls.splice(0),[['navigate','transactions'],['reset','txn'],['tab','all'],['search','V-42'],['transaction','TX-42'],['tab','assignments'],['appointment','APT-7',true],['tab','assignments'],['queue','Q-9']]);
 await c.openAppointmentFromNotification('APT-7');await c.openAppointmentFromNotification('APT-7',{followUps:true});await c.openTransactionFromNotification('gone');
 assert.deepEqual(calls,[['navigate','appointments'],['reset','appt'],['search','V-7'],['appointment','APT-7',true],['navigate','appointments'],['reset','appt'],['search','V-7'],['followups','APT-7'],['navigate','transactions'],['reset','txn'],['tab','all'],['toast','This transaction is no longer available.']]);
});

test('report generation remains connected and assignment controls have mobile styling',()=>{
 assert.match(admin,/if \(!reportOutputActive\) return authorizedReportOutput\(\{kind:serviceKey\?'service':'combined',serviceKey:serviceKey\|\|null,includeConf:!!includeConf\},\(\)=>printTxnReport\(serviceKey,which,includeConf\)\)/);assert.match(admin,/runAdminReportAction\('print'\)/);assert.match(admin,/<div class="desc">Service history and records\.<\/div>/);assert.match(admin,/icon\('print',14\)\} Print Report/);assert.match(assignments,/Assigned to Me/);
 const confidential=fs.readFileSync(path.resolve(__dirname,'../../../Admin/confidential-access.js'),'utf8');assert.match(confidential,/window\.openConfidentialFilePicker/);assert.match(confidential,/txn-request-access[\s\S]*icon\('lock',14\)\s*\+\s*' Request Access'[\s\S]*insertBefore\(button, actions\.firstChild\)/);assert.doesNotMatch(confidential,/requireConfUnlock|lockConfTxn/);
 const css=fs.readFileSync(path.resolve(__dirname,'../../../Admin/admin.css'),'utf8'),sharedCss=fs.readFileSync(path.resolve(__dirname,'../../../shared/staff-tables.css'),'utf8');assert.match(css,/@media\(max-width:600px\)[\s\S]*\.txn-primary-tabs/);assert.match(sharedCss,/\.staff-filter-panel[^\n]*width:min\(370px,calc\(100vw - 32px\)\)/);assert.match(sharedCss,/@media\(max-width:600px\)[\s\S]*\.staff-filter-panel/);
 assert.match(css,/\.txn-record-card > \.card-head \{[^\n]*padding:12px 26px/);assert.match(css,/\.txn-record-card #txnHeaderActions > \.btn \{[^\n]*height:36px; min-height:36px/);assert.match(css,/@media\(max-width:600px\) \{[\s\S]*\.txn-record-card #txnHeaderActions \{ width:auto/);
 assert.match(admin,/txn-filter-popover[\s\S]*Transaction category[\s\S]*Transaction status[\s\S]*Processing status[\s\S]*Reset[\s\S]*Apply/);const transactionPopover=admin.slice(admin.indexOf('txn-filter-popover'),admin.indexOf('</details>',admin.indexOf('txn-filter-popover')));assert.doesNotMatch(transactionPopover,/date-shortcut|>Today<|All dates/);assert.match(assignments,/assignment-filter-popover[\s\S]*Transaction category[\s\S]*Processing status[\s\S]*Reset[\s\S]*Apply/);
 assert.match(assignments,/<h3>Assigned Transactions<\/h3>/);assert.match(assignments,/txn-owner-tabs assignment-filter-tabs/);assert.match(assignments,/active-assignment-toolbar/);assert.match(assignments,/class="search-box"/);assert.match(assignments,/staff-filter-popover assignment-filter-popover/);assert.match(assignments,/class="muted assignment-processing-unavailable">Unavailable/);
 assert.match(admin,/icon\('sliders',16\)\} Filters/);assert.match(assignments,/icon\('sliders',16\)\} Filters/);assert.doesNotMatch(admin,/icon\('filter',16\)/);assert.doesNotMatch(assignments,/icon\('filter',16\)/);
 assert.match(css,/\.txn-filter-row-primary \.search-box,.active-assignment-toolbar \.search-box \{ flex:1 1 0%; width:auto; max-width:none; min-width:0;/);assert.match(sharedCss,/\.staff-filter-trigger \{[^\n]*height:40px; min-height:40px/);assert.match(css,/\.txn-filter-row-primary \.search-box input,.active-assignment-toolbar \.search-box input \{[^\n]*height:40px; min-height:40px/);assert.match(css,/\.txn-filter-row-primary,.active-assignment-toolbar \{[^\n]*background:var\(--surface-2\)/);
});
