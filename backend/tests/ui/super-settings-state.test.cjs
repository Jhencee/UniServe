const test=require('node:test'),assert=require('node:assert/strict'),vm=require('node:vm'),fs=require('node:fs'),path=require('node:path');
test('settings markers track changed sections and clear only after a successful save',()=>{
 const input={type:'text',value:'Office',dataset:{},listeners:{},addEventListener(name,fn){this.listeners[name]=fn;}},classes=new Set(),status={textContent:''};
 const block={dataset:{settingsPane:'general'},querySelectorAll:selector=>selector==='input,textarea,select'?[input]:[],querySelector:selector=>selector==='[data-settings-status]'?status:null,classList:{toggle:(name,on)=>on?classes.add(name):classes.delete(name)}};
 const host={querySelectorAll:selector=>selector==='[data-settings-pane]'?[block]:[],querySelector:selector=>selector.includes('data-settings-pane="general"')?block:null};
 const c={document:{getElementById:id=>id==='superSettings'?host:null,querySelector:selector=>selector.includes('data-settings-pane="general"')?block:null}};
 vm.createContext(c);const source=fs.readFileSync(path.resolve(__dirname,'../../../Super Admin/super-admin.js'),'utf8');
 vm.runInContext(source.slice(source.indexOf('function watchSuperSettings()'),source.indexOf('function renderSettings()')),c);
 c.watchSuperSettings();input.value='Updated office';input.listeners.input();assert.equal(status.textContent,'Unsaved changes');
 input.value='Office';input.listeners.input();assert.equal(status.textContent,'No unsaved changes');
 input.value='Updated office';input.listeners.input();c.markSuperSettingsSaved('general');assert.equal(classes.size,0);assert.equal(status.textContent,'No unsaved changes');
 input.listeners.input();assert.equal(classes.size,0);
});
