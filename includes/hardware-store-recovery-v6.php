<?php
declare(strict_types=1);

/** An existing verified purchase can retain device access during a credit review.
 * Disputes, late payments, full reversals and return authorizations stay separate. */
function vp3_store_case_v6(PDO $pdo,string $id):array
{
    $q=$pdo->prepare('SELECT * FROM vp3_store_cases_v6 WHERE order_id=?');$q->execute([$id]);
    return $q->fetch(PDO::FETCH_ASSOC)?:['dispute_id'=>'','dispute_status'=>'','approved_cents'=>0];
}

function vp3_store_case_state_v6(PDO $pdo,array $order,array $stored,array $proof,?array $event):array
{
    $id=$order['id'];$case=vp3_store_case_v6($pdo,$id);
    $old=$case['dispute_status'];$status=$old;$ref=$case['dispute_id'];
    $dispute=$event['dispute']??null;
    if($dispute){
        $next=$dispute['status'];
        // A delayed opening event for the same dispute must not undo a final decision.
        if($ref!==$dispute['id']||!in_array($old,['won','lost'],true)){
            $ref=$dispute['id'];$status=$next;
        }
    }elseif($proof['disputed']&&$status==='')$status='open';
    $blocked=in_array($status,['open','lost'],true);
    $credit=max((int)$stored['refunded_cents'],$proof['refunded_cents']);
    if($status!==$old||$ref!==$case['dispute_id']||$credit>0&&!isset($case['order_id'])){
        if(isset($case['order_id']))$pdo->prepare('UPDATE vp3_store_cases_v6 SET dispute_id=?,dispute_status=?,updated_at=? WHERE order_id=?')->execute([$ref,$status,time(),$id]);
        else $pdo->prepare('INSERT INTO vp3_store_cases_v6(dispute_id,dispute_status,updated_at,order_id) VALUES(?,?,?,?)')->execute([$ref,$status,time(),$id]);
        if($old!==$status)vp3_hardware_store_event_v1($pdo,$id,0,'dispute_updated',['status'=>$status]);
    }
    $eligible=!$blocked&&$credit<=$case['approved_cents']&&$credit<$proof['total_cents']
        &&$order['fulfillment_status']!=='cancelled'&&$order['paid_at']&&$order['stripe_payment_id']
        &&vp3_dispatch_rows_v4($pdo,"SELECT 1 FROM vp3_hardware_store_events_v1 WHERE order_id=? AND event_type='payment_verified'",[$id]);
    return [$blocked,$eligible,$credit];
}

function vp3_store_finances_v6(PDO $pdo,string $id):array
{
    $case=vp3_store_case_v6($pdo,$id);
    $pay=vp3_hardware_store_payment_row_v1($pdo,$id);
    $rows=vp3_dispatch_rows_v4($pdo,'SELECT id,unit_id,amount,state,created_at FROM vp3_store_refunds_v6 WHERE order_id=? ORDER BY created_at DESC',[$id]);
    foreach($rows as &$r)$r['amount']=(int)$r['amount'];
    return ['refunded'=>(int)($pay['refunded_cents']??0),'approved'=>(int)$case['approved_cents'],
        'dispute'=>$case['dispute_status'],'refunds'=>$rows];
}

function vp3_store_refresh_charge_v6(PDO $pdo,array $row,callable $transport):void
{
    $attempt=vp3_hardware_store_payment_row_v1($pdo,$row['id']);
    if(!$attempt||!$attempt['session_id']||!vp3_hardware_store_payment_ready_v1()||
        !hash_equals($attempt['credential_sha256'],hash('sha256',vp3_hardware_store_payment_config_v1()['key'])))
        throw new RuntimeException('Verify the original Store payment connection.',409);
    $session=$transport('GET','checkout/sessions/'.rawurlencode($attempt['session_id']),[],'');
    if(($session['payment_status']??null)!=='paid')throw new RuntimeException('A paid checkout must be verified first.',409);
    vp3_hardware_store_reconcile_session_v1($pdo,$row,$attempt,$session,$transport);
}

