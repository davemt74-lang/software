<?php
declare(strict_types=1);

require_once __DIR__.'/calendar-reminder-dates-v1.php';

/** The private calendar and the owner's agenda read the same monthly series the
 * reminder worker delivers. These entries never reserve time or trigger event alerts.
 */
function vp3_calendar_reminder_entries_v1(PDO $db,array $user,string $fromUtc,string $toUtc,?int $agent=null):array
{
    $owner=(int)($user['id']??0);
    if($owner<1||!function_exists('has_permission')||!has_permission('chat.access',$user)
        ||(function_exists('vp3_participant_scope_v1')&&vp3_participant_scope_v1()!==null)
        ||!function_exists('table_exists')||!table_exists('agent_reminders_v1'))return [];
    require_once __DIR__.'/agent-reminders-v1.php';
    $utc=new DateTimeZone('UTC');
    $from=new DateTimeImmutable($fromUtc,$utc);$to=new DateTimeImmutable($toUtc,$utc);
    if($from>=$to||$to->getTimestamp()-$from->getTimestamp()>370*86400)throw new InvalidArgumentException('Invalid reminder calendar range.');
    $q=$db->prepare("SELECT r.*,c.user_agent_id AS chat_agent,c.id AS chat_id FROM agent_reminders_v1 r
        LEFT JOIN chat_conversations c ON c.user_id=r.owner_user_id AND c.id=r.conversation_id
        WHERE r.owner_user_id=? AND r.status='active' AND r.next_at<?
        AND (r.recurrence='monthly' OR r.recurrence LIKE 'monthly:%') ORDER BY r.next_at,r.id");
    $q->execute([$owner,reminder_utc_v1($to)]);
    $entries=[];
    foreach($q->fetchAll(PDO::FETCH_ASSOC) as $r){
        $aid=$agent??(int)$r['chat_agent'];
        $principal=['kind'=>$aid?'user_agent':'system','owner_user_id'=>$owner,'agent_id'=>$aid];
        if(!empty($r['conversation_id'])&&(!$r['chat_id']||(int)$r['chat_agent']!==$aid))continue;
        if(!reminder_initiative_agent_visible_v1($db,$r,$principal)
            ||(function_exists('vp3_participant_resource_v1')&&!vp3_participant_resource_v1($db,$user,$principal,'reminder',(int)$r['id'])))continue;
        try{
            $days=vp3_calendar_month_days_v1($r);
            $anchor=new DateTimeImmutable($r['start_local'],new DateTimeZone($r['timezone']));
            $at=new DateTimeImmutable($r['next_at'],$utc);
            if($at<$from)$at=vp3_calendar_next_month_date_v1($days,$anchor,$from->modify('-1 second'));
            $label=vp3_calendar_repeat_label_v1($r);
            while($at<$to){
                $stamp=$at->setTimezone($utc)->format('Y-m-d H:i:s');
                $entries[]=['kind'=>'reminder','id'=>(int)$r['id'],'source'=>'agent','title'=>$r['title'],'description'=>$label,
                    'start_at_utc'=>$stamp,'end_at_utc'=>$stamp,'timezone'=>$r['timezone'],'recurrence'=>'monthly',
                    'conversation_id'=>(int)$r['chat_id'],'agent_id'=>$aid,'editable'=>false];
                $at=vp3_calendar_next_month_date_v1($days,$anchor,$at);
            }
        }catch(Exception){continue;} // One damaged legacy date cannot hide other Calendar entries.
    }
    return $entries;
}

function vp3_calendar_agenda_v1(array $events,array $reminders):array
{
    if(!$reminders)return $events;
    $all=array_merge($events,$reminders);
    usort($all,static fn(array $a,array $b):int=>strcmp($a['start_at_utc'],$b['start_at_utc']));
    return $all;
}
