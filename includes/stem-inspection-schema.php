<?php
declare(strict_types=1);

/** Private source measurements and the relationships used by the seven inspection phases. */
function stem_inspection_install(PDO $pdo): void
{
    $sqlite=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite';
    $tail=$sqlite?'':' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
    $pdo->exec("CREATE TABLE IF NOT EXISTS stem_inspection_runs (
        run_id CHAR(64) PRIMARY KEY, user_id INT UNSIGNED NOT NULL, workspace_id BIGINT UNSIGNED NOT NULL,
        track_id BIGINT UNSIGNED NOT NULL, media_revision CHAR(64) NOT NULL,
        schema_version INTEGER NOT NULL, engine VARCHAR(32) NOT NULL, created_at BIGINT NOT NULL,
        source_count INTEGER NOT NULL, finding_count INTEGER NOT NULL, skipped INTEGER NOT NULL,
        FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE
    )$tail");
    $pdo->exec("CREATE TABLE IF NOT EXISTS stem_inspection_sources (
        run_id CHAR(64) NOT NULL, source_key VARCHAR(32) NOT NULL, source_kind VARCHAR(12) NOT NULL,
        stem_id BIGINT UNSIGNED NULL, fingerprint CHAR(64) NOT NULL, duration_ms INTEGER NOT NULL,
        metrics_json TEXT NOT NULL, PRIMARY KEY(run_id,source_key),
        FOREIGN KEY(run_id) REFERENCES stem_inspection_runs(run_id) ON DELETE CASCADE
    )$tail");
    $pdo->exec("CREATE TABLE IF NOT EXISTS stem_inspection_markers (
        run_id CHAR(64) NOT NULL, source_key VARCHAR(32) NOT NULL, marker_no INTEGER NOT NULL,
        code VARCHAR(24) NOT NULL, from_ms INTEGER NOT NULL, to_ms INTEGER NOT NULL, reading DOUBLE NOT NULL,
        PRIMARY KEY(run_id,source_key,marker_no),
        FOREIGN KEY(run_id,source_key) REFERENCES stem_inspection_sources(run_id,source_key) ON DELETE CASCADE
    )$tail");
    // Typed report writers attach origin and production evidence in phases 3–4.
    // Phases 5–6 link previews to private choices. Export remains reserved. There is no generic writer.
    $pdo->exec("CREATE TABLE IF NOT EXISTS stem_inspection_events (
        event_id CHAR(64) PRIMARY KEY, run_id CHAR(64) NOT NULL, source_key VARCHAR(32) NOT NULL,
        phase INTEGER NOT NULL, kind VARCHAR(24) NOT NULL, marker_no INTEGER NULL, parent_event CHAR(64) NULL,
        schema_version INTEGER NOT NULL, actor_user_id INT UNSIGNED NULL, created_at BIGINT NOT NULL,
        asset_id CHAR(32) NULL, evidence_json TEXT NOT NULL,
        CHECK ((phase=3 AND kind='origin_signal') OR (phase=4 AND kind='provenance')
            OR (phase=5 AND kind='preview') OR (phase=6 AND kind='feedback') OR (phase=7 AND kind='report')),
        FOREIGN KEY(run_id,source_key) REFERENCES stem_inspection_sources(run_id,source_key) ON DELETE CASCADE,
        FOREIGN KEY(run_id,source_key,marker_no) REFERENCES stem_inspection_markers(run_id,source_key,marker_no) ON DELETE CASCADE
    )$tail");
    $key='stem_inspections_owner';
    if($sqlite||!$pdo->query("SHOW INDEX FROM stem_inspection_runs WHERE Key_name='$key'")->fetch()){
        $pdo->exec('CREATE INDEX '.($sqlite?'IF NOT EXISTS ':'')."$key ON stem_inspection_runs (user_id,workspace_id,track_id,created_at)");
    }
}

function stem_inspection_ready(PDO $pdo): bool
{
    try{
        $pdo->query('SELECT r.user_id,r.workspace_id,r.track_id,r.media_revision,r.schema_version,r.engine,r.created_at,
            r.source_count,r.finding_count,r.skipped,s.source_kind,s.stem_id,s.fingerprint,s.duration_ms,s.metrics_json,
            m.marker_no,m.code,m.from_ms,m.to_ms,m.reading,e.phase,e.kind,e.event_id,e.evidence_json
            FROM stem_inspection_runs r JOIN stem_inspection_sources s ON s.run_id=r.run_id
            LEFT JOIN stem_inspection_markers m ON m.run_id=s.run_id AND m.source_key=s.source_key
            LEFT JOIN stem_inspection_events e ON e.run_id=s.run_id AND e.source_key=s.source_key WHERE 1=0');
        return true;
    }catch(PDOException){return false;}
}
