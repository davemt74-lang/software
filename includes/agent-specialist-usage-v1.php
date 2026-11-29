<?php
declare(strict_types=1);

require_once __DIR__.'/agent-specialist-catalog-v1.php';
require_once __DIR__.'/ai-usage-report-v1.php';
require_once __DIR__.'/subscription-access.php';
require_once __DIR__.'/subscription-quota.php';

/** Reporting options never select an owner, a credential, or an execution role. */
function vp3_specialist_usage_options_v1(array $input): array
{
    $period=$input['period']??'subscription';
    $period=is_string($period)?substr($period,0,40):'invalid';
    $specialist=$input['specialist']??'all';
    if(!is_string($specialist)||!in_array($specialist,['all','unattributed',...array_keys(vp3_specialist_catalog_v1())],true)){
        throw new InvalidArgumentException('Choose an available specialist.');
    }
    $integer=static function(mixed $value,int $default,int $maximum):int{
        $number=is_int($value)||is_string($value)?filter_var($value,FILTER_VALIDATE_INT):false;
        return $number===false?$default:max(1,min($maximum,(int)$number));
    };
    return ['period'=>$period,'specialist'=>$specialist,
        'page'=>$integer($input['page']??1,1,1000000),'per_page'=>$integer($input['per_page']??10,10,50)];
}

/** Inspect only the supplied connection. A report never installs or repairs tables. */
function vp3_specialist_usage_schema_v1(PDO $pdo): array
{
    $driver=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    if($driver==='sqlite'){
        $query=$pdo->query("SELECT name FROM sqlite_master WHERE type='table' AND name IN ('ai_execution_ledger','ai_usage_ledger')");
    }elseif($driver==='mysql'){
        $query=$pdo->query("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ('ai_execution_ledger','ai_usage_ledger')");
    }else throw new RuntimeException('Specialist usage storage is unavailable.',503);
    $tables=$query->fetchAll(PDO::FETCH_COLUMN);
    $execution=in_array('ai_execution_ledger',$tables,true);
    $debits=in_array('ai_usage_ledger',$tables,true);
    $columns=[];
    if($execution){
        $rows=$pdo->query($driver==='sqlite'?'PRAGMA table_info(ai_execution_ledger)':'SHOW COLUMNS FROM ai_execution_ledger')->fetchAll(PDO::FETCH_ASSOC);
        $columns=array_column($rows,$driver==='sqlite'?'name':'Field');
    }
    $serviceColumns=array_keys(vp3_ai_service_usage_columns_v1());
    $service=!array_diff($serviceColumns,$columns);
    $partialService=!$service&&(bool)array_intersect($serviceColumns,$columns);
    return ['available'=>$execution&&$debits&&!$partialService,'debits'=>$debits,
        'service'=>$service,
        'specialist'=>in_array('specialist_key',$columns,true),'currency'=>in_array('cost_currency',$columns,true)];
}

/** Exclude subscription metadata, payment identifiers, and unsafe Unlimited sentinels. */
function vp3_specialist_usage_balance_v1(array $balance): array
{
    $ready=!empty($balance['schema_ready']);$unlimited=!empty($balance['unlimited']);
    $out=['status'=>(string)$balance['status'],'schema_ready'=>$ready,'unlimited'=>$unlimited,
        'period_refresh_due'=>!empty($balance['period_refresh_due']),'as_of'=>$balance['as_of'],
        'period'=>$balance['period'],'package'=>null];
    foreach(['available','remaining','used','package_allowance','package_remaining','credits_remaining','reserved'] as $key){
        // Unlimited's native fast path does not calculate its package/credit
        // components. Null is honest; its provider spend remains in the ledger.
        $out[$key]=!$ready||$unlimited?null:max(0,(int)($balance[$key]??0));
    }
    if(is_array($balance['subscription']??null)){
        $sub=$balance['subscription'];
        $out['package']=['name'=>(string)($sub['package_name']??''),'slug'=>(string)($sub['package_slug']??'')];
    }
    return $out;
}

