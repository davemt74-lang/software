<?php
declare(strict_types=1);

require_once __DIR__.'/agent-specialist-evidence-v5.php';
require_once __DIR__.'/profile-commerce-v900.php';

const VP3_BUSINESS_ROLES_V5=['profile','commerce','marketing','advertising'];

function vp3_business_discovery_v5(PDO $db,array $user,array $binding,string $role,array $claim,?array $catalog=null):array
{
    return vp3_evidence_discovery_v5($db,$user,$binding,$role,$claim,'vp3_business_page_v5',
        in_array($role,['profile','marketing'],true),$catalog);
}

function vp3_business_reports_v5(PDO $db,array $user,array $binding,array &$coverage):array
{
    return vp3_evidence_reports_v5($db,$user,$binding,$coverage,VP3_BUSINESS_ROLES_V5,'vp3_business_page_v5');
}

function vp3_business_tables_v5(PDO $db,string ...$names):bool
{
    foreach($names as $table)if(!schema_metadata_table_exists($db,$table))return false;
    return true;
}

function vp3_business_rows_v5(PDO $db,string $sql,array $args):array
{
    $q=$db->prepare($sql);$q->execute($args);
    return $q->fetchAll(PDO::FETCH_ASSOC);
}

/** Only fixed vocabulary, counts and opaque references leave the reader. No executable action or authority. */
function vp3_business_report_v5(string $role,string $kind,array $proof,array $facts):array
{
    $report=['specialist'=>$role,'state'=>'ready','business_review'=>true,'source_kind'=>$kind,
        'source_revision'=>vp3_role_hash_v3($proof)]+$facts;
    return [vp3_role_hash_v3($report)=>$report];
}

function vp3_business_page_v5(PDO $db,array $user,array $binding,string $role,int $offset,array $stamp):array
{
    return vp3_evidence_private_page_v5($db,$user,$binding,$role,$offset,$stamp,
        static function(array $scope)use($db,$binding,$role,$offset){
            $now=new DateTimeImmutable('now',new DateTimeZone('UTC'));
            return match($role){
                'profile'=>vp3_business_profile_v5($db,$scope,$binding,$offset,$now),
                'commerce'=>vp3_business_commerce_v5($db,$scope,$binding,$offset,$now),
                'marketing'=>vp3_business_marketing_v5($db,$scope,$binding,$offset,$now),
                'advertising'=>vp3_business_advertising_v5($db,$scope,$binding,$offset,$now),
            };
        });
}

