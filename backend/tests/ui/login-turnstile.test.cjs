const test=require('node:test'),assert=require('node:assert/strict'),vm=require('node:vm'),fs=require('node:fs'),path=require('node:path');
test('warming up shares the pending configuration request with sign-in',async()=>{
 let finish,requests=0,renders=0;
 const elements={loginTurnstile:{hidden:true},loginTurnstileStatus:{textContent:''},loginTurnstileRetry:{hidden:true}};
 const c={window:{turnstile:{render:()=>{renders++;return 1;}}},AbortSignal,UniServeConfig:{apiBase:'/api'},fetch:()=>{requests++;return new Promise(resolve=>finish=resolve);},document:{getElementById:id=>elements[id],documentElement:{dataset:{}}}};
 vm.createContext(c);vm.runInContext(fs.readFileSync(path.resolve(__dirname,'../../../shared/login-turnstile.js'),'utf8'),c);
 c.window.LoginTurnstile.warmup();const pending=c.window.LoginTurnstile.init();assert.equal(requests,1);finish({ok:true,json:async()=>({enabled:true,siteKey:'public'})});await pending;assert.equal(renders,1);
});
test('Cloudflare starts loading while the configuration request is pending',async()=>{
 let finishConfig,scriptStarted=false;
 const elements={loginTurnstile:{hidden:true},loginTurnstileStatus:{textContent:''},loginTurnstileRetry:{hidden:true}};
 const c={window:{},AbortSignal,UniServeConfig:{apiBase:'/api'},fetch:()=>new Promise(resolve=>finishConfig=resolve),document:{getElementById:id=>elements[id],createElement:()=>({}),head:{appendChild:script=>{scriptStarted=true;c.window.turnstile={render:()=>1};script.onload();}},documentElement:{dataset:{}}}};
 vm.createContext(c);vm.runInContext(fs.readFileSync(path.resolve(__dirname,'../../../shared/login-turnstile.js'),'utf8'),c);
 const pending=c.window.LoginTurnstile.init();assert.equal(scriptStarted,true);finishConfig({ok:true,json:async()=>({enabled:true,siteKey:'public'})});await pending;
 assert.match(elements.loginTurnstileStatus.textContent,/Complete the security check/);
});
test('Turnstile renders automatically after script load',async()=>{
  const elements={loginTurnstile:{hidden:true},loginTurnstileStatus:{textContent:''},loginErr:{textContent:'Complete the security check before signing in.',hidden:false},loginTurnstileStart:{disabled:false,hidden:false}};
  let rendered=0,resets=0;
  const context={window:{},AbortSignal,UniServeConfig:{apiBase:'/api'},fetch:async()=>({ok:true,json:async()=>({enabled:true,siteKey:'public'})}),document:{
    getElementById:id=>elements[id],documentElement:{dataset:{theme:'light'}},createElement:()=>({}),
    head:{appendChild:script=>{context.window.turnstile={ready:()=>assert.fail('ready must not be called for async scripts'),render:(selector,options)=>{rendered++;options.callback('verified-token');return 'widget';},reset:()=>resets++};script.onload();}},
  }};
  vm.createContext(context);vm.runInContext(fs.readFileSync(path.resolve(__dirname,'../../../shared/login-turnstile.js'),'utf8'),context);
  await context.window.LoginTurnstile.init();
  assert.equal(rendered,1);assert.equal(elements.loginTurnstile.hidden,false);
  assert.equal(elements.loginErr.hidden,true);
  assert.equal(await context.window.LoginTurnstile.getToken(),'verified-token');
  assert.equal(rendered,1);context.window.LoginTurnstile.reset();assert.equal(resets,1);
  assert.equal(elements.loginTurnstileStart.disabled,false);
  assert.equal(elements.loginTurnstileStart.hidden,false);
});
test('security check shows progress and can retry a failed configuration request',async()=>{
 const elements={loginTurnstile:{hidden:true},loginTurnstileStatus:{textContent:''},loginTurnstileRetry:{hidden:true}};let fail,attempt=0;
 const c={window:{turnstile:{}},AbortSignal,UniServeConfig:{apiBase:'/api'},fetch:()=>{attempt++;return attempt===1?new Promise((_,reject)=>fail=reject):Promise.resolve({ok:true,json:async()=>({enabled:false})});},document:{getElementById:id=>elements[id]}};
 vm.createContext(c);vm.runInContext(fs.readFileSync(path.resolve(__dirname,'../../../shared/login-turnstile.js'),'utf8'),c);
 const pending=c.window.LoginTurnstile.init();assert.equal(elements.loginTurnstile.hidden,false);assert.match(elements.loginTurnstileStatus.textContent,/Loading/);fail(Error('Network unavailable'));await pending;assert.equal(elements.loginTurnstileRetry.hidden,false);
 await c.window.LoginTurnstile.init();assert.equal(attempt,2);assert.equal(elements.loginTurnstile.hidden,true);
});
