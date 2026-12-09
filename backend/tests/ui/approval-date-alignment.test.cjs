const test=require('node:test'),assert=require('node:assert/strict'),fs=require('node:fs'),path=require('node:path');
const admin=fs.readFileSync(path.resolve(__dirname,'../../../Admin/admin.js'),'utf8');
const css=fs.readFileSync(path.resolve(__dirname,'../../../Admin/admin.css'),'utf8');
const scheduleCss=fs.readFileSync(path.resolve(__dirname,'../../../Admin/schedule-details.css'),'utf8');
test('approval date precedes Approve Requests in the natural header control group',()=>{
 const start=admin.indexOf('<div class="scheduled-approval-controls">',admin.indexOf('function renderAppointments'));
 const date=admin.indexOf('class="approval-date-control"',start),button=admin.indexOf('class="btn btn-primary btn-sm scheduled-approve-button"',start),nextSection=admin.indexOf('<div id="visitorSchedule"',start);
 assert.ok(start>=0&&date>start&&button>date&&nextSection>button);
 assert.match(css,/\.scheduled-approval-controls\s*\{[^}]*display:\s*flex[^}]*margin-left:\s*auto/s);
 assert.match(css,/@media\s*\(max-width:\s*480px\)[\s\S]*?\.scheduled-visits-head\s*\{[^}]*flex-direction:\s*column/s);
});
test('approval controls use the responsive header layout without obsolete positional alignment rules',()=>{
 assert.doesNotMatch(css,/\.scheduled-visits-head\.approval-aligned/);
 assert.doesNotMatch(scheduleCss,/\.scheduled-visits-head\.approval-aligned/);
});
