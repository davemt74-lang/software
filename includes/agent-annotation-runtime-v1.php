<?php
declare(strict_types=1);
require_once __DIR__.'/agent-specialist-native-v1.php';

/** Manual capture/notes/history are native utilities; this gate owns paid Annotation work. */
function vp3_annotation_access_v1(PDO $pdo,array $user,bool $background=false): array
{
    $state=vp3_specialist_runtime_access_v1($pdo,$user,'annotation',$background);
    return array_intersect_key($state,array_flip(['id','allowed','active','ready','display_name','activity_mode','reason']));
}
function vp3_annotation_require_v1(PDO $pdo,array $user,bool $background=false): void
{
    $state=vp3_annotation_access_v1($pdo,$user,$background);
    if(!$state['allowed'])throw new DomainException($state['reason']==='on_request_only'
        ? 'Annotation is set to When asked. Choose Proactive in Chat → Specialists before enabling automatic reading.'
        : 'Annotation is unavailable under your current specialist or package settings. Open Chat → Specialists to review Annotation.',403);
}
function vp3_annotation_job_v1(PDO $pdo,array $user,bool $background,string $kind,string $key,bool $admit=false): Vp3SpecialistRuntimeV1
{
    vp3_annotation_require_v1($pdo,$user,$background);
    try{return vp3_specialist_native_job_v1($pdo,$user,'annotation',$background,$kind,$key,$admit);}
    catch(Vp3SpecialistUnavailableV1 $e){throw new DomainException('This Annotation request is no longer authorized. Start a fresh request; for automatic reading, enable this website again.',403,$e);}
}
