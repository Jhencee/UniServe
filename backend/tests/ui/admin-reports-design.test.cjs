const test=require('node:test');
const assert=require('node:assert/strict');
const fs=require('node:fs');
const path=require('node:path');

const css=fs.readFileSync(path.resolve(__dirname,'../../../Admin/admin.css'),'utf8');
test('Admin report surfaces use shared card, control, and table styling',()=>{
 assert.match(css,/\.reports-page-heading h2\s*\{[^}]*font-size:1rem;[^}]*font-weight:600/s);
 assert.match(css,/\.reports-toolbar-row \.report-type-select\s*\{[^}]*height:40px;[^}]*border-radius:var\(--radius-sm\)/s);
 assert.match(css,/\.reports-overview \.reports-columns > \.card\s*\{[^}]*border:1px solid var\(--border\);[^}]*background:var\(--surface\);[^}]*box-shadow:var\(--shadow\)/s);
 assert.match(css,/\.reports-native-section\s*\{[^}]*border:1px solid var\(--border\);[^}]*border-radius:var\(--radius\);[^}]*background:var\(--surface\)/s);
 assert.match(css,/\.system-report-grid \.table-wrap\s*\{[^}]*overflow-x:auto/s);
 assert.match(css,/\.reports-page \.reports-native-section tbody tr:hover|\.reports-page \.service-report-table tbody tr:hover/);
});

test('Reports controls and dense tables adapt at tablet and mobile widths',()=>{
 assert.match(css,/@media\(max-width:800px\)\s*\{[^}]*reports-overview \.reports-columns[^}]*grid-template-columns:minmax\(0,1fr\)/s);
 assert.ok(css.includes('body #content .reports-toolbar-row .report-type-select-container { grid-column:1/-1;'));
 assert.ok(css.includes('@media(max-width:700px)'));
 assert.ok(css.includes('@media(max-width:420px)'));
 assert.ok(css.includes('body #content .reports-toolbar-actions { display:grid; grid-column:1; grid-template-columns:1fr; gap:8px; }'));
});
