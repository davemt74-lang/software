<?php
declare(strict_types=1);

if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
if(($argv[1]??'')==='--help'){
    echo <<<'HELP'
Private VP3 comparison evidence adapter for trusted owner integrations.
Pass a single JSON object of up to 4096 bytes on standard input.
php agent-peer-evidence-v13.php --publish
php agent-peer-evidence-v13.php --withdraw

Both commands require integer owner, agent, chat and version, the current
32-character policy revision as policy, and role. Version starts at zero.
Use the returned version for the next change. A withdrawal omits record.
Publish requires record with primary and advisor source revision digests,
observed and expires UTC epoch seconds, and a typed fields object.
Each role has one current slot. Replace or withdraw it when facts change.
No job, contact, file operation or delivery is requested by these commands.

The required fields for each primary role are
planning     occurrence, arrival, setup_minutes, delay_minutes
transcripts  event, mail_event, date, mail_date, room, mail_room, speaker,
             segment, conditional, turn, thread
production   shot, call, requested, offer_verified
commerce     order, order_revision, record, resolution_verified
hardware     clip, in_ms, out_ms, requested, measurement

Use owner-scoped native keys only. See includes/agent-review-native-v13.php
for exact types and identifiers. Never forward a model reply, recording,
message, location or any other unverified material. Maximum lifetime is
24 hours. Consent, current revisions and source expiry still apply.

HELP;
    exit;
}
if($argc!==2||!in_array($argv[1],['--publish','--withdraw'],true)){
    fwrite(STDERR,"Use --help for comparison adapter usage.\n");exit(64);
}
try{
    require_once __DIR__.'/includes/agent-review-native-v13.php';
    $json=stream_get_contents(STDIN,4097);
    vp3_peer_command_v13($argv[1],$json);
    define('VP3_SPECIALIST_USAGE_READ_ONLY',true);
    require_once __DIR__.'/includes/bootstrap.php';
    if(session_status()===PHP_SESSION_ACTIVE)session_write_close();
    require_once __DIR__.'/includes/agent-job-worker-v1900.php';
    require_once __DIR__.'/includes/agent-initiative-v1.php';
    require_once __DIR__.'/includes/agent-role-continuity-v3.php';
    require_once __DIR__.'/includes/agent-initiative-tools-v1.php';
    $version=vp3_peer_import_v13(db(),$argv[1],$json);
    echo json_encode(['version'=>$version],JSON_THROW_ON_ERROR)."\n";
}catch(Throwable){
    fwrite(STDERR,"Comparison input rejected. Check scope, access, current revisions and required evidence.\n");exit(1);
}
