<?php
declare(strict_types=1);

// HTTP uses real carrier signatures, Profile authority, persistence and the
// bounded voice adapter. Only compute routing/service delivery are closed
// fixture seams; physical metering/dispatch is covered by profile-voice-inference.
function vp3_agent_runtime_preference_readonly_v420(PDO $pdo,int $owner,int $agent): array
{if($owner!==1||$agent!==7)throw new RuntimeException('Wrong Profile compute identity.');return ['effective_preference'=>'vp3_cloud'];}
function vp3_agent_runtime_plan_v420(PDO $pdo,array $owner,int $agent,string $surface,array $context,bool $readOnly): array
{if((int)$owner['id']!==1||$agent!==7||!$readOnly)throw new RuntimeException('Unexpected compute discovery.');return ['blocked'=>false,'route'=>'vp3_cloud'];}
function ai_v100_with_service_context(array $context,callable $work): mixed
{if(($context['stage']??'')!=='vp3.profile-browser-voice.v1')throw new RuntimeException('Wrong voice service.');return $work();}
require __DIR__.'/profile-browser-phone-api-bootstrap-v1.php';
$GLOBALS['pa3ModelHook']=static function():void{
    $last=end($GLOBALS['pa3ModelCalls']);$guard=$last['control']['before_profile_voice_dispatch']??null;
    if(!is_callable($guard)||!$guard())throw new RuntimeException('Voice physical-dispatch guard rejected.');
};
