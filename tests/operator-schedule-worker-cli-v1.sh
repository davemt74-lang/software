#!/usr/bin/env bash
# Run the deployed CLI against a private SQLite fixture with no carrier transport.
set -euo pipefail
root="$(cd "$(dirname "$0")/.." && pwd)"
php_bin="${PHP_BINARY:-php}"
fixture="$(mktemp -d)"
trap 'rm -rf -- "$fixture"' EXIT
mkdir "$fixture/includes"
cp "$root/phone-operator-schedule-worker.php" "$root/agent-worker-v1910.php" "$fixture/"
for file in "$root"/includes/*; do
    ln -s "$file" "$fixture/includes/"
done
# Bootstrap derives the deployment root from its own physical path.
rm "$fixture/includes/bootstrap.php"
cp "$root/includes/bootstrap.php" "$fixture/includes/"
cat > "$fixture/config.php" <<'PHP'
<?php
return ['db'=>['dsn'=>'sqlite:'.__DIR__.'/schedule.sqlite']];
PHP
cd "$root"
VP3_PHONE_MYSQL_DSN= SCHEDULE_FIXTURE_DB="$fixture/schedule.sqlite" "$php_bin" -r '
    require "tests/operator-schedule-calendar-v1.php";
    foreach(get_defined_vars() as $value){
        if($value instanceof PDOStatement)$value->closeCursor();
    }
    $pdo->exec("DELETE FROM phone_operator_scheduled_assignments_v1");
    $pdo->exec("DELETE FROM phone_operator_occurrences_v1");
    $pdo->exec("VACUUM INTO ".$pdo->quote(getenv("SCHEDULE_FIXTURE_DB")));
' > "$fixture/seed.log"
cd "$fixture"
worker() {
    "$php_bin" -d session.save_path="$fixture" -d display_errors=stderr -d allow_url_fopen=0 \
        -d disable_functions=curl_init,fsockopen,stream_socket_client phone-operator-schedule-worker.php "$@"
}
heartbeat=private/phone-recordings-v1/schedule-worker-health.json
worker --preview-dispatch > preview.json
test ! -e "$heartbeat"
worker > prepare.json
cp "$heartbeat" prepare-health.json
worker --preview-dispatch > preview.json
cmp prepare-health.json "$heartbeat"
if worker --preview-dispatch extra; then exit 1; else test "$?" = 2; fi
cmp prepare-health.json "$heartbeat"
worker --dispatch > dispatch.json
# The minute worker can run the authorized schedule even if the general job
# schema is not installed. Carrier and networking functions stay disabled.
cp "$heartbeat" before-combined.json
minute() {
    "$php_bin" -d session.save_path="$fixture" -d display_errors=stderr -d allow_url_fopen=0 \
        -d disable_functions=curl_init,fsockopen,stream_socket_client agent-worker-v1910.php --executor=minute "$@"
}
if minute --scheduled-calls > bad.json; then exit 1; else test "$?" = 2; fi
if minute > ordinary.json; then exit 1; else test "$?" = 3; fi
cmp before-combined.json "$heartbeat"
rm "$heartbeat"
if minute --scheduled-calls=dispatch > combined.json; then exit 1; else test "$?" = 3; fi
"$php_bin" -r '$h=json_decode(file_get_contents("private/phone-recordings-v1/schedule-worker-health.json"),true);
    if($h["mode"]!=="dispatch"||$h["outcome"]!=="completed")exit(1);'
"$php_bin" -d session.save_path="$fixture" -r '
    require "includes/bootstrap.php";require "includes/agent-operator-schedule-runner-v1.php";
    $dir="private/phone-recordings-v1/";
    $lock=fopen($dir."schedule-worker.lock","c");flock($lock,LOCK_EX);
    $prior=file_get_contents($dir."schedule-worker-health.json");
    if(empty(vp3_operator_schedule_run_v1(db(),"prepare")["busy"])||file_get_contents($dir."schedule-worker-health.json")!==$prior)exit(1);
'
echo 'PASS explicit combined schedule, no implicit calls, shared dispatch guard and independent receipt'
worker --dispatch > repeat.json
"$php_bin" -r '
    function readJson($file){return json_decode(file_get_contents($file),true,512,JSON_THROW_ON_ERROR);}
    $health=readJson("private/phone-recordings-v1/schedule-worker-health.json");
    if(readJson("prepare-health.json")["mode"]!=="prepare"||isset(readJson("prepare.json")["dispatch"])||
        readJson("preview.json")!==["preview"=>[]]||$health["mode"]!=="dispatch"||$health["outcome"]!=="completed"||
        readJson("dispatch.json")!==readJson("repeat.json")||readJson("repeat.json")["dispatch"]!==["submitted"=>0,"uncertain"=>0,"skipped"=>0,"errors"=>0])exit(1);
'
# A due occurrence whose assignment was withdrawn must stop before transport.
"$php_bin" -r '
    $db=new PDO("sqlite:schedule.sqlite");
    file_put_contents("attempt-count", (string)$db->query("SELECT COUNT(*) FROM phone_operator_carrier_attempts_v1")->fetchColumn());
    $db->prepare("INSERT INTO phone_operator_occurrences_v1(owner_user_id,event_id,start_epoch,end_epoch,assignment_revision,state,reason,observed_epoch,contact_id,conversation_id,chat_agent_id) VALUES(1,1,?,?,1,?,?,?,?,11,0)")
       ->execute([time()-5,time()+180,"prepared","awaiting_dispatch_checks",time(),1]);
'
worker --preview-dispatch > withdrawn-preview.json
worker --dispatch > withdrawn-dispatch.json
"$php_bin" -r '
    $preview=json_decode(file_get_contents("withdrawn-preview.json"),true);
    $dispatch=json_decode(file_get_contents("withdrawn-dispatch.json"),true);
    $db=new PDO("sqlite:schedule.sqlite");
    $attempts=$db->query("SELECT COUNT(*) FROM phone_operator_carrier_attempts_v1")->fetchColumn();
    if($preview["preview"]!==["assignment_changed"=>1]||
       $dispatch["dispatch"]!==["submitted"=>0,"uncertain"=>0,"skipped"=>1,"errors"=>0]||(int)$attempts!==(int)file_get_contents("attempt-count"))exit(1);
'
# Even with an incomplete outreach upgrade, check due calls and defer a notice whose private Chat is unavailable.
"$php_bin" -r '
    $db=new PDO("sqlite:schedule.sqlite");
    $db->exec("ALTER TABLE phone_operator_agendas_v1 DROP COLUMN decision");
    $db->exec("UPDATE phone_operator_occurrences_v1 SET reason=\"awaiting_dispatch_checks\" WHERE state=\"prepared\"");
    $db->prepare("INSERT INTO phone_operator_occurrences_v1(owner_user_id,event_id,start_epoch,end_epoch,assignment_revision,state,reason,observed_epoch,contact_id,conversation_id,chat_agent_id,chat_notice_after)
        VALUES(1,1,?,?,1,?,?,?,?,11,0,?)")->execute([time()-600,time()-300,"missed","window_ended",time(),1,time()]);
'
if worker --dispatch > partial.json; then exit 1; else test "$?" = 1; fi
"$php_bin" -r '
    $v=json_decode(file_get_contents("partial.json"),true,512,JSON_THROW_ON_ERROR);
    if($v["failed_phases"]!==["outreach"]||$v["dispatch"]["skipped"]!==1||$v["chat_deferred"]!==1||$v["errors"]!==1)exit(1);
'
# Break the fixture deliberately. Failed previews must preserve the last real observation.
cp "$heartbeat" dispatch-health.json
mv schedule.sqlite before-failure.sqlite
if worker --preview-dispatch; then exit 1; else test "$?" = 1; fi
cmp dispatch-health.json "$heartbeat"
if worker --dispatch; then exit 1; else test "$?" = 1; fi
"$php_bin" -r '$h=json_decode(file_get_contents("private/phone-recordings-v1/schedule-worker-health.json"),true);exit(($h["mode"]==="dispatch"&&$h["outcome"]==="failed")?0:1);'
echo 'PASS real scheduled worker CLI preparation, preview, dispatch, repeat and failure observations'

# Missing recording schema must supersede a previously successful worker observation.
cp "$root/phone-recording-worker-v1.php" .
printf '{"source":"phone_recording_cli","observed_epoch":1,"outcome":"idle"}' > private/phone-recordings-v1/worker-health.json
"$php_bin" -r '(new PDO("sqlite:schedule.sqlite"))->exec("DROP TABLE IF EXISTS phone_recording_jobs_v1");'
if "$php_bin" -d session.save_path="$fixture" -d disable_functions=curl_init,fsockopen,stream_socket_client phone-recording-worker-v1.php; then exit 1; fi
"$php_bin" -r '
    $health=json_decode(file_get_contents("private/phone-recordings-v1/worker-health.json"),true,512,JSON_THROW_ON_ERROR);
    if($health["outcome"]!=="failed"||$health["observed_epoch"]<=1||$health["source"]!=="phone_recording_cli")exit(1);
'
echo "PASS recording startup failure replaces old health"
