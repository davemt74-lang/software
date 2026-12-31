<?php
declare(strict_types=1);
require_once __DIR__.'/agent-activity-hub-v1.php';

/** Only bounded display fields cross into the private dashboard. Never forward a provider
 * payload, credentials, permission tokens, code, source text or serialized actions. */
function vp3_dashboard_group_v1(string $label,array $rows,string $coverage='ready'): array
{
    $items=[];
    if(!in_array($coverage,['ready','limited'],true))return ['label'=>$label,'items'=>[],'coverage'=>
        in_array($coverage,['disabled','unconfigured','forbidden'],true)?$coverage:'unavailable'];
    foreach(array_slice($rows,0,6) as $row){
        $title=vp3_agent_activity_text_v1($row['title']??'',150);
        if($title==='')continue;
        $item=['title'=>$title,'detail'=>vp3_agent_activity_text_v1($row['detail']??$row['summary']??$row['reason']??'',230)];
        $tag=$row['category']??$row['status']??$row['state']??$row['priority']??'';
        if(is_string($tag)&&preg_match('/\A[a-z_-]{1,32}\z/Di',$tag))$item['tag']=str_replace('_',' ',$tag);
        if(isset($row['at'])&&is_string($row['at'])&&strtotime($row['at'])!==false)$item['at']=gmdate(DATE_ATOM,strtotime($row['at']));
        $href=$row['url']??$row['result_url']??null;
        foreach($row['actions']??[] as $action){
            if(($action['kind']??'')==='task_notes'&&($action['list_id']??0)>0)$item['list']=(int)$action['list_id'];
            if(($action['kind']??'')==='song'&&isset($action['track_id']))$item['track']=(int)$action['track_id'];
            if(in_array($action['kind']??'',['url','chat','mission'],true))$href??=$action['href']??null;
        }
        // Keep only native read surfaces. The client also enforces the current origin.
        if(is_string($href)&&strlen($href)<=1200&&preg_match('~/(?:chat|track|calendar|calendar-event|appointments|scheduling|artist-listening-evidence|connections|agent-missions|missions|production-desk|video-editor|github-workspace|profile-commerce-products|profile-commerce-refund-requests|commerce|marketing|account|connected-sites|profile-agent|advertising)\.php\z~D',(string)parse_url($href,PHP_URL_PATH)))
            $item['href']=$href;
        $items[]=$item;
    }
    return compact('label','coverage','items');
}

function vp3_dashboard_mail_v1(?array $monitor,int $aid): array
{
    if(!$monitor)return [vp3_dashboard_group_v1('Inbox monitoring',[],'unconfigured')];
    $mail=$monitor['latest_arrivals']??null;
    $state=str_replace('_',' ',$monitor['state']);
    $latest=$monitor['latest']??null;
    $head=['title'=>'Inbox scan · '.$state,'detail'=>'Push · '.str_replace('_',' ',$monitor['push_state']??'unconfigured')];
    if(($latest['agent_id']??null)===$aid&&($latest['conversation_id']??0)>0&&($latest['message_id']??0)>0)
        $head['url']=vp3_agent_activity_chat_href_v1($aid,(int)$latest['conversation_id']).'&message_id='.(int)$latest['message_id'];
    $health=[$head];
    foreach(['last_attempt_at'=>'Last attempt','last_checked_at'=>'Last successful scan','next_check_at'=>'Next check'] as $k=>$label)
        $health[]=['title'=>$label,'detail'=>empty($monitor[$k])?'No time reported':'','at'=>$monitor[$k]??null];
    $groups=[];
    if($mail){
        $rows=[];
        foreach($mail['items'] as $m)$rows[]=['title'=>$m['subject']?:'(No subject)','detail'=>$m['from'],
            'category'=>$m['category'],'at'=>$m['received_at']??null];
        $batch=vp3_dashboard_group_v1('Latest arrivals',$rows,count($rows)<$mail['total']?'limited':'ready');
        $batch['metrics']=['Arrivals'=>$mail['total'],'Important'=>$mail['important'],'Replies'=>$mail['replies']];
        $batch['at']=$mail['at'];
        $groups[]=$batch;
    }
    $groups[]=vp3_dashboard_group_v1('Scan health',$health);
    if(isset($monitor['matters']['counts'])){
        $matters=$monitor['matters'];$counts=$matters['counts'];$rows=[];
        foreach($matters['items'] as $matter){
            if(!in_array($matter['stage'],['needs_review','reply_received','followup_due'],true))continue;
            $rows[]=['title'=>$matter['subject']?:'(No subject)','detail'=>$matter['from'],
                'status'=>$matter['stage'],'at'=>$matter['last_seen_at']];
        }
        $attention=vp3_dashboard_group_v1('Needs attention',$rows);
        $attention['metrics']=['Review'=>$counts['needs_review'],'Reply in'=>$counts['reply_received'],'Due'=>$counts['followup_due']];
        $groups[]=$attention;
    }
    return $groups;
}

