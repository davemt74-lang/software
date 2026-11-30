// Directional translation of a stable pinch-plus-three-fingers pose. This
// module reports recognition events only; it never activates a UI action.
export const HAND_SWIPE_DEFAULTS = Object.freeze({
  claimDistanceRatio: 0.28,
  minDistanceRatio: 1,
  minSpeedRatio: 2.6,
  maxSpeedRatio: 20,
  minDurationMs: 80,
  maxDurationMs: 600,
  claimWindowMs: 180,
  maxGapMs: 180,
  axisDominance: 2,
  minStraightness: 0.85,
  maxReverseRatio: 0.12,
  maxStepRatio: 0.85,
  maxPalmScale: 1.6,
  claimSamples: 3,
  minSamples: 4,
});

const SIDES = ['left', 'right'];
const MIN_PALM_SIZE = 0.018;
const MOTION_EPSILON = 0.015;
const clamp = (value, low, high) => Math.max(low, Math.min(high, value));
const number = (value, fallback, low, high) => clamp(Number.isFinite(value) ? value : fallback, low, high);
const distance = (a, b) => Math.hypot(a.x - b.x, a.y - b.y);
const scaleDifference = (a, b) => Math.max(a / b, b / a);
const validHand = hand => hand?.tracked === true && hand.known === true
  && typeof hand.pinched === 'boolean'
  && Number.isFinite(hand.x) && hand.x >= 0 && hand.x <= 1
  && Number.isFinite(hand.y) && hand.y >= 0 && hand.y <= 1;
const validSample = sample => sample && Number.isFinite(sample.x) && sample.x >= 0
  && Number.isFinite(sample.y) && sample.y >= 0 && sample.y <= 1
  && Number.isFinite(sample.palmSize) && sample.palmSize >= MIN_PALM_SIZE;
const copySample = (sample, time) => ({ x: sample.x, y: sample.y, palmSize: sample.palmSize, time });
const projection = (dx, dy, direction) => direction === 'right' ? dx
  : direction === 'left' ? -dx : direction === 'down' ? dy : -dy;
const perpendicular = (dx, dy, direction) => direction === 'left' || direction === 'right' ? Math.abs(dy) : Math.abs(dx);
const directionOf = (dx, dy) => Math.abs(dx) >= Math.abs(dy) ? dx >= 0 ? 'right' : 'left' : dy >= 0 ? 'down' : 'up';

function optionsFrom(input = {}, previous = HAND_SWIPE_DEFAULTS) {
  const claimDistanceRatio = number(input.claimDistanceRatio, previous.claimDistanceRatio, 0.1, 1);
  const minDistanceRatio = number(input.minDistanceRatio, previous.minDistanceRatio, claimDistanceRatio + 0.15, 4);
  const minSpeedRatio = number(input.minSpeedRatio, previous.minSpeedRatio, 0.5, 10);
  const minDurationMs = number(input.minDurationMs, previous.minDurationMs, 20, 300);
  const maxDurationMs = number(input.maxDurationMs, previous.maxDurationMs, minDurationMs + 40, 1500);
  const minSamples = Math.floor(number(input.minSamples, previous.minSamples, 3, 10));
  return Object.freeze({
    claimDistanceRatio, minDistanceRatio, minSpeedRatio, minDurationMs, maxDurationMs, minSamples,
    maxSpeedRatio: number(input.maxSpeedRatio, previous.maxSpeedRatio, minSpeedRatio * 2, 60),
    claimWindowMs: number(input.claimWindowMs, previous.claimWindowMs, 50, maxDurationMs),
    maxGapMs: number(input.maxGapMs, previous.maxGapMs, 40, 500),
    axisDominance: number(input.axisDominance, previous.axisDominance, 1.3, 5),
    minStraightness: number(input.minStraightness, previous.minStraightness, 0.6, 1),
    maxReverseRatio: number(input.maxReverseRatio, previous.maxReverseRatio, 0.02, 1),
    maxStepRatio: number(input.maxStepRatio, previous.maxStepRatio, 0.2, 3),
    maxPalmScale: number(input.maxPalmScale, previous.maxPalmScale, 1.15, 3),
    claimSamples: Math.floor(number(input.claimSamples, previous.claimSamples, 3, minSamples)),
  });
}

