const test=require('node:test'),assert=require('node:assert/strict'),vm=require('node:vm'),fs=require('node:fs'),path=require('node:path');

test('Admin report exports a readable workbook with the report letterhead',async()=>{
 const source=fs.readFileSync(path.resolve(__dirname,'../../../Admin/admin.js'),'utf8');let result;
 const table={caption:{textContent:'Summary'},rows:[{cells:[{textContent:'Metric'},{textContent:'Value'}]},{cells:[{textContent:'Transactions logged'},{textContent:'10'}]}]};
 const elements={reportSheet:{querySelectorAll:()=>[table]},repTitle:{textContent:'Weekly Transaction Report'},repPeriodLbl:{textContent:'Period: November 30 to December 6'},repGenLbl:{textContent:'Generated: December 4'}};
 const c={reportOutputActive:true,buildReport(){},loadDB:()=>({}),document:{getElementById:id=>elements[id]},reportPeriod:'Weekly',today:()=> '2026-12-04',currentUser:{},SpreadsheetExport:{download:async(filename,rows,widths,options)=>result={filename,rows,widths,options}},logActivity(){},saveDB(){},toast(){}};
 vm.createContext(c);vm.runInContext(source.slice(source.indexOf('async function downloadReportExcel()'),source.indexOf('function renderProfile()')),c);await c.downloadReportExcel();
 assert.ok(result.filename.endsWith('.xlsx'));assert.equal(result.options.sheetName,'Transaction Summary');
 assert.deepEqual(Array.from(result.options.mergeRows),[5,6]);assert.equal(result.options.fitRows,true);assert.equal(result.options.fitPage,true);
 assert.equal(result.rows[5][0],'Period: November 30 to December 6');assert.equal(result.rows[6][0],'Generated: December 4');
 assert.equal(result.options.logoUrl,'../shared/pup.jpg');assert.equal(result.options.secondLogoUrl,'../shared/pilipinas.png');
 assert.equal(result.rows[10][0],'Transactions logged');
});
