<?php
declare(strict_types=1);
require_once __DIR__.'/main-feed-v1.php';

/** Owner authority comes from the verified order and current registration, never from a serial. */
trait Vp3ProductDevicesV5
{
    private function productEnabled(): bool
    {
        return (!function_exists('setting')||(string)setting('vp3_hardware_connected_enabled_v5','1')==='1')
            &&isset(vp3_device_contract_v1()['manufactured'])&&vp3_device_ready_v1($this->pdo);
    }

    private function productScope(int $owner,string $unit,bool $lock=false): ?array
    {
        if(!$this->productEnabled())return null;
        $sql="SELECT r.id AS label_id,r.serial,r.unit_id,r.registered_at,u.owner_user_id,u.snapshot_json
            FROM vp3_hardware_store_orders_v1 o
            JOIN vp3_hardware_owned_units_v1 u ON u.order_id=o.id AND u.owner_user_id=o.owner_user_id
            JOIN vp3_hardware_dispatch_v4 r ON r.unit_id=u.id AND r.order_id=u.order_id
            WHERE u.owner_user_id=? AND u.id=? AND r.current_slot=1 AND r.registered_at IS NOT NULL
            AND r.stage='delivered' AND r.service IN ('','requested','declined','repaired')
            AND o.kind='purchase' AND (o.payment_status='paid' OR (o.payment_status='review_required'
              AND EXISTS (SELECT 1 FROM vp3_store_cases_v6 c JOIN vp3_hardware_store_payments_v1 pay ON pay.order_id=c.order_id
                WHERE c.order_id=o.id AND c.dispute_status IN ('','won') AND pay.refunded_cents>0 AND pay.refunded_cents<o.total_cents)))
            AND o.paid_at>0 AND o.stripe_payment_id<>''
            AND EXISTS (SELECT 1 FROM vp3_hardware_store_events_v1 e WHERE e.order_id=o.id AND e.event_type='payment_verified')";
        $scope=$this->query($sql.($lock?$this->lock():''),[$owner,$unit])->fetch(PDO::FETCH_ASSOC);
        if(!$scope)return null;
        $line=json_decode($scope['snapshot_json'],true,32,JSON_THROW_ON_ERROR);
        if(($line['kind']??'')!=='manufactured')return null;
        unset($scope['snapshot_json']);
        $p=$this->query('SELECT * FROM vp3_product_profiles_v5 WHERE label_id=? AND unit_id=? AND owner_user_id=?'.($lock?$this->lock():''),
            [$scope['label_id'],$unit,$owner])->fetch(PDO::FETCH_ASSOC);
        $scope+=$p?:['revision'=>0,'name'=>'','parts_json'=>'[]','alerts'=>0,'phone_binding'=>'','device_id'=>null];
        $scope['parts']=json_decode($scope['parts_json'],true,8,JSON_THROW_ON_ERROR);
        return $scope;
    }

    private function productLink(array $row,bool $lock=false): ?array
    {
        if($row['profile']!=='manufactured-v5')return null;
        if($row['state']==='revoked'){
            if($lock)$this->fail('DEVICE_REVOKED','This product has been disconnected.',403);
            return null;
        }
        $p=$this->productScope((int)$row['owner_user_id'],$row['owned_unit_id'],$lock);
        if($p&&$p['device_id']===$row['id'])return $p;
        if($lock)$this->fail('PERMISSION_DENIED','This serial or installation is no longer eligible. Review My hardware.',403);
        return null;
    }

    public function forProductDashboard(array $actor,string $unit): ?array
    {
        $owner=(int)$this->ownerScope($actor)['id'];
        $p=$this->productScope($owner,$unit);
        if(!$p||!$p['device_id'])return null;
        $result=$this->view($this->row($p['device_id'],$owner));
        $this->ownerScope($actor);
        return $result;
    }

    private function productLog(array $p,string $kind,string $type,string $summary): void
    {
        $this->query('INSERT INTO vp3_product_history_v5(unit_id,owner_user_id,serial,kind,event_type,summary,created_epoch) VALUES(?,?,?,?,?,?,?)',
            [$p['unit_id'],$p['owner_user_id'],$p['serial'],$kind,$type,$summary,$this->now()]);
        $cut=$this->query('SELECT seq FROM vp3_product_history_v5 WHERE unit_id=? ORDER BY seq DESC LIMIT 1 OFFSET 249',[$p['unit_id']])->fetchColumn();
        if($cut)$this->query('DELETE FROM vp3_product_history_v5 WHERE unit_id=? AND seq<?',[$p['unit_id'],$cut]);
    }

