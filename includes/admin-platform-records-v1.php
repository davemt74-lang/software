<?php
declare(strict_types=1);
require_once __DIR__.'/admin-dashboard-v1.php';

/** Explicit, read-only projections. Never select source payloads, credentials or recipient data. */
function vp3_dashboard_record_catalog_v1():array
{
    return [
        'users'=>['label'=>'Accounts','from'=>'users r','select'=>"r.id,r.display_name name,CASE WHEN r.is_active=1 THEN 'active' ELSE 'inactive' END status,r.created_at occurred_at",'date'=>'r.created_at','status'=>"CASE WHEN r.is_active=1 THEN 'active' ELSE 'inactive' END",'where'=>'1=1','required'=>['users'=>['id','display_name','is_active','created_at']]],
        'merchants'=>['label'=>'Merchants','from'=>'merchant_accounts r','select'=>'r.id,r.name,r.status,r.owner_user_id,r.created_at occurred_at','date'=>'r.created_at','status'=>'r.status','where'=>'r.sandbox_mode=0','required'=>['merchant_accounts'=>['id','name','status','owner_user_id','created_at','sandbox_mode']]],
        'locations'=>['label'=>'Merchant locations','from'=>'merchant_locations r JOIN merchant_accounts m ON m.id=r.merchant_id','select'=>"r.id,r.name,CASE WHEN r.is_active=1 THEN 'active' ELSE 'inactive' END status,m.owner_user_id,r.created_at occurred_at",'date'=>'r.created_at','status'=>"CASE WHEN r.is_active=1 THEN 'active' ELSE 'inactive' END",'where'=>'m.sandbox_mode=0','required'=>['merchant_locations'=>['id','merchant_id','name','is_active','created_at'],'merchant_accounts'=>['id','owner_user_id','sandbox_mode']]],
        'products'=>['label'=>'Commerce products','from'=>'agent_commerce_products_v800 r','select'=>"r.id,r.title name,CASE WHEN r.is_active=1 THEN 'active' ELSE 'inactive' END status,r.owner_user_id,r.created_at occurred_at",'date'=>'r.created_at','status'=>"CASE WHEN r.is_active=1 THEN 'active' ELSE 'inactive' END",'where'=>'1=1','required'=>['agent_commerce_products_v800'=>['id','title','is_active','owner_user_id','created_at']]],
        'orders'=>['label'=>'Commerce orders','from'=>'agent_commerce_orders_v800 r','select'=>'r.id,r.order_number name,r.payment_status status,r.owner_user_id,r.currency,r.total_cents amount_cents,r.created_at occurred_at','date'=>'r.created_at','status'=>'r.payment_status','where'=>'1=1','required'=>['agent_commerce_orders_v800'=>['id','order_number','payment_status','owner_user_id','currency','total_cents','created_at']]],
        'payments'=>['label'=>'Completed commerce payments','from'=>'agent_commerce_payments_v800 r JOIN agent_commerce_orders_v800 o ON o.id=r.order_id','select'=>'r.id,o.order_number name,r.status,o.owner_user_id,r.currency,r.amount_cents,r.received_at occurred_at','date'=>'r.received_at','status'=>'r.status','where'=>"r.status='completed'",'required'=>['agent_commerce_payments_v800'=>['id','order_id','status','currency','amount_cents','received_at'],'agent_commerce_orders_v800'=>['id','order_number','owner_user_id']]],
        'refunds'=>['label'=>'Completed commerce refunds','from'=>'agent_commerce_refunds_v800 r JOIN agent_commerce_orders_v800 o ON o.id=r.order_id','select'=>'r.id,o.order_number name,r.status,o.owner_user_id,o.currency,r.amount_cents,r.completed_at occurred_at','date'=>'r.completed_at','status'=>'r.status','where'=>"r.status='completed'",'required'=>['agent_commerce_refunds_v800'=>['id','order_id','status','amount_cents','completed_at'],'agent_commerce_orders_v800'=>['id','order_number','owner_user_id','currency']]],
        'campaigns'=>['label'=>'Production campaigns','from'=>'campaigns r JOIN merchant_accounts m ON m.id=r.merchant_id','select'=>'r.id,r.name,r.status,r.owner_user_id,r.created_at occurred_at','date'=>'r.created_at','status'=>'r.status','where'=>"r.environment='production' AND m.sandbox_mode=0",'required'=>['campaigns'=>['id','merchant_id','name','status','owner_user_id','created_at','environment'],'merchant_accounts'=>['id','sandbox_mode']]],
        'deliveries'=>['label'=>'Sent campaign messages','from'=>'campaign_deliveries r JOIN campaigns c ON c.id=r.campaign_id JOIN merchant_accounts m ON m.id=c.merchant_id','select'=>'r.id,c.name,r.status,c.owner_user_id,r.sent_at occurred_at','date'=>'r.sent_at','status'=>'r.status','where'=>"c.environment='production' AND m.sandbox_mode=0",'required'=>['campaign_deliveries'=>['id','campaign_id','status','sent_at'],'campaigns'=>['id','merchant_id','name','owner_user_id','environment'],'merchant_accounts'=>['id','sandbox_mode']]],
        'rewards'=>['label'=>'Issued production rewards','from'=>'reward_issuances r JOIN merchant_accounts m ON m.id=r.merchant_id LEFT JOIN reward_products p ON p.id=r.reward_product_id AND p.merchant_id=r.merchant_id','select'=>"r.id,COALESCE(p.name,'Removed reward definition') name,r.status,m.owner_user_id,r.quantity,r.remaining_quantity,r.issued_at occurred_at",'date'=>'r.issued_at','status'=>'r.status','where'=>"r.environment='production' AND m.sandbox_mode=0",'required'=>['reward_issuances'=>['id','merchant_id','reward_product_id','status','environment','quantity','remaining_quantity','issued_at'],'reward_products'=>['id','merchant_id','name'],'merchant_accounts'=>['id','owner_user_id','sandbox_mode']]],
        'reward_sends'=>['label'=>'Sent production rewards','from'=>'reward_issuances r JOIN merchant_accounts m ON m.id=r.merchant_id LEFT JOIN reward_products p ON p.id=r.reward_product_id AND p.merchant_id=r.merchant_id','select'=>"r.id,COALESCE(p.name,'Removed reward definition') name,r.status,m.owner_user_id,r.quantity,r.remaining_quantity,r.sent_at occurred_at",'date'=>'r.sent_at','status'=>'r.status','where'=>"r.environment='production' AND m.sandbox_mode=0",'required'=>['reward_issuances'=>['id','merchant_id','reward_product_id','status','environment','quantity','remaining_quantity','sent_at'],'reward_products'=>['id','merchant_id','name'],'merchant_accounts'=>['id','owner_user_id','sandbox_mode']]],
        'claims'=>['label'=>'Successful reward redemptions','from'=>'reward_claims r JOIN reward_issuances ri ON ri.id=r.reward_issuance_id AND ri.merchant_id=r.merchant_id JOIN merchant_accounts m ON m.id=ri.merchant_id LEFT JOIN reward_products p ON p.id=ri.reward_product_id AND p.merchant_id=ri.merchant_id','select'=>"r.id,COALESCE(p.name,'Removed reward definition') name,r.status,m.owner_user_id,r.quantity,r.claimed_at occurred_at",'date'=>'r.claimed_at','status'=>'r.status','where'=>"r.status='claimed' AND r.environment='production' AND ri.environment='production' AND m.sandbox_mode=0",'required'=>['reward_claims'=>['id','reward_issuance_id','merchant_id','environment','status','quantity','claimed_at'],'reward_issuances'=>['id','merchant_id','reward_product_id','environment'],'reward_products'=>['id','merchant_id','name'],'merchant_accounts'=>['id','owner_user_id','sandbox_mode']]],
        'jobs'=>['label'=>'Durable workflow runs','from'=>'agent_workflow_runs r','select'=>'r.id,r.status,r.owner_user_id,r.created_at occurred_at','date'=>'r.created_at','status'=>'r.status','where'=>'1=1','required'=>['agent_workflow_runs'=>['id','status','owner_user_id','created_at']]],
    ];
}

