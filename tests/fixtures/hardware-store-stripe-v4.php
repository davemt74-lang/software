<?php
declare(strict_types=1);

function hsp_check(bool $ok,string $label):void{if(!$ok)throw new RuntimeException($label);$GLOBALS['checks']++;}
function hsp_reject(callable $work,string $label,?int $code=null):void
{
    try{$work();}catch(Throwable $error){hsp_check($code===null||$error->getCode()===$code,$label.' ('.get_class($error).' '.$error->getCode().': '.$error->getMessage().')');return;}
    throw new RuntimeException($label.' unexpectedly succeeded');
}
function hsp_id():string{return 'b2000000-0000-4000-8000-'.str_pad((string)$GLOBALS['sequence']++,12,'0',STR_PAD_LEFT);}
function hsp_request(PDO $pdo,array $user,string $action,array $data=[]):array{return vp3_hardware_store_request_v1($pdo,$user,['owner_id'=>(int)$user['id'],'action'=>$action]+$data);}
function hsp_shipping():array{return ['name'=>'Buyer Example','line1'=>'120 Test Lane','line2'=>'','city'=>'Phoenix','region'=>'AZ','postal_code'=>'85020','country'=>'US'];}
function hsp_order(PDO $pdo,array $buyer,string $product,int $quantity=1):array
{
    $cart=vp3_hardware_store_cart_v1($pdo,(int)$buyer['id']);
    $cart=hsp_request($pdo,$buyer,'cart_set',['expected_revision'=>$cart['revision'],'items'=>[['product_id'=>$product,'quantity'=>$quantity]]])['cart'];
    $review=hsp_request($pdo,$buyer,'cart_review',['shipping'=>hsp_shipping(),'email'=>'buyer@example.test'])['review'];
    hsp_check($review['can_checkout'],'Fixture order is eligible through the actual server-side review');
    return vp3_hardware_store_prepare_order_v1($pdo,$buyer,['cart_revision'=>$cart['revision'],'review_hash'=>$review['hash'],'shipping'=>hsp_shipping(),
        'email'=>'buyer@example.test','request_id'=>hsp_id(),'terms_accepted'=>true]);
}
function hsp_stock(PDO $pdo,string $id):array{$row=vp3_hardware_store_product_row_v1($pdo,$id);return ['on_hand'=>(int)$row['stock_on_hand'],'reserved'=>(int)$row['stock_reserved']];}
function hsp_event(array $session,string $id,string $type='checkout.session.completed'):string
{
    unset($session['_items'],$session['_refunded'],$session['_disputed']);return json_encode(['id'=>'evt_'.$id,'object'=>'event','type'=>$type,'livemode'=>($session['livemode']??false),'data'=>['object'=>$session]],JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES);
}
function hsp_signature(string $raw,?int $at=null):string{$at??=time();return 't='.$at.',v1='.hash_hmac('sha256',$at.'.'.$raw,$GLOBALS['config']['hardware_store']['stripe_webhook_secret']);}
function hsp_deliver(PDO $pdo,string $raw,callable $transport):array{return vp3_hardware_store_webhook_v1($pdo,$raw,hsp_signature($raw),$transport);}

