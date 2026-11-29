<?php
declare(strict_types=1);

require_once __DIR__.'/agent-specialist-runtime-v1.php';

/** Private draft policy is separate from native visitor/source authorization. */
function vp3_profile_owner_draft_specialist_reason_v1(string $reason): string
{
    $reason=preg_replace('/\Aspecialist_/', '', $reason);
    return 'specialist_'.(in_array($reason,['user_disabled','platform_disabled','account_disabled','superseded_assignment',
        'permission_unavailable','capability_unavailable','package_unavailable','no_extra_slots','slots_exceeded',
        'slot_limit_required','on_request_only','access_unavailable'],true)?$reason:'access_unavailable');
}

/** Read-only projection; partial installations and read failures never enable work. */
function vp3_profile_owner_draft_specialist_access_v1(PDO $pdo,array $user): string
{
    try{vp3_specialist_runtime_assert_v1($pdo,$user,'profile');return '';}
    catch(Vp3SpecialistUnavailableV1 $error){return vp3_profile_owner_draft_specialist_reason_v1($error->reason);}
    catch(Throwable){return 'specialist_access_unavailable';}
}

function vp3_profile_owner_draft_specialist_stamp_v1(array $source): ?array
{
    $stamp=$source['specialist_assignment']??null;
    if(!is_array($stamp)||count($stamp)!==5||($stamp['id']??null)!=='profile')return null;
    foreach(['generation','global_generation','account_generation'] as $key)if(!is_int($stamp[$key]??null)||$stamp[$key]<0)return null;
    if(!is_string($stamp['entitlement_revision']??null)
        ||($stamp['entitlement_revision']!==''&&!preg_match('/\A[a-f0-9]{64}\z/D',$stamp['entitlement_revision'])))return null;
    return ['id'=>'profile','generation'=>$stamp['generation'],'global_generation'=>$stamp['global_generation'],
        'account_generation'=>$stamp['account_generation'],'entitlement_revision'=>$stamp['entitlement_revision']];
}

/** A retry always verifies its original assignment, including an absent legacy stamp. */
function vp3_profile_owner_draft_specialist_saved_v1(PDO $pdo,array $user,array $source): string
{
    try{vp3_specialist_runtime_assert_v1($pdo,$user,'profile',false,vp3_profile_owner_draft_specialist_stamp_v1($source),true);return '';}
    catch(Vp3SpecialistUnavailableV1 $error){return vp3_profile_owner_draft_specialist_reason_v1($error->reason);}
    catch(Throwable){return 'specialist_access_unavailable';}
}

function vp3_profile_owner_draft_specialist_begin_v1(PDO $pdo,array $user,?array $source=null): Vp3SpecialistRuntimeV1
{
    try{return Vp3SpecialistRuntimeV1::begin($pdo,$user,'profile',false,
        $source===null?null:vp3_profile_owner_draft_specialist_stamp_v1($source),$source!==null);}
    catch(Vp3SpecialistUnavailableV1 $error){throw $error;}
    catch(Throwable){throw new Vp3SpecialistUnavailableV1('access_unavailable','profile');}
}

function vp3_profile_owner_draft_specialist_assert_v1(Vp3SpecialistRuntimeV1 $runtime): void
{
    try{$runtime->assertCurrent();}
    catch(Vp3SpecialistUnavailableV1 $error){throw $error;}
    catch(Throwable){throw new Vp3SpecialistUnavailableV1('access_unavailable','profile');}
}

/** Internal assignment/receipt data never becomes caller-supplied draft source. */
function vp3_profile_owner_draft_public_source_v1(array $source): array
{
    return array_intersect_key($source,array_flip(['turn_id','revision','visitor_message_id','latest_message_id','source_revision']));
}
