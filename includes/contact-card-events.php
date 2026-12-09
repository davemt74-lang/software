<?php
declare(strict_types=1);

require_once __DIR__.'/contact-meeting-notes.php';

function vp3_card_event_key(string $name): string
{
    return hash('sha256',trim(vp3_meeting_words($name)));
}

function vp3_card_event_active(PDO $db,int $owner): ?array
{
    $q=$db->prepare('SELECT id,name FROM vp3_card_events WHERE owner_id=? AND active_slot=1');
    $q->execute([$owner]);
    return $q->fetch(PDO::FETCH_ASSOC)?:null;
}

function vp3_card_event_change(PDO $db,int $owner,string $action,array $input): array
{
    return section12_owner_transaction($db,$owner,function()use($db,$owner,$action,$input){
        $active=vp3_card_event_active($db,$owner);
        if($action==='event_finish'){
            $db->prepare('UPDATE vp3_card_events SET active_slot=NULL WHERE id=? AND owner_id=? AND active_slot=1')->execute([(int)($input['event_id']??0),$owner]);
            return ['event'=>vp3_card_event_active($db,$owner)];
        }
        $name=is_string($input['name']??null)?trim($input['name']):'';
        if(mb_strlen($name)>120||!preg_match('/[\p{L}\p{N}]/u',$name)||preg_match('/[[:cntrl:]]/u',$name))throw new RuntimeException('Enter an event name of up to 120 characters.',422);
        $key=vp3_card_event_key($name);
        if($active && vp3_card_event_key($active['name'])!==$key)throw new RuntimeException('Finish the active event before starting another.',409);
        $q=$db->prepare('SELECT id FROM vp3_card_events WHERE owner_id=? AND name_key=?');
        $q->execute([$owner,$key]);
        $started=(int)round(microtime(true)*1000000);
        if($id=$q->fetchColumn())$db->prepare('UPDATE vp3_card_events SET active_slot=1,last_started=? WHERE owner_id=? AND id=?')->execute([$started,$owner,$id]);
        else $db->prepare('INSERT INTO vp3_card_events(owner_id,name,name_key,last_started,active_slot) VALUES(?,?,?,?,1)')->execute([$owner,$name,$key,$started]);
        return ['event'=>vp3_card_event_active($db,$owner)];
    });
}

