(() => {
  'use strict';
  if (window.VP3TaskDictationV1) return;
  let active = null;
  function capture({onText, onStatus = () => {}, onEnd = () => {}, current = () => true}) {
    active?.cancel();
    const Ctor = window.SpeechRecognition || window.webkitSpeechRecognition;
    if (!Ctor) { onStatus('Voice input is unavailable in this browser. You can type here.'); onEnd(); return {active:false,cancel() {}}; }
    let stopped = false, recognition = null, ticket = null, timer = null, resume = null, final = '';
    const record = {get active() { return !stopped; },cancel: () => finish(false)}; active = record;
    function finish(accept) {
      if (stopped) return; stopped = true; clearTimeout(timer);
      try { recognition?.abort(); } catch {}
      ticket?.release(); if (active === record) active = null;
      document.removeEventListener('visibilitychange', visibility);
      window.removeEventListener('stonefellow:chat-context-changing', cancel);
      window.removeEventListener('vp3:participant-selection-changed', cancel);
      window.removeEventListener('stonefellow:voice-lease-lost', cancel);
      if (accept && current() && final.trim()) onText(final.trim(), true);
      onEnd(); if (current()) resume?.();
    }
    const cancel = () => finish(false), visibility = () => { if (document.hidden) cancel(); };
    document.addEventListener('visibilitychange', visibility);
    window.addEventListener('stonefellow:chat-context-changing', cancel);
    window.addEventListener('vp3:participant-selection-changed', cancel);
    window.addEventListener('stonefellow:voice-lease-lost', cancel);
    void (async () => {
      try {
        const controls = window.VP3ConversationControls;
        if (controls?.suspendForDictation) {
          resume = controls.suspendForDictation();
          if (!resume) throw Error('Finish the current Chat turn before using voice input.');
        } else if (controls?.isEnabled?.()) throw Error('Pause the active voice conversation before dictating here.');
        const lease = window.StonefellowVoiceLeaseV122;
        for (let attempt = 0; attempt < 20 && !stopped && current(); attempt++) {
          ticket = lease?.acquireCapture('task-dictation') || null;
          if (ticket || !lease) break;
          await new Promise(resolve => setTimeout(resolve, 50));
        }
        if (stopped || !current()) { finish(false); return; }
        if (lease && !ticket) throw Error('Another voice session is using the microphone. Stop it there and try again.');
        recognition = new Ctor(); recognition.lang = document.documentElement.lang || navigator.language || 'en-US';
        recognition.interimResults = true; recognition.continuous = false;
        recognition.onstart = () => { if (!current()) return cancel(); onStatus('Listening…'); clearTimeout(timer); timer = setTimeout(() => finish(true), 60000); };
        recognition.onresult = event => {
          if (stopped || !current() || ticket && !ticket.isCurrent()) return cancel();
          let interim = '';
          for (let i = event.resultIndex || 0; i < event.results.length; i++) {
            const text = String(event.results[i]?.[0]?.transcript || '');
            if (event.results[i].isFinal) final += text + ' '; else interim += text;
          }
          onText((final + interim).trim(), false);
        };
        recognition.onerror = event => { if (!stopped) onStatus(event.error === 'not-allowed' ? 'Microphone access was blocked. You can type here.' : 'Voice input stopped. Your text is kept.'); finish(false); };
        recognition.onend = () => { if (!stopped) { if (!final.trim()) onStatus('No speech was captured. Try again or type here.'); finish(true); } };
        onStatus('Connecting microphone…'); timer = setTimeout(() => { onStatus('Microphone connection timed out. Try again or type here.'); finish(false); }, 10000);
        recognition.start();
      } catch (error) { onStatus(error.message || 'Voice input could not start.'); finish(false); }
    })();
    return record;
  }
  window.addEventListener('pagehide', () => active?.cancel());
  window.VP3TaskDictationV1 = Object.freeze({capture, stop: () => active?.cancel()});
  window.dispatchEvent(new Event('vp3:task-controls-ready'));
})();
