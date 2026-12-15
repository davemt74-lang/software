<?php
declare(strict_types=1);
require_once __DIR__.'/hardware-owned-v1.php';
require_once __DIR__.'/hardware-device-schema-v1.php';

/** Dashboard projection only. No backfill, diagnostic request or contact with a provider. */
function vp3_hardware_specialist_sources_v1(PDO $pdo,array $user,int $aid):array
{
    $groups=[];
    $owner=(int)$user['id'];
    $link=static fn(array $args):string=>url('/chat.php').'?'.http_build_query(['agent'=>$aid]+$args);
    $group=static function(string $name,callable $read)use(&$groups):void{
        try{$groups[]=vp3_dashboard_group_v1($name,$read());}
        catch(Throwable $e){
            $groups[]=vp3_dashboard_group_v1($name,[],in_array($e->getCode(),[401,403],true)?'forbidden':'unavailable');
        }
    };
    $recent=static function(string $sql)use($pdo,$owner):array{
        $q=$pdo->prepare($sql);$q->execute([$owner]);
        return $q->fetchAll(PDO::FETCH_ASSOC);
    };
    $group('My builds',static function()use($pdo,$user,$link,$recent):array{
        vp3_hardware_scope_v1($pdo,$user);
        $rows=$recent('SELECT id,title,revision,reported_sdk_version,updated_at FROM vp3_hardware_builds_v1
          WHERE owner_user_id=? AND archived=0 ORDER BY updated_at DESC,id LIMIT 6');
        return array_map(static fn($r)=>['title'=>$r['title'],'at'=>gmdate('c',(int)$r['updated_at']),
            'detail'=>'Revision '.$r['revision'].' · '.($r['reported_sdk_version']?'Manually reported SDK '.$r['reported_sdk_version']:'No SDK version reported'),
            'url'=>$link(['hardware_builds'=>1,'hardware_build_id'=>$r['id']])],$rows);
    });
    $group('My hardware',static function()use($pdo,$user,$link,$recent):array{
        vp3_hardware_owned_scope_v1($pdo,$user);
        $rows=$recent('SELECT id,name,receipt_status,installation_status,updated_at FROM vp3_hardware_owned_units_v1
          WHERE owner_user_id=? ORDER BY updated_at DESC,id LIMIT 6');
        return array_map(static fn($r)=>['title'=>$r['name'],'status'=>$r['receipt_status'],'at'=>gmdate('c',(int)$r['updated_at']),
            'detail'=>'Installation record · '.str_replace('_',' ',$r['installation_status']).'. Open Connect & Check for current evidence.',
            'url'=>$link(['hardware_owned'=>1,'hardware_unit_id'=>$r['id']])],$rows);
    });
    $group('Diagnostics',static function()use($pdo,$user,$link,$recent):array{
        vp3_hardware_owned_scope_v1($pdo,$user);
        if(!vp3_device_ready_v1($pdo,true))throw new RuntimeException('Device records unavailable.');
        $rows=$recent('SELECT d.name,d.kind,d.state,d.report_at,d.active_unit_id,d.profile FROM vp3_connected_devices_v1 d
          JOIN vp3_hardware_owned_units_v1 u ON u.id=d.active_unit_id AND u.owner_user_id=d.owner_user_id
          WHERE d.owner_user_id=? AND d.owned_unit_id=d.active_unit_id ORDER BY d.updated_at DESC,d.id LIMIT 6');
        require_once __DIR__.'/hardware-device-v1.php';
        $devices=new Vp3DeviceServiceV1($pdo);
        $out=[];
        foreach($rows as $r){
            $detail=str_replace('_',' ',$r['state']).' · '.($r['report_at']?'Last component report shown below.':'No component report.').' Physical operation needs a separate check.';
            if($r['profile']==='manufactured-v5'){
                $current=$devices->forProductDashboard($user,$r['active_unit_id']);
                if(!$current)continue;
                $detail=$current['state'].' · '.implode(' ',vp3_product_specialist_v5($current));
                $r['name']=$current['profile_label'];
            }
            $out[]=['title'=>$r['name'],'status'=>$r['kind']==='simulated'?'simulation':'device','detail'=>$detail,
                'at'=>$r['report_at']?gmdate('c',(int)$r['report_at']):null,
                'url'=>$link(['hardware_owned'=>1,'hardware_unit_id'=>$r['active_unit_id']])];
        }
        return $out;
    });
    $group('SDK & firmware',static function()use($pdo,$user,$link):array{
        vp3_hardware_scope_v1($pdo,$user);$catalog=vp3_hardware_catalog_v1();$rows=[];
        foreach($catalog['kits'] as $kit){
            $profile=$catalog['sdk_profiles'][$kit['sdk_profile']];
            $rows[]=['title'=>$profile['name'],'status'=>$profile['release_status'],
                'detail'=>$profile['version']?'Catalog version '.$profile['version']:'No released installer. Record manual results in your build.',
                'url'=>$link(['hardware_builds'=>1])];
        }
        return $rows;
    });
    $group('Store orders',static function()use($pdo,$user,$link,$recent):array{
        vp3_hardware_store_scope_v1($pdo,$user);
        $rows=$recent('SELECT id,kind,payment_status,fulfillment_status,updated_at FROM vp3_hardware_store_orders_v1
          WHERE owner_user_id=? AND '.vp3_store_history_filter_v1($pdo).' ORDER BY updated_at DESC,id LIMIT 6');
        return array_map(static fn($r)=>['title'=>ucfirst($r['kind']).' '.substr($r['id'],0,8),
            'detail'=>str_replace('_',' ',$r['fulfillment_status']),'status'=>$r['payment_status'],'at'=>gmdate('c',(int)$r['updated_at']),
            'url'=>$link(['hardware_store'=>1,'hardware_order_id'=>$r['id']])],$rows);
    });
    if(vp3_hardware_store_is_admin_v1($user)){
        $group('Store readiness',static function()use($pdo,$user,$link):array{
            vp3_hardware_store_scope_v1($pdo,$user,true);
            $issues=vp3_store_open_deliveries_v1($pdo);
            $settings=vp3_hardware_store_settings_v1($pdo);
            return [['title'=>'Run Store Readiness Test','detail'=>(empty($settings['public_shop'])?'Public shop closed':'Public shop open')
                .' · '.$issues['count'].' unresolved delivery reports','at'=>gmdate('c'),
                'url'=>$link(['hardware_store'=>1,'hardware_store_tab'=>'catalog','hardware_readiness'=>1])]];
        });
        $group('Production and sales',static function()use($pdo,$user,$link):array{
            $rows=array_slice(vp3_dispatch_insights_v4($pdo,$user),0,6);
            return array_map(static fn($r)=>['title'=>$r['title'],'at'=>gmdate('c',$r['updated']),
                'detail'=>$r['free'].' available · '.$r['sold'].' shipped · '.($r['actions'][0]??($r['margin']===null?'Review production':$r['margin'].'% estimated margin')),
                'url'=>$link(['hardware_store'=>1,'hardware_store_tab'=>'catalog','hardware_insights'=>1])],$rows);
        });
    }
    $group('Prototype Lab',static function()use($pdo,$user,$link,$recent):array{
        vp3_hardware_scope_v1($pdo,$user);
        if(!vp3_lab_ready_v1($pdo))throw new RuntimeException('Prototype Lab needs Database Upgrade.');
        $args=['hardware_builds'=>1,'hardware_lab'=>1];
        $items=[['title'=>'New prototype','detail'=>'Design and test a private virtual prototype.','url'=>$link($args)]];
        foreach($recent('SELECT id,name,revision,updated_at FROM vp3_hardware_prototypes_v1
            WHERE owner_user_id=? AND archived=0 ORDER BY updated_at DESC,id LIMIT 5') as $r){
            $items[]=['title'=>$r['name'],'detail'=>'Prototype · Revision '.$r['revision'],'at'=>gmdate('c',(int)$r['updated_at']),
                'url'=>$link($args+['hardware_prototype_id'=>$r['id']])];
        }
        return $items;
    });
    return $groups;
}

/** One latest actionable record per category. Keep procurement, addresses and free-form notes private. */
function vp3_hardware_attention_v1(PDO $pdo,array $user,array $seen=[]):?array
{
    $uid=(int)$user['id'];
    if(!vp3_hardware_builds_enabled_v1()||!vp3_hardware_owned_ready_v1($pdo))return null;
    vp3_hardware_owned_scope_v1($pdo,$user);
    $q=$pdo->prepare("SELECT e.event_sequence,e.detail_json,u.id,u.name FROM vp3_hardware_owned_events_v1 e
      JOIN vp3_hardware_owned_units_v1 u ON u.id=e.unit_id AND u.owner_user_id=e.owner_user_id
      WHERE e.owner_user_id=? AND e.event_type='bench_report' AND e.event_sequence>? AND u.installation_status<>'retired'
      AND e.created_at>=? ORDER BY e.event_sequence DESC LIMIT 100");
    $q->execute([$uid,(int)($seen['bench']??0),time()-604800]);
    // A successful display test must not hide a separate audio failure on the same unit.
    $latest=[];
    foreach($q->fetchAll(PDO::FETCH_ASSOC) as $event){
        $test=json_decode($event['detail_json'],true,8);
        if(!in_array($test['test']??null,['audio','display','power','camera','reconnect'],true))continue;
        $key=$event['id'].':'.$test['test'];
        if(isset($latest[$key]))continue;
        $latest[$key]=true;
        if(($test['result']??'')!=='failed')continue;
        return ['kind'=>'bench','sequence'=>(int)$event['event_sequence'],'id'=>$event['id'],
            'text'=>'Hardware · You reported a failed '.$test['test'].' check on unit '.substr($event['id'],0,8).'. Open My hardware → Connect & Check to review the latest device readings and record a retest.'];
    }
    if(function_exists('setting')&&(string)setting('vp3_hardware_store_enabled_v1','1')!=='1')return null;
    $live=vp3_hardware_store_scope_v1($pdo,$user);
    $item=vp3_store_attention_v6($pdo,$uid,$seen);
    if($item||!vp3_hardware_store_is_admin_v1($live))return $item;
    require_once __DIR__.'/hardware-store-report-v7.php';
    return vp3_store_signal_v7($pdo,$live);
}

/** Called by the existing private initiative worker only when higher-priority work has drained. */
function vp3_hardware_pending_v1(PDO $pdo,array $user,array $policy):bool
{
    if($pdo->inTransaction()||empty($policy['enabled'])||!table_exists('agent_personal_settings_v1')
        ||!table_exists('vp3_hardware_owned_events_v1')||!vp3_specialist_runtime_access_v1($pdo,$user,'hardware',true)['allowed'])return false;
    require_once __DIR__.'/agent-customization-v1.php';
    require_once __DIR__.'/main-feed-v1.php';
    $owner=(int)$user['id'];$aid=vp3_initiative_binding_agent_v1($policy);$cid=(int)$policy['conversation_id'];
    $prior=vp3_personal_setting_read_v1($pdo,$owner,$aid,'hardware','notices');
    if(!vp3_hardware_attention_v1($pdo,$user,$prior['body']))return false;
    return vp3_initiative_followthrough_transaction_v1($pdo,static function()use($pdo,$user,$policy,$owner,$aid,$cid){
        vp3_initiative_owner_lock_v1($pdo,$user);
        if(vp3_initiative_policy_v1($user,$aid)!==$policy||
            !vp3_specialist_runtime_access_v1($pdo,$user,'hardware',true)['allowed']||
            vp3_initiative_report_gate_v1($pdo,$user,$cid,$aid)!=='ready')return false;
        $feed=vp3_main_feed_v1($pdo,$owner);
        if(!$feed||$feed['conversation_id']!==$cid||$feed['agent_id']!==$aid||
            !vp3_agent_chat_conversation_v380($pdo,$cid,$owner,$aid?['id'=>$aid]:null,true))return false;
        $saved=vp3_personal_setting_read_v1($pdo,$owner,$aid,'hardware','notices',true);
        $seen=$saved['body']+['bench'=>0,'offer'=>0];
        if(count($seen)!==2||!($item=vp3_hardware_attention_v1($pdo,$user,$seen)))return false;
        $context=['source'=>'hardware_specialist_v1','specialist'=>'hardware','hardware_record'=>['kind'=>$item['kind'],'id'=>$item['id']]];
        $pdo->prepare("INSERT INTO chat_messages(conversation_id,user_id,role,message,context_json,created_at)
            VALUES (?,NULL,'assistant',?,?,CURRENT_TIMESTAMP)")->execute([$cid,$item['text'],json_encode($context,JSON_THROW_ON_ERROR)]);
        $pdo->prepare('UPDATE chat_conversations SET updated_at=CURRENT_TIMESTAMP WHERE id=? AND user_id=?')->execute([$cid,$owner]);
        if($item['kind']==='business'){
            vp3_store_signal_record_v7($pdo,$owner,$item);
            return true;
        }
        $delivery=vp3_store_phone_notice_v6($pdo,$owner,$item);
        $pdo->prepare('INSERT INTO vp3_hardware_notices_v6(owner_user_id,source_kind,source_seq,phone_result,created_at) VALUES(?,?,?,?,?)')
            ->execute([$owner,$item['kind'],$item['sequence'],$delivery,time()]);
        if($item['kind']==='bench')$seen['bench']=$item['sequence'];
        vp3_personal_setting_store_v1($pdo,$owner,$aid,'hardware','notices',$saved['revision'],$seen);
        return true;
    });
}
