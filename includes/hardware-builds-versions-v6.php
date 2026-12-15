<?php
declare(strict_types=1);

/** Capture the original before the first post-upgrade edit. Never copy device or SDK state. */
function vp3_version_record_v6(PDO $pdo,array $row):void
{
    $args=[$row['id'],$row['owner_user_id'],$row['revision']];
    $q=$pdo->prepare('SELECT 1 FROM vp3_hardware_versions_v6 WHERE build_id=? AND owner_user_id=? AND revision=?');
    $q->execute($args);
    if(!$q->fetchColumn())$pdo->prepare('INSERT INTO vp3_hardware_versions_v6(build_id,owner_user_id,revision,draft_json,saved_at) VALUES(?,?,?,?,?)')
        ->execute([...$args,$row['data_json'],$row['updated_at']]);
}

function vp3_versions_v6(PDO $pdo,array $user,array $input):array
{
    vp3_hardware_fields_v1($input,['action','id','expected_revision','source','new_id','name','before']);
    $id=vp3_hardware_id_v1($input['id']??null);
    $expected=vp3_hardware_revision_v1($input['expected_revision']??null);
    return vp3_hardware_atomic_v1($pdo,$user,static function($live)use($pdo,$id,$expected,$input){
        $owner=(int)$live['id'];
        $row=vp3_hardware_row_v1($pdo,$owner,$id,true);
        if((int)$row['revision']!==$expected||$row['archived'])throw new RuntimeException('Load the current active build first.',409);
        vp3_version_record_v6($pdo,$row);
        if($input['action']==='versions'){
            $before=vp3_hardware_revision_v1($input['before']??($expected+1));
            $q=$pdo->prepare('SELECT revision,draft_json,saved_at,unit_cents,lot_size FROM vp3_hardware_versions_v6 WHERE build_id=? AND owner_user_id=? AND revision<? ORDER BY revision DESC LIMIT 11');
            $q->execute([$id,$owner,$before]);$versions=[];
            foreach($q as $r)$versions[]=['revision'=>(int)$r['revision'],'at'=>gmdate('c',(int)$r['saved_at']),
                'unit'=>$r['unit_cents']===null?null:(int)$r['unit_cents'],'units'=>(int)$r['lot_size'],
                'draft'=>json_decode($r['draft_json'],true,24,JSON_THROW_ON_ERROR)];
            return ['versions'=>array_slice($versions,0,10),'more'=>count($versions)>10];
        }
        $q=$pdo->prepare('SELECT draft_json FROM vp3_hardware_versions_v6 WHERE build_id=? AND owner_user_id=? AND revision=?');
        $q->execute([$id,$owner,vp3_hardware_revision_v1($input['source']??null)]);
        $src=$q->fetchColumn();
        if(!$src)throw new RuntimeException('Saved design unavailable.',404);
        $draft=json_decode($src,true,24,JSON_THROW_ON_ERROR);
        if($input['action']==='version_copy'){
            $draft['name']=vp3_hardware_text_v1($input['name']??null,80,true);
            return ['build'=>vp3_hardware_save_v1($pdo,$live,vp3_hardware_id_v1($input['new_id']??null),0,$draft)];
        }
        return ['build'=>vp3_hardware_save_v1($pdo,$live,$id,$expected,$draft)];
    });
}