/**
 * Read wrist translation in camera-height units from mirrored tracker landmarks.
 * `aspect` is videoWidth / videoHeight, never the canvas aspect. Input x already
 * follows the mirrored screen; no second horizontal flip is applied. Depth and
 * handedness confidence are deliberately ignored. Missing/cropped landmarks or
 * a very small/edge-on projected palm cannot supply a reliable motion sample.
 */
export function wristMotionSample(rawHand, aspect = 1) {
  const landmarks = rawHand?.landmarks;
  if (!Array.isArray(landmarks) || landmarks.length < 21 || !Number.isFinite(aspect) || aspect <= 0) return null;
  const visible = Array.from({ length: 21 }, (_, index) => landmarks[index]);
  if (!visible.every(point => point && Number.isFinite(point.x) && Number.isFinite(point.y)
    && point.x >= 0 && point.x <= 1 && point.y >= 0 && point.y <= 1)) return null;
  const points = visible.map(point => ({ x: point.x * aspect, y: point.y }));
  const palmLength = distance(points[0], points[9]);
  const palmWidth = distance(points[5], points[17]);
  const palmSize = (palmLength + palmWidth) / 2;
  const proportion = palmWidth / palmLength;
  if (!Number.isFinite(palmSize) || !Number.isFinite(proportion) || palmSize < MIN_PALM_SIZE
    || proportion < 0.25 || proportion > 3) return null;
  return { x: points[0].x, y: points[0].y, palmSize };
}

function emptyHand(armed = false) {
  return { armed, state: 'idle', owned: false, progress: 0, direction: null, reason: null,
    samples: [], last: null, motion: null };
}

function trajectory(samples, direction) {
  const origin = samples[0], current = samples.at(-1);
  const dx = (current.x - origin.x) / origin.palmSize;
  const dy = (current.y - origin.y) / origin.palmSize;
  const motion = { origin, last: current, direction, distanceRatio: projection(dx, dy, direction),
    perpendicularRatio: perpendicular(dx, dy, direction), pathRatio: 0, reverseRatio: 0, forwardSteps: 0 };
  for (let index = 1; index < samples.length; index += 1) {
    const a = samples[index - 1], b = samples[index];
    const along = projection(b.x - a.x, b.y - a.y, direction) / origin.palmSize;
    motion.pathRatio += distance(a, b) / origin.palmSize;
    motion.reverseRatio += Math.max(0, -along);
    if (along >= MOTION_EPSILON) motion.forwardSteps += 1;
  }
  return motion;
}

/**
 * Independent per-hand swipe recognition downstream of the pinch and pose
 * recognizers. Samples are {x,y,palmSize} in aspect-corrected camera-height
 * units; poses[side].pose must be 'pinch-three-up'. Speeds/distances are measured
 * in projected palm lengths, not pixels. Defaults are starting thresholds, not
 * a claim of physical gesture accuracy.
 *
 * Observe an open hand before a fresh pinch. A stationary ready pose owns
 * nothing, so ordinary holds can continue. Deliberate coherent motion claims
 * that hand; ownership stays latched until a later definite open, including
 * after loss, cancellation, reset, or changed settings. Consumers must suppress
 * all actions for an owned hand. One event is possible per pinch cycle.
 *
 * `blocked[side]` prevents transferring a captured button/hold into a swipe.
 * `suppressed` prevents both hands from swiping during drawing/editing. Either
 * requires a fresh open after the block ends. Stale/duplicate clocks never
 * advance evidence or release ownership. reset() preserves the monotonic clock.
 */
