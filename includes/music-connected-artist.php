<?php
declare(strict_types=1);
require_once __DIR__.'/music-provider-v1.php';
require_once __DIR__.'/connected-site-http-v1.php';

const MUSIC_ARTIST_FIELDS=['bio'=>'Biography','photo'=>'Artist portrait','releases'=>'Music','shows'=>'Upcoming shows','merch'=>'Merchandise','knowledge'=>'Agent notes'];
function music_connected_artist_read(PDO $pdo,array $site):array {
    $q=$pdo->prepare('SELECT * FROM music_provider_artist_v1 WHERE site_id=?');$q->execute([$site['site_id']]);
    $row=$q->fetch(PDO::FETCH_ASSOC);
    $same=$row&&(int)$row['site_revision']===(int)$site['revision'];
    $fields=$same?json_decode($row['snapshot'],true,10,JSON_THROW_ON_ERROR):[];
    return ['version'=>(int)($row['version']??0),'active'=>!empty($fields),'approved'=>$same&&!empty($row['approved']),'snapshot'=>$fields];
}
function music_connected_artist_action(PDO $pdo,array $site,array $input):array {
    if(($input['site_id']??null)!==$site['site_id']||array_diff(array_keys($input),['protocol','action','site_id','version','snapshot']))
        music_provider_v1_error('invalid_request',422,'Choose a connected site.');
    return music_provider_v1_atomic($pdo,static function()use($pdo,$site,$input){
        $now=music_provider_v1_now();
        $current=music_provider_v1_authorize_site($pdo,$site['site_id'],$now,true);
        music_connect_v2_require_domain($current);
        if($current['token_hash']!==$site['token_hash'])music_provider_v1_error('connection_inactive',403,'Connection changed.');
        $prior=music_connected_artist_read($pdo,$current);
        $action=$input['action'];
        if($action!=='artist.read'){
            if(($input['version']??null)!==$prior['version'])music_provider_v1_error('artist_conflict',409,'Review the current version.');
            $fields=[];
            if($action==='artist.submit'){
                if(!music_provider_publish_state($pdo,$current,$now,true)['grant'])music_provider_v1_error('forbidden',403,'Publishing approval is required.');
                $fields=$input['snapshot']??[];
                if(!is_array($fields)||!$fields||array_diff_key($fields,MUSIC_ARTIST_FIELDS))
                    music_provider_v1_error('invalid_request',422,'Select public artist fields.');
                foreach($fields as $k=>$v){
                    if(!is_string($v)||$v===''||strlen($v)>3000||preg_match('/[\x00-\x1f\x7f]/',$v))
                        music_provider_v1_error('invalid_request',422,'Invalid artist field.');
                    if($k==='photo'&&!preg_match('~^'.preg_quote($current['origin'],'~').'/(?:api/media\.php\?id=M[A-F0-9]{20}|assets/images/[A-Za-z0-9_/-]+\.(?:jpg|jpeg|webp|png))$~D',$v))
                        music_provider_v1_error('invalid_request',422,'Use a public portrait from this artist site.');
                }
            }elseif($action!=='artist.withdraw')music_provider_v1_error('invalid_request',422,'Unknown action.');
            if(music_provider_v1_json($fields)!==music_provider_v1_json($prior['snapshot'])){
                $pdo->prepare('DELETE FROM music_provider_artist_v1 WHERE site_id=?')->execute([$current['site_id']]);
                $pdo->prepare('INSERT INTO music_provider_artist_v1(site_id,site_revision,version,approved,snapshot,updated_at) VALUES(?,?,?,0,?,?)')
                    ->execute([$current['site_id'],$current['revision'],$prior['version']+1,music_provider_v1_json($fields),time()]);
            }
        }
        return ['ok'=>true,'site'=>music_provider_v1_site_projection($current),'installation_id'=>music_provider_v1_installation($pdo)['installation_id'],
                'artist'=>music_connected_artist_read($pdo,$current)];
    });
}
function music_connected_artist_review(PDO $pdo,int $owner,int $workspace,string $id,int $version,bool $approve):void {
    music_provider_v1_atomic($pdo,static function()use($pdo,$owner,$workspace,$id,$version,$approve){
        $q=$pdo->prepare('SELECT artist_user_id FROM artist_workspaces_v181 WHERE id=?'.($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':''));
        $q->execute([$workspace]);
        if((int)$q->fetchColumn()!==$owner||!music_provider_v1_manager($pdo,$workspace,$owner))music_provider_v1_error('forbidden',403,'Artist owner approval required.');
        $site=music_provider_v1_authorize_site($pdo,$id,music_provider_v1_now(),true);
        if((int)$site['workspace_id']!==$workspace)music_provider_v1_error('forbidden',403,'Use your own artist site.');
        music_connect_v2_require_domain($site);
        if($approve&&!music_provider_publish_state($pdo,$site,music_provider_v1_now(),true)['grant'])music_provider_v1_error('forbidden',403,'Check publishing permission first.');
        $q=$pdo->prepare('UPDATE music_provider_artist_v1 SET approved=?,version=version+1,updated_at=? WHERE site_id=? AND site_revision=? AND version=?');
        $q->execute([(int)$approve,time(),$id,$site['revision'],$version]);
        if(!$q->rowCount())music_provider_v1_error('artist_conflict',409,'Details changed. Review the latest submission.');
    });
}
// Check source freshness before each use and recheck permission after the network call.
function music_connected_artist_public(PDO $pdo,int $workspace,?callable $verify=null):array {
    try{
        $q=$pdo->prepare("SELECT a.site_id FROM music_provider_artist_v1 a JOIN music_provider_sites_v1 s ON s.site_id=a.site_id AND s.revision=a.site_revision
            WHERE s.workspace_id=? AND s.status='active' AND s.verified_ms IS NOT NULL AND a.approved=1 ORDER BY a.updated_at DESC,a.site_id LIMIT 1");
        $q->execute([$workspace]);$id=$q->fetchColumn();
        if(!$id)return [];
        $site=music_provider_v1_authorize_site($pdo,$id,music_provider_v1_now());
        $approved=music_connected_artist_read($pdo,$site);
        if(!$approved['approved']||!$approved['active']||!music_provider_publish_state($pdo,$site,music_provider_v1_now(),false)['grant'])return [];
        $fetch=$verify??vp3_connected_site_transport_v1($site['origin'],'/api/vp3-artist-proof.php','Stoneward');
        $proof=$fetch();
        if(($proof['site_id']??null)!==$id||!is_array($proof['valid']??null))return [];
        $latest=music_provider_v1_authorize_site($pdo,$id,music_provider_v1_now());
        if(music_connected_artist_read($pdo,$latest)!==$approved||!music_provider_publish_state($pdo,$latest,music_provider_v1_now(),false)['grant'])return [];
        $fields=[];
        foreach($approved['snapshot'] as $key=>$v)
            if(isset(MUSIC_ARTIST_FIELDS[$key])&&($proof['valid'][$key]??null)===hash('sha256',$v))$fields[$key]=$v;
        return $fields?['fields'=>$fields,'origin'=>$site['origin'],'version'=>$approved['version']]:[];
    }catch(Throwable){return [];}
}
