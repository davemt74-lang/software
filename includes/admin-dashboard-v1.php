<?php
declare(strict_types=1);

require_once __DIR__.'/schema-metadata.php';
require_once __DIR__.'/agent-specialist-usage-v1.php';
require_once __DIR__.'/admin-music-summary-v1.php';
require_once __DIR__.'/agent-worker-health-v1.php';
require_once __DIR__.'/subscription-intelligence.php';

const VP3_ADMIN_DASHBOARD_V1='vp3_admin_dashboard_v1';

function vp3_dashboard_options_v1(array $input,?DateTimeImmutable $clock=null):array
{
    $period=$input['period']??'30d';$zone=$input['timezone']??'UTC';$rank=$input['rank']??'cost';
    if(!is_string($period)||!in_array($period,['today','week','7d','30d','all'],true)
        ||!is_string($zone)||!in_array($zone,DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC),true)
        ||!is_string($rank)||!in_array($rank,['cost','tokens'],true))throw new InvalidArgumentException('Choose a supported reporting period, timezone and usage ranking.',422);
    $clock=($clock??new DateTimeImmutable('now',new DateTimeZone('UTC')));
    if(array_key_exists('as_of',$input)){
        $stamp=$input['as_of'];$anchor=is_string($stamp)?DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s\Z',$stamp,new DateTimeZone('UTC')):false;
        if(!$anchor||$anchor->format('Y-m-d\TH:i:s\Z')!==$stamp||$anchor>$clock)throw new InvalidArgumentException('Choose a valid reporting timestamp that is not in the future.',422);
        $clock=$anchor;
    }
    $clock=$clock->setTimezone(new DateTimeZone($zone));
    $days=match($period){'today'=>1,'week','7d'=>7,'30d'=>30,default=>null};
    $start=$days===null?null:$clock->setTime(0,0)->modify('-'.($days-1).' days');
    if($period==='week')$start=$clock->modify('monday this week')->setTime(0,0);
    $utc=static fn(?DateTimeImmutable $date):?string=>$date?->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    return ['period'=>$period,'timezone'=>$zone,'rank'=>$rank,'as_of'=>$utc($clock),
        'start'=>$utc($start),'end'=>$utc($clock),'previous_start'=>$days===null?null:$utc($start->modify('-'.$days.' days')),
        'previous_end'=>$days===null?null:$utc($clock->modify('-'.$days.' days'))];
}

function vp3_dashboard_authority_v1(PDO $pdo,array $user):array
{
    if(function_exists('db')&&db()!==$pdo)throw new RuntimeException('Reporting connection is unavailable.',503);
    $q=$pdo->prepare('SELECT * FROM users WHERE id=? AND is_active=1');$q->execute([(int)($user['id']??0)]);$live=$q->fetch(PDO::FETCH_ASSOC);
    if(!$live||!has_permission('admin.access',$live,true)||function_exists('vp3_participant_scope_v1')&&vp3_participant_scope_v1()!==null)
        throw new RuntimeException('Current administrator access is required to view the dashboard.',403);
    $internal=user_has_role('admin',$live,true);
    return ['user'=>$live,'platform'=>$internal&&has_permission('users.manage',$live,true),
        'ai'=>$internal&&has_permission('ai.manage',$live,true),'music'=>has_permission('listening.view',$live,true)];
}

function vp3_dashboard_need_v1(PDO $pdo,array $tables):void
{
    foreach($tables as $table=>$columns){
        if(!schema_metadata_table_exists($pdo,$table))throw new RuntimeException('source_unavailable');
        foreach($columns as $column)if(!schema_metadata_column_exists($pdo,$table,$column))throw new RuntimeException('source_unavailable');
    }
}

function vp3_dashboard_rows_v1(PDO $pdo,string $sql,array $args=[]):array
{$q=$pdo->prepare($sql);$q->execute($args);return $q->fetchAll(PDO::FETCH_ASSOC);}

function vp3_dashboard_number_v1(mixed $value,bool $signed=false):int
{
    if(is_string($value)&&preg_match('/^-?\d+(?:\.0+)?$/D',$value))$value=(float)$value;
    if(!is_int($value)&&!is_float($value)||!is_finite((float)$value)||floor((float)$value)!==(float)$value||abs((float)$value)>9007199254740991||(!$signed&&$value<0))
        throw new RuntimeException('numeric_range_unavailable');
    return (int)$value;
}

