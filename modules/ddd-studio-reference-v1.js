// Studio 01 is a public test fixture. This reader accepts only the shipped GLB.
// No scene registration, device access, history or persistence belongs here.
export const STUDIO01_SHA256 = '26b343a0e908e335884b8e28eec8f0bc798daf6942aabd84f8c9e295c1f722e7';
const LENGTH = 1795420;
const verified = new WeakSet();

// Stable names belong to this pinned asset. A node index is just a rendering
// address. Desk support is a fixture annotation, not a GLB transform hierarchy.
const ids = new Map([
  ['Floor', 'floor'], ['Ceiling', 'ceiling'], ['Woven rug', 'rug'],
  ['North wall', 'wallNorth'], ['West wall', 'wallWest'],
  ['East wall', 'wallEast'], ['South wall', 'wallSouth'],
  ['Entrance', 'entrance'], ['Picture window', 'window'],
  ['Sofa', 'sofa'], ['Coffee table', 'coffeeTable'], ['Floor plant', 'floorPlant'],
  ['Bookcase', 'bookcase'], ['Work desk', 'desk'], ['Desk chair', 'chair'],
  ['Desk drawers', 'drawers'], ['Left monitor', 'monitorLeft'], ['Right monitor', 'monitorRight'],
  ['Keyboard and mouse', 'keyboard'], ['Task light', 'lamp'], ['Desktop plant', 'deskPlant']
]);
const onDesk = new Set(['drawers', 'monitorLeft', 'monitorRight', 'keyboard', 'lamp', 'deskPlant']);

export function studioObjectId(nodeName) {
  return ids.get(nodeName) ?? null;
}

function check(condition) {
  if (!condition) throw Error('Studio 01 does not match the approved sample. Restore the original room file.');
}

function freeze(value) {
  if (value && typeof value === 'object') {
    for (const child of Object.values(value)) freeze(child);
    Object.freeze(value);
  }
  return value;
}

// Combine all primitive bounds, including trim and leaves. A visible mesh
// and its collision block can differ in both dimensions and center.
function meshSize(model, meshIndex) {
  const bounds = model.meshes[meshIndex].primitives.map(p => model.accessors[p.attributes.POSITION]);
  return [0, 1, 2].map(axis => {
    const span = Math.max(...bounds.map(b => b.max[axis])) - Math.min(...bounds.map(b => b.min[axis]));
    return Number(span.toFixed(6));
  });
}

function readFixture(bytes) {
  const header = new DataView(bytes.buffer);
  const uint = offset => header.getUint32(offset, true);
  check(uint(0) === 0x46546c67 && uint(4) === 2 && uint(8) === LENGTH && uint(16) === 0x4e4f534a);
  const model = JSON.parse(new TextDecoder().decode(bytes.subarray(20, 20 + uint(12))));
  const scene = model.scenes[model.scene];
  const {nodes, skins} = model;
  const {floor, height, up, pose} = scene.extras;
  const joints = new Set(skins[0].joints);
  const avatarNode = nodes.findIndex(n => n.skin === 0);
  check(nodes.length === 75 && skins.length === 1 && joints.size === 53 && avatarNode === 53);
  check(joints.has(skins[0].skeleton) && !joints.has(avatarNode) && scene.nodes.includes(avatarNode));
  check(up === 'Y' && floor[0] === 6 && floor[1] === 4.5 && height === 2.8);

  const objects = {};
  for (const nodeIndex of scene.nodes) {
    if (joints.has(nodeIndex) || nodeIndex === avatarNode) continue;
    const node = nodes[nodeIndex];
    const id = studioObjectId(node.name);
    check(id && !objects[id] && !node.rotation && !node.matrix && !node.scale);
    objects[id] = {
      id, nodeIndex, name: node.name, kind: node.extras.kind, parentId: onDesk.has(id) ? 'desk' : null,
      position: node.translation, size: meshSize(model, node.mesh),
      block: node.extras.block ?? null // [center X, center Z, width, depth] in world meters
    };
  }
  check(Object.keys(objects).length === ids.size && Object.values(objects).filter(o => o.block).length === 6);
  const [width, , depth] = objects.floor.size;
  return {
    schema: 1, id: 'studio01', kind: 'sample', sha256: STUDIO01_SHA256, byteLength: bytes.length,
    frame: {units: 'm', origin: 'floor center', up, north: '-Z', handedness: 'right',
      yaw: 'degrees around +Y, positive from +Z toward +X'},
    start: pose, // avatar [X, Z, yaw]
    design: [...floor, height], floorMesh: [width, depth],
    placement: [5.88, 4.38], // DDD clearAt wall limits, before applying body radii
    rig: {joints: joints.size, avatarNode}, objects
  };
}

export async function verifyStudio01(input) {
  // Copy the exact view before awaiting the digest. An ArrayBuffer or Node
  // Buffer owned by the caller may be reused while verification is pending.
  check(input instanceof ArrayBuffer || ArrayBuffer.isView(input));
  check(input.byteLength === LENGTH);
  const bytes = new Uint8Array(LENGTH);
  bytes.set(ArrayBuffer.isView(input)
    ? new Uint8Array(input.buffer, input.byteOffset, input.byteLength)
    : new Uint8Array(input));
  if (!globalThis.crypto?.subtle) throw Error('Studio 01 verification requires HTTPS or localhost.');
  const digest = await globalThis.crypto.subtle.digest('SHA-256', bytes);
  const hex = Array.from(new Uint8Array(digest), b => b.toString(16).padStart(2, '0')).join('');
  check(hex === STUDIO01_SHA256);
  const sample = freeze(readFixture(bytes));
  verified.add(sample);
  return sample;
}

export function createStudioDraft(reference) {
  // Neither a stale serialized draft nor a copied digest can supply a base.
  check(verified.has(reference));
  const draft = structuredClone(reference);
  draft.kind = 'draft';
  return draft;
}
