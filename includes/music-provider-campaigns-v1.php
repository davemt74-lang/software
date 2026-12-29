<?php
declare(strict_types=1);

/** Dedicated USD cents approved by the operator. No shopper balance, vendor charge or payout. */
function music_provider_campaign_schema_statements(string $driver): array
{
    $tail=$driver==='mysql'?' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin':'';
    return [
        "CREATE TABLE IF NOT EXISTS music_film_grants_v1 (
            grant_id CHAR(32) PRIMARY KEY, funding_ref CHAR(64) NOT NULL UNIQUE,
            site_id CHAR(36) NOT NULL, site_revision INTEGER NOT NULL, workspace_id BIGINT NOT NULL,
            partner_id CHAR(32) NOT NULL, creative_revision CHAR(32) NOT NULL,
            cap_cents BIGINT NOT NULL, quote_cents INTEGER NOT NULL, price_cents INTEGER NOT NULL,
            held_cents BIGINT NOT NULL DEFAULT 0, settled_cents BIGINT NOT NULL DEFAULT 0,
            active INTEGER NOT NULL DEFAULT 1, expires_at BIGINT NOT NULL, created_at BIGINT NOT NULL
        )$tail",
        "CREATE TABLE IF NOT EXISTS music_film_receipts_v1 (
            site_id CHAR(36) NOT NULL, opportunity CHAR(32) NOT NULL, grant_id CHAR(32) NOT NULL,
            state VARCHAR(16) NOT NULL, quote_cents INTEGER NOT NULL, charged_cents INTEGER NOT NULL DEFAULT 0,
            vendor_credits INTEGER NOT NULL DEFAULT 0, tokens INTEGER NOT NULL DEFAULT 0,
            created_at BIGINT NOT NULL, updated_at BIGINT NOT NULL,
            PRIMARY KEY(site_id,opportunity)
        )$tail"
    ];
}

function music_film_id(mixed $id): string
{
    if(!is_string($id)||!preg_match('/^[0-9a-f]{32}$/D',$id))music_provider_v1_error('invalid_request',422,'Check the placement reference.');
    return $id;
}

function music_film_amount(mixed $value,int $minimum=0): int
{
    if(!is_int($value)||$value<$minimum||$value>100000000)music_provider_v1_error('invalid_request',422,'Check the allocation.');
    return $value;
}

/** Trusted operator CLI only. An allocation cannot be issued with a music credential. */
function music_film_grant(PDO $db,array $args): string
{
    if(PHP_SAPI!=='cli'||($args['approved']??null)!==true||!is_string($args['funding']??null)||
        !preg_match('/^[a-zA-Z0-9._:-]{8,120}$/D',$args['funding']))throw new InvalidArgumentException('Verify external funding.');
    $price=music_film_amount($args['price']??null,1);
    $quote=music_film_amount($args['quote']??null,$price);
    $cap=music_film_amount($args['cap']??null,$quote);
    $expires=$args['expires']??0;
    $site=music_provider_v1_authorize_site($db,music_provider_v1_uuid($args['site']??''),music_provider_v1_now());
    music_connect_v2_require_domain($site);
    if(!is_int($expires)||$expires<=time()||($args['workspace']??null)!==(int)$site['workspace_id']||
        ($args['origin']??null)!==$site['origin']||($args['environment']??null)!==$site['environment']||$site['environment']!=='production')
        throw new InvalidArgumentException('Verify the active production site, workspace and expiry.');
    $id=bin2hex(random_bytes(16));
    $db->prepare('INSERT INTO music_film_grants_v1
        (grant_id,funding_ref,site_id,site_revision,workspace_id,partner_id,creative_revision,cap_cents,quote_cents,price_cents,expires_at,created_at)
        VALUES(?,?,?,?,?,?,?,?,?,?,?,?)')->execute([$id,hash('sha256',$args['funding']),$site['site_id'],$site['revision'],$site['workspace_id'],
        music_film_id($args['partner']??null),music_film_id($args['revision']??null),$cap,$quote,$price,$expires,time()]);
    return $id;
}

function music_film_rehearse(string $case): array
{
    $states=['ready'=>'settled','replay'=>'settled','partial'=>'released','rejected'=>'released','paused'=>'denied',
        'review'=>'review','late'=>'settled','skip'=>'settled','exhausted'=>'denied'];
    if(!isset($states[$case]))music_provider_v1_error('invalid_request',422,'Choose a rehearsal.');
    $state=$states[$case];
    $charged=$state==='settled'?95:0;
    $held=$state==='review'?120:0;
    $released=$state==='denied'?0:120-$held-$charged;
    return ['state'=>$state,'held'=>$held,'charged'=>$charged,'released'=>$released,'credits'=>$charged?27:0,
        'tokens'=>$charged||$case==='partial'?850:0,'vouchers'=>$charged&&!in_array($case,['skip','late'],true)?1:0,'redeemed'=>$case==='replay'?1:0];
}