function vp3_contact_event_history(PDO $db,int $owner,int $contact,int $before): array
{
    vp3_meeting_contact($db,$owner,$contact);
    $q=$db->prepare('SELECT s.id,s.created_epoch,v.name FROM vp3_contact_cards s JOIN vp3_event_card_scans e ON e.scan_id=s.id
        JOIN vp3_card_events v ON v.id=e.event_id AND v.owner_id=s.owner_id WHERE s.owner_id=? AND s.contact_id=?'.($before?' AND s.id<?':'').' ORDER BY s.id DESC LIMIT 11');
    $q->execute($before?[$owner,$contact,$before]:[$owner,$contact]);
    $rows=$q->fetchAll(PDO::FETCH_ASSOC);$more=count($rows)>10;
    if($more)array_pop($rows);
    return ['meetings'=>$rows,'before'=>$more?(int)end($rows)['id']:0];
}

function vp3_card_event_encounters(PDO $db,int $owner,?int $event,int $before=0): array
{
    $params=[$owner];
    if($event!==null)$params[]=$event;
    if($before)$params[]=$before;
    $q=$db->prepare("SELECT s.id,s.contact_id,c.name,s.created_epoch,v.name AS event_name FROM vp3_contact_cards s
        JOIN crm_contacts c ON c.id=s.contact_id AND c.owner_user_id=s.owner_id
        LEFT JOIN vp3_event_card_scans e ON e.scan_id=s.id LEFT JOIN vp3_card_events v ON v.id=e.event_id AND v.owner_id=s.owner_id
        WHERE s.owner_id=? AND c.status<>'archived'".($event!==null?' AND v.id=?':'').($before?' AND s.id<?':'').' ORDER BY s.id DESC LIMIT 51');
    $q->execute($params);
    $rows=$q->fetchAll(PDO::FETCH_ASSOC);
    $more=count($rows)>50;
    if($more)array_pop($rows);
    $notes=$db->prepare('SELECT note FROM vp3_contact_meeting_notes WHERE owner_id=? AND contact_id=? AND scan_id=? ORDER BY id');
    foreach($rows as &$row){
        $notes->execute([$owner,$row['contact_id'],$row['id']]);
        $row['notes']=$notes->fetchAll(PDO::FETCH_COLUMN);
    }
    unset($row);
    return ['rows'=>$rows,'before'=>$more?(int)end($rows)['id']:0];
}

function vp3_card_event_plan(PDO $db,int $owner,string $question): ?array
{
    if(mb_strlen($question)>300 || !preg_match('/^who (?:did (?:i|we) meet|(?:was|were) (?:the )?(?:people|contacts) (?:i|we) met) at (.+)$/iu',trim($question," \t\r\n?!."),$m))return null;
    $name=trim($m[1]);
    if(preg_match('/^(?:this|the|my|that) event$/iu',$name)){
        $q=$db->prepare('SELECT id FROM vp3_card_events WHERE owner_id=? ORDER BY COALESCE(active_slot,0) DESC,last_started DESC,id DESC LIMIT 1');
        $q->execute([$owner]);
    }else{
        $q=$db->prepare('SELECT id FROM vp3_card_events WHERE owner_id=? AND name_key IN (?,?) ORDER BY CASE WHEN name_key=? THEN 0 ELSE 1 END LIMIT 1');
        $key=vp3_card_event_key($name);
        $q->execute([$owner,$key,vp3_card_event_key(preg_replace('/^the\s+/iu','',$name)),$key]);
    }
    $id=$q->fetchColumn();
    return $id?['action'=>'cardevent','event_id'=>(int)$id]:null;
}

function vp3_card_event_result(PDO $db,array $turn): array
{
    $owner=(int)$turn['owner_user_id'];$event=(int)$turn['answer'];
    vp3_trip_pickup_private_chat_v1($db,$owner,(int)$turn['conversation_id'],false);
    $q=$db->prepare('SELECT name FROM vp3_card_events WHERE owner_id=? AND id=?');
    $q->execute([$owner,$event]);
    if(!$name=$q->fetchColumn())return ['answer'=>'Event unavailable.','actions'=>[]];
    $q=$db->prepare("SELECT c.id,c.name,COUNT(*) AS meetings,MAX(s.id) AS last_scan FROM vp3_event_card_scans e
        JOIN vp3_contact_cards s ON s.id=e.scan_id JOIN crm_contacts c ON c.id=s.contact_id AND c.owner_user_id=s.owner_id
        WHERE e.event_id=? AND s.owner_id=? AND c.status<>'archived' GROUP BY c.id,c.name ORDER BY last_scan DESC LIMIT 21");
    $q->execute([$event,$owner]);
    $contacts=$q->fetchAll(PDO::FETCH_ASSOC);
    $more=count($contacts)>20;
    if($more)array_pop($contacts);
    $lines=[];$actions=[];
    $note=$db->prepare('SELECT note FROM vp3_contact_meeting_notes WHERE owner_id=? AND contact_id=? AND scan_id=? ORDER BY id DESC LIMIT 1');
    foreach($contacts as $c){
        $count=(int)$c['meetings'];
        $note->execute([$owner,$c['id'],$c['last_scan']]);
        $latest=$note->fetchColumn();
        $lines[]=$c['name'].($count>1?' · '.$count.' meetings':'').($latest!==false?"\n".$latest:'');
        $actions[]=['type'=>'open_url','label'=>'Open card · '.$c['name'],'url'=>url('/contacts.php?edit_cloud='.(int)$c['id'].'&event_scan='.(int)$c['last_scan'])];
    }
    $actions[]=['type'=>'open_url','label'=>'View all event meetings and notes','url'=>url('/contact-card-event.php?event='.$event)];
    $answer=$lines?'You met these people at '.$name.":\n".implode("\n",$lines):'No contacts saved at '.$name.' yet.';
    if($more)$answer.="\nOpen all event meetings for the rest.";
    return ['answer'=>$answer,'actions'=>$actions];
}