/** The current subscription window is persisted authority, never a guessed calendar month. */
function vp3_specialist_usage_period_v1(string $requested,array $balance,DateTimeImmutable $now): array
{
    $period=['requested'=>$requested,'kind'=>$requested,'status'=>'available','label'=>'',
        'start'=>null,'end'=>null,'timezone'=>'UTC','as_of'=>$now->format('Y-m-d H:i:s'),'available'=>true];
    if($requested==='today'){
        $period['label']='Today';$period['start']=$now->format('Y-m-d 00:00:00');
        $period['end']=$now->modify('+1 day')->format('Y-m-d 00:00:00');
    }elseif($requested==='month'){
        $period['label']='Calendar month';$period['start']=$now->format('Y-m-01 00:00:00');
        $period['end']=$now->modify('first day of next month')->format('Y-m-d 00:00:00');
    }elseif($requested==='all'){
        $period['label']='All recorded activity';
    }elseif($requested==='subscription'){
        $period['label']='Current subscription period';
        $period['start']=$balance['period']['start']??null;$period['end']=$balance['period']['end']??null;
        $status=(string)$balance['status'];
        if(empty($balance['schema_ready']))$status='balance_unavailable';
        elseif(!is_array($balance['subscription']??null))$status='no_subscription';
        elseif(!in_array($status,['available','unlimited'],true)){}
        elseif(!vp3_specialist_usage_timestamp_v1($period['start'])||!vp3_specialist_usage_timestamp_v1($period['end'])
            ||$period['start']>=$period['end'])$status='period_unknown';
        elseif($period['start']>$period['as_of']||$period['end']<=$period['as_of'])$status='period_closed';
        else $status='available';
        $period['status']=$status;$period['available']=$status==='available';
    }else{
        $period['kind']=null;$period['status']='unsupported_period';$period['label']='Choose a usage period';$period['available']=false;
    }
    return $period;
}

function vp3_specialist_usage_timestamp_v1(mixed $value): bool
{
    if(!is_string($value))return false;
    $parsed=DateTimeImmutable::createFromFormat('!Y-m-d H:i:s',$value,new DateTimeZone('UTC'));
    return $parsed!==false&&$parsed->format('Y-m-d H:i:s')===$value;
}

function vp3_specialist_usage_funding_v1(): array
{
    return ['vp3_cloud'=>'VP3-funded provider','user_provider'=>'Your provider key',
        'homeserver_local'=>'HomeServer local inference','vp3_tool'=>'Local tools',
        'vp3_retrieval'=>'Local retrieval','unknown'=>'Unknown funding'];
}

function vp3_specialist_usage_empty_v1(bool $available=true): array
{
    $keys=['entries','executions','provider_executions','local_executions','model_tokens','cloud_tokens',
        'package_tokens','credit_tokens','known_cost_micros','known_cost_requests','unknown_cost_requests',
        'unknown_usage_requests','unknown_split_requests','pending_requests','rejected_requests',
        'unsupported_currency_requests','legacy_debit_entries','legacy_debit_model_tokens',
        'legacy_debit_known_cost_micros','legacy_debit_unknown_cost_entries','debit_entries',
        'matched_debit_entries','unmatched_debit_entries','ambiguous_debit_entries','unattributed_debit_entries',
        'receipt_outside_period_debit_entries','receipt_outside_period_cloud_tokens'];
    return ['available'=>$available,'currency'=>'USD']+array_fill_keys($keys,$available?0:null);
}

function vp3_specialist_usage_add_v1(array &$to,array $from): void
{
    foreach($to as $key=>$value){
        if($key==='available'||$key==='currency')continue;
        $to[$key]+=(int)($from[$key]??0);
    }
}

/** Only a persisted canonical identity can assign spend to a specialist. */
function vp3_specialist_usage_identity_sql_v1(PDO $pdo,string $field): string
{
    $parts=[];$exact=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?'BINARY '.$field:$field;
    foreach(array_keys(vp3_specialist_catalog_v1()) as $id)$parts[]='WHEN '.$exact.'='.$pdo->quote($id).' THEN '.$pdo->quote($id);
    return 'CASE '.implode(' ',$parts)." ELSE 'unattributed' END";
}

function vp3_specialist_usage_funding_sql_v1(PDO $pdo,string $field): string
{
    $parts=[];$exact=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?'BINARY '.$field:$field;
    foreach(array_keys(vp3_specialist_usage_funding_v1()) as $source)$parts[]='WHEN '.$exact.'='.$pdo->quote($source).' THEN '.$pdo->quote($source);
    return 'CASE '.implode(' ',$parts)." ELSE 'unknown' END";
}

function vp3_specialist_usage_window_v1(int $owner,array $period,string $alias): array
{
    $where=$alias.'.user_id=?';$params=[$owner];
    if($period['start']!==null){$where.=' AND '.$alias.'.created_at>=?';$params[]=$period['start'];}
    if($period['end']!==null){$where.=' AND '.$alias.'.created_at<?';$params[]=$period['end'];}
    $where.=' AND '.$alias.'.created_at<=?';$params[]=$period['as_of'];
    return [$where,$params];
}

