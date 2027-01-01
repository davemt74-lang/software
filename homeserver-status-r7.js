// Display only. Never infer authority or start pairing from a heartbeat.
(() => {
  'use strict';
  const contactWindow = 20_000;
  const time = value => {
    if (typeof value !== 'string') return NaN;
    const sql = /^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/.test(value);
    return Date.parse(sql ? value.replace(' ', 'T') + 'Z' : value);
  };
  const date = value => Number.isFinite(time(value)) ? new Date(time(value)).toLocaleString() : 'Unverified';

  function read(status, now = Date.now(), failed = false) {
    const s = status || {};
    const revoked = s.connection_state === 'disconnected' || ['revoked','Revoked','disconnected'].includes(s.state);
    const record = typeof s.saved === 'boolean' ? s.saved : typeof s.paired === 'boolean' ? s.paired : null;
    const saved = revoked ? false : record === false && s.readiness?.ready === false ? null : record;
    const seen = s.last_seen_at || s.seen;
    const age = now - time(seen);
    const online = !failed && saved === true && s.connected === true && age >= 0 && age < contactWindow;
    const syncPending = Boolean(s.reconciliation?.needs_reconciliation);
    const features = s.readiness?.features;
    const ready = features ? features.connection === true && features.https === true : s.readiness?.ready;
    const labels = {updates:'HomeServer updates', private_inference:'Private inference',
      sync:'Workspace sync', scheduling:'Scheduling connector', commerce:'Commerce connector'};
    const unavailable = Object.entries(labels).filter(([key])=>features?.[key]===false).map(([,label])=>label);
    const connectorHold = s.scheduling_connector?.blocker==='revocation_unconfirmed' ||
      s.commerce_agent_connector?.blocker==='revocation_unconfirmed';
    const brain = (s.agent_brain_ready ?? s.brain) === true;
    const proof = s.diagnostics?.round_trip_verified === true ? s.diagnostics.last_roundtrip_at : null;
    const installed = s.installed_version || s.installed;
    const latest = s.latest_release?.version || s.latest;
    const comparable = [installed,latest].every(value => /^\d+\.\d+\.\d+(?:[-+][0-9A-Za-z.-]+)?$/.test(value));
    const update = features?.updates === false ? 'Unverified' : s.update_available === true || s.update === 'Update available' ? 'Update available' :
      !comparable ? 'Unverified' : installed === latest ? 'Up to date' :
      s.update_available === false || s.update === 'Newer than stable' ? 'Newer than stable' : 'Unverified';
    const state = online ? 'Connected' : saved === true ? 'Uncertain' : saved === null || failed ?
      'Unavailable' : revoked ? 'Disconnected' : s.state === 'Pairing' ? 'Pairing' : 'Not paired';
    const blocker = failed ? 'Status check failed' : ready === false ? 'Cloud database check failed' :
      saved === null ? 'Status unavailable' : !saved ? 'No active connection' :
      !online ? 'Waiting for recent contact' : connectorHold ? 'Connector revocation needs verification' :
      unavailable.length ? 'Database check failed for ' + unavailable.join(', ') : syncPending ? 'Sync pending' :
      ready !== true ? 'Database check pending' : !brain ? 'Agent Chat unavailable' : 'None reported';
    const capabilities = ready === false ? 'Database blocked' : !online || ready !== true ? 'Unverified' :
      syncPending && features?.sync !== false ? 'Sync pending' : brain ? 'Agent Chat ready' : 'Agent Chat unavailable';
    return {
      state, saved, online, update, capabilities, blocker,
      gnm: online && typeof s.gnm==='string' && s.gnm.length<=256 ? s.gnm : '',
      identity: saved === true ? 'Saved' : saved === false ? 'Not active' : 'Unknown',
      contact: age >= 0 ? date(seen) : 'Unverified', verified: saved && time(proof)<=now ? date(proof) : 'Unverified',
      installed: installed || 'Unverified',
      expires: online ? time(seen) + contactWindow : null
    };
  }

  // Expire the badge independently of the next network response. Each view
  // owns its last observation, so another owner or tab cannot supply it.
  function watch(paint) {
    let timer, previous;
    function observe(status, failed = false) {
      clearTimeout(timer);
      if (!failed && status) previous = status;
      const data = status || previous;
      const view = read(data, Date.now(), failed);
      paint(view);
      if (view.online) timer = setTimeout(() => observe(data), Math.max(1, view.expires - Date.now()));
      return view;
    }
    return {observe, stop(){ clearTimeout(timer); previous = undefined; }};
  }

  function chatReady() {
    const chat = globalThis.STONEFELLOW_CHAT_CONTINUITY_V87 || globalThis.STONEFELLOW_CHAT_CONTINUITY;
    return chat?.isReady?.() === true && chat?.isInitialRestorePending?.() !== true;
  }
  globalThis.VP3HomeServerStatusR7 = Object.freeze({read, watch, chatReady});
})();
