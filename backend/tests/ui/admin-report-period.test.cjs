const test=require('node:test'),assert=require('node:assert/strict'),fs=require('node:fs'),vm=require('node:vm'),path=require('node:path');

test('reports default to all dates and custom ranges remain applicable',()=>{
 const source=fs.readFileSync(path.resolve(__dirname,'../../../Admin/admin.js'),'utf8');
 const start=source.indexOf("let reportPeriod = 'Custom';"),end=source.indexOf('function selectAdminReport(',start),periodStart=source.indexOf('function periodStart(',end);
 assert.ok(start>=0&&end>start,'report filter implementation boundaries exist');
 const fields={reportDraftFrom:{value:''},reportDraftTo:{value:''},reportDraftPeriod:{value:'Custom'}};
 class FixedDate extends Date { constructor(...args){super(...(args.length?args:['2026-12-04T12:00:00+08:00']));} }
 const context={Date:FixedDate,today:()=> '2026-12-04',fmtDate:value=>new Date(new Date(value).getTime()+8*3600000).toISOString().slice(0,10),
   document:{getElementById:id=>fields[id]||null,querySelector:()=>null,querySelectorAll:()=>[]},
   escapeHtml:String,toast:()=>{},renderReportOverview(){},renderReports(){}};
 const periodEnd=source.indexOf('\n',periodStart);
 vm.createContext(context);vm.runInContext(source.slice(start,end)+'\n'+source.slice(periodStart,periodEnd),context);
 assert.deepEqual(JSON.parse(JSON.stringify(context.reportBounds())),{from:'',to:''});
 assert.equal(context.reportPeriodLabel(),'All dates');
 context.setReportPeriodDraft('Monthly');
 context.applyReportFilters();
 assert.equal(vm.runInContext('reportPeriod',context),'Monthly');
 assert.deepEqual(JSON.parse(JSON.stringify(context.reportBounds())),{from:'2026-12-01',to:'2026-12-04'});
 fields.reportDraftFrom.value='2026-12-02';fields.reportDraftTo.value='2026-12-04';context.onReportDateDraft();
 assert.equal(fields.reportDraftPeriod.value,'Custom');
 context.applyReportFilters();
 assert.deepEqual(JSON.parse(JSON.stringify(context.reportBounds())),{from:'2026-12-02',to:'2026-12-04'});
 context.resetReportFilterDraft();context.applyReportFilters();
 assert.deepEqual(JSON.parse(JSON.stringify(context.reportBounds())),{from:'',to:''});
});
