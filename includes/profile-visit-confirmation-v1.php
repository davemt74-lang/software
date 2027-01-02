<?php
declare(strict_types=1);

/** One opaque, short-lived receipt per rendered public page. No IP or device fingerprint. */
function vp3_profile_visit_binding_v1(array $profile,?array $viewer): string
{
    $owner=(int)$profile['user_id'];$visitor=(int)($viewer['id']??0);
    return hash('sha256',implode('|',[$owner,$visitor,$profile['username'],(int)($profile['profile_agent_id']??0),
        profile_visitor_session_hash_v243($owner),profile_conversation_native_authority_v1($owner,$visitor)['credential_hash']]));
}

function vp3_profile_visit_ticket_v1(PDO $pdo,array $profile,?array $viewer): string
{
    if((int)($viewer['id']??0)===(int)$profile['user_id']||($_SERVER['REQUEST_METHOD']??'')!=='GET')return '';
    if(function_exists('vp3_radar_record_native_profile_request')&&vp3_radar_record_native_profile_request($pdo,$profile,$viewer))return '';
    if(session_status()!==PHP_SESSION_ACTIVE)return '';
    $now=time();$ticket=bin2hex(random_bytes(16));
    $prior=array_filter($_SESSION['vp3_profile_visits_v1']??[],static fn($page)=>($page['until']??0)>=$now);
    $context=profile_visitor_request_context_v243([]);
    unset($context['page_view_count'],$context['contact_ref']);
    $_SESSION['vp3_profile_visits_v1']=array_slice($prior,-31,null,true)+[$ticket=>[
        'binding'=>vp3_profile_visit_binding_v1($profile,$viewer),'until'=>$now+1800,'entry'=>$context
    ]];
    return $ticket;
}

/** Browser must return both the session receipt and the original visitor cookies. */
function vp3_profile_visit_receipt_v1(string $ticket,array $profile,?array $viewer): ?array
{
    if(!preg_match('/\A[a-f0-9]{32}\z/D',$ticket)||($_SERVER['REQUEST_METHOD']??'')!=='POST'
        ||(int)($viewer['id']??0)===(int)$profile['user_id']||empty($profile['is_public'])
        ||($_SERVER['HTTP_SEC_FETCH_SITE']??'same-origin')!=='same-origin'
        ||empty($_COOKIE[STONEFELLOW_PROFILE_VISITOR_COOKIE_V243])||empty($_COOKIE['sf_profile_conversation']))return null;
    $page=$_SESSION['vp3_profile_visits_v1'][$ticket]??null;
    if(!$page||$page['until']<time()||!hash_equals($page['binding'],vp3_profile_visit_binding_v1($profile,$viewer)))return null;
    return $page;
}
