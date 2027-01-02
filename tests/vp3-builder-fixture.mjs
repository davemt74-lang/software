import {createHash} from 'node:crypto';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import {fileURLToPath} from 'node:url';
import {startMusicIntakeFixture} from './music-intake-fixture-v1.mjs';

const repository = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const sha = bytes => createHash('sha256').update(bytes).digest('hex');

// Exercise the authenticated site and the real catalog, metadata and private worker.
// Only login/session and legacy schema use fixture adapters. No customer files.
export async function startVp3BuilderFixture(seconds=1) {
  const f = await startMusicIntakeFixture();
  const storage = fs.mkdtempSync(path.join(os.tmpdir(), 'vp3-builder-private-'));
  const close = () => { f.close(); fs.rmSync(storage, {recursive:true, force:true}); };
  try {
    for (const file of ['vp3-builder.php', 'vp3-builder-navigation.js', 'api/vp3-builder.php', 'includes/vp3-builder-host.php',
      'includes/vp3-builder-core.php', 'includes/vp3-builder-page.php', 'includes/vp3-builder-shell.php', 'assets/vp3-builder',
      'vp3-claim.php','vp3-player.php','assets/vp3-player','includes/vp3-dispatch.php','includes/vp3-ownership-policy.php',
      'includes/vp3-orders.php','includes/vp3-production.php',
      'includes/vp3-bundles.php','includes/vp3-edition-history.php','assets/vp3m','assets/vp3m-guest.mjs',
      'assets/vendor/qrcode-generator-2.0.4.js']) {
      fs.cpSync(path.join(repository,file),path.join(f.root,file),{recursive:true});
    }
    fs.copyFileSync(path.join(f.root,'includes/workspace-sidebar-v82.php'),path.join(f.root,'includes/main-sidebar.php'));
    const worker = path.join(repository,'tools/vp3m/build-edition.mjs');
    const env = (name,value) => "putenv(base64_decode('" + Buffer.from(name+'='+value).toString('base64') + "'));\n";
    fs.appendFileSync(path.join(f.root,'includes/bootstrap.php'),
      env('VP3_BUILDER_STORAGE',storage) + env('VP3_BUILDER_WORKER',worker) + env('VP3_BUILDER_NODE',process.execPath)
      + "function vp3_participant_scope_v1(): ?array {return !empty($_SERVER['HTTP_X_PARTICIPANT']) ? ['id'=>1] : null;}\n");
    const audio = Buffer.alloc(44+96000*seconds);
    f.wav.copy(audio,0,0,44);
    audio.writeUInt32LE(audio.length-8,4);
    audio.writeUInt32LE(48000,24);
    audio.writeUInt32LE(96000,28);
    audio.writeUInt32LE(audio.length-44,40);
    const stored = '/uploads/artist-music/1/legacy.wav';
    fs.writeFileSync(path.join(f.root,stored),audio);
    f.execute('UPDATE music_assets_v1 SET sha256=?,byte_size=?,source_fingerprint=? WHERE workspace_id=1 AND stored_path=?',
      [sha(audio),audio.length,sha(JSON.stringify({path:stored,sha256:sha(audio),bytes:audio.length})),stored]);
    f.execute('DELETE FROM track_stems WHERE track_id=42');
    f.execute('DELETE FROM track_projects WHERE track_id=42');
    const headers = {'X-User':'11',Cookie:f.cookie,'X-VP3-Builder':f.csrf};
    return {...f, storage, headers, audio, close, page:'/vp3-builder.php?workspace=1',
      endpoint:'/api/vp3-builder.php?workspace=1', get logs() {return f.logs;}};
  } catch (error) { close(); throw error; }
}
