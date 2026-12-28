<?php
declare(strict_types=1);

/** Stonefellow v142 + VP3 v4.10 — confidence-aware, Agent-scoped Brain retrieval. */
function agent_brain_v99_rows(string $sql,array $params=[]): array
{
    $pdo=db();if(!$pdo)return [];try{$stmt=$pdo->prepare($sql);$stmt->execute($params);return $stmt->fetchAll()?:[];}catch(Throwable $e){return [];}
}
function agent_brain_v99_scalar(string $sql,array $params=[]): int
{
    $pdo=db();if(!$pdo)return 0;try{$stmt=$pdo->prepare($sql);$stmt->execute($params);return (int)$stmt->fetchColumn();}catch(Throwable $e){return 0;}
}
function agent_brain_v99_text(mixed $value,int $max=500): string
{
    $text=trim(preg_replace('/\s+/u',' ',(string)$value)??(string)$value);return mb_strimwidth($text,0,$max,'…');
}
function agent_brain_v99_history_intent(string $query): bool
{
    $q=mb_strtolower($query);foreach(['agent brain','my brain','my history','full history','recent history','memory','memories','what have i been','what was i working','what am i working','what did i','what have i','recent pattern','patterns','recurring','unfinished','open task','open tasks','commitment','recent edits','edit history','ledger','studio history','tool history','activity history','lately','recently','last session','previous session','where did i leave off','resume my'] as $needle)if(str_contains($q,$needle))return true;return false;
}
function agent_brain_v99_terms(string $query): array
{
    $stop=array_flip(['the','and','for','with','from','that','this','what','when','where','which','who','why','how','have','has','had','been','being','was','were','are','is','am','did','does','do','my','me','i','you','your','our','we','a','an','to','of','in','on','at','it','its','about','show','tell','give','agent','brain','history','recent','recently','last','latest','please','look','review']);$parts=preg_split('/[^\pL\pN._-]+/u',mb_strtolower($query))?:[];return array_slice(array_values(array_unique(array_filter($parts,static fn(string $x):bool=>mb_strlen($x)>=3&&!isset($stop[$x])))),0,14);
}
function agent_brain_v123_aliases(): array
{
    return ['song'=>['track','music','recording'],'track'=>['song','music','recording'],'release'=>['album','launch','publish','distribution'],'album'=>['release','record'],'vocal'=>['voice','singer','singing'],'voice'=>['vocal','speech'],'drums'=>['rhythm','percussion'],'mix'=>['mixer','levels','balance','audio'],'master'=>['mastering','final','release'],'show'=>['concert','gig','venue','performance'],'concert'=>['show','gig','venue'],'video'=>['editor','timeline','media'],'message'=>['contact','reply','inbox'],'task'=>['todo','commitment','work','action'],'todo'=>['task','commitment'],'deadline'=>['due','schedule'],'listen'=>['listening','analytics','plays','audience'],'studio'=>['stem','mix','production','recording']];
}
function agent_brain_v123_vector(string $text,int $dimensions=192): array
{
    $features=[];$terms=agent_brain_v99_terms($text);$aliases=agent_brain_v123_aliases();foreach($terms as $term){$features[$term]=($features[$term]??0)+1.0;foreach($aliases[$term]??[] as $alias)$features[$alias]=($features[$alias]??0)+0.55;}for($i=0;$i<count($terms)-1;$i++)$features[$terms[$i].'_'.$terms[$i+1]]=($features[$terms[$i].'_'.$terms[$i+1]]??0)+0.7;$vector=[];foreach($features as $feature=>$weight){$idx=(int)(sprintf('%u',crc32((string)$feature))%$dimensions);$vector[$idx]=($vector[$idx]??0)+(float)$weight;}return $vector;
}
function agent_brain_v123_cosine(array $a,array $b): float
{
    if(!$a||!$b)return 0.0;$dot=$na=$nb=0.0;foreach($a as $i=>$v){$na+=$v*$v;if(isset($b[$i]))$dot+=$v*$b[$i];}foreach($b as $v)$nb+=$v*$v;return $na>0&&$nb>0?$dot/(sqrt($na)*sqrt($nb)):0.0;
}
function agent_brain_v99_pick(array $rows,array $terms,int $limit,bool $deep,callable $textFn,array $context=[]): array
{
    if(!$rows)return [];$query=implode(' ',$terms);$qv=agent_brain_v123_vector($query);$ranked=[];foreach(array_values($rows) as $i=>$row){$text=mb_strtolower((string)$textFn($row));$hits=0;foreach($terms as $term)if(str_contains($text,$term))$hits++;$semantic=agent_brain_v123_cosine($qv,agent_brain_v123_vector($text));$recency=max(0,42-$i)/42;$confidence=array_key_exists('confidence',$row)&&function_exists('agent_memory_v123_rank')?agent_memory_v123_rank($row,$query,$context):0.5;$score=($hits*1.05)+($semantic*1.45)+($recency*.28)+($confidence*.82);$ranked[]=['row'=>$row,'hits'=>$hits,'semantic'=>$semantic,'confidence'=>$confidence,'score'=>$score];}usort($ranked,static fn(array $a,array $b):int=>$b['score']<=>$a['score']);$out=[];foreach($ranked as $item){if($terms&&$item['hits']===0&&$item['semantic']<0.12&&$item['confidence']<0.55&&!$deep)continue;$out[]=$item['row'];if(count($out)>=$limit)break;}return $out?:array_slice($rows,0,$limit);
}
function agent_brain_v99_json_value(mixed $value): string
{
    if(is_bool($value))return $value?'true':'false';if($value===null)return 'null';if(is_scalar($value))return agent_brain_v99_text((string)$value,100);$json=json_encode($value,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);return agent_brain_v99_text(is_string($json)?$json:'',160);
}
function agent_brain_v99_edit_changes(string $json,int $limit=10): string
{
    $rows=json_decode($json,true);if(!is_array($rows))return '';$lines=[];foreach(array_slice($rows,0,$limit) as $c)if(is_array($c))$lines[]=agent_brain_v99_text((string)($c['path']??'change'),120).': '.agent_brain_v99_json_value($c['before']??null).' -> '.agent_brain_v99_json_value($c['after']??null);return implode('; ',$lines);
}
function agent_brain_v123_system_context(array $user,int $conversationId): array
{
    $out=[];if($conversationId>0&&function_exists('agent_brain_v122_memory')){$state=agent_brain_v122_memory($user,'conversation_state','conversation:'.$conversationId);if($state)$out[]=['source'=>'agent-brain:conversation-state','title'=>'Current conversation state','text'=>(string)$state['memory_text']];$summary=agent_brain_v122_memory($user,'conversation_summary','conversation:'.$conversationId);if($summary)$out[]=['source'=>'agent-brain:rolling-summary','title'=>'Rolling conversation summary','text'=>(string)$summary['memory_text']];}return $out;
}

