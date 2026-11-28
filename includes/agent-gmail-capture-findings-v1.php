<?php
declare(strict_types=1);

require_once __DIR__.'/agent-curiosity-v1.php';

/** Reuse ready owner-selected interpretations. Discovery performs no HTTP, inference, DDL or writes. */
function vp3_gmail_capture_findings_v1(PDO $pdo,array $user,array $binding,?array $selectedRefs=null): array
{
    $ids=null;
    if($selectedRefs!==null){
        $ids=[];
        foreach($selectedRefs as $ref){
            if(!is_string($ref)||!str_starts_with($ref,'email-capture:'))continue;
            if(!preg_match('/\Aemail-capture:([a-f0-9]{32})\z/D',$ref,$m))throw new InvalidArgumentException('Choose a saved email capture.');
            $ids[$m[1]]=true;
        }
        if(!$ids)return [];
        if(count($ids)>12)throw new InvalidArgumentException('Too many saved email captures.');
    }
    if(!table_exists('agent_gmail_captures_v1')||!table_exists('agent_gmail_capture_actions_v1'))return [];
    require_once __DIR__.'/gmail-email-capture-v1.php';
    $scope=vp3_curiosity_private_scope_v1($pdo,$user,vp3_initiative_binding_agent_v1($binding),(int)($binding['conversation_id']??0));
    if(!gmail_email_capture_ready_v1($pdo))return [];
    $args=[(int)$scope['user']['id'],$scope['agent_id'],$scope['conversation_id']];
    $where=$ids===null?' AND updated_epoch>=?':' AND id IN ('.implode(',',array_fill(0,count($ids),'?')).')';
    array_push($args,...($ids===null?[time()-30*86400]:array_keys($ids)));
    $q=$pdo->prepare("SELECT * FROM agent_gmail_captures_v1 WHERE owner_user_id=? AND agent_id=? AND conversation_id=? AND state='ready'".$where.' ORDER BY created_epoch DESC,id DESC LIMIT 48');
    $q->execute($args);$out=[];$seen=[];
    foreach($q->fetchAll(PDO::FETCH_ASSOC) as $row){
        $key=$row['source_hash'].':'.$row['input_hash'];
        if($ids===null&&isset($seen[$key]))continue;
        // An unusable newest interpretation must not revive a superseded source.
        $seen[$key]=true;
        try{
            $origin=gmail_email_capture_origin_v1($pdo,$scope['user'],$scope['principal'],$scope['conversation_id'],$row);
            if($origin===null)continue;
            $result=gmail_email_capture_result_v1(ai_decrypt_secret((string)$row['result_enc']));
            if($result['coverage']==='unreadable')continue;
            $summary=vp3_curiosity_safe_text_v1($result['summary'],1200);
            if($summary==='')continue;
            if($ids!==null){
                $latest=$pdo->prepare("SELECT id FROM agent_gmail_captures_v1 WHERE owner_user_id=? AND agent_id=? AND conversation_id=? AND source_hash=? AND input_hash=? AND state='ready' ORDER BY created_epoch DESC,id DESC LIMIT 1");
                $latest->execute([(int)$scope['user']['id'],$scope['agent_id'],$scope['conversation_id'],$row['source_hash'],$row['input_hash']]);
                if($latest->fetchColumn()!==$row['id'])continue;
            }
            $dates=[];
            foreach($result['dates'] as $date){
                if($date['start_local']==='')continue;
                $dates[]=['title'=>vp3_curiosity_safe_text_v1($date['title'],190)?:'Suggested date',
                    'start_local'=>$date['start_local'],'end_local'=>$date['end_local'],'timezone'=>$date['timezone'],
                    'note'=>vp3_curiosity_safe_text_v1($date['note'],300)];
            }
            $actions=[];
            foreach(gmail_email_capture_actions_v1($pdo,$scope['user'],$scope['principal'],$scope['conversation_id'],$origin['source']) as $action){
                $key=$action['kind'].':'.$action['record_id'];
                $actions[$key]=['kind'=>$action['kind'],'record_id'=>$action['record_id'],'available'=>$action['available'],
                    'status'=>$action['status'],'title'=>vp3_curiosity_safe_text_v1($action['title'],190)?:'Saved action'];
            }
            ksort($actions);$ref='email-capture:'.$row['id'];
            $finding=['source_ref'=>$ref,'mode'=>$origin['mode'],'coverage'=>$result['coverage'],
                'captured_at'=>gmdate('Y-m-d\TH:i:s\Z',intdiv((int)$row['created_epoch'],1000000)),
                'historical'=>true,'preferences_confirmed'=>false,'summary'=>$summary,
                'product_query'=>vp3_curiosity_safe_text_v1($result['product_query'],160),'dates'=>$dates,'saved_actions'=>array_values($actions)];
            $out[$ref]=['ref'=>$ref,'kind'=>'email_capture_finding','specialist'=>'gmail',
                'title'=>vp3_curiosity_safe_text_v1($origin['subject'],180)?:'Saved email capture',
                'detail'=>'Historical owner-selected email interpretation. Review the original before acting. '.$summary,
                'url'=>url('/chat.php?agent='.($scope['agent_id']?:'system').'&conversation_id='.$scope['conversation_id'].'&email_capture='.$row['id']),
                'private_summary_only'=>true,'allowed_tools'=>['work.prepare_private','chat.check_in'],'capture_finding'=>$finding,
                'revision'=>gmail_email_capture_hash_v1([$row['source_hash'],$row['input_hash'],$finding])];
            if($ids===null&&count($out)>=6)break;
        }catch(PDOException $error){throw $error;}
        catch(RuntimeException|DomainException|JsonException|InvalidArgumentException $error){continue;}
    }
    ksort($out);return $out;
}