export class HandSwipeRecognizer {
  constructor(options = {}) {
    this.options = optionsFrom(options);
    this.onEvent = typeof options.onEvent === 'function' ? options.onEvent : () => {};
    this._hands = { left: emptyHand(), right: emptyHand() };
    this._lastTime = null;
    this._generation = 0;
  }

  configure(options = {}) {
    const next = optionsFrom(options, this.options);
    if (Object.keys(next).some(key => next[key] !== this.options[key])) {
      this.reset('settings-changed');
      this.options = next;
    }
    return this.getSnapshot();
  }

  reset(reason = 'reset') {
    for (const side of SIDES) this._cancel(this._hands[side], reason);
    this._generation += 1;
    return this.getSnapshot();
  }

  getSnapshot() {
    return Object.freeze(Object.fromEntries(SIDES.map(side => {
      const { state, owned, progress, direction, reason } = this._hands[side];
      return [side, Object.freeze({ state, owned, progress, direction, reason })];
    })));
  }

  update(samples = {}, hands = {}, poses = {}, timestampMs, { enabled = true, blocked = {}, suppressed = false } = {}) {
    const freshTime = Number.isFinite(timestampMs) && timestampMs >= 0
      && (this._lastTime === null || timestampMs > this._lastTime);
    if (!freshTime) {
      for (const side of SIDES) this._cancel(this._hands[side], !enabled ? 'disabled'
        : suppressed ? 'suppressed' : blocked?.[side] ? 'blocked' : 'invalid-time');
      return this.getSnapshot();
    }
    const gap = this._lastTime !== null && timestampMs - this._lastTime > this.options.maxGapMs;
    this._lastTime = timestampMs;
    const events = [];
    for (const side of SIDES) {
      const hand = this._hands[side], observation = hands?.[side];
      const known = validHand(observation), open = known && !observation.pinched;
      const blockReason = !enabled ? 'disabled' : suppressed ? 'suppressed' : blocked?.[side] ? 'blocked' : null;
      if (blockReason) {
        this._cancel(hand, blockReason);
        if (open) hand.owned = false;
        continue;
      }
      if (open) {
        this._hands[side] = emptyHand(true);
        continue;
      }
      if (gap || !known) {
        this._cancel(hand, gap ? 'frame-gap' : 'tracking-lost');
        continue;
      }
      if (!hand.armed) continue;
      const sample = samples?.[side], pose = poses?.[side];
      if (!validSample(sample)) {
        this._cancel(hand, 'invalid-sample');
        continue;
      }
      if (!pose || pose.known === false || !['pinch', 'pinch-three-up'].includes(pose.pose)) {
        this._cancel(hand, 'pose-unavailable');
        continue;
      }
      if (pose.pose !== 'pinch-three-up') {
        // The existing pose recognizer needs time to stabilize after a pinch.
        // Once it has supplied the pose, losing it consumes this swipe attempt.
        if (hand.last) this._cancel(hand, 'pose-changed');
        continue;
      }
      const point = copySample(sample, timestampMs);
      if (!hand.last) {
        hand.state = 'ready'; hand.reason = null;
        hand.samples = [point]; hand.last = point;
        continue;
      }
      this._consume(hand, point, side, events);
    }
    // Both sides finish before callbacks. A callback can reset/configure the
    // recognizer without a queued event from the previous generation escaping.
    const generation = this._generation;
    for (const event of events) {
      if (generation !== this._generation) break;
      this.onEvent(event);
    }
    return this.getSnapshot();
  }

  _cancel(hand, reason) {
    if (hand.armed || hand.owned || hand.state !== 'idle') hand.state = 'cancelled';
    hand.armed = false; hand.progress = 0; hand.direction = null; hand.reason = reason;
    hand.samples = []; hand.last = null; hand.motion = null;
  }