    /** Return opaque, versioned choices. Never expose a phone credential or phone number. */
    private function productPhones(int $owner,bool $lock=false): array
    {
        $out=[];
        if(!schema_metadata_table_exists($this->pdo,'vp3_phone_devices_v1'))return $out;
        require_once __DIR__.'/phone-tracking-v1.php';
        if(!vp3_phone_communication_ready_v1($this->pdo)||!vp3_phone_information_ready_v1($this->pdo))return $out;
        $devices=$this->query("SELECT * FROM vp3_phone_devices_v1 WHERE owner_user_id=? AND device_status='approved' AND device_role='owner' AND expires_at>? ORDER BY id LIMIT 50".($lock?$this->lock():''),
            [$owner,$this->now()])->fetchAll(PDO::FETCH_ASSOC);
        foreach($devices as $d){
            $p=vp3_phone_communication_row_v1($this->pdo,$d,$lock);
            if(!vp3_phone_information_allowed_v1($p))continue;
            $key=hash('sha256',implode('|',[$owner,$d['id'],$d['token_hash'],$d['generation'],$p['profile_id'],$p['revision']]));
            $out[$key]=[$d,$p];
        }
        return $out;
    }

    private function productAction(int $owner,string $action,array $data): array
    {
        $unit=vp3_hardware_id_v1($data['unit_id']??null);
        $write=$action!=='product_status';
        $p=$this->productScope($owner,$unit,$write);
        if(!$p||$p['label_id']!==($data['label_id']??null))$this->fail('PERMISSION_DENIED','Check the current registration, payment and service status. Run Database Upgrade if needed.',403);
        if($write){
            $this->rate('product:'.$owner,30,60);
            if(($data['expected_revision']??null)!==(int)$p['revision'])$this->fail('REVIEW_CHANGED','Refresh to see the latest saved profile.');
        }
        if($action==='product_maintenance'){
            $note=vp3_device_text_v1($data['note']??null,240);
            if(trim($note)==='')$this->fail('INVALID_MESSAGE','Describe the maintenance.',422);
            if(!$p['revision'])$this->fail('REVIEW_CHANGED','Save a device profile first.');
            $this->productLog($p,'owner','maintenance',trim($note));
            $this->query('UPDATE vp3_product_profiles_v5 SET revision=revision+1 WHERE label_id=?',[$p['label_id']]);
            return ['saved'=>true];
        }
        $phones=$this->productPhones($owner,$write);
        if($action==='product_save'){
            $name=trim(vp3_device_text_v1($data['name']??null,64));
            $parts=$data['parts']??null;
            $contract=vp3_device_contract_v1()['manufactured'];
            $phone=$data['phone']??null;
            $alerts=$data['alerts']??null;
            if($name===''||!is_array($parts)||!array_is_list($parts)||!is_bool($alerts)||!is_string($phone)
                ||($phone!==''&&(!$alerts||!isset($phones[$phone])))||($data['confirmed']??null)!==true)
                $this->fail('INVALID_MESSAGE','Review the profile, sharing consent and selected phone.',422);
            foreach($parts as $id)if(!in_array($id,$contract['optional'],true))$this->fail('CAPABILITY_UNAVAILABLE','Choose supported sensors only.',422);
            $selected=array_merge($contract['base'],array_intersect($contract['optional'],$parts));
            if(count($selected)!==count($parts)+count($contract['base']))$this->fail('INVALID_MESSAGE','Choose each component once.',422);
            if($p['device_id']&&$selected!==$p['parts'])$this->fail('REVIEW_CHANGED','Disconnect before changing the sensors on this device.');
            $values=[$name,$this->json($selected),(int)$alerts,$phone,$p['label_id']];
            if($p['revision'])$this->query('UPDATE vp3_product_profiles_v5 SET revision=revision+1,name=?,parts_json=?,alerts=?,phone_binding=? WHERE label_id=?',$values);
            else $this->query("INSERT INTO vp3_product_profiles_v5(name,parts_json,alerts,phone_binding,label_id,owner_user_id,unit_id,revision,signals_json) VALUES(?,?,?,?,?,?,?,1,'{}')",[...$values,$owner,$unit]);
            $this->productLog($p,'owner','profile','Profile saved · '.implode(', ',$selected).' · '.(!$alerts?'alerts off':($phone?'Main Feed and phone':'Main Feed')));
            return ['saved'=>true];
        }
        $choices=[];
        foreach($phones as $key=>[$d])$choices[]=['key'=>$key,'name'=>$d['device_name']];
        $device=$p['device_id']?$this->view($this->row($p['device_id'],$owner)):null;
        $history=$this->query('SELECT serial,kind,event_type,summary,created_epoch FROM vp3_product_history_v5 WHERE owner_user_id=? AND unit_id=? ORDER BY seq DESC LIMIT 250',
            [$owner,$unit])->fetchAll(PDO::FETCH_ASSOC);
        return ['profile'=>['name'=>$p['name'],'revision'=>(int)$p['revision'],'parts'=>$p['parts'],'alerts'=>(bool)$p['alerts'],'phone'=>$p['phone_binding']],
            'serial'=>$p['serial'],'phones'=>$choices,'device'=>$device,'history'=>$history,'server_time'=>gmdate('c',$this->now()),
            'advice'=>vp3_product_specialist_v5($device)];
    }

