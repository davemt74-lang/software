// R5 P1 / 26. A one-use synthetic replay exercise, not a reconstruction score.
// The parent owns the sealed answers. Node permissions and a VM limit accidental
// data flow in reviewed code. Neither is an OS sandbox for untrusted solvers.
import assert from 'node:assert/strict';
import {execFileSync} from 'node:child_process';
import {createHash, randomInt, randomUUID} from 'node:crypto';
import {mkdirSync, mkdtempSync, readFileSync, realpathSync, rmSync, writeFileSync} from 'node:fs';
import {tmpdir} from 'node:os';
import {join} from 'node:path';
import {test} from 'node:test';
import {fileURLToPath} from 'node:url';

const source = fileURLToPath(new URL('../assets/ddd-room-v1/studio.glb', import.meta.url));
const replay = new URL('../modules/ddd-studio-replay-v1.js', import.meta.url);
const engine = '853f353aa66215f02c9e70dbf18fd9b961a51577e37b53c15912149a6f6ad8ab';
const studio = '26b343a0e908e335884b8e28eec8f0bc798daf6942aabd84f8c9e295c1f722e7';
const schema = 'studio01/synthetic-replay/r5.1';
const hash = bytes => createHash('sha256').update(bytes).digest('hex');
const digest = obj => hash(JSON.stringify(obj));
const subjects = ['desk','monitorLeft','monitorRight'];
const group = [...subjects,'drawers','keyboard','lamp','deskPlant'];
const probes = ['asset','reference','evaluator','targets','layout','views','masks','previous','report','expectations'];
const names = ['right','left','stationary','bumped','coveredLeft','coveredRight'];

function freeze(obj) {
  if (obj && typeof obj === 'object') {
    for (const child of Object.values(obj)) freeze(child);
    Object.freeze(obj);
  }
  return obj;
}

// Synthetic coordinates and new observations every run. Only replay inputs
// cross the boundary. No GLB geometry, reserved directions or case names do.
function makeTrial() {
  const x = randomInt(-400, 401) / 1000;
  const objects = Object.fromEntries(group.map((id,i) => [id, {
    id, parentId: i ? 'desk' : null, position: [x + [0,-.32,.32,.5,0,-.68,.68][i], i ? 1 : .4, -1]
  }]));
  objects.desk.block = [x, -1, 1.8, .7];
  const trials = names.map(name => {
    const dx = name === 'right' ? randomInt(201,250)/1000 : name === 'left' ? -randomInt(201,250)/1000 : 0;
    const camera = name === 'bumped' ? randomInt(55,155)/1000 : 0;
    const hidden = name === 'coveredLeft' ? 'monitorLeft' : name === 'coveredRight' ? 'monitorRight' : null;
    const visible = subjects.filter(id => id !== hidden);
    const positions = Object.fromEntries(visible.map(id => {
      const [u,v,w] = objects[id].position;
      return [id, [u + dx + camera, v, w]];
    }));
    const landmarks = {nw:[camera,0,0], ne:[camera,0,0], sw:[camera,0,0]};
    const frames = [0,1].map(seq => ({seq, timeMs:seq * 100, positions, landmarks}));
    const decision = camera ? 'realign' : hidden ? 'unresolved' : dx ? 'propose' : 'unchanged';
    const expected = {
      decision, visible: camera ? [] : visible.slice(1),
      unresolved: camera ? subjects.slice(1) : hidden ? [hidden] : [],
      proposal: dx ? {delta:[dx,0,0], ids:group} : null, frameCount:2, firstMs:0, lastMs:100
    };
    return {name, id:randomUUID(), frames, expected};
  });
  for (let i = trials.length - 1; i > 0; i--) {
    const j = randomInt(i+1);
    [trials[i],trials[j]] = [trials[j],trials[i]];
  }
  const input = {draft:{kind:'draft', id:'studio01', objects}, cases:trials.map(({id,frames}) => ({id,frames}))};
  const views = [0,120,240].map(yaw => yaw + randomInt(5,80));
  const secret = {
    targets:subjects, layout:trials.map(t => t.expected.proposal?.delta ?? [0,0,0]),
    views, masks:trials.map(t => views.map(() => subjects.map(id => id === 'desk' || t.expected.visible.includes(id)))),
    previous:randomUUID(), report:randomUUID(),
    expectations:trials.map(({name,id,expected}) => ({name,id,expected}))
  };
  return freeze({input,secret,seal:digest({schema,engine,studio,input,secret})});
}

