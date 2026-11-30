import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import {randomBytes} from 'node:crypto';
import {startStemRecoveryFixture, stemRecoveryDescriptor} from './music-stem-recovery-fixture-v1.mjs';

const f = await startStemRecoveryFixture();
let checks = 0;
const same = (a, b, message) => {assert.deepEqual(a, b, message); checks++;};
const yes = (value, message) => {assert.ok(value, message); checks++;};
const expect = async (promise, status = 200, message = 'Actual recovery request') => {
  const result = await promise;
  same(result.status, status, `${message}: ${JSON.stringify(result.data)}\n${f.logs}`);
  same(result.data.ok, status === 200, message + ' success flag');
  return result.data;
};
const state = t => f.query('SELECT * FROM music_stem_recovery_v1 WHERE id=?', [t.upload_id])[0];
const projectRows = t => f.query('SELECT * FROM track_projects WHERE track_id=? ORDER BY id', [t.track_id]);
const stemRows = t => f.query('SELECT * FROM track_stems WHERE track_id=? ORDER BY id', [t.track_id]);
const contentSnapshot = t => ({
  track: f.query('SELECT * FROM tracks WHERE id=?', [t.track_id]),
  catalog: f.query('SELECT * FROM artist_catalog_tracks_v181 WHERE id=?', [t.catalog_id]),
  recording: f.query('SELECT * FROM music_recordings_v1 WHERE catalog_track_id=?', [t.catalog_id]),
  work: f.query('SELECT * FROM music_works_v1 ORDER BY work_id'),
  assets: f.query('SELECT * FROM music_assets_v1 ORDER BY asset_id'),
  history: f.query('SELECT * FROM track_play_sessions ORDER BY id'),
  playlists: f.query('SELECT * FROM playlist_tracks ORDER BY track_id'),
});
const ready = async t => {await expect(f.init(t)); await f.upload(t); const review = await f.prepare(t); await f.approve(t, review); return review;};