    private function productApproval(array $pair,array $data,int $owner,string $unit): array
    {
        $p=$this->productScope($owner,$unit,true);
        $hash=$this->query('SELECT serial_hash FROM vp3_product_codes_v5 WHERE pairing_id=?',[$pair['id']])->fetchColumn();
        if(!$p||!$p['revision']||$p['device_id']||$p['label_id']!==($data['label_id']??null)
            ||(int)$p['revision']!==($data['profile_revision']??null)||($data['share_reports']??null)!==true
            ||!$hash||!hash_equals($hash,hash('sha256',$pair['id'].'|'.$p['serial'])))
            $this->fail('REVIEW_CHANGED','Check the registered serial, saved components and sharing permission. Disconnect previous devices first.');
        return $p;
    }

    private function productNotice(array $p,string $kind,string $text): string
    {
        $owner=(int)$p['owner_user_id'];$now=$this->now();
        if(!$p['alerts'])return 'Alerts off';
        if((int)$this->query("SELECT COUNT(*) FROM vp3_product_history_v5 WHERE unit_id=? AND event_type='alert' AND created_epoch>?",[$p['unit_id'],$now-60])->fetchColumn()>=4)
            return 'Alert limit reached';
        $message=($kind==='simulated'?'Simulation · ':'').'Hardware Specialist · '.$p['name'].' — '.$text;
        $routes=[];
        $feed=vp3_main_feed_v1($this->pdo,$owner);
        if($feed){
            try{
                vp3_private_owner_chat_scope_v1($this->pdo,['id'=>$owner],$feed['agent_id'],$feed['conversation_id'],true,true);
                $context=['source'=>'hardware_device_v5','hardware_unit_id'=>$p['unit_id'],'kind'=>$kind,
                    'skip_brain_archive'=>true,'physical_verified'=>false];
                $this->query("INSERT INTO chat_messages(conversation_id,user_id,role,message,context_json) VALUES(?,NULL,'assistant',?,?)",
                    [$feed['conversation_id'],$message,$this->json((object)$context)]);
                $routes[]='Main Feed posted';
            }catch(Vp3PrivateOwnerChatExceptionV1){$routes[]='Private chat unavailable';}
        }else $routes[]='No private Main Feed';
        if($p['phone_binding']!==''){
            // Isolate optional phone limits and revoked consent from the device receipt.
            $this->pdo->exec('SAVEPOINT hardware_phone_v5');
            try{
                $target=$this->productPhones($owner,true)[$p['phone_binding']]??null;
                if(!$target)$routes[]='Review phone access';
                else{
                    [$d,$profile]=$target;
                    vp3_phone_account_v1($this->pdo,$owner,true);
                    $ref=bin2hex(random_bytes(16));
                    vp3_phone_information_action_v1($this->pdo,$d,'information_create',[
                        'device_id'=>$d['id'],'generation'=>(int)$d['generation'],'profile_id'=>$profile['profile_id'],
                        'profile_revision'=>(int)$profile['revision'],'exchange_id'=>$ref,'kind'=>'update','message'=>$message
                    ],$now,false);
                    $queued=schema_metadata_table_exists($this->pdo,'vp3_phone_push_outbox_v1')
                        &&$this->query("SELECT 1 FROM vp3_phone_push_outbox_v1 WHERE owner_user_id=? AND device_id=? AND source_type='agent_request' AND source_id=? AND state='queued'",
                            [$owner,$d['id'],$ref])->fetchColumn();
                    $routes[]=$queued?'Phone push queued':'Phone update saved without push';
                }
            }catch(RuntimeException $e){
                if($e instanceof PDOException)throw $e;
                $this->pdo->exec('ROLLBACK TO SAVEPOINT hardware_phone_v5');
                $routes[]=$e->getCode()===429?'Phone update limit reached':'Phone update unavailable';
            }
            $this->pdo->exec('RELEASE SAVEPOINT hardware_phone_v5');
        }
        return implode(' · ',$routes);
    }

