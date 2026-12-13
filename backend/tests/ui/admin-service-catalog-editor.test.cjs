const test=require('node:test'),assert=require('node:assert/strict'),fs=require('node:fs'),vm=require('node:vm'),path=require('node:path');
// Contexts get browser defaults they lack (real UniServeUX, window, document queries); test values win.
const {realUniServeUX,prepareContext}=require('./support/ux.cjs');
const root=path.resolve(__dirname,'../../..'),admin=fs.readFileSync(path.join(root,'Admin/admin.js'),'utf8'),sharedCss=fs.readFileSync(path.join(root,'shared/ui-components.css'),'utf8'),visitor=fs.readFileSync(path.join(root,'User/user.js'),'utf8');

test('Admin Service Catalog keeps the horizontal searchable list and transaction counts',()=>{
 const source=admin.slice(admin.indexOf('function renderSvcManageGrid()'),admin.indexOf('async function handleTemplateFiles('));
 const grid={innerHTML:''},db={services:[{key:'walkin',label:'Walk-in Service',desc:'Counter service',icon:'home'},{key:'appt',label:'Appointment Service',desc:'Scheduled service',icon:'calendar'}],transactions:[{service:'walkin'}]};
 const context={loadDB:()=>db,document:{getElementById:()=>grid},escapeHtml:value=>String(value).replace(/[&<>"']/g,char=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[char])),icon:name=>`<svg data-icon="${name}"></svg>`,countTxnForService:(data,key)=>data.transactions.filter(item=>item.service===key).length};
 vm.createContext(prepareContext(context));vm.runInContext('let svcManageSearch="";'+source+';renderSvcManageGrid();',context);
 assert.match(grid.innerHTML,/svc-manage-row/);assert.match(grid.innerHTML,/1 transaction</);assert.match(grid.innerHTML,/0 transactions/);assert.doesNotMatch(grid.innerHTML,/Walk-in:|downloadable form\(s\)|filled-out example/);
 vm.runInContext('svcManageSearch="scheduled";renderSvcManageGrid()',context);assert.match(grid.innerHTML,/Appointment Service/);assert.doesNotMatch(grid.innerHTML,/Walk-in Service/);
 assert.match(admin,/service-catalog-toolbar/);assert.match(admin,/id="svcManageSearch"/);assert.match(admin,/svc-manage-actions/);
});

test('service editor attachment actions use upload and trash icons with shared borderless controls',()=>{
 assert.ok(admin.includes("${icon('upload',15)} Add files"));
 assert.ok(admin.includes("${icon('trash', 15)}</button>"));
 assert.ok(visitor.includes("class=\"service-file-remove attach-remove\" aria-label=\"Remove ${escapeHtml(file.name)}\" onclick=\"removeScheduleFile(${i})\">${icon('trash',15)}"));
 assert.ok(visitor.includes("class=\"service-file-add appointment-upload-button\" data-index=\"${index}\" aria-label=\"Add file for ${escapeHtml(requirement)}\""));
 assert.match(sharedCss,/\.service-file-add\s*\{[^}]*border:0;[^}]*background:transparent;[^}]*color:var\(--accent\);[^}]*box-shadow:none/s);
 assert.match(sharedCss,/\.service-file-remove\s*\{[^}]*border:0;[^}]*background:transparent/s);
});
