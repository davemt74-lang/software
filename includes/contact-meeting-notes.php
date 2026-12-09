<?php
declare(strict_types=1);

function vp3_meeting_words(string $value): string
{
    return ' '.trim(preg_replace('/[^\p{L}\p{N}]+/u',' ',mb_strtolower($value))).' ';
}

function vp3_meeting_contact(PDO $db,int $owner,int $contact): void
{
    $q=$db->prepare("SELECT 1 FROM crm_contacts WHERE owner_user_id=? AND id=? AND status<>'archived'");
    $q->execute([$owner,$contact]);
    if(!$q->fetchColumn())throw new RuntimeException('Contact unavailable.',403);
}

function vp3_meeting_note_save(PDO $db,int $owner,array $input): array
{
    $contact=(int)($input['contact_id']??0);
    $scan=(int)($input['scan_id']??0);
    $request=vp3_remote_uuid($input['request_id']??null);
    $note=is_string($input['note']??null)?trim($input['note']):'';
    if($note===''||mb_strlen($note)>1000||preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f]/',$note))throw new RuntimeException('Enter a meeting note of up to 1,000 characters.',422);
    return section12_owner_transaction($db,$owner,function()use($db,$owner,$contact,$scan,$request,$note){
        vp3_meeting_contact($db,$owner,$contact);
        if($scan!==0){
            $q=$db->prepare('SELECT 1 FROM vp3_contact_cards WHERE id=? AND owner_id=? AND contact_id=?');
            $q->execute([$scan,$owner,$contact]);
            if(!$q->fetchColumn())throw new RuntimeException('This card is unavailable for this contact.',403);
        }
        $q=$db->prepare('SELECT id,contact_id,scan_id,note FROM vp3_contact_meeting_notes WHERE owner_id=? AND request_id=?');
        $q->execute([$owner,$request]);
        if($old=$q->fetch(PDO::FETCH_ASSOC)){
            if((int)$old['contact_id']!==$contact||(int)$old['scan_id']!==$scan||$old['note']!==$note)throw new RuntimeException('This saved note changed. Reopen the contact.',409);
            return ['note_id'=>(int)$old['id']];
        }
        $q=$db->prepare('INSERT INTO vp3_contact_meeting_notes(owner_id,contact_id,scan_id,request_id,note,search_text,created_epoch) VALUES(?,?,?,?,?,?,?)');
        $q->execute([$owner,$contact,$scan?:null,$request,$note,vp3_meeting_words($note),time()]);
        return ['note_id'=>(int)$db->lastInsertId()];
    });
}

function vp3_meeting_note_list(PDO $db,int $owner,array $input): array
{
    $contact=(int)($input['contact_id']??0);
    vp3_meeting_contact($db,$owner,$contact);
    $before=(int)($input['before']??0);
    $focus=(int)($input['note_id']??0);
    $where=$focus?' AND id=?':($before?' AND id<?':'');
    $q=$db->prepare('SELECT id,note,scan_id,created_epoch FROM vp3_contact_meeting_notes WHERE owner_id=? AND contact_id=?'.$where.' ORDER BY id DESC LIMIT 21');
    $q->execute($where?[$owner,$contact,$focus?:$before]:[$owner,$contact]);
    $notes=$q->fetchAll(PDO::FETCH_ASSOC);
    $more=count($notes)>20;
    if($more)array_pop($notes);
    return ['notes'=>$notes,'before'=>$more?(int)end($notes)['id']:0];
}

function vp3_meeting_note_plan(string $question): ?array
{
    if(mb_strlen($question)>300)return null;
    $question=trim($question," \t\r\n?!.");
    $explicit=preg_match('/^(?:search|find|look (?:up|in|through)) (?:my |the )?(?:contact |meeting )notes? (?:for |about |on )?(.+)$/iu',$question,$m);
    if(!$explicit){
        $who='/^(?:who (?:had|has|sold|sells|supplies|supplied|mentioned|offered|told me about)|(?:which|what) (?:contact|vendor|supplier) (?:had|has|sold|sells|supplies|supplied|mentioned|offered)|who did (?:we|i) meet (?:at|about|with|from)|who was (?:the |my |our )?(?:vendor|supplier|contact) (?:for|at|from)) (.+)$/iu';
        if(!preg_match($who,$question,$m)&&!preg_match('/^who was (?:the |my |our )?(.+?) (?:vendor|supplier|contact)$/iu',$question,$m))return null;
    }
    $words=array_values(array_diff(array_unique(explode(' ',trim(vp3_meeting_words($m[1])))),['','the','a','an','and','to','of','at','in','for','my','me','we','our','that','was','who','with','about']));
    return $words?['action'=>'meetingnote','words'=>$words,'explicit'=>(bool)$explicit]:null;
}

function vp3_meeting_note_matches(PDO $db,int $owner,array $words): array
{
    $where=implode(' AND ',array_fill(0,count($words),'n.search_text LIKE ?'));
    $q=$db->prepare("SELECT n.id FROM vp3_contact_meeting_notes n JOIN crm_contacts c ON c.id=n.contact_id AND c.owner_user_id=n.owner_id WHERE n.owner_id=? AND c.status<>'archived' AND $where ORDER BY n.id DESC LIMIT 3");
    $q->execute([$owner,...array_map(static fn($w)=>'% '.$w.' %',$words)]);
    return array_map('intval',$q->fetchAll(PDO::FETCH_COLUMN));
}

function vp3_meeting_note_result(PDO $db,array $turn): array
{
    $owner=(int)$turn['owner_user_id'];
    vp3_trip_pickup_private_chat_v1($db,$owner,(int)$turn['conversation_id'],false);
    $q=$db->prepare("SELECT n.*,c.name FROM vp3_contact_meeting_notes n JOIN crm_contacts c ON c.id=n.contact_id AND c.owner_user_id=n.owner_id WHERE n.owner_id=? AND n.id=? AND c.status<>'archived'");
    $answers=$actions=[];
    foreach(json_decode($turn['answer'],true,512,JSON_THROW_ON_ERROR) as $id){
        $q->execute([$owner,$id]);
        if(!$note=$q->fetch(PDO::FETCH_ASSOC))continue;
        $date=gmdate('Y-m-d',(int)$note['created_epoch']);
        $answers[]=$note['name'].' · '.$date." (UTC)\n".$note['note'];
        $actions[]=['type'=>'open_url','label'=>'Open meeting note · '.$note['name'],'url'=>url('/contacts.php?edit_cloud='.(int)$note['contact_id'].'&meeting_note='.(int)$note['id'])];
    }
    return ['answer'=>$answers?implode("\n\n",$answers):'No matching meeting note is available.','actions'=>$actions];
}
