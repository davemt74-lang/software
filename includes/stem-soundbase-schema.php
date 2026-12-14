<?php
declare(strict_types=1);
require_once __DIR__.'/stem-inspection-schema.php';

function stem_soundbase_install(PDO $pdo): void
{
    stem_inspection_install($pdo);
    $sqlite=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite';
    $pk=$sqlite?'INTEGER PRIMARY KEY AUTOINCREMENT':'BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY';
    $tail=$sqlite?'':' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
    $blob=$sqlite?'BLOB':'MEDIUMBLOB';
    $pdo->exec("CREATE TABLE IF NOT EXISTS stem_listening_consent (
        user_id INT UNSIGNED PRIMARY KEY, enabled INTEGER NOT NULL DEFAULT 0, version INTEGER NOT NULL DEFAULT 0,
        updated_at BIGINT NOT NULL, FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE
    )$tail");
    // Master review is independent of provider consent. Only a confirmed
    // private transfer has PCM blocks. Desktop decisions store no audio.
    $pdo->exec("CREATE TABLE IF NOT EXISTS stem_master_reviews (
        review_id CHAR(32) PRIMARY KEY,user_id INT UNSIGNED NOT NULL,workspace_id BIGINT UNSIGNED NOT NULL,
        track_id BIGINT UNSIGNED NOT NULL,media_revision CHAR(64) NOT NULL,source_hash CHAR(64) NOT NULL,
        goal VARCHAR(12) NOT NULL,device_id CHAR(32) NULL,binding CHAR(64) NULL,
        start_frame INTEGER NOT NULL,frames INTEGER NOT NULL,blind_order CHAR(3) NOT NULL,
        phase VARCHAR(12) NOT NULL,created_at BIGINT NOT NULL,expires_at BIGINT NOT NULL,
        profile_stamp CHAR(64) NOT NULL,wav_digest CHAR(64) NULL,winner INTEGER NULL,notes TEXT NULL,
        learning INTEGER NOT NULL DEFAULT 0,
        FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE
    )$tail");
    $pdo->exec("CREATE TABLE IF NOT EXISTS stem_master_blocks (
        review_id CHAR(32) NOT NULL,variant INTEGER NOT NULL,part INTEGER NOT NULL,
        digest CHAR(64) NOT NULL,pcm $blob NOT NULL,delivered INTEGER NOT NULL DEFAULT 0,PRIMARY KEY(review_id,variant,part),
        FOREIGN KEY(review_id) REFERENCES stem_master_reviews(review_id) ON DELETE CASCADE
    )$tail");
    // An editable selection becomes an immutable recipe. Audio lives only in expiring review blocks.
    $pdo->exec("CREATE TABLE IF NOT EXISTS stem_mix_versions (
        version_id CHAR(32) PRIMARY KEY,user_id INT UNSIGNED NOT NULL,workspace_id BIGINT UNSIGNED NOT NULL,
        track_id BIGINT UNSIGNED NOT NULL,media_revision CHAR(64) NOT NULL,base_hash CHAR(64) NOT NULL,
        preference_hash CHAR(64) NOT NULL,title VARCHAR(80) NOT NULL,selection TEXT NOT NULL,
        generation INTEGER NOT NULL DEFAULT 1,cursor_idx INTEGER NOT NULL DEFAULT 0,created_at BIGINT NOT NULL,
        sealed TEXT NULL,receipt CHAR(64) NULL,undone INTEGER NOT NULL DEFAULT 0,
        FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE
    )$tail");
    $pdo->exec("CREATE TABLE IF NOT EXISTS stem_mix_passages (
        review_id CHAR(32) NOT NULL,ordinal INTEGER NOT NULL,version_id CHAR(32) NOT NULL,
        window_idx INTEGER NOT NULL,start_frame INTEGER NOT NULL,frames INTEGER NOT NULL,
        blind_order CHAR(2) NOT NULL,original_hash CHAR(64) NOT NULL,changed_hash CHAR(64) NOT NULL,
        winner INTEGER NULL,PRIMARY KEY(review_id,ordinal),UNIQUE(version_id,window_idx),
        FOREIGN KEY(review_id) REFERENCES stem_master_reviews(review_id) ON DELETE CASCADE,
        FOREIGN KEY(version_id) REFERENCES stem_mix_versions(version_id) ON DELETE CASCADE
    )$tail");
    if($sqlite||!$pdo->query("SHOW INDEX FROM stem_mix_versions WHERE Key_name='stem_versions_scope'")->fetch())
        $pdo->exec('CREATE INDEX '.($sqlite?'IF NOT EXISTS ':'').'stem_versions_scope ON stem_mix_versions(user_id,workspace_id,track_id,created_at)');
    // Notes refer to the original review text by position. No audio goes into revision history.
    $pdo->exec("CREATE TABLE IF NOT EXISTS stem_revision_notes (
        note_id CHAR(32) PRIMARY KEY,user_id INT UNSIGNED NOT NULL,workspace_id BIGINT UNSIGNED NOT NULL,
        track_id BIGINT UNSIGNED NOT NULL,review_id CHAR(32) NULL,ordinal INTEGER NULL,
        position_ms INTEGER NOT NULL,body TEXT NULL,media_revision CHAR(64) NOT NULL,mix_key CHAR(64) NULL,
        state VARCHAR(12) NOT NULL,version INTEGER NOT NULL DEFAULT 1,created_at BIGINT NOT NULL,
        UNIQUE(review_id,ordinal), FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE,
        FOREIGN KEY(review_id) REFERENCES stem_master_reviews(review_id) ON DELETE CASCADE
    )$tail");
    $pdo->exec("CREATE TABLE IF NOT EXISTS stem_revision_edits (
        edit_id CHAR(32) PRIMARY KEY,note_id CHAR(32) NOT NULL,media_revision CHAR(64) NOT NULL,
        stem_id BIGINT UNSIGNED NOT NULL,control VARCHAR(10) NOT NULL,amount INTEGER NOT NULL,
        details TEXT NOT NULL,receipt CHAR(64) NOT NULL,created_at BIGINT NOT NULL,
        kept INTEGER NOT NULL DEFAULT 0,learning INTEGER NOT NULL DEFAULT 0,undone INTEGER NOT NULL DEFAULT 0,
        version INTEGER NOT NULL DEFAULT 1,FOREIGN KEY(note_id) REFERENCES stem_revision_notes(note_id) ON DELETE CASCADE
    )$tail");
    $pdo->exec("CREATE TABLE IF NOT EXISTS stem_revision_links (
        review_id CHAR(32) PRIMARY KEY,edit_id CHAR(32) NULL,mix_key CHAR(64) NULL,recipe_hash CHAR(64) NULL,
        FOREIGN KEY(review_id) REFERENCES stem_master_reviews(review_id) ON DELETE CASCADE,
        FOREIGN KEY(edit_id) REFERENCES stem_revision_edits(edit_id) ON DELETE CASCADE
    )$tail");
    if($sqlite||!$pdo->query("SHOW INDEX FROM stem_revision_notes WHERE Key_name='stem_revision_scope'")->fetch())
        $pdo->exec('CREATE INDEX '.($sqlite?'IF NOT EXISTS ':'').'stem_revision_scope ON stem_revision_notes(user_id,workspace_id,track_id,created_at)');
    foreach(['owner'=>'user_id,workspace_id,track_id,created_at','phone'=>'device_id,phase,expires_at','expiry'=>'expires_at,phase'] as $key=>$columns){
        $idx='stem_master_'.$key;
        if(!$sqlite&&$pdo->query("SHOW INDEX FROM stem_master_reviews WHERE Key_name='$idx'")->fetch())continue;
        $pdo->exec('CREATE INDEX '.($sqlite?'IF NOT EXISTS ':'')."$idx ON stem_master_reviews ($columns)");
    }
    // Keep an input fingerprint, never the submitted sound or a provider file URL.
    $pdo->exec("CREATE TABLE IF NOT EXISTS stem_listening_reviews (
        id $pk, request_id CHAR(32) NOT NULL, user_id INT UNSIGNED NOT NULL, track_id BIGINT UNSIGNED NOT NULL,
        media_revision CHAR(64) NOT NULL, consent_version INTEGER NOT NULL, input_sha256 CHAR(64) NOT NULL,
        from_ms INTEGER NOT NULL, frames INTEGER NOT NULL, variant VARCHAR(12) NOT NULL,
        model VARCHAR(60) NOT NULL, state VARCHAR(16) NOT NULL, execution_id BIGINT NULL,
        created_at BIGINT NOT NULL, sent_at BIGINT NULL, finished_at BIGINT NULL,
        family VARCHAR(24) NULL, energy VARCHAR(16) NULL, concern VARCHAR(24) NULL,
        recipe VARCHAR(24) NULL, assessment TEXT NULL, feedback INTEGER NOT NULL DEFAULT 0, feedback_at BIGINT NULL,
        UNIQUE(user_id,request_id), FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE
    )$tail");
    // Only an explicit save creates an output. Removing it leaves the usage receipt.
    $pdo->exec("CREATE TABLE IF NOT EXISTS stem_soundbase_assets (
        asset_id CHAR(32) PRIMARY KEY, review_id BIGINT UNSIGNED NOT NULL UNIQUE, recipe VARCHAR(24) NOT NULL,
        learned_from BIGINT NULL, output_sha256 CHAR(64) NOT NULL, created_at BIGINT NOT NULL,
        removed_at BIGINT NULL, content $blob NULL,
        FOREIGN KEY(review_id) REFERENCES stem_listening_reviews(id) ON DELETE CASCADE
    )$tail");
    // A pause preserves the original vote and its order. No listening setting changes.
    $pdo->exec("CREATE TABLE IF NOT EXISTS stem_reference_pauses (
        review_id BIGINT UNSIGNED PRIMARY KEY, paused_at BIGINT NOT NULL,
        FOREIGN KEY(review_id) REFERENCES stem_listening_reviews(id) ON DELETE CASCADE
    )$tail");
    foreach(['stem_reviews_track'=>'user_id,track_id,id','stem_reviews_traits'=>'state,family,concern',
        'stem_reviews_preferences'=>'user_id,family,concern,feedback_at'] as $key=>$columns){
        if(!$sqlite&&$pdo->query("SHOW INDEX FROM stem_listening_reviews WHERE Key_name='$key'")->fetch())continue;
        $pdo->exec('CREATE INDEX '.($sqlite?'IF NOT EXISTS ':'')."$key ON stem_listening_reviews ($columns)");
    }
}