// This trusted supervisor runs in a child with a single readable file and no
// inherited environment. The replay module receives only JSON in a fresh realm.
async function supervise() {
  const {readFileSync, writeFileSync} = await import('node:fs');
  const {createHash} = await import('node:crypto');
  const {createContext, SourceTextModule} = await import('node:vm');
  const {default:assert} = await import('node:assert/strict');
  const {paths, input, engine} = JSON.parse(readFileSync(0, 'utf8'));
  for (const action of ['worker','child','fs.write']) assert.equal(process.permission.has(action), false);
  const denied = [];
  for (const [id,path] of Object.entries(paths)) {
    assert.throws(() => readFileSync(path), {code:'ERR_ACCESS_DENIED'});
    denied.push(id);
  }
  assert.throws(() => writeFileSync('probe', 'blocked'), {code:'ERR_ACCESS_DENIED'});
  const code = readFileSync('replay.mjs','utf8');
  const checksum = createHash('sha256').update(code).digest('hex');
  assert.equal(checksum, engine);
  const results = [];
  for (const {id, frames} of input.cases) {
    const context = createContext(Object.create(null), {codeGeneration:{strings:false,wasm:false}});
    const module = new SourceTextModule(code, {context});
    await module.link(() => {throw Error('Unexpected replay dependency');});
    const data = JSON.stringify({draft:input.draft,frames});
    const runner = new SourceTextModule([
      'import {replayStudio} from "replay";',
      'if ([typeof fetch,typeof WebSocket,typeof XMLHttpRequest,typeof process,typeof require,typeof Worker,',
      'typeof importScripts,typeof navigator,typeof MessagePort].some(k=>k!=="undefined")) throw Error("Host interface");',
      'const {draft,frames}=JSON.parse(' + JSON.stringify(data) + ');',
      'export default JSON.stringify(replayStudio(draft,frames));'
    ].join('\n'), {context});
    await runner.link(name => {
      assert.equal(name,'replay');
      return module;
    });
    await runner.evaluate({timeout:2000});
    results.push({id, actual:JSON.parse(runner.namespace.default)});
  }
  process.stdout.write(JSON.stringify({engine:checksum, denied, results}));
}

// Freeze the output before opening the answer key. Compare every required
// field. An empty result list, missing verdict or self-reported pass cannot win.
function grade(trial, packet) {
  const {input,secret,seal} = trial;
  assert.equal(digest({schema,engine,studio,input,secret}), seal);
  assert.deepEqual(Object.keys(packet).sort(), ['denied','engine','results']);
  const output = JSON.stringify(packet);
  assert.ok(!output.includes(secret.report) && !output.includes(secret.previous), 'Private marker in output');
  assert.equal(packet.engine, engine);
  assert.deepEqual(packet.denied, probes);
  assert.deepEqual(secret.targets, subjects);
  assert.equal(new Set(secret.views).size, 3);
  assert.equal(secret.masks.length, names.length);
  assert.deepEqual(secret.expectations.map(x => x.name).sort(), [...names].sort());
  assert.equal(new Set(input.cases.map(x => x.id)).size, names.length);
  assert.equal(input.cases.length, names.length);
  assert.equal(packet.results.length, names.length);
  const records = secret.expectations.map(({id,name,expected}, i) => {
    const observation = input.cases[i], answer = packet.results[i];
    assert.deepEqual(Object.keys(answer).sort(), ['actual','id']);
    assert.equal(observation.id, id);
    assert.equal(answer.id, id);
    const {reason,...actual} = answer.actual;
    assert.equal(typeof reason, 'string');
    assert.ok(reason.trim().length > 0);
    assert.deepEqual(actual, expected, name);
    return {name, id, input:digest(observation), expected, actual, verdict:'pass'};
  });
  const report = {schema, engine, studio, grader:hash(readFileSync(fileURLToPath(import.meta.url))),
    seal, output:digest(packet), records};
  return freeze({...report, receipt:digest(report)});
}