function vp3_dashboard_records_v1(PDO $pdo,array $user,array $input,array $context=[]):array
{
    $auth=vp3_dashboard_authority_v1($pdo,$user);
    $catalog=vp3_dashboard_record_catalog_v1();$kind=$input['kind']??'';$status=$input['status']??'';
    $catalog['delivery_failures']=array_replace($catalog['deliveries'],['label'=>'Failed campaign messages','select'=>'r.id,c.name,r.status,c.owner_user_id,r.failed_at occurred_at','date'=>'r.failed_at','required'=>array_replace($catalog['deliveries']['required'],['campaign_deliveries'=>['id','campaign_id','status','failed_at']])]);
    if(!is_string($kind)||!isset($catalog[$kind])&&$kind!=='usage'||!is_string($status)||$status!==''&&!preg_match('/^[a-z_]{1,32}$/D',$status))throw new InvalidArgumentException('Choose a supported record view.',422);
    $permission=$kind==='usage'?'ai':'platform';
    if(!$auth[$permission])throw new RuntimeException('Current analytics-management access is required.',403);
    $page=$input['page']??'1';$record=$input['record']??'0';$account=$input['account']??'0';$origin=$input['origin']??'';
    foreach([$page,$record,$account] as $v)if(!is_scalar($v)||!preg_match('/^\d{1,9}$/D',(string)$v))throw new InvalidArgumentException('Choose a valid record, account or page number.',422);
    if(!is_string($origin)||!in_array($origin,['','execution','subscription'],true)||$kind==='usage'&&(int)$record>0&&$origin==='')throw new InvalidArgumentException('Choose the execution or subscription record origin.',422);
    $page=max(1,(int)$page);$id=(int)$record;$account=(int)$account;$o=vp3_dashboard_options_v1($input,$context['clock']??null);
    if($pdo->inTransaction())throw new RuntimeException('Open record details outside an existing transaction.',409);
    if($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'){$pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');$pdo->exec('START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY');}else $pdo->beginTransaction();
    try{
        if($kind==='usage'){
            vp3_dashboard_need_v1($pdo,['ai_execution_ledger'=>['id','user_id','created_at'],'ai_usage_ledger'=>['id','user_id','created_at']]);
            $readiness=['service'=>vp3_ai_service_usage_ready_v1($pdo),'specialist'=>vp3_ai_service_usage_specialist_ready_v1($pdo),'currency'=>schema_metadata_column_exists($pdo,'ai_execution_ledger','cost_currency'),'debits'=>true];
            $definition=['label'=>'AI execution and historical debit records','required'=>[],
                'from'=>'('.vp3_ai_usage_report_sql_v1($pdo,$readiness).') r','date'=>'r.created_at','status'=>'r.service_status','where'=>'1=1',
                'select'=>"r.id,r.origin,r.user_id owner_user_id,r.service_status status,r.created_at occurred_at,r.provider,r.model,r.source,r.usage_known,CASE WHEN r.usage_known=1 THEN r.total_tokens ELSE NULL END model_tokens,CASE WHEN r.origin='execution' AND r.source IN ('vp3_cloud','user_provider') AND r.cost_currency='USD' THEN r.estimated_cost_micros ELSE NULL END known_cost_micros"];
        }else $definition=$catalog[$kind];
        vp3_dashboard_need_v1($pdo,$definition['required']);[$window,$args]=vp3_dashboard_window_v1($o,$definition['date']);$where='('.$definition['where'].') AND '.$window;
        if($status!==''){$where.=' AND '.$definition['status'].'=?';$args[]=$status;}
        if($id>0){$where.=' AND r.id=?';$args[]=$id;}
        if($kind==='usage'&&$account>0){$where.=' AND r.user_id=?';$args[]=$account;}
        if($kind==='usage'&&$origin!==''){$where.=' AND r.origin=?';$args[]=$origin;}
        $total=vp3_dashboard_row_v1($pdo,'SELECT COUNT(*) total FROM '.$definition['from'].' WHERE '.$where,$args)['total'];
        $pages=max(1,(int)ceil($total/25));$page=min($page,$pages);
        $rows=vp3_dashboard_rows_v1($pdo,'SELECT '.$definition['select'].' FROM '.$definition['from'].' WHERE '.$where.' ORDER BY '.$definition['date'].' DESC,r.id DESC'.($kind==='usage'?',r.origin DESC':'').' LIMIT 25 OFFSET '.(($page-1)*25),$args);
        foreach($rows as &$row){$row['id']=vp3_dashboard_number_v1($row['id']);if($kind==='jobs')$row['name']='Workflow #'.$row['id'];
            if($kind==='usage')$row['name']=trim($row['provider'].' / '.$row['model']).' · '.$row['origin'];
            foreach(['owner_user_id','amount_cents','quantity','remaining_quantity','model_tokens','known_cost_micros'] as $field)if(isset($row[$field]))$row[$field]=vp3_dashboard_number_v1($row[$field]);
            $row['name']=mb_strimwidth((string)$row['name'],0,190,'…');}unset($row);
        if(isset($context['before_release']))($context['before_release'])($pdo);$pdo->commit();
    }catch(Throwable $error){if($pdo->inTransaction())$pdo->rollBack();throw $error;}
    $fresh=vp3_dashboard_authority_v1($pdo,$user);if(!$fresh[$permission])throw new RuntimeException('Analytics access changed.',403);
    return ['kind'=>$kind,'label'=>$definition['label'],'status'=>$status,'options'=>$o,'total'=>$total,'page'=>$page,'pages'=>$pages,'rows'=>$rows,'account'=>$account,'origin'=>$origin,'manage_accounts'=>$fresh['platform']];
}
