<?php
declare(strict_types=1);

// A bundle never constructs or exports a new track. Every protected position
// maps to a distinct edition root. A physical add-on grants no music on its own.
trait Vp3Bundles
{
    private static function installBundles(PDO $db): void
    {
        $db->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS edition_skus (
 store TEXT NOT NULL,seller TEXT NOT NULL,edition TEXT NOT NULL,sku TEXT NOT NULL,
 revision TEXT NOT NULL,title TEXT NOT NULL,product TEXT NOT NULL,medium TEXT NOT NULL,
 limit_qty INTEGER NOT NULL,amount INTEGER NOT NULL,previous TEXT,
 PRIMARY KEY(store,seller,edition,sku)
);
CREATE TABLE IF NOT EXISTS edition_packages (
 order_id TEXT NOT NULL REFERENCES test_orders(id),unit TEXT NOT NULL,
 sku TEXT NOT NULL,previous_unit TEXT,method TEXT,parcel TEXT,
 PRIMARY KEY(order_id,unit)
);
CREATE INDEX IF NOT EXISTS edition_upgrades ON edition_packages(previous_unit);
SQL);
    }

    private function occurrences(): array
    {
        $offer=$this->d->offer;
        $n=$offer['tracks']??0;
        vp3d_check(is_int($n) && $n>=1 && $n<=40 && in_array($offer['kind'],['single','ep','album'],true)
            && ($offer['kind']!=='single' || $n===1),'Check the edition. A single needs its own one-track root and grant.');
        $slots=$offer['trackSlots']??null;
        // Previously frozen editions have ordered positions but lack UI labels.
        if ($slots===null) return array_map(static fn(int $i)=>['position'=>$i],range(1,$n));
        vp3d_check(is_array($slots) && array_is_list($slots) && count($slots)===$n,
            'Verify every included track in this edition.',409);
        $included=[];
        foreach ($slots as $i=>$slot) {
            $id=vp3b_hex($slot['id']??null);
            vp3d_check(!isset($included[$id]),'Track occurrences must be distinct.',409);
            $included[$id]=['position'=>$i+1,'id'=>$id,'title'=>vp3b_text($slot['title']??'',512)];
        }
        return array_values($included);
    }

    private static function code(mixed $input): string
    {
        vp3d_check(is_string($input) && preg_match('/^[A-Z0-9][A-Z0-9._-]{0,31}$/D',$input),
            'Use an uppercase SKU of up to 32 letters, numbers, dots or dashes.');
        return $input;
    }

    private function defineSku(array $b): array
    {
        $d=$this->d;
        $d->requireCap('publish');
        $d->requireCap('sell');
        vp3d_check($d->current() && ($b['approved']??null)===true,'Confirm the current frozen edition and package terms.',409);
        $this->occurrences();
        $sku=self::code($b['sku']??null);
        $title=trim(vp3b_text($b['title']??null,100));
        $product=$b['product']??null;
        $medium=$b['medium']??null;
        $amount=$b['amount']??null;
        $limit=$b['limit']??null;
        vp3d_check($title!=='' && in_array($product,['edition','merch','vinyl','upgrade'],true)
            && in_array($medium,['digital','usb','qr','collector'],true)
            && is_int($amount) && $amount>0 && $amount<=100000000
            && is_int($limit) && $limit>=1 && $limit<=100000,
            'Check package, medium, inventory and price in cents.');
        $previous=null;
        if ($product==='upgrade') {
            $previous=vp3b_hex($b['previous']??null);
            vp3d_check($medium==='digital' && $previous!==$d->edition && $this->query("SELECT 1 FROM test_orders
                WHERE store=? AND seller=? AND edition=? AND settled IS NOT NULL AND free=0",
                [$d->store,$d->offer['seller'],$previous])->fetchColumn(),
                'Choose an earlier paid edition from this seller and a separate digital release.',409);
        } else vp3d_check(empty($b['previous']),'Only an optional upgrade may name a prior edition.');
        $row=[$d->store,$d->offer['seller'],$d->edition,$sku,$d->offer['revision'],$title,$product,$medium,$limit,$amount,$previous];
        $new=$this->query('INSERT OR IGNORE INTO edition_skus VALUES(?,?,?,?,?,?,?,?,?,?,?)',$row)->rowCount();
        vp3d_check(array_values($this->sku($sku))===$row,'This SKU already has different terms. Create a separate offer.',409);
        if ($new) $d->audit('package.approved',$sku,['price'=>$amount,'limit'=>$limit]);
        return ['sku'=>$sku];
    }

    private function sku(string $code): array
    {
        $row=$this->query('SELECT * FROM edition_skus WHERE store=? AND edition=? AND seller=? AND sku=?',
            [...$this->scope(),$code])->fetch();
        vp3d_check($row && $row['revision']===$this->d->offer['revision'],'Check the SKU and frozen edition.',409);
        return $row;
    }

    private function available(array $sku): int
    {
        $used=$this->query("SELECT count(*) FROM edition_packages p JOIN test_orders o ON p.order_id=o.id
            WHERE o.store=? AND o.edition=? AND o.seller=? AND p.sku=? AND o.status NOT IN ('cancelled','late')",
            [...$this->scope(),$sku['sku']])->fetchColumn();
        return $sku['limit_qty']-(int)$used;
    }

    private function packages(): array
    {
        $rows=$this->query('SELECT * FROM edition_skus WHERE store=? AND edition=? AND seller=? AND revision=? ORDER BY sku',
            [...$this->scope(),$this->d->offer['revision']])->fetchAll();
        $catalog=[];
        foreach ($rows as $row) {
            $item=array_intersect_key($row,array_flip(['sku','title','product','medium','amount','previous']));
            $item['remaining']=$this->available($row);
            $catalog[]=$item;
        }
        $earlier=$this->query("SELECT DISTINCT edition FROM test_orders WHERE store=? AND seller=? AND edition<>?
            AND settled IS NOT NULL AND free=0 ORDER BY edition",[$this->d->store,$this->d->offer['seller'],$this->d->edition])
            ->fetchAll(PDO::FETCH_COLUMN);
        return compact('catalog','earlier');
    }

    private function packageTerms(array $line,array &$used,bool $free): array
    {
        $offer=$this->d->offer;
        $kind=$line['kind'];
        $base=['edition'=>$this->d->edition,'medium'=>$kind,'protectedGrants'=>1,
            'physicalSlots'=>(int)($kind!=='digital'),'rawGrants'=>0];
        if (!isset($line['sku'])) return $base+['sku'=>null,'amount'=>$free?0:$offer['amount']];
        $row=$this->sku($line['sku']);
        vp3d_check(!$free && $kind===$row['medium'],'The selected SKU requires its approved format and price.',409);
        $used[$row['sku']]=($used[$row['sku']]??0)+$line['quantity'];
        vp3d_check($used[$row['sku']]<=$this->available($row),'Insufficient remaining package inventory.',409);
        if ($row['product']==='upgrade') {
            vp3d_check($line['quantity']===1 && $line['recipient']==='guest' && isset($line['previousUnit']) &&
                $line['accepted']===true && $line['price']===$row['amount'],
                'Approve one optional upgrade with the original recipient and price.',409);
            $unit=$line['previousUnit'];
            $prior=$this->query("SELECT 1 FROM units u JOIN test_orders o ON o.id=u.order_id
                JOIN test_positions p ON p.unit=u.id AND p.order_id=o.id
                JOIN deliveries v ON v.unit=u.id
                WHERE o.store=? AND o.seller=? AND o.edition=? AND u.id=? AND u.state='claimed'
                AND o.free=0 AND p.refund IS NULL AND p.hold IS NULL AND u.kind<>'collector'",
                [$this->d->store,$offer['seller'],$row['previous'],$unit])->fetchColumn();
            $duplicate=$this->query("SELECT 1 FROM edition_packages p JOIN test_orders o ON p.order_id=o.id
                WHERE o.store=? AND o.edition=? AND o.seller=? AND p.previous_unit=? AND o.status NOT IN ('cancelled','late')",
                [...$this->scope(),$unit])->fetchColumn();
            vp3d_check($prior && !$duplicate && !isset($used['@'.$unit]),
                'A qualifying original purchase with no earlier reservation for this upgrade is required.',409);
            $base['previousUnit']=$unit;
            $used['@'.$unit]=1;
        } else vp3d_check(!isset($line['previousUnit']) && !$line['accepted'],'Unexpected upgrade selection.',409);
        return $base+array_intersect_key($row,array_flip(['sku','title','product','amount','previous']));
    }

    // Run immediately before the simulator acknowledges payment. A refund,
    // hold or credential rotation after reservation requires a fresh review.
    private function checkUpgrades(array $order): void
    {
        $offer=json_decode($order['offer'],true,24,JSON_THROW_ON_ERROR);
        foreach ($offer['terms']??[] as $index=>$term) {
            if (($term['product']??'')!=='upgrade') continue;
            $valid=$this->query("SELECT 1 FROM edition_packages e
                JOIN units u ON u.id=e.unit AND u.order_id=e.order_id
                JOIN guest_routes r ON r.unit=u.id AND r.generation=u.generation
                JOIN units prior ON prior.id=e.previous_unit
                    AND prior.recipient=r.recipient AND prior.listener=r.listener
                JOIN test_positions p ON p.order_id=prior.order_id AND p.unit=prior.id
                JOIN test_orders o ON o.id=p.order_id
                WHERE e.order_id=? AND u.line=? AND e.sku=? AND e.previous_unit=?
                    AND o.store=? AND o.seller=? AND o.edition=? AND o.free=0 AND o.settled IS NOT NULL
                    AND prior.state='claimed' AND p.hold IS NULL AND p.refund IS NULL",
                [$order['id'],(string)($index+1),$term['sku'],$term['previousUnit'],
                 $order['store'],$order['seller'],$term['previous']])->fetchColumn();
            vp3d_check($valid,'Verify the original listener and purchase before clearing this upgrade.',409);
        }
    }

    private function packageView(string $order,string $unit,array $terms): array
    {
        if (!isset($terms['sku'])) return [];
        $row=$this->query('SELECT method,parcel FROM edition_packages WHERE order_id=? AND unit=? AND sku=?',
            [$order,$unit,$terms['sku']])->fetch();
        vp3d_check($row,'Restore the approved bundle record.',409);
        $terms['rootFile']=$this->query('SELECT file_id FROM file_ids WHERE unit=? AND position=0',[$unit])->fetchColumn();
        return ['package'=>$terms,'goods'=>$row];
    }

    private function goods(array $input): array
    {
        $order=$this->order($input['order']??null);
        $unit=vp3b_hex($input['unit']??null);
        $item=array_column($this->view($order)['order']['units'],null,'id')[$unit]??null;
        $method=$input['method']??null;
        $parcel=self::label($input['parcel']??null);
        vp3d_check($item && $order['settled'] && !$item['refund'] && !$item['hold'] &&
            in_array($item['state'],['paid','delivered','claimed'],true) && in_array($method,['ship','pickup'],true) &&
            in_array($item['package']['product']??'', ['vinyl','merch'],true),'Check the cleared package and goods handoff.',409);
        $old=$item['goods'];
        if ($old['method']) vp3d_check($old===compact('method','parcel'),'This package already has a different handoff.',409);
        else {
            $this->d->requireCap('sell');
            $this->query('UPDATE edition_packages SET method=?,parcel=? WHERE order_id=? AND unit=?',
                [$method,$parcel,$order['id'],$unit]);
            $this->d->audit('package.'.$method,$unit,['order'=>$order['id']]);
        }
        return $this->view($order);
    }
}
