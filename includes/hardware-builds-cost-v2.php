<?php
declare(strict_types=1);
require_once __DIR__.'/hardware-store-v1.php';

/** Derive every required line from a saved configuration. Never accept client BOM identities as authority. */
function vp3_cost_components_v2(array $build):array
{
    $d=$build['draft']; $c=$d['configuration']; $catalog=vp3_hardware_catalog_v1();
    $assets=vp3_hardware_store_seed_data_v2();
    $ids=array_column($assets['components'],'id','seed_key');
    $parts=[]; $checks=[];
    $add=static function(string $key,string $name,?string $ref,int $qty=1,?string $included=null)use(&$parts,$ids){
        $parts[$key]=['key'=>$key,'name'=>$name,'product_id'=>$ref?($ids['component:'.$ref]??null):null,
            'minimum'=>$qty,'included'=>$included];
    };
    $check=static function(string $code,string $text,string $severity='review')use(&$checks){
        $checks[]=['code'=>$code,'severity'=>$severity,'text'=>$text];
    };
    $custom=$c['board']==='custom'; $screen=$c['board']==='s31'; $pack=$c['battery']==='v25';
    $board=$catalog['boards'][$c['board']]; $battery=$catalog['batteries'][$c['battery']];
    $add('board',$custom?$c['custom_name']:$board['name'],$custom?null:$board['id']);
    $add('battery',$battery['name'],$battery['id']);
    if($pack)$add('pack-cable','Battery charging cable','voltaic.v25.included-charge-cable',1,'battery');
    if($c['speaker'])$add('speaker',$catalog['speaker']['name'],$catalog['speaker']['id']);
    if($screen){
        $add('lcd','Supplied display'.($c['lcd']?'':' · unused'),'espressif.lcd-sub3',1,'board');
        $add('camera','Fitted camera'.($c['camera']?'':' · unused'),'espressif.s31-korvo-1.1_1.camera',1,'board');
        if(!$c['camera'])$check('fitted_camera','This board ships with a camera. Deselecting it does not remove the physical camera. Review a camera-free alternative.');
        if(!$c['lcd'])$check('display','The package includes a display even when the design leaves it unused.');
    }
    if($custom){
        $add('interface','Board interface and power accessories',null);
        $check('custom_board','No reviewed board profile. Confirm interface, power, mounting and drivers before choosing parts.','block');
    }else{
        $add('data',$screen?'USB-C data lead':'Micro-B data lead',$screen?'adafruit.4474':'same-sky.cbl-ua-mub-10bp',2);
        $add('supply',$screen?'USB-C power supply':'USB-A power supply',$screen?'raspberry-pi.sc0445':'phihong.psaa05a-050ql6-r');
        if($screen&&!$pack)$check('battery','This battery has no reviewed direct connection for the selected board. Review the pack and power interface.','block');
        if(!$screen&&$pack)$check('alternate_pack','Nonstandard power pack. Verify cable compatibility and operating limits.');
    }
    if($c['speaker']&&$screen)$check('audio','Confirm the speaker connector and cable against the specific board revision.');
    if(!$c['speaker']&&!$c['lcd']&&!$c['camera']&&!$c['custom_components'])$check('io','No output or sensor is selected. Confirm the intended interface.');
    foreach($c['custom_components'] as $p){
        $add('part-'.$p['id'],$p['name'],null);
        $missing=[];
        if($p['connector']==='')$missing[]='interface';
        if(in_array(null,[$p['width_mm'],$p['depth_mm'],$p['height_mm']],true))$missing[]='dimensions';
        if($p['sdk_change_required'])$missing[]='driver and SDK support';
        $check('part-'.$p['id'],$p['name'].' · Review '.($missing?implode(', ',$missing):'fit and interface compatibility').'.');
    }
    if($d['service_mode']==='custom_sdk'||$d['custom_sdk_request']!=='')$check('sdk_work','Include SDK development and acceptance testing in the estimate.');
    if($d['homeserver_required'])$check('bridge','Confirm the required HomeServer integration before quoting setup.');
    if(!($build['sdk']['latest_version']??null))$check('sdk_release','No released SDK is listed for this configuration. Confirm software readiness separately.');
    $check('bench','Confirm board revision, fit, power limits and physical operation on the actual unit.','manual');
    // Changed fit, part identity or connector must invalidate any prior quote.
    if($custom)$parts['board']['spec']=[$c['custom_width_mm'],$c['custom_depth_mm']];
    foreach($c['custom_components'] as $p)$parts['part-'.$p['id']]['spec']=$p;
    return [$parts,$checks];
}