/** The same site/grant/opportunity can consume one quote only, including after ambiguous responses. */
function music_provider_campaign_action(PDO $pdo,string $token,array $input): array
{
    $action=$input['action']??null;
    $extra=match($action){
        'campaign.rehearse'=>['case'],'campaign.status'=>['grant','partner','revision'],
        'campaign.hold'=>['grant','partner','revision','opportunity'],
        'campaign.resolve'=>['grant','partner','revision','opportunity','outcome','credits','tokens'],
        default=>music_provider_v1_error('unsupported_action',422,'Choose a campaign action.')
    };
    if(array_diff(array_keys($input),array_merge(['protocol','action','site_id','installation_id','origin'],$extra)))
        music_provider_v1_error('invalid_request',422,'Unexpected placement fields.');
    return music_provider_v1_atomic($pdo,static function()use($pdo,$token,$input,$action){
        $site=music_provider_v1_authorize_site($pdo,music_provider_v1_uuid($input['site_id']??''),music_provider_v1_now(),true);
        $installation=music_provider_v1_installation($pdo)['installation_id'];
        if(!hash_equals($site['token_hash'],hash('sha256',$token))||$installation!==($input['installation_id']??null)||$site['origin']!==($input['origin']??null))
            music_provider_v1_error('invalid_credential',401,'Check this site.');
        music_connect_v2_require_domain($site);
        $out=['ok'=>true,'site'=>music_provider_v1_site_projection($site),'installation_id'=>$installation];
        if($action==='campaign.rehearse')return $out+['rehearsal'=>music_film_rehearse(is_string($input['case']??null)?$input['case']:'')];
        $grant=music_film_id($input['grant']??null);
        $lock=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':'';
        $q=$pdo->prepare('SELECT * FROM music_film_grants_v1 WHERE grant_id=? AND site_id=? AND site_revision=? AND workspace_id=? AND partner_id=? AND creative_revision=?'.$lock);
        $q->execute([$grant,$site['site_id'],$site['revision'],$site['workspace_id'],music_film_id($input['partner']??null),music_film_id($input['revision']??null)]);
        $g=$q->fetch(PDO::FETCH_ASSOC);
        if(!$g)music_provider_v1_error('placement_unavailable',403,'Check the original placement approval.');
        $running=$g['active']&&(int)$g['expires_at']>time();
        $remaining=(int)$g['cap_cents']-$g['held_cents']-$g['settled_cents'];
        if($action==='campaign.status')return $out+['funding'=>['grant'=>$grant,'active'=>$running,'quote'=>(int)$g['quote_cents'],
            'price'=>(int)$g['price_cents'],'cap'=>(int)$g['cap_cents'],'held'=>(int)$g['held_cents'],'charged'=>(int)$g['settled_cents'],'remaining'=>$remaining]];
        $job=music_film_id($input['opportunity']??null);
        $get=$pdo->prepare('SELECT * FROM music_film_receipts_v1 WHERE site_id=? AND opportunity=?'.$lock);
        $ref=[$site['site_id'],$job];$get->execute($ref);$prior=$get->fetch(PDO::FETCH_ASSOC);$get->closeCursor();
        if($prior&&$prior['grant_id']!==$grant)music_provider_v1_error('placement_conflict',409,'Original placement changed.');
        $quote=(int)$g['quote_cents'];$now=time();
        if($action==='campaign.hold'){
            if(!$running||($prior&&$prior['state']!=='held')||(!$prior&&$remaining<$quote))
                music_provider_v1_error('placement_unavailable',409,'This allocation is unavailable.');
            if(!$prior){
                $pdo->prepare('UPDATE music_film_grants_v1 SET held_cents=held_cents+? WHERE grant_id=?')->execute([$quote,$grant]);
                $pdo->prepare("INSERT INTO music_film_receipts_v1(site_id,opportunity,grant_id,state,quote_cents,created_at,updated_at)
                    VALUES(?,?,?,'held',?,?,?)")->execute([...$ref,$grant,$quote,$now,$now]);
            }
        }else{
            $state=match($input['outcome']??null){'ready'=>'settled','rejected'=>'released','review'=>'review',
                default=>music_provider_v1_error('invalid_request',422,'Check the outcome.')};
            $credits=music_film_amount($input['credits']??null);$tokens=music_film_amount($input['tokens']??null);
            if(!$prior||($prior['state']!=='held'&&($prior['state']!==$state||(int)$prior['vendor_credits']!==$credits||(int)$prior['tokens']!==$tokens)))
                music_provider_v1_error('placement_conflict',409,'Review the original receipt.');
            if($prior['state']==='held'){
                $charged=$state==='settled'?(int)$g['price_cents']:0;
                if($state!=='review')$pdo->prepare('UPDATE music_film_grants_v1 SET held_cents=held_cents-?,settled_cents=settled_cents+? WHERE grant_id=?')
                    ->execute([$quote,$charged,$grant]);
                $pdo->prepare('UPDATE music_film_receipts_v1 SET state=?,charged_cents=?,vendor_credits=?,tokens=?,updated_at=? WHERE site_id=? AND opportunity=?')
                    ->execute([$state,$charged,$credits,$tokens,$now,...$ref]);
            }
        }
        $get->execute($ref);$r=$get->fetch(PDO::FETCH_ASSOC);
        return $out+['receipt'=>['grant'=>$grant,'opportunity'=>$job,'state'=>$r['state'],'quote'=>$quote,'charged'=>(int)$r['charged_cents']]];
    });
}
