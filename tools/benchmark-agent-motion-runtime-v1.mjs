import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import { pathToFileURL } from 'node:url';
import { MotionFramePacer, MotionRuntimeMetrics, PinchConnection, MotionSampleRecorder } from '../modules/agent-motion-v1.js';

// A deterministic scheduling model, not a webcam/GPU benchmark. Both schedules
// receive the same virtual camera, detector costs and independent face scans.
export function runMotionBenchmark() {
  const scenarios = [
    { name: 'fast-detector', camera_fps: 30, inference_ms: 12, face_ms: 40 },
    { name: 'slower-detector', camera_fps: 30, inference_ms: 85, face_ms: 40 },
    { name: 'limited-camera', camera_fps: 10, inference_ms: 20, face_ms: 40 }
  ];
  function simulate(config, optimized) {
    const pacer = new MotionFramePacer(config.camera_fps), metrics = new MotionRuntimeMetrics(), events = [];
    const recognizer = new PinchConnection(event => events.push({ type: event.type, target: event.targetId }));
    const recorder = new MotionSampleRecorder(), context = { owner_user_id: 1, agent_id: 0, conversation_id: 1 };
    recorder.begin({ id: '11111111-1111-4111-8111-111111111111', label: 'Synthetic fixture', consent: true, context, captureId: 'fixture', aspect: 4 / 3 });
    let time = 0, faceDue = 900, previousFrame = -1, processed = 0;
    while (time < 6400) {
      const started = time;
      const queue = time >= faceDue ? config.face_ms : 0;
      if (queue) faceDue = time + 900 + queue;
      time += queue;
      const frame = Math.floor((time + .000001) * config.camera_fps / 1000), fresh = frame !== previousFrame;
      if (fresh) {
        previousFrame = frame;
        const observedAt = time, phase = time % 1600, ratio = phase >= 550 && phase < 1050 ? .05 : .8;
        const hand = { x: .5, y: .4, ratio, confidence: .99,
          landmarks: Array.from({ length: 21 }, (_, i) => ({ x: .35 + i * .01, y: .3 + (i % 5) * .04 })) };
        time += config.inference_ms;
        recognizer.update({ left: hand, right: null }, observedAt, { target: 'review', aspect: 4 / 3 });
        if (observedAt <= 2500) recorder.observe(hand, observedAt, context, 'fixture');
        metrics.record({ status: 'ready', timings: { queue_ms: queue, inference_ms: config.inference_ms, model_load_ms: 0 } }, time);
        processed++;
      } else metrics.record({ status: 'waiting' }, time);
      // The old scheduler adds 70 ms after all work. The new scheduler includes
      // work in the period and does not run inference on a repeated image.
      time += optimized ? Math.max(.001, pacer.delay(started, time)) : 70;
    }
    const sample = recorder.finish(), snapshot = metrics.snapshot(time - .001);
    return { processed_frames: processed, fps: Math.round(processed / 6.4 * 10) / 10,
      repeated_frames: snapshot.repeated, queue_p95_ms: snapshot.queue_p95_ms,
      gestures: events, recording_frames: sample.frames.length, recording_duration_ms: sample.frames.at(-1).t_ms };
  }
  const results = scenarios.map(config => {
    const baseline = simulate(config, false), paced = simulate(config, true);
    assert.deepEqual(paced.gestures, baseline.gestures, config.name + ': unchanged gesture sequence');
    assert.ok(paced.gestures.filter(event => event.type === 'pinchclick').length >= 3);
    assert.ok(paced.processed_frames >= baseline.processed_frames, config.name + ': no throughput regression');
    assert.ok(paced.recording_frames >= 10 && paced.recording_duration_ms >= 2000);
    return { ...config, baseline, paced };
  });
  assert.ok(results[0].paced.processed_frames > results[0].baseline.processed_frames * 1.5);
  return { kind: 'deterministic_scheduling_simulation', physical_camera_accuracy_tested: false, results };
}

if (process.argv[1] && import.meta.url === pathToFileURL(path.resolve(process.argv[1])).href) {
  const result = runMotionBenchmark(), output = process.argv.indexOf('--output');
  if (output >= 0) {
    if (!process.argv[output + 1]) throw Error('Provide an output file after --output.');
    const destination = path.resolve(process.argv[output + 1]);
    fs.mkdirSync(path.dirname(destination), { recursive: true });
    fs.writeFileSync(destination, JSON.stringify(result, null, 2) + '\n');
  }
  for (const row of result.results) console.log(`${row.name}: modeled FPS ${row.baseline.fps} -> ${row.paced.fps}; ${row.paced.gestures.length} unchanged gestures`);
  console.log('AGENT_MOTION_RUNTIME_BENCHMARK=PASS (simulation; no physical-camera measurement)');
}
