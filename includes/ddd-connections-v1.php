<?php
declare(strict_types=1);

/** Read recorded status only. Opening DDD never wakes a relay or provisions a device. */
function vp3_ddd_gnm_r7(mixed $status):string
{
    if(!is_array($status)||($status['version']??null)!=='3.0.0 / v4.0')return '';
    $labels=['avatar'=>'Avatar tools','expression'=>'Expressions','likeness'=>'Personal likeness'];
    $lines=[];
    foreach($labels as $key=>$title){
        $at=$status['verified'][$key]??null;
        if(is_int($at)&&$at>0&&$at<=time()+5)$lines[]=$title.' tested '.gmdate('Y-m-d H:i',$at).' UTC';
    }
    $pack=is_string($status['pack']??null)?($labels[$status['pack']]??null):null;
    if($pack){
        $state=$status['state']??'';
        if(in_array($state,['failed','deferred','unresolved','expired','canceled'],true)){
            $lines[]=$pack.' install '.$state.' · Check Local Apps';
        }elseif(in_array($state,['accepted','running'],true)&&is_int($status['percent']??null)){
            $lines[]=$pack.' installing '.max(0,min(99,$status['percent'])).'%';
        }
    }
    return $lines?'3.0.0 / v4.0 · '.implode(' · ',$lines):'No verified installation';
}

function vp3_ddd_home_v1(PDO $pdo,int $owner):array
{
    $session=homeserver_https_v1300_session($owner);
    $row=$session??homeserver_vp3_connection($owner,true,$pdo);
    $status=$row['status']??'unpaired';
    $seen=strtotime(($row['last_seen_at']??'').' UTC')?:0;
    if(empty($row['last_seen_at']))$seen=0;
    $paired=$session ? $status==='active' : $status==='paired'&&!empty($row['relay_token_enc']);
    // A lost HTTPS session can leave the saved connection intact. Never
    // use this display-only flag to authorize a model or an operation.
    $saved=$paired||(!$session&&!empty($row['homeserver_token_enc'])&&!in_array($status,['revoked','disconnected'],true));
    $online=$paired&&$seen>0&&$seen<=time()+5&&time()-$seen<=VP3_HOMESERVER_HTTPS_ONLINE_SECONDS;
    $state=match(true){
        $online=>'Connected',$saved=>'Offline',$status==='revoked'=>'Revoked',
        $status==='pending'=>'Pairing',default=>'Not paired'
    };
    $installed=trim((string)($row['installed_version']??''));
    // The native app currently reports "2.4". Show a valid two-part
    // product version without inventing a patch or qualifying an update.
    $displayVersion=homeserver_vp3_version_valid($installed)||preg_match('/^\d+\.\d+$/D',$installed);
    $latest='';
    try{
        $latest=trim((string)$pdo->query("SELECT version FROM homeserver_releases WHERE channel='stable' AND is_published=1 ORDER BY is_latest DESC,published_at DESC,id DESC LIMIT 1")->fetchColumn());
    }catch(PDOException){ /* Connection health is independent of the releases table. */ }
    $update=match(true){
        !$saved=>'Not verified',
        !homeserver_vp3_version_valid($installed)||!homeserver_vp3_version_valid($latest)=>'Not verified',
        version_compare($installed,$latest,'<')=>'Update available',
        version_compare($installed,$latest,'>')=>'Newer than stable',default=>'Up to date'
    };
    $caps=json_decode((string)($row['capabilities_json']??''),true);
    $features=is_array($caps['features']??null)?$caps['features']:[];
    $brain=$online&&in_array('agent.chat',$features,true)&&!empty($caps['inference']['available']);
    return ['state'=>$state,'saved'=>$saved,'connected'=>$online,
        'transport'=>$session||($saved&&empty($row['relay_token_enc']))?'VP3 HTTPS':($saved?'Custom relay':''),
        'seen'=>$seen?gmdate('c',$seen):null,'installed'=>$displayVersion?$installed:'',
        'latest'=>homeserver_vp3_version_valid($latest)?$latest:'','update'=>$update,
        'gnm'=>$online&&$session?vp3_ddd_gnm_r7($caps['gnm_install_r7']??null):'',
        'brain'=>$brain,'inventory'=>$brain&&$session!==null&&in_array('agent.delegation.v1',$features,true),
        'settings'=>url('/settings-homeserver.php')];
}

