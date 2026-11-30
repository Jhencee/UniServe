(() => {
  let config,widget,token='',loading,scriptLoading,configLoading;
  const box=()=>document.getElementById('loginTurnstile');
  const status=()=>document.getElementById('loginTurnstileStatus');
  const retry=()=>document.getElementById('loginTurnstileRetry');
  function loadCloudflare(){
    if(window.turnstile)return Promise.resolve();
    if(scriptLoading)return scriptLoading;
    scriptLoading=new Promise((resolve,reject)=>{
      const script=document.createElement('script');script.src='https://challenges.cloudflare.com/turnstile/v0/api.js?render=explicit';script.async=true;
      script.onload=resolve;script.onerror=()=>{script.remove();reject(Error('Cannot load Cloudflare. Check your connection and try signing in again.'));};document.head.appendChild(script);
    }).catch(error=>{scriptLoading=null;throw error;});
    return scriptLoading;
  }
  function loadConfig(){
    if(config)return Promise.resolve(config);
    if(!configLoading)configLoading=(async()=>{
      const response=await fetch(UniServeConfig.apiBase+'/login/challenge',{headers:{Accept:'application/json'},signal:AbortSignal.timeout(20000)});
      const result=await response.json();if(!response.ok)throw Error(result.message||'Cannot load the security check.');config=result;return result;
    })().finally(()=>{configLoading=null;});
    return configLoading;
  }
  async function init(){
    if(loading)return loading;
    loading=(async()=>{
      box().hidden=false;
      status().textContent='Loading security check…';
      if(retry())retry().hidden=true;
      // Start the script and configuration request together; the server still decides whether verification is required.
      const scriptResult=loadCloudflare().then(()=>null,error=>error);
      await loadConfig();
      if(!config.enabled){box().hidden=true;return;}
      if(window.location?.protocol==='file:')throw Error('Open UniServe using its website address to complete sign-in verification. A downloaded HTML file cannot complete this check.');
      const scriptError=await scriptResult;if(scriptError)throw scriptError;
      if(widget===undefined)widget=window.turnstile.render('#loginTurnstileWidget',{
        sitekey:config.siteKey,action:'staff-login',theme:document.documentElement.dataset.theme==='dark'?'dark':'light',size:'flexible',
        callback:value=>{token=value;status().textContent='';const error=document.getElementById('loginErr');if(error?.textContent==='Complete the security check before signing in.')error.hidden=true;},
        'expired-callback':()=>{token='';status().textContent='Security check expired. Please complete it again.';},
        'error-callback':code=>{
          token='';
          const messages={
            '110200':'This hostname is not allowed. Add '+(window.location?.hostname||'your website hostname')+' to your Cloudflare Turnstile widget’s Hostname Management.',
            '110100':'The Turnstile site key is invalid. Check the Site key in the Cloudflare dashboard.',
            '110110':'The Turnstile site key could not be found. Check the widget in Cloudflare.',
            '400020':'Check the Turnstile site key in your Cloudflare dashboard.',
            '200500':'Cannot load the Cloudflare verification frame. Check your connection or browser content blocker.',
          };
          status().textContent=(messages[String(code)]||'Cloudflare could not complete the security check. Try refreshing or using another browser.')+' (Code: '+code+')';
        },
      });
      if(!token)status().textContent='Complete the security check to continue.';
    })();
    try{await loading;}finally{loading=null;}
  }
  window.LoginTurnstile={
    warmup(){loadCloudflare().catch(()=>{});loadConfig().catch(()=>{});},
    async init(){try{await init();}catch(e){box().hidden=false;status().textContent=e.name==='TimeoutError'?'Security check took too long to load. Please try again.':e.message;if(retry())retry().hidden=false;}},
    async getToken(){await init();if(config.enabled&&!token)throw Error('Complete the security check before signing in.');return token;},
    reset(){token='';if(widget!==undefined&&window.turnstile)window.turnstile.reset(widget);},
  };
})();
