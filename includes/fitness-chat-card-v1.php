<?php
declare(strict_types=1);

require_once __DIR__.'/connected-card-v1.php';
require_once __DIR__.'/fitness-main-feed-v1.php';
require_once __DIR__.'/fitness-followups-v28.php';

/** Reuse the specialist's rolling week, including the anchor to the most recent shared session.
 * Only explicitly shared details may supply sets and reps. Never extrapolate to unreported days. */
function vp3_fitness_card_workouts_v1(PDO $db,array $user,string $approval):?array
{
    $progress=vp3_fit_progress_v1($db,$user);
    if(!$progress)return null;
    $q=$db->prepare('SELECT summary FROM vp3_fit_reports_v1 WHERE owner_id=? ORDER BY started DESC,session_ref LIMIT 1');
    $q->execute([(int)$user['id']]);
    $session=vp3_fit_visible23((string)$q->fetchColumn(),$approval);
    if(!$session||gmdate('Y-m-d',$session['started'])!==$progress['end_day'])return null;
    $moves=array_column($session['moves'],1,0);
    unset($moves['Other'],$moves['Unclassified']);
    arsort($moves);
    $strength=$progress['detailed_weeks'][0]??null;
    if(!vp3_fit_detailed23($approval)||empty($strength['reports']))$strength=null;
    return [
        'start_day'=>$progress['start_day'],'end_day'=>$progress['end_day'],
        'seconds'=>$progress['last_7_days_seconds'],'count'=>$progress['last_7_days_reports'],
        'sets'=>$strength['sets']??null,'reps'=>$strength['reps']??null,
        'latest'=>['started'=>$session['started'],'seconds'=>$session['seconds'],
            'move'=>reset($moves)>0?array_key_first($moves):null]
    ];
}

function vp3_fitness_card_nutrition_v1(PDO $db,array $user,string $approval):?array
{
    $day=vp3_nutrition_days_v29($db,$user,$approval,null,1)[0]??null;
    if(!$day)return null;
    $energy=$day['totals']['kcal'];
    return ['day'=>$day['day'],'kcal'=>$energy['value'],'partial'=>$energy['partial'],'water_ml'=>$day['waterMl']];
}

/** Only report actual delivered reviews which can still be replayed by this owner.
 * Do not return a note, policy stamp, workout reference or Chat identifier. */
function vp3_fitness_card_activity_v1(PDO $db,array $user,int $agent,int $chat,bool $workout,bool $nutrition):array
{
    if(!$chat||(!$workout&&!$nutrition)||!schema_metadata_table_exists($db,'vp3_fit_post_v28'))return [];
    $q=$db->prepare("SELECT p.*,m.context_json FROM vp3_fit_post_v28 p JOIN chat_messages m ON m.id=p.message_id
        WHERE p.owner_id=? AND m.conversation_id=? AND m.user_id IS NULL AND m.role='assistant'
        ORDER BY p.posted_at DESC,p.message_id DESC LIMIT 5");
    $q->execute([(int)$user['id'],$chat]);
    $events=[];
    $scopes=[];
    foreach($q->fetchAll(PDO::FETCH_ASSOC) as $post){
        if((json_decode((string)$post['context_json'],true,4)['source']??null)!=='fitness_followup_v28')continue;
        $diet=str_starts_with($post['post_key'],'diet-');
        if(($diet&&!$nutrition)||(!$diet&&!$workout))continue;
        if(!array_key_exists((int)$diet,$scopes)){
            $scopes[(int)$diet]=$diet?vp3_nutrition_digest_scope_v29($db,$user,time()):vp3_fit_follow_scope_v28($db,$user,time());
        }
        $scope=$scopes[(int)$diet];
        if(!$scope||$scope['agent_id']!==$agent||$scope['conversation_id']!==$chat
            ||vp3_fit_post_text_v28($db,$user,$scope,$post)==='')continue;
        $action=$diet?'nutrition_review':($post['week_end']!==''?'weekly_review':'workout_review');
        $events[]=['at'=>(int)$post['posted_at'],'action'=>$action,'status'=>'posted'];
    }
    return $events;
}

/** Connection, specialist activation, workout sharing and diary sharing are four different decisions. */
function vp3_fitness_chat_card_sync_v1(PDO $db,array $actor,int $agent,int $chat):array
{
    if($db->inTransaction())throw new LogicException('The connection card needs a current view of access.');
    $user=vp3_connected_card_scope_v1($db,$actor,$agent,$chat);
    $owner=(int)$user['id'];
    $empty=['ok'=>true,'owner_id'=>$owner,'agent_id'=>$agent,'conversation_id'=>$chat,
        'linked'=>false,'active'=>false,'can_enable'=>false,'reason'=>'','workouts_allowed'=>false,
        'nutrition_allowed'=>false,'workouts'=>null,'nutrition'=>null,'activity'=>[],'feed'=>null,'updated_at'=>time()];
    $grant=vp3_fitness_grant_v2($db,$owner);
    if(empty($grant['linked']))return ['state'=>$grant?'pending':'off']+$empty;

    // Reconcile older accounts or a temporarily busy feed, without replaying a connection flow.
    $feed=vp3_fitness_feed_sync_v1($db,$user,$grant);
    $link=vp3_fitness_link_v2($db,$user);
    if(!$link['linked']||$link['id']!==(int)$grant['id'])return ['state'=>'unavailable']+$empty;
    $linked=['state'=>'linked','linked'=>true,'feed'=>$feed,'can_enable'=>$link['can_enable'],'reason'=>$link['reason']]+$empty;
    if(!$link['active'])return $linked;

    $workout=vp3_fit_schema_ready_v1($db)?vp3_fit_approval_v1($db,$owner):'';
    $nutrition=vp3_nutrition_grant_v29($db,$owner);
    $data=['active'=>true,'workouts_allowed'=>$workout!=='','nutrition_allowed'=>$nutrition!==''];
    if($workout!=='')$data['workouts']=vp3_fitness_card_workouts_v1($db,$user,$workout);
    if($nutrition!=='')$data['nutrition']=vp3_fitness_card_nutrition_v1($db,$user,$nutrition);
    // A disabled Initiative or an unavailable follow-up must not conceal the verified connection.
    try{
        $data['activity']=vp3_fitness_card_activity_v1($db,$user,$agent,$chat,$workout!=='',$nutrition!=='');
    }catch(Throwable){
        $data['activity']=[];
    }

    // Never serve a stale projection across a concurrent owner, Chat, membership or consent change.
    $user=vp3_connected_card_scope_v1($db,$actor,$agent,$chat);
    if(vp3_fitness_grant_v2($db,$owner)!==$grant||vp3_fit_access_v1($db,$user)!=='available'
        ||($workout!==''&&!hash_equals($workout,vp3_fit_approval_v1($db,$owner)))
        ||($nutrition!==''&&!hash_equals($nutrition,vp3_nutrition_grant_v29($db,$owner))))return ['state'=>'unavailable']+$empty;
    return $data+$linked;
}
