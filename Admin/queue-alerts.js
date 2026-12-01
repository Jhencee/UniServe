/* Only the authenticated queue snapshot is used; initial records do not chime. */
(function(){
  const key='uniserve-queue-sound:'+currentUser.id;
  let enabled=localStorage.getItem(key)!=='off',audio,busy=false,stopped=false,seen=null,count=0,pending=false;
  function paint(){
    const badge=document.getElementById('queueWaitingBadge');
    if(badge){badge.textContent=String(count);badge.hidden=count===0;badge.setAttribute('aria-label',count+' visitors ready to call');}
    document.querySelectorAll('.queue-sound-toggle').forEach(button=>{const label='Queue sound: '+(enabled?'on':'off');button.setAttribute('aria-pressed',String(enabled));button.setAttribute('aria-label',label);button.setAttribute('title',label);});
  }
  async function unlock(){
    const Audio=window.AudioContext||window.webkitAudioContext;
    if(!enabled||!Audio)return;
    audio??=new Audio();if(audio.state==='suspended'||audio.state==='interrupted')await audio.resume();
    if(pending&&audio.state==='running'){pending=false;chime();}
  }
  function chime(){
    if(!enabled||audio?.state!=='running')return;
    const tone=audio.createOscillator(),gain=audio.createGain(),at=audio.currentTime;
    tone.type='sine';tone.frequency.setValueAtTime(660,at);tone.frequency.setValueAtTime(880,at+.14);
    gain.gain.setValueAtTime(0,at);gain.gain.linearRampToValueAtTime(.08,at+.02);gain.gain.exponentialRampToValueAtTime(.001,at+.4);
    tone.connect(gain);gain.connect(audio.destination);tone.start(at);tone.stop(at+.42);
  }
  function update(rows){
    const waiting=rows.filter(q=>!q.restricted&&q.status==='Waiting'&&isDue(q));
    const next=new Set(waiting.map(q=>q.id));
    if(seen&&waiting.some(q=>!seen.has(q.id))&&enabled){if(audio?.state==='running')chime();else pending=true;}
    seen=next;count=next.size;paint();
  }
  async function refresh(){
    if(stopped||busy)return;
    const token=loadSession().token;if(!token)return;
    busy=true;
    try{
      const result=await fetchSharedQueue(true);if(!stopped)update(result.queues||[]);
    }catch(error){if(error.status===401)stop();}finally{busy=false;}
  }
  async function toggle(){enabled=!enabled;localStorage.setItem(key,enabled?'on':'off');if(!enabled)pending=false;paint();try{await unlock();if(enabled){if(audio?.state!=='running')throw Error('Audio unavailable');chime();}}catch(_){enabled=false;localStorage.setItem(key,'off');paint();if(typeof toast==='function')toast('Queue sound could not start. Check your browser and device sound settings.','err');}}
  const timer=setInterval(refresh,15000);
  function stop(){stopped=true;count=0;paint();clearInterval(timer);audio?.close();}
  window.UniServeQueueAlerts={get count(){return count;},get enabled(){return enabled;},toggle,refresh};
  document.addEventListener('pointerdown',()=>{unlock().catch(()=>{});});
  document.addEventListener('keydown',()=>{unlock().catch(()=>{});});
  document.addEventListener('visibilitychange',()=>{if(document.visibilityState==='visible')refresh();});
  window.addEventListener('uniserve:changed',refresh);
  window.addEventListener('uniserve:session-ended',stop);
  window.addEventListener('pagehide',stop);
  paint();refresh();
})();
