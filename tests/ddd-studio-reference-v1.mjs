// Run with Node 22+ in a full checkout. These tests require no camera or server.
import assert from 'node:assert/strict';
import {createHash} from 'node:crypto';
import {readFile} from 'node:fs/promises';
import {test} from 'node:test';
import {runInNewContext} from 'node:vm';
import {
  verifyStudio01, createStudioDraft, studioObjectId, STUDIO01_SHA256
} from '../modules/ddd-studio-reference-v1.js';

const asset = name => readFile(new URL('../assets/ddd-room-v1/' + name, import.meta.url));
const raw = await asset('studio.glb');
const glb = JSON.parse(raw.toString('utf8', 20, 20 + raw.readUInt32LE(12)));
const sample = await verifyStudio01(raw);
const {objects} = sample;
const mismatch = /does not match the approved sample/;

test('Studio 01 is pinned to both the published digest and the reviewed bytes', async () => {
  const checksums = String(await asset('SHA256SUMS.txt'));
  const published = checksums.match(/^([a-f0-9]{64})\s+studio\.glb\s*$/m)[1];
  assert.equal(published, '26b343a0e908e335884b8e28eec8f0bc798daf6942aabd84f8c9e295c1f722e7');
  assert.equal(createHash('sha256').update(raw).digest('hex'), published);
  assert.equal(STUDIO01_SHA256, published);
  assert.equal(sample.sha256, published);
  assert.equal(sample.byteLength, 1795420);
  assert.equal(raw.length, sample.byteLength);
  assert.deepEqual(await verifyStudio01(Uint8Array.from(raw).buffer), sample);
});

test('the exact view is verified, even if the caller reuses the backing buffer asynchronously', async () => {
  const padded = Buffer.concat([Buffer.from('abc'), raw, Buffer.from('xyz')]);
  const slice = padded.subarray(3, -3);
  const pending = verifyStudio01(slice);
  slice.fill(0);
  assert.deepEqual(await pending, sample);
  await assert.rejects(verifyStudio01(slice), mismatch);
});

test('reject mismatched length, type, layout, header, geometry and absent Web Crypto', async () => {
  for (const source of [null, {byteLength: raw.length}, raw.subarray(1), Buffer.concat([raw, Buffer.alloc(1)])]) {
    await assert.rejects(verifyStudio01(source), mismatch);
  }
  for (const offset of [0, raw.indexOf('Work desk'), raw.length - 1]) {
    assert.ok(offset >= 0);
    const corrupt = Buffer.from(raw);
    corrupt[offset] ^= 1;
    await assert.rejects(verifyStudio01(corrupt), mismatch);
  }
  const crypto = Object.getOwnPropertyDescriptor(globalThis, 'crypto');
  try {
    Object.defineProperty(globalThis, 'crypto', {value: undefined, configurable: true});
    await assert.rejects(verifyStudio01(raw), /HTTPS or localhost/);
  } finally {
    Object.defineProperty(globalThis, 'crypto', crypto);
  }
});

test('verified sample is immutable down to each coordinate and each draft starts clean', async () => {
  function checkFrozen(item) {
    if (!item || typeof item !== 'object') return;
    assert.ok(Object.isFrozen(item));
    for (const nested of Object.values(item)) checkFrozen(nested);
  }
  checkFrozen(sample);
  assert.equal(sample.kind, 'sample');
  assert.throws(() => { objects.desk.position[0] += .20; }, TypeError);
  const first = createStudioDraft(sample), second = createStudioDraft(sample);
  assert.equal(first.kind, 'draft');
  first.objects.monitorRight.note = 'private marker';
  first.objects.desk.block[0] += .20;
  first.objects.desk.position[0] += .20;
  first.frame.up = 'X';
  delete first.objects.monitorLeft;
  assert.deepEqual(second, {...sample, kind: 'draft'});
  assert.deepEqual(createStudioDraft(sample), second);
  assert.deepEqual(await verifyStudio01(raw), sample);
  for (const stale of [first, structuredClone(sample), Object.freeze({...second, kind: 'sample'}), null]) {
    assert.throws(() => createStudioDraft(stale), mismatch);
  }
});

test('all 75 nodes are accounted for, with separate actor and room identities', () => {
  const {joints, skeleton} = glb.skins[0];
  const reached = new Set();
  function visit(id) {
    assert.ok(!reached.has(id));
    reached.add(id);
    for (const child of glb.nodes[id].children ?? []) visit(child);
  }
  visit(skeleton);
  assert.deepEqual(reached, new Set(joints));
  assert.equal(reached.size, 53);
  assert.deepEqual(sample.rig, {joints: 53, avatarNode: 53});
  assert.equal(glb.nodes[53].skin, 0);
  assert.equal(glb.nodes[53].mesh, 0);
  assert.equal(Object.keys(objects).length, 21);
  const room = Object.values(objects).map(o => o.nodeIndex);
  assert.deepEqual(new Set([...reached, 53, ...room]), new Set(glb.nodes.keys()));
  assert.equal(glb.nodes.length, 75);
  assert.deepEqual(sample.start, [.52, 1.39, 7]);
  const {translation, rotation} = glb.nodes[skeleton];
  assert.deepEqual([translation[0], translation[2]], sample.start.slice(0, 2));
  assert.ok(Math.abs(360 / Math.PI * Math.atan2(rotation[1], rotation[3]) - sample.start[2]) < 1e-9);
  assert.deepEqual(sample.frame, {units:'m', origin:'floor center', up:'Y', north:'-Z',
    handedness:'right', yaw:'degrees around +Y, positive from +Z toward +X'});
});