try {
  const t = f.target();
  await expect(f.request(t, 'status'), 404, 'Unknown owner upload');
  await expect(f.request(t, 'probe', {}, {user: 0}), 401, 'Anonymous');
  await expect(f.request(t, 'probe', {}, {user: 14}), 403, 'Foreign workspace owner');
  await expect(f.request({...t, workspace_id: 2}, 'probe'), 403, 'Explicit wrong workspace');
  await expect(f.request(t, 'probe', {}, {token: 'wrong'}), 419, 'Current CSRF');
  f.execute('DROP TABLE music_stem_recovery_operations_v1');
  await expect(f.request(t, 'probe'), 503, 'Missing explicit upgrade');
  same(f.query("SELECT name FROM sqlite_master WHERE name='music_stem_recovery_operations_v1'"), [], 'API did not install its own schema');
  f.run('music_stem_recovery_schema_v1(db());');
  const probe = await expect(f.request(t, 'probe'));
  yes(probe.max_chunk_bytes >= 65536 && probe.lease_seconds === 604800, 'Host-aware bounded upload contract');
  const first = await expect(f.init(t));
  same(first.recovery.status, 'uploading', 'New manifest is actionable');
  same(first.owner_user_id, 11, 'Server-owned actor identity');
  same(first.workspace_id, 1, 'Server-owned workspace identity');
  same(first.track_id, t.track_id, 'Canonical production identity');
  const originalLease = state(t).expires_at;
  const initAgain = await expect(f.init(t));
  yes(initAgain.replayed, 'Lost initialization response reuses original upload');
  same(state(t).expires_at, originalLease, 'Initialization retry does not renew lease');
  const changed = structuredClone(f.descriptors);
  changed.zip.name = 'Other.zip';
  await expect(f.init(t, {manifest: changed}), 409, 'Upload identity binds exact package');
  await expect(f.request(t, 'init', {zip_json: '{}', files_json: '[]', has_rpp: '0', require_rpp: '0', injected: 'field'}), 422, 'Undeclared fields');
  const beforeReads = f.snapshot();
  const status = await expect(f.request(t, 'status'));
  const listing = await expect(f.request(t, 'list'));
  same(f.snapshot(), beforeReads, 'Status/list are read-only, including expiry');
  same(listing.items.map(x => x.session_id), [t.upload_id], 'Exact owner/workspace/track list');
  same(status.recovery.manifest.files, f.descriptors.files, 'Frozen public descriptors returned');
  yes(!JSON.stringify(status).includes('PRIVATE-AGREEMENT') && !JSON.stringify(status).includes(f.root), 'Projection excludes rights notes and server paths');
  await expect(f.request(t, 'status', {}, {user: 12}), 404, 'Same-workspace manager cannot read another owner upload');

  const firstChunk = await expect(f.chunk(t, 'file', 0));
  same(firstChunk.recovery.files[0].written, 65536, 'First durable chunk offset');
  const chunkPath = path.join(f.directory(t), 'stem-000.wav');
  const chunkReceipt = await expect(f.chunk(t, 'file', 0));
  yes(chunkReceipt.replayed, 'Lost chunk acknowledgement returns durable receipt');
  same(fs.statSync(chunkPath).size, 65536, 'Replay does not append duplicate bytes');
  const wrongBytes = Buffer.from(f.audio.subarray(0, 65536)); wrongBytes[100] ^= 1;
  await expect(f.chunk(t, 'file', 0, {bytes: wrongBytes}), 409, 'Same operation key rejects different bytes');
  await expect(f.chunk(t, 'file', 0, {bytes: wrongBytes, operationKey: 'different-content'}), 409, 'New key cannot replace acknowledged chunk bytes');
  await expect(f.chunk(t, 'file', 0, {operationKey: 'duplicate-chunk-new-key'}));
  same(fs.statSync(chunkPath).size, 65536, 'Content-verified duplicate also preserves offset');
  await expect(f.chunk(t, 'file', 2), 409, 'Out-of-order chunk');
  await expect(f.chunk(t, 'file', 1, {bytes: Buffer.alloc(4)}), 422, 'Wrong chunk length');
  await expect(f.request(t, 'file_chunk', {file_index: 0, chunk_index: 1, total_chunks: 4, chunk_bytes: 65536}), 422, 'Actual multipart bytes required');
  const paused = await expect(f.request(t, 'pause', {}, {operationKey: 'pause-intent-1'}));
  same(paused.recovery.status, 'paused', 'Explicit pause is durable');
  await expect(f.chunk(t, 'file', 1), 409, 'Paused upload does not progress');
  await expect(f.request(t, 'resume', {}, {operationKey: 'resume-intent-1'}));
  same(state(t).expires_at, originalLease, 'Pause/resume do not extend absolute lease');

  // Real file bytes are written before SQLite aborts state/receipt commit.
  f.execute(`CREATE TRIGGER fail_recovery_chunk_ack BEFORE UPDATE OF state_json ON music_stem_recovery_v1 WHEN OLD.id='${t.upload_id}' BEGIN SELECT RAISE(ABORT,'fixture:lost-state-commit'); END`);
  const injected = await expect(f.chunk(t, 'file', 1), 503, 'Chunk bytes before acknowledgement commit');
  yes(!injected.error.includes('fixture:'), 'Unexpected storage failure is safely reported');
  same(JSON.parse(state(t).state_json).files[0].written, 65536, 'Failed state commit preserves durable offset');
  same(fs.statSync(chunkPath).size, 131072, 'Failure actually occurred after bytes reached staging');
  f.execute('DROP TRIGGER fail_recovery_chunk_ack');
  fs.appendFileSync(chunkPath, Buffer.from('unacknowledged tail'));
  await expect(f.chunk(t, 'file', 1));
  same(fs.readFileSync(chunkPath), f.audio.subarray(0, 131072), 'Retry truncates all unacknowledged tail before copying exact bytes');
  for (let i = 2; i < 4; i++) await expect(f.chunk(t, 'file', i));
  await expect(f.chunk(t, 'rpp', 0));
  same(fs.readFileSync(chunkPath), f.audio, 'All staged audio bytes independently match original');
  same(fs.readFileSync(path.join(f.directory(t), 'project.rpp')), f.rpp, 'Original REAPER file is preserved');
  const review = await f.prepare(t);
  same(review.recovery.review_approved, false, 'Parsing is distinct from owner review');
  await expect(f.request(t, 'save_open'), 409, 'Save needs explicit reviewed confirmation');
  review.review.track.title = 'Must not overwrite canonical song';
  review.review.track.mood = 'Must not overwrite mood';
  await f.approve(t, review);
  const preserved = contentSnapshot(t);
  await expect(f.request(t, 'save_open'));
  await expect(f.request(t, 'save_rpp'));
  const databaseStage = await expect(f.request(t, 'save_db'));
  const projectsBeforeRetry = projectRows(t);
  same(projectsBeforeRetry[0].workspace_id, 1, 'New production project has canonical workspace scope');
  await expect(f.request(t, 'save_db'));
  same(projectRows(t), projectsBeforeRetry, 'Lost project-stage reply creates one project');
  same(databaseStage.recovery.stage, 'save_db', 'Recovery reports the precise next stage');
  const row = await expect(f.request(t, 'row_add', {file_index: 0}));
  const stagedRows = stemRows(t);
  same(stagedRows[0].workspace_id, 1, 'New inactive stem has canonical workspace scope');
  await expect(f.request(t, 'row_add', {file_index: 0}));
  same(stemRows(t), stagedRows, 'Lost row-stage reply creates one inactive row');
  same(row.recovery.pending_index, 0, 'Exact pending row is recoverable');
  await expect(f.request(t, 'file_place', {file_index: 0}));
  await expect(f.request(t, 'file_place', {file_index: 0}));
  same(stemRows(t).length, 1, 'Lost placement reply cannot duplicate rows');
  same(stemRows(t)[0].is_active, 0, 'Staged media is not active before final commit');
  const prefinish = state(t);
  f.execute(`CREATE TRIGGER fail_recovery_final BEFORE UPDATE OF status ON music_stem_recovery_v1 WHEN OLD.id='${t.upload_id}' AND NEW.status='complete' BEGIN SELECT RAISE(ABORT,'fixture:lost-final-commit'); END`);
  await expect(f.request(t, 'save_finish'), 503, 'Atomic activation and receipt failure');
  same(stemRows(t)[0].is_active, 0, 'Failed receipt commit rolls back media activation');
  same(state(t), prefinish, 'Failed final commit retains exact resumable state');
  yes(fs.existsSync(f.directory(t)), 'Rollback keeps staged originals for retry');
  f.execute('DROP TRIGGER fail_recovery_final');
  const finished = await expect(f.request(t, 'save_finish'));
  same(finished.recovery.status, 'complete', 'Final durable completion');
  same(finished.recovery.receipt.catalog_track_id, t.catalog_id, 'Receipt keeps canonical catalog identity');
  same(finished.recovery.receipt.track_id, t.track_id, 'Receipt keeps production identity');
  same(contentSnapshot(t), preserved, 'Import preserves all canonical song metadata, publication, assets, history and playlists');
  same(stemRows(t)[0].is_active, 1, 'Exactly one active imported stem');
  same(fs.readFileSync(path.join(f.root, stemRows(t)[0].file_path)), f.audio, 'Active media bytes match verified source');
  yes(!fs.existsSync(f.directory(t)), 'Successful commit cleans staging after durable receipt');
  const afterComplete = f.snapshot();
  const replayed = await expect(f.request(t, 'save_finish'));
  same(f.snapshot(), afterComplete, 'Lost final response replays without any database mutation');
  same(replayed.recovery.receipt, finished.recovery.receipt, 'Original final receipt is stable');
  const newKeyReplay = await expect(f.request(t, 'save_finish', {}, {operationKey: 'finish-after-reload'}));
  same(newKeyReplay.recovery.receipt, finished.recovery.receipt, 'Reload with a new transport key preserves original result');
  f.execute('UPDATE music_stem_recovery_v1 SET expires_at=1 WHERE id=?', [t.upload_id]);
  const completedAfterLease = await expect(f.request(t, 'save_finish'));
  same(completedAfterLease.recovery.receipt, finished.recovery.receipt, 'Completed receipt outlives staging lease');
  await expect(f.request(t, 'abort'));
  same(stemRows(t)[0].is_active, 1, 'Cancel after completion cannot delete imported media');
  f.execute('UPDATE users SET is_active=0 WHERE id=11');
  await expect(f.request(t, 'save_finish'), 401, 'Completed retry still requires current active account');
  f.execute('UPDATE users SET is_active=1 WHERE id=11');
  f.execute("UPDATE tracks SET title='Edited after import' WHERE id=?", [t.track_id]);
  const changedReceipt = await expect(f.request(t, 'status'));
  same(changedReceipt.recovery.receipt.available, false, 'Saved result explains later target changes');
  same(changedReceipt.recovery.receipt.completed_at, finished.recovery.receipt.completed_at, 'Availability does not rewrite completion date');

  // A cancelled replacement owns only its new inactive rows/files.
  const replacement = {...t, upload_id: randomBytes(16).toString('hex')};
  const activeBeforeReplacement = stemRows(t);
  const projectBeforeReplacement = projectRows(t);
  await expect(f.init(replacement, {fields: {replace_existing: 0}}), 409, 'Current existing project needs explicit replacement confirmation');
  same(state(replacement), undefined, 'Unconfirmed replacement creates no staging identity');
  await ready(replacement);
  await f.save(replacement, {finish: false});
  const replacementState = JSON.parse(state(replacement).state_json);
  const orphanCopy = path.join(f.root, replacementState.save.project_path + '.recovery.tmp');
  fs.writeFileSync(orphanCopy, 'copy interrupted before rename');
  yes(stemRows(t).some(x => x.is_active === 0), 'Replacement actually staged inactive media');
  await expect(f.request(replacement, 'abort'));
  same(stemRows(t), activeBeforeReplacement, 'Cancel preserves all prior active media');
  same(projectRows(t), projectBeforeReplacement, 'Cancel preserves existing project');
  yes(fs.existsSync(path.join(f.root, activeBeforeReplacement[0].file_path)), 'Cancel preserves referenced active file');
  yes(!fs.existsSync(orphanCopy), 'Cancel finds deterministic orphan copy before its state acknowledgement');
  same(state(replacement).status, 'cancelled', 'Cancellation remains rediscoverable');
  await expect(f.request(replacement, 'resume', {}, {operationKey: 'resume-cancelled'}), 410, 'Cancelled session cannot resume');

  const expired = f.target();
  await expect(f.init(expired)); await expect(f.chunk(expired, 'file', 0));
  f.execute('UPDATE music_stem_recovery_v1 SET expires_at=1 WHERE id=?', [expired.upload_id]);
  const expiredBeforeRead = f.snapshot();
  same((await expect(f.request(expired, 'status'))).recovery.status, 'expired', 'Read explains expired staging');
  same(f.snapshot(), expiredBeforeRead, 'Expired status read remains read-only');
  await expect(f.chunk(expired, 'file', 1), 410, 'Expired staging cannot write more bytes');
  await expect(f.request(expired, 'probe'));
  same(state(expired).status, 'expired', 'Bounded cleanup retains expired tombstone');
  yes(!fs.existsSync(f.directory(expired)), 'Bounded cleanup removes only expired staging');
  same(f.query('SELECT id FROM tracks WHERE id=?', [expired.track_id]).length, 1, 'Expiry does not delete the completed canonical song');

  const stale = f.target(); await ready(stale);
  f.execute("UPDATE artist_catalog_tracks_v181 SET title='Concurrent catalog edit' WHERE id=?", [stale.catalog_id]);
  const beforeStale = f.snapshot();
  same((await expect(f.request(stale, 'status'))).recovery.status, 'stale', 'Current catalog edit invalidates staged baseline');
  await expect(f.request(stale, 'save_open'), 409, 'Stale upload cannot replace newer project');
  same(f.snapshot(), beforeStale, 'Stale save changes no database rows');
  await expect(f.request(stale, 'abort'));

  const confirmationRace = f.target();
  const beforeConfirmation = await expect(f.request(confirmationRace, 'probe'));
  f.execute("UPDATE tracks SET title='Changed while confirmation was open' WHERE id=?", [confirmationRace.track_id]);
  await expect(f.init(confirmationRace, {fields: {target_revision: beforeConfirmation.target_revision}}), 409, 'Project review revision is rechecked under mutation lock');
  same(state(confirmationRace), undefined, 'Confirmation race creates neither staging nor project');

  const cleanupRetry = f.target(); await ready(cleanupRetry); await f.save(cleanupRetry, {finish: false});
  f.execute(`CREATE TRIGGER fail_recovery_cleanup BEFORE UPDATE OF cleaned_at ON music_stem_recovery_v1 WHEN OLD.id='${cleanupRetry.upload_id}' BEGIN SELECT RAISE(ABORT,'fixture:cleanup-marker'); END`);
  const durable = await expect(f.request(cleanupRetry, 'save_finish'));
  same(state(cleanupRetry).status, 'complete', 'Cleanup-marker failure does not undo committed import');
  same(state(cleanupRetry).cleaned_at, null, 'Pending cleanup survives in durable terminal row');
  const pendingBeforeRead = f.snapshot();
  await expect(f.request(cleanupRetry, 'status'));
  same(f.snapshot(), pendingBeforeRead, 'Reading a completed result does not perform cleanup mutation');
  f.execute('DROP TRIGGER fail_recovery_cleanup');
  const cleanedReplay = await expect(f.request(cleanupRetry, 'save_finish'));
  yes(state(cleanupRetry).cleaned_at > 0, 'Mutation replay finishes durable pending cleanup');
  same(cleanedReplay.recovery.receipt, durable.recovery.receipt, 'Cleanup retry retains original completion receipt');
  same(stemRows(cleanupRetry).filter(x => x.is_active).length, 1, 'Cleanup retry does not repeat activation');

  const brokenScope = f.target(); await ready(brokenScope); await f.save(brokenScope, {finish: false});
  f.execute('UPDATE track_projects SET workspace_id=2 WHERE track_id=?', [brokenScope.track_id]);
  await expect(f.request(brokenScope, 'save_finish'), 409, 'Foreign project workspace cannot be activated');
  same(stemRows(brokenScope)[0].is_active, 0, 'Invalid project scope preserves uncommitted inactive rows');
  f.execute('UPDATE track_projects SET workspace_id=1 WHERE track_id=?', [brokenScope.track_id]);
  await expect(f.request(brokenScope, 'abort'));

  const corrupt = f.target(); await ready(corrupt);
  const storedPath = path.join(f.directory(corrupt), 'stem-000.wav');
  const corruptBytes = fs.readFileSync(storedPath); corruptBytes[1000] ^= 1; fs.writeFileSync(storedPath, corruptBytes);
  await expect(f.request(corrupt, 'save_open'), 409, 'Physical byte corruption after review is detected');
  same(projectRows(corrupt), [], 'Corrupt staging cannot create a project');
  await expect(f.request(corrupt, 'abort'));

  const mismatch = f.target();
  const badManifest = structuredClone(f.descriptors); badManifest.files[0].fingerprint = '0'.repeat(64);
  await expect(f.init(mismatch, {manifest: badManifest}));
  for (let i = 0; i < 3; i++) await expect(f.chunk(mismatch, 'file', i));
  await expect(f.chunk(mismatch, 'file', 3), 409, 'Frozen fingerprint verifies actual received chunks');
  same(JSON.parse(state(mismatch).state_json).files[0].written, 3 * 65536, 'Failed final hash preserves only acknowledged earlier chunks');
  await expect(f.request(mismatch, 'abort'));

  const producer = f.target();
  f.execute('UPDATE tracks SET producer_user_id=13 WHERE id=?', [producer.track_id]);
  await expect(f.init(producer, {user: 13}), 200, 'Assigned producer can manage exact production target');
  f.execute('DELETE FROM artist_team_members WHERE artist_user_id=11 AND member_user_id=13');
  await expect(f.request(producer, 'status', {}, {user: 13}), 403, 'Producer revocation blocks saved private progress');
  await expect(f.request(producer, 'resume', {}, {user: 13}), 403, 'Revoked producer cannot resume');
  f.execute("INSERT INTO artist_team_members VALUES(11,13,'producer')");
  await expect(f.request(producer, 'abort', {}, {user: 13}));
  const invalid = f.target();
  const traversal = structuredClone(f.descriptors); traversal.files[0].name = '../Piano.wav';
  await expect(f.init(invalid, {manifest: traversal}), 422, 'Manifest cannot select a storage path');
  const rppBad = Buffer.from('This is not a REAPER project');
  const badRppManifest = {...f.descriptors, rpp: stemRecoveryDescriptor('Session.rpp', rppBad)};
  await expect(f.init(invalid, {manifest: badRppManifest}));
  await expect(f.chunk(invalid, 'rpp', 0, {bytes: rppBad, descriptor: badRppManifest.rpp}), 422, 'REAPER signature is validated independently of fingerprint');
  await expect(f.request(invalid, 'abort'));
  yes(!/PHP (?:Warning|Fatal|Parse error)/.test(f.logs), 'No PHP warnings/fatals in actual requests');
  console.log(`MUSIC_STEM_RECOVERY_API_V1=PASS (${checks} checks; zero skips; real PHP HTTP and multipart)`);
} finally {f.close();}