function vp3_store_money_v6(PDO $pdo,array $user,string $action,array $d,?callable $transport=null):array
{
    if($pdo->inTransaction())throw new LogicException('Payment review must run outside a transaction.');
    $live=vp3_hardware_store_scope_v1($pdo,$user,true);
    $id=vp3_hardware_id_v1($d['id']??null);$order=vp3_hardware_store_order_row_v1($pdo,$id);
    if($order['kind']!=='purchase'||vp3_store_test_order_v1($pdo,$order)||!$order['stripe_payment_id']||!$order['paid_at'])throw new RuntimeException('No verified charge for this order.',409);
    $transport??='billing_stripe_request';
    if(($d['confirmed']??false)!==true)throw new InvalidArgumentException('Confirm this payment action.');
    vp3_store_refresh_charge_v6($pdo,$order,$transport);
    $ref=vp3_hardware_store_atomic_v1($pdo,static function()use($pdo,$live,$id,$d,$action){
        $admin=vp3_hardware_store_scope_v1($pdo,$live,true);
        $row=vp3_hardware_store_order_row_v1($pdo,$id,true);
        $finance=vp3_store_finances_v6($pdo,$id);
        $credit=$finance['refunded'];
        if($action==='refund_check'){
            $key=vp3_hardware_id_v1($d['request_id']??null);
            return vp3_dispatch_rows_v4($pdo,'SELECT * FROM vp3_store_refunds_v6 WHERE order_id=? AND id=?',[$id,$key])[0]??throw new RuntimeException('Unknown refund.',404);
        }
        $reason=vp3_hardware_text_v1($d['reason']??null,300,true);
        $pending=array_filter($finance['refunds'],fn($x)=>in_array($x['state'],['requested','pending'],true));
        if($action==='refund_issue'){
            $key=vp3_hardware_id_v1($d['request_id']??null);
            $unit=isset($d['unit_id'])?vp3_hardware_id_v1($d['unit_id']):null;
            $amount=vp3_hardware_store_int_v1($d['amount']??null,1,(int)$row['total_cents'],'refund amount');
            $existing=vp3_dispatch_rows_v4($pdo,'SELECT * FROM vp3_store_refunds_v6 WHERE id=?',[$key])[0]??null;
            if($existing){
                if($existing['order_id']!==$id||$existing['unit_id']!==$unit||$amount!==(int)$existing['amount']||$existing['reason']!==$reason)
                    throw new RuntimeException('This refund reference is already used.',409);
                return $existing;
            }
        }
        if(($d['expected_revision']??null)!==(int)$row['revision']||$pending||
            in_array($finance['dispute'],['open','lost'],true)||$credit>=(int)$row['total_cents'])
            throw new RuntimeException('Reload the order and check pending refunds or disputes.',409);
        if($action==='credit_review'){
            if($row['payment_status']!=='review_required'||$row['fulfillment_status']==='cancelled'||!$credit||
                ($d['credit']??null)!==$credit||
                !vp3_dispatch_rows_v4($pdo,"SELECT 1 FROM vp3_hardware_store_events_v1 WHERE order_id=? AND event_type='payment_verified'",[$id]))
                throw new RuntimeException('Only a verified partial credit can be accepted.',409);
            $pdo->prepare('UPDATE vp3_store_cases_v6 SET approved_cents=?,updated_at=? WHERE order_id=?')->execute([$credit,time(),$id]);
            $pdo->prepare("UPDATE vp3_hardware_store_orders_v1 SET payment_status='paid',revision=revision+1,updated_at=? WHERE id=?")->execute([time(),$id]);
            vp3_hardware_store_event_v1($pdo,$id,(int)$admin['id'],'credit_accepted',['refunded_cents'=>$credit,'note'=>$reason]);
            return null;
        }
        if($action!=='refund_issue'||$amount>$row['total_cents']-$credit)throw new InvalidArgumentException('Refund exceeds the remaining payment.');
        if($unit){
            $piece=vp3_store_pieces_v6($row)[$unit]??throw new InvalidArgumentException('Choose an item on this order.');
            $prior=array_sum(array_column(array_filter($finance['refunds'],fn($r)=>$r['unit_id']===$unit&&$r['state']==='succeeded'),'amount'));
            if($amount>$piece['amount']-$prior)throw new InvalidArgumentException('Refund exceeds this item’s remaining price.');
        }
        $pdo->prepare("INSERT INTO vp3_store_refunds_v6(id,order_id,unit_id,actor_id,amount,reason,state,created_at,updated_at) VALUES(?,?,?,?,?,?,'requested',?,?)")
            ->execute([$key,$id,$unit,$admin['id'],$amount,$reason,time(),time()]);
        $pdo->prepare('UPDATE vp3_hardware_store_orders_v1 SET revision=revision+1,updated_at=? WHERE id=?')->execute([time(),$id]);
        return vp3_dispatch_rows_v4($pdo,'SELECT * FROM vp3_store_refunds_v6 WHERE id=?',[$key])[0];
    });
    if($ref&&in_array($ref['state'],['requested','pending'],true)){
        $key=$ref['id'];$payment=$order['stripe_payment_id'];
        $receipt=$ref['reference_id']?:($action==='refund_check'?($d['receipt']??''):'');
        if($receipt!==''){
            if(!is_string($receipt)||!preg_match('/^re_[A-Za-z0-9_]{1,157}$/D',$receipt))throw new InvalidArgumentException('Enter the original Stripe refund ID.');
            $result=$transport('GET','refunds/'.rawurlencode($receipt),[],'');
            if(($result['id']??null)!==$receipt)throw new RuntimeException('Unexpected refund reference.',409);
        }else{
            // A replay is safe only inside the provider's idempotency window.
            if(time()-(int)$ref['created_at']>=82800)throw new RuntimeException('Enter the matching Stripe refund ID to verify this request. No new refund was sent.',409);
            $result=$transport('POST','refunds',['payment_intent'=>$payment,'amount'=>(int)$ref['amount'],
                'metadata'=>['vp3_refund_id'=>$key,'vp3_order_id'=>$id]],'vp3-store-refund-'.$key);
        }
        if(($result['object']??null)!=='refund'||!preg_match('/^re_[A-Za-z0-9_]+$/D',$result['id']??'')||($result['payment_intent']??null)!==$payment||
            ($result['metadata']['vp3_order_id']??null)!==$id||($result['metadata']['vp3_refund_id']??null)!==$key||($result['currency']??null)!==$order['currency']||
            ($result['amount']??null)!==(int)$ref['amount'])throw new RuntimeException('The refund receipt needs review.',409);
        $state=match($result['status']??''){'succeeded'=>'succeeded','failed','canceled'=>'failed',default=>'pending'};
        vp3_store_refresh_charge_v6($pdo,$order,$transport);
        vp3_hardware_store_atomic_v1($pdo,static function()use($pdo,$id,$key,$ref,$result,$state){
            vp3_hardware_store_order_row_v1($pdo,$id,true);
            $q=$pdo->prepare("UPDATE vp3_store_refunds_v6 SET state=?,reference_id=?,updated_at=? WHERE id=? AND state IN ('requested','pending') AND (reference_id IS NULL OR reference_id=?)");
            $q->execute([$state,$result['id'],time(),$key,$result['id']]);
            if($q->rowCount()&&$state!=='pending'){
                $pdo->prepare('UPDATE vp3_hardware_store_orders_v1 SET revision=revision+1,updated_at=? WHERE id=?')->execute([time(),$id]);
                vp3_hardware_store_event_v1($pdo,$id,(int)$ref['actor_id'],'refund_'.$state,['refunded_cents'=>(int)$ref['amount'],'unit_id'=>$ref['unit_id']]);
            }
        });
    }
    vp3_hardware_store_scope_v1($pdo,$live,true);
    return ['order'=>vp3_hardware_store_order_view_v1($pdo,vp3_hardware_store_order_row_v1($pdo,$id))];
}