function vp3_dashboard_row_v1(PDO $pdo,string $sql,array $args=[]):array
{
    $row=vp3_dashboard_rows_v1($pdo,$sql,$args)[0]??[];
    foreach($row as &$value)$value=vp3_dashboard_number_v1($value??0);unset($value);return $row;
}

function vp3_dashboard_window_v1(array $options,string $column,bool $previous=false):array
{
    $start=$options[$previous?'previous_start':'start'];$end=$options[$previous?'previous_end':'end'];
    if($previous&&$end===null)throw new LogicException('All-time reports have no previous comparison.');
    return [$column.'< ?'.($start!==null?' AND '.$column.'>= ?':''),$start!==null?[$end,$start]:[$end]];
}

function vp3_dashboard_period_pair_v1(PDO $pdo,array $options,string $select,string $from,string $column,string $extra=''):array
{
    $result=[];
    foreach(['current'=>false,'previous'=>true] as $key=>$previous){
        if($previous&&$options['previous_end']===null){$result[$key]=null;continue;}
        [$where,$args]=vp3_dashboard_window_v1($options,$column,$previous);
        $result[$key]=vp3_dashboard_row_v1($pdo,'SELECT '.$select.' FROM '.$from.' WHERE '.$where.$extra,$args);
    }
    return $result;
}

function vp3_dashboard_section_v1(bool $allowed,callable $read):array
{
    if(!$allowed)return ['state'=>'restricted','message'=>'Your current permissions do not include these platform analytics.'];
    try{return ['state'=>'ready']+$read();}
    catch(Throwable $error){return ['state'=>'unavailable','message'=>$error->getMessage()==='numeric_range_unavailable'
        ?'Some recorded values exceed the supported exact range. Review the source records.'
        :'This data source is unavailable or needs an upgrade. No zero total has been substituted.'];}
}

