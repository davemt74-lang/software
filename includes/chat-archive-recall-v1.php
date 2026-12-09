<?php
declare(strict_types=1);

require_once __DIR__.'/private-owner-chat-v1.php';
require_once __DIR__.'/agent-memory-scope-v410.php';
require_once __DIR__.'/schema-metadata.php';

function vp3_chat_recall_scope_v1(PDO $db,array $user,int $agent,int $chat,bool $lock=false): array
{
    $scope=vp3_private_owner_chat_scope_v1($db,$user,$agent,$chat,$lock,true);
    if(!personal_capability_has_v242('agent_brain.access',$scope['user']))throw new RuntimeException('Brain access is required.',403);
    if(schema_metadata_table_exists($db,'chat_knowledge_context_r6')){
        $q=$db->prepare('SELECT scope_json,agent_namespace FROM chat_knowledge_context_r6 WHERE owner_user_id=? AND context_key=?');
        $q->execute([$scope['owner_user_id'],'cloud:'.$chat]);
        if($row=$q->fetch(PDO::FETCH_ASSOC)){
            require_once __DIR__.'/project-knowledge-r6.php';
            $namespace=vp3_cognitive_agent_namespace_v500($db,$scope['user'],$agent);
            if(!hash_equals($row['agent_namespace'],$namespace))throw new RuntimeException('Agent context changed.',403);
            $binding=knowledge_r6_scope(json_decode($row['scope_json'],true,16,JSON_THROW_ON_ERROR));
            if($binding['mode']==='off')throw new RuntimeException('Enable Knowledge in this Chat to search its archive.',403);
            if($binding['mode']!=='all'){
                knowledge_r6_authorize($db,$scope['user'],$binding);
                $scope['binding']=$binding;
            }
        }
    }
    return $scope;
}

