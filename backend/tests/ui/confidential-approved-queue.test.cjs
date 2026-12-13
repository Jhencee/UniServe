const test=require('node:test'),assert=require('node:assert/strict'),fs=require('node:fs'),path=require('node:path');
const source=fs.readFileSync(path.resolve(__dirname,'../../../Admin/confidential-access.js'),'utf8');

test('retired approved-request queue and appointment unlock entry points are absent',()=>{
 assert.doesNotMatch(source,/window\.openRequestRecord\s*=/);
 assert.doesNotMatch(source,/window\.requireConfUnlock\s*=/);
 assert.match(source,/window\.openConfidentialFilePicker\s*=/);
});

test('current confidential access UI routes file requests through the file permission API',()=>{
 assert.match(source,/fileApi\('\/files\?/);
 assert.match(source,/fileApi\('\/file-requests/);
 assert.doesNotMatch(source,/\/cases\/[^'"`]*\/unlock/);
});
