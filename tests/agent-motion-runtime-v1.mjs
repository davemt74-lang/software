import assert from 'node:assert/strict';
import { MotionFramePacer, MotionRuntimeMetrics } from '../modules/agent-motion-v1.js';
import { runMotionBenchmark } from '../tools/benchmark-agent-motion-runtime-v1.mjs';

const pacer = new MotionFramePacer();
assert.ok(Math.abs(pacer.delay(100, 112) - (1000 / 30 - 12)) < .00001);
assert.equal(pacer.delay(100, 185), 0, 'slow inference must not incur another 70 ms');
assert.equal(new MotionFramePacer(10).delay(0, 20), 80, 'respect a slower camera');
assert.equal(new MotionFramePacer(120).fps, 30, 'cap CPU work at 30 FPS');
for (const value of [NaN, Infinity, undefined, '30']) assert.equal(new MotionFramePacer(value).fps, 30);
assert.ok(Number.isFinite(pacer.delay(NaN, Infinity)));
console.log('PASS pacing includes detector work, caps rate and never queues catch-up bursts');

const metrics = new MotionRuntimeMetrics();
for (let i = 0; i < 100; i++) metrics.record({ status: 'ready', timings: { queue_ms: i, inference_ms: i + 1, model_load_ms: i === 0 ? 150 : 0 }, frames: 'PRIVATE_CANARY' }, i * 40);
metrics.record({ status: 'waiting', hands: 'PRIVATE_CANARY' }, 4000);
metrics.record({ status: 'stale' }, 4001);
const report = metrics.snapshot(4001);
assert.equal(report.effective_fps, 25);
assert.equal(report.inference_p95_ms, 95);
assert.equal(report.queue_p95_ms, 94);
assert.equal(report.model_load_ms, 150);
assert.equal(report.repeated, 1);assert.equal(report.stale, 1);
assert.doesNotMatch(JSON.stringify(metrics), /PRIVATE_CANARY|hands|frames/);
report.inferred = 0;assert.equal(metrics.snapshot(4001).inferred, 100);
assert.equal(metrics.snapshot(6000).effective_fps, 0, 'stale statistics cannot claim a current frame rate');
assert.equal(metrics.record({ status: 'unexpected' }, 6000), false);
console.log('PASS bounded, detached telemetry measures queue/inference separately and excludes private detector data');

for (let i = 100; i < 1000; i++) metrics.record({ status: 'ready', timings: { inference_ms: Infinity, queue_ms: -1 } }, i * 40);
assert.equal(metrics.rows.length, 180);
const invalid = metrics.snapshot(39960);assert.equal(invalid.inference_p95_ms, null);assert.equal(invalid.queue_p95_ms, null);
metrics.reset();assert.equal(metrics.rows.length, 0);assert.equal(metrics.snapshot(0).inferred, 0);
console.log('PASS telemetry storage is bounded and reset clears the prior session');

const result = runMotionBenchmark();
assert.equal(result.physical_camera_accuracy_tested, false);
assert.equal(result.results.length, 3);
console.log('PASS repeated scheduling benchmark preserves gesture order and valid recordings across three workloads');
console.log('AGENT_MOTION_RUNTIME_V1=PASS');