function vp3_dashboard_users_v1(PDO $pdo,array $o):array
{
    vp3_dashboard_need_v1($pdo,['users'=>['id','display_name','email','created_at','last_login_at','is_active']]);
    $current=vp3_dashboard_row_v1($pdo,'SELECT COUNT(*) total,COALESCE(SUM(CASE WHEN is_active=1 THEN 1 ELSE 0 END),0) active FROM users WHERE created_at<?',[$o['end']]);
    $created=vp3_dashboard_period_pair_v1($pdo,$o,'COUNT(*) new_users','users','created_at');
    [$where,$args]=vp3_dashboard_window_v1($o,'last_login_at');
    $logins=vp3_dashboard_row_v1($pdo,'SELECT COUNT(*) signed_in FROM users WHERE is_active=1 AND '.$where,$args);
    $recent=vp3_dashboard_rows_v1($pdo,'SELECT id,display_name,is_active,created_at,last_login_at FROM users WHERE created_at<? ORDER BY created_at DESC,id DESC LIMIT 6',[$o['end']]);
    $trend=[];$local=(new DateTimeImmutable($o['end'],new DateTimeZone('UTC')))->setTimezone(new DateTimeZone($o['timezone']));
    $days=$o['period']==='week'?(int)$local->format('N'):($o['period']==='7d'?7:($o['period']==='today'?1:30));
    $expressions=[];$values=[];
    for($i=$days-1;$i>=0;$i--){$day=$local->setTime(0,0)->modify('-'.$i.' days');$next=$day->modify('+1 day');
        $start=$day->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');$end=min($o['end'],$next->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'));
        $expressions[]='COALESCE(SUM(CASE WHEN created_at>=? AND created_at<? THEN 1 ELSE 0 END),0) d'.count($trend);array_push($values,$start,$end);
        $trend[]=['date'=>$day->format('Y-m-d'),'label'=>$day->format('M j'),'count'=>0];}
    $row=vp3_dashboard_row_v1($pdo,'SELECT '.implode(',',$expressions).' FROM users WHERE created_at>=? AND created_at<?',array_merge($values,[$local->setTime(0,0)->modify('-'.($days-1).' days')->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'),$o['end']]));
    foreach($trend as $i=>&$day)$day['count']=$row['d'.$i];unset($day);
    return compact('current','created','logins','recent','trend');
}

function vp3_dashboard_merchants_v1(PDO $pdo,array $o):array
{
    vp3_dashboard_need_v1($pdo,['merchant_accounts'=>['id','status','sandbox_mode','created_at'],'merchant_locations'=>['id','merchant_id','is_active','created_at']]);
    $current=vp3_dashboard_row_v1($pdo,"SELECT COUNT(*) total,COALESCE(SUM(CASE WHEN status='active' THEN 1 ELSE 0 END),0) active FROM merchant_accounts WHERE sandbox_mode=0 AND created_at<?",[$o['end']]);
    $created=vp3_dashboard_period_pair_v1($pdo,$o,'COUNT(*) new_merchants','merchant_accounts','created_at',' AND sandbox_mode=0');
    $locations=vp3_dashboard_row_v1($pdo,'SELECT COUNT(*) total,COALESCE(SUM(CASE WHEN l.is_active=1 THEN 1 ELSE 0 END),0) active FROM merchant_locations l JOIN merchant_accounts m ON m.id=l.merchant_id WHERE m.sandbox_mode=0 AND l.created_at<? AND m.created_at<?',[$o['end'],$o['end']]);
    return compact('current','created','locations')+['coverage'=>'Current merchant/location states; sandbox merchants are excluded. Activity comparisons use creation dates.'];
}

function vp3_dashboard_products_v1(PDO $pdo,array $o):array
{
    vp3_dashboard_need_v1($pdo,['agent_commerce_products_v800'=>['id','is_active','created_at']]);
    return ['current'=>vp3_dashboard_row_v1($pdo,'SELECT COUNT(*) total,COALESCE(SUM(CASE WHEN is_active=1 THEN 1 ELSE 0 END),0) active FROM agent_commerce_products_v800 WHERE created_at<?',[$o['end']]),
        'created'=>vp3_dashboard_period_pair_v1($pdo,$o,'COUNT(*) new_products','agent_commerce_products_v800','created_at'),
        'coverage'=>'Active commerce products are distinct from reward definitions and public publication status.'];
}

function vp3_dashboard_sales_v1(PDO $pdo,array $o):array
{
    vp3_dashboard_need_v1($pdo,['agent_commerce_orders_v800'=>['id','currency','created_at'],'agent_commerce_payments_v800'=>['id','order_id','status','currency','amount_cents','received_at'],
        'agent_commerce_refunds_v800'=>['id','order_id','status','amount_cents','completed_at']]);
    $orders=vp3_dashboard_period_pair_v1($pdo,$o,'COUNT(*) placed','agent_commerce_orders_v800','created_at');$money=[];
    foreach(['current'=>false,'previous'=>true] as $key=>$previous){
        if($previous&&$o['previous_end']===null){$money[$key]=null;continue;}
        [$pw,$pa]=vp3_dashboard_window_v1($o,'p.received_at',$previous);[$rw,$ra]=vp3_dashboard_window_v1($o,'r.completed_at',$previous);
        $rows=vp3_dashboard_rows_v1($pdo,"SELECT currency,SUM(gross_cents) gross_cents,SUM(refund_cents) refund_cents,SUM(paid_orders) paid_orders FROM (
            SELECT UPPER(p.currency) currency,SUM(p.amount_cents) gross_cents,0 refund_cents,COUNT(DISTINCT p.order_id) paid_orders
            FROM agent_commerce_payments_v800 p JOIN agent_commerce_orders_v800 orders_scope ON orders_scope.id=p.order_id WHERE p.status='completed' AND $pw GROUP BY UPPER(p.currency)
            UNION ALL SELECT UPPER(o.currency) currency,0 gross_cents,SUM(r.amount_cents) refund_cents,0 paid_orders
            FROM agent_commerce_refunds_v800 r JOIN agent_commerce_orders_v800 o ON o.id=r.order_id WHERE r.status='completed' AND $rw GROUP BY UPPER(o.currency)
            ) money GROUP BY currency ORDER BY currency LIMIT 101",array_merge($pa,$ra));
        if(count($rows)>100)throw new RuntimeException('source_unavailable');
        foreach($rows as &$row){if(!preg_match('/^[A-Z]{3}$/D',(string)$row['currency']))throw new RuntimeException('source_unavailable');
            foreach(['gross_cents','refund_cents','paid_orders'] as $field)$row[$field]=vp3_dashboard_number_v1($row[$field]);
            $row['net_cents']=vp3_dashboard_number_v1($row['gross_cents']-$row['refund_cents'],true);
            $row['average_collected_cents']=$row['paid_orders']?round($row['gross_cents']/$row['paid_orders']):null;
        }unset($row);$money[$key]=$rows;
    }
    return compact('orders','money')+['coverage'=>'Collected payments and completed refunds are dated independently; net is cash movement in the selected period, not profit. Currencies are kept separate. This commerce ledger does not retain a reliable test/live classification.'];
}

function vp3_dashboard_campaigns_v1(PDO $pdo,array $o):array
{
    vp3_dashboard_need_v1($pdo,['campaigns'=>['id','merchant_id','status','environment','created_at'],'merchant_accounts'=>['id','sandbox_mode'],
        'campaign_deliveries'=>['campaign_id','contact_id','sent_at','delivered_at','viewed_at','failed_at','created_at']]);
    $from='campaigns c JOIN merchant_accounts m ON m.id=c.merchant_id';$scope=" AND c.environment='production' AND m.sandbox_mode=0";
    $current=vp3_dashboard_row_v1($pdo,"SELECT COUNT(*) total,COALESCE(SUM(CASE WHEN c.status='draft' THEN 1 ELSE 0 END),0) draft,
        COALESCE(SUM(CASE WHEN c.status='active' THEN 1 ELSE 0 END),0) active,COALESCE(SUM(CASE WHEN c.status='completed' THEN 1 ELSE 0 END),0) completed FROM $from WHERE c.created_at<?$scope",[$o['end']]);
    $created=vp3_dashboard_period_pair_v1($pdo,$o,'COUNT(*) new_campaigns',$from,'c.created_at',$scope);
    $deliveries=vp3_dashboard_period_pair_v1($pdo,$o,'COUNT(*) sent,COUNT(DISTINCT d.contact_id) recipients','campaign_deliveries d JOIN campaigns c ON c.id=d.campaign_id JOIN merchant_accounts m ON m.id=c.merchant_id','d.sent_at',$scope);
    $cohort=[];
    foreach(['current'=>false,'previous'=>true] as $key=>$prev){if($prev&&$o['previous_end']===null){$cohort[$key]=null;continue;}
        [$w,$a]=vp3_dashboard_window_v1($o,'d.sent_at',$prev);
        $cohort[$key]=vp3_dashboard_row_v1($pdo,"SELECT COALESCE(SUM(CASE WHEN d.delivered_at IS NOT NULL AND d.delivered_at<? THEN 1 ELSE 0 END),0) delivered,
            COALESCE(SUM(CASE WHEN d.viewed_at IS NOT NULL AND d.viewed_at<? THEN 1 ELSE 0 END),0) viewed FROM campaign_deliveries d JOIN campaigns c ON c.id=d.campaign_id JOIN merchant_accounts m ON m.id=c.merchant_id WHERE $w$scope",array_merge([$o['end'],$o['end']],$a));}
    $failures=vp3_dashboard_period_pair_v1($pdo,$o,'COUNT(*) failed','campaign_deliveries d JOIN campaigns c ON c.id=d.campaign_id JOIN merchant_accounts m ON m.id=c.merchant_id','d.failed_at',$scope);
    return compact('current','created','deliveries','cohort','failures')+['coverage'=>'Production campaigns only. Delivered/viewed percentages describe messages sent in each period, as currently observed. Viewed is not a verified unique-person open or purchase conversion.'];
}

function vp3_dashboard_rewards_v1(PDO $pdo,array $o):array
{
    vp3_dashboard_need_v1($pdo,['reward_issuances'=>['id','merchant_id','environment','status','quantity','remaining_quantity','issued_at','sent_at','viewed_at','expires_at'],
        'reward_claims'=>['reward_issuance_id','merchant_id','environment','status','quantity','claimed_at'],
        'merchant_accounts'=>['id','sandbox_mode'],'reward_products'=>['id','merchant_id','is_active','created_at']]);
    $from='reward_issuances r JOIN merchant_accounts m ON m.id=r.merchant_id';$scope=" AND r.environment='production' AND m.sandbox_mode=0";
    $current=vp3_dashboard_row_v1($pdo,"SELECT COUNT(*) total,COALESCE(SUM(CASE WHEN r.status='expired' OR (r.expires_at IS NOT NULL AND r.expires_at<=? AND r.remaining_quantity>0 AND r.status<>'voided') THEN 1 ELSE 0 END),0) expired,
        COALESCE(SUM(CASE WHEN r.status IN ('issued','sent','viewed','claimed') AND (r.expires_at IS NULL OR r.expires_at>?) THEN r.remaining_quantity ELSE 0 END),0) outstanding_units FROM $from WHERE r.issued_at<?$scope",[$o['end'],$o['end'],$o['end']]);
    $issued=vp3_dashboard_period_pair_v1($pdo,$o,'COUNT(*) issued,COALESCE(SUM(r.quantity),0) units',$from,'r.issued_at',$scope);
    $sent=vp3_dashboard_period_pair_v1($pdo,$o,'COUNT(*) sent',$from,'r.sent_at',$scope);
    $claimed=vp3_dashboard_period_pair_v1($pdo,$o,'COUNT(*) redemptions,COUNT(DISTINCT cl.reward_issuance_id) redeemed_rewards,COALESCE(SUM(cl.quantity),0) redeemed_units',
        'reward_claims cl JOIN reward_issuances r ON r.id=cl.reward_issuance_id AND r.merchant_id=cl.merchant_id JOIN merchant_accounts m ON m.id=r.merchant_id','cl.claimed_at',"$scope AND cl.environment='production' AND cl.status='claimed'");
    $catalog=vp3_dashboard_row_v1($pdo,'SELECT COUNT(*) total,COALESCE(SUM(CASE WHEN p.is_active=1 THEN 1 ELSE 0 END),0) active FROM reward_products p JOIN merchant_accounts m ON m.id=p.merchant_id WHERE m.sandbox_mode=0 AND p.created_at<?',[$o['end']]);
    return compact('current','issued','sent','claimed','catalog')+['coverage'=>'Issuances, units, sends and successful claim/redemption records are separate measures. Reversed claims and sandbox activity are excluded. Expired/outstanding figures use current retained state.'];
}

function vp3_dashboard_ai_v1(PDO $pdo,array $o):array
{
    vp3_dashboard_need_v1($pdo,['ai_execution_ledger'=>['id','user_id','source','provider','model','created_at','estimated_cost_micros'],
        'users'=>['id','display_name','is_active'],'ai_usage_ledger'=>['user_id','package_tokens_used','credit_tokens_used','created_at']]);
    $readiness=['service'=>vp3_ai_service_usage_ready_v1($pdo),'specialist'=>vp3_ai_service_usage_specialist_ready_v1($pdo),
        'currency'=>schema_metadata_column_exists($pdo,'ai_execution_ledger','cost_currency'),'debits'=>true];
    $from='('.vp3_ai_usage_report_sql_v1($pdo,$readiness).') e';
    $cost="CASE WHEN e.origin='execution' AND e.source IN ('vp3_cloud','user_provider') AND e.cost_currency='USD' THEN e.estimated_cost_micros ELSE 0 END";
    $aggregate="COUNT(*) entries,COALESCE(SUM(CASE WHEN e.origin='execution' THEN 1 ELSE 0 END),0) executions,
        COALESCE(SUM(CASE WHEN e.usage_known=1 THEN e.total_tokens ELSE 0 END),0) model_tokens,
        COALESCE(SUM($cost),0) known_cost_micros,
        COALESCE(SUM(CASE WHEN e.origin='execution' AND e.source IN ('vp3_cloud','user_provider') AND (e.estimated_cost_micros IS NULL OR e.cost_currency IS NULL OR e.cost_currency<>'USD') THEN 1 ELSE 0 END),0) unknown_cost_requests,
        COALESCE(SUM(CASE WHEN e.usage_known=0 AND e.service_status<>'rejected' THEN 1 ELSE 0 END),0) unknown_usage_requests,
        COALESCE(SUM(CASE WHEN e.origin='subscription' THEN 1 ELSE 0 END),0) historical_debits,
        COALESCE(SUM(CASE WHEN e.service_status='pending' THEN 1 ELSE 0 END),0) pending_requests";
    $activity=vp3_dashboard_period_pair_v1($pdo,$o,$aggregate,$from,'e.created_at');
    $debits=vp3_dashboard_period_pair_v1($pdo,$o,'COALESCE(SUM(package_tokens_used+credit_tokens_used),0) charged_tokens','ai_usage_ledger','created_at');
    [$where,$args]=vp3_dashboard_window_v1($o,'e.created_at');
    $order=$o['rank']==='cost'?'known_cost_micros DESC,model_tokens DESC':'model_tokens DESC,known_cost_micros DESC';
    $leaders=vp3_dashboard_rows_v1($pdo,"SELECT e.user_id,COALESCE(u.display_name,'Deleted account') display_name,$aggregate FROM $from
        LEFT JOIN users u ON u.id=e.user_id WHERE $where GROUP BY e.user_id,u.display_name ORDER BY $order,e.user_id ASC LIMIT 10",$args);
    $prior=[];
    if($leaders&&$o['previous_end']!==null){
        [$pw,$pa]=vp3_dashboard_window_v1($o,'e.created_at',true);
        $ids=array_map(static fn(array $row):int=>(int)$row['user_id'],$leaders);
        $previous=vp3_dashboard_rows_v1($pdo,"SELECT e.user_id,$aggregate FROM $from WHERE $pw AND e.user_id IN (".implode(',',array_fill(0,count($ids),'?')).') GROUP BY e.user_id',array_merge($pa,$ids));
        foreach($previous as $row){foreach(array_keys($activity['current']) as $key)$row[$key]=vp3_dashboard_number_v1($row[$key]);$prior[(int)$row['user_id']]=$row;}
    }
    foreach($leaders as &$row){foreach(array_keys($activity['current']) as $key)$row[$key]=vp3_dashboard_number_v1($row[$key]);$row['user_id']=vp3_dashboard_number_v1($row['user_id']);
        $row['previous']=$o['previous_end']===null?null:($prior[$row['user_id']]??array_fill_keys(array_keys($activity['current']),0));
        $row['token_spike']=$row['previous']!==null&&$row['previous']['model_tokens']>0&&$row['model_tokens']>=10000&&$row['model_tokens']/$row['previous']['model_tokens']>=2;
        $row['display_name']=mb_strimwidth((string)$row['display_name'],0,120,'…');
        try{$balance=subscription_ai_balance_readonly_v1($pdo,['id'=>$row['user_id']],new DateTimeImmutable($o['as_of'],new DateTimeZone('UTC')));
            $row['balance']=['status'=>$balance['status'],'unlimited'=>(bool)$balance['unlimited'],'remaining'=>(int)$balance['remaining'],'as_of'=>$balance['as_of']];
        }catch(Throwable){$row['balance']=['status'=>'unavailable'];}
    }unset($row);
    $models=vp3_dashboard_rows_v1($pdo,"SELECT e.provider,e.model,COALESCE(SUM(CASE WHEN e.usage_known=1 THEN e.total_tokens ELSE 0 END),0) model_tokens,
        COALESCE(SUM($cost),0) known_cost_micros,COUNT(*) entries FROM $from WHERE $where GROUP BY e.provider,e.model ORDER BY model_tokens DESC,e.provider,e.model LIMIT 8",$args);
    $fundingSql=vp3_specialist_usage_funding_sql_v1($pdo,'e.source');
    $funding=vp3_dashboard_rows_v1($pdo,"SELECT $fundingSql funding,COALESCE(SUM(CASE WHEN e.usage_known=1 THEN e.total_tokens ELSE 0 END),0) model_tokens,
        COALESCE(SUM($cost),0) known_cost_micros,COUNT(*) entries FROM $from WHERE $where GROUP BY $fundingSql ORDER BY model_tokens DESC,funding",$args);
    $ids=array_keys(vp3_specialist_catalog_v1());$specialistSql='CASE WHEN e.specialist_key IN ('.implode(',',array_map([$pdo,'quote'],$ids)).") THEN e.specialist_key ELSE '' END";
    $specialists=vp3_dashboard_rows_v1($pdo,"SELECT $specialistSql specialist_key,COALESCE(SUM(CASE WHEN e.usage_known=1 THEN e.total_tokens ELSE 0 END),0) model_tokens,
        COALESCE(SUM($cost),0) known_cost_micros,COUNT(*) entries FROM $from WHERE $where GROUP BY $specialistSql ORDER BY model_tokens DESC,specialist_key LIMIT 8",$args);
    foreach(['models','funding','specialists'] as $group)foreach($$group as &$row)foreach(['model_tokens','known_cost_micros','entries'] as $key)$row[$key]=vp3_dashboard_number_v1($row[$key]);unset($row);
    return compact('activity','debits','leaders','models','funding','specialists')+['coverage'=>'Model tokens use the canonical deduplicated execution/debit projection. VP3 charges come independently from the debit ledger. Known execution costs are recorded USD estimates, not provider invoices; unreported, unpriced and historical debit-only records remain explicit. Among the displayed top ten accounts, a usage rise flags at least 10,000 reported tokens and twice the nonzero comparable prior period. This is an observation, not an abuse finding or a spending limit. Current balances do not change with the selected history period.'];
}

/** Billing only proves production mode when its saved JSON contains an actual boolean. */
function vp3_dashboard_live_billing_sql_v1(PDO $pdo,string $alias='bs'):string
{
    return $pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite'
        ?"CASE WHEN json_valid($alias.metadata_json) THEN json_type($alias.metadata_json,'$.livemode')='true' ELSE 0 END"
        :"CASE WHEN JSON_VALID($alias.metadata_json) THEN JSON_TYPE(JSON_EXTRACT($alias.metadata_json,'$.livemode'))='BOOLEAN' AND JSON_UNQUOTE(JSON_EXTRACT($alias.metadata_json,'$.livemode'))='true' ELSE 0 END";
}

function vp3_dashboard_subscriptions_v1(PDO $pdo,array $o):array
{
    vp3_dashboard_need_v1($pdo,['user_subscriptions'=>['id','user_id','status','billing_required','starts_at','ends_at','created_at'],
        'billing_subscriptions'=>['user_id','user_subscription_id','provider','provider_price_id','status','cancel_at_period_end','created_at','metadata_json'],
        'package_billing_prices'=>['provider','provider_price_id','billing_interval','unit_amount_cents','currency']]);
    $now=$pdo->quote($o['end']);$live=vp3_dashboard_live_billing_sql_v1($pdo);
    $currentWhere=str_replace('NOW()',$now,subscription_intelligence_current_where('ls'));
    $current=vp3_dashboard_row_v1($pdo,"SELECT COUNT(DISTINCT ls.user_id) accounts,
        COUNT(DISTINCT CASE WHEN ls.status='trialing' THEN ls.user_id END) trialing,
        COUNT(DISTINCT CASE WHEN ls.status='active' THEN ls.user_id END) active FROM user_subscriptions ls WHERE $currentWhere");
    $paidWhere=str_replace('NOW()',$now,subscription_intelligence_paid_where('bs','ls'));
    $paid=vp3_dashboard_row_v1($pdo,"SELECT COUNT(DISTINCT bs.user_id) paid_accounts,COUNT(*) contracts,
        COALESCE(SUM(CASE WHEN bs.cancel_at_period_end=1 THEN 1 ELSE 0 END),0) scheduled_cancellations
        FROM billing_subscriptions bs JOIN user_subscriptions ls ON ls.id=bs.user_subscription_id AND ls.user_id=bs.user_id WHERE $paidWhere AND ($live)");
    $runRate=vp3_dashboard_rows_v1($pdo,"SELECT UPPER(bp.currency) currency,ROUND(SUM(CASE WHEN bp.billing_interval='annual' THEN bp.unit_amount_cents/12.0 ELSE bp.unit_amount_cents END)) mrr_cents,
        COUNT(*) contracts FROM billing_subscriptions bs JOIN user_subscriptions ls ON ls.id=bs.user_subscription_id AND ls.user_id=bs.user_id
        JOIN package_billing_prices bp ON bp.provider=bs.provider AND bp.provider_price_id=bs.provider_price_id
        WHERE $paidWhere AND ($live) AND bp.billing_interval IN ('monthly','annual') GROUP BY UPPER(bp.currency) ORDER BY currency LIMIT 101");
    if(count($runRate)>100)throw new RuntimeException('source_unavailable');$mapped=0;
    foreach($runRate as &$row){if(!preg_match('/^[A-Z]{3}$/D',(string)$row['currency']))throw new RuntimeException('source_unavailable');$row['mrr_cents']=vp3_dashboard_number_v1($row['mrr_cents']);$row['contracts']=vp3_dashboard_number_v1($row['contracts']);$mapped+=$row['contracts'];}unset($row);
    $paid['unpriced_contracts']=max(0,$paid['contracts']-$mapped);
    $attention=vp3_dashboard_row_v1($pdo,"SELECT COUNT(*) payment_attention FROM billing_subscriptions bs WHERE bs.created_at<? AND ($live) AND bs.status IN ('past_due','unpaid')",[$o['end']]);
    $created=vp3_dashboard_period_pair_v1($pdo,$o,'COUNT(*) new_assignments','user_subscriptions','created_at');
    return compact('current','paid','runRate','attention','created')+['coverage'=>'MRR is current recurring run-rate from immutable price mappings linked to active paid subscriptions with saved production evidence; it is not collected revenue. Test/unclassified billing modes are excluded. Scheduled cancellations and balances are current states, not historical cancellation events. Subscription invoice revenue is not recorded by this local source.'];
}

function vp3_dashboard_operations_v1(PDO $pdo,array $o,array $context=[]):array
{
    $jobs=vp3_dashboard_section_v1(true,static function()use($pdo,$o):array{
        vp3_dashboard_need_v1($pdo,['agent_workflow_runs'=>['id','status','created_at','updated_at','lease_expires_at']]);
        $current=vp3_dashboard_row_v1($pdo,"SELECT COUNT(*) total,COALESCE(SUM(CASE WHEN status='failed' THEN 1 ELSE 0 END),0) failed,
            COALESCE(SUM(CASE WHEN status IN ('queued','approved') THEN 1 ELSE 0 END),0) queued,
            COALESCE(SUM(CASE WHEN status='executing' AND lease_expires_at IS NOT NULL AND lease_expires_at<? THEN 1 ELSE 0 END),0) expired_leases
            FROM agent_workflow_runs WHERE created_at<?",[$o['end'],$o['end']]);
        return compact('current');
    });
    $push=vp3_dashboard_section_v1(true,static function()use($pdo,$o):array{
        vp3_dashboard_need_v1($pdo,['vp3_phone_push_outbox_v1'=>['state','created_epoch','provider_accepted_epoch','client_observed_epoch','opened_epoch']]);
        $start=$o['start']===null?null:(new DateTimeImmutable($o['start'],new DateTimeZone('UTC')))->getTimestamp();
        $end=(new DateTimeImmutable($o['end'],new DateTimeZone('UTC')))->getTimestamp();
        $row=vp3_dashboard_row_v1($pdo,"SELECT COUNT(*) queued_events,COALESCE(SUM(CASE WHEN state='failed' THEN 1 ELSE 0 END),0) failed,
            COALESCE(SUM(CASE WHEN provider_accepted_epoch>0 AND provider_accepted_epoch<? THEN 1 ELSE 0 END),0) provider_accepted,
            COALESCE(SUM(CASE WHEN client_observed_epoch>0 AND client_observed_epoch<? THEN 1 ELSE 0 END),0) device_reported,
            COALESCE(SUM(CASE WHEN opened_epoch>0 AND opened_epoch<? THEN 1 ELSE 0 END),0) opened
            FROM vp3_phone_push_outbox_v1 WHERE created_epoch<?".($start!==null?' AND created_epoch>=?':''),array_merge([$end,$end,$end,$end],$start!==null?[$start]:[]));
        return ['cohort'=>$row];
    });
    $clock=(new DateTimeImmutable($o['as_of'],new DateTimeZone('UTC')))->getTimestamp();
    $worker=isset($context['worker_reader'])?($context['worker_reader'])($clock):agent_worker_health_read_v1(null,$clock);
    return compact('jobs','push','worker')+['coverage'=>'Jobs and worker observations show current state. Push figures follow events queued in the selected period; provider acceptance, device display reports and opens are different observations. No status read runs a worker or sends a notification.'];
}

function vp3_dashboard_report_v1(PDO $pdo,array $user,array $input=[],array $context=[]):array
{
    $o=vp3_dashboard_options_v1($input,$context['clock']??null);$auth=vp3_dashboard_authority_v1($pdo,$user);
    if($pdo->inTransaction())throw new RuntimeException('Open the dashboard outside an existing transaction.',409);
    $mysql=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql';
    if($mysql){$pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');$pdo->exec('START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY');}
    else $pdo->beginTransaction();
    try{
        $groups=[];
        foreach(['users','merchants','products','sales','campaigns','rewards','subscriptions'] as $kind){
            $reader='vp3_dashboard_'.$kind.'_v1';$groups[$kind]=vp3_dashboard_section_v1($auth['platform'],static fn():array=>$reader($pdo,$o));
        }
        $groups['ai']=vp3_dashboard_section_v1($auth['ai'],static fn():array=>vp3_dashboard_ai_v1($pdo,$o));
        $groups['operations']=vp3_dashboard_section_v1($auth['platform'],static fn():array=>vp3_dashboard_operations_v1($pdo,$o,$context));
        $groups['music']=vp3_dashboard_section_v1($auth['music'],static fn():array=>['report'=>music_listening_totals_v1_snapshot($pdo,music_listening_totals_v1_filters([
            'protocol'=>MUSIC_LISTENING_TOTALS_V1_PROTOCOL,'action'=>'report','scope'=>'platform','workspace_id'=>0,'traffic'=>'audience','group'=>'workspaces','limit'=>5,
        ]),(new DateTimeImmutable($o['as_of'],new DateTimeZone('UTC')))->getTimestamp()*1000)]);
        if(isset($context['before_release']))($context['before_release'])($pdo);
        $pdo->commit();
    }catch(Throwable $error){if($pdo->inTransaction())$pdo->rollBack();throw $error;}
    $fresh=vp3_dashboard_authority_v1($pdo,$user);
    foreach($groups as $kind=>&$group){$permission=match($kind){'ai'=>'ai','music'=>'music',default=>'platform'};
        if(!$fresh[$permission])$group=['state'=>'restricted','message'=>'Access to these analytics changed.'];}unset($group);
    return ['protocol'=>VP3_ADMIN_DASHBOARD_V1,'options'=>$o,'groups'=>$groups];
}