function stem_soundbase_ready(PDO $pdo): bool
{
    try{
        $pdo->query('SELECT v.version_id,p.original_hash FROM stem_mix_versions v LEFT JOIN stem_mix_passages p ON p.version_id=v.version_id WHERE 1=0');
        $pdo->query('SELECT n.note_id,e.receipt,l.recipe_hash FROM stem_revision_notes n LEFT JOIN stem_revision_edits e ON e.note_id=n.note_id LEFT JOIN stem_revision_links l ON l.edit_id=e.edit_id WHERE 1=0');
        $pdo->query('SELECT r.profile_stamp,r.wav_digest,r.learning,b.delivered,b.pcm FROM stem_master_reviews r LEFT JOIN stem_master_blocks b ON b.review_id=r.review_id WHERE 1=0');
    }catch(PDOException){return false;}
    return stem_listening_ready($pdo)&&stem_inspection_ready($pdo);
}

function stem_listening_ready(PDO $pdo): bool
{
    try{
        $pdo->query('SELECT review_id,paused_at FROM stem_reference_pauses WHERE 1=0');
        $pdo->query('SELECT enabled,version,updated_at FROM stem_listening_consent WHERE 1=0');
        $pdo->query('SELECT r.user_id,r.input_sha256,r.consent_version,r.frames,r.media_revision,r.variant,r.family,r.energy,r.concern,r.recipe,r.assessment,r.feedback_at,r.sent_at,r.execution_id,a.asset_id,a.output_sha256,a.learned_from,a.removed_at,a.content FROM stem_listening_reviews r LEFT JOIN stem_soundbase_assets a ON a.review_id=r.id WHERE 1=0');
        return true;
    }catch(PDOException){return false;}
}