test('reordered roots preserve both monitors, support links and the six named footprints', () => {
  const expected = {
    desk: [.323, -1.77, 2.07, .804], chair: [.167, -.946, .694, .714],
    floorPlant: [-2.566, -1.52, .57, .57], bookcase: [-1.537, -1.985, 1.08, .388],
    coffeeTable: [-1.09, .58, .944, .944], sofa: [-2.46, .53, .99, 2.32]
  };
  assert.equal(studioObjectId('VP3 | Wireframe avatar'), null);
  assert.equal(studioObjectId('Monitor'), null);
  const roots = glb.scenes[glb.scene].nodes.map(i => glb.nodes[i]);
  for (const order of [roots, [...roots].reverse()]) {
    const seen = {};
    for (const node of order) {
      const id = studioObjectId(node.name);
      if (!id) continue;
      assert.equal(seen[id], undefined);
      seen[id] = node.translation;
      assert.deepEqual(objects[id].position, seen[id]);
      assert.deepEqual(objects[id].block, expected[id] ?? null);
    }
    assert.equal(Object.keys(seen).length, 21);
    assert.deepEqual(seen.monitorLeft, [-.063, 1.0615, -1.917048]);
    assert.deepEqual(seen.monitorRight, [.622, 1.0615, -1.917048]);
  }
  const attached = Object.values(objects).filter(o => o.parentId === 'desk').map(o => o.id);
  assert.deepEqual(attached.sort(), ['deskPlant','drawers','keyboard','lamp','monitorLeft','monitorRight']);
  assert.equal(objects.chair.parentId, null);
});

test('design, visible bounds and placement are independently measured', () => {
  assert.deepEqual(sample.design, [6, 4.5, 2.8]);
  assert.deepEqual(sample.floorMesh, [6.01, 4.51]);
  assert.deepEqual(sample.placement, [5.88, 4.38]);
  assert.deepEqual(objects.floorPlant.size, [1.006898, 1.485172, 1.028907]);
  assert.deepEqual(objects.floorPlant.block.slice(2), [.57, .57]);
  // Check the raw vertices independently of the reader's accessor metadata.
  const bin = 28 + raw.readUInt32LE(12);
  for (const object of Object.values(objects)) {
    const low = [Infinity, Infinity, Infinity], high = low.map(() => -Infinity);
    for (const primitive of glb.meshes[glb.nodes[object.nodeIndex].mesh].primitives) {
      const a = glb.accessors[primitive.attributes.POSITION], view = glb.bufferViews[a.bufferView];
      assert.equal(a.componentType, 5126);
      assert.equal(a.type, 'VEC3');
      const start = bin + view.byteOffset + (a.byteOffset ?? 0);
      for (let i = 0; i < a.count; i++) for (let axis = 0; axis < 3; axis++) {
        const v = raw.readFloatLE(start + i * (view.byteStride ?? 12) + axis * 4);
        low[axis] = Math.min(low[axis], v);
        high[axis] = Math.max(high[axis], v);
      }
    }
    assert.deepEqual(high.map((v, i) => Number((v - low[i]).toFixed(6))), object.size, object.id);
  }
});

test('legacy placement uses all six hidden or visible blocks and applies body radii at each wall', async () => {
  // Exercise the viewer's actual private predicate, with no need for a WebGL context.
  const source = await readFile(new URL('../modules/ddd-room-view-v1.js', import.meta.url), 'utf8');
  const code = source.match(/function clearAt\(x,z,angle\)\{[\s\S]+?\n\}/)[0];
  const blocks = [];
  const clear = runInNewContext('const {cos,sin,abs,max,hypot}=Math,rad=Math.PI/180;'+code+';clearAt', {blocks});
  const [x, z] = sample.placement.map(n => n / 2);
  const margin = .00001;
  for (const sign of [-1, 1]) {
    // Arms extend 0.355 + 0.150 in X. The torso and forward foot have different Z radii.
    const limitX = x - .505, limitZ = z - (sign < 0 ? .245 : .276);
    assert.equal(clear(sign * (limitX - margin), 0, 0), true);
    assert.equal(clear(sign * (limitX + margin), 0, 0), false);
    assert.equal(clear(0, sign * (limitZ - margin), 0), true);
    assert.equal(clear(0, sign * (limitZ + margin), 0), false);
    assert.equal(clear(0, sign * (z - .505 + margin), 90), false);
  }
  const furniture = Object.values(objects).filter(o => o.block);
  blocks.push(...furniture.map(o => o.block));
  assert.equal(clear(...sample.start), true);
  assert.equal(clear(-1.09, .58, 0), false);
  for (const {block:[bx, bz]} of furniture) assert.equal(clear(bx, bz, 7), false);
});