/** A single on-demand read for the chosen specialist. Native permissions and scoping
 * stay in the same readers used by Chat. Never initiate a sync, capture or playback. */
function vp3_dashboard_source_v1(PDO $pdo,array $user,int $aid,int $cid,string $kind,array $policy): array
{
    $s=vp3_agent_activity_scope_v1($pdo,$user,$aid,$cid);
    $user=$s['user'];$uid=(int)$user['id'];
    $now=new DateTimeImmutable('now',new DateTimeZone('UTC'));
    $groups=[];
    $add=static function(string $label,array $rows,string $coverage='ready')use(&$groups):void{
        $groups[]=vp3_dashboard_group_v1($label,$rows,$coverage);
    };
    $read=static function(string $label,callable $reader)use($add):void{
        try{
            $page=$reader();
            $add($label,$page['items']??$page,$page['coverage']??'ready');
        }catch(Throwable $e){
            $add($label,[],in_array($e->getCode(),[401,403],true)?'forbidden':'unavailable');
        }
    };
    switch($kind){
    case 'production':
        require_once __DIR__.'/production-desk-v1.php';
        if(!vp3_desk_ready_v1($pdo)){$add('Productions',[],'unavailable');break;}
        $auth=static fn()=>vp3_phone_agent_workspace_owner_v1($pdo,$user,true);
        $boards=vp3_desk_call_v1($pdo,$uid,'specialist_briefing',[],$auth);
        $rows=[];$tasks=[];
        foreach($boards['boards'] as $board){
            $rows[]=['title'=>$board['title'],'status'=>$board['state'],'detail'=>count($board['stories']).' stories · '.
                count($board['tasks']).' open tasks · '.count($board['cuts']).' cuts'];
            foreach($board['tasks'] as $t)if($t['mine']||$t['overdue']||$t['progress']==='blocked')
                $tasks[]=['title'=>$t['title'],'status'=>$t['overdue']?'overdue':$t['progress'],'detail'=>$board['title'].' · '.$t['assigned_to']];
        }
        $add('Productions',$rows,$boards['next']?'limited':'ready');$add('Assigned or blocked',$tasks);
        break;
    case 'tasks':
        $read('Tasks',fn()=>vp3_agent_activity_tasks_v1($pdo,$s));
        $read('Lists',fn()=>vp3_agent_activity_lists_v1($pdo,$s));
        $read('Reminders',fn()=>vp3_agent_activity_reminders_v1($pdo,$s,$now));
        break;
    case 'planning':
        $agenda=vp3_agent_activity_planning_cards_v1($pdo,$s,$now);
        $read('Calendar',fn()=>$agenda['calendar']);
        $read('Appointments',fn()=>$agenda['appointments']);
        break;
    case 'research':
        require_once __DIR__.'/agent-top-of-mind-v1.php';
        $rows=[];
        foreach(['topic','artist'] as $type){
            $r=vp3_top_of_mind_research_result_v1($pdo,$uid,$aid,time(),$type);
            if($r)$rows[]=['title'=>$r[$type],'category'=>$type,'detail'=>str_replace('_',' ',$r['status']),'url'=>$r['chat_url']];
        }
        $add('Research in the past day',$rows);
        break;
    case 'brainstorm':
        require_once __DIR__.'/agent-initiative-brainstorm-specialist-v1.php';
        $ideas=vp3_brainstorm_report_v1($pdo,$user,$policy)['report']['ideas']??[];
        $add('Ideas for review',array_map(static fn($i)=>['title'=>$i['objective'],'detail'=>$i['rationale']],$ideas));
        break;
    case 'profile':
    case 'transcripts':
    case 'github':
    case 'connected-sites':
        require_once __DIR__.'/agent-coordination-sources-v1.php';
        $labels=['profile'=>'Profile activity','transcripts'=>'Transcript follow-ups','github'=>'Pull requests and checks','connected-sites'=>'Site reports'];
        $result=vp3_coordination_sources_v1($pdo,$user,$policy,null,$now,false,$kind);
        $rows=array_filter($result['items'],static fn($r)=>($r['specialist']??null)===$kind);
        $add($labels[$kind],$rows,$result['coverage'][$kind]??'unavailable');
        break;
    case 'media':
        require_once __DIR__.'/agent-activity-media-v1.php';
        $media=vp3_agent_activity_media_v1($pdo,$user,$aid);
        $byId=array_column($media['sections'],null,'id');
        $add('Listening history',$byId['songs']['items'],$media['coverage']['songs']);
        $read('My playlists',static function()use($pdo,$user,$aid,$cid){
            require_once __DIR__.'/music-chat-library-v1.php';
            $page=vp3_music_chat_playlist_list_v1($pdo,$user,$aid,$cid,6);
            return array_map(static fn($r)=>['title'=>$r['title'],'detail'=>$r['item_count'].' tracks','at'=>gmdate(DATE_ATOM,$r['updated_at'])],$page['playlists']);
        });
        $add('YouTube',$byId['youtube']['items'],$media['coverage']['youtube']);
        $read('Discoveries',static function()use($pdo,$user,$policy,$now){
            require_once __DIR__.'/agent-coordination-sources-v1.php';
            $r=vp3_coordination_sources_v1($pdo,$user,$policy,null,$now,false,'media');
            return ['items'=>array_filter($r['items'],static fn($i)=>($i['specialist']??null)==='media'),'coverage'=>$r['coverage']['media']??'unavailable'];
        });
        break;
    case 'gmail':
        require_once __DIR__.'/agent-connection-gmail-inbox-status-v1.php';
        $monitor=agent_connection_gmail_inbox_background_status_v1($pdo,$user,$aid,$now);
        $groups=vp3_dashboard_mail_v1($monitor,$aid);
        if($monitor)$read('Follow-ups',fn()=>vp3_agent_activity_gmail_watches_v1($pdo,$s,$now));
        break;
    case 'coding':
        vp3_coding_canvas_authority_v1($pdo,$user,$aid);
        $add('Active builds',vp3_agent_activity_coding_jobs_v1($pdo,$s));
        $read('Drafts',fn()=>vp3_agent_activity_canvases_v1($pdo,$s));
        break;
    case 'app-suggestions':
        require_once __DIR__.'/agent-initiative-opportunity-view-v1.php';
        $read('Proposed apps',fn()=>vp3_agent_activity_canvas_suggestions_v1($pdo,$s));
        break;
    case 'video':
        require_once __DIR__.'/agent-video-specialist-v1.php';
        $rows=[];
        foreach(vp3_video_specialist_submissions_v1($pdo,$uid,$aid,$cid) as $submission){
            $m=$submission['signal'];
            $rows[]=['title'=>$m['title'],'category'=>$m['media_type'],'detail'=>str_replace('_',' ',$m['routing']['state']??'library'),'url'=>$m['editor_url']];
        }
        $add('Submitted footage',$rows);
        break;
    case 'image-generator':
        require_once __DIR__.'/agent-top-of-mind-image-v1.php';
        $job=vp3_top_of_mind_image_status_v1($pdo,$user,$aid,$cid,time());
        $add('Latest generation',$job?[['title'=>'Image job #'.$job['run_id']]+$job]:[]);
        break;
    case 'annotation':
        require_once __DIR__.'/agent-annotation-workspace-v1.php';
        $read('Saved readings',fn()=>vp3_annotation_page_v1($pdo,$s));
        break;
    case 'canvas':
        $read('Recent projects',fn()=>vp3_agent_activity_canvases_v1($pdo,$s));
        break;
    case 'mission':
        $read('Open missions',fn()=>vp3_agent_activity_missions_v1($pdo,$s,$now,6));
        break;
    case 'advertising':
        require_once __DIR__.'/ad-daily-brief.php';
        if(!ad_daily_brief_allowed($pdo,$user,$aid,$cid)){$add('Ad performance',[],'unconfigured');break;}
        $local=$now->setTimezone(new DateTimeZone(user_calendar_default_timezone_v1300($pdo,$user)));
        $report=ad_daily_brief($pdo,$user,$aid,$cid,$local);
        $add('Yesterday’s campaigns',array_map(static fn($r)=>['title'=>$r['product'],
            'detail'=>$r['renders'].' impressions · '.$r['clicks'].' clicks · '.$r['saves'].' saves · '.$r['orders'].' orders'],$report['campaigns']??[]));
        break;
    case 'marketing':
        $read('Campaign opportunities',fn()=>vp3_agent_activity_marketing_v1($pdo,$s,$now));
        break;
    case 'fitness':
        require_once __DIR__.'/fitness-reports-v1.php';
        $read('Shared workouts',static function()use($pdo,$user){
            $brief=vp3_fit_brief_v1($pdo,$user);
            if(!$brief)return ['coverage'=>'unconfigured','items'=>[]];
            return ['items'=>array_map(static fn(string $line)=>['title'=>$line],$brief)];
        });
        break;
    case 'hardware':
        require_once __DIR__.'/hardware-specialist-v1.php';
        $groups=vp3_hardware_specialist_sources_v1($pdo,$user,$aid);
        break;
    case 'commerce':
        if(!agent_commerce_schema_ready_v800($pdo)){$add('Recent orders',[],'unavailable');break;}
        $orders=agent_commerce_orders_for_owner_v800($pdo,$uid,6);
        $add('Recent orders',array_map(static fn($r)=>['title'=>'Order '.$r['order_number'],'status'=>$r['payment_status'],
            'detail'=>str_replace('_',' ',$r['status']??''),'url'=>url('/commerce.php#orders')],
            array_filter($orders,static fn($r)=>(int)$r['owner_user_id']===$uid)));
        if(has_permission('profile_agent.access',$user)&&vp3_specialist_runtime_access_v1($pdo,$user,'profile')['allowed']){
            [$coverage,$review]=vp3_catch_up_orders_v1($pdo,$user);
            $add('Seller review',$review,$coverage);
        }
        break;
    case 'eyes':
        require_once __DIR__.'/agent-initiative-eyes-v1.php';
        $r=vp3_initiative_eyes_status_v1($pdo,$user,$policy+['agent_id'=>$aid]);
        $add('Agent Eyes in this Chat',[['title'=>isset($r['visit_state'])?'Visit · '.$r['visit_state']:'No current visit',
            'detail'=>'Greeting · '.str_replace('_',' ',$r['decision'])]]);
        break;
    case 'location':
        require_once __DIR__.'/agent-top-of-mind-specialists-v1.php';
        $status=vp3_location_specialist_status_v1($pdo,$user,$s['principal'],$aid,$cid,time());
        $add('Arrival alerts',$status?[['title'=>'This Chat']+$status]:[],$status?'ready':'unconfigured');
        break;
    case 'development':
        require_once __DIR__.'/agent-development-v1.php';
        if(!vp3_dev_schema_ready_v1($pdo)){$add('Development revisions',[],'unavailable');break;}
        $rows=vp3_dev_list_v1($pdo,vp3_dev_require_admin_v1($user),$cid);
        $add('Development revisions',array_map(static fn($r)=>['title'=>$r['request'],'status'=>$r['status'],
            'detail'=>$r['summary']?:$r['mode']],$rows));
        break;
    default: throw new InvalidArgumentException('Unknown dashboard.',422);
    }
    return ['groups'=>$groups,'as_of'=>$now->format(DATE_ATOM)];
}