function agent_brain_v99_context(array $user,string $query,int $limit=12): array
{
    if(!agent_brain_schema_ready())return [];$pdo=db();$uid=(int)($user['id']??0);if(!$pdo||$uid<1)return [];
    $activity=function_exists('agent_activity_v94_snapshot')?agent_activity_v94_snapshot($user,'chat',[]):[];$conversationId=0;
    if(table_exists('agent_activity_state')){$r=agent_brain_v99_rows('SELECT details_json FROM agent_activity_state WHERE user_id=? LIMIT 1',[$uid])[0]??[];$d=json_decode((string)($r['details_json']??''),true);if(is_array($d))$conversationId=max(0,(int)($d['conversation_id']??0));}
    $hasCurrent=is_array($GLOBALS['VP3_AGENT_MEMORY_SCOPE_V410']??null)&&(int)(($GLOBALS['VP3_AGENT_MEMORY_SCOPE_V410']['user_id']??0))===$uid;
    if(!$hasCurrent&&$conversationId>0){try{vp3_agent_memory_scope_from_conversation_v410($user,$conversationId,true);$hasCurrent=true;}catch(Throwable $e){$conversationId=0;}}
    $agentId=vp3_agent_memory_scope_current_v410($user);[$memoryScope,$memoryParams]=vp3_agent_memory_scope_sql_v410($agentId,'m');[$archiveScope,$archiveParams]=vp3_agent_memory_scope_sql_v410($agentId,'a');[$conversationScope,$conversationParams]=vp3_agent_memory_scope_sql_v410($agentId,'c');
    if($conversationId>0&&vp3_agent_memory_scope_conversation_id_v410($pdo,$uid,$conversationId)!==$agentId)$conversationId=0;
    if($conversationId<1){$s=$pdo->prepare('SELECT c.id FROM chat_conversations c WHERE c.user_id=? AND '.$conversationScope.' ORDER BY c.updated_at DESC,c.id DESC LIMIT 1');$s->execute(array_merge([$uid],$conversationParams));$conversationId=(int)$s->fetchColumn();}
    if(function_exists('agent_memory_v123_reconcile_user'))agent_memory_v123_reconcile_user($user);
    $deep=agent_brain_v99_history_intent($query);$terms=agent_brain_v99_terms($query);$context=[];if(function_exists('player_history_brain_context'))foreach(player_history_brain_context($user,$query,$agentId) as $item)$context[]=$item;if(function_exists('tv_brain_context_v1')&&table_exists('tv_watching_records_v1'))foreach(tv_brain_context_v1($pdo,$user,$query) as $item)$context[]=$item;foreach(agent_brain_v123_system_context($user,$conversationId) as $item)$context[]=$item;
    require_once __DIR__.'/agent-media-preferences-v1.php';
    require_once __DIR__.'/media-library-lyrics.php';
    foreach(vp3_lyrics_brain_context($pdo,$user,$agentId,$conversationId,$query) as $item)$context[]=$item;
    require_once __DIR__.'/music-hosting-activity-v1.php';
    if(function_exists('sw_ops_brain')){
        try{foreach(sw_ops_brain($pdo,$user,$agentId,$conversationId,$query) as $item)$context[]=$item;}
        catch(Throwable){/* An unavailable site cannot supply evidence. */}
    }
    foreach(music_hosting_brain_v1($pdo,$user,$agentId,$conversationId,$query) as $item)$context[]=$item;
    foreach(vp3_media_preferences_brain_context_v1($pdo,$user,$agentId,$conversationId,$query) as $item)$context[]=$item;
    if(preg_match('/\b(?:music|songs?|tracks?|playlists?|listen(?:ing)?|youtube)\b/iu',$query)){
        $context[]=['source'=>'agent-brain:music-commands','title'=>'Listening suggestions and playlists',
            'text'=>'Choose playable recordings from the verified public VP3 catalog. Offer Play “title” by artist and keep each track ID in playlist order. '
                .'If several recordings match, ask which one. For fresh external discovery, offer Search YouTube followed by the topic. Wait for the owner to choose playback or search.'];
    }

    $archiveCount=agent_brain_v99_scalar('SELECT COUNT(*) FROM agent_chat_archive a WHERE a.user_id=? AND '.$archiveScope,array_merge([$uid],$archiveParams));
    $memoryCount=agent_brain_v99_scalar('SELECT COUNT(*) FROM agent_memory_items m WHERE m.user_id=? AND '.$memoryScope.' AND m.is_active=1',array_merge([$uid],$memoryParams));
    $counts=['archived messages: '.$archiveCount,'active memories: '.$memoryCount];
    foreach(['edit events'=>'agent_edit_events','Studio sessions'=>'agent_studio_sessions','activity transitions'=>'agent_activity_events'] as $label=>$table)if(table_exists($table))$counts[]=$label.': '.agent_brain_v99_scalar("SELECT COUNT(*) FROM {$table} WHERE user_id=?",[$uid]);
    if(table_exists('agent_tool_history'))$counts[]='tool actions: '.agent_brain_v99_scalar('SELECT COUNT(*) FROM agent_tool_history t JOIN chat_conversations c ON c.id=t.conversation_id AND c.user_id=t.user_id WHERE t.user_id=? AND '.$conversationScope,array_merge([$uid],$conversationParams));
    $context[]=['source'=>'agent-brain:overview','title'=>'Agent Brain live overview','text'=>implode(' · ',$counts).' · Agent scope: '.($agentId>0?'user Agent '.$agentId:'system Agent').'. Retrieval: lexical + semantic + confidence + recency + reinforcement.'];

    $rows=agent_brain_v99_rows('SELECT m.id,m.memory_type,m.subject,m.memory_text,m.occurrence_count,m.confidence,m.last_seen_at,m.metadata_json FROM agent_memory_items m WHERE m.user_id=? AND '.$memoryScope.' AND m.is_active=1 ORDER BY m.last_seen_at DESC,m.id DESC LIMIT 160',array_merge([$uid],$memoryParams));
    $rows=agent_brain_v99_pick($rows,$terms,$deep?22:10,$deep,static fn(array $r):string=>implode(' ',[$r['memory_type']??'',$r['subject']??'',$r['memory_text']??'']),$activity);
    if($rows){$lines=[];foreach($rows as $r){$effective=function_exists('agent_memory_v123_effective_confidence')?agent_memory_v123_effective_confidence($r):(float)$r['confidence'];$meta=function_exists('agent_memory_v123_metadata')?agent_memory_v123_metadata($r):[];$status=(string)($meta['task_status']??'');$lines[]='['.$r['last_seen_at'].'] '.strtoupper((string)$r['memory_type']).' · '.agent_brain_v99_text($r['subject'],110).': '.agent_brain_v99_text($r['memory_text'],360).' · confidence '.number_format($effective,2).($status!==''?' · status '.$status:'');}$context[]=['source'=>'agent-brain:memory','title'=>'Confidence-ranked Agent Brain memory','text'=>implode("\n",$lines)];}
    if(function_exists('agent_memory_v123_tasks')){$tasks=agent_memory_v123_tasks($user,false);if($tasks){$lines=[];foreach(array_slice($tasks,0,12) as $t)$lines[]=strtoupper((string)$t['status']).' · '.agent_brain_v99_text($t['title'],120).': '.agent_brain_v99_text($t['text'],300).($t['due_at']!==''?' · due '.$t['due_at']:'').' · confidence '.number_format((float)$t['confidence'],2);$context[]=['source'=>'agent-brain:tasks','title'=>'Open task and commitment lifecycle','text'=>implode("\n",$lines)];}}
    if(function_exists('homeserver_shared_v210_context_items')){
        $homeItems=homeserver_shared_v210_context_items($user,$query,24);
        if($homeItems){
            $grouped=[];
            foreach($homeItems as $item){
                $dataset=(string)($item['dataset']??'context');
                $grouped[$dataset][]='['.(string)($item['updated_at']??'current').'] '.agent_brain_v99_text($item['title']??ucfirst($dataset),140).': '.agent_brain_v99_text($item['text']??'',420);
            }
            foreach($grouped as $dataset=>$lines)$context[]=[
                'source'=>'homeserver:'.$dataset,
                'title'=>$dataset==='memory'
                  ? 'HomeServer Agent Brain memory · canonical continuity'
                  : 'HomeServer '.ucfirst($dataset).' · shared Agent fabric',
                'text'=>implode("\n",array_slice($lines,0,8)),
            ];
        }
    }

    if(function_exists('homeserver_reconciliation_v246_state')){
        $reconciliation=homeserver_reconciliation_v246_state($uid);
        $summary=is_array($reconciliation['last_summary']??null)?$reconciliation['last_summary']:[];
        $changes=(int)($summary['created']??0)+(int)($summary['updated']??0)
          +(int)($summary['restored']??0)+(int)($summary['tombstoned']??0);
        $context[]=[
          'source'=>'homeserver:reconciliation',
          'title'=>'HomeServer continuity reconciliation',
          'text'=>implode("\n",[
            'State: '.(!empty($reconciliation['needs_reconciliation'])?'reconciliation required':'current'),
            'Last reconciled: '.((string)($reconciliation['last_reconciled_at']??'')?:'not yet'),
            'Last continuity changes: '.$changes,
            'Created: '.(int)($summary['created']??0).' · updated: '.(int)($summary['updated']??0)
              .' · restored: '.(int)($summary['restored']??0).' · retired mirrors: '.(int)($summary['tombstoned']??0),
            'Conflict count: '.(int)($summary['conflicts']??0),
            !empty($reconciliation['last_error'])
              ?'Last reconciliation attempt failed; HomeServer-backed context should be treated as stale.'
              :'No reconciliation failure is currently recorded.',
          ]),
        ];
    }

    if(function_exists('homeserver_execution_v220_projection')){
        $routing=homeserver_execution_v220_projection((int)($user['id']??0));
        $routes=is_array($routing['routes']??null)?$routing['routes']:[];
        $lines=[
          'HomeServer: '.(!empty($routing['connected'])?'connected':'offline').' · version '.((string)($routing['homeserver_version']??'')?:'unknown'),
          'Agent compute: '.(string)($routes['agent_compute']??'cloud'),
          'Local files: '.(string)($routes['local_files']??'unavailable'),
          'Local knowledge: '.(string)($routes['local_knowledge']??'unavailable'),
          'Local tools: '.(string)($routes['local_tools']??'unavailable'),
          'Local voice: '.(string)($routes['local_voice']??'unavailable'),
          'Devices: '.(string)($routes['devices']??'unavailable'),
        ];
        $context[]=[
          'source'=>'homeserver:execution-routing',
          'title'=>'HomeServer execution availability',
          'text'=>implode("\n",$lines),
        ];
    }

    if(function_exists('vp3_system_apps_agent_context_items_v150')){
        foreach(vp3_system_apps_agent_context_items_v150($user,$query,$pdo) as $item)$context[]=$item;
    }

    if(function_exists('vp3_system_apps_health_context_items_v170')){
        foreach(vp3_system_apps_health_context_items_v170($user,$query,$pdo) as $item)$context[]=$item;
    }

    $archiveRows=agent_brain_v99_rows('SELECT a.conversation_id,a.role,a.input_mode,a.message_text,a.created_at FROM agent_chat_archive a WHERE a.user_id=? AND '.$archiveScope.' ORDER BY a.created_at DESC,a.id DESC LIMIT 160',array_merge([$uid],$archiveParams));
    $archiveRows=agent_brain_v99_pick($archiveRows,$terms,$deep?24:8,$deep,static fn(array $r):string=>(string)($r['message_text']??''),$activity);if($archiveRows){$lines=[];foreach(array_reverse($archiveRows) as $r)$lines[]='['.$r['created_at'].' · conversation '.(int)$r['conversation_id'].'] '.strtoupper((string)$r['role']).': '.agent_brain_v99_text($r['message_text'],440);$context[]=['source'=>'agent-brain:conversation-history','title'=>'Retrieved conversation history','text'=>implode("\n",$lines)];}

    if(table_exists('agent_tool_history')){$toolRows=agent_brain_v99_rows('SELECT t.conversation_id,t.tool_key,t.request_text,t.status,t.result_json,t.created_at FROM agent_tool_history t JOIN chat_conversations c ON c.id=t.conversation_id AND c.user_id=t.user_id WHERE t.user_id=? AND '.$conversationScope.' ORDER BY t.created_at DESC,t.id DESC LIMIT 80',array_merge([$uid],$conversationParams));$toolRows=agent_brain_v99_pick($toolRows,$terms,$deep?14:5,$deep,static fn(array $r):string=>implode(' ',[$r['tool_key']??'',$r['request_text']??'',$r['status']??'',$r['result_json']??'']),$activity);if($toolRows){$lines=[];foreach($toolRows as $r)$lines[]='['.$r['created_at'].'] '.$r['tool_key'].' · '.$r['status'].' · '.agent_brain_v99_text($r['request_text'],250);$context[]=['source'=>'agent-brain:tool-history','title'=>'Relevant Agent tool actions','text'=>implode("\n",$lines)];}}

    $patterns=[];foreach(agent_brain_v99_rows("SELECT m.subject,m.occurrence_count,m.last_seen_at FROM agent_memory_items m WHERE m.user_id=? AND {$memoryScope} AND m.is_active=1 AND m.memory_type='theme' ORDER BY m.occurrence_count DESC,m.last_seen_at DESC LIMIT 10",array_merge([$uid],$memoryParams)) as $r)$patterns[]='Recurring theme: '.agent_brain_v99_text($r['subject'],100).' · '.(int)$r['occurrence_count'].' occurrences · last '.$r['last_seen_at'];if($patterns)$context[]=['source'=>'agent-brain:patterns','title'=>'Longitudinal Agent Brain patterns','text'=>implode("\n",$patterns)];

    if(table_exists('agent_edit_events')){$editRows=agent_brain_v99_rows('SELECT editor_kind,project_id,source_kind,action_key,request_text,playhead_seconds,changes_json,created_at FROM agent_edit_events WHERE user_id=? ORDER BY created_at DESC,id DESC LIMIT 100',[$uid]);$editRows=agent_brain_v99_pick($editRows,$terms,$deep?16:6,$deep,static fn(array $r):string=>implode(' ',[$r['editor_kind']??'',$r['action_key']??'',$r['request_text']??'',$r['changes_json']??'']),$activity);if($editRows){$lines=[];foreach($editRows as $r){$line='['.$r['created_at'].'] '.strtoupper((string)$r['editor_kind']).' project '.(int)$r['project_id'].' · '.$r['action_key'];if(trim((string)$r['request_text'])!=='')$line.=' · request: '.agent_brain_v99_text($r['request_text'],230);$changes=agent_brain_v99_edit_changes((string)$r['changes_json']);if($changes!=='')$line.=' · changes: '.$changes;$lines[]=$line;}$context[]=['source'=>'agent-brain:edit-ledger','title'=>'Relevant Studio and Video edits','text'=>implode("\n",$lines)];}}
    if(table_exists('agent_studio_sessions')){$sessions=agent_brain_v99_rows('SELECT id,track_id,last_activity_at FROM agent_studio_sessions WHERE user_id=? ORDER BY last_activity_at DESC,id DESC LIMIT 12',[$uid]);if($sessions){$lines=[];foreach($sessions as $r)$lines[]='Studio session '.(int)$r['id'].' · track '.(int)$r['track_id'].' · last '.$r['last_activity_at'];$context[]=['source'=>'agent-brain:studio-history','title'=>'Stem Studio sessions','text'=>implode("\n",$lines)];}}
    if(table_exists('agent_activity_events')){$eventRows=agent_brain_v99_rows('SELECT surface,task_kind,task_title,previous_state,activity_state,reason,created_at FROM agent_activity_events WHERE user_id=? ORDER BY created_at DESC,id DESC LIMIT 60',[$uid]);$eventRows=agent_brain_v99_pick($eventRows,$terms,$deep?12:5,$deep,static fn(array $r):string=>implode(' ',[$r['task_title']??'',$r['task_kind']??'',$r['surface']??'',$r['reason']??'']),$activity);if($eventRows){$lines=[];foreach($eventRows as $r)$lines[]='['.$r['created_at'].'] '.strtoupper((string)$r['previous_state']).' -> '.strtoupper((string)$r['activity_state']).' · '.agent_brain_v99_text($r['task_title'],180).' · '.agent_brain_v99_text($r['reason'],180);$context[]=['source'=>'agent-brain:activity-history','title'=>'Agent activity transitions','text'=>implode("\n",$lines)];}}
    $assets=[];if(table_exists('video_editor_projects'))foreach(agent_brain_v99_rows('SELECT id,title,updated_at FROM video_editor_projects WHERE user_id=? ORDER BY updated_at DESC,id DESC LIMIT 8',[$uid]) as $r)$assets[]='Video project '.(int)$r['id'].' · '.agent_brain_v99_text($r['title'],160).' · updated '.$r['updated_at'];if(table_exists('user_media_assets'))foreach(agent_brain_v99_rows('SELECT id,media_type,title,created_at FROM user_media_assets WHERE user_id=? ORDER BY created_at DESC,id DESC LIMIT 8',[$uid]) as $r)$assets[]='Media '.(int)$r['id'].' · '.$r['media_type'].' · '.agent_brain_v99_text($r['title'],160).' · '.$r['created_at'];if($assets)$context[]=['source'=>'agent-brain:production-assets','title'=>'Recent production projects and media','text'=>implode("\n",$assets)];
    return array_slice($context,0,max(1,min(18,$limit)));
}
