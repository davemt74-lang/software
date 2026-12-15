<?php
declare(strict_types=1);
require_once __DIR__.'/hardware-builds-cost-v2.php';

/** Only canonical public product paths are sent. No session, search term or private build field leaves VP3. */
function vp3_supplier_url_v3(mixed $input):string
{
    $raw=vp3_hardware_store_url_v2($input,true);
    $parts=parse_url($raw);
    $host=strtolower($parts['host']??'');
    $path=$parts['path']??'';
    $pattern=match($host){
        'www.digikey.com'=>'~^/en/products/detail/[\w.-]+/[\w.+-]+/[0-9]+/?$~iD',
        'www.mouser.com'=>'~^/(?:en/)?ProductDetail/[\w.-]+/[\w.+-]+/?$~iD',
        'www.adafruit.com'=>'~^/product/[0-9]+/?$~D',
        'voltaicsystems.com'=>'~^/v[0-9]+/?$~iD',
        default=>null
    };
    if(!$pattern||isset($parts['port'])||!preg_match($pattern,$path)||str_contains($path,'..'))
        throw new InvalidArgumentException('Use a direct DigiKey, Mouser, Adafruit or Voltaic V-series product link. Other suppliers can be entered manually.');
    return 'https://'.$host.$path;
}

function vp3_supplier_type_v3(array $item,string $type):bool
{
    foreach((array)($item['@type']??[]) as $t)if(is_string($t)&&in_array($t,[$type,'https://schema.org/'.$type,'http://schema.org/'.$type],true))return true;
    return false;
}

/** Extract structured offers only. Page prose is never treated as a price or an instruction. */
function vp3_supplier_parse_v3(string $html,string $url,string $today):array
{
    if(!class_exists('DOMDocument')||trim($html)===''||strlen($html)>512000)return [];
    $doc=new DOMDocument();
    if(!@$doc->loadHTML('<?xml encoding="UTF-8">'.$html,LIBXML_NONET|LIBXML_NOERROR|LIBXML_NOWARNING))return [];
    $results=[];
    foreach($doc->getElementsByTagName('script') as $node){
        if(strtolower(trim(explode(';',$node->getAttribute('type'))[0]))!=='application/ld+json')continue;
        $json=json_decode($node->textContent,true,20);
        if(!is_array($json))continue;
        $products=array_is_list($json)?$json:[$json];
        if(is_array($json['@graph']??null))$products=array_merge($products,$json['@graph']);
        foreach($products as $product){
            if(!is_array($product)||!vp3_supplier_type_v3($product,'Product')||!is_array($product['offers']??null))continue;
            $items=$product['offers'];
            foreach(array_is_list($items)?$items:[$items] as $offer){
                if(!is_array($offer)||!vp3_supplier_type_v3($offer,'Offer')||($offer['priceCurrency']??'')!=='USD')continue;
                $price=$offer['price']??null;
                if(!is_scalar($price)||is_bool($price)||!preg_match('/^(\d{1,6})(?:\.(\d{1,2})0*)?$/D',(string)$price,$m))continue;
                $cents=(int)$m[1]*100+(int)str_pad($m[2]??'',2,'0');
                if($cents<1)continue;
                try{
                    if(isset($offer['priceValidUntil'])&&vp3_cost_date_v2($offer['priceValidUntil'])<vp3_cost_date_v2($today))continue;
                    $title=vp3_hardware_text_v1($product['name']??'',180,true);
                    $sku=vp3_hardware_text_v1($offer['sku']??$product['sku']??$product['mpn']??'',80);
                }catch(InvalidArgumentException){continue;}
                $availability=$offer['availability']??'';
                $state=is_string($availability)?basename($availability):'';
                $stock=$offer['inventoryLevel']??null;
                if(is_array($stock))$stock=$stock['value']??null;
                $stock=(is_int($stock)||is_string($stock))&&preg_match('/^\d{1,8}$/D',(string)$stock)?(int)$stock:null;
                if($state!=='InStock')$stock=null;
                $results[]=['name'=>$title,'available'=>$state==='InStock',
                    'quote'=>['supplier'=>parse_url($url,PHP_URL_HOST),'sku'=>$sku,'price'=>$cents,'stock'=>$stock,'date'=>$today,'freight'=>0,'url'=>$url]];
                if(count($results)===8)return $results;
            }
        }
    }
    return $results;
}

function vp3_supplier_lookup_v3(PDO $pdo,array $user,array $input,?callable $fetch=null):array
{
    vp3_hardware_fields_v1($input,['owner_id','action','id','expected_revision','key','url']);
    $id=vp3_hardware_id_v1($input['id']??null);
    $url=vp3_supplier_url_v3($input['url']??null);
    $owner=(int)$user['id'];
    $verify=static function()use($pdo,$owner,$id,$input){
        $row=vp3_hardware_row_v1($pdo,$owner,$id);
        if((int)$row['revision']!==($input['expected_revision']??null)||$row['archived'])throw new RuntimeException('Reopen the latest active build.',409);
        [$parts]=vp3_cost_components_v2(vp3_hardware_view_v1($pdo,$row));
        $key=$input['key']??null;
        if(!is_string($key)||!isset($parts[$key])||$parts[$key]['included'])throw new InvalidArgumentException('Select a separately purchased component.');
    };
    vp3_hardware_atomic_v1($pdo,$user,static function()use($pdo,$owner,$verify){
        $verify();
        $q=$pdo->prepare('SELECT * FROM vp3_hardware_supplier_limits_v3 WHERE owner_user_id=?'.vp3_hardware_store_lock_v1($pdo));
        $q->execute([$owner]);$r=$q->fetch(PDO::FETCH_ASSOC);$now=time();
        if(!$r)$pdo->prepare('INSERT INTO vp3_hardware_supplier_limits_v3(owner_user_id,window_start,used_count) VALUES(?,?,1)')->execute([$owner,$now]);
        else{
            $reset=$now-(int)$r['window_start']>=3600;
            if(!$reset&&(int)$r['used_count']>=60)throw new RuntimeException('Hourly product lookup limit reached. Enter a dated quote or retry later.',429);
            $pdo->prepare('UPDATE vp3_hardware_supplier_limits_v3 SET window_start=?,used_count=? WHERE owner_user_id=?')
                ->execute([$reset?$now:$r['window_start'],$reset?1:1+(int)$r['used_count'],$owner]);
        }
    });
    // Never hold an inventory or account lock during the network call.
    try{
        if(!$fetch){
            require_once __DIR__.'/cloud-mission-web-v1.php';
            if(!cloud_mission_web_ready_v1())throw new RuntimeException('Unavailable');
            $fetch=static fn($url)=>cloud_mission_web_request_v1($url,[parse_url($url,PHP_URL_HOST)],static function(){},null,6);
        }
        $page=$fetch($url);
        if(($page['status']??0)!==200||!preg_match('~^(?:text/html|application/xhtml\+xml)(?:;|$)~i',$page['content_type']??''))throw new RuntimeException('Unsupported page');
        $offers=vp3_supplier_parse_v3($page['body'],$url,gmdate('Y-m-d'));
    }catch(Throwable){
        throw new RuntimeException('The supplier page could not be read. Open the source and enter a dated quote manually.',503);
    }
    vp3_hardware_scope_v1($pdo,$user);$verify();
    return ['offers'=>$offers,'source'=>$url];
}