/** Measure a theme within a bounded window. Several messages from one thread provide one observation. */
function vp3_business_profile_v5(PDO $db,array $scope,array $binding,int $offset,DateTimeImmutable $now):array
{
    if(!vp3_business_tables_v5($db,'user_profiles','profile_agent_conversations','profile_agent_messages',
        'profile_agent_handoff_turns_pa3','profile_agent_handoff_conversations_pa3','profile_visit_sessions','user_blocks'))return ['unconfigured',[],0,[]];
    require_once __DIR__.'/agent-coordination-profile-v1.php';
    $fresh=vp3_coordination_profile_authority_v1($db,$scope,$binding);
    $owner=(int)$fresh['user']['id'];
    $rows=vp3_business_rows_v5($db,"SELECT t.id,t.conversation_id,t.version,t.state,t.conversation_epoch,
            h.mode,h.epoch,h.pickup_deadline_ms,h.delivery_until_ms,c.status,t.answer_message_id,t.last_owner_message_id,
            SUBSTR(m.message,1,1500) AS inquiry
        FROM profile_agent_handoff_turns_pa3 t
        JOIN user_profiles p ON p.user_id=t.owner_user_id AND p.is_public=1
            AND p.profile_agent_enabled=1 AND p.profile_agent_id=t.profile_agent_id
        JOIN user_agents a ON a.id=t.profile_agent_id AND a.owner_user_id=p.user_id AND a.is_active=1
        JOIN profile_visit_sessions v ON v.id=t.profile_session_id AND v.owner_user_id=t.owner_user_id
            AND COALESCE(v.visitor_user_id,0)=t.visitor_user_id
        JOIN profile_agent_conversations c ON c.owner_user_id=t.owner_user_id AND c.id=t.conversation_id
            AND c.profile_agent_id=t.profile_agent_id AND c.profile_session_id=t.profile_session_id
        JOIN profile_agent_handoff_conversations_pa3 h ON h.owner_user_id=c.owner_user_id AND h.conversation_id=c.id
        JOIN profile_agent_messages m ON m.conversation_id=c.id AND m.id=t.visitor_message_id AND m.sender_type='visitor'
        WHERE t.owner_user_id=? AND COALESCE(c.visitor_user_id,0)=t.visitor_user_id
            AND COALESCE(m.sender_user_id,0)=t.visitor_user_id AND t.transport='native'
            AND (t.visitor_user_id=0 OR (EXISTS(SELECT 1 FROM users guest WHERE guest.id=t.visitor_user_id AND guest.is_active=1)
                AND NOT EXISTS(SELECT 1 FROM user_blocks b
                WHERE (b.blocker_user_id=t.owner_user_id AND b.blocked_user_id=t.visitor_user_id)
                   OR (b.blocked_user_id=t.owner_user_id AND b.blocker_user_id=t.visitor_user_id))))
            AND c.status IN ('open','owner_joined') AND t.created_at>=? AND t.created_at<=?
        ORDER BY t.id DESC LIMIT 25 OFFSET ".max(0,$offset),
        [$owner,$now->modify('-30 days')->format('Y-m-d H:i:s'),$now->format('Y-m-d H:i:s')]);
    $threads=[];$messages=[];$proof=[];$waiting=[];$partial=false;
    foreach(array_slice($rows,0,24) as $row){
        $cid=(int)$row['conversation_id'];
        $hash=vp3_role_hash_v3($row);
        $proof[]=$hash;
        if((int)$row['conversation_epoch']!==(int)$row['epoch']){$partial=true;continue;}
        foreach(['delivery'=>'ship(?:ping|ped|s)?|deliver(?:y|ed|ies)?|pickup|arrival',
            'pricing'=>'price|pricing|cost|discount','availability'=>'available|availability|stock|restock'] as $theme=>$pattern){
            if(!preg_match('/\b(?:'.$pattern.')\b/i',(string)$row['inquiry']))continue;
            $threads[$theme][$cid]=true;$messages[$theme][]=$hash;
        }
        if(!empty($row['answer_message_id'])||!empty($row['last_owner_message_id']))continue;
        if($row['state']==='owner_requested'&&$row['mode']==='owner_waiting')$waiting[$cid]=$hash;
        if($row['mode']==='pending'){
            $until=(int)($row['pickup_deadline_ms']??$row['delivery_until_ms']);
            if($until<=(int)$now->format('Uv'))$partial=true;
        }
    }
    $reports=[];
    foreach($threads as $theme=>$sources){
        if(count($sources)<2)continue;
        $reports+=vp3_business_report_v5('profile','inquiry_theme',[$owner,$theme,$messages[$theme]],[
            'theme'=>$theme,'distinct_threads'=>count($sources),'messages'=>count($messages[$theme]),
            'window'=>'sample of recent public conversations within 30 days',
            'next'=>'Compare the public wording with current terms. These are threads, not verified distinct buyers.']);
    }
    if($waiting)$reports+=vp3_business_report_v5('profile','owner_turn',[$owner,$waiting],[
        'waiting_threads'=>count($waiting),'next'=>'Review unanswered owner requests in Profile. Keep the next turn with the owner.']);
    return vp3_evidence_page_v7($reports,$offset,count($rows)>24?$offset+24:0,$proof,!$partial);
}