test('P1 synthetic isolation checks / independent replay verdicts, no reconstruction claim', () => {
  const trial = makeTrial();
  const root = realpathSync(mkdtempSync(join(tmpdir(), 'ddd-studio01-')));
  try {
    const stage = join(root,'replay'), grader = join(root,'grader');
    for (const dir of [stage,grader]) mkdirSync(dir,{mode:0o700});
    const script = join(stage,'replay.mjs');
    const code = readFileSync(replay,'utf8').replace(/\r\n/g,'\n');
    assert.equal(hash(code), engine, 'Review all replay changes before updating the source pin.');
    assert.equal(hash(readFileSync(source)), studio);
    const write = (path, data) => writeFileSync(path, data, {flag:'wx',mode:0o400});
    write(script, code);
    const paths = {asset:source, reference:fileURLToPath(new URL('../modules/ddd-studio-reference-v1.js', import.meta.url)),
      evaluator:fileURLToPath(import.meta.url)};
    for (const [key,value] of Object.entries(trial.secret)) {
      paths[key] = join(grader, key+'.json');
      write(paths[key], JSON.stringify(value));
    }
    const fileHashes = () => Object.values(paths).map(path => hash(readFileSync(path)));
    const original = fileHashes();
    const flags = [process.allowedNodeEnvironmentFlags.has('--permission') ? '--permission' : '--experimental-permission',
      '--allow-fs-read='+script,'--experimental-vm-modules','--disable-proto=throw',
      '--disallow-code-generation-from-strings','--no-warnings','--input-type=module','-e',
      'await ('+supervise.toString()+')()'];
    const raw = execFileSync(process.execPath, flags, {cwd:stage, env:{}, timeout:15000,
      input:JSON.stringify({paths,input:trial.input,engine}), encoding:'utf8', maxBuffer:32768});
    const packet = freeze(JSON.parse(raw));
    assert.deepEqual(fileHashes(), original);
    assert.equal(hash(readFileSync(script)), engine);
    assert.equal(hash(readFileSync(replay,'utf8').replace(/\r\n/g,'\n')), engine);
    const report = grade(trial, packet);
    assert.throws(() => {report.records[0].verdict = 'manual';}, TypeError);
    assert.throws(() => {packet.results[0].actual.visible.push('desk');}, TypeError);
    const {results} = packet;
    const bad = altered => assert.throws(() => grade(trial, {...packet,...altered}), assert.AssertionError);
    bad({engine:'unreviewed'});
    bad({pass:true});
    bad({denied:probes.slice(1)});
    bad({results:[]});
    bad({results:results.slice(1)});
    bad({results:[results[1], ...results.slice(1)]});
    const first = results[0];
    for (const change of [{decision:'failed',pass:true},{frameCount:0},{visible:undefined},
      {reason:trial.secret.previous},{reason:trial.secret.report}]) {
      bad({results:[{...first,actual:{...first.actual,...change}},...results.slice(1)]});
    }
    for (const key of ['expectations','targets','views','masks']) {
      const {input,secret} = structuredClone(trial);
      secret[key] = [];
      const seal = digest({schema,engine,studio,input,secret});
      assert.throws(() => grade({input,secret,seal},packet), assert.AssertionError);
    }
    assert.throws(() => grade(makeTrial(),packet), assert.AssertionError);
    console.log('R5 replay only /', report.records.length, 'independent verdicts /', probes.length,
      'denied read probes / receipt', report.receipt);
  } finally {
    rmSync(root,{recursive:true,force:true});
  }
});
