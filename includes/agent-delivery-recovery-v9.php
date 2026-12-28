<?php
declare(strict_types=1);

require_once __DIR__.'/schema-metadata.php';

/** All identifiers are internal constants. Do not turn an unreadable record
 * into a deliverable trial, unresolved check, or affirmative opt-in. */
function vp3_recovery_json_v9(PDO $db,string $column,string $path):string
{
    $json="JSON_EXTRACT(CASE WHEN JSON_VALID($column) THEN $column ELSE '{}' END,'$path')";
    return $db->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite'?$json:"JSON_UNQUOTE($json)";
}

/** Only the latest test on each unit is current. Oldest unresolved first
 * keeps the shared sequence watermark from skipping an independent failure. */
function vp3_recovery_bench_filter_v9(PDO $db):string
{
    $result=vp3_recovery_json_v9($db,'e.detail_json','$.result');
    $test=vp3_recovery_json_v9($db,'e.detail_json','$.test');
    $newer=vp3_recovery_json_v9($db,'n.detail_json','$.test');
    return "e.event_type='bench_report' AND u.installation_status<>'retired'
        AND $result='failed' AND $test IN ('audio','display','power','camera','reconnect')
        AND NOT EXISTS (SELECT 1 FROM vp3_hardware_owned_events_v1 n WHERE n.owner_user_id=e.owner_user_id
            AND n.unit_id=e.unit_id AND n.event_sequence>e.event_sequence AND n.event_type='bench_report'
            AND $newer=$test)";
}

/** Discover private recovery visits even without a completed preparation.
 * This read cannot authorize a post. The original adapters lock and recheck
 * the policy, conversation, native record, permissions and delivery gate. */
function vp3_recovery_scopes_v9(PDO $db,int $limit,int $now):array
{
    $limit=max(1,min(8,$limit));
    $enabled=vp3_recovery_json_v9($db,'p.metadata_json','$.enabled');
    $conversation=vp3_recovery_json_v9($db,'p.metadata_json','$.conversation_id');
    $revision=vp3_recovery_json_v9($db,'p.metadata_json','$.revision');
    $active="p.memory_type='initiative_policy' AND p.subject='owner-opt-in' AND p.is_active=1
        AND CAST($enabled AS CHAR) IN ('true','1')";
    $rows=[];
    if(schema_metadata_table_exists($db,'agent_discovery_v1')){
        $expires=vp3_recovery_json_v9($db,'d.body_json','$.trial.expires');
        $paused=vp3_recovery_json_v9($db,'d.body_json','$.paused');
        $posted=vp3_recovery_json_v9($db,'d.body_json','$.trial.message_id');
        $q=$db->query("SELECT DISTINCT d.owner_user_id,d.agent_id,CAST($expires AS SIGNED) AS deadline
            FROM agent_discovery_v1 d JOIN users u ON u.id=d.owner_user_id AND u.is_active=1
            JOIN agent_memory_items p ON p.user_id=d.owner_user_id AND COALESCE(p.user_agent_id,0)=d.agent_id
            WHERE $active AND d.conversation_id=CAST($conversation AS SIGNED) AND d.policy_revision=$revision
                AND CAST($expires AS SIGNED)>$now AND $posted IS NULL AND COALESCE(CAST($paused AS CHAR),'0') IN ('0','false')
            ORDER BY deadline,d.owner_user_id,d.agent_id LIMIT $limit");
        $rows=$q->fetchAll(PDO::FETCH_ASSOC);
    }
    foreach(['vp3_hardware_owned_events_v1','vp3_hardware_owned_units_v1','agent_main_feeds_v1','agent_personal_settings_v1'] as $table)
        if(!schema_metadata_table_exists($db,$table))return $rows;
    $after=$now-604800;
    $bench=vp3_recovery_bench_filter_v9($db);
    $seen=vp3_recovery_json_v9($db,'s.body_json','$.bench');
    $q=$db->query("SELECT e.owner_user_id,COALESCE(c.user_agent_id,0) AS agent_id,MIN(e.event_sequence) AS first_pending
        FROM vp3_hardware_owned_events_v1 e
        JOIN vp3_hardware_owned_units_v1 u ON u.id=e.unit_id AND u.owner_user_id=e.owner_user_id
        JOIN users account ON account.id=e.owner_user_id AND account.is_active=1
        JOIN agent_main_feeds_v1 f ON f.owner_user_id=e.owner_user_id
        JOIN chat_conversations c ON c.id=f.conversation_id AND c.user_id=e.owner_user_id
        JOIN agent_memory_items p ON p.user_id=e.owner_user_id AND COALESCE(p.user_agent_id,0)=COALESCE(c.user_agent_id,0)
        LEFT JOIN agent_personal_settings_v1 s ON s.owner_user_id=e.owner_user_id AND s.agent_id=COALESCE(c.user_agent_id,0)
            AND s.specialist='hardware' AND s.setting_name='notices'
        WHERE $active AND c.id=CAST($conversation AS SIGNED) AND e.created_at>=$after
            AND e.event_sequence>COALESCE(CAST($seen AS SIGNED),0) AND $bench
        GROUP BY e.owner_user_id,COALESCE(c.user_agent_id,0) ORDER BY first_pending LIMIT $limit");
    return [...$rows,...$q->fetchAll(PDO::FETCH_ASSOC)];
}
