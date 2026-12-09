const test=require('node:test'),assert=require('node:assert/strict'),fs=require('node:fs'),vm=require('node:vm'),path=require('node:path');
test('landing search filters by service name only',()=>{
 const source=fs.readFileSync(path.resolve(__dirname,'../../../Landing/landing.js'),'utf8');const start=source.indexOf('let servicesPreviewExpanded'),end=source.indexOf('\nconst STARS',start);
 const grid={innerHTML:''},input={value:''},toggle={hidden:false,innerHTML:'',setAttribute(){}};
 const services=[{key:'id',label:'Student ID-Related Requests',desc:'Identification card',requirements:['Photograph'],appointmentRequirements:['Signed enrollment form']},{key:'moral',label:'Good Moral Character',desc:'Certification',walkinRequirements:['Proof of payment']},{key:'other',label:'Other',desc:'Miscellaneous'}];
 const c={document:{getElementById:id=>({svcPreviewGrid:grid,svcFilter:input,svcPreviewToggle:toggle}[id])},loadDB:()=>({services}),escapeHtml:s=>String(s).replace(/&/g,'&amp;').replace(/</g,'&lt;'),icon:()=>'',encodeURIComponent};vm.createContext(c);vm.runInContext(source.slice(start,end),c);
 input.value='student id';c.renderServicesPreview();assert.match(grid.innerHTML,/Student ID-Related Requests/);assert.doesNotMatch(grid.innerHTML,/Good Moral/);
 input.value='SIGNED enrollment';c.renderServicesPreview();assert.match(grid.innerHTML,/No service matches/);
 input.value='proof of payment';c.renderServicesPreview();assert.match(grid.innerHTML,/No service matches/);
 input.value='certification';c.renderServicesPreview();assert.match(grid.innerHTML,/No service matches/);
 input.value='unrelated';c.renderServicesPreview();assert.match(grid.innerHTML,/No service matches/);
});
