// A failed ESM fetch is cached by browsers. An explicit retry must also use
// fresh URLs for these unchanged, version-pinned dependencies.
const retry=new URL(import.meta.url).searchParams.get('vp3_retry');
const pinned=name=>{const url=new URL('./pinch/v1.7.0/'+name,import.meta.url);if(/^[1-9][0-9]{0,8}$/.test(retry||''))url.searchParams.set('vp3_retry',retry);return url.href;};
const [{GestureEngine},{HandActionRecognizer},{HandPoseRecognizer},{HandSwipeRecognizer,wristMotionSample}]=await Promise.all([
  import(pinned('gesture-engine.js')),import(pinned('hand-actions.js')),import(pinned('hand-poses.js')),import(pinned('hand-swipes.js'))
]);

export const MOTION_CONTRACT = 'vp3.motion.sample.v1';
export const MOTION_RUNTIME_VERSION = 'pacing-metrics-v1';
export const GESTURE_ACTION_VERSION = 'gesture-actions-v1';
export const GESTURE_ACTIONS = Object.freeze({none:'No action',focus_chat:'Focus Chat',open_examples:'Open motion examples',stop_agent:'Stop Agent',pause_pinch:'Pause Pinch',stop_camera:'Stop camera'});
export const GESTURE_TRIGGERS = Object.freeze({doublepinch:'Double pinch',hold:'Hold pinch for 3 seconds',swipe_left:'Swipe left',swipe_right:'Swipe right',swipe_up:'Swipe up',swipe_down:'Swipe down'});
export const DEFAULT_GESTURE_MAPPINGS = Object.freeze({doublepinch:'focus_chat',hold:'stop_agent',swipe_left:'none',swipe_right:'none',swipe_up:'none',swipe_down:'open_examples'});

/** Receives only the private recognizer callback, never public DOM events.
 * A mapping is a local UI preference, not instruction or account authority. */
export class GestureActionRouter {
  constructor() { this.mappings={...DEFAULT_GESTURE_MAPPINGS};this.mode='off';this.last=null;this.lastAt=-Infinity; }
  configure(value) {
    this.mappings=Object.fromEntries(Object.keys(GESTURE_TRIGGERS).map(trigger=>[trigger,
      Object.hasOwn(GESTURE_ACTIONS,value?.[trigger])?value[trigger]:DEFAULT_GESTURE_MAPPINGS[trigger]]));
  }
  setMode(mode) { this.mode=['off','preview','active'].includes(mode)?mode:'off';this.lastAt=-Infinity; }
  clear() { this.setMode('off');this.last=null; }
  route(event,{now,current,recording=false},perform) {
    if(this.mode==='off'||!Number.isFinite(now)||!current()||recording||event?.source!=='camera'||event.slot!=='single-hand')return null;
    let gesture=event.type,action;
    if(gesture==='pinchclick') {
      if(typeof event.targetId!=='string'||!event.targetId.startsWith('gesture:'))return null;
      action=event.targetId.slice(8);if(!Object.hasOwn(GESTURE_ACTIONS,action))return null;
    }else{
      // A captured training/control target owns the whole pinch. Double taps
      // remain two native clicks there; they never also run a global mapping.
      if(event.targetId!=null)return null;
      if(gesture==='swipe')gesture='swipe_'+event.direction;
      if(!Object.hasOwn(GESTURE_TRIGGERS,gesture))return null;
      action=this.mappings[gesture];
    }
    if(action==='none'||now-this.lastAt<1000)return null;
    this.lastAt=now;
    const receipt={gesture,action,result:this.mode==='preview'?'preview':'executed'};
    this.last=receipt;
    if(this.mode==='active'){
      try { if(!current()||perform(action)!==true)receipt.result='unavailable'; }
      catch { receipt.result='unavailable'; }
    }
    return {...receipt};
  }
  snapshot() { return {version:GESTURE_ACTION_VERSION,mode:this.mode,last:this.last?{...this.last}:null}; }
}
const empty = () => ({ left: null, right: null });
const finite = n => typeof n === 'number' && Number.isFinite(n);

/** Schedule against a frame period, including work already done. There is only
 * one outstanding inference; a slow detector is never caught up in a burst. */
export class MotionFramePacer {
  constructor(fps = 30) { this.fps = finite(fps) ? Math.max(1, Math.min(30, fps)) : 30; }
  delay(started, finished) {
    const elapsed = finite(started) && finite(finished) ? Math.max(0, finished - started) : 0;
    return Math.max(0, 1000 / this.fps - elapsed);
  }
}