function vp3_cost_identity_v2(array $part):string
{
    return hash('sha256',vp3_hardware_store_json_v1($part));
}

function vp3_cost_date_v2(mixed $v):int
{
    if(!is_string($v)||!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D',$v,$m)||!checkdate((int)$m[2],(int)$m[3],(int)$m[1]))
        throw new InvalidArgumentException('Enter a valid date for the quote.');
    return (int)strtotime($v.' UTC');
}

/** Private buyer quotes are never mixed into the admin supplier catalog or product listing. */
function vp3_cost_inputs_v2(array $raw,array $parts):array
{
    $limits=['units'=>[1,10000,1],'budget'=>[0,99999999,0],'retail'=>[0,99999999,0],
        'minutes'=>[0,10080,0],'hourly'=>[0,9999999,0],'packaging'=>[0,9999999,0],
        'shipping'=>[0,9999999,0],'setup'=>[0,99999999,0],'fee_bps'=>[0,9900,0],
        'fixed_fee'=>[0,9999999,0],'margin_bps'=>[0,9900,3000]];
    vp3_hardware_fields_v1($raw,[...array_keys($limits),'lines']);
    $out=[];
    foreach($limits as $key=>[$min,$max,$default])
        $out[$key]=vp3_hardware_store_int_v1($raw[$key]??$default,$min,$max,$key);
    if($out['fee_bps']+$out['margin_bps']>=10000)throw new InvalidArgumentException('Processing and target margin together must be below 100%.');
    $lines=$raw['lines']??[];
    if(!is_array($lines))throw new InvalidArgumentException('Review the quote lines.');
    vp3_hardware_fields_v1($lines,array_keys($parts)); $out['lines']=[];
    foreach($parts as $key=>$part){
        $line=$lines[$key]??[];
        if(!is_array($line))throw new InvalidArgumentException('Review each part.');
        vp3_hardware_fields_v1($line,['quantity','source','quotes']);
        $qty=vp3_hardware_store_int_v1($line['quantity']??$part['minimum'],$part['minimum'],$part['included']?$part['minimum']:1000,'part quantity');
        $source=vp3_hardware_text_v1($line['source']??'auto',80,true);
        if(!preg_match('/^(?:auto|store|catalog-[a-f0-9]{24}|quote-[0-3])$/D',$source))throw new InvalidArgumentException('Choose a valid source.');
        $offers=$line['quotes']??[];
        if(!is_array($offers)||!array_is_list($offers)||count($offers)>4||($part['included']&&($offers||$source!=='auto')))
            throw new InvalidArgumentException('Use up to four quotes per separately purchased component.');
        $quotes=[];
        foreach($offers as $offer){
            if(!is_array($offer))throw new InvalidArgumentException('Review the quote.');
            vp3_hardware_fields_v1($offer,['supplier','sku','url','price','stock','date','freight']);
            if(vp3_cost_date_v2($offer['date']??null)>time())throw new InvalidArgumentException('A quote cannot be dated in the future.');
            $quotes[]=['supplier'=>vp3_hardware_text_v1($offer['supplier']??null,100,true),
                'sku'=>vp3_hardware_text_v1($offer['sku']??'',80),'url'=>vp3_hardware_store_url_v2($offer['url']??''),
                'price'=>vp3_hardware_store_int_v1($offer['price']??null,1,99999999,'unit price'),
                'stock'=>isset($offer['stock'])?vp3_hardware_store_int_v1($offer['stock'],0,100000000,'available units'):null,
                'freight'=>vp3_hardware_store_int_v1($offer['freight']??0,0,99999999,'inbound freight'),'date'=>$offer['date']];
        }
        if(str_starts_with($source,'quote-')&&!isset($quotes[(int)substr($source,6)]))throw new InvalidArgumentException('The chosen quote no longer exists.');
        $out['lines'][$key]=['quantity'=>$qty,'source'=>$source,'quotes'=>$quotes];
    }
    if(strlen(vp3_hardware_store_json_v1($out))>48000)throw new InvalidArgumentException('Shorten the supplier details before saving.');
    return $out;
}

/** Compare complete lots. An offer marked stale or unconfirmed remains visible for research. */
function vp3_cost_offers_v2(?array $row,array $line,int $count,bool $admin,string $today):array
{
    $offers=[];
    if($row&&$row['kind']==='accessory'&&$row['status']!=='archived'){
        $details=vp3_hardware_store_details_view_v2($row,$admin);
        if($row['status']==='published'){
            $stock=$row['stock_on_hand']===null?null:max(0,(int)$row['stock_on_hand']-(int)$row['stock_reserved']);
            $offers[]=['key'=>'store','supplier'=>'VP3 Store','sku'=>$row['sku'],'url'=>'',
                'price'=>$row['price_cents']===null?null:(int)$row['price_cents'],'stock'=>$stock,'freight'=>0,
                'date'=>gmdate('Y-m-d',(int)$row['updated_at']),'status'=>($row['ready']&&$row['availability']==='in_stock')?'in_stock':'quote',
                'evidence'=>'store','revision'=>(int)$row['revision']];
        }
        if($admin)foreach($details['supplier_offers']??[] as $item){
            $key='catalog-'.substr(hash('sha256',vp3_hardware_store_json_v1($item)),0,24);
            $offers[$key]=['key'=>$key,'supplier'=>$item['supplier'],'sku'=>$item['sku'],'url'=>$item['url'],
                'price'=>$item['unit_price_cents'],'stock'=>$item['stock_quantity'],'freight'=>0,'date'=>$item['checked_at'],
                'status'=>$item['availability'],'evidence'=>$item['evidence']];
        }
    }
    foreach($line['quotes'] as $i=>$quote)$offers[]=$quote+['key'=>'quote-'.$i,'status'=>'in_stock','evidence'=>'owner'];
    $todayTs=vp3_cost_date_v2($today);
    foreach($offers as &$o){
        $age=(int)(($todayTs-vp3_cost_date_v2($o['date']))/86400);
        $o['lot']=$o['price']===null?null:$o['price']*$count+$o['freight'];
        $o['reason']=match(true){
            $o['price']===null||$o['price']<=0=>'Price needed',
            $o['status']!=='in_stock'=>str_replace('_',' ',ucfirst($o['status'])),
            $o['stock']!==null&&$o['stock']<$count=>'Short by '.($count-$o['stock']),
            $o['evidence']!=='store'&&($age<0||$age>30)=>'Recheck date',
            !in_array($o['evidence'],['store','page','owner'],true)=>'Verify source',
            $o['stock']===null=>'Confirm stock',
            default=>''
        };
    }
    unset($o);
    usort($offers,static fn($a,$b)=>[(int)($a['reason']!==''),$a['lot']??PHP_INT_MAX,$a['key']]
        <=>[(int)($b['reason']!==''),$b['lot']??PHP_INT_MAX,$b['key']]);
    return $offers;
}

function vp3_cost_ceil_v2(int $amount,int $by):int
{
    return intdiv($amount+$by-1,$by);
}

/** All amounts are integer USD cents. One item per sale, one assembly operation per unit. */
function vp3_cost_totals_v2(array $in,int $parts,int $missing):array
{
    $n=$in['units']; $retail=$in['retail'];
    $assembly=intdiv($in['hourly']*$in['minutes']+30,60);
    $per=$assembly+$in['packaging']+$in['shipping'];
    $batch=$parts+$in['setup']+$n*$per;
    if($batch>999999999999)throw new InvalidArgumentException('Reduce the lot size or prices for this estimate.');
    $unit=vp3_cost_ceil_v2($batch,$n);
    $fee=static fn(int $price):int=>intdiv($price*$in['fee_bps']+5000,10000)+$in['fixed_fee'];
    $priceFor=static function(int $margin)use($in,$fee,$unit):int{
        // Nearest-cent fees can round down by up to 0.4999 cents. Start at
        // the strict lower bound and return the first price that really works.
        $price=vp3_cost_ceil_v2(max(0,($unit+$in['fixed_fee'])*10000-4999),10000-$margin-$in['fee_bps']);
        while(($price-$fee($price)-$unit)*10000<$price*$margin)$price++;
        return $price;
    };
    $profit=$retail&&!$missing?$retail-$fee($retail)-$unit:null;
    return ['parts_batch'=>$parts,'assembly_each'=>$assembly,'known_batch'=>$batch,'missing'=>$missing,
        'unit'=>$missing?null:$unit,'batch'=>$missing?null:$batch,
        'budget_left'=>!$missing&&$in['budget']?$in['budget']-$unit:null,
        'processing_each'=>$retail?$fee($retail):null,'profit'=>$profit,
        'profit_batch'=>$profit===null?null:($retail-$fee($retail))*$n-$batch,
        'margin_bps'=>$profit===null?null:(int)round($profit*10000/$retail),
        'break_even'=>$missing?null:$priceFor(0),'target_price'=>$missing?null:$priceFor($in['margin_bps'])];
}

function vp3_cost_review_v2(PDO $pdo,array $user,array $build,array $raw,bool $lock):array
{
    [$parts,$checks]=vp3_cost_components_v2($build);
    $in=vp3_cost_inputs_v2($raw,$parts);
    $today=gmdate('Y-m-d');
    $available=vp3_hardware_store_ready_v1($pdo)&&(!function_exists('setting')||(string)setting('vp3_hardware_store_enabled_v1','1')==='1');
    $admin=$available&&vp3_hardware_store_is_admin_v1($user);
    $rows=[];
    if($available){
        vp3_hardware_store_scope_v1($pdo,$user);
        $ids=array_values(array_filter(array_column($parts,'product_id')));
        sort($ids,SORT_STRING);
        foreach($ids as $id)$rows[$id]=vp3_hardware_store_product_row_v1($pdo,$id,$lock);
    }
    $subtotal=0;$missing=0;$bom=[];$fingerprint=[];
    foreach($parts as $key=>$part){
        $line=$in['lines'][$key];
        $quantity=$part['included']?$in['lines'][$part['included']]['quantity']:$line['quantity'];
        $count=$quantity*$in['units'];
        $row=$rows[$part['product_id']]??null;
        $offers=$part['included']?[]:vp3_cost_offers_v2($row,$line,$count,$admin,$today);
        $selected=$line['source']==='auto'?($offers[0]??null):(array_column($offers,null,'key')[$line['source']]??null);
        $reason=$part['included']?'':($selected['reason']??($line['source']==='auto'?'Quote needed':'Selected source changed'));
        $cost=$part['included']?0:($reason===''?$selected['lot']:null);
        if($cost===null)$missing++;else $subtotal+=$cost;
        $public=$row&&($row['status']==='published'||$admin);
        $references=$public?vp3_hardware_store_details_view_v2($row,false)['sources']??[]:[];
        unset($part['product_id'],$part['spec']);
        $bom[]=$part+['count'=>$count,'quantity'=>$quantity,'offers'=>$offers,'selected'=>$selected['key']??null,
            'cost'=>$cost,'reason'=>$reason,'references'=>array_slice($references,0,4)];
        $fingerprint[]=[$key,$count,$part['name'],$selected,$reason,$cost];
    }
    $totals=vp3_cost_totals_v2($in,$subtotal,$missing);
    $review=hash('sha256',vp3_hardware_store_json_v1([$build['id'],$build['revision'],$in,$fingerprint,$totals,$checks]));
    return ['inputs'=>$in,'bom'=>$bom,'checks'=>$checks,'totals'=>$totals,'review'=>$review,'today'=>$today,
        'store_enabled'=>$available,'can_create'=>$admin];
}

function vp3_cost_request_v2(PDO $pdo,array $user,array $input):array
{
    if(!vp3_hardware_builds_ready_v1($pdo,true,false))throw new RuntimeException('Run Database Upgrade to enable hardware estimates.',503);
    $action=$input['action'];
    $allowed=['action','id','owner_id','expected_revision'];
    if($action!=='cost_load')$allowed[]='plan_revision';
    if(in_array($action,['cost_review','cost_save'],true))$allowed[]='inputs';
    if($action==='cost_save')$allowed[]='review';
    if($action==='cost_draft')$allowed=[...$allowed,'review','title','description','approved'];
    vp3_hardware_fields_v1($input,$allowed);
    $owner=(int)$user['id'];
    if(($input['owner_id']??null)!==$owner)throw new RuntimeException('Workspace changed. Reopen the build.',403);
    $id=vp3_hardware_id_v1($input['id']??null);
    $expected=vp3_hardware_revision_v1($input['expected_revision']??null);
    $write=in_array($action,['cost_save','cost_draft'],true);
    return vp3_hardware_atomic_v1($pdo,$user,static function($user)use($pdo,$input,$id,$owner,$expected,$action,$write){
        $row=vp3_hardware_row_v1($pdo,$owner,$id,$write);
        if((int)$row['revision']!==$expected||$row['archived'])throw new RuntimeException('The build changed. Reopen the latest active revision.',409);
        $build=vp3_hardware_view_v1($pdo,$row);
        $q=$pdo->prepare('SELECT * FROM vp3_hardware_plans_v2 WHERE build_id=? AND owner_user_id=?'.($write?vp3_hardware_store_lock_v1($pdo):''));
        $q->execute([$id,$owner]);$saved=$q->fetch(PDO::FETCH_ASSOC);
        $version=(int)($saved['revision']??0);
        $current=$saved&&(int)$saved['build_revision']===$expected;
        $prior=$saved?json_decode($saved['assumptions_json'],true,24,JSON_THROW_ON_ERROR):[];
        // Retain quotes only for unchanged items when a build is revised.
        if($saved&&!$current){
            [$parts]=vp3_cost_components_v2($build);
            foreach($prior['lines'] as $key=>$line){
                if(!isset($parts[$key])||($prior['identities'][$key]??'')!==vp3_cost_identity_v2($parts[$key]))unset($prior['lines'][$key]);
            }
        }
        unset($prior['identities']);
        $raw=in_array($action,['cost_review','cost_save'],true)?($input['inputs']??null):$prior;
        if(!is_array($raw))throw new InvalidArgumentException('Enter estimate inputs.');
        $plan=vp3_cost_review_v2($pdo,$user,$build,$raw,$write);
        $matches=$current&&hash_equals($saved['review_hash'],$plan['review']);
        $product=$saved['product_id']??null;
        if($action==='cost_draft')vp3_hardware_store_scope_v1($pdo,$user,true);
        if($action!=='cost_load'&&($input['plan_revision']??null)!==$version){
            if(!($action==='cost_save'&&$matches&&($input['plan_revision']??null)===$version-1))
                throw new RuntimeException('A newer estimate exists. Reload prices to review it.',409);
        }
        if($write&&(!is_string($input['review']??null)||!hash_equals($plan['review'],$input['review'])))
            throw new RuntimeException('Prices or quantities changed. Recalculate before saving.',409);
        if($action==='cost_save'&&!$matches){
            [$parts]=vp3_cost_components_v2($build);
            $snapshot=$plan['inputs']+['identities'=>array_map('vp3_cost_identity_v2',$parts)];
            $params=[$expected,$version+1,vp3_hardware_store_json_v1($snapshot),$plan['review'],time(),$id,$owner];
            if($saved){
                $stmt=$pdo->prepare('UPDATE vp3_hardware_plans_v2 SET build_revision=?,revision=?,assumptions_json=?,review_hash=?,updated_at=? WHERE build_id=? AND owner_user_id=? AND revision=?');
                $stmt->execute([...$params,$version]);
                if($stmt->rowCount()!==1)throw new RuntimeException('Estimate changed. Reload to review it.',409);
            }else{
                $pdo->prepare('INSERT INTO vp3_hardware_plans_v2(build_revision,revision,assumptions_json,review_hash,updated_at,build_id,owner_user_id) VALUES (?,?,?,?,?,?,?)')->execute($params);
            }
            $version++;$matches=$current=true;
        }
        if($action==='cost_save'){
            vp3_version_record_v6($pdo,$row);
            $pdo->prepare('UPDATE vp3_hardware_versions_v6 SET unit_cents=?,lot_size=? WHERE build_id=? AND owner_user_id=? AND revision=?')
                ->execute([$plan['totals']['unit'],$plan['inputs']['units'],$id,$owner,$expected]);
        }
        if($action==='cost_draft'){
            if(($input['approved']??null)!==true)throw new InvalidArgumentException('Approve the displayed product details before creating a draft.');
            if(!$matches||$plan['totals']['missing']||!$plan['inputs']['retail'])throw new RuntimeException('Save an up-to-date, fully priced estimate and a retail price first.',409);
            if(in_array('block',array_column($plan['checks'],'severity'),true))throw new RuntimeException('Resolve blocking compatibility issues first.',409);
            if(!$product){
                $product=vp3_hardware_store_uuid_v1();
                $bom=array_map(static fn($p)=>['name'=>$p['name'],'quantity'=>$p['quantity']],$plan['bom']);
                // Only the reviewed retail fields and component names/counts enter the catalog.
                vp3_hardware_store_product_save_v1($pdo,$user,['expected_revision'=>0,'product'=>[
                    'id'=>$product,'sku'=>'VP3-BUILD-'.strtoupper(substr($product,0,8)),'kind'=>'manufactured',
                    'title'=>vp3_hardware_text_v1($input['title']??null,160,true),
                    'description'=>vp3_hardware_text_v1($input['description']??null,2000,true),
                    'hardware_revision'=>'Build revision '.$expected,'status'=>'draft','ready'=>false,'availability'=>'quote',
                    'price_cents'=>$plan['inputs']['retail'],'stock_on_hand'=>null,'bom'=>$bom
                ]]);
                $link=$pdo->prepare('UPDATE vp3_hardware_plans_v2 SET product_id=? WHERE build_id=? AND owner_user_id=? AND revision=? AND product_id IS NULL');
                $link->execute([$product,$id,$owner,$version]);
                if($link->rowCount()!==1)throw new RuntimeException('Draft already created. Reload to review it.',409);
            }
        }
        return $plan+['revision'=>$version,'matches'=>$matches,'previous_build'=>$saved&&!$current?(int)$saved['build_revision']:null,
            'product_id'=>$plan['can_create']?$product:null];
    });
}
