<?php
declare(strict_types=1);

require_once __DIR__.'/agent-specialist-management-v1.php';
require_once __DIR__.'/agent-chat-boundary-v380.php';

// Account pairing is independent of the Connected Sites specialist slot.
// Private Chat operations use the existing specialist and owner permissions.
final class VP3FourbagException33 extends RuntimeException {}

function vp3_fb33_origin():string {
    $base=rtrim(getenv('VP3_FOURBAG_URL')?:'https://fourbag.com','/');
    if(!preg_match('~^https://[a-z0-9.-]+(?::[0-9]{1,5})?(?:/[-a-z0-9._]+)*$~iD',$base))
        throw new VP3FourbagException33('Check the configured Fourbag URL.');
    return $base;
}

function vp3_fb33_private(array $user):bool {
    return (int)($user['id']??0)>0&&!empty($user['is_active'])&&empty($user['participant_id'])
        &&(!function_exists('vp3_participant_scope_v1')||vp3_participant_scope_v1()===null)
        &&has_permission('account.access',$user)&&has_permission('chat.access',$user);
}
function vp3_fb33_allowed(PDO $db,array $user):bool {
    if(!vp3_fb33_private($user))return false;
    try{$a=vp3_specialist_management_access_v1($db,$user,'connected-sites',false);}
    catch(Throwable){return false;}
    return !empty($a['allowed'])&&!empty($a['ready']);
}
function vp3_fb33_install(PDO $db):void {
    if($db->inTransaction())throw new LogicException('Cannot install a connection during an active transaction.');
    $db->exec('CREATE TABLE IF NOT EXISTS vp3_fourbag_v33 (
        owner_id BIGINT PRIMARY KEY, link_ref CHAR(24) NOT NULL UNIQUE, token_enc TEXT NOT NULL,
        link_state VARCHAR(16) NOT NULL, created_at BIGINT NOT NULL
    )'.($db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4':''));
}
function vp3_fb33_row(PDO $db,int $owner):?array {
    try {
        $q=$db->prepare('SELECT * FROM vp3_fourbag_v33 WHERE owner_id=?');
        $q->execute([$owner]);
        return $q->fetch(PDO::FETCH_ASSOC)?:null;
    }catch(PDOException $e){
        if($e->getCode()==='42S02'||($db->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite'&&str_contains($e->getMessage(),'no such table')))return null;
        throw $e;
    }
}
function vp3_fb33_api(array $body):array {
    if(!function_exists('curl_init'))throw new VP3FourbagException33('The server requires PHP cURL for Fourbag.');
    $h=curl_init(vp3_fb33_origin().'/vp3-gateway.php');
    $buffer='';
    curl_setopt_array($h,[
        CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>json_encode($body,JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR),
        CURLOPT_HTTPHEADER=>['Content-Type: application/json','X-Fourbag-Client: VP3/33','Accept: application/json'],
        CURLOPT_CONNECTTIMEOUT=>3,CURLOPT_TIMEOUT=>7,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,
        CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_HEADER=>false,
        CURLOPT_WRITEFUNCTION=>static function($h,string $part)use(&$buffer):int {
            if(strlen($buffer)+strlen($part)>65536)return 0;
            $buffer.=$part;return strlen($part);
        }
    ]);
    $ok=curl_exec($h);$status=(int)curl_getinfo($h,CURLINFO_RESPONSE_CODE);
    $data=json_decode($buffer,true,8);
    if(!$ok||!is_array($data)||$status>=500)throw new VP3FourbagException33('Fourbag could not confirm this request. Check activity in Fourbag before trying again.',503);
    if($status!==200||isset($data['error'])) {
        $message=($status>=400&&$status<500&&is_string($data['error']??null))?mb_substr($data['error'],0,200):'Check the Fourbag connection.';
        throw new VP3FourbagException33($message,$status);
    }
    return $data;
}
function vp3_fb33_token(array $row):string {
    require_once __DIR__.'/ai-settings.php';
    $cred=json_decode(ai_decrypt_secret($row['token_enc']),true,4);
    if(!is_array($cred)||($cred['owner']??null)!==(int)$row['owner_id']||($cred['id']??null)!==$row['link_ref']
        ||($cred['origin']??null)!==vp3_fb33_origin()||!preg_match('/^[a-f0-9]{64}$/D',$cred['token']??''))
        throw new VP3FourbagException33('Check your private VP3 key and Fourbag server address. You can also revoke directly in Fourbag.');
    return $cred['token'];
}
function vp3_fb33_scopes():array {
    return [
      'results'=>['Stats & rankings','Career totals, ranks and up to five recent game results.','read'],
      'find'=>['Find opponents','Visible scoreboard names and friendships.','read'],
      'times'=>['Availability','Visible status and common free times.','read'],
      'agenda'=>['Schedule','Invitations, matches and open tournaments.','read'],
      'mail'=>['Messages','Thread names, unread totals and five messages per request.','read'],
      'message'=>['Send messages','Send plain text to selected players.','write'],
      'invite'=>['Invite players','Invite up to three players to a virtual match now.','write'],
      'schedule'=>['Schedule a game','Invite players to a match at a specific time.','write'],
      'rsvp'=>['Respond or cancel','Accept, decline or cancel games. Needs Schedule.','write'],
      'presence'=>['Change status','Update the availability players can see.','write'],
      'register'=>['Enter tournaments','Free registration only. Always reviewed. Needs Schedule.','ask']
    ];
}
function vp3_fb33_consent(PDO $db,array $user,array $review,array $grants):string {
    if(!vp3_fb33_private($user)||(int)$user['id']!==$review['user_id']||$review['until']<=time())
        throw new VP3FourbagException33('The request expired. Start again in Fourbag.');
    $owner=(int)$user['id'];
    $rights=[];
    foreach(vp3_fb33_scopes() as $scope=>[,,$mode]){
        $choices=match($mode){'read'=>['off','read'],'ask'=>['off','ask'],default=>['off','ask','auto']};
        $val=$grants[$scope]??'off';
        if(!in_array($val,$choices,true))throw new VP3FourbagException33('Choose valid permissions.');
        $rights[$scope]=$val;
    }
    if(($rights['rsvp']!=='off'||$rights['register']!=='off')&&$rights['agenda']==='off')
        throw new VP3FourbagException33('Allow Schedule access before responding to matches or entering tournaments.');
    if(vp3_fb33_row($db,$owner))throw new VP3FourbagException33('Disconnect the existing player first in VP3 Connections.');
    vp3_fb33_install($db);
    $db->exec('CREATE TABLE IF NOT EXISTS vp3_fourbag_pending_v33 (
        request_hash CHAR(64) PRIMARY KEY, owner_id BIGINT NOT NULL, link_ref CHAR(24) NOT NULL, proof CHAR(64) NOT NULL,
        code_hash CHAR(64) NOT NULL, rights TEXT NOT NULL, expires_at BIGINT NOT NULL
    )'.($db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4':''));
    $db->prepare('DELETE FROM vp3_fourbag_pending_v33 WHERE expires_at<=? OR owner_id=?')->execute([time(),$owner]);
    $code=bin2hex(random_bytes(32));
    $db->prepare('INSERT INTO vp3_fourbag_pending_v33(request_hash,owner_id,link_ref,proof,code_hash,rights,expires_at) VALUES(?,?,?,?,?,?,?)')
        ->execute([hash('sha256',$review['state']),$owner,$review['id'],$review['challenge'],hash('sha256',$code),
                   json_encode($rights,JSON_THROW_ON_ERROR),min(time()+120,$review['until'])]);
    return $code;
}
function vp3_fb33_exchange(PDO $db,array $proof):array {
    foreach(['state','code','verifier'] as $key)
        if(!is_string($proof[$key]??null)||!preg_match('/^[a-f0-9]{64}$/D',$proof[$key]))
            throw new VP3FourbagException33('Invalid authorization.');
    $hash=hash('sha256',$proof['state']);
    $read=$db->prepare('SELECT p.* FROM vp3_fourbag_pending_v33 p INNER JOIN users u ON p.owner_id=u.id AND u.is_active=1 WHERE p.request_hash=?');
    $read->execute([$hash]);$r=$read->fetch(PDO::FETCH_ASSOC);
    if(!$r||$r['expires_at']<=time()||!hash_equals($r['proof'],hash('sha256',$proof['verifier']))||
       !hash_equals($r['code_hash'],hash('sha256',$proof['code'])))throw new VP3FourbagException33('The approval is unavailable.');
    require_once __DIR__.'/ai-settings.php';
    if(!ai_master_key(false)&&$db->query('SELECT 1 FROM vp3_fourbag_v33 LIMIT 1')->fetchColumn())
        throw new VP3FourbagException33('Restore your original private VP3 credential key.');
    $key=ai_master_key(true);
    if(!$key)throw new VP3FourbagException33('VP3 credential storage is unavailable.');
    $id=$r['link_ref'];$owner=(int)$r['owner_id'];$rights=json_decode($r['rights'],true,3,JSON_THROW_ON_ERROR);
    $token=bin2hex(random_bytes(32));$until=time()+90*86400;
    $secret=json_encode(compact('owner','id','token')+['origin'=>vp3_fb33_origin()],JSON_THROW_ON_ERROR);
    $encoded=ai_encrypt_secret_with_key($secret,$key);
    $db->beginTransaction();
    try {
        $take=$db->prepare('DELETE FROM vp3_fourbag_pending_v33 WHERE request_hash=? AND code_hash=? AND expires_at>?');
        $take->execute([$hash,$r['code_hash'],time()]);
        if($take->rowCount()!==1)throw new VP3FourbagException33('Approval expired or already consumed.');
        $db->prepare('INSERT INTO vp3_fourbag_v33(owner_id,link_ref,token_enc,link_state,created_at) VALUES(?,?,?,?,?)')
            ->execute([$owner,$id,$encoded,'linked',time()]);
        $db->commit();
    }catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
    return compact('id','rights','token','until');
}
function vp3_fb33_manage(PDO $db,array $user,string $ref,string $choice):string {
    if(!vp3_fb33_private($user))throw new VP3FourbagException33('Open your private account.');
    $owner=(int)$user['id'];$row=vp3_fb33_row($db,$owner);
    if(!$row||$row['link_ref']!==$ref)throw new VP3FourbagException33('Refresh this connection before continuing.');
    $write=$db->prepare('UPDATE vp3_fourbag_v33 SET link_state=? WHERE owner_id=? AND link_ref=? AND link_state=?');
    if($choice==='disconnect') {
        $write->execute(['removing',$owner,$ref,$row['link_state']]);
        try{vp3_fb33_api(['action'=>'disconnect','token'=>vp3_fb33_token($row)]);}
        catch(VP3FourbagException33 $e){
            if($e->getCode()!==401)return 'Agent access stopped here. Retry disconnect or revoke directly in Fourbag while remote cleanup is pending.';
        }
        $db->prepare("DELETE FROM vp3_fourbag_v33 WHERE owner_id=? AND link_ref=? AND link_state='removing'")->execute([$owner,$ref]);
        return 'Fourbag disconnected.';
    }
    if($row['link_state']==='removing')throw new VP3FourbagException33('Finish disconnecting this player.');
    if($choice==='pause'&&$row['link_state']==='linked'){
        $result=vp3_fb33_api(['action'=>'pause','token'=>vp3_fb33_token($row)]);
        if(empty($result['paused']))throw new VP3FourbagException33('The pause was not confirmed. Check your player in Fourbag.');
        $write->execute(['paused',$owner,$ref,'linked']);
        return 'Access paused and pending proposals cleared.';
    }
    if(($choice==='verify'&&$row['link_state']!=='linked')||($choice==='resume'&&$row['link_state']!=='paused')||
        !in_array($choice,['verify','resume'],true))throw new VP3FourbagException33('Refresh your connection first.');
    $r=vp3_fb33_api(['action'=>$choice==='resume'?'resume':'status','token'=>vp3_fb33_token($row)]);
    if(empty($r['active'])||$ref!==($r['id']??null))throw new VP3FourbagException33('Check the link in Fourbag.');
    if($choice==='resume')$write->execute(['linked',$owner,$ref,'paused']);
    $scopes=[];
    foreach($r['rights']??[] as $name=>$setting)if($setting!=='off')$scopes[]=$name.' ('.$setting.')';
    return 'Linked to '.$r['as'].' through '.gmdate('M j, Y',(int)$r['until']).'. '.($scopes?implode(', ',$scopes):'All agent permissions are off. Choose them in Fourbag.');
}

