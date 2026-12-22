<?php
declare(strict_types=1);

$pdo->exec("CREATE TABLE IF NOT EXISTS settings(setting_key TEXT PRIMARY KEY,setting_value TEXT);
    CREATE TABLE artist_transcript_sessions_v172(id INTEGER PRIMARY KEY,created_by_user_id INTEGER,conversation_id INTEGER,
        title TEXT,status TEXT,started_at TEXT,last_activity_at TEXT,metadata_json TEXT);
    CREATE TABLE artist_transcript_segments_v172(id INTEGER PRIMARY KEY,session_id INTEGER,client_segment_key TEXT,
        segment_index INTEGER,segment_type TEXT,speaker_label TEXT,transcript_text TEXT,started_ms INTEGER,ended_ms INTEGER,
        confidence REAL,created_at TEXT,updated_at TEXT);
    CREATE TABLE artist_transcript_page_analysis_v237(session_id INTEGER,page_number INTEGER,source_hash TEXT,
        source_word_count INTEGER,start_segment_index INTEGER,end_segment_index INTEGER,analysis_json TEXT,provider TEXT,
        model TEXT,generated_at TEXT,PRIMARY KEY(session_id,page_number));
    CREATE TABLE artist_transcript_master_analysis_v237(session_id INTEGER PRIMARY KEY,source_hash TEXT,source_word_count INTEGER,
        page_count INTEGER,analyzed_page_count INTEGER,analysis_json TEXT,research_json TEXT,provider TEXT,model TEXT,generated_at TEXT);
    INSERT INTO artist_transcript_sessions_v172 VALUES
        (940201,1,170,'Commercial pizza oven ventilation','draft',NOW(),NOW(),'{}');
    INSERT INTO artist_transcript_segments_v172 VALUES
        (940202,940201,'fixture-segment',0,'transcript','Venue',
        'RAW PRIVATE RECORDING DETAILS. The deposit deadline is Thursday. Room B.',1000,5000,.9,'2020-01-01','2020-01-01'),
        (940203,940201,'typed',1,'note','Owner','I promise to pay. The deposit deadline is Monday. Room C.',5000,6000,.9,'2020-01-01','2020-01-01')");