/** Provider behavior is independent of the store's reconciliation implementation. */
final class HardwareStripeFixtureV1
{
    public array $calls=[],$sessions=[],$keys=[];
    public bool $loseNextCreate=false,$loseNextExpiry=false,$failNextExpiry=false;
    public function __construct(private PDO $pdo){}
    public function __invoke(string $method,string $path,array $params=[],string $idempotencyKey=''):array
    {
        hsp_check(!$this->pdo->inTransaction(),'Provider I/O happens outside local database transactions');
        $this->calls[]=['method'=>$method,'path'=>$path,'params'=>$params,'key'=>$idempotencyKey];
        if($method==='POST'&&$path==='checkout/sessions'){
            if(isset($this->keys[$idempotencyKey])){
                $stored=$this->keys[$idempotencyKey];
                if($stored['params']!==$params)throw new RuntimeException('Provider rejects changed parameters for the same idempotency key.');
                $id=$stored['id'];
            }else{
                $id='cs_test_'.substr(hash('sha256',$idempotencyKey),0,30);$subtotal=0;$items=[];
                foreach($params['line_items'] as $index=>$item){
                    $price=$item['price_data'];$quantity=$item['quantity'];$amount=$quantity*$price['unit_amount'];$subtotal+=$amount;
                    $items[]=['id'=>'li_'.$index,'quantity'=>$quantity,'amount_subtotal'=>$amount,'amount_total'=>$amount,'currency'=>$price['currency'],
                        'price'=>['id'=>'price_'.$index,'currency'=>$price['currency'],'unit_amount'=>$price['unit_amount'],
                            'product'=>['id'=>'prod_'.$index]+$price['product_data']]];
                }
                $shipping=$params['shipping_options'][0]['shipping_rate_data']['fixed_amount']['amount'];
                $this->sessions[$id]=['id'=>$id,'object'=>'checkout.session','mode'=>'payment','status'=>'open','payment_status'=>'unpaid','livemode'=>vp3_hardware_store_payment_config_v1()['live'],
                    'url'=>'https://checkout.stripe.com/c/pay/'.$id,'metadata'=>$params['metadata'],'client_reference_id'=>$params['client_reference_id'],
                    'currency'=>$items[0]['currency'],'amount_subtotal'=>$subtotal,'amount_total'=>$subtotal+$shipping,
                    'total_details'=>['amount_shipping'=>$shipping,'amount_tax'=>0,'amount_discount'=>0],
                    'automatic_tax'=>['enabled'=>$params['automatic_tax']['enabled'],'status'=>$params['automatic_tax']['enabled']?'complete':null],
                    'shipping_details'=>['name'=>'Buyer Example','address'=>['line1'=>'120 Test Lane','line2'=>null,'city'=>'Phoenix','state'=>'AZ','postal_code'=>'85020','country'=>'US']],
                    'payment_intent'=>null,'expires_at'=>$params['expires_at'],'_items'=>$items];
                $this->keys[$idempotencyKey]=['params'=>$params,'id'=>$id];
            }
            if($this->loseNextCreate){$this->loseNextCreate=false;throw new RuntimeException('Fixture: provider accepted the request but the response was lost.');}
            $session=$this->sessions[$id];unset($session['_items']);return $session;
        }
        if($method==='GET'&&preg_match('#^checkout/sessions/(cs_test_[a-f0-9]+)(/line_items)?$#',$path,$m)){
            $session=$this->sessions[$m[1]]??throw new RuntimeException('Fixture session does not exist.');
            if(!empty($m[2]))return ['object'=>'list','data'=>$session['_items'],'has_more'=>false];
            unset($session['_items']);return $session;
        }
        if($method==='GET'&&str_starts_with($path,'payment_intents/')){
            $id=substr($path,strlen('payment_intents/'));
            foreach($this->sessions as $session)if($session['payment_intent']===$id)return $this->payment($session['id']);
            throw new RuntimeException('Fixture payment does not exist.');
        }
        if($method==='POST'&&preg_match('#^checkout/sessions/(cs_test_[a-f0-9]+)/expire$#',$path,$m)){
            if($this->sessions[$m[1]]['status']!=='open')throw new RuntimeException('Only open sessions can be expired.');
            if($this->failNextExpiry){$this->failNextExpiry=false;throw new RuntimeException('Fixture: provider did not receive the expiry request.');}
            $this->sessions[$m[1]]['status']='expired';
            if($this->loseNextExpiry){$this->loseNextExpiry=false;throw new RuntimeException('Fixture: provider expired the session but response was lost.');}
            $session=$this->sessions[$m[1]];unset($session['_items']);return $session;
        }
        throw new RuntimeException('Unexpected provider operation: '.$method.' '.$path);
    }
    public function paid(string $id,int $tax=0):void
    {
        $s=&$this->sessions[$id];$s['status']='complete';$s['payment_status']='paid';$s['payment_intent']='pi_'.substr(hash('sha256',$id),0,24);
        $s['total_details']['amount_tax']=$tax;$s['amount_total']=$s['amount_subtotal']+$s['total_details']['amount_shipping']+$tax;
    }
    public function posts():array{return array_values(array_filter($this->calls,static fn(array $c):bool=>$c['method']==='POST'));}
    public function payment(string $sessionId):array
    {
        $s=$this->sessions[$sessionId];$id=$s['payment_intent'];$total=$s['amount_total'];
        return ['id'=>$id,'object'=>'payment_intent','status'=>'succeeded','amount'=>$total,'amount_received'=>$total,'currency'=>$s['currency'],'livemode'=>$s['livemode'],'metadata'=>$s['metadata'],
            'latest_charge'=>['id'=>'ch_'.substr(hash('sha256',$id),0,24),'object'=>'charge','payment_intent'=>$id,'amount'=>$total,'currency'=>$s['currency'],'livemode'=>$s['livemode'],'paid'=>true,'captured'=>true,
                'amount_refunded'=>(int)($s['_refunded']??0),'disputed'=>(bool)($s['_disputed']??false),'metadata'=>$s['metadata']]];
    }
}