function vp3_fb33_question(string $query):?string {
    $q=trim($query);
    if(preg_match('/^(?:(?:please\s+)?(?:ask|\/ask)\s+)?fourbag(?:\s+specialist)?\b[\s,:-]*(.*)$/isu',$q,$m))return trim($m[1]);
    if(preg_match('/^(?:(?:show|review|compare|check|summari[sz]e)\s+(?:me\s+)?|what (?:is|are) )?my (?:latest |recent |last five )?fourbag (results?|games?|rankings?|stats|schedule|agenda|friends|messages|invitations)\??$/iu',$q,$m))
        return strtolower($m[1]);
    return null;
}
function vp3_fb33_names(string $text):array {
    return array_map(static fn($name)=>ltrim(trim($name),'@'),explode(',',$text));
}
function vp3_fb33_time(string $date):int {
    $d=DateTimeImmutable::createFromFormat('!Y-m-d H:i P',$date);
    if(!$d||$d->format('Y-m-d H:i P')!==$date)throw new VP3FourbagException33('Use a local date, time and explicit UTC offset. Example 2027-02-10 19:00 -07:00.');
    return $d->getTimestamp();
}
function vp3_fb33_plan(string $question):?array {
    if(strlen($question)>750||str_contains($question,"\n"))return null;
    $q=trim($question);
    $action=match(strtolower(rtrim($q,'?!.'))){
        'my stats','my results','my rankings','my last five games','results','result','stats','ranking','rankings','games','game','progress','review my last five games'=>'results',
        'status','permissions'=>'status','requests','activity','receipts'=>'receipts','agenda','my schedule','invitations','schedule'=>'agenda',
        'inbox','messages'=>'inbox','tournaments','events'=>'tournaments','friends','opponents','find players'=>'find',
        default=>null
    };
    if($action!==null)return ['action'=>$action];
    if(preg_match('/^find (.{1,16})$/iuD',$q,$m))return ['action'=>'find','query'=>ltrim(trim($m[1]),'@')];
    if(preg_match('/^(read|accept|decline|cancel|register) #?([a-f0-9]{10})$/iD',$q,$m)){
        $verb=strtolower($m[1]);$ref=strtolower($m[2]);
        return in_array($verb,['read','register'],true)?['action'=>$verb,'ref'=>$ref]:['action'=>'rsvp','answer'=>$verb,'ref'=>$ref];
    }
    if(preg_match('/^message (.{1,65}?):\s*(.+)$/iuD',$q,$m))return ['action'=>'message','names'=>vp3_fb33_names($m[1]),'text'=>$m[2]];
    if(preg_match('/^(?:set status|presence) (available|busy|dnd|hidden|online)$/iD',$q,$m))return ['action'=>'presence','value'=>strtolower($m[1])];
    $at='(\d{4}-\d\d-\d\d \d\d:\d\d [+-]\d\d:\d\d)';
    $duration='(?: for (\d{2,3})(?: minutes?| min)?)?';
    if(preg_match('/^times (.{1,65}?)(?: from '.$at.')?'.$duration.'$/iuD',$q,$m))
        return ['action'=>'times','names'=>vp3_fb33_names($m[1]),'from'=>!empty($m[2])?vp3_fb33_time($m[2]):time(),'minutes'=>(int)($m[3]??30)];
    if(preg_match('/^invite (.{1,65}?) to (ten frame|35 high|astro)(?: at '.$at.')?'.$duration.'$/iuD',$q,$m)){
        $mode=match(strtolower($m[2])){'ten frame'=>'ten','35 high'=>'high','astro'=>'astro'};
        return ['action'=>empty($m[3])?'invite':'schedule','names'=>vp3_fb33_names($m[1]),'start'=>empty($m[3])?0:vp3_fb33_time($m[3]),
            'minutes'=>(int)($m[4]??30),'mode'=>$mode];
    }
    return null;
}
function vp3_fb33_help():string {
    return "Use these private commands, starting with Fourbag. Replace names, reference and date.\n\n".
        "Fourbag stats · Fourbag agenda · Fourbag friends · Fourbag status · Fourbag requests\n".
        "Fourbag find Alex\nFourbag times Alex, Sam for 30\nFourbag invite Alex, Sam to 35 High\n".
        "Fourbag invite Alex to Astro at 2027-02-10 19:00 -07:00 for 45\n".
        "Fourbag accept 0123456789 · decline or cancel also work\n".
        "Fourbag set status available\nFourbag tournaments · Fourbag register 0123456789\n".
        "Fourbag inbox · Fourbag read 0123456789\nFourbag message Alex: Game tonight?\n\n".
        "Your typed commands remain in VP3 Chat. For sensitive messages use Fourbag directly.";
}
// Artist admins can have all ordinary "+" chats tagged with a workspace.
// Reuse the private Main Feed and only create one on the explicit start action.
function vp3_fb33_chat_route(PDO $db,array $user):array {
    if(!vp3_fb33_private($user))throw new VP3FourbagException33('Open your private account.');
    $owner=(int)$user['id'];$feed=vp3_main_feed_v1($db,$owner);
    if(!$feed){
        $actor=null;
        foreach(user_agents_list_v236($db,$owner,true) as $candidate){
            if(empty($candidate['is_profile_agent'])&&!in_array($candidate['agent_role'],['platform_admin','profile'],true)){$actor=$candidate;break;}
        }
        $chat=vp3_agent_chat_create_conversation_v380($db,$user,$actor,'Fourbag',0);
        $feed=['agent_id'=>(int)($actor['id']??0),'conversation_id'=>(int)$chat['id']];
    }
    return ['agent'=>$feed['agent_id']?:'system','conversation_id'=>$feed['conversation_id']];
}
function vp3_fb33_chat(PDO $db,array $user,array $principal,int $cid,int $mid,string $question):array {
    $result=['handled'=>true,'answer'=>'Use your private owner Chat to ask Fourbag.','sources'=>[],
        'connected_site_context_v1'=>['provider'=>'fourbag']];
    try{
        if(!vp3_connected_sites_chat_allowed_v1($user,$principal)||!vp3_fb33_private($user))return $result;
        $aid=(int)($principal['agent_id']??0);
        $c=vp3_agent_chat_conversation_v380($db,$cid,(int)$user['id'],$aid>0?['id'=>$aid]:null);
        if(!$c||!empty($c['artist_workspace_id'])||!empty($c['team_workspace_id'])||!empty($c['is_shared']))return $result;
        $plan=vp3_fb33_plan($question);
        if(!$plan){$result['answer']=vp3_fb33_help();return $result;}
        $row=vp3_fb33_row($db,(int)$user['id']);
        if(!$row||$row['link_state']!=='linked')throw new VP3FourbagException33('Finish or resume your Fourbag link in Connections first.');
        if(!vp3_fb33_allowed($db,$user))throw new VP3FourbagException33('Enable the Connected Sites specialist in your VP3 account to use Fourbag.');
        $token=vp3_fb33_token($row);
        $status=vp3_fb33_api(['action'=>'status','token'=>$token]);
        if(empty($status['active'])||($status['id']??'')!==$row['link_ref'])throw new VP3FourbagException33('Reconnect your Fourbag player.');
        if($plan['action']==='status'){
            $lines=[];
            foreach($status['rights'] as $key=>$setting)$lines[]=$key.' · '.$setting;
        }else{
            // Never continue after a pause, account change or specialist removal.
            $current=vp3_fb33_row($db,(int)$user['id']);
            if($row!==$current||!vp3_fb33_allowed($db,$user))return $result;
            $request=substr(hash('sha256',implode('/',[$row['link_ref'],$cid,$mid])),0,32);
            $r=vp3_fb33_api($plan+['request'=>$request,'at'=>time(),'token'=>$token,'revision'=>$status['revision']]);
            if(isset($r['lines'])&&is_array($r['lines']))$lines=$r['lines'];
            else {
                $message=match($r['status']??''){
                    'completed'=>'Completed in Fourbag.',
                    'pending'=>'Review this exact request in Fourbag Connect → VP3 within ten minutes. Nothing has been sent or booked.',
                    'expired','cancelled','declined'=>'This request is closed.',
                    default=>'Check Fourbag for the latest status.'
                };
                $lines=array_filter([$r['preview']??'', $message]);
            }
        }
        $c=vp3_agent_chat_conversation_v380($db,$cid,(int)$user['id'],$aid>0?['id'=>$aid]:null);
        if(!$c||!empty($c['artist_workspace_id'])||!empty($c['team_workspace_id'])||!empty($c['is_shared'])
            ||vp3_fb33_row($db,(int)$user['id'])!==$row||!vp3_fb33_allowed($db,$user))return $result;
        $label=vp3_connected_sites_chat_text_v1($status['as']??'',40);
        $clean=array_map(fn($v)=>vp3_connected_sites_chat_text_v1($v,700),$lines);
        $result['answer']='Fourbag · '.$label."\n\n".implode("\n",$clean);
    }catch(VP3FourbagException33 $e){
        $result['answer']=vp3_connected_sites_chat_text_v1($e->getMessage(),300);
    }catch(Throwable){
        $result['answer']='Fourbag is temporarily unavailable. Check Connections and your Fourbag activity before trying again.';
    }
    return $result;
}