    private function productReport(array $p,array $row,array $report,int $observed): void
    {
        if($this->now()-$observed>$this->seconds('stale')||($row['report_at']!==null&&$observed<(int)$row['report_at']))
            $this->fail('INVALID_MESSAGE','Send a current report in time order.',422);
        $signals=json_decode($p['signals_json'],true,8,JSON_THROW_ON_ERROR);
        $notices=[];$kind=$row['kind'];
        foreach($report['components'] as $id=>$part){
            $m=(array)$part['measurements'];
            $key=match($id){'pressure'=>'pressed','contact'=>'open',default=>null};
            if($part['state']!=='ready'&&$m)$this->fail('INVALID_MESSAGE','Only ready components can report measurements.',422);
            if($part['state']==='ready'&&$key&&!isset($m[$key]))$this->fail('INVALID_MESSAGE','Include the sensor reading.',422);
            if($part['state']==='unknown')continue;
            $fault=in_array($part['state'],['error','unavailable'],true);
            $prev=$signals[$id]??[];
            if($fault&&!($prev['fault']??false))$notices[]=vp3_product_fault_v5($id);
            if(!$fault&&($prev['fault']??false))$this->productLog($p,$kind,'recovery',ucfirst($id).' reports ready again.');
            $signals[$id]['fault']=$fault;
            if($fault)continue;
            if($key){
                if($m[$key]===1&&empty($prev['high']))$notices[]=$id==='pressure'?'Step detected by the pressure sensor.':'Contact sensor opened.';
                $signals[$id]['high']=$m[$key]===1;
            }
            if(isset($m['battery_percent'])){
                $low=$m['battery_percent']<=20;
                if($low&&empty($prev['low']))$notices[]='Low battery at '.$m['battery_percent'].'%. Check the power supply.';
                $signals[$id]['low']=$low;
            }
        }
        $firmware=$report['firmware_version'];
        if($firmware!==$p['firmware'])$this->productLog($p,$kind,'firmware','Reported firmware · '.$firmware);
        $this->query('UPDATE vp3_product_profiles_v5 SET firmware=?,signals_json=? WHERE label_id=?',[$firmware,$this->json((object)$signals),$p['label_id']]);
        if($notices){
            $message=implode(' ',$notices);
            $outcome=$this->productNotice($p,$kind,$message);
            $this->productLog($p,$kind,$p['alerts']?'alert':'observation',mb_substr($message,0,220).' · '.$outcome);
        }
    }
}

function vp3_product_fault_v5(string $id): string
{
    return match($id){
        'pressure'=>'Pressure sensor fault. Step detection is unreliable. Retest unloaded and request service if it persists.',
        'contact'=>'Contact sensor fault. Check alignment and request service if it persists.',
        'power'=>'Power fault. Check the reported supply and contact service.',
        default=>'Controller fault. Reconnect and request service if it persists.'
    };
}

/** Only current, allowlisted signals drive the Hardware Specialist. */
function vp3_product_specialist_v5(?array $device): array
{
    if(!$device)return ['Save a profile and pair a device to see live diagnostics.'];
    if($device['state']!=='connected')return [match($device['state']){
        'offline'=>'No current heartbeat. Check power and network connectivity, then reconnect.',
        'pairing'=>'Finish the verifier exchange on the device. Revoke an expired pairing to try again.',
        default=>'Review permissions and connection status before relying on readings.'
    }];
    if(!$device['report_source'])return ['Connected, awaiting a fresh component report. Sensor health is unknown.'];
    if($device['board_link']==='disconnected')return ['The gateway lost the board connection. Check the link before interpreting sensors.'];
    $advice=[];
    foreach($device['components'] as $c){
        $m=(array)$c['measurements'];
        if(in_array($c['state'],['error','unavailable'],true))$advice[]=vp3_product_fault_v5($c['id']);
        elseif($c['state']==='unknown')$advice[]=ucfirst($c['id']).' has no current reading. Check reporting permissions and the device profile.';
        elseif(($m['battery_percent']??100)<=20)$advice[]='Low battery. Check the power supply and verify the next reading.';
        elseif(!empty($m['pressed']))$advice[]='Pressure is active. Release the surface before testing the next step.';
        elseif(!empty($m['open']))$advice[]='The contact is open. Check the closed reading after alignment.';
    }
    return $advice?:['All configured components report ready. Physical operation still needs a separate test.'];
}