/**
 * One row per actual debit, with a receipt only when the exact owner link is
 * unique. A direct transport's hashed per-attempt key cannot reconstruct its
 * random settlement key. Shared trace IDs, models, timestamps, and token totals
 * are deliberately never matching evidence.
 */
function vp3_specialist_usage_debits_sql_v1(PDO $pdo,int $owner,array $period,array $schema): array
{
    $match='e.cloud_ledger_id=u.id';
    if($schema['service']){
        $key=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite'?"('service:' || e.service_attempt_key)":"CONCAT('service:',e.service_attempt_key)";
        $exact=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite'?'u.request_key='.$key:'BINARY u.request_key=BINARY '.$key;
        // A stored ledger ID is authoritative. An attempt key is a settlement
        // fallback only until that ID has been attached.
        $match.=' OR (e.cloud_ledger_id IS NULL AND '.$exact.')';
    }
    $identity=$schema['specialist']?vp3_specialist_usage_identity_sql_v1($pdo,'e.specialist_key'):"'unattributed'";
    [$where,$params]=vp3_specialist_usage_window_v1($owner,$period,'u');
    $source=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?"BINARY e.source='vp3_cloud'":"e.source='vp3_cloud'";
    $sql="SELECT u.id,u.package_tokens_used,u.credit_tokens_used,COUNT(e.id) match_count,
        MIN(e.id) execution_id,MIN(e.created_at) execution_created_at,MIN($identity) specialist_id
        FROM ai_usage_ledger u LEFT JOIN ai_execution_ledger e
          ON e.user_id=u.user_id AND $source AND e.created_at<=? AND ($match)
        WHERE $where GROUP BY u.id,u.package_tokens_used,u.credit_tokens_used";
    return [$sql,[$period['as_of'],...$params]];
}

function vp3_specialist_usage_aggregate_sql_v1(): string
{
    $execution="origin='execution'";
    $provider="funding_key IN ('vp3_cloud','user_provider')";
    $local="funding_key IN ('homeserver_local','vp3_tool','vp3_retrieval')";
    $cost="estimated_cost_micros IS NOT NULL AND UPPER(COALESCE(cost_currency,''))='USD' AND COALESCE(service_status,'unknown')<>'pending'";
    $sum=static fn(string $condition,string $value='1'):string=>'COALESCE(SUM(CASE WHEN '.$condition.' THEN '.$value.' ELSE 0 END),0)';
    return implode(',',[
        'COUNT(*) entries',$sum($execution).' executions',$sum("$execution AND $provider").' provider_executions',
        $sum("$execution AND $local").' local_executions',$sum("$execution AND usage_known=1",'total_tokens').' model_tokens',
        $sum("$execution AND $cost",'estimated_cost_micros').' known_cost_micros',
        $sum("$execution AND $provider AND $cost").' known_cost_requests',
        $sum("$execution AND NOT ($cost)").' unknown_cost_requests',
        $sum("$execution AND COALESCE(usage_known,0)=0 AND COALESCE(service_status,'unknown')<>'rejected'").' unknown_usage_requests',
        $sum("$execution AND usage_known=1 AND COALESCE(usage_split_known,0)=0 AND COALESCE(service_status,'unknown')<>'rejected'").' unknown_split_requests',
        $sum("$execution AND service_status='pending'").' pending_requests',
        $sum("$execution AND service_status='rejected'").' rejected_requests',
        $sum("$execution AND estimated_cost_micros IS NOT NULL AND UPPER(COALESCE(cost_currency,''))<>'USD'").' unsupported_currency_requests',
        $sum("origin='subscription'").' legacy_debit_entries',
        $sum("origin='subscription' AND usage_known=1",'total_tokens').' legacy_debit_model_tokens',
        $sum("origin='subscription' AND $cost",'estimated_cost_micros').' legacy_debit_known_cost_micros',
        $sum("origin='subscription' AND NOT ($cost)").' legacy_debit_unknown_cost_entries',
    ]);
}

/** Safe, deliberately small public receipt: never expose prompt, Soul, or transport identifiers. */
function vp3_specialist_usage_recent_v1(array $row): array
{
    $known=(int)$row['usage_known']===1;
    $pending=$row['service_status']==='pending';
    $currency=strtoupper((string)$row['cost_currency']);
    $cost=!$pending&&$currency==='USD'&&$row['estimated_cost_micros']!==null?(int)$row['estimated_cost_micros']:null;
    $costStatus=$cost!==null?'known':($pending?'pending':(!$known||$row['cost_rate_source']==='unknown_usage'?'usage_unreported':'unpriced'));
    return ['row_key'=>$row['origin'].':'.$row['id'],'origin'=>$row['origin'],
        'created_at'=>$row['created_at'],'specialist_id'=>$row['specialist_id'],'source'=>$row['funding_key'],
        'provider'=>(string)$row['provider'],'model'=>(string)$row['model'],'service_status'=>$row['service_status'],
        'usage_known'=>$known,'usage_split_known'=>(int)$row['usage_split_known']===1,
        'model_tokens'=>$known?(int)$row['total_tokens']:null,'cloud_tokens'=>(int)$row['actual_cloud_tokens'],
        'cost_micros'=>$cost,'cost_status'=>$costStatus,'cost_currency'=>$currency,
        'cost_basis'=>$row['origin']==='subscription'?'current_configured_rates':'stored_estimate',
        'is_background'=>(int)$row['is_background']===1];
}

