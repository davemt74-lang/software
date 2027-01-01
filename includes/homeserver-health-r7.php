<?php
declare(strict_types=1);

require_once __DIR__.'/homeserver-readiness-r7.php';

// Database UTC timestamps only. A corrupt date must not become "now" through
// PHP's relative-date parser, or keep a contact alive after a clock change.
function homeserver_health_time_r7(mixed $value, int $now): ?int
{
    if (!is_string($value) || !preg_match('/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/D',$value)) return null;
    $date=DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $value, new DateTimeZone('UTC'));
    if (!$date || $date->format('Y-m-d H:i:s') !== $value) return null;
    $at=$date->getTimestamp();
    return $at>0 && $at<=$now ? $at : null;
}

/**
 * Cloud contact only. The normal status action can reconcile, update a cached
 * relay response or provision schema. Never call it from this projection.
 * Read the connection and its transport together, without fetching secrets.
 */
function homeserver_health_snapshot_r7(PDO $pdo, int $owner, int $now): array
{
    if ($owner < 1) throw new InvalidArgumentException('Missing account');
    $q=$pdo->prepare("SELECT c.status, c.device_id, c.last_seen_at, c.installed_version,
        CASE WHEN LENGTH(c.homeserver_token_enc)>0 THEN 1 ELSE 0 END AS has_home,
        CASE WHEN LENGTH(c.relay_token_enc)>0 THEN 1 ELSE 0 END AS has_relay,
        s.device_id AS session_device, s.status AS session_state,
        s.last_seen_at AS session_seen, s.installed_version AS session_version,
        s.capabilities_json AS session_capabilities
        FROM homeserver_connections c LEFT JOIN homeserver_https_sessions s ON s.user_id=c.user_id
        WHERE c.user_id=? LIMIT 2");
    $q->execute([$owner]);
    $records=$q->fetchAll(PDO::FETCH_ASSOC);
    if (count($records)>1) throw new RuntimeException('Ambiguous connection');
    $record=$records[0]??[];
    $state=$record['status']??'';
    $relay=!empty($record['has_relay']);
    $sameDevice=!$relay && !empty($record['device_id'])
        && $record['device_id'] === ($record['session_device']??null);
    $revoked=in_array($state,['disconnected','revoked'],true)
        || ($sameDevice && in_array($record['session_state'],['disconnected','revoked'],true));
    $pairing=in_array($state,['pending','awaiting_approval'],true);
    // A relay claim can precede approval. Pending or unpaired rows never
    // establish a saved relationship, even with a credential left on file.
    $saved=!$revoked && in_array($state,['paired','connected','offline','error'],true)
        && (!empty($record['has_home']) || ($relay && $state==='paired'));
    $session=$saved && $sameDevice && $record['session_state']==='active';
    $seen=$saved ? homeserver_health_time_r7($session ? $record['session_seen'] : $record['last_seen_at'], $now) : null;
    $live=$saved && in_array($state,['paired','connected'],true) && ($relay || $session)
        && $seen!==null && $now-$seen<VP3_HOMESERVER_HTTPS_ONLINE_SECONDS;
    $version=$session ? $record['session_version'] : ($record['installed_version']??'');
    $caps=$live && $session ? json_decode((string)$record['session_capabilities'],true) : null;
    $features=is_array($caps['features']??null) ? $caps['features'] : [];
    $brain=($caps['inference']['available']??false)===true && in_array('agent.chat',$features,true);
    $status=[
        'paired'=>$saved, 'connected'=>$live,
        'state'=>$revoked?'revoked':($pairing?'Pairing':''),
        'transport'=>!$saved?'':($relay?'custom':'vp3_https'), 'relay_configured'=>$saved,
        'last_seen_at'=>$seen!==null?gmdate('c',$seen):null,
        // A native two-part product version can be shown, but cannot qualify an update.
        'installed_version'=>$saved && is_string($version)
            && (homeserver_vp3_version_valid($version) || preg_match('/^\d+\.\d+$/D',$version)) ? trim($version) : '',
        'agent_brain_ready'=>$brain,
        'inventory'=>$brain && in_array('agent.delegation.v1',$features,true),
        'readiness'=>homeserver_readiness_public_r7($pdo)
    ];
    if ($saved && ($session || $relay)) {
        $status+=homeserver_health_evidence_r7($pdo,$owner,$now);
    }
    // Preserve the existing update badge without fetching a file or release notes.
    try {
        $latest=$pdo->query("SELECT version FROM homeserver_releases WHERE channel='stable' AND is_published=1
            ORDER BY is_latest DESC,published_at DESC,id DESC LIMIT 1")->fetchColumn();
        if (is_string($latest) && homeserver_vp3_version_valid($latest)) {
            $status['latest_release']=['version'=>$latest];
            if (homeserver_vp3_version_valid($status['installed_version'])) {
                $status['update_available']=version_compare($status['installed_version'],$latest,'<');
            }
        }
    } catch (Throwable) { /* Contact can be available without release information. */ }
    return $status;
}

// Only recorded, owner-scoped evidence. The regular reconciliation path can
// initialize tables or schedule work, neither of which belongs in a poll.
function homeserver_health_evidence_r7(PDO $pdo, int $owner, int $now): array
{
    $proof=null;
    $pending=true;
    try {
        $q=$pdo->prepare('SELECT last_roundtrip_ok,last_roundtrip_at FROM homeserver_agent_state WHERE user_id=? LIMIT 1');
        $q->execute([$owner]);
        $row=$q->fetch(PDO::FETCH_ASSOC);
        if ((int)($row['last_roundtrip_ok']??0)===1) $proof=homeserver_health_time_r7($row['last_roundtrip_at'],$now);
    } catch (Throwable) { /* No round-trip proof on older schemas. */ }
    try {
        $q=$pdo->prepare('SELECT needs_reconciliation FROM homeserver_reconciliation_state_v246 WHERE user_id=? LIMIT 1');
        $q->execute([$owner]);
        $pending=(string)$q->fetchColumn()!=='0';
    } catch (Throwable) { /* Missing sync state stays pending. */ }
    return [
        'diagnostics'=>['round_trip_verified'=>$proof!==null,'last_roundtrip_at'=>$proof?gmdate('c',$proof):null],
        'reconciliation'=>['needs_reconciliation'=>$pending],
    ];
}