/** Local numeric telemetry only: never retain detector output, labels, images,
 * account identifiers or recording contents. Snapshot returns detached data. */
export class MotionRuntimeMetrics {
  constructor() { this.reset(); }
  reset() { this.rows = []; this.counts = { inferred: 0, repeated: 0, stale: 0 }; this.modelLoadMs = null; }
  record(frame, receivedAt) {
    if (!frame || !finite(receivedAt) || !['ready', 'waiting', 'stale'].includes(frame.status)) return false;
    if (frame.status === 'ready' && this.rows.length && receivedAt <= this.rows.at(-1).at) return false;
    const count = frame.status === 'ready' ? 'inferred' : frame.status === 'waiting' ? 'repeated' : 'stale';
    this.counts[count] = Math.min(1000000000, this.counts[count] + 1);
    if (frame.status !== 'ready') return true;
    const timings = frame.timings || {}, row = { at: receivedAt };
    for (const key of ['queue_ms', 'inference_ms', 'model_load_ms']) {
      const value = timings[key];
      row[key] = finite(value) && value >= 0 ? Math.min(600000, value) : null;
    }
    if (row.model_load_ms > 0) this.modelLoadMs = row.model_load_ms;
    this.rows.push(row); if (this.rows.length > 180) this.rows.shift(); return true;
  }
  snapshot(now) {
    const rounded = value => Math.round(value * 10) / 10;
    const rows = finite(now) ? this.rows.filter(row => row.at <= now && now - row.at <= 5000) : [];
    const age = this.rows.length && finite(now) ? Math.max(0, now - this.rows.at(-1).at) : null;
    const span = rows.length > 1 ? rows.at(-1).at - rows[0].at : 0;
    const percentile = key => {
      const values = rows.map(row => row[key]).filter(finite).sort((a, b) => a - b);
      return values.length ? rounded(values[Math.ceil(values.length * .95) - 1]) : null;
    };
    return { ...this.counts, window_samples: rows.length, window_ms: rounded(span),
      effective_fps: span > 0 && age <= 600 ? rounded((rows.length - 1) * 1000 / span) : 0,
      last_frame_age_ms: age === null ? null : rounded(Math.min(600000, age)),
      inference_p95_ms: percentile('inference_ms'), queue_p95_ms: percentile('queue_ms'),
      model_load_ms: this.modelLoadMs === null ? null : rounded(this.modelLoadMs) };
  }
}

/** Human supplies pixel keypoints. Pinch consumes mirrored image coordinates.
 * v1 deliberately accepts one hand, without claiming anatomical handedness or
 * associating a hand with a recognized face. `left` is an internal slot only. */
export function humanHandInput(rows, width, height) {
  if (!Array.isArray(rows) || rows.length !== 1 || !(width > 0) || !(height > 0)) return empty();
  const hand = rows[0];
  if (!finite(hand.score) || hand.score < .65 || !Array.isArray(hand.keypoints) || hand.keypoints.length !== 21) return empty();
  const points = Array.from(hand.keypoints, p => Array.isArray(p) && finite(p[0]) && finite(p[1])
    ? { x: 1 - p[0] / width, y: p[1] / height } : null);
  if (!points.every(p => p && p.x >= 0 && p.x <= 1 && p.y >= 0 && p.y <= 1)) return empty();
  const distance = (a, b) => Math.hypot((a.x - b.x) * width / height, a.y - b.y);
  const palm = (distance(points[0], points[9]) + distance(points[5], points[17])) / 2;
  if (palm < .018) return empty();
  return { left: { x: (points[4].x + points[8].x) / 2, y: (points[4].y + points[8].y) / 2,
    ratio: Math.min(5, distance(points[4], points[8]) / palm), landmarks: points, confidence: hand.score }, right: null };
}

