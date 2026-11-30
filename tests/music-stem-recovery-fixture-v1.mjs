import fs from 'node:fs';
import path from 'node:path';
import {createHash, randomBytes} from 'node:crypto';
import {fileURLToPath} from 'node:url';
import {musicSongFixture} from './music-song-metadata-api-v1.mjs';

const repository = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
export const stemRecoveryProtocol = 'vp3_stem_recovery_v1';

export function stemRecoveryFingerprint(bytes, chunkBytes = 65536) {
  const chunks = [];
  for (let offset = 0; offset < bytes.length; offset += chunkBytes) {
    chunks.push(createHash('sha256').update(bytes.subarray(offset, offset + chunkBytes)).digest('hex'));
  }
  return createHash('sha256').update(`vp3-file-v1\n${bytes.length}\n${chunkBytes}\n${chunks.join('\n')}`).digest('hex');
}

export function stemRecoveryDescriptor(name, bytes, chunkBytes = 65536) {
  return {name, size: bytes.length, fingerprint: stemRecoveryFingerprint(bytes, chunkBytes), chunk_bytes: chunkBytes};
}

/** Actual PHP v79 HTTP route, production parser/writers/permissions and PDO.
 * Only login/session and the pre-existing host schema are fixture adapters.
 */
export async function startStemRecoveryFixture() {
  if (process.env.VP3_PHP_BINARY && !process.env.PHP_BINARY) process.env.PHP_BINARY = process.env.VP3_PHP_BINARY;
  const f = await musicSongFixture();
  let complete = false;
  try {
    for (const name of [
      'api/stem-direct-v79.php', 'includes/music-stem-recovery-v1.php',
      'includes/music-import-upload-limits-v1.php', 'includes/music-project-import.php',
      'includes/stems.php', 'includes/music-intake-v1.php',
    ]) {
      const dest = path.join(f.root, name);
      fs.mkdirSync(path.dirname(dest), {recursive: true});
      fs.copyFileSync(path.join(repository, name), dest);
    }
    fs.appendFileSync(path.join(f.root, 'includes/bootstrap.php'), `
$GLOBALS['musicSongTestPermissionResolver'] = static fn(string $permission, ?array $user): bool =>
    $user !== null && in_array($permission, ['account.access','chat.access'], true);
require_once __DIR__.'/stems.php';
require_once __DIR__.'/music-import-upload-limits-v1.php';
require_once __DIR__.'/music-stem-recovery-v1.php';
if (!function_exists('require_login')) {
    function require_login(): void {
        if (!current_user()) { http_response_code(401); header('Content-Type: application/json'); echo json_encode(['ok'=>false,'error'=>'Sign in to continue.']); exit; }
    }
}
`);
    const extra = {
      track_projects: {
        source_zip_name: 'TEXT', rpp_file_name: 'TEXT', rpp_file_path: "TEXT DEFAULT ''",
        tempo_bpm: 'REAL', time_signature: 'TEXT', project_sample_rate: 'INTEGER',
        media_sample_rate: 'INTEGER', project_start_seconds: 'REAL', master_plugin_chain_json: 'TEXT',
        imported_by_user_id: 'INTEGER', imported_at: 'TEXT',
      },
      track_stems: {
        stem_name: 'TEXT', stem_role: 'TEXT', file_path: "TEXT DEFAULT ''", source_track_name: 'TEXT',
        channels: 'INTEGER', sample_rate: 'INTEGER', bit_depth: 'INTEGER', rpp_track_guid: 'TEXT',
        rpp_volume: 'REAL', rpp_pan: 'REAL', rpp_fx_summary: 'TEXT', plugin_chain_json: 'TEXT',
        duration_seconds: 'REAL', start_offset_seconds: 'REAL', sort_order: 'INTEGER DEFAULT 0',
        instrument: 'TEXT', is_active: 'INTEGER DEFAULT 1', updated_at: 'TEXT DEFAULT CURRENT_TIMESTAMP',
      },
    };
    for (const [table, columns] of Object.entries(extra)) {
      for (const [name, type] of Object.entries(columns)) {
        const sql = `ALTER TABLE ${table} ADD COLUMN ${name} ${type}`;
        // SQLite cannot add a nonconstant default to an already populated table.
        f.run(`db()->exec(${JSON.stringify(sql.replace('DEFAULT CURRENT_TIMESTAMP', ''))});`);
      }
    }
    f.run("db()->exec('CREATE UNIQUE INDEX stem_recovery_one_project_fixture ON track_projects(track_id)'); music_song_metadata_v1_install(db()); music_stem_recovery_schema_v1(db());");
    fs.mkdirSync(path.join(f.root, 'private'), {recursive: true});
    const query = (sql, params = []) => JSON.parse(f.run(`$q=db()->prepare(${JSON.stringify(sql)});$q->execute(json_decode(${JSON.stringify(JSON.stringify(params))},true));echo json_encode($q->fetchAll(PDO::FETCH_ASSOC),JSON_THROW_ON_ERROR);`));
    const execute = (sql, params = []) => f.run(`$q=db()->prepare(${JSON.stringify(sql)});$q->execute(json_decode(${JSON.stringify(JSON.stringify(params))},true));`);
    const createSong = (title = 'Recovery fixture song') => JSON.parse(f.run(`
$input=['workspace_id'=>1,'title'=>${JSON.stringify(title)},'visibility'=>'admin','is_published'=>0,'metadata_revision'=>0,'request_key'=>'recovery-'.bin2hex(random_bytes(16)), 'music_metadata'=>music_song_test_metadata()];
$id=music_catalog_write(db(),1,current_user(),'track','save',$input,[]); $row=artist_music_v185_track(db(),1,$id); echo json_encode(['catalog_track_id'=>$id,'source_track_id'=>(int)$row['source_track_id']],JSON_THROW_ON_ERROR);`));
    const target = (overrides = {}) => {
      const song = overrides.track_id ? null : createSong();
      return {workspace_id: 1, track_id: song?.source_track_id ?? song?.id, catalog_id: song?.catalog_track_id, upload_id: randomBytes(16).toString('hex'), ...overrides};
    };
    const audio = Buffer.alloc(44 + 200000);
    f.wav.copy(audio, 0, 0, 44);
    audio.writeUInt32LE(audio.length - 8, 4);
    audio.writeUInt32LE(audio.length - 44, 40);
    for (let i = 44; i < audio.length; i++) audio[i] = (i * 7) % 251;
    const rpp = Buffer.from('<REAPER_PROJECT 0.1 7.0\nTEMPO 123 4 4\nSAMPLERATE 8000\n<TRACK {00000000-0000-0000-0000-000000000001}\nNAME "Piano"\n<ITEM\nPOSITION 0\nLENGTH 12.5\n<SOURCE WAVE\nFILE "Piano.wav"\n>\n>\n>\n>\n');
    const zipBytes = Buffer.from('fixture package identity; client ZIP parsing is qualified separately');
    const descriptors = {
      zip: stemRecoveryDescriptor('Session.zip', zipBytes),
      files: [stemRecoveryDescriptor('Piano.wav', audio)],
      rpp: stemRecoveryDescriptor('Session.rpp', rpp),
    };
    const request = async (t, action, fields = {}, {user = 11, token = f.csrf, operationKey = action, bytes, headers = {}, raw = false} = {}) => {
      const body = new FormData();
      const values = {csrf_token: token, recovery_protocol: stemRecoveryProtocol, workspace_id: t.workspace_id, track_id: t.track_id, upload_id: t.upload_id, action, ...fields};
      if (!['probe', 'status', 'list'].includes(action) && operationKey !== null) values.operation_key = operationKey;
      for (const [name, value] of Object.entries(values)) if (value !== undefined && value !== null) body.set(name, String(value));
      if (bytes !== undefined) body.set('chunk', new Blob([bytes]), 'chunk.bin');
      const response = await fetch(f.base + '/api/stem-direct-v79.php', {
        method: 'POST', headers: {'X-User': String(user), Cookie: f.cookie, Accept: 'application/json', ...headers}, body,
      });
      if (raw) return response;
      const data = await f.json(response);
      return {status: response.status, data};
    };
    const checked = async promise => {
      const result = await promise;
      if (result.status !== 200 || !result.data.ok) throw new Error(`Stem recovery HTTP ${result.status}: ${JSON.stringify(result.data)}\n${f.logs}`);
      return result.data;
    };
    const reviewedTargets = new Map();
    const init = async (t, {manifest = descriptors, fields = {}, ...options} = {}) => {
      if(!reviewedTargets.has(t.upload_id)){
        const probe=await checked(request(t,'probe',{},options));
        reviewedTargets.set(t.upload_id,{target_revision:probe.target_revision,replace_existing:probe.has_existing_project?1:0});
      }
      return request(t, 'init', {
      zip_json: JSON.stringify(manifest.zip), files_json: JSON.stringify(manifest.files),
      has_rpp: manifest.rpp ? 1 : 0, require_rpp: manifest.rpp ? 1 : 0,
      ...(manifest.rpp ? {rpp_size: manifest.rpp.size, rpp_name: manifest.rpp.name, rpp_fingerprint: manifest.rpp.fingerprint, rpp_chunk_bytes: manifest.rpp.chunk_bytes} : {}), ...reviewedTargets.get(t.upload_id), ...fields,
      }, options);
    };
    const chunk = (t, kind, index, {bytes, descriptor, ...options} = {}) => {
      const source = kind === 'rpp' ? rpp : audio;
      descriptor ??= kind === 'rpp' ? descriptors.rpp : descriptors.files[0];
      return request(t, kind === 'rpp' ? 'rpp_chunk' : 'file_chunk', {
        ...(kind === 'rpp' ? {} : {file_index: 0}), chunk_index: index,
        total_chunks: Math.ceil(descriptor.size / descriptor.chunk_bytes), chunk_bytes: descriptor.chunk_bytes,
      }, {operationKey: `${kind}-0-${index}`, bytes: bytes ?? source.subarray(index * descriptor.chunk_bytes, (index + 1) * descriptor.chunk_bytes), ...options});
    };
    const upload = async t => {
      for (let i = 0; i < Math.ceil(audio.length / descriptors.files[0].chunk_bytes); i++) await checked(chunk(t, 'file', i));
      await checked(chunk(t, 'rpp', 0));
    };
    const prepare = async t => {
      await checked(request(t, 'meta', {rpp_meta_json: JSON.stringify({project_name: 'Saved recovery project', tempo_bpm: 123, time_signature: '4/4', project_sample_rate: 8000, file_map: {'piano.wav': {track_name: 'Piano', track_guid: '{00000000-0000-0000-0000-000000000001}', position: 0, length: 12.5, role: 'instrument', instrument: 'Piano', volume: 0.8, pan: 0}}})}));
      return checked(request(t, 'review_prepare'));
    };
    const approve = (t, prepared) => checked(request(t, 'review', {review_json: JSON.stringify(prepared.review ?? prepared)}));
    const save = async (t, {finish = true} = {}) => {
      for (const action of ['save_open', 'save_rpp', 'save_db']) await checked(request(t, action));
      for (const action of ['row_add', 'file_place']) await checked(request(t, action, {file_index: 0}));
      return finish ? checked(request(t, 'save_finish')) : checked(request(t, 'status'));
    };
    complete = true;
    return {...f, get logs() {return f.logs;}, query, execute, createSong, target, audio, rpp, zipBytes, descriptors, request, checked, init, chunk, upload, prepare, approve, save,
      directory: t => path.join(f.root, 'private/direct-stem-recovery-v1/u11', t.upload_id)};
  } finally {
    if (!complete) f.close();
  }
}