  _consume(hand, point, side, events) {
    const options = this.options, previous = hand.last;
    const palmSize = hand.motion?.origin.palmSize ?? (previous.palmSize + point.palmSize) / 2;
    const stepRatio = distance(previous, point) / palmSize;
    const stepSpeed = stepRatio * 1000 / (point.time - previous.time);
    if (stepRatio > options.maxStepRatio || stepSpeed > options.maxSpeedRatio) {
      this._cancel(hand, 'discontinuous-motion'); return;
    }
    if (scaleDifference(previous.palmSize, point.palmSize) > options.maxPalmScale
      || (hand.motion && scaleDifference(hand.motion.origin.palmSize, point.palmSize) > options.maxPalmScale)) {
      this._cancel(hand, 'palm-changed'); return;
    }
    hand.last = point;

    if (!hand.motion) {
      hand.samples.push(point);
      // Preserve the minimum evidence count at slower, still-valid frame rates.
      // The duration and per-frame gap limits still bound that retained history.
      while (hand.samples.length > 1 && (hand.samples.length > 64
        || point.time - hand.samples[0].time > options.maxDurationMs
        || (hand.samples.length > options.claimSamples && point.time - hand.samples[0].time > options.claimWindowMs))) hand.samples.shift();
      const origin = hand.samples[0];
      const dx = (point.x - origin.x) / origin.palmSize, dy = (point.y - origin.y) / origin.palmSize;
      const along = Math.max(Math.abs(dx), Math.abs(dy));
      const durationMs = point.time - origin.time;
      if (along < options.claimDistanceRatio || durationMs <= 0 || along * 1000 / durationMs < options.minSpeedRatio) return;
      if (scaleDifference(origin.palmSize, point.palmSize) > options.maxPalmScale) {
        this._cancel(hand, 'palm-changed'); return;
      }
      const motion = trajectory(hand.samples, directionOf(dx, dy));
      if (!this._coherent(hand, motion)) return;
      if (motion.forwardSteps < options.claimSamples - 1) return;
      hand.motion = motion; hand.samples = [];
      hand.owned = true; hand.state = 'tracking'; hand.direction = motion.direction;
    } else {
      const motion = hand.motion, origin = motion.origin;
      const along = projection(point.x - previous.x, point.y - previous.y, motion.direction) / origin.palmSize;
      const dx = (point.x - origin.x) / origin.palmSize, dy = (point.y - origin.y) / origin.palmSize;
      motion.last = point;
      motion.distanceRatio = projection(dx, dy, motion.direction);
      motion.perpendicularRatio = perpendicular(dx, dy, motion.direction);
      motion.pathRatio += stepRatio;
      motion.reverseRatio += Math.max(0, -along);
      if (along >= MOTION_EPSILON) motion.forwardSteps += 1;
      if (!this._coherent(hand, motion)) return;
    }

    const motion = hand.motion;
    const durationMs = point.time - motion.origin.time;
    if (durationMs > options.maxDurationMs) {
      this._cancel(hand, 'timeout'); return;
    }
    hand.progress = clamp(motion.distanceRatio / options.minDistanceRatio, 0, 1);
    if (motion.distanceRatio < options.minDistanceRatio || durationMs < options.minDurationMs
      || motion.forwardSteps < options.minSamples - 1
      || motion.distanceRatio * 1000 / durationMs < options.minSpeedRatio) return;
    hand.state = 'detected'; hand.armed = false; hand.progress = 1;
    hand.motion = null; hand.samples = [];
    events.push(Object.freeze({ type: 'swipe', hand: side, direction: motion.direction,
      durationMs, distanceRatio: motion.distanceRatio, timestamp: point.time }));
  }

  _coherent(hand, motion) {
    const options = this.options;
    if (motion.reverseRatio > options.maxReverseRatio || motion.distanceRatio <= 0) {
      this._cancel(hand, 'reversal'); return false;
    }
    if (motion.perpendicularRatio * options.axisDominance > motion.distanceRatio) {
      this._cancel(hand, 'diagonal'); return false;
    }
    if (motion.pathRatio > 0 && motion.distanceRatio / motion.pathRatio < options.minStraightness) {
      this._cancel(hand, 'incoherent-motion'); return false;
    }
    return true;
  }
}
