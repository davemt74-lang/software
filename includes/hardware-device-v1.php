<?php
declare(strict_types=1);
require_once __DIR__.'/hardware-owned-v1.php';
require_once __DIR__.'/hardware-device-contract-v1.php';
require_once __DIR__.'/hardware-device-schema-v1.php';
require_once __DIR__.'/private-owner-chat-v1.php';
require_once __DIR__.'/hardware-device-products-v5.php';

/** Owner actions and per-installation device authority share storage, never credentials. */
final class Vp3DeviceServiceV1
{
    use Vp3ProductDevicesV5;

    private Closure $clock;
    private ?int $transactionOwner=null;
    public function __construct(private PDO $pdo,?callable $clock=null)
    {$this->clock=$clock?Closure::fromCallable($clock):static fn():int=>time();}
    private function now(): int{return ($this->clock)();}
    private function seconds(string $key): int{return vp3_device_contract_v1()[$key.'_seconds'];}
    private function id(): string{return vp3_hardware_store_uuid_v1();}
    private function json(mixed $value): string{return vp3_device_canonical_v1($value);}
    private function query(string $sql,array $args=[]): PDOStatement
    {$q=$this->pdo->prepare($sql);$q->execute($args);return $q;}
    private function lock(): string{return vp3_hardware_store_lock_v1($this->pdo);}
    private function atomic(callable $work): mixed
    {
        $previous=$this->transactionOwner;$this->transactionOwner=null;
        try{return vp3_hardware_store_atomic_v1($this->pdo,function()use($work):mixed{
            $result=$work();if($this->transactionOwner!==null)$this->ownerScope(['id'=>$this->transactionOwner],true);return $result;
        });}finally{$this->transactionOwner=$previous;}
    }
    private function fail(string $code,string $message,int $status=409): never
    {throw new Vp3DeviceExceptionV1($code,$message,$status);}
    private function ready(): void
    {if(!vp3_device_ready_v1($this->pdo,true))$this->fail('UNAVAILABLE','Run Database Upgrade to enable device connections.',503);}
    private function ownerScope(array $actor,bool $lock=false): array
    {
        $owner=(int)($actor['id']??0);
        if($owner<1)$this->fail('AUTHENTICATION_REQUIRED','Sign in to manage device connections.',401);
        if($lock&&$this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite')$this->query('UPDATE users SET id=id WHERE id=?',[$owner]);
        $user=$this->query('SELECT * FROM users WHERE id=?'.($lock?$this->lock():''),[$owner])->fetch(PDO::FETCH_ASSOC);
        if(!$user||empty($user['is_active'])||!vp3_hardware_builds_enabled_v1()
            ||!has_permission('account.access',$user,true)||!has_permission('chat.access',$user,true)
            ||function_exists('vp3_participant_scope_v1')&&vp3_participant_scope_v1()!==null)
            $this->fail('PERMISSION_DENIED','Device connections are unavailable for this account.',403);
        if($lock)$this->transactionOwner=$owner;return $user;
    }
    private function row(string $id,int $owner,bool $lock=false): array
    {
        return $this->query('SELECT * FROM vp3_connected_devices_v1 WHERE id=? AND owner_user_id=?'.($lock?$this->lock():''),[$id,$owner])->fetch(PDO::FETCH_ASSOC)
            ?:$this->fail('NOT_FOUND','Device connection not found.',404);
    }
    private function rate(string $name,int $limit,int $seconds): void
    {
        $key=hash('sha256',$name);$now=$this->now();$mysql=$this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql';
        $this->query($mysql?'INSERT IGNORE INTO vp3_device_limits_v1(bucket,window_start,attempts) VALUES(?,?,0)'
            :'INSERT INTO vp3_device_limits_v1(bucket,window_start,attempts) VALUES(?,?,0) ON CONFLICT(bucket) DO NOTHING',[$key,$now]);
        $row=$this->query('SELECT * FROM vp3_device_limits_v1 WHERE bucket=?'.$this->lock(),[$key])->fetch(PDO::FETCH_ASSOC);
        if((int)$row['window_start']+$seconds<=$now)$this->query('UPDATE vp3_device_limits_v1 SET window_start=?,attempts=0 WHERE bucket=?',[$now,$key]);
        if($this->query('UPDATE vp3_device_limits_v1 SET attempts=attempts+1 WHERE bucket=? AND attempts<?',[$key,$limit])->rowCount()!==1)
            $this->fail('RESOURCE_LIMIT','Too many device requests. Wait a minute and try again.',429);
    }
    private function code(mixed $value): string
    {
        if(!is_string($value))$this->fail('INVALID_MESSAGE','Enter the pairing code.',422);
        $value=strtoupper(str_replace('-','',trim($value)));
        if(preg_match('/\A[A-HJ-NP-Z2-9]{12}\z/D',$value)!==1)$this->fail('PAIRING_UNAVAILABLE','This pairing code is unavailable.',404);
        return hash('sha256',$value);
    }
    private function profile(mixed $value): string
    {
        if($value==='manufactured-v5'&&$this->productEnabled())return $value;
        if(!is_string($value)||!isset(vp3_device_contract_v1()['profiles'][$value]))$this->fail('CAPABILITY_UNAVAILABLE','Choose a supported kit profile.',422);
        return $value;
    }
    private function verifier(mixed $value): string
    {
        if(!is_string($value)||preg_match('/\A[0-9a-f]{64}\z/D',$value)!==1)$this->fail('INVALID_MESSAGE','Use a generated pairing verifier.',422);
        return $value;
    }
    private function permission(array $row,string $key): void
    {
        $permissions=json_decode($row['permissions_json'],true,16,JSON_THROW_ON_ERROR);
        if(($permissions[$key]??false)!==true)$this->fail('PERMISSION_DENIED','This device permission is disabled.',403);
    }
    private function current(array $row,string $credential): void
    {
        if($row['state']!=='active')$this->fail($row['state']==='revoked'?'DEVICE_REVOKED':'DEVICE_SUSPENDED','This device connection is unavailable.',403);
        if(!is_string($row['credential_hash'])||!hash_equals($row['credential_hash'],hash('sha256',$credential)))
            $this->fail('AUTHENTICATION_REQUIRED','Reconnect with the current device credential.',401);
        $this->permission($row,'device.connect');
    }
    private function session(array $row,array $data,string $secret): void
    {
        if(($data['device_id']??null)!==$row['id']||($data['session_id']??null)!==$row['session_id']
            ||!is_string($row['session_hash'])||!hash_equals($row['session_hash'],hash('sha256',$secret))
            ||(int)$row['session_until']<=$this->now())$this->fail('SESSION_EXPIRED','Open a fresh device session.',401);
        if(($data['policy_revision']??null)!==(int)$row['policy_revision'])$this->fail('POLICY_CHANGED','Device permissions changed. Open a fresh session.',409);
    }
    private function clearSession(string $id): void
    {
        $this->query('UPDATE vp3_connected_devices_v1 SET session_id=NULL,session_hash=NULL,session_until=NULL,session_request_id=NULL,session_fingerprint=NULL,last_seen_at=NULL,report_at=NULL,report_json=\'{}\' WHERE id=?',[$id]);
        $this->query("UPDATE vp3_device_commands_v1 SET state='cancelled' WHERE device_id=? AND state IN ('queued','delivered')",[$id]);
    }
    private function prune(): void
    {
        // Bounded POST maintenance; sequence fences outlive the event receipts.
        foreach([['vp3_device_pairings_v1','id','expires_at',$this->now()-86400],
            ['vp3_device_events_v1','id','received_at',$this->now()-86400],
            ['vp3_device_limits_v1','bucket','window_start',$this->now()-86400],
            ['vp3_device_commands_v1','id','expires_at',$this->now()-2592000]] as [$table,$key,$time,$cutoff]){
            $ids=$this->query('SELECT '.$key.' FROM '.$table.' WHERE '.$time.'<? LIMIT 100',[$cutoff])->fetchAll(PDO::FETCH_COLUMN);
            foreach($ids as $id)$this->query('DELETE FROM '.$table.' WHERE '.$key.'=?',[$id]);
        }
    }
    private function report(array $row,mixed $payload,?array $product): array
    {
        $data=vp3_device_fields_v1($payload,['firmware_version','sdk_version','components'],['source','board_link']);
        $out=['firmware_version'=>vp3_device_text_v1($data['firmware_version'],64),'sdk_version'=>vp3_device_text_v1($data['sdk_version'],64),'components'=>[]];
        $source=$data['source']??($row['kind']==='simulated'?'simulation':'device_report');
        $link=$data['board_link']??'unverified';
        if(!is_string($source)||!in_array($source,vp3_device_contract_v1()['report_sources'],true)
            ||!is_string($link)||!in_array($link,vp3_device_contract_v1()['board_links'],true)
            ||($row['kind']==='simulated'&&$source!=='simulation')||($row['kind']==='physical'&&$source==='simulation')
            ||($source==='simulation'&&$link!=='unverified'))$this->fail('INVALID_MESSAGE','Use a recognized report source and board link.',422);
        $out['source']=$source;$out['board_link']=$link;
        $allowed=$product['parts']??vp3_device_contract_v1()['profiles'][$row['profile']]['components'];
        $parts=vp3_device_fields_v1($data['components'],[],$allowed);
        foreach($parts as $id=>$part){
            $item=vp3_device_fields_v1($part,['state'],['error_code','measurements']);
            if(!is_string($item['state'])||!in_array($item['state'],vp3_device_contract_v1()['component_states'],true))$this->fail('INVALID_MESSAGE','Use a recognized component state.',422);
            $clean=['state'=>$item['state'],'measurements'=>new stdClass];
            if($link==='disconnected'&&$item['state']==='ready')$this->fail('INVALID_MESSAGE','Disconnected boards cannot report ready components.',422);
            if(isset($item['error_code'])){
                if(!is_string($item['error_code'])||preg_match('/\A[A-Za-z0-9_.-]{1,48}\z/D',$item['error_code'])!==1)$this->fail('INVALID_MESSAGE','Use a bounded component error code.',422);
                $clean['error_code']=$item['error_code'];
            }
            if(isset($item['measurements'])){
                $ranges=vp3_device_contract_v1()['measurements'][$id]??($product?vp3_device_contract_v1()['manufactured']['measurements'][$id]??[]:[]);
                $metrics=vp3_device_fields_v1($item['measurements'],[],array_keys($ranges));
                foreach($metrics as $key=>$value)$clean['measurements']->$key=vp3_device_integer_v1($value,$ranges[$key][0],$ranges[$key][1]);
            }
            $out['components'][$id]=$clean;
        }
        return $out;
    }
    private function view(array $row): array
    {
        $now=$this->now();$permissions=json_decode($row['permissions_json'],true,16,JSON_THROW_ON_ERROR);
        $fresh=$row['state']==='active'&&($permissions['device.connect']??false)===true&&$row['session_id']!==null
            &&(int)$row['session_until']>$now&&$row['last_seen_at']!==null&&(int)$row['last_seen_at']<=$now&&$now-(int)$row['last_seen_at']<=$this->seconds('stale');
        $state=$row['state']==='active'?($fresh?'connected':'offline'):$row['state'];
        if($row['state']==='active'&&($permissions['device.connect']??false)!==true)$state='disabled';
        $custom=$row['profile']==='manufactured-v5';
        $product=$this->productLink($row);
        if($custom&&!$product&&$row['state']!=='revoked'){$state='disabled';$fresh=false;}
        $report=json_decode($row['report_json'],true,16,JSON_THROW_ON_ERROR);
        $reportFresh=$fresh&&$row['report_at']!==null&&$now-(int)$row['report_at']<=$this->seconds('stale');
        $parts=[];
        foreach(($custom?($product['parts']??[]):vp3_device_contract_v1()['profiles'][$row['profile']]['components']) as $id){
            $part=$reportFresh?($report['components'][$id]??[]):[];
            $parts[]=['id'=>$id,'state'=>$part['state']??'unknown','error_code'=>$part['error_code']??null,
                'measurements'=>$part['measurements']??new stdClass,'fresh'=>$reportFresh,'physical_verified'=>false];
        }
        $test=$this->query('SELECT id,state,session_id,agent_id,conversation_id,message_id,expires_at,acknowledged_at FROM vp3_device_commands_v1 WHERE device_id=? ORDER BY created_at DESC,id DESC LIMIT 1',[$row['id']])->fetch(PDO::FETCH_ASSOC);
        if($test){$test['state']=in_array($test['state'],['queued','delivered'],true)&&(int)$test['expires_at']<=$now?'expired':$test['state'];
            $test['current_session']=$fresh&&$test['session_id']===$row['session_id'];unset($test['session_id']);}
        return ['id'=>$row['id'],'installation_id'=>$row['installation_id'],'owned_unit_id'=>$row['owned_unit_id'],'name'=>$row['name'],
            'profile'=>$row['profile'],'profile_label'=>$custom?($product['name']??'Registered product'):vp3_device_contract_v1()['profiles'][$row['profile']]['label'],'kind'=>$row['kind'],
            'state'=>$state,'revision'=>(int)$row['revision'],'policy_revision'=>(int)$row['policy_revision'],'credential_generation'=>(int)$row['credential_generation'],
            'last_contact'=>$row['last_seen_at']===null?null:gmdate('c',(int)$row['last_seen_at']),
            'last_report'=>$row['report_at']===null?null:gmdate('c',(int)$row['report_at']),
            'firmware_reported'=>$reportFresh?($report['firmware_version']??null):null,'sdk_reported'=>$reportFresh?($report['sdk_version']??null):null,
            'report_source'=>$reportFresh?($report['source']??($row['kind']==='simulated'?'simulation':'device_report')):null,
            'board_link'=>$reportFresh?($report['board_link']??'unverified'):'unverified',
            'permissions'=>$permissions,'components'=>$parts,'connection_test'=>$test?:null,'physical_verified'=>false];
    }
    public function forUnit(array $actor,string $unit): array
    {
        if(!vp3_device_ready_v1($this->pdo,true))return ['available'=>false,'state'=>'unavailable'];
        try{vp3_device_contract_v1();}
        catch(Vp3DeviceExceptionV1 $error){if($error->reason==='UNAVAILABLE')return ['available'=>false,'state'=>'unavailable'];throw $error;}
        $user=$this->ownerScope($actor);$row=$this->query("SELECT * FROM vp3_connected_devices_v1 WHERE owner_user_id=? AND owned_unit_id=? AND kind='physical' ORDER BY created_at DESC,id DESC LIMIT 1",[(int)$user['id'],$unit])->fetch(PDO::FETCH_ASSOC);
        $view=$row?['available'=>true]+$this->view($row):['available'=>true,'state'=>'not_paired'];
        $this->ownerScope($actor);return $view;
    }
    public function owner(array $actor,stdClass $input): array
    {
        $this->ready();$data=(array)$input;$action=$data['action']??null;
        $fields=match($action){'list'=>['unit_id'],'pair_review'=>['code'],'pair_approve'=>['code','name','unit_id','pairing_id','profile','kind',
                ...(($data['profile']??null)==='manufactured-v5'?['label_id','profile_revision','share_reports']:[])],
            'product_status'=>['unit_id','label_id'],
            'product_save'=>['unit_id','label_id','expected_revision','name','parts','alerts','phone','confirmed'],
            'product_maintenance'=>['unit_id','label_id','expected_revision','note'],
            'test'=>['id','request_id','agent_id','conversation_id'],'permissions'=>['id','expected_revision','permissions'],
            'suspend','resume','revoke'=>['id','expected_revision'],'events'=>['id'],default=>$this->fail('INVALID_MESSAGE','Choose a device connection action.',422)};
        $data=vp3_device_fields_v1($input,['action','owner_id'], $fields);
        $user=$this->ownerScope($actor);$owner=(int)$user['id'];
        if(($data['owner_id']??null)!==$owner)$this->fail('PERMISSION_DENIED','The workspace account changed. Reopen My hardware.',403);
        if($action==='pair_review'||$action==='pair_approve')$this->atomic(function()use($actor,$owner):void{
            $this->ownerScope($actor,true);$this->rate('owner-pair:'.$owner,20,60);
        });
        if($action==='product_status'){
            $out=$this->productAction($owner,$action,$data);$this->ownerScope($actor);return $out;
        }
        if($action==='list'){
            $unit=$data['unit_id']??null;if($unit!==null)$unit=vp3_hardware_id_v1($unit);
            $rows=$this->query('SELECT * FROM vp3_connected_devices_v1 WHERE owner_user_id=?'.($unit===null?'':' AND owned_unit_id=?').' ORDER BY created_at DESC,id DESC LIMIT 100',[$owner,...($unit===null?[]:[$unit])])->fetchAll(PDO::FETCH_ASSOC);
            $choices=[];
            if(vp3_hardware_owned_ready_v1($this->pdo))foreach($this->query('SELECT id,name,snapshot_json FROM vp3_hardware_owned_units_v1 WHERE owner_user_id=? ORDER BY created_at DESC LIMIT 100',[$owner])->fetchAll(PDO::FETCH_ASSOC) as $row){
                $line=json_decode($row['snapshot_json'],true,32,JSON_THROW_ON_ERROR);$profile=$line['kit_id']??$line['build']['kit_id']??null;
                if(isset(vp3_device_contract_v1()['profiles'][$profile??'']))$choices[]=['id'=>$row['id'],'name'=>$row['name'],'profile'=>$profile];
            }
            $items=array_map(fn(array $row):array=>$this->view($row),$rows);$this->ownerScope($actor);
            return ['available'=>true,'devices'=>$items,'units'=>$choices,'profiles'=>vp3_device_contract_v1()['profiles'],'server_time'=>gmdate('c',$this->now())];
        }
        if($action==='events'){
            $row=$this->row(vp3_device_id_v1($data['id']??null),$owner);
            $events=$this->query('SELECT id,event_type,summary,observed_at,received_at FROM vp3_device_events_v1 WHERE device_id=? AND owner_user_id=? ORDER BY received_at DESC,id DESC LIMIT 25',[$row['id'],$owner])->fetchAll(PDO::FETCH_ASSOC);
            $this->ownerScope($actor);return ['events'=>$events];
        }
        return $this->atomic(function()use($actor,$action,$data,$owner):array{
            $user=$this->ownerScope($actor,true);$now=$this->now();
            if(in_array($action,['product_save','product_maintenance'],true))return $this->productAction($owner,$action,$data);
            if($action==='pair_review'||$action==='pair_approve'){
                $pair=$this->query('SELECT * FROM vp3_device_pairings_v1 WHERE code_hash=?'.$this->lock(),[$this->code($data['code']??null)])->fetch(PDO::FETCH_ASSOC);
                if(!$pair||(int)$pair['expires_at']<=$now||$pair['state']!=='pending')$this->fail('PAIRING_UNAVAILABLE','This pairing code is unavailable.',404);
                if($action==='pair_review')return ['pairing'=>['id'=>$pair['id'],'profile'=>$pair['profile'],'kind'=>$pair['kind'],'expires_at'=>gmdate('c',(int)$pair['expires_at'])]];
                if(($data['pairing_id']??null)!==$pair['id']||($data['profile']??null)!==$pair['profile']||($data['kind']??null)!==$pair['kind'])$this->fail('REVIEW_CHANGED','Review this device pairing again.');
                $custom=$pair['profile']==='manufactured-v5';$product=null;
                if($custom)$product=$this->productApproval($pair,$data,$owner,vp3_hardware_id_v1($data['unit_id']??null));
                $unit=$data['unit_id']??null;
                if($unit!==null){$unit=vp3_hardware_id_v1($unit);$owned=vp3_hardware_owned_row_v1($this->pdo,$owner,$unit,true);
                    $line=json_decode($owned['snapshot_json'],true,32,JSON_THROW_ON_ERROR);
                    if(!$custom&&($line['kit_id']??$line['build']['kit_id']??null)!==$pair['profile'])$this->fail('REVIEW_CHANGED','The purchased kit and device profile differ.');
                    if($this->query('SELECT 1 FROM vp3_connected_devices_v1 WHERE active_unit_id=?',[$unit])->fetchColumn())$this->fail('ALREADY_PAIRED','Revoke the previous connection before replacing this kit.');
                }elseif($pair['kind']!=='simulated')$this->fail('PURCHASE_REQUIRED','Choose the purchased kit for this physical device.',422);
                $count=(int)$this->query("SELECT COUNT(*) FROM vp3_connected_devices_v1 WHERE owner_user_id=? AND state<>'revoked'",[$owner])->fetchColumn();
                if($count>=100)$this->fail('RESOURCE_LIMIT','Keep at most 100 active device connections.',429);
                $id=$this->id();$installation=$this->id();$permissions=array_fill_keys(vp3_device_contract_v1()['permissions'],true);
                $this->query("INSERT INTO vp3_connected_devices_v1(id,installation_id,owner_user_id,owned_unit_id,active_unit_id,name,profile,kind,state,permissions_json,report_json,created_at,updated_at) VALUES(?,?,?,?,?,?,?,?,'pairing',?,'{}',?,?)",
                    [$id,$installation,$owner,$unit,($custom||$pair['kind']==='physical')?$unit:null,vp3_device_text_v1($data['name']??null),$pair['profile'],$pair['kind'],$this->json((object)$permissions),$now,$now]);
                if($product){
                    $this->query("UPDATE vp3_product_profiles_v5 SET device_id=?,revision=revision+1,signals_json='{}',firmware=NULL WHERE label_id=?",[$id,$product['label_id']]);
                    $this->productLog($product,$pair['kind'],'pair','Pairing approved for this serial.');
                }
                $this->query("UPDATE vp3_device_pairings_v1 SET state='approved',owner_user_id=?,device_id=? WHERE id=?",[$owner,$id,$pair['id']]);
                return ['device'=>$this->view($this->row($id,$owner))];
            }
            $row=$this->row(vp3_device_id_v1($data['id']??null),$owner,true);
            $product=$this->productLink($row,$action!=='revoke');
            if($action==='test'){
                $request=vp3_device_id_v1($data['request_id']??null);$agent=vp3_device_integer_v1($data['agent_id']??null,0,PHP_INT_MAX);$conversation=vp3_device_integer_v1($data['conversation_id']??null,1,PHP_INT_MAX);
                vp3_private_owner_chat_scope_v1($this->pdo,$user,$agent,$conversation,true);
                $intent=hash('sha256',$this->json((object)['device_id'=>$row['id'],'agent_id'=>$agent,'conversation_id'=>$conversation]));
                $previous=$this->query('SELECT * FROM vp3_device_commands_v1 WHERE owner_user_id=? AND request_id=?',[$owner,$request])->fetch(PDO::FETCH_ASSOC);
                if($previous){if(!hash_equals($previous['fingerprint'],$intent))$this->fail('REPLAY_REJECTED','This test reference already belongs to another request.');return ['device'=>$this->view($row)];}
                if($this->view($row)['state']!=='connected')$this->fail('CAPABILITY_UNAVAILABLE','Connect this device before testing it.');
                $this->permission($row,'announcement.receive');$this->permission($row,'announcement.acknowledge');$this->rate('test:'.$row['id'],12,60);
                $this->prune();
                if($this->query("SELECT 1 FROM vp3_device_commands_v1 WHERE device_id=? AND state IN ('queued','delivered') AND expires_at>? LIMIT 1",[$row['id'],$now])->fetchColumn())$this->fail('OUTCOME_PENDING','Wait for the current connection test or its expiry.');
                $this->query("INSERT INTO vp3_device_commands_v1(id,device_id,owner_user_id,request_id,fingerprint,session_id,credential_generation,policy_revision,agent_id,conversation_id,nonce,text_value,state,created_at,expires_at) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,'queued',?,?)",
                    [$this->id(),$row['id'],$owner,$request,$intent,$row['session_id'],$row['credential_generation'],$row['policy_revision'],$agent,$conversation,bin2hex(random_bytes(16)),'VP3 connection test: please acknowledge this message.',$now,$now+$this->seconds('command')]);
                return ['device'=>$this->view($row)];
            }
            if(($data['expected_revision']??null)!==(int)$row['revision'])$this->fail('REVIEW_CHANGED','This device changed. Refresh and review it again.');
            if($row['state']==='revoked')$this->fail('DEVICE_REVOKED','Pair this device again to restore access.',403);
            if($action==='permissions'){
                $permissions=vp3_device_fields_v1($data['permissions']??null,vp3_device_contract_v1()['permissions']);
                foreach($permissions as $value)if(!is_bool($value))$this->fail('INVALID_MESSAGE','Device permissions must be true or false.',422);
                $this->query('UPDATE vp3_connected_devices_v1 SET permissions_json=?,policy_revision=policy_revision+1,revision=revision+1,updated_at=? WHERE id=?',[$this->json((object)$permissions),$now,$row['id']]);
            }else{
                $state=match($action){'suspend'=>'suspended','resume'=>'active','revoke'=>'revoked'};
                if($state==='active'&&!$row['credential_hash'])$this->fail('AUTHENTICATION_REQUIRED','Complete pairing before resuming this device.');
                $this->query('UPDATE vp3_connected_devices_v1 SET state=?,revision=revision+1,policy_revision=policy_revision+1,updated_at=? WHERE id=?',[$state,$now,$row['id']]);
                if($state==='revoked')$this->query('UPDATE vp3_connected_devices_v1 SET credential_hash=NULL,previous_hash=NULL,rotation_id=NULL,active_unit_id=NULL,credential_generation=credential_generation+1 WHERE id=?',[$row['id']]);
            }
            if($product){
                $this->productLog($product,$row['kind'],$action,match($action){
                    'suspend'=>'Connection suspended.','revoke'=>'Connection revoked.','resume'=>'Connection resumed.',default=>'Permissions changed.'
                });
            }
            if($row['profile']==='manufactured-v5'&&$action==='revoke'&&vp3_device_ready_v1($this->pdo)){
                $this->query("UPDATE vp3_product_profiles_v5 SET device_id=NULL,revision=revision+1,signals_json='{}',alerts=0,phone_binding='' WHERE device_id=?",[$row['id']]);
            }
            $this->clearSession($row['id']);return ['device'=>$this->view($this->row($row['id'],$owner))];
        });
    }
    public function device(stdClass $input,string $credential,string $sessionSecret,string $remote): array
    {
        $this->ready();$data=(array)$input;
        if(($data['protocol']??null)!==vp3_device_contract_v1()['protocol'])$this->fail('UNSUPPORTED_PROTOCOL','Use the supported device protocol.',422);
        $action=$data['action']??null;
        $fields=match($action){'pair_start'=>['verifier','profile','kind',...(($data['profile']??null)==='manufactured-v5'?['serial']:[])],'pair_exchange'=>['pairing_id','verifier','request_id'],
            'open'=>['device_id','installation_id','request_id','boot_id','policy_revision'],
            'policy'=>['device_id','installation_id'],
            'report_authority'=>['device_id','installation_id','session_id','policy_revision'],
            'poll'=>['device_id','session_id','policy_revision'],'rotate'=>['device_id','session_id','policy_revision','request_id','verifier'],
            'event'=>['message'],default=>$this->fail('INVALID_MESSAGE','Choose a supported device operation.',422)};
        $data=vp3_device_fields_v1($input,['protocol','action',...$fields]);
        if(!vp3_hardware_builds_enabled_v1())$this->fail('PERMISSION_DENIED','Device connections are unavailable.',403);
        if($action==='pair_start')return $this->atomic(function()use($data,$remote):array{
            $this->rate('pair-global',120,60);$this->rate('pair-ip:'.$remote,10,300);$this->prune();
            if((int)$this->query('SELECT COUNT(*) FROM vp3_device_pairings_v1 WHERE expires_at>?',[$this->now()])->fetchColumn()>=10000)$this->fail('RESOURCE_LIMIT','Device pairing is busy. Try again later.',429);
            $profile=$this->profile($data['profile']);$verifier=$this->verifier($data['verifier']);
            if(!in_array($data['kind'],['simulated','physical'],true))$this->fail('INVALID_MESSAGE','Choose a physical or simulated device.',422);
            $code='';$alphabet='ABCDEFGHJKLMNPQRSTUVWXYZ23456789';foreach(str_split(random_bytes(12)) as $byte)$code.=$alphabet[ord($byte)&31];$id=$this->id();$now=$this->now();
            $until=$now+$this->seconds('pairing');
            $this->query("INSERT INTO vp3_device_pairings_v1(id,code_hash,verifier_hash,profile,kind,state,created_at,expires_at) VALUES(?,?,?,?,?,'pending',?,?)",[$id,hash('sha256',$code),hash('sha256',$verifier),$profile,$data['kind'],$now,$until]);
            if($profile==='manufactured-v5'){
                $serial=vp3_dispatch_serial_v4($data);
                $this->query('INSERT INTO vp3_product_codes_v5(pairing_id,serial_hash) VALUES(?,?)',[$id,hash('sha256',$id.'|'.$serial)]);
            }
            return ['pairing_id'=>$id,'code'=>implode('-',str_split($code,4)),'expires_at'=>gmdate('c',$until)];
        });
        if($action==='pair_exchange'){
            $verifier=$this->verifier($data['verifier']);$id=vp3_device_id_v1($data['pairing_id']);$request=vp3_device_id_v1($data['request_id']);
            $pair=$this->query('SELECT * FROM vp3_device_pairings_v1 WHERE id=?',[$id])->fetch(PDO::FETCH_ASSOC);
            if(!$pair||!hash_equals($pair['verifier_hash'],hash('sha256',$verifier)))$this->fail('PAIRING_UNAVAILABLE','Pairing is unavailable.',404);
            if(!$pair['owner_user_id']||!$pair['device_id'])$this->fail('PAIRING_PENDING','Approve the code in My hardware first.',409);
            return $this->atomic(function()use($pair,$verifier,$request):array{
                $this->ownerScope(['id'=>(int)$pair['owner_user_id']],true);
                $current=$this->query('SELECT * FROM vp3_device_pairings_v1 WHERE id=?'.$this->lock(),[$pair['id']])->fetch(PDO::FETCH_ASSOC);
                $row=$this->row($pair['device_id'],(int)$pair['owner_user_id'],true);
                $product=$this->productLink($row,true);
                if((int)$current['expires_at']<=$this->now()||!in_array($current['state'],['approved','exchanged'],true)||!hash_equals($current['verifier_hash'],hash('sha256',$verifier)))$this->fail('PAIRING_UNAVAILABLE','This pairing expired. Start a new pairing.',404);
                $token='vp3kit_'.hash_hmac('sha256','pair|'.$row['id'].'|'.$pair['id'],$verifier);
                if($current['state']==='exchanged'){
                    if($current['exchange_id']!==$request||$row['state']!=='active'||(int)$row['credential_generation']!==1||!is_string($row['credential_hash'])||!hash_equals($row['credential_hash'],hash('sha256',$token)))$this->fail('REPLAY_REJECTED','This pairing was already consumed.');
                }else{
                    if($row['state']!=='pairing')$this->fail('DEVICE_REVOKED','This device pairing is unavailable.',403);
                    if($product)$this->productLog($product,$row['kind'],'activate','Verifier accepted. Installation activated.');
                    $this->query("UPDATE vp3_connected_devices_v1 SET credential_hash=?,state='active',revision=revision+1,updated_at=? WHERE id=?",[hash('sha256',$token),$this->now(),$row['id']]);
                    $this->query("UPDATE vp3_device_pairings_v1 SET state='exchanged',exchange_id=? WHERE id=?",[$request,$pair['id']]);
                }
                return ['device_id'=>$row['id'],'installation_id'=>$row['installation_id'],'credential'=>$token,'credential_generation'=>1,'policy_revision'=>(int)$row['policy_revision']];
            });
        }
        if(preg_match('/\Avp3kit_[a-f0-9]{64}\z/D',$credential)!==1)$this->fail('AUTHENTICATION_REQUIRED','A device credential is required.',401);
        $hash=hash('sha256',$credential);
        $grant=$this->query('SELECT owner_user_id,id FROM vp3_connected_devices_v1 WHERE credential_hash=?'.($action==='rotate'?' OR previous_hash=?':''),[$hash,...($action==='rotate'?[$hash]:[])])->fetch(PDO::FETCH_ASSOC);
        if(!$grant)$this->fail('AUTHENTICATION_REQUIRED','The device credential is unavailable.',401);
        return $this->atomic(function()use($grant,$credential,$sessionSecret,$action,$data):array{
            $this->ownerScope(['id'=>(int)$grant['owner_user_id']],true);$row=$this->row($grant['id'],(int)$grant['owner_user_id'],true);$now=$this->now();
            $product=$this->productLink($row,true);
            if($action==='rotate'&&$row['previous_hash']!==null&&hash_equals($row['previous_hash'],hash('sha256',$credential))){
                $verifier=$this->verifier($data['verifier']);$fingerprint=hash('sha256',$this->json((object)$data));$token='vp3kit_'.hash_hmac('sha256','rotate|'.$row['id'].'|'.$data['request_id'].'|'.$row['credential_generation'],$verifier);
                if($row['state']!=='active'||$data['policy_revision']!==(int)$row['policy_revision']||(int)$row['rotation_until']<=$now||$data['request_id']!==$row['rotation_id']||$fingerprint!==$row['rotation_fingerprint']||!is_string($row['credential_hash'])||!hash_equals($row['credential_hash'],hash('sha256',$token)))$this->fail('REPLAY_REJECTED','This credential rotation cannot be replayed.');
                $this->permission($row,'device.connect');return ['credential'=>$token,'credential_generation'=>(int)$row['credential_generation'],'policy_revision'=>(int)$row['policy_revision']];
            }
            $this->current($row,$credential);
            if($action==='policy'||$action==='report_authority'){
                if($data['device_id']!==$row['id']||$data['installation_id']!==$row['installation_id'])$this->fail('PERMISSION_DENIED','The credential belongs to another installation.',403);
                if($action==='report_authority'){
                    if($data['policy_revision']!==(int)$row['policy_revision'])$this->fail('POLICY_CHANGED','Device permissions changed. Open a fresh session.',409);
                    $this->session($row,$data,$sessionSecret);$this->permission($row,'device.state.report');
                }
                return ['policy_revision'=>(int)$row['policy_revision'],'permissions'=>json_decode($row['permissions_json'],true,16,JSON_THROW_ON_ERROR)]
                    +($product?['components'=>$product['parts']]:[]);
            }
            if($action==='open'){
                if($data['device_id']!==$row['id']||$data['installation_id']!==$row['installation_id'])$this->fail('PERMISSION_DENIED','The credential belongs to another installation.',403);
                if($data['policy_revision']!==(int)$row['policy_revision'])$this->fail('POLICY_CHANGED','Read the current approved device permissions before reconnecting.');
                $request=vp3_device_id_v1($data['request_id']);vp3_device_id_v1($data['boot_id']);$fingerprint=hash('sha256',$this->json((object)$data));
                if($row['session_request_id']===$request){if($row['session_fingerprint']!==$fingerprint||(int)$row['session_until']<=$now)$this->fail('REPLAY_REJECTED','Use a new device session request.');$session=$row['session_id'];$until=(int)$row['session_until'];}
                else{$session=$this->id();$until=$now+$this->seconds('session');$this->clearSession($row['id']);
                    if($product)$this->productLog($product,$row['kind'],'open','Authenticated session opened.');
                    $secret='vp3sess_'.hash_hmac('sha256','session|'.$row['id'].'|'.$session,$credential);
                    $this->query('UPDATE vp3_connected_devices_v1 SET session_id=?,session_hash=?,session_until=?,session_request_id=?,session_fingerprint=?,last_sequence=0,last_seen_at=?,updated_at=? WHERE id=?',[$session,hash('sha256',$secret),$until,$request,$fingerprint,$now,$now,$row['id']]);}
                return ['device_id'=>$row['id'],'installation_id'=>$row['installation_id'],'session_id'=>$session,
                    'session_token'=>'vp3sess_'.hash_hmac('sha256','session|'.$row['id'].'|'.$session,$credential),'session_expires_at'=>gmdate('c',$until),
                    'policy_revision'=>(int)$row['policy_revision'],'permissions'=>json_decode($row['permissions_json'],true,16,JSON_THROW_ON_ERROR),'heartbeat_seconds'=>$this->seconds('heartbeat'),'server_time'=>gmdate('c',$now),'next_sequence'=>(int)($row['session_request_id']===$request?$row['last_sequence']:0)+1]
                    +($product?['components'=>$product['parts']]:[]);
            }
            if($action==='event'){
                $message=vp3_device_fields_v1($data['message'],['protocol','message_id','device_id','installation_id','session_id','message_type','sequence','timestamp','policy_revision','payload'],['correlation_id']);
                if($message['protocol']!==vp3_device_contract_v1()['protocol']||$message['installation_id']!==$row['installation_id'])$this->fail('PERMISSION_DENIED','This message belongs to another installation.',403);
                $this->session($row,$message,$sessionSecret);
                if(in_array($message['message_type'],['device.heartbeat','device.state.report'],true))$this->permission($row,'device.state.report');
                $id=vp3_device_id_v1($message['message_id']);$sequence=vp3_device_integer_v1($message['sequence'],1,9007199254740991);
                if(isset($message['correlation_id']))vp3_device_id_v1($message['correlation_id']);
                $fingerprint=hash('sha256',$this->json($data['message']));$old=$this->query('SELECT fingerprint,receipt_json FROM vp3_device_events_v1 WHERE device_id=? AND message_id=?',[$row['id'],$id])->fetch(PDO::FETCH_ASSOC);
                if($old){if(!hash_equals($old['fingerprint'],$fingerprint))$this->fail('REPLAY_REJECTED','A message ID was reused with changed content.');return json_decode($old['receipt_json'],true,16,JSON_THROW_ON_ERROR)+['duplicate'=>true];}
                if($sequence!==(int)$row['last_sequence']+1)$this->fail('REPLAY_REJECTED','Use the next device sequence or open a fresh session.');
                $this->rate('device-events:'.$row['id'],120,60);$this->prune();
                if((int)$this->query('SELECT COUNT(*) FROM vp3_device_events_v1 WHERE device_id=?',[$row['id']])->fetchColumn()>=10000)$this->fail('RESOURCE_LIMIT','Device event storage reached its bounded retention limit.',429);
                $observed=vp3_device_stamp_v1($message['timestamp'],$now);$type=$message['message_type'];
                if(!is_string($type)||!in_array($type,vp3_device_contract_v1()['event_types'],true))$this->fail('UNSUPPORTED_PROTOCOL','This device message type is unavailable.',422);
                $summary=match($type){'device.heartbeat'=>'Authenticated device contact received.','device.state.report'=>'Component readiness report received.','device.session.close'=>'Device session closed.','announcement.acknowledge'=>'Connection test acknowledged by this device.'};
                if($type==='device.state.report'){
                    $report=$this->report($row,$message['payload'],$product);
                    if($product)$this->productReport($product,$row,$report,$observed);
                    $this->query('UPDATE vp3_connected_devices_v1 SET report_json=?,report_at=? WHERE id=?',[$this->json((object)$report),$observed,$row['id']]);}
                elseif($type==='announcement.acknowledge'){
                    $this->permission($row,'announcement.acknowledge');$this->permission($row,'announcement.receive');
                    $payload=vp3_device_fields_v1($message['payload'],['command_id','nonce','result']);
                    $command=$this->query('SELECT * FROM vp3_device_commands_v1 WHERE id=? AND device_id=?'.$this->lock(),[vp3_device_id_v1($payload['command_id']),$row['id']])->fetch(PDO::FETCH_ASSOC);
                    if(!$command||!in_array($command['state'],['queued','delivered'],true)||(int)$command['expires_at']<=$now||$command['session_id']!==$row['session_id']||(int)$command['credential_generation']!==(int)$row['credential_generation']||(int)$command['policy_revision']!==(int)$row['policy_revision']||$payload['nonce']!==$command['nonce']||$payload['result']!=='received')$this->fail('COMMAND_EXPIRED','This connection test is no longer current.');
                    vp3_private_owner_chat_scope_v1($this->pdo,['id'=>(int)$row['owner_user_id']],(int)$command['agent_id'],(int)$command['conversation_id'],true);
                    $context=['device_connection_test_v1'=>['device_id'=>$row['id'],'installation_id'=>$row['installation_id'],'kind'=>$row['kind'],'command_id'=>$command['id'],'physical_verified'=>false],'skip_brain_archive'=>true];
                    $text=($row['kind']==='simulated'?'Simulated device':'Device').' “'.$row['name'].'” passed its connection test. A message reached this device and its acknowledgement returned. Component and physical hardware tests remain separate.';
                    $this->query("INSERT INTO chat_messages(conversation_id,user_id,role,message,context_json) VALUES(?,NULL,'assistant',?,?)",[$command['conversation_id'],$text,$this->json((object)$context)]);
                    $chatMessage=(int)$this->pdo->lastInsertId();$this->query("UPDATE vp3_device_commands_v1 SET state='acknowledged',acknowledged_at=?,message_id=? WHERE id=?",[$now,$chatMessage,$command['id']]);
                }else vp3_device_fields_v1($message['payload'],[]);
                $event=$this->id();$receipt=['message_id'=>$id,'event_id'=>$event,'sequence'=>$sequence,'received_at'=>gmdate('c',$now)];
                $this->query('INSERT INTO vp3_device_events_v1(id,device_id,owner_user_id,message_id,session_id,sequence,fingerprint,event_type,summary,observed_at,received_at,receipt_json) VALUES(?,?,?,?,?,?,?,?,?,?,?,?)',[$event,$row['id'],$row['owner_user_id'],$id,$row['session_id'],$sequence,$fingerprint,$type,$summary,$observed,$now,$this->json((object)$receipt)]);
                $this->query('UPDATE vp3_connected_devices_v1 SET last_sequence=?,last_seen_at=?,updated_at=? WHERE id=?',[$sequence,$observed,$now,$row['id']]);
                if($type==='device.session.close'){
                    $this->clearSession($row['id']);
                    if($product)$this->productLog($product,$row['kind'],'close','Session closed.');
                }
                return $receipt;
            }
            $this->session($row,$data,$sessionSecret);
            if($action==='rotate'){
                $request=vp3_device_id_v1($data['request_id']);$generation=(int)$row['credential_generation']+1;
                $token='vp3kit_'.hash_hmac('sha256','rotate|'.$row['id'].'|'.$request.'|'.$generation,$this->verifier($data['verifier']));
                $this->clearSession($row['id']);$this->query('UPDATE vp3_connected_devices_v1 SET credential_hash=?,previous_hash=?,rotation_id=?,rotation_until=?,rotation_fingerprint=?,credential_generation=?,revision=revision+1,updated_at=? WHERE id=?',
                    [hash('sha256',$token),hash('sha256',$credential),$request,$now+60,hash('sha256',$this->json((object)$data)),$generation,$now,$row['id']]);
                return ['credential'=>$token,'credential_generation'=>$generation,'policy_revision'=>(int)$row['policy_revision']];
            }
            $this->permission($row,'announcement.receive');
            $commands=$this->query("SELECT * FROM vp3_device_commands_v1 WHERE device_id=? AND state IN ('queued','delivered') AND expires_at>? AND session_id=? AND policy_revision=? AND credential_generation=? ORDER BY created_at,id LIMIT 5",[$row['id'],$now,$row['session_id'],$row['policy_revision'],$row['credential_generation']])->fetchAll(PDO::FETCH_ASSOC);
            $out=[];foreach($commands as $command){
                try{vp3_private_owner_chat_scope_v1($this->pdo,['id'=>(int)$row['owner_user_id']],(int)$command['agent_id'],(int)$command['conversation_id'],true);}
                catch(Vp3PrivateOwnerChatExceptionV1){$this->query("UPDATE vp3_device_commands_v1 SET state='cancelled' WHERE id=?",[$command['id']]);continue;}
                $this->query("UPDATE vp3_device_commands_v1 SET state='delivered' WHERE id=?",[$command['id']]);
                $out[]=['id'=>$command['id'],'type'=>'announcement.deliver','text'=>$command['text_value'],'nonce'=>$command['nonce'],'expires_at'=>gmdate('c',(int)$command['expires_at'])];
            }
            return ['commands'=>$out];
        });
    }
}
