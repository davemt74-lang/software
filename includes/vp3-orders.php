<?php
declare(strict_types=1);
require_once __DIR__.'/vp3-bundles.php';

/**
 * Private Phase 4 order register. The authenticated seller operates a test
 * merchant only. The existing carts, processors, catalogs and accounts never
 * write here. Vp3Dispatch runs every request under one BEGIN IMMEDIATE lock.
 * Confirming a charge authorizes handoff only. The recipient claims separately.
 */
final class Vp3Orders
{
    use Vp3Bundles;

    public static function install(PDO $db): void
    {
        $db->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS test_orders (
                id TEXT PRIMARY KEY, store TEXT NOT NULL, seller TEXT NOT NULL, edition TEXT NOT NULL,
                request TEXT NOT NULL, basket TEXT NOT NULL, offer TEXT NOT NULL, snapshot TEXT NOT NULL,
                merchant TEXT NOT NULL, currency TEXT NOT NULL, total INTEGER NOT NULL CHECK(total>=0),
                free INTEGER NOT NULL, register_id TEXT, status TEXT NOT NULL, settled INTEGER,
                charge TEXT UNIQUE, created INTEGER NOT NULL, UNIQUE(store,seller,request)
            );
            CREATE INDEX IF NOT EXISTS test_orders_edition ON test_orders(store,edition,created);
            CREATE TABLE IF NOT EXISTS test_positions (
                order_id TEXT NOT NULL, line TEXT NOT NULL, ordinal INTEGER NOT NULL CHECK(ordinal>0),
                kind TEXT NOT NULL, unit TEXT NOT NULL, run TEXT, slot INTEGER, price INTEGER NOT NULL,
                recipient_role TEXT NOT NULL, method TEXT, parcel TEXT, dispatched INTEGER, refund INTEGER,
                hold TEXT, PRIMARY KEY(order_id,line,ordinal), UNIQUE(order_id,unit)
            );
            CREATE TABLE IF NOT EXISTS test_events (
                store TEXT NOT NULL, event TEXT NOT NULL, order_id TEXT NOT NULL,
                digest TEXT NOT NULL, result TEXT NOT NULL, created INTEGER NOT NULL,
                PRIMARY KEY(store,event)
            );
            CREATE TABLE IF NOT EXISTS test_invite_reissues (
                store TEXT NOT NULL, request TEXT NOT NULL, order_id TEXT NOT NULL, unit TEXT NOT NULL,
                created INTEGER NOT NULL, PRIMARY KEY(store,request)
            );
            CREATE TABLE IF NOT EXISTS test_counters (
                store TEXT NOT NULL, edition TEXT NOT NULL, name TEXT NOT NULL,
                opened INTEGER NOT NULL, closed INTEGER, PRIMARY KEY(store,edition,name)
            );
            CREATE INDEX IF NOT EXISTS test_stock ON units(store,edition,state,register_id,kind);
        SQL);
        self::installBundles($db);
    }

    private function __construct(private Vp3Dispatch $d) {}

    public static function execute(Vp3Dispatch $d, string $op, array $b): array
    {
        $service = new self($d);
        // Never accept proof, prices, checkout status or charge identity from a browser.
        $fields = match ($op) {
            'list' => ['page'],
            'define' => ['sku','title','medium','amount','limit','previous','product','approved'],
            'goods' => ['order','unit','method','parcel'],
            'credits' => ['order','unit'],
            'correct' => ['order','unit','statement','decision','range','credit','request','approved','count'],
            'reserve' => ['request','lines','register','free','confirmFree','delayed'],
            'simulate' => ['order','result','event','delayed'],
            'register' => ['register','units'],
            'reconcile' => ['register','confirm'],
            'cancel','get' => ['order'],
            'hold' => ['order','line','ordinal','unit','reason'],
            'handoff' => ['order','line','ordinal','unit','method','parcel','delayed'],
            'service' => ['order','unit','voucher'],
            'refund' => ['order','line','ordinal','unit'],
            'resume' => ['order','line','ordinal','unit','request','confirm'],
            default => [],
        };
        vp3d_check(!array_diff(array_keys($b),['id','edition','action',...$fields]),
            'Check this request. Only the private merchant simulator may supply payment details.');
        if (isset($b['edition'])) vp3d_check($b['edition']===$d->edition,'Edition changed.',409);
        if (in_array($op,['credits','correct'],true)) $service->order($b['order']??null);
        return ['test'=>true] + match ($op) {
            'define' => $service->defineSku($b),
            'goods' => $service->goods($b),
            'credits','correct' => $d->correction($op,$b),
            'list' => $service->overview($b['page']??0),
            'reserve' => $service->reserve($b),
            'register','reconcile' => $service->counter($op,$b),
            'get' => $service->view($service->order($b['order']??null)),
            'simulate' => $service->simulate($b),
            'cancel' => $service->cancel($b),
            'refund','hold','handoff','resume','service' => $service->position($op,$b),
            default => throw new Vp3BuilderProblem('Unknown order action.',400)
        };
    }

    private function query(string $sql, array $values=[]): PDOStatement
    {
        return $this->d->sql($sql,$values);
    }

    private function scope(): array
    {
        return [$this->d->store,$this->d->edition,$this->d->offer['seller']];
    }

    private function order(mixed $id): array
    {
        $row = $this->query('SELECT * FROM test_orders WHERE id=? AND store=? AND edition=? AND seller=?',
            [vp3b_hex($id),...$this->scope()])->fetch(PDO::FETCH_ASSOC);
        vp3d_check($row,'Order not found.',404);
        return $row;
    }

    private function current(array $order): void
    {
        $frozen = json_decode($order['offer'],true,24,JSON_THROW_ON_ERROR);
        foreach (['digest','revision','merchant','seller','currency','kind','tracks','bytes','amount'] as $field) {
            vp3d_check($frozen[$field]===$this->d->offer[$field],
                'The approved offer changed. Hold the order and review the original terms.',409);
        }
    }

    private function items(string $order): array
    {
        // A canceled order retains its original slot history. Do not expose
        // another buyer's state if the same stock is now reserved by them.
        return $this->query("SELECT p.*, COALESCE(u.state,'cancelled') state, u.generation, u.listener
            FROM test_positions p LEFT JOIN units u ON u.id=p.unit AND u.order_id=p.order_id
                AND u.line=p.line AND u.ordinal=p.ordinal AND u.edition=? AND u.store=?
            WHERE p.order_id=? ORDER BY CAST(p.line AS INTEGER), p.ordinal",
            [$this->d->edition,$this->d->store,$order])->fetchAll(PDO::FETCH_ASSOC);
    }

    private function view(array $row): array
    {
        $snapshot=json_decode($row['offer'],true,24,JSON_THROW_ON_ERROR);
        $order=array_intersect_key($snapshot,array_flip(['quality','includedExtras','kind']));
        $order += array_intersect_key($row,array_flip(['id','request','edition','currency','total','status','created']));
        $order += ['free'=>(bool)$row['free'],'settled'=>$row['settled']!==null,
            'register'=>$row['register_id']??'','refunded'=>0,
            'item_type'=>'vp3_edition','included'=>$snapshot['included']??[],'units'=>[]];
        foreach ($this->items($row['id']) as $p) {
            $item = ['id'=>$p['unit'],'recipient'=>$p['recipient_role'],'hold'=>$p['hold']??'',
                'refund'=>$p['refund']!==null,'method'=>$p['method']??'','parcel'=>$p['parcel']??''];
            $item += array_intersect_key($p,array_flip(['line','ordinal','price','kind','state','run','slot']));
            $item += $this->packageView($row['id'],$p['unit'],$snapshot['terms'][(int)$p['line']-1]??[]);
            if ($item['refund']) $order['refunded'] += (int)$item['price'];
            if ($p['kind']==='digital' && $p['state']==='delivered' && $p['listener']===null &&
                !$item['refund'] && !$item['hold'] && $row['settled']!==null) {
                $item['code'] = $this->d->code($p['unit'],(int)$p['generation']);
                $item['url'] = $this->d->url($p['unit'],(int)$p['generation']);
            }
            $order['units'][] = $item;
        }
        return ['order'=>$order];
    }

    private static function label(mixed $value, bool $empty=false): string
    {
        if ($empty && $value==='') return '';
        vp3d_check(is_string($value) && preg_match('/\A[a-zA-Z0-9][a-zA-Z0-9 ._-]{0,39}\z/', $value)
            && trim($value)===$value,'Use a short reference with letters or numbers.');
        return $value;
    }

    private static function unitList(mixed $value): array
    {
        vp3d_check(is_array($value) && array_is_list($value) && count($value)<=100,'Select up to 100 units.');
        foreach ($value as $id) vp3b_hex($id);
        vp3d_check(count($value)===count(array_unique($value)),'Each unit can only be selected once.');
        return $value;
    }

    private function basket(array $b): array
    {
        $lines = $b['lines']??null;
        $register = self::label($b['register']??'',true);
        $free = $b['free']??false;
        vp3d_check(is_bool($free) && (!$free || ($b['confirmFree']??false)===true),
            'A free grant requires explicit approval.');
        vp3d_check(is_array($lines) && array_is_list($lines) && count($lines)>0 && count($lines)<=100,
            'Select protected edition order lines.');
        $count = 0;
        $basket = [];
        foreach ($lines as $line) {
            vp3d_check(is_array($line) && !array_diff(array_keys($line),['kind','quantity','units','price','recipient','sku','previousUnit','accepted']),
                'Only protected .vp3 lines are accepted here.');
            $kind = $line['kind']??null;
            $quantity = $line['quantity']??null;
            $recipient = $line['recipient']??'guest';
            $units = self::unitList($line['units']??[]);
            vp3d_check(in_array($kind,['digital','usb','qr','collector'],true) &&
                in_array($recipient,['guest','gift'],true) && is_int($quantity) && $quantity>0 &&
                ($count+=$quantity)<=100 && (!$units || count($units)===$quantity) &&
                ($kind!=='digital' || (!$units && $register==='')),'Check stock, recipient and quantity.');
            $entry=compact('kind','quantity','recipient','units')+['price'=>$line['price']??null];
            if (array_key_exists('sku',$line)) {
                $entry['sku']=self::code($line['sku']);
                $entry['accepted']=$line['accepted']??false;
                vp3d_check(is_bool($entry['accepted']),'Check upgrade acceptance.');
                if (isset($line['previousUnit'])) $entry['previousUnit']=vp3b_hex($line['previousUnit']);
            } else vp3d_check(!isset($line['previousUnit']) && !isset($line['accepted']),'Select an upgrade SKU.');
            $basket[]=$entry;
        }
        return ['lines'=>$basket,'register'=>$register===''?null:$register,'free'=>$free];
    }

    private function ready(string $kind, ?string $register, int $quantity, array $selected): array
    {
        if (!$selected) {
            $selected = $this->query("SELECT id FROM units WHERE store=? AND edition=? AND register_id IS ?
                AND kind=? AND state='ready' AND order_id IS NULL AND (listener IS NULL OR kind='collector') AND claimed IS NULL
                ORDER BY created,run,slot LIMIT $quantity",[$this->d->store,$this->d->edition,$register,$kind])
                ->fetchAll(PDO::FETCH_COLUMN);
        }
        vp3d_check(count($selected)===$quantity,'Not enough verified stock in this allocation.',409);
        foreach ($selected as $id) {
            $u = $this->d->unit($id);
            vp3d_check($u['kind']===$kind && $u['register_id']===$register && $u['state']==='ready' &&
                $u['order_id']===null && $u['claimed']===null &&
                ($kind==='collector' ? !empty($u['recipient']) : ($u['listener']===null && $u['recipient']===null)) && Vp3Production::pinned($this->d,$id),
                'Stock is held, already allocated, or belongs to a different offer.',409);
        }
        return $selected;
    }

    // Pause new sales requiring immediate activation. A sealed collector kit
    // is self-contained. A standard USB can wait with the buyer's agreement.
    private function checkDelay(array $items,array $b): bool
    {
        if (!$this->d->claimsPaused()) return false;
        $kinds = array_column($items,'kind');
        vp3d_check(!array_intersect(['digital','qr'],$kinds),
            'New downloads and QR handoffs must wait for activation to resume.',409);
        if (!in_array('usb',$kinds,true)) return false;
        vp3d_check(($b['delayed']??false)===true,
            'The buyer must accept delayed USB activation first.',409);
        return true;
    }

    private function reserve(array $b): array
    {
        $d = $this->d;
        $request = vp3b_hex($b['request']??null);
        $basket = $this->basket($b);
        $key = vp3b_hash(['test',$d->store,$d->offer['seller'],$d->edition,$basket]);
        $prior = $this->query('SELECT * FROM test_orders WHERE store=? AND seller=? AND request=?',
            [$d->store,$d->offer['seller'],$request])->fetch(PDO::FETCH_ASSOC);
        if ($prior) {
            vp3d_check($key===$prior['basket'],'Order changed. Use a separate reservation.',409);
            return $this->view($prior);
        }
        $d->requireCap('sell');
        $d->requireFulfillment();
        $delayed = $this->checkDelay($basket['lines'],$b);
        vp3d_check($d->current(),'Review the current recording evidence before reserving this offer.',409);
        $offer = $d->offer;
        $offer['included']=$this->occurrences();
        $offer['terms']=[];
        $used=$packages=[];
        $price = $basket['free'] ? 0 : $offer['amount'];
        vp3d_check(in_array($offer['kind'],['single','ep','album'],true) &&
            is_int($price) && $price>=($basket['free']?0:1) && $price<=100000000 &&
            $offer['currency']==='USD' && !empty($offer['merchant']),'A valid frozen offer is required.');
        $register = $basket['register'];
        if ($register!==null) $this->requireOpen($register);
        $order = vp3b_id();
        $total = 0;
        $positions = [];
        foreach ($basket['lines'] as $index=>$l) {
            $terms=$this->packageTerms($l,$used,$basket['free']);
            $offer['terms'][]=$terms;
            $price=$terms['amount'];
            vp3d_check($l['price']===null || $l['price']===$price,'Price changed. Review the approved offer.',409);
            $kind = $l['kind'];
            $line = (string)($index+1);
            $stock = $kind==='digital' ? [] : $this->ready($kind,$register,$l['quantity'],$l['units']);
            for ($ordinal=1;$ordinal<=$l['quantity'];$ordinal++) {
                $unit = $kind==='digital' ? $d->allocate('digital') : $stock[$ordinal-1];
                $u = $d->unit($unit);
                $changed = $this->query("UPDATE units SET order_id=?,line=?,ordinal=?,state='reserved'
                    WHERE id=? AND order_id IS NULL AND state=?",
                    [$order,$line,$ordinal,$unit,$kind==='digital'?'reserved':'ready']);
                vp3d_check($changed->rowCount()===1,'This copy has already been reserved.',409);
                $this->query('INSERT INTO test_positions(order_id,line,ordinal,kind,unit,run,slot,price,recipient_role)
                    VALUES (?,?,?,?,?,?,?,?,?)',[$order,$line,$ordinal,$kind,$unit,$u['run'],$u['slot'],$price,$l['recipient']]);
                $positions[] = [$line,$ordinal,$unit,$kind,$u['generation'],$price,$l['recipient']];
                if (isset($l['sku'])) $packages[]=[$order,$unit,$l['sku'],$l['previousUnit']??null];
                $total += $price;
            }
        }
        $snapshot = vp3b_hash(['test','vp3_edition',$order,$request,$key,$offer,$positions,$total]);
        $this->query("INSERT INTO test_orders(id,store,edition,seller,request,basket,offer,snapshot,merchant,currency,
            total,free,register_id,status,created) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,'reserved',?)",
            [$order,...$this->scope(),$request,$key,vp3b_encode($offer),$snapshot,$offer['merchant'],
             $offer['currency'],$total,(int)$basket['free'],$register,time()]);
        foreach ($packages as $values) {
            $this->query('INSERT INTO edition_packages(order_id,unit,sku,previous_unit) VALUES (?,?,?,?)',$values);
        }
        $d->audit('order.reserved',$order,['snapshot'=>$snapshot,'units'=>count($positions),'free'=>$basket['free'],'delayed'=>$delayed]);
        return $this->view($this->order($order));
    }

    /**
     * Only the in-process test merchant emits this envelope. The API can ask to
     * simulate a scenario. It cannot provide a merchant record or a release flag.
     */
    private function simulate(array $b): array
    {
        $order = $this->order($b['order']??null);
        $result = $b['result']??null;
        vp3d_check(in_array($result,['pending','partial','failed','review','cleared','free'],true) &&
            ($result==='free')===(bool)$order['free'],'Use the settlement method on the original reservation.');
        $id = vp3b_hex($b['event']??substr(vp3b_hash([$order['id'],$result]),0,32));
        // Preserve idempotent retries and record late callbacks on cancelled orders.
        if (!$order['settled'] && $order['status']!=='cancelled' && $result!=='failed') {
            $this->d->requireFulfillment();
        }
        // New simulator charges obey the pause. A prior pending payment
        // can still reconcile, including a late callback on a cancelled order.
        if (!$order['settled'] && in_array($order['status'],['reserved','failed'],true) &&
            in_array($result,['cleared','free','pending','partial','review'],true) &&
            $this->checkDelay($this->items($order['id']),$b)) {
            $this->d->audit('order.delay_accepted',$order['id']);
        }
        if (!$order['settled'] && $order['status']!=='cancelled' && in_array($result,['partial','cleared'],true)) {
            $this->checkUpgrades($order);
        }
        $event = $this->record($order,$result,$id);
        return $this->settle($order,$event,$this->d->token('test-merchant',vp3b_encode($event)));
    }

    private function record(array $row,string $result,string $event): array
    {
        $amount = match ($result) {
            'cleared','review' => (int)$row['total'],
            'partial' => intdiv((int)$row['total'],2),
            default => 0,
        };
        return [
            'environment'=>'test','merchant'=>$row['merchant'],'seller'=>$row['seller'],'store'=>$row['store'],
            'edition'=>$row['edition'],'order'=>$row['id'],'snapshot'=>$row['snapshot'],
            'event'=>$event,'charge'=>$row['free'] ? null : $this->d->token('test-charge',$row['snapshot']),
            'amount'=>$amount,'currency'=>$row['currency'],'result'=>$result,
            'final'=>in_array($result,['cleared','free'],true),'review'=>$result==='review'
        ];
    }

    private function settle(array $row,array $event,string $signature): array
    {
        $d = $this->d;
        $id = $row['id'];
        $result = $event['result'];
        vp3d_check(hash_equals($d->token('test-merchant',vp3b_encode($event)),$signature) &&
            $event===$this->record($row,$result,$event['event']) &&
            (!$event['final'] || (!$event['review'] && $event['amount']===(int)$row['total'] &&
                ($result==='free')===(bool)$row['free'])),
            'The private merchant could not verify this payment.',409);
        $digest = vp3b_hash($event);
        $prior = $this->query('SELECT digest FROM test_events WHERE store=? AND event=?',
            [$d->store,$event['event']])->fetchColumn();
        // A later exact retry may finish a paid order when the approved source
        // has been restored. It must never grant another copy or charge again.
        $resume = $row['status']==='review' && $event['final'] && $d->current();
        if ($prior!==false) {
            vp3d_check(hash_equals($prior,$digest),'An existing event belongs to different terms.',409);
            if (!$resume) return $this->view($row);
        } else {
            $this->query('INSERT INTO test_events(store,event,order_id,digest,result,created) VALUES(?,?,?,?,?,?)',
                [$d->store,$event['event'],$id,$digest,$result,time()]);
        }
        // Status notifications never roll back a charge, a refund or a previous handoff.
        if ($row['settled']!==null && !$resume) return $this->view($row);
        if (!$event['final']) {
            $status = $row['status'];
            if (!in_array($status,['cancelled','review','partial'],true) || ($status==='partial' && $result==='review')) {
                $this->query('UPDATE test_orders SET status=? WHERE id=?',[$result,$id]);
            }
            $d->audit('order.'.$result,$id,['event'=>$event['event']]);
            return $this->view($this->order($id));
        }
        // If release won a race, record the late payment against A. Never touch
        // stock now held by B or allocate a replacement behind the seller's back.
        $refunded = 0;
        $late = $row['status']==='cancelled';
        vp3d_check(!$late || !$row['free'],'Canceled grants cannot be released.',409);
        if (!$late) {
            $this->current($row);
            if (!$d->current()) {
                // Preserve the outstanding obligation even when the callback
                // wins a race with withdrawal. Never expose a claim while held.
                $this->query("UPDATE test_orders SET status='review',charge=?,settled=? WHERE id=?",
                    [$event['charge'],$row['free']?null:time(),$id]);
                $d->audit('order.source_review',$id,['event'=>$event['event']]);
                return $this->view($this->order($id));
            }
            $positions = [];
            foreach ($this->items($id) as $item) {
                // Retain all positions in the frozen snapshot. Only the
                // unrefunded positions may leave review on source restoration.
                if ($item['refund']!==null) {
                    vp3d_check($resume && in_array($item['state'],['refunded','held'],true),
                        'Check the previously refunded position.',409);
                    ++$refunded;
                } else {
                    vp3d_check($item['state']==='reserved' && $item['hold']===null &&
                        ($item['kind']==='digital' || Vp3Production::pinned($d,$item['unit'])),
                        'A stock position changed. Preserve the order for support.',409);
                }
                $positions[] = [$item['line'],(int)$item['ordinal'],$item['unit'],$item['kind'],
                    (int)$item['generation'],(int)$item['price'],$item['recipient_role']];
            }
            $offer = json_decode($row['offer'],true,24,JSON_THROW_ON_ERROR);
            vp3d_check($row['snapshot']===vp3b_hash(['test','vp3_edition',$id,$row['request'],$row['basket'],
                $offer,$positions,(int)$row['total']]),'The reserved copies no longer match the accepted order.',409);
            $changed = $this->query("UPDATE units SET state=CASE WHEN kind='digital' THEN 'delivered' ELSE 'paid' END
                WHERE store=? AND edition=? AND order_id=? AND state='reserved'",[$d->store,$d->edition,$id]);
            vp3d_check($changed->rowCount()===count($positions)-$refunded,'An allocation was interrupted. Retry this order.',409);
            $this->query("UPDATE test_positions SET method='invite',dispatched=? WHERE order_id=? AND kind='digital' AND refund IS NULL",
                [time(),$id]);
        }
        $this->query('UPDATE test_orders SET status=?, charge=?, settled=COALESCE(settled,?) WHERE id=?',
            [$late?'late':($refunded?'partial_refund':'paid'),$event['charge'],time(),$id]);
        $d->audit($late?'order.late':'order.'.$result,$id,['event'=>$event['event'],'amount'=>$event['amount']]);
        return $this->view($this->order($id));
    }

    private function cancel(array $b): array
    {
        $row = $this->order($b['order']??null);
        if ($row['status']==='cancelled') return $this->view($row);
        vp3d_check($row['settled']===null && in_array($row['status'],['reserved','pending','failed'],true),
            'Review pending funds or refund an individual paid position.',409);
        $id = $row['id'];
        foreach ($this->items($id) as $item) {
            vp3d_check($item['state']==='reserved','The allocation needs review.',409);
            if ($item['kind']==='digital') {
                $this->query("UPDATE units SET state='cancelled' WHERE id=?",[$item['unit']]);
            } else {
                $this->query("UPDATE units SET state='ready',order_id=NULL,line=NULL,ordinal=NULL WHERE id=?",[$item['unit']]);
            }
        }
        $this->query("UPDATE test_orders SET status='cancelled' WHERE id=?",[$id]);
        $this->d->audit('order.cancelled',$id);
        return $this->view($this->order($id));
    }

    private function position(string $op,array $b): array
    {
        $order = $this->order($b['order']??null);
        $id = $order['id'];
        vp3d_check($order['settled']!==null,'A cleared order is required.',409);
        $unit = isset($b['unit']) ? vp3b_hex($b['unit']) : null;
        $p = null;
        foreach ($this->items($id) as $item) {
            if ($unit!==null && $unit!==$item['unit']) continue;
            if ($unit===null || isset($b['line']) || isset($b['ordinal'])) {
                if (($b['line']??null)!==$item['line'] || ($b['ordinal']??null)!==(int)$item['ordinal']) continue;
            }
            $p = $item;
            break;
        }
        vp3d_check($p,'Select a position on this order.',404);
        $unit = $p['unit'];
        if ($op==='service') {
            // A service reference matches a physical insert to an existing sale.
            // It cannot activate, reassign, replace, or reveal a private claim.
            $voucher=strtoupper(trim(vp3b_text($b['voucher']??'',32)));
            vp3d_check($p['kind']==='usb' && $p['dispatched']!==null &&
                hash_equals(strtoupper(substr($this->d->token('service',$unit.':'.$p['generation']),0,32)),$voucher),
                'This reference does not match the handed-over USB card.',409);
            $this->d->audit('service.matched',$unit,['order'=>$id]);
        } elseif ($op==='refund') {
            if ($p['refund']===null) $this->refund($order,$p);
        } elseif ($op==='handoff') {
            $this->handoff($order,$p,$b);
        } elseif ($op==='hold') {
            vp3d_check($p['state']!=='reserved','Resolve the paid review or refund this position first.',409);
            $reason = $b['reason']??null;
            vp3d_check(in_array($reason,['lost','return','dispute','damaged'],true),'Choose a support reason.');
            vp3d_check($p['state']!=='cancelled','Review late funds without changing stock.',409);
            if ($p['hold']!==$reason) {
                if ($p['dispatched']!==null && $p['kind']!=='digital') {
                    Vp3Production::stopRepair($this->d,$unit);
                    if ($reason==='damaged' && $p['kind']==='collector') {
                        $this->d->audit('repair.collector-exception',$unit,['order'=>$id]);
                    }
                }
                $this->query('UPDATE test_positions SET hold=? WHERE order_id=? AND unit=?',[$reason,$id,$unit]);
                $this->stopUnassigned($p,'held');
                $this->d->audit('order.held',$unit,['order'=>$id,'reason'=>$reason]);
            }
        } else {
            $request = vp3b_hex($b['request']??null);
            $prior = $this->query('SELECT order_id,unit FROM test_invite_reissues WHERE store=? AND request=?',
                [$this->d->store,$request])->fetch(PDO::FETCH_ASSOC);
            if ($prior) {
                vp3d_check($prior['order_id']===$id && $prior['unit']===$unit,'This reissue belongs to another copy.',409);
            } else {
                $this->d->requireCap('sell');
                $this->current($order);
                vp3d_check($this->d->current() && ($b['confirm']??null)===true && $p['kind']==='digital' && $p['state']==='held' &&
                    $p['hold']!==null && $p['refund']===null && $p['listener']===null,
                    'Verify recipient consent for a held, unassigned digital copy.',409);
                $this->query("UPDATE units SET state='delivered',generation=generation+1 WHERE id=?",[$unit]);
                $this->query('UPDATE test_positions SET hold=NULL WHERE order_id=? AND unit=?',[$id,$unit]);
                $this->query('INSERT INTO test_invite_reissues(store,request,order_id,unit,created) VALUES(?,?,?,?,?)',
                    [$this->d->store,$request,$id,$unit,time()]);
                $this->d->audit('order.reissued',$unit,['order'=>$id,'request'=>$request]);
            }
        }
        return $this->view($this->order($id));
    }

    private function stopUnassigned(array $p,string $state): void
    {
        // Physical custody is irrevocably transferred at handoff. A delivered
        // gift keeps its claim, even if the payer asks for a refund or repair.
        if (($p['kind']!=='collector' && $p['listener']!==null) || $p['state']==='claimed' || $p['state']==='cancelled') return;
        if ($p['kind']!=='digital' && $p['dispatched']!==null) return;
        if ($p['state']==='refunded') return;
        $this->query('UPDATE units SET state=? WHERE id=? AND order_id=?',
            [$p['kind']==='digital'?$state:'held',$p['unit'],$p['order_id']]);
    }

    private function refund(array $order,array $p): void
    {
        vp3d_check(!(bool)$order['free'],'A free grant has no payment to refund.',409);
        $id = $order['id'];
        $this->query('UPDATE test_positions SET refund=? WHERE order_id=? AND unit=?',[time(),$id,$p['unit']]);
        if ($p['dispatched']!==null && $p['kind']!=='digital') Vp3Production::stopRepair($this->d,$p['unit']);
        $this->stopUnassigned($p,'refunded');
        $amount = (int)$this->query('SELECT SUM(price) FROM test_positions WHERE order_id=? AND refund IS NOT NULL',
            [$id])->fetchColumn();
        vp3d_check($amount<=(int)$order['total'],'Refund exceeds payment.',409);
        $this->query('UPDATE test_orders SET status=? WHERE id=?',
            [$amount===(int)$order['total']?'refunded':($order['status']==='review'?'review':'partial_refund'),$id]);
        $this->d->audit('order.refunded',$p['unit'],['order'=>$id,'line'=>$p['line'],
            'ordinal'=>(int)$p['ordinal'],'amount'=>(int)$p['price']]);
    }

    private function handoff(array $order,array $p,array $b): void
    {
        $method = $b['method']??null;
        vp3d_check(in_array($method,['ship','pickup','gift'],true) && $p['kind']!=='digital',
            'Select physical stock and a handoff method.');
        $parcel = self::label($b['parcel']??'',$method!=='ship');
        if ($p['dispatched']!==null) {
            vp3d_check($p['method']===$method && $p['parcel']===$parcel,'A different handoff already exists.',409);
            return;
        }
        $this->current($order);
        $this->d->requireFulfillment();
        $delayed = $this->checkDelay([$p],$b);
        vp3d_check($this->d->current() && $p['state']==='paid' && $p['hold']===null && $p['refund']===null &&
            Vp3Production::pinned($this->d,$p['unit']),
            'Release only cleared, verified stock without a hold.',409);
        vp3d_check($method!=='gift' || $p['recipient_role']==='gift','Reserve the unit as a gift first.',409);
        $this->query("UPDATE units SET state='delivered' WHERE id=?",[$p['unit']]);
        $this->query('UPDATE test_positions SET method=?,parcel=?,dispatched=? WHERE order_id=? AND unit=?',
            [$method,$parcel,time(),$order['id'],$p['unit']]);
        $this->d->audit('order.handoff',$p['unit'],['order'=>$order['id'],'method'=>$method,'delayed'=>$delayed]);
    }

    private function requireOpen(string $name): void
    {
        vp3d_check($this->query('SELECT 1 FROM test_counters WHERE store=? AND edition=? AND name=? AND closed IS NULL',
            [$this->d->store,$this->d->edition,$name])->fetchColumn(),'Choose an open register.',409);
    }

    private function counter(string $op,array $b): array
    {
        $d = $this->d;
        $name = self::label($b['register']??null);
        $params = [$d->store,$d->edition,$name];
        $counter = $this->query('SELECT * FROM test_counters WHERE store=? AND edition=? AND name=?',
            $params)->fetch(PDO::FETCH_ASSOC);
        if ($op==='register') {
            $d->requireCap('sell');
            vp3d_check($d->current(),'Review the current recording evidence before assigning stock.',409);
            $units = self::unitList($b['units']??null);
            vp3d_check(count($units)>0,'Select verified physical stock.');
            if (!$counter) {
                $this->query('INSERT INTO test_counters(store,edition,name,opened) VALUES (?,?,?,?)',[...$params,time()]);
            } else {
                $this->requireOpen($name);
            }
            foreach ($units as $id) {
                $unit = $d->unit($id);
                if ($unit['register_id']===$name) continue;
                vp3d_check($unit['kind']!=='digital','Counter allocations require physical units.');
                $this->ready($unit['kind'],null,1,[$id]);
                $this->query('UPDATE units SET register_id=? WHERE id=?',[$name,$id]);
                $d->audit('counter.allocated',$id,['register'=>$name]);
            }
        } else {
            vp3d_check($counter && ($b['confirm']??false)===true,'Confirm reconciliation of this register.');
            if ($counter['closed']===null) {
                $pending = $this->query("SELECT 1 FROM units WHERE store=? AND edition=? AND register_id=?
                    AND state NOT IN ('ready','delivered','claimed','held','refunded') LIMIT 1",$params);
                vp3d_check(!$pending->fetchColumn(),'Resolve all reserved and paid counter positions before closing.',409);
                $unallocated = $this->query("UPDATE units SET register_id=NULL WHERE store=? AND edition=? AND register_id=?
                    AND state='ready' AND order_id IS NULL AND claimed IS NULL",$params)->rowCount();
                $this->query('UPDATE test_counters SET closed=? WHERE store=? AND edition=? AND name=?',
                    [time(),...$params]);
                $d->audit('counter.closed',$d->edition,['register'=>$name,'unused'=>$unallocated]);
            }
        }
        return $this->overview();
    }

    private function overview(mixed $page=0): array
    {
        vp3d_check(is_int($page) && $page>=0 && $page<=1000000,'Invalid order page.');
        $orders = [];
        $params = [$this->d->store,$this->d->edition];
        $records = $this->query('SELECT * FROM test_orders WHERE store=? AND edition=? AND seller=?
            ORDER BY created DESC,rowid DESC LIMIT 101 OFFSET ?',[...$this->scope(),100*$page]);
        $more = false;
        foreach ($records as $row) {
            if (count($orders)===100) { $more=true; break; }
            $orders[] = $this->view($row)['order'];
        }
        $stock = $this->query("SELECT id,kind,run,slot,COALESCE(register_id,'') AS register FROM units
            WHERE store=? AND edition=? AND state='ready' AND kind<>'digital'
            AND order_id IS NULL AND (listener IS NULL OR kind='collector') AND claimed IS NULL ORDER BY created,run,slot",$params)
            ->fetchAll(PDO::FETCH_ASSOC);
        $registers = $this->query("SELECT c.name,CASE WHEN c.closed IS NULL THEN 'open' ELSE 'closed' END AS state,
            COUNT(CASE WHEN u.state='ready' THEN 1 END) available,
            COUNT(CASE WHEN u.state='reserved' THEN 1 END) reserved,
            COUNT(CASE WHEN u.state='paid' THEN 1 END) paid,
            COUNT(CASE WHEN u.state IN ('delivered','claimed') THEN 1 END) handed,
            COUNT(CASE WHEN u.state IN ('held','refunded') THEN 1 END) held
            FROM test_counters c LEFT JOIN units u ON u.register_id=c.name AND u.store=c.store AND u.edition=c.edition
            WHERE c.store=? AND c.edition=? GROUP BY c.name ORDER BY c.opened DESC,c.name",$params)->fetchAll(PDO::FETCH_ASSOC);
        return compact('orders','stock','registers','page','more')+$this->packages();
    }
}
