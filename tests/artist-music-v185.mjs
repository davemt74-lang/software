import fs from 'node:fs';
import assert from 'node:assert/strict';

const read = p => fs.readFileSync(p,'utf8');
const helper=read('includes/artist-music-v185.php');
const routing=read('includes/artist-admin-routing-v185.php');
const admin=read('admin/artist-music.php')+read('includes/music-catalog.php')+read('includes/music-song-metadata-v1.php')+read('includes/music-song-metadata-form-v1.php');
assert.match(read('admin/artist-music.php'),/music_catalog_write/);
const audio=read('artist-track-audio.php')+read('includes/music-media.php')+read('includes/artist-music-v185.php');
const image=read('artist-music-image.php')+read('includes/artist-music-v185.php')+read('includes/music-media.php');
const profile=read('profile.php');
const discoveryProfile=read('includes/music-discovery-profile-v1.php');
const profileRuntime=read('includes/profile-agent.php');
const bootstrap=read('includes/bootstrap.php');
const upgrade=read('upgrade.php');
const deny=read('uploads/artist-music/.htaccess');
const workflow=read('.github/workflows/recovery-baseline.yml');

for(const field of ['album_id','description','genre','duration_seconds','track_number','cover_photo_id']){
  assert.match(helper,new RegExp(`column_exists\\('artist_catalog_tracks_v181','${field}'\\)`),`track schema checks ${field}`);
}
for(const field of ['cover_photo_id','sort_order']) assert.match(helper,new RegExp(`column_exists\\('artist_catalog_albums_v181','${field}'\\)`));
assert.match(helper,/idx_artist_track_album_v185/);
assert.match(helper,/is_uploaded_file/);
assert.match(helper,/\['mp3','m4a','wav','ogg'\]/);
assert.match(helper,/finfo_open/);
assert.match(helper,/uploads\/artist-music\/'\.\$workspaceId/);
assert.match(helper,/move_uploaded_file/);
assert.match(helper,/WHERE id=\? AND workspace_id=\? LIMIT 1/);
assert.match(helper,/Choose a cover image from this Music Workspace Media Library/);
assert.match(helper,/Choose an album from this Music Workspace/);
assert.match(helper,/artist_user_id/);
assert.match(deny,/Require all denied|Deny from all/);

assert.match(admin,/music_workspace_resources_v330_resolve_active/);
assert.match(admin,/music_workspace_resources_v330_can_manage\(\$pdo,\$workspaceId,'tracks',\$user\)/);
assert.match(admin,/music_workspace_resources_v330_can_manage\(\$pdo,\$workspaceId,'albums',\$user\)/);
assert.match(admin,/verify_csrf\(\)/);
assert.match(admin,/name="audio_file"/);
assert.match(admin,/name="album_id"/);
assert.match(admin,/name="cover_photo_id"/);
assert.match(admin,/name="track_number"/);
assert.match(admin,/name="duration_seconds"/);
assert.match(admin,/name="genre"/);
assert.match(admin,/name="is_published"/);
assert.match(admin,/artist_media_v182_picker/);
assert.match(admin,/artist_music_v185_validate_album/);
assert.match(admin,/artist_music_v185_validate_photo/);
assert.match(admin,/UPDATE artist_catalog_tracks_v181 SET is_published=0 WHERE workspace_id=\? AND id=\?/);
assert.match(admin,/music_song_metadata_v1_archive/);
assert.match(admin,/UPDATE artist_catalog_tracks_v181 SET .* WHERE id=\? AND workspace_id=\?/s);
assert.match(admin,/UPDATE artist_catalog_albums_v181 SET .* WHERE id=\? AND workspace_id=\?/s);
assert.match(admin,/UPDATE artist_catalog_tracks_v181 SET album_id=NULL,album='' WHERE workspace_id=\? AND album_id=\?/);
assert.match(admin,/name="workspace_id"/); // Explicit selection is re-authorized by the shared writer.
assert.doesNotMatch(admin,/name="audio_path"/);
assert.doesNotMatch(admin,/name="cover_path"/);
assert.match(admin,/INSERT INTO artist_catalog_albums_v181 \(workspace_id,title,release_date,description,cover_photo_id/);

assert.match(audio,/artist_music_v185_public_track/);
assert.match(audio,/artist_music_v185_owned_path/);
assert.match(audio,/HTTP_RANGE/);
assert.match(audio,/Content-Range: bytes/);
assert.match(audio,/Accept-Ranges: bytes/);
assert.match(audio,/X-Content-Type-Options: nosniff/);
assert.match(image,/artist_media_v182_resolve_photo_file/);
assert.match(image,/artist_music_v185_can_view/);
assert.match(image,/cover_photo_id/);
assert.match(image,/X-Content-Type-Options: nosniff/);

// Public music now uses the canonical recording projection, retaining current
// catalog/backing publication checks and exact audio/cover destinations.
assert.match(profileRuntime,/artist_workspace_v181_public_records\(\$kind,\$viewer,\$limit,\$wid\)/);
assert.match(profile,/vp3_music_discovery_profile_page_v1\(\$pdo,\$profile,\$viewer,\$musicInput\)/);
assert.match(profile,/\$tracks=\$musicPage\['recordings'\]\['items'\]/);
assert.match(discoveryProfile,/vp3_music_discovery_audience_v1\(\$row,\$viewer\)/);
assert.match(discoveryProfile,/vp3_music_discovery_audience_v1\(\$backing,\$viewer\)/);
assert.match(discoveryProfile,/music_song_metadata_v1_row\(\$pdo,\$wid,\$id\)/);
assert.match(discoveryProfile,/archived_at/);
assert.match(discoveryProfile,/artist-music-image\.php\?type=album&id=/);
assert.match(discoveryProfile,/\/media\.php\?track=.*&type=audio/);
assert.match(discoveryProfile,/\/track\.php\?id=/);
assert.match(profile,/<audio controls preload="none"/);
assert.match(profile,/\$track\['audio_url'\]&&\$track\['available'\]/);
assert.match(profile,/Album recordings/);
assert.match(profile,/music-album-/);
assert.match(profile,/music-track-/);
assert.match(profile,/duration_seconds/);
assert.match(profile,/track_number/);
assert.match(profile,/genre/);
assert.match(profile,/profile-music-cover/);
assert.match(profile,/profile-music-recordings/);
assert.doesNotMatch(profile,/chat\.php\?view=player/);

assert.match(routing,/admin\/tracks\.php/);
assert.match(routing,/artist-music\.php\?tab=tracks/);
assert.match(routing,/admin\/albums\.php/);
assert.match(routing,/artist-music\.php\?tab=albums/);
assert.match(routing,/admin\/artist\.php/);
assert.match(bootstrap,/artist-music-v185\.php/);
assert.match(bootstrap,/artist-admin-routing-v185\.php/);
assert.match(bootstrap,/artist_admin_routing_v185_apply\(\)/);
assert.match(upgrade,/artist_music_v185_schema_ready\(\)/);
assert.match(upgrade,/artist_music_v185_ensure_schema\(\)/);

console.log('ARTIST_MUSIC_V185=PASS');

assert.match(workflow,/Music module full-feature audit/);
assert.ok(fs.existsSync('chat-voice.js'));
assert.ok(fs.existsSync('conversation-voice-v122.js'));
assert.ok(!fs.existsSync('chat-voice-v142.js'));