/** Never infer inventory from an active flag. A local quantity is a constraint, not a reservation or an external stock guarantee. */
function vp3_business_offer_v5(PDO $db,int $owner,int $id):?array
{
    if(!vp3_business_tables_v5($db,'agent_commerce_products_v800','agent_commerce_product_bindings_v800','user_profiles'))return null;
    $rows=vp3_business_rows_v5($db,"SELECT p.id,p.owner_user_id,p.workspace_owner_user_id,p.is_active,p.title,p.description,
            p.payment_mode,p.provider_mode,p.price_cents,p.currency,p.fulfillment_type,p.metadata_json,p.updated_at,u.is_public,
            EXISTS(SELECT 1 FROM agent_commerce_product_bindings_v800 b WHERE b.product_id=p.id) AS bound
        FROM agent_commerce_products_v800 p JOIN user_profiles u ON u.user_id=p.owner_user_id
        WHERE p.owner_user_id=? AND p.id=? AND COALESCE(p.workspace_owner_user_id,0)=0",[$owner,$id]);
    $row=$rows[0]??null;
    if(!$row)return null;
    $meta=profile_commerce_metadata_v900($row);
    $eligible=!empty($row['is_public'])&&empty($row['bound'])&&profile_commerce_checkout_product_eligible_v900($row)
        &&!profile_commerce_private_listing_draft_v900($row);
    $zero=false;
    foreach(['stock_quantity','available_units','stock_on_hand'] as $field){
        if(array_key_exists($field,$meta)&&is_numeric($meta[$field])&&(float)$meta[$field]<=0)$zero=true;
    }
    return ['offer_key'=>vp3_role_hash_v3([$owner,$id]),'revision'=>vp3_role_hash_v3($row),
        'state'=>!$eligible?'ineligible':($zero?'stock_blocked':'terms_only'),
        'description_missing'=>trim((string)$row['description'])===''];
}

/** An explicit UTC promise plus the native checkout/payment chain is required to classify a missed commitment. */
function vp3_business_order_v5(PDO $db,array $order,DateTimeImmutable $now):array
{
    require_once __DIR__.'/profile-commerce-ops-v900.php';
    if(!profile_commerce_order_is_profile_v900($order)||$order['fulfillment_type']==='appointment')return [];
    $items=vp3_business_rows_v5($db,'SELECT id,product_id,fulfillment_status,terms_snapshot_json FROM agent_commerce_order_items_v800
        WHERE order_id=? ORDER BY id LIMIT 2',[(int)$order['id']]);
    $item=$items[0]??null;
    if(!$item||count($items)!==1||$item['fulfillment_status']==='fulfilled')return [];
    $review=$order['order_status']==='payment_review'||$item['fulfillment_status']==='review_required';
    $terms=json_decode((string)$order['terms_snapshot_json'],true);
    $line=json_decode((string)$item['terms_snapshot_json'],true);
    $due=$line['fulfillment_due_at']??$terms['fulfillment_due_at']??null;
    $when=is_string($due)?DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:sP',$due):false;
    $late=$when&&$when->format('c')===$due&&$when<=$now
        &&in_array($item['fulfillment_status'],['pending','processing'],true)
        &&(int)$order['amount_refunded_cents']===0;
    // A real pending item remains worth inspecting even if no deadline was
    // recorded. Do not invent a deadline from the payment or checkout clock.
    if(!$review&&!$late&&(!$when||$when->format('c')!==$due)&&in_array($item['fulfillment_status'],['pending','processing'],true)){
        return vp3_business_report_v5('commerce','fulfillment_terms',[$order,$item],[
            'case_key'=>vp3_role_hash_v3([(int)$order['owner_user_id'],'order',(int)$order['id']]),
            'next'=>'Check the seller’s terms and fulfillment record. No verified deadline establishes lateness.']);
    }
    if(!$review&&!$late)return [];
    $verified=false;
    if($late&&vp3_business_tables_v5($db,'profile_conversation_checkouts_pa5','agent_commerce_payments_v800','agent_commerce_checkout_attempts_v800')){
        $own=!$db->inTransaction();
        if($own)$db->beginTransaction();
        try{profile_commerce_verified_conversation_payment_pa5($db,$order,$item);$verified=true;}
        catch(RuntimeException $e){if($e->getCode()!==409)throw $e;}
        finally{if($own&&$db->inTransaction())$db->rollBack();}
    }
    $kind=$review?'payment_review':($verified?'overdue_fulfillment':'unverified_promise');
    return vp3_business_report_v5('commerce',$kind,[$order,$item,$verified],[
        'case_key'=>vp3_role_hash_v3([(int)$order['owner_user_id'],'order',(int)$order['id']]),
        'customer_decision'=>$review||$verified,'due_epoch'=>$late?$when->getTimestamp():null,
        'next'=>match($kind){
            'overdue_fulfillment'=>'Review the overdue paid item with the seller. Do not promise a new delivery date.',
            'payment_review'=>'Check the payment review before any fulfillment.',
            default=>'Verify the recorded deadline and payment chain before treating a delivery as overdue.',
        }]);
}

/** Only exact Profile checkout lineage and completed payment receipts can
 * turn a private refund observation into a question. Never authorize a refund. */
function vp3_business_refund_payment_v5(PDO $db,array $order):bool
{
    require_once __DIR__.'/profile-commerce-ops-v900.php';
    if(($order['payment_status']??null)!=='paid'||!empty($order['cancelled_at'])||!empty($order['refunded_at'])
        ||in_array($order['order_status']??null,['cancelled','refunded','failed','payment_review'],true)
        ||(int)$order['amount_refunded_cents']!==0||(int)$order['total_cents']!==(int)$order['amount_paid_cents']
        ||!vp3_business_tables_v5($db,'agent_commerce_order_items_v800','profile_conversation_checkouts_pa5',
            'agent_commerce_payments_v800','agent_commerce_checkout_attempts_v800'))return false;
    $own=!$db->inTransaction();
    if($own)$db->beginTransaction();
    try{
        $items=vp3_business_rows_v5($db,'SELECT product_id FROM agent_commerce_order_items_v800
            WHERE order_id=? ORDER BY id LIMIT 2',[(int)$order['id']]);
        return count($items)===1&&profile_commerce_verified_conversation_payment_pa5($db,$order,$items[0])>0;
    }catch(RuntimeException $e){
        if($e instanceof PDOException||$e->getCode()!==409)throw $e;
        return false;
    }finally{if($own&&$db->inTransaction())$db->rollBack();}
}

/** Each domain gets its own bounded slice. Old orders cannot displace current requests or the next catalog page. */
function vp3_business_commerce_v5(PDO $db,array $scope,array $binding,int $offset,DateTimeImmutable $now):array
{
    $orders=vp3_business_tables_v5($db,'agent_commerce_orders_v800');
    $products=vp3_business_tables_v5($db,'agent_commerce_products_v800');
    if(!$orders&&!$products)return ['unconfigured',[],0,[]];
    require_once __DIR__.'/agent-initiative-product-context-v1.php';
    $scope=vp3_initiative_product_capabilities_scope_v1($db,$scope,$binding);
    $owner=(int)$scope['user']['id'];$reports=[];$proof=[];$more=false;$partial=!$products||!$orders;
    if($orders){
        require_once __DIR__.'/profile-commerce-refund-requests-v1100.php';
        // Keep the newest two requests visible even while a large catalog or
        // fulfillment backlog is several pages deep. Rotate the remaining six.
        $requests=profile_commerce_request_page_v1100($db,$owner,$offset?2:9,0,true);
        if($offset>0&&count($requests)===2){
            $tail=profile_commerce_request_page_v1100($db,$owner,7,2+6*intdiv($offset,8),true);
            $requests=array_values(array_column([...$requests,...$tail],null,'id'));
        }
        $more=count($requests)>8;
        foreach(array_slice($requests,0,8) as $order){
            if((int)$order['workspace_owner_user_id']>0||$order['fulfillment_type']==='appointment')continue;
            $request=$order['refund_request'];$proof[]=vp3_role_hash_v3([$request,$order['id']]);
            $clock=DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:sP',$request['requested_at']);
            if(!$clock||$clock->format('c')!==$request['requested_at']||$clock>$now||!preg_match('/^[a-f0-9]{32}$/D',$request['request_id'])){
                $partial=true;continue;
            }
            $pending=$request['status']==='pending';
            $balance=(int)$order['amount_paid_cents']-(int)$order['amount_refunded_cents'];
            $decision=$pending&&$balance>0&&$request['requested_amount_cents']===$balance;
            $confirmed=$decision&&vp3_business_refund_payment_v5($db,$order);
            $reports+=vp3_business_report_v5('commerce',$decision?'refund_request':'refund_reconciliation',
                [$owner,$order['id'],$request['request_id'],$clock->getTimestamp(),$request['status'],$request['requested_amount_cents'],
                    $order['amount_paid_cents'],$order['amount_refunded_cents'],$order['payment_status']],[
                'case_key'=>vp3_role_hash_v3([$owner,'request',$request['request_id']]),'request_epoch'=>$clock->getTimestamp(),
                'request_state'=>$request['status'],'customer_decision'=>$decision,
                ...($confirmed?['verified_payment'=>true]:[]),
                'next'=>$decision?'Review the buyer request in the seller refund list. No refund has been authorized by this review.'
                    :'Reconcile the request with the payment and refund receipts. Submission does not establish settlement.']);
        }
        if(vp3_business_tables_v5($db,'agent_commerce_order_items_v800')){
            $rows=vp3_business_rows_v5($db,"SELECT id,owner_user_id,order_status,fulfillment_type,metadata_json,terms_snapshot_json,
                amount_paid_cents,amount_refunded_cents,amount_due_cents,total_cents,payment_status,currency,connection_id
                FROM agent_commerce_orders_v800 WHERE owner_user_id=? AND COALESCE(workspace_owner_user_id,0)=0
                AND cancelled_at IS NULL AND refunded_at IS NULL AND payment_status='paid'
                AND order_status NOT IN ('cancelled','refunded','fulfilled','failed') AND fulfillment_type<>'appointment'
                ORDER BY id LIMIT 9 OFFSET ".max(0,$offset),[$owner]);
            $more=$more||count($rows)>8;
            foreach(array_slice($rows,0,8) as $order){
                $proof[]=vp3_role_hash_v3($order);
                $reports+=vp3_business_order_v5($db,$order,$now);
            }
        }else $partial=true;
    }
    if($products){
        $rows=vp3_business_rows_v5($db,"SELECT id FROM agent_commerce_products_v800 WHERE owner_user_id=?
            AND COALESCE(workspace_owner_user_id,0)=0 AND is_active=1 ORDER BY id LIMIT 9 OFFSET ".max(0,$offset),[$owner]);
        $more=$more||count($rows)>8;
        foreach(array_slice($rows,0,8) as $row){
            $offer=vp3_business_offer_v5($db,$owner,(int)$row['id']);
            if(!$offer){$partial=true;continue;}
            $proof[]=$offer['revision'];
            if($offer['state']==='ineligible'||($offer['state']==='terms_only'&&!$offer['description_missing']))continue;
            $reports+=vp3_business_report_v5('commerce','offer_review',$offer,[
                'offer_key'=>$offer['offer_key'],'offer_state'=>$offer['state'],
                'next'=>$offer['state']==='stock_blocked'?'Verify reservations and available inventory before promoting this offer.'
                    :'Check the missing description against current terms before suggesting copy. Stock is unverified.']);
        }
    }
    return vp3_evidence_page_v7($reports,$offset,$more?$offset+8:0,[$proof,array_keys($reports)],!$partial);
}

/** Compare two complete local weeks for the exact published creative. Unknown attribution never becomes zero. */
function vp3_business_marketing_v5(PDO $db,array $scope,array $binding,int $offset,DateTimeImmutable $now):array
{
    if(!vp3_business_tables_v5($db,'agent_promotion_publications_v1','agent_commerce_promotions_v1'))return ['unconfigured',[],0,[]];
    require_once __DIR__.'/profile-commerce-followthrough-v1.php';
    $owner=(int)$scope['user']['id'];
    $rows=vp3_business_rows_v5($db,"SELECT p.publication_id,p.product_id,m.publication_revision FROM agent_promotion_publications_v1 p
        JOIN agent_commerce_promotions_v1 m ON p.owner_user_id=m.owner_user_id AND p.promotion_id=m.id AND p.product_id=m.product_id
            AND p.publication_id=m.public_key AND m.status='published' AND m.agent_id=p.agent_id AND m.conversation_id=p.conversation_id
        WHERE p.owner_user_id=? AND p.agent_id=? AND p.conversation_id=? ORDER BY p.publication_id LIMIT 2 OFFSET ".max(0,$offset),
        [$owner,$scope['agent_id'],$scope['conversation_id']]);
    if(!$rows)return [$offset?'limited':'ready',[],0,[]];
    $row=$rows[0];$next=count($rows)>1?$offset+1:0;
    try{
        $period=vp3_profile_commerce_followthrough_v1($db,$scope,['publication_id'=>$row['publication_id'],'period'=>7],$now);
    }catch(RuntimeException $error){
        if(!in_array($error->getCode(),[404,409,422],true))throw $error;
        return ['limited',[],$next,[]];
    }
    $offer=vp3_business_offer_v5($db,$owner,(int)$row['product_id']);
    if(!$offer||$offer['state']!=='terms_only')return ['limited',[],$next,[$offer['revision']??null]];
    $metrics=[];$observed=false;
    foreach($period['metrics'] as $metric){
        if(!in_array($metric['key'],['recorded_cta_clicks','verified_checkout_openings','verified_paid_orders','verified_refunded_orders'],true))continue;
        foreach(['current','previous'] as $part){
            $point=$metric[$part];
            $value=($point['coverage']??null)==='complete'?($point['value']??null):null;
            $metrics[$metric['key']][$part]=is_int($value)&&$value>=0?$value:null;
            if($value>0)$observed=true;
        }
    }
    $proof=[$row,$offer,$period['revision'],$metrics];
    $reports=$observed?vp3_business_report_v5('marketing','published_offer',$proof,[
        'offer_key'=>$offer['offer_key'],'channel'=>'Profile publication','period_days'=>7,'metrics'=>$metrics,
        'next'=>'Compare both completed periods. Check exposure, audience permission, wording and stock before attributing a change. '
            .'Clicks do not prove sales. Leave the campaign unchanged unless evidence supports a private revision.']):[];
    return vp3_evidence_page_v7($reports,$offset,$next,[vp3_role_hash_v3($proof)],$period['coverage']==='ready');
}

/** Read the native revision ledger, never the test-placement, authorization or delivery path. */
function vp3_business_advertising_v5(PDO $db,array $scope,array $binding,int $offset,DateTimeImmutable $now):array
{
    if(!vp3_business_tables_v5($db,'vp3_ad_campaigns_v1','vp3_ad_budgets','vp3_ad_holds','vp3_ad_budget_notices',
        'vp3_ad_wallets','vp3_ad_placements','vp3_ad_events','vp3_ad_offers','vp3_aff_orders'))return ['unconfigured',[],0,[]];
    require_once __DIR__.'/ad-budget-alerts.php';
    vp3_private_owner_chat_scope_v1($db,$scope['user'],$scope['agent_id'],$scope['conversation_id']);
    $owner=(int)$scope['user']['id'];$day=ad_utc_day($now->getTimestamp());
    $rows=vp3_business_rows_v5($db,"SELECT b.*,c.revision,c.product_id,c.ppr,c.ppc,c.brief,w.balance,w.notice_tier,
            d.period AS daily_period,d.tier AS daily_tier,l.tier AS lifetime_tier
        FROM vp3_ad_campaigns_v1 c JOIN vp3_ad_budgets b ON b.campaign=c.id
        LEFT JOIN vp3_ad_wallets w ON w.brand=c.owner_user_id
        LEFT JOIN vp3_ad_budget_notices d ON d.campaign=c.id AND d.scope_kind='daily'
        LEFT JOIN vp3_ad_budget_notices l ON l.campaign=c.id AND l.scope_kind='lifetime'
        WHERE c.owner_user_id=? AND c.status='active' AND b.paused=0
        AND NOT EXISTS(SELECT 1 FROM vp3_ad_holds h WHERE h.campaign=c.id)
        ORDER BY c.id LIMIT 5 OFFSET ".max(0,$offset),[$owner]);
    $reports=[];$proof=[];$more=count($rows)>4;$partial=false;
    $funds=$rows?ad_funds_alert($db,$owner,false):null;
    foreach(array_slice($rows,0,4) as $row){
        $proof[]=vp3_role_hash_v3($row);
        $offer=null;
        if($row['product_id']!==null){
            $offer=vp3_business_offer_v5($db,$owner,(int)$row['product_id']);
            if(!$offer||$offer['state']!=='terms_only'){$partial=true;continue;}
        }
        $inventory=ad_revision_stock_v5($db,$owner,$row['campaign'],(int)$row['revision']);
        $proof[]=vp3_role_hash_v3($inventory);
        if($inventory['state']==='unavailable'){$partial=true;continue;}
        $cost=ad_delivery_cost((int)$row['ppr'],(int)$row['ppc']);
        $stats=ad_revision_performance($db,$owner,$row['campaign'],(int)$row['revision']);
        $performance=array_intersect_key($stats,array_flip(['renders','ad_clicks','spend','orders','refunded_orders']));
        $notice=ad_budget_alert_item($row,$day);
        $noticeProof=[$day,$row['daily_period'],$row['daily_tier'],$row['lifetime_tier'],$row['notice_tier']];
        $record=[$owner,$row,$offer,$inventory,$performance,$noticeProof,$notice['limits']??null,$funds['tier']??null];
        $proof[]=vp3_role_hash_v3($record);
        // Native alerts already own the entire low-balance or cap decision. A review cannot acknowledge or repeat them.
        if($notice||$funds||$row['balance']===null||$cost<=0||(int)$row['balance']<$cost||ad_budget_blockers($row,$cost,$day))continue;
        if($stats['renders']<1||$stats['spend']<1)continue;
        $today=(int)$row['day_start']===$day?(int)$row['day_spent']:0;
        $reports+=vp3_business_report_v5('advertising','paid_exposure',$record,[
            'campaign_key'=>vp3_role_hash_v3([$owner,$row['campaign']]),'revision'=>(int)$row['revision'],
            'offer_key'=>$offer['offer_key']??null,'inventory'=>$inventory['state'],'measured'=>$performance,
            'daily_remaining_cents'=>$row['daily_cap']!==null?(int)$row['daily_cap']-$today:null,
            'lifetime_remaining_cents'=>$row['lifetime_cap']!==null?(int)$row['lifetime_cap']-(int)$row['spent']:null,
            'next'=>'Review paid renders and attributed clicks for this revision. Check audience and artwork rights before any change. '
                .'Do not treat prepaid funds as spend, alerts as recommendations or attributed orders as confirmed payments.']);
    }
    return vp3_evidence_page_v7($reports,$offset,$more?$offset+4:0,$proof,!$partial);
}
