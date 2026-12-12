<?php
declare(strict_types=1);
require_once __DIR__.'/knowledge.php';
require_once __DIR__.'/shared-folders-v161.php';

/** The Knowledge browser also works during a rolling upgrade. Orphans stay visible at the root. */
function vp3_learning_tree_v1(PDO $pdo,int $owner): array
{
    $parents=[];$children=[];
    if($owner>0&&table_exists('agent_learning_folders_v1')){
        $q=$pdo->prepare('SELECT l.parent_id,l.folder_id FROM agent_learning_folders_v1 l
            JOIN artist_transcript_folders_v177 p ON p.id=l.parent_id AND p.created_by_user_id=l.owner_user_id
            JOIN artist_transcript_folders_v177 f ON f.id=l.folder_id AND f.created_by_user_id=l.owner_user_id
            WHERE l.owner_user_id=? AND l.folder_id<>l.parent_id');
        $q->execute([$owner]);
        foreach($q->fetchAll(PDO::FETCH_ASSOC) as $edge){
            $parent=(int)$edge['parent_id'];$child=(int)$edge['folder_id'];
            $parents[$child]=$parent;$children[$parent][]=$child;
        }
    }
    return [$parents,$children];
}

function vp3_learning_can_file_v1(PDO $pdo,array $user): bool
{
    return db()===$pdo&&personal_knowledge_available($user)&&personal_capability_has_v242('personal_knowledge.manage',$user)
        &&shared_folders_v161_ready()&&table_exists('agent_learning_folders_v1')&&table_exists('knowledge_chunks')
        &&(!function_exists('shared_knowledge_index_sync_item_v236')||table_exists('shared_knowledge_index'));
}

/** Caller holds the owner lock. Reuse both folders across corrections and title edits. */
function vp3_learning_folder_v1(PDO $pdo,array $user,int $aid,int $cid,array $item): int
{
    $uid=(int)$user['id'];$params=[$uid,$aid,$cid,$item['id']];
    $q=$pdo->prepare('SELECT l.parent_id,l.folder_id FROM agent_learning_folders_v1 l
        WHERE owner_user_id=? AND agent_id=? AND conversation_id=? AND activity_id=?');
    $q->execute($params);$old=$q->fetch(PDO::FETCH_ASSOC);
    $q=$pdo->prepare('SELECT p.id FROM artist_transcript_folders_v177 p
        JOIN agent_learning_folders_v1 l ON l.owner_user_id=p.created_by_user_id AND l.parent_id=p.id
        WHERE p.created_by_user_id=? ORDER BY p.id LIMIT 1');
    $q->execute([$uid]);$parent=(int)$q->fetchColumn();
    $find=$pdo->prepare('SELECT id FROM artist_transcript_folders_v177 WHERE created_by_user_id=? AND folder_name=? LIMIT 1');
    if(!$parent){
        $find->execute([$uid,'Learning exercises']);
        $parent=(int)$find->fetchColumn()?: (int)shared_folders_v161_create($pdo,$user,'Learning exercises')['id'];
    }
    $folder=$old?shared_folders_v161_get($pdo,$user,(int)$old['folder_id']):null;
    if(!$folder||(int)$folder['id']===$parent){
        $base=shared_folders_v161_clean_name(mb_substr($item['title'],0,80));
        $name=$base;$number=1;
        $find->execute([$uid,$name]);
        while($find->fetchColumn()){
            $suffix=' ('.(++$number).')';
            $name=rtrim(mb_substr($base,0,80-mb_strlen($suffix))).$suffix;
            $find->execute([$uid,$name]);
        }
        $folder=shared_folders_v161_create($pdo,$user,$name);
    }
    $id=(int)$folder['id'];
    if($old)$pdo->prepare('UPDATE agent_learning_folders_v1 SET parent_id=?,folder_id=?
        WHERE owner_user_id=? AND agent_id=? AND conversation_id=? AND activity_id=?')->execute([$parent,$id,...$params]);
    else $pdo->prepare('INSERT INTO agent_learning_folders_v1(owner_user_id,agent_id,conversation_id,activity_id,parent_id,folder_id)
        VALUES(?,?,?,?,?,?)')->execute([...$params,$parent,$id]);
    return $id;
}

function vp3_learning_note_v1(array $trial,array $r): string
{
    $a=$trial['activity']??null;
    $lines=[$r['title'],$r['topic']];
    if($a){
        $lines[]='';$lines[]=$trial['lesson']['share'];$lines[]=$trial['lesson']['teach'];
        if($a['kind']==='snippet'){
            $lines[]='';$lines[]='Calculation';
            foreach($a['inputs'] as $i=>$x)$lines[]='x'.$i.' = '.$x['label'].' ('.$x['min'].' to '.$x['max'].')';
            $lines[]=$a['output'].' = '.vp3_learning_formula_v1($a['program']);
            $lines[]='Postfix tokens  '.json_encode($a['program'],JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
        }
        $lines[]='';$lines[]=$a['question'];
        foreach($a['choices'] as $choice)$lines[]='• '.$choice['label'].' — '.$choice['result'];
    }
    return implode("\n",$lines);
}

function vp3_learning_formula_v1(array $code): string
{
    $stack=[];
    foreach($code as $token){
        if(!in_array($token,['+','-','*','/'],true))$stack[]=(string)$token;
        else{
            $b=array_pop($stack);$a=array_pop($stack);
            $stack[]='('.$a.' '.$token.' '.$b.')';
        }
    }
    return $stack[0];
}

function vp3_learning_response_text_v1(array $r): string
{
    $lines=[match($r['answer']){'more'=>'More like this','different'=>'Different angle','pass'=>'Pass'}];
    if(isset($r['choice']))$lines[]='Selected '.$r['choice'];
    foreach($r['priorities']??[] as $p)$lines[]=$p['label'].'  '.$p['weight'].'/10';
    foreach($r['inputs']??[] as $x)$lines[]=$x['label'].'  '.$x['value'];
    if(isset($r['result']))$lines[]=$r['result'];
    $lines[]=gmdate('Y-m-d H:i',$r['at']).' UTC';
    return implode("\n",$lines);
}

function vp3_learning_save_v1(PDO $pdo,array $user,int $aid,int $cid,array $trial,array &$r): void
{
    $folder=vp3_learning_folder_v1($pdo,$user,$aid,$cid,$r);
    $key='learning-exercise:'.bin2hex(random_bytes(16));
    $text=vp3_learning_note_v1($trial,$r)."\n\nMy response\n".vp3_learning_response_text_v1($r);
    $id=personal_knowledge_store($user,$key,$r['title'],$text,'Learning exercise · '.$r['topic'],$folder);
    $r['archive']=['id'=>$id,'key'=>$key,'digest'=>hash('sha256',$text)];
    require_once __DIR__.'/agent-education-v1.php';
    vp3_education_archive_v1($pdo,$user,$aid,$cid,$trial,$r);
}

/** Never overwrite or remove a note the owner edited, published or replaced separately. */
function vp3_learning_correct_v1(PDO $pdo,array $user,array $old,?array &$new): void
{
    if(!isset($old['archive']))return;
    $a=$old['archive'];$uid=(int)$user['id'];
    require_once __DIR__.'/agent-education-v1.php';
    if($new===null||$new['answer']==='pass')vp3_education_unlink_v1($pdo,$uid,(int)$a['id']);
    $q=$pdo->prepare("SELECT title,description,content_text FROM knowledge_items WHERE id=? AND created_by_user_id=?
        AND knowledge_scope='personal' AND file_type='personal_note' AND file_name=? AND visibility='private' AND is_published=0"
        .($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':''));
    $q->execute([$a['id'],$uid,personal_knowledge_note_marker($a['key'])]);$note=$q->fetch(PDO::FETCH_ASSOC);
    if(!$note||$note['title']!==$old['title']||$note['description']!=='Learning exercise · '.$old['topic']
        ||!hash_equals($a['digest'],hash('sha256',$note['content_text']))){
        if($new!==null)unset($new['archive']);
        return;
    }
    if($new===null){
        $pdo->prepare('DELETE FROM knowledge_chunks WHERE knowledge_id=?')->execute([$a['id']]);
        $pdo->prepare("DELETE FROM knowledge_items WHERE id=? AND created_by_user_id=? AND knowledge_scope='personal'")->execute([$a['id'],$uid]);
        return;
    }
    $marker="\n\nMy response\n";
    $pos=strrpos($note['content_text'],$marker);
    if($pos===false)throw new RuntimeException('Unexpected learning note format.');
    $text=substr($note['content_text'],0,$pos).$marker.vp3_learning_response_text_v1($new);
    personal_knowledge_store($user,$a['key'],$new['title'],$text,$note['description']);
    $new['archive']=$a;
    $new['archive']['digest']=hash('sha256',$text);
}

/** The same transaction commits both changes, so failed filing never consumes an answer. */
function vp3_learning_sync_v1(PDO $pdo,array $user,int $aid,int $cid,array $previous,array &$body,array $input): void
{
    $action=$input['action'];
    if(!in_array($action,['answer','revise','forget','clear_feedback','image_reaction'],true))return;
    $saving=in_array($action,['answer','image_reaction'],true);
    $id=$saving?$body['responses'][0]['id']:($input['id']??null);
    if(!vp3_learning_can_file_v1($pdo,$user)){
        if($saving||$action==='revise')unset($body['responses'][0]['archive']);
        return;
    }
    foreach($previous['responses']??[] as $r){
        if($action!=='clear_feedback'&&$r['id']!==$id)continue;
        if($action==='revise'||$action==='image_reaction'){
            vp3_learning_correct_v1($pdo,$user,$r,$body['responses'][0]);
            if(!empty($body['responses'][0]['archive']))return;
        }elseif(!$saving){
            $remove=null;
            vp3_learning_correct_v1($pdo,$user,$r,$remove);
        }
    }
    if($saving)vp3_learning_save_v1($pdo,$user,$aid,$cid,$action==='answer'?$previous['trial']:[],$body['responses'][0]);
}

/** Resolve current owner links after moves and deletions. Internal note keys never reach Chat. */
function vp3_learning_links_v1(PDO $pdo,array $user,array &$body): void
{
    $ids=array_column(array_column($body['responses']??[],'archive'),'id');
    if(!$ids)return;
    $links=[];
    if(personal_knowledge_available($user)){
        $slots=implode(',',array_fill(0,count($ids),'?'));
        $q=$pdo->prepare("SELECT id,folder_id FROM knowledge_items WHERE created_by_user_id=? AND knowledge_scope='personal'
            AND file_type='personal_note' AND visibility='private' AND is_published=0 AND id IN ($slots)");
        $q->execute([(int)$user['id'],...$ids]);$links=$q->fetchAll(PDO::FETCH_KEY_PAIR);
    }
    foreach($body['responses'] as &$r){
        if(!isset($r['archive']))continue;
        $folder=(int)($links[$r['archive']['id']]??0);
        if($folder)$r['knowledge_url']=url('/knowledge.php?folder='.$folder);
        unset($r['archive']);
    }
    unset($r);
}
