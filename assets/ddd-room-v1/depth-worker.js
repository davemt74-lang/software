// Dedicated to one requested snapshot. No camera data is included in a request.
const local = name => new URL(name, self.location.href).href;
const modelSize = 27284935;
const partSize = 4000000;
const modelDigest = '8f2f0517c453c2f92020ba69bd954557d58e318a2aec9bb76dd8bbfd507b386e';

async function indoorModel() {
  const bytes = new Uint8Array(modelSize);
  const total = Math.ceil(modelSize / partSize);
  let next = 0, received = 0;
  // Bound in-flight buffers on mobile and assemble in order even on a slow link.
  async function loadParts() {
    while (next < total) {
      const index = next++, offset = index * partSize;
      const response = await fetch(local('metric-' + index + '.bin'), {
        mode: 'same-origin', redirect: 'error', credentials: 'same-origin'
      });
      if (!response.ok) throw Error('Missing room model part');
      const part = new Uint8Array(await response.arrayBuffer());
      if (part.length !== Math.min(partSize, modelSize - offset)) throw Error('Truncated room model');
      bytes.set(part, offset);
      postMessage({step: 'weights', received: ++received, total});
    }
  }
  await Promise.all([loadParts(), loadParts()]);
  const hash = new Uint8Array(await crypto.subtle.digest('SHA-256', bytes));
  if (Array.from(hash, n => n.toString(16).padStart(2, '0')).join('') !== modelDigest) {
    throw Error('Room model checksum failed');
  }
  return bytes;
}

self.onmessage = async ({data: {rgba, width, height}}) => {
  let session, input, output, step = 'runtime';
  try {
    const ort = await import(local('ort.wasm.min.mjs'));
    ort.env.logLevel = 'error';
    ort.env.wasm.numThreads = 1;
    ort.env.wasm.wasmPaths = {
      mjs: local('ort-wasm-simd-threaded.mjs'),
      wasm: local('ort-wasm-simd-threaded.wasm')
    };
    step = 'weights';
    postMessage({step});
    const bytes = await indoorModel();
    step = 'loading';
    postMessage({step});
    session = await ort.InferenceSession.create(bytes, {executionProviders: ['wasm'], graphOptimizationLevel: 'all'});
    step = 'depth';
    postMessage({step});
    const n = width * height, values = new Float32Array(n * 3);
    const mean = [.485, .456, .406], sd = [.229, .224, .225];
    for (let j = 0; j < 3; j++) {
      for (let i = 0; i < n; i++) values[n*j+i] = (rgba[4*i+j] / 255 - mean[j]) / sd[j];
    }
    rgba.fill(0);
    input = new ort.Tensor('float32', values, [1, 3, height, width]);
    output = (await session.run({pixel_values: input})).predicted_depth;
    if (!output || output.data.length !== n) throw Error('Depth size mismatch');
    const depth = Float32Array.from(output.data);
    postMessage({depth, width, height}, [depth.buffer]);
  } catch {
    postMessage({failure: step});
  } finally {
    rgba.fill(0);
    input?.dispose();
    output?.dispose();
    await session?.release();
  }
};