/**
 * Ledger-only SM2A view. This function cannot meter, debit, reconcile, renew,
 * clean reservations, load private Souls, or decide whether work is authorized.
 * The caller supplies a freshly authorized owner/administrator subject.
 */
function vp3_specialist_usage_report_v1(PDO $pdo,array $liveOwner,array $input=[],?DateTimeImmutable $now=null): array
{
    $owner=(int)($liveOwner['id']??0);
    if($owner<1)throw new InvalidArgumentException('Choose an existing usage account.');
    $options=vp3_specialist_usage_options_v1($input);
    $now=($now??new DateTimeImmutable('now',new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('UTC'));
    $owns=!$pdo->inTransaction();
    try{
        if($owns){
            if($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'){
                // NEXT transaction only: do not change the session's isolation or a
                // caller-owned snapshot. The caller revalidates authority afterward.
                $pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
                $pdo->exec('SET TRANSACTION READ ONLY');
            }
            $pdo->beginTransaction();
        }
        $balance=subscription_ai_balance_readonly_v1($pdo,$liveOwner,$now);
        $period=vp3_specialist_usage_period_v1($options['period'],$balance,$now);
        $schema=vp3_specialist_usage_schema_v1($pdo);
        if($period['available']&&!$schema['available']){$period['available']=false;$period['status']='usage_unavailable';}
        $available=$period['available'];
        $labels=[];
        foreach(vp3_specialist_catalog_v1() as $key=>$definition)$labels[$key]=$definition['label'];
        $labels['unattributed']='Unattributed';$funding=vp3_specialist_usage_funding_v1();
        $report=['available'=>$available,'filters'=>$options,'period'=>$period,'balance'=>vp3_specialist_usage_balance_v1($balance),
            'attribution_status'=>$schema['specialist']?'available':'unavailable',
            'summary'=>vp3_specialist_usage_empty_v1($available),'by_specialist'=>[],'by_funding'=>[],
            'recent'=>[],'pagination'=>['page'=>1,'per_page'=>$options['per_page'],'pages'=>1,'total'=>0],
            'reconciliation'=>['status'=>$available?'complete':'unavailable','basis'=>'canonical_token_debits']];
        $grid=[];
        foreach($labels as $key=>$label){
            foreach($funding as $source=>$sourceLabel)$grid[$key][$source]=vp3_specialist_usage_empty_v1($available);
        }
        if($available){
            $identity=vp3_specialist_usage_identity_sql_v1($pdo,'report.specialist_key');
            $fundingSql=vp3_specialist_usage_funding_sql_v1($pdo,'report.source');
            $canonical=vp3_ai_usage_report_sql_v1($pdo,$schema);
            $projection="SELECT report.*,$identity specialist_id,$fundingSql funding_key FROM ($canonical) report";
            [$where,$params]=vp3_specialist_usage_window_v1($owner,$period,'activity');
            $query=$pdo->prepare('SELECT specialist_id,funding_key,'.vp3_specialist_usage_aggregate_sql_v1()
                .' FROM ('.$projection.') activity WHERE '.$where.' GROUP BY specialist_id,funding_key');
            $query->execute($params);
            foreach($query->fetchAll(PDO::FETCH_ASSOC) as $group){
                vp3_specialist_usage_add_v1($grid[$group['specialist_id']][$group['funding_key']],$group);
            }

            // Token debits are counted independently of receipt snapshots. This
            // remains correct before/after a direct observation is linked.
            [$debits,$debitParams]=vp3_specialist_usage_debits_sql_v1($pdo,$owner,$period,$schema);
            $assigned="CASE WHEN match_count=1 THEN specialist_id ELSE 'unattributed' END";
            $outside=[];
            if($period['start']!==null)$outside[]='execution_created_at<'.$pdo->quote($period['start']);
            if($period['end']!==null)$outside[]='execution_created_at>='.$pdo->quote($period['end']);
            $outside=$outside?'match_count=1 AND ('.implode(' OR ',$outside).')':'1=0';
            $query=$pdo->prepare("SELECT $assigned specialist_id,COUNT(*) debit_entries,
                SUM(package_tokens_used) package_tokens,SUM(credit_tokens_used) credit_tokens,
                SUM(package_tokens_used+credit_tokens_used) cloud_tokens,
                SUM(CASE WHEN match_count=1 THEN 1 ELSE 0 END) matched_debit_entries,
                SUM(CASE WHEN match_count=0 THEN 1 ELSE 0 END) unmatched_debit_entries,
                SUM(CASE WHEN match_count>1 THEN 1 ELSE 0 END) ambiguous_debit_entries,
                SUM(CASE WHEN ($assigned)='unattributed' THEN 1 ELSE 0 END) unattributed_debit_entries,
                SUM(CASE WHEN $outside THEN 1 ELSE 0 END) receipt_outside_period_debit_entries,
                SUM(CASE WHEN $outside THEN package_tokens_used+credit_tokens_used ELSE 0 END) receipt_outside_period_cloud_tokens
                FROM ($debits) debits GROUP BY $assigned");
            $query->execute($debitParams);
            foreach($query->fetchAll(PDO::FETCH_ASSOC) as $group)vp3_specialist_usage_add_v1($grid[$group['specialist_id']]['vp3_cloud'],$group);

            if($options['specialist']!=='all'){$where.=' AND activity.specialist_id=?';$params[]=$options['specialist'];}
            $query=$pdo->prepare('SELECT COUNT(*) FROM ('.$projection.') activity WHERE '.$where);
            $query->execute($params);$total=(int)$query->fetchColumn();
            $pages=max(1,(int)ceil($total/$options['per_page']));$page=min($pages,$options['page']);
            $report['pagination']=['page'=>$page,'per_page'=>$options['per_page'],'pages'=>$pages,'total'=>$total];
            $charges="SELECT execution_id,SUM(package_tokens_used+credit_tokens_used) cloud_tokens
                FROM ($debits) debits WHERE match_count=1 GROUP BY execution_id";
            $query=$pdo->prepare("SELECT activity.*,
                CASE WHEN activity.origin='subscription' THEN activity.cloud_tokens_charged ELSE COALESCE(charges.cloud_tokens,0) END actual_cloud_tokens
                FROM ($projection) activity LEFT JOIN ($charges) charges
                  ON activity.origin='execution' AND charges.execution_id=activity.id
                WHERE $where ORDER BY activity.created_at DESC,activity.id DESC,activity.origin DESC
                LIMIT ".$options['per_page'].' OFFSET '.(($page-1)*$options['per_page']));
            $query->execute([...$debitParams,...$params]);
            $report['recent']=array_map('vp3_specialist_usage_recent_v1',$query->fetchAll(PDO::FETCH_ASSOC));
        }
        $fundingTotals=array_fill_keys(array_keys($funding),vp3_specialist_usage_empty_v1($available));
        foreach($labels as $key=>$label){
            $summary=vp3_specialist_usage_empty_v1($available);
            if($available)foreach($grid[$key] as $source=>$group){
                vp3_specialist_usage_add_v1($summary,$group);
                if($options['specialist']==='all'||$options['specialist']===$key){
                    vp3_specialist_usage_add_v1($fundingTotals[$source],$group);
                    vp3_specialist_usage_add_v1($report['summary'],$group);
                }
            }
            $report['by_specialist'][]=['key'=>$key,'label'=>$label,'summary'=>$summary];
        }
        foreach($funding as $key=>$label)$report['by_funding'][]=['key'=>$key,'label'=>$label,'summary'=>$fundingTotals[$key]];
        if($available){
            $summary=$report['summary'];
            $report['reconciliation']+=array_intersect_key($summary,array_flip(['debit_entries','matched_debit_entries',
                'unmatched_debit_entries','ambiguous_debit_entries','unattributed_debit_entries',
                'receipt_outside_period_debit_entries','receipt_outside_period_cloud_tokens']));
            $report['reconciliation']['detail_basis']='execution_receipt_time_and_unlinked_debit_time';
            if($summary['ambiguous_debit_entries']>0)$report['reconciliation']['status']='ambiguous_links';
            elseif($summary['unattributed_debit_entries']>0)$report['reconciliation']['status']='unattributed_debits';
        }
        if($owns)$pdo->commit();
        return $report;
    }catch(Throwable $error){
        if($owns&&$pdo->inTransaction())$pdo->rollBack();
        if($error instanceof PDOException)throw new RuntimeException('Specialist usage storage is unavailable.',503,$error);
        throw $error;
    }
}