// Read the same round-trip proof and sync flag that Settings receives.
// The live reconciliation helpers can initialize tables or schedule work.
function vp3_ddd_home_evidence_r7(PDO $pdo,int $owner):array
{
    $diagnostics=['round_trip_verified'=>false,'last_roundtrip_at'=>null];
    $reconciliation=['needs_reconciliation'=>true];
    try{
        $q=$pdo->prepare('SELECT last_roundtrip_ok,last_roundtrip_at FROM homeserver_agent_state WHERE user_id=? LIMIT 1');
        $q->execute([$owner]);
        $row=$q->fetch(PDO::FETCH_ASSOC);
        if((int)($row['last_roundtrip_ok']??0)===1){
            $diagnostics=['round_trip_verified'=>true,'last_roundtrip_at'=>$row['last_roundtrip_at']];
        }
        $q=$pdo->prepare('SELECT needs_reconciliation FROM homeserver_reconciliation_state_v246 WHERE user_id=? LIMIT 1');
        $q->execute([$owner]);
        $reconciliation['needs_reconciliation']=(string)$q->fetchColumn()!=='0';
    }catch(Throwable){ /* Unknown proof stays unverified. */ }
    return compact('diagnostics','reconciliation');
}

function vp3_ddd_products_v1(PDO $pdo,array $user):array
{
    if(function_exists('setting')&&(string)setting('vp3_hardware_store_enabled_v1','1')!=='1')return [];
    vp3_hardware_store_scope_v1($pdo,$user);
    $settings=vp3_hardware_store_settings_v1($pdo);
    $products=[];
    foreach(vp3_hardware_store_catalog_v1($pdo) as $item){
        $action=$item['purchase']['action']??'unavailable';
        if($item['status']!=='published'||!in_array($action,['buy','quote'],true)
            ||$item['availability']==='coming_soon'||($item['availability']==='in_stock'&&$item['available_quantity']===0))continue;
        $id=rawurlencode($item['id']);
        $products[]=['title'=>$item['title'],'kind'=>$item['kind'],'price'=>$action==='quote'?'Request a quote':
            ($settings['currency']??'USD').' '.number_format($item['price_cents']/100,2),
            'url'=>url(!empty($settings['public_shop'])?'/shop.php?item='.$id:'/chat.php?hardware_store=1&hardware_item='.$id)];
    }
    return $products;
}

/** The purchase registry can be incomplete during backfill. Never show offers in that state. */
function vp3_ddd_hardware_v1(PDO $pdo,array $user,bool $details=false):array
{
    require_once __DIR__.'/hardware-device-v1.php';
    $live=vp3_hardware_owned_scope_v1($pdo,$user);
    $owner=(int)$live['id'];
    $q=$pdo->prepare('SELECT COUNT(*) FROM vp3_hardware_owned_units_v1 WHERE owner_user_id=?');
    $q->execute([$owner]);$total=(int)$q->fetchColumn();
    $link=url('/chat.php?hardware_owned=1');
    $result=['count'=>$total,'manage'=>$link,'devices'=>[],'products'=>[]];
    if(!$total){
        if(vp3_hardware_owned_pending_orders_v1($pdo,$owner,1))return $result+['state'=>'Registering'];
        if($details)$result['products']=vp3_ddd_products_v1($pdo,$live);
        return $result+['state'=>'None owned'];
    }
    $fields=$details?',u.name,u.installation_status,u.snapshot_json':'';
    $q=$pdo->prepare('SELECT u.id'.$fields.'
        FROM vp3_hardware_owned_units_v1 u WHERE u.owner_user_id=? ORDER BY u.created_at DESC,u.id DESC LIMIT 12');
    $q->execute([$owner]);$rows=$q->fetchAll(PDO::FETCH_ASSOC);
    $service=new Vp3DeviceServiceV1($pdo);
    $connected=0;$unknown=false;
    $revision=$details?$pdo->prepare("SELECT hardware_revision FROM vp3_hardware_store_products_v1 WHERE id=? AND status='published'"):null;
    foreach($rows as $row){
        $device=$service->forUnit($live,$row['id']);
        $state=$device['state']??'unavailable';
        if($state==='connected')$connected++;
        if($state==='unavailable')$unknown=true;
        $unit=['state'=>ucfirst(str_replace('_',' ',$state)),'contact'=>$device['last_contact']??null,
            'report'=>$device['last_report']??null,'firmware'=>$device['firmware_reported']??null,
            'sdk'=>$device['sdk_reported']??null];
        if(!$details){$result['devices'][]=$unit;continue;}
        $snapshot=json_decode($row['snapshot_json'],true,40,JSON_THROW_ON_ERROR);
        $revision->execute([$snapshot['product_id']]);
        $published=(string)$revision->fetchColumn();
        $bought=(string)($snapshot['hardware_revision']??'');
        $result['devices'][]=$unit+['name'=>$row['name'],'product'=>$snapshot['title'],
            'setup'=>str_replace('_',' ',$row['installation_status']),'revision'=>$bought,'current_revision'=>$published,
            'url'=>$link.'&hardware_unit_id='.rawurlencode($row['id'])];
    }
    $result['state']=$total>count($rows)||$unknown?$total.' owned':$connected.'/'.$total.' online';
    return $result;
}