export class PinchConnection {
  constructor(onEvent = () => {}) { this.onEvent = onEvent; this.reset(); }
  reset() {
    this.last = null;
    this.gesture = new GestureEngine(); this.poses = new HandPoseRecognizer();
    this.actions = new HandActionRecognizer({ onEvent: event => this.onEvent({ ...event, source: 'camera', slot: 'single-hand' }) });
    this.swipes = new HandSwipeRecognizer({ onEvent: event => this.onEvent({ ...event, source: 'camera', slot: 'single-hand' }) });
  }
  update(hands, time, { target = null, aspect = 1 } = {}) {
    if (!finite(time) || (this.last !== null && time <= this.last)) return null;
    if (this.last !== null && time - this.last > 250) this.reset();
    this.last = time;
    const snapshot = this.gesture.update(hands, time, { allowDrawing: false });
    const poses = this.poses.update(hands, snapshot.hands, time, { aspect });
    const previous = this.swipes.getSnapshot();
    const state = this.swipes.update({ left: wristMotionSample(hands.left, aspect), right: null }, snapshot.hands, poses, time,
      { blocked: { left: !!this.actions.getSnapshot().left.capturedTargetId } });
    this.actions.update(snapshot.hands, time, { targets: { left: target }, suppressedHands: { left: state.left.owned || previous.left.owned } });
    return { hand: snapshot.hands.left, pose: poses.left, swipe: state.left };
  }
}

/** The connection collects examples; it does not train or claim recognition. */
export class MotionSampleRecorder {
  constructor() { this.cancel(); }
  cancel() { this.state = 'idle'; this.sample = null; this.started = null; this.last = null; this.lastSeen = null; this.context = null; this.captureId = null; }
  begin({ id, label, consent, context, captureId, aspect }) {
    const clean = typeof label === 'string' ? label.trim() : '';
    if (!consent || !clean || [...clean].length > 80 || /[\x00-\x1f\x7f]/.test(clean)) throw Error('Enter a motion name and agree to save this example.');
    if (!context || !Number.isSafeInteger(context.owner_user_id) || context.owner_user_id < 1
      || !Number.isSafeInteger(context.agent_id) || context.agent_id < 0 || !Number.isSafeInteger(context.conversation_id) || context.conversation_id < 1) throw Error('Open a ready, saved Chat first.');
    if (!/^[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/i.test(id || '') || typeof captureId !== 'string' || !captureId) throw Error('A live camera session is required.');
    if (!finite(aspect) || aspect < .25 || aspect > 4) throw Error('A valid camera image is required.');
    this.cancel(); this.state = 'recording'; this.context = { ...context }; this.captureId = captureId;
    this.sample = { contract: MOTION_CONTRACT, sample_id: id, label: clean, source: 'camera', topology: 'hand21',
      coordinates: 'mirrored_image_xy', image_aspect: Number(aspect.toFixed(5)), extractor: 'human-3.3.6', consent: true, frames: [] };
  }
  observe(hand, time, context, captureId, aspect = this.sample?.image_aspect) {
    if (this.state !== 'recording') return false;
    if (captureId !== this.captureId || !context || ['owner_user_id', 'agent_id', 'conversation_id'].some(k => context[k] !== this.context[k])) {
      this.cancel(); throw Error('Recording discarded because the Chat or camera changed.');
    }
    if (!finite(aspect) || Math.abs(aspect - this.sample.image_aspect) > .005) { this.cancel(); throw Error('Recording discarded because the camera image shape changed.'); }
    if (!finite(time) || (this.last !== null && time <= this.last)) return false;
    this.last = time;
    if (this.lastSeen !== null && time - this.lastSeen > 600) { this.cancel(); throw Error('Tracking was interrupted. Record again with one hand clearly visible.'); }
    if (!hand?.landmarks || hand.landmarks.length !== 21) return false;
    if (!hand.landmarks.every(p => p && finite(p.x) && finite(p.y) && p.x >= 0 && p.x <= 1 && p.y >= 0 && p.y <= 1)) return false;
    if (this.started === null) this.started = time;
    this.lastSeen = time;
    const t = Math.round(time - this.started), frames = this.sample.frames;
    if (t > 12000 || frames.length >= 81) return 'complete';
    if (frames.length && t - frames.at(-1).t_ms < 150) return false;
    frames.push({ t_ms: t, points: hand.landmarks.map(p => [Number(p.x.toFixed(5)), Number(p.y.toFixed(5))]) });
    return true;
  }
  finish() {
    if (this.state !== 'recording' || this.sample.frames.length < 10 || this.sample.frames.at(-1).t_ms < 2000) throw Error('Record at least two seconds of clear motion before reviewing.');
    this.state = 'review'; return structuredClone(this.sample);
  }
  packet() { if (this.state !== 'review') throw Error('Review a completed example first.'); return structuredClone(this.sample); }
}