function vp3_chat_recall_filters_v1(array $input): array
{
    $filters=[];
    foreach(['project'=>140,'topic'=>240,'from'=>10,'through'=>10] as $key=>$limit){
        $value=$input[$key]??'';
        if(!is_string($value)||mb_strlen($value)>$limit)throw new InvalidArgumentException('Invalid search filter.',422);
        $filters[$key]=trim($value);
    }
    foreach(['from','through'] as $key){
        $value=$filters[$key];
        if($value!==''&&(!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D',$value,$m)||!checkdate((int)$m[2],(int)$m[3],(int)$m[1])))
            throw new InvalidArgumentException('Use a valid calendar date.',422);
    }
    if($filters['from']!==''&&$filters['through']!==''&&$filters['from']>$filters['through'])throw new InvalidArgumentException('The end date precedes the start.',422);
    if(($input['here']??'')==='1')$filters['here']='1';
    return $filters;
}

/** Parse deliberate recall requests. Date boundaries follow the account calendar. */
function vp3_chat_recall_question_v1(string $query,DateTimeImmutable $today): array
{
    $q=trim($query," \n\r\t?!.");$dates=[];
    if(preg_match('/\b(?:between|from) (\d{4}-\d\d-\d\d) (?:and|to|through) (\d{4}-\d\d-\d\d)\b/i',$q,$m)){
        $dates=['from'=>$m[1],'through'=>$m[2]];$q=str_replace($m[0],'',$q);
    }elseif(preg_match('/\b(on|since|from|through) (\d{4}-\d\d-\d\d)\b/i',$q,$m)){
        $dates=match(strtolower($m[1])){'on'=>['from'=>$m[2],'through'=>$m[2]],'through'=>['through'=>$m[2]],default=>['from'=>$m[2]]};$q=str_replace($m[0],'',$q);
    }elseif(preg_match('/\b(last month|this month|last week|yesterday|today)\b/i',$q,$m)){
        $range=match(strtolower($m[1])){
            'last month'=>['first day of last month','last day of last month'],'this month'=>['first day of this month','today'],
            'last week'=>['monday last week','sunday last week'],'yesterday'=>['yesterday','yesterday'],default=>['today','today']};
        $dates=['from'=>$today->modify($range[0])->format('Y-m-d'),'through'=>$today->modify($range[1])->format('Y-m-d')];$q=str_replace($m[0],'',$q);
    }
    $q=preg_replace('~^(?:/recall\b|(?:search|find|recall)\s+(?:(?:my|our|the|old|archived|saved|past)\s+)*(?:chat(?:s| history)?|conversations?|messages?)\b|what did (?:we|i) (?:decide|agree|discuss|say)|(?:save|file) (?:a |the |this )?(?:decision|project summary))\s*(?:(?:about|regarding|on|for|in)\b)?\s*~iu','',$q);
    $project='';
    if(preg_match('/\bproject\s*:\s*(?:"([^"]+)"|([^,;]+))/iu',$q,$m)){
        $project=trim($m[1]?:$m[2]);$q=trim(str_replace($m[0],'',$q),' ,;');
    }
    if($project===''&&preg_match('/^(.+?)\s+(?:for|in) (?:the )?(.+?) project$/iu',trim($q),$m)){
        $project=trim($m[2]);$q=$m[1];
    }elseif($project===''&&preg_match('/^(?:the )?(.+?) project(?:\s+(?:about|regarding)\s+(.+))?$/iu',trim($q),$m)){
        $project=trim($m[1]);$q=$m[2]??'';
    }elseif($project===''&&preg_match('/^project\s+(.+?)(?:\s+(?:about|regarding)\s+(.+))?$/iu',trim($q),$m)){
        $project=trim($m[1]);$q=$m[2]??'';
    }
    $q=preg_replace('/^(?:(?:about|for|on|in|the|a)\s+)+/iu','',trim($q));
    return vp3_chat_recall_filters_v1(['topic'=>trim($q),'project'=>$project,'here'=>trim($q)===''&&$project===''&&!$dates&&preg_match('/^(save|file)\b/i',$query)?'1':'']+$dates);
}

function vp3_chat_recall_post_url_v1(int $agent,int $chat,int $message): string
{
    return url('/chat.php?agent='.($agent?:'system').'&conversation_id='.$chat.'&message_id='.$message);
}

/** Match the saved context of the source conversation under this Agent. */
function vp3_chat_recall_binding_sql_v1(PDO $db,string $mode,int $count): string
{
    $mysql=$db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql';
    $key=$mysql?"CONCAT('cloud:',c.id)":"('cloud:' || c.id)";
    $json="CASE WHEN JSON_VALID(k.scope_json) THEN k.scope_json ELSE '{}' END";
    $extract=static fn($field)=>($mysql?'JSON_UNQUOTE(':'')."JSON_EXTRACT($json,'$.$field')".($mysql?')':'');
    $field=$mode==='project'?'project_id':'folder_id';
    return 'EXISTS (SELECT 1 FROM chat_knowledge_context_r6 k WHERE k.owner_user_id=c.user_id AND k.context_key='.$key
        .' AND k.agent_namespace=? AND '.$extract('mode')."='$mode' AND CAST(".$extract($field).' AS CHAR) IN ('.implode(',',array_fill(0,$count,'?')).'))';
}

/** Apply filters in SQL before limiting; a cursor points to the last visible archive row. */
function vp3_chat_recall_posts_v1(PDO $db,array $scope,array $filters,DateTimeZone $zone,string $cursor='',array $ids=[],bool $lock=false): array
{
    $filters=vp3_chat_recall_filters_v1($filters);
    if(!$ids&&!array_filter($filters,static fn($v)=>$v!==''))return [];
    [$archive,$ap]=vp3_agent_memory_scope_sql_v410($scope['agent_id'],'a');
    [$chat,$cp]=vp3_agent_memory_scope_sql_v410($scope['agent_id'],'c');
    $skip="JSON_EXTRACT(CASE WHEN JSON_VALID(m.context_json) THEN m.context_json ELSE '{}' END,'$.skip_brain_archive')";
    $where=['a.user_id=?','c.user_id=a.user_id',$archive,$chat,"m.role IN ('user','assistant')",'m.role=a.role',
        "a.message_text=m.message","(m.role='assistant' OR m.user_id=a.user_id)",
        "(m.context_json IS NULL OR m.context_json='' OR JSON_VALID(m.context_json))","($skip IS NULL OR LOWER(CAST($skip AS CHAR)) IN ('0','false'))"];
    $args=[$scope['owner_user_id'],...$ap,...$cp];
    if(isset($scope['binding'])){
        $binding=$scope['binding'];$mode=$binding['mode'];
        $where[]=vp3_chat_recall_binding_sql_v1($db,$mode,1);
        $args[]=vp3_cognitive_agent_namespace_v500($db,$scope['user'],$scope['agent_id']);
        $args[]=(string)$binding[$mode.'_id'];
    }
    if(isset($filters['here'])){$where[]='c.id=?';$args[]=$scope['conversation_id'];}
    foreach(['team_workspace_id','artist_workspace_id','is_shared'] as $col){
        if(schema_metadata_column_exists($db,'chat_conversations',$col))$where[]="COALESCE(c.$col,0)=0";
    }
    $utc=new DateTimeZone('UTC');
    foreach(['from','through'] as $key){
        if($filters[$key]==='')continue;
        $date=new DateTimeImmutable($filters[$key].' 00:00:00',$zone);
        if($key==='through')$date=$date->modify('+1 day');
        $where[]='a.created_at '.($key==='from'?'>=':'<').' ?';$args[]=$date->setTimezone($utc)->format('Y-m-d H:i:s');
    }
    $terms=preg_split('/\s+/u',$filters['topic'],-1,PREG_SPLIT_NO_EMPTY);
    if(count($terms)>16)throw new InvalidArgumentException('Use up to 16 topic words.',422);
    $literal=static fn(string $term)=>'%'.strtr(mb_strtolower($term),['!'=>'!!','%'=>'!%','_'=>'!_']).'%';
    $textMatch="(LOWER(c.title) LIKE ? ESCAPE '!' OR LOWER(a.message_text) LIKE ? ESCAPE '!')";
    foreach(array_unique($terms) as $term){
        $where[]=$textMatch;array_push($args,$literal($term),$literal($term));
    }
    if($filters['project']!==''){
        $projectName=$filters['project'];
        $match=$textMatch;array_push($args,$literal($projectName),$literal($projectName));
        if(schema_metadata_table_exists($db,'chat_knowledge_context_r6')&&schema_metadata_table_exists($db,'research_projects_v2060')){
            require_once __DIR__.'/research-projects-v2060.php';
            $q=$db->prepare('SELECT * FROM research_projects_v2060 WHERE title=? AND deleted_at IS NULL');
            $q->execute([$projectName]);$projects=[];
            foreach($q->fetchAll(PDO::FETCH_ASSOC) as $project){
                if(vp3_research_project_role_v2060($db,$project,$scope['owner_user_id'])!=='')$projects[]=$project['public_id'];
            }
            if($projects){
                $match.=' OR '.vp3_chat_recall_binding_sql_v1($db,'project',count($projects));
                $args[]=vp3_cognitive_agent_namespace_v500($db,$scope['user'],$scope['agent_id']);array_push($args,...$projects);
            }
        }
        $where[]='('.$match.')';
    }
    if($cursor!==''){
        if(!preg_match('/^(\d{4}-\d\d-\d\d \d\d:\d\d:\d\d)\|(\d{1,18})$/D',$cursor,$m))throw new InvalidArgumentException('Invalid page position.',422);
        $where[]='(a.created_at<? OR (a.created_at=? AND a.id<?))';array_push($args,$m[1],$m[1],(int)$m[2]);
    }
    if($ids){
        if(count($ids)>12)throw new InvalidArgumentException('Choose up to 12 posts.',422);
        $where[]='m.id IN ('.implode(',',array_fill(0,count($ids),'?')).')';array_push($args,...$ids);
    }
    $q=$db->prepare('SELECT a.id archive_id,m.id,m.conversation_id,m.role,m.message,c.title,a.created_at FROM agent_chat_archive a
        JOIN chat_conversations c ON c.id=a.conversation_id JOIN chat_messages m ON m.id=a.source_message_id AND m.conversation_id=c.id
        WHERE '.implode(' AND ',$where).' ORDER BY a.created_at DESC,a.id DESC LIMIT 21'.vp3_private_owner_chat_lock_v1($db,$lock));
    $q->execute($args);$rows=$q->fetchAll(PDO::FETCH_ASSOC);
    foreach($rows as &$row){
        $row['revision']=hash('sha256',json_encode([$row['id'],$row['conversation_id'],$row['role'],$row['message'],$row['title'],$row['created_at']],JSON_THROW_ON_ERROR));
        $row['url']=vp3_chat_recall_post_url_v1($scope['agent_id'],(int)$row['conversation_id'],(int)$row['id']);
    }
    return $rows;
}

function vp3_chat_recall_selection_v1(PDO $db,array $scope,array $selection,DateTimeZone $zone,bool $lock=false): array
{
    if(!$selection||count($selection)>12)throw new InvalidArgumentException('Choose between one and twelve source posts.',422);
    $wanted=[];
    foreach($selection as $token){
        if(!is_string($token)||!preg_match('/^([1-9]\d{0,17})\.([a-f0-9]{64})$/D',$token,$m))throw new InvalidArgumentException('Invalid source selection.',422);
        $wanted[(int)$m[1]]=$m[2];
    }
    $posts=vp3_chat_recall_posts_v1($db,$scope,[],$zone,'',array_keys($wanted),$lock);
    if(count($posts)!==count($wanted))throw new RuntimeException('A source is no longer available. Search again.',409);
    foreach($posts as $post)if(!hash_equals($post['revision'],$wanted[(int)$post['id']]))throw new RuntimeException('A source changed. Review it again.',409);
    return array_reverse($posts);
}

/** The owner selects the excerpts and can edit the draft before filing. */
function vp3_chat_recall_draft_v1(array $posts,string $kind): string
{
    $lines=[];
    foreach($posts as $post){
        $text=trim(preg_replace('/\s+/u',' ',$post['message']));
        $sentences=preg_split('/(?<=[.!?])\s+/u',$text,-1,PREG_SPLIT_NO_EMPTY);
        $selected=$sentences[0]??'';
        if($kind==='decision')foreach($sentences as $sentence)if(preg_match('/\b(decided|agreed|approved|chosen|we will|we.ll|let.s (?:use|go with))\b/iu',$sentence)){$selected=$sentence;break;}
        $lines[]=mb_strimwidth($selected,0,320,'…').' ['.(count($lines)+1).']';
    }
    return implode("\n",$lines);
}

function vp3_chat_recall_save_v1(PDO $db,array $user,int $agent,int $chat,array $selection,DateTimeZone $zone,string $kind,int $folder,string $title,string $body,string $newFolder=''): int
{
    $newFolder=trim($newFolder);
    if(($folder>0&&$newFolder!=='')||mb_strlen($newFolder)>80)throw new InvalidArgumentException('Choose one folder destination.',422);
    if(!in_array($kind,['decision','summary'],true)||($folder<1&&$newFolder==='')||trim($title)===''||mb_strlen($title)>180||trim($body)===''||mb_strlen($body)>12000)
        throw new InvalidArgumentException('A folder, title and reviewed note are required.',422);
    $db->beginTransaction();
    try{
        $scope=vp3_chat_recall_scope_v1($db,$user,$agent,$chat,true);
        if(!personal_knowledge_available($scope['user'])||!personal_capability_has_v242('personal_knowledge.manage',$scope['user']))throw new RuntimeException('Knowledge management is unavailable.',403);
        if($newFolder!==''){
            foreach(personal_knowledge_folders($db,$scope['user']) as $candidate)
                if(mb_strtolower($candidate['folder_name'])===mb_strtolower($newFolder)){$folder=(int)$candidate['id'];break;}
            if(!$folder)$folder=(int)personal_knowledge_create_folder($db,$scope['user'],$newFolder)['id'];
        }
        if(!personal_knowledge_folder($db,$scope['user'],$folder,true))throw new RuntimeException('This folder is unavailable.',403);
        $posts=vp3_chat_recall_selection_v1($db,$scope,$selection,$zone,true);
        $content=trim($body)."\n\nChat sources\n";
        foreach($posts as $i=>$post)$content.='['.($i+1).'] '.$post['title'].' · '.$post['created_at']." UTC\n".$post['url']."\n";
        $key='chat-recall:'.hash('sha256',json_encode([$agent,$folder,$kind,$title,$body,array_column($posts,'revision')],JSON_THROW_ON_ERROR));
        $existing=personal_knowledge_note_by_key($db,$scope['user'],$key);
        $id=$existing?(int)$existing['id']:personal_knowledge_store($scope['user'],$key,$title,$content,$kind==='decision'?'Decision from Chat':'Project summary from Chat',$folder);
        $db->commit();return $id;
    }catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
}

function vp3_chat_recall_tool_v1(PDO $db,array $user,int $agent,int $chat,string $query): array
{
    $scope=vp3_chat_recall_scope_v1($db,$user,$agent,$chat);
    $zone=new DateTimeZone(user_calendar_default_timezone_v1300($db,$user));
    $folder='';
    if(preg_match('/^(?:save|file)\b.*?\s+(?:to|in) (?:the )?(?:folder\s*:\s*|folder\s+)(.+)$/iu',$query,$m)){
        $folder=trim($m[1]," \".!");$query=substr($query,0,strrpos($query,$m[1]));
        $query=preg_replace('/\s+(?:to|in) (?:the )?folder\s*:?\s*$/iu','',$query);
    }
    $filters=vp3_chat_recall_question_v1($query,new DateTimeImmutable('now',$zone));
    $kind=preg_match('/\b(decide|decisions?|agree)\b/i',$query)?'decision':'summary';
    $url=url('/chat-recall.php?'.http_build_query(['agent'=>$agent,'chat'=>$chat,'kind'=>$kind,'folder_name'=>$folder]+$filters));
    $rows=vp3_chat_recall_posts_v1($db,$scope,$filters,$zone);
    $result=vp3_agent_tool_empty_v400();$result['handled']=true;
    $result['answer']=!array_filter($filters)?'Choose a project, date or topic to search your archived Chat posts.':($rows?'Matching posts from your Chat archive:':'No eligible archived Chat posts matched these filters.');
    foreach(array_slice($rows,0,5) as $row){
        $title=$row['title'].' · '.$row['created_at'].' UTC';
        $result['answer'].="\n\n".$title.' — '.mb_strimwidth(trim(preg_replace('/\s+/u',' ',$row['message'])),0,250,'…');
        $result['sources'][]=['source'=>'chat-post:'.$row['id'],'title'=>$title,'url'=>$row['url']];
    }
    $result['actions'][]=['type'=>'open_url','label'=>'Review posts and save to Knowledge','url'=>$url];
    if(preg_match('/^(save|file)\b/i',$query))$result['answer'].="\n\nChoose the source posts and review the destination folder to save.";
    return $result;
}
