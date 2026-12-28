<?php
declare(strict_types=1);
// Isolated web fixture. Preserve the independent scheduler's SQLite indexes.
require __DIR__.'/image-generation-v1.php';
$pdo->sqliteCreateFunction('NOW',static fn()=>gmdate('Y-m-d H:i:s'));
$pdo->sqliteCreateFunction('DATABASE',static fn()=>'main');
$pdo->exec("ATTACH DATABASE ':memory:' AS information_schema;
    CREATE TABLE information_schema.statistics AS SELECT 'main' AS table_schema,tbl_name AS table_name,name AS index_name
      FROM main.sqlite_master WHERE type='index'");
function get_tracks():array{return [];}
function agent_brain_schema_ready():bool{return true;}
function agent_brain_normalize(string $value):string{return trim(strtolower($value));}
function agent_brain_sentences(string $value):array{return [$value];}
function vp3_agent_runtime_plan_v420():array
{
    return ['route'=>'homeserver','effective_preference'=>isset($_SERVER['HTTP_X_FIXTURE_LOCAL'])?'homeserver_only':'auto',
        'blocked'=>false,'cloud'=>['ready'=>true],'allow_vp3_fallback'=>true,'home'=>['cloud_allowed'=>true]];
}
$GLOBALS['initiativeBrainAccess']=$GLOBALS['initiativeScreenAccess']=true;
$GLOBALS['noImageKey']=isset($_SERVER['HTTP_X_FIXTURE_NO_KEY']);
if(isset($_SERVER['HTTP_X_FIXTURE_PARTICIPANT']))$GLOBALS['VP3_PARTICIPANT_RESOURCE_SCOPE_V1']=['participant'=>8];
foreach(['agent-reminders-v1','agent-scheduling-v430','user-calendar-v1300','agent-initiative-runtime-v1','agent-initiative-office-entry-work-v1','ai-runtime-v100','knowledge'] as $file)
    require_once dirname(__DIR__,2).'/includes/'.$file.'.php';
