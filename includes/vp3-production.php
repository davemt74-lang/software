<?php
declare(strict_types=1);

/**
 * Private test production. Called inside the dispatch register's immediate
 * transaction, shared with checkout, stock assignment and listener claims.
 * Store only public references in the history. Derive inserts for open jobs
 * and return them exclusively to the originating authenticated station.
 */
final class Vp3Production
{
    public static function install(PDO $db): void
    {
        $db->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS production_runs (
 id TEXT PRIMARY KEY, store TEXT NOT NULL, edition TEXT NOT NULL,
 request TEXT NOT NULL, kind TEXT NOT NULL, quantity INTEGER NOT NULL CHECK(quantity BETWEEN 1 AND 100),
 digest TEXT NOT NULL, revision TEXT NOT NULL, created INTEGER NOT NULL,
 UNIQUE(store,edition,request)
);
CREATE TABLE IF NOT EXISTS production_jobs (
 id TEXT PRIMARY KEY, run TEXT NOT NULL, request TEXT NOT NULL, station TEXT NOT NULL,
 mode TEXT NOT NULL, cells TEXT NOT NULL, signature TEXT NOT NULL, status TEXT NOT NULL,
 decision TEXT, readback TEXT, created INTEGER NOT NULL, UNIQUE(run,request)
);
CREATE TABLE IF NOT EXISTS production_cells (
 unit TEXT PRIMARY KEY, active TEXT, attempts INTEGER NOT NULL DEFAULT 0,
 high_water INTEGER NOT NULL DEFAULT 0, verified INTEGER NOT NULL DEFAULT 0
);
CREATE TABLE IF NOT EXISTS card_service_approvals (
 unit TEXT PRIMARY KEY REFERENCES units(id), proof TEXT NOT NULL, expires INTEGER NOT NULL
);
CREATE TABLE IF NOT EXISTS production_history (
 seq INTEGER PRIMARY KEY, run TEXT NOT NULL, job TEXT, slots TEXT NOT NULL,
 event TEXT NOT NULL, created INTEGER NOT NULL
);
CREATE INDEX IF NOT EXISTS production_history_run ON production_history(run,seq);
SQL);
    }

    public static function execute(Vp3Dispatch $d, string $op, array $b): array
    {
        $service = new self($d);
        return match ($op) {
            'runs' => $service->runs(),
            'create' => $service->create($b),
            'close-press' => $service->closePress($b),
            'get', 'report' => $service->snapshot($service->run($b['run'] ?? null), $op === 'report'),
            'repair' => $service->repair($b),
            'start', 'print', 'reprint' => $service->begin($op, $b),
            'resume', 'verify', 'finish', 'confirm', 'abort' => $service->decide($op, $b),
            'hold', 'cancel' => $service->isolate($op, $b),
            default => throw new Vp3BuilderProblem('Unknown production action.', 400)
        };
    }

    public static function pinned(Vp3Dispatch $d, string $unit): bool
    {
        $service = new self($d);
        $row = $d->unit($unit);
        return $row['run'] !== null && $service->matches($service->run($row['run']));
    }

    public static function writable(Vp3Dispatch $d, string $unit): bool
    {
        $service = new self($d);
        $u = $d->unit($unit);
        if ($u['state'] !== 'writing' || !in_array($u['kind'], ['usb','collector'], true) ||
            $u['order_id'] !== null || $u['register_id'] !== null || $u['claimed'] !== null) return false;
        $job = $service->query("SELECT j.* FROM production_jobs j JOIN production_cells c ON c.active=j.id
            WHERE c.unit=? AND j.run=? AND j.mode='write' AND j.status='open'", [$unit,$u['run']])->fetch();
        return $job && $service->matches($service->run($u['run']));
    }

    // A public Unit ID alone cannot reopen another station's incomplete write.
    // The signed handle is supplied by the authorized writer outside the URL.
    public static function station(Vp3Dispatch $d, string $unit, array $input): bool
    {
        if (!self::writable($d,$unit)) {
            $u=$d->unit($unit);
            if ($u['kind']!=='usb' || !$u['order_id']) return false;
            $job=$d->sql("SELECT j.* FROM production_jobs j JOIN production_cells c ON c.active=j.id
                WHERE c.unit=? AND j.run=? AND j.mode='write' AND j.status='open'",[$unit,$u['run']])->fetch();
            if (!$job || ($input['job']??null)!==$job['id'] || ($input['station']??null)!==$job['station']
                || !is_string($input['signature']??null) || !hash_equals($job['signature'],$input['signature'])) return false;
            $service=new self($d);
            $manifest=$service->open($job,$service->run($u['run']));
            return ($manifest['repair']??null)===$u['order_id'] && $manifest['cards'][0]['unit']===$unit;
        }
        $job=(new self($d))->query("SELECT j.id,j.station,j.signature FROM production_jobs j
            JOIN production_cells c ON c.active=j.id WHERE c.unit=? AND j.status='open' AND j.mode='write'",
            [$unit])->fetch(PDO::FETCH_ASSOC);
        return $job && ($input['job'] ?? null)===$job['id'] && ($input['station'] ?? null)===$job['station']
            && is_string($input['signature'] ?? null) && hash_equals($job['signature'],$input['signature']);
    }

    private function __construct(private Vp3Dispatch $d) {}

    private function query(string $sql, array $values): PDOStatement
    {
        $q = $this->d->db->prepare($sql);
        $q->execute($values);
        return $q;
    }

    private function record(string $event, string $run, array $slots, ?string $job=null): void
    {
        $this->query('INSERT INTO production_history(run,job,slots,event,created) VALUES(?,?,?,?,?)',
            [$run,$job,vp3b_encode($slots),$event,time()]);
        $this->d->audit('production.'.$event, $run, ['slots'=>$slots,'job'=>$job]);
    }

    private function run(mixed $id): array
    {
        $row = $this->query('SELECT * FROM production_runs WHERE id=? AND store=? AND edition=?',
            [vp3b_hex($id),$this->d->store,$this->d->edition])->fetch(PDO::FETCH_ASSOC);
        vp3d_check($row, 'This print run is unavailable.', 404);
        return $row;
    }

    private function matches(array $run): bool
    {
        return $run['digest'] === $this->d->offer['digest'] && $run['revision'] === $this->d->offer['revision'];
    }

    private function summary(array $run): array
    {
        $counts = [];
        foreach ($this->query("SELECT CASE WHEN state='ready' AND register_id IS NOT NULL THEN 'counter'
            ELSE state END AS position,COUNT(*) AS n FROM units WHERE run=? GROUP BY position", [$run['id']]) as $row) {
            $counts[$row['position']] = (int)$row['n'];
        }
        vp3d_check(array_sum($counts) === (int)$run['quantity'], 'Stop and reconcile the missing positions.', 409);
        return ['id'=>$run['id'],'kind'=>$run['kind'],'quantity'=>(int)$run['quantity'],
            'certificate'=>$this->d->press($run['id']),'created'=>(int)$run['created'],'current'=>$this->matches($run),'counts'=>$counts];
    }

    private function runs(): array
    {
        $rows = $this->query('SELECT * FROM production_runs WHERE store=? AND edition=? ORDER BY created DESC,rowid DESC',
            [$this->d->store,$this->d->edition]);
        $runs = [];
        foreach ($rows as $row) $runs[] = $this->summary($row);
        return ['runs'=>$runs];
    }

    private function snapshot(array $run, bool $report=false): array
    {
        $rows = $this->query('SELECT u.slot,u.id AS unit,u.generation,u.state,u.register_id,c.active AS job,
            c.attempts,c.verified,j.mode,j.status FROM units u JOIN production_cells c ON u.id=c.unit
            LEFT JOIN production_jobs j ON j.id=c.active WHERE u.run=? ORDER BY u.slot', [$run['id']]);
        $slots = $rows->fetchAll(PDO::FETCH_ASSOC);
        vp3d_check(count($slots)===(int)$run['quantity'], 'Unexpected number of production records.',409);
        $repairs=[];
        if (!$report && $run['kind']!=='collector' && !empty($this->d->offer['seller'])
            && $this->d->allowed('sell') && $this->d->allowed('manufacture')) {
            $repairs=$this->query("SELECT u.id,p.order_id FROM units u
                JOIN test_positions p ON p.unit=u.id AND p.order_id=u.order_id
                JOIN test_orders o ON o.id=p.order_id AND o.store=u.store AND o.edition=u.edition
                WHERE u.run=? AND u.state IN ('delivered','claimed') AND p.dispatched IS NOT NULL
                AND p.refund IS NULL AND p.hold='damaged' AND o.seller=? AND o.settled IS NOT NULL
                AND o.status IN ('paid','partial_refund')",[$run['id'],$this->d->offer['seller']])->fetchAll(PDO::FETCH_KEY_PAIR);
        }
        foreach ($slots as &$cell) {
            if (isset($repairs[$cell['unit']])) $cell['repair']=$repairs[$cell['unit']];
            if ($cell['register_id'] !== null && $cell['state']==='ready') $cell['state']='counter';
            unset($cell['register_id']);
        }
        unset($cell);
        $result = ['run'=>$this->summary($run),'slots'=>$slots];
        if ($report) {
            $result['history']=$this->query('SELECT event,created,job,slots FROM production_history WHERE run=? ORDER BY seq',
                [$run['id']])->fetchAll(PDO::FETCH_ASSOC);
            foreach ($result['history'] as &$line) $line['slots']=json_decode($line['slots'], true, 4, JSON_THROW_ON_ERROR);
        }
        return $result;
    }

    private function closePress(array $b): array
    {
        $run=$this->run($b['run']??null);
        vp3d_check($this->matches($run) && ($b['approved']??false)===true,'Confirm the final count first.',409);
        $this->d->closePress($run);
        return $this->snapshot($run);
    }

    private function create(array $b): array
    {
        $request = vp3b_hex($b['request'] ?? null);
        $numbered=$b['numbered']??false;
        vp3d_check(is_bool($numbered),'Confirm numbered issues explicitly.');
        $type = $b['kind'] ?? null;
        $quantity = $b['quantity'] ?? null;
        vp3d_check(in_array($type,['qr','usb','collector'],true) && is_int($quantity) && $quantity>=1 && $quantity<=100,
            'Select a format and enter 1–100 whole copies.');
        vp3d_check(($b['approved'] ?? null)===true && ($type!=='collector' || ($b['collectorTerms'] ?? null)===true),
            'Confirm the edition, quantity and terms before reserving stock.');
        $d = $this->d;
        $existing = $this->query('SELECT * FROM production_runs WHERE store=? AND edition=? AND request=?',
            [$d->store,$d->edition,$request])->fetch(PDO::FETCH_ASSOC);
        if ($existing) {
            vp3d_check($existing['kind']===$type && (int)$existing['quantity']===$quantity &&
                (bool)$d->press($existing['id'])===$numbered,
                'The earlier request already reserved a different run.',409);
            return $this->snapshot($existing);
        }
        $d->requireCap('manufacture');
        $d->requireFulfillment();
        if ($numbered) {
            $d->requireCap('publish');
            vp3d_check($d->current() && $d->offer['bytes']+4096<=268435456,
                'Reserve room for the numbered certificate before manufacturing.',409);
        }
        $id = vp3b_id();
        $this->query('INSERT INTO production_runs(id,store,edition,request,kind,quantity,digest,revision,created)
            VALUES(?,?,?,?,?,?,?,?,?)',
            [$id,$d->store,$d->edition,$request,$type,$quantity,$d->offer['digest'],$d->offer['revision'],time()]);
        if ($numbered) $this->query('INSERT INTO test_presses(run) VALUES(?)',[$id]);
        for ($i=1; $i<=$quantity; $i++) {
            $unit = $d->allocate($type,$id,$i);
            $this->query('INSERT INTO production_cells(unit) VALUES(?)', [$unit]);
        }
        $this->record('reserved',$id,range(1,$quantity));
        return $this->snapshot($this->run($id));
    }

    private function cell(array $run, mixed $slot): array
    {
        vp3d_check(is_int($slot) && $slot>=1 && $slot<=(int)$run['quantity'], 'Choose a valid position.');
        $row = $this->query('SELECT u.*,c.active,c.attempts,c.high_water,c.verified FROM units u
            JOIN production_cells c ON c.unit=u.id WHERE u.run=? AND u.slot=? AND u.store=? AND u.edition=?',
            [$run['id'],$slot,$this->d->store,$this->d->edition])->fetch(PDO::FETCH_ASSOC);
        vp3d_check($row && $row['kind']===$run['kind'] && $row['order_id']===null &&
            $row['register_id']===null && $row['claimed']===null &&
            (($row['recipient']===null && $row['listener']===null) || $row['kind']==='collector'),
            'This unit has been assigned. Preserve its current credentials and use recipient support.',409);
        return $row;
    }

    // The private issuer attests independent verification of the original
    // recipient. No customer secrets, personal files or credentials are shared.
    public static function approveRepair(Vp3Dispatch $d,string $unit,string $order): string
    {
        vp3d_check(PHP_SAPI==='cli','Operator verification required.',403);
        $service=new self($d);
        return $d->atomic(function () use ($service,$d,$unit,$order) {
            $run=$service->run($d->unit($unit)['run']);
            $row=$service->repairCell($run,$unit,$order,null);
            if ($row['state']==='delivered') {
                // A report by a payer alone cannot revoke a gift. Once the
                // operator verifies the actual recipient, retire the insert
                // even if a station has not yet opened the repair.
                $row['generation']=$row['high_water']=(int)$row['high_water']+1;
                $d->sql('UPDATE units SET generation=? WHERE id=?',[$row['generation'],$unit]);
                $d->sql('UPDATE production_cells SET high_water=? WHERE unit=?',[$row['generation'],$unit]);
                $d->sql('DELETE FROM challenges WHERE unit=?',[$unit]);
            }
            $token=bin2hex(random_bytes(32));
            $d->sql('INSERT OR REPLACE INTO card_service_approvals VALUES(?,?,?)',
                [$unit,$service->approvalHash($row,$token),time()+900]);
            $service->record('repair-approved',$run['id'],[$row['slot']]);
            return $token;
        });
    }

    private function approvalHash(array $row,string $token): string
    {
        return $this->d->token('card-repair',vp3b_hash([$row['order_id'],$row['id'],$row['generation'],
            $row['high_water'],$row['state'],$row['listener'],$row['recipient'],vp3b_hex($token,64)]));
    }

    private function repairCell(array $run,string $unit,string $order,?string $active): array
    {
        $d=$this->d;
        $row=$this->query("SELECT u.*, c.active, c.high_water, o.offer
            FROM units u JOIN production_cells c ON c.unit=u.id
            JOIN test_positions p ON p.order_id=u.order_id AND p.line=u.line AND p.ordinal=u.ordinal
                AND p.unit=u.id AND p.run=u.run AND p.slot=u.slot AND p.kind=u.kind
            JOIN test_orders o ON o.id=p.order_id AND o.store=u.store AND o.edition=u.edition
            WHERE u.id=? AND u.run=? AND u.store=? AND u.edition=? AND u.kind=? AND o.id=? AND o.seller=?
                AND o.settled IS NOT NULL AND o.status IN ('paid','partial_refund')
                AND p.dispatched IS NOT NULL AND p.hold='damaged' AND p.refund IS NULL AND c.verified=1",
            [vp3b_hex($unit),$run['id'],$d->store,$d->edition,$run['kind'],vp3b_hex($order),$d->offer['seller']??null])->fetch(PDO::FETCH_ASSOC);
        vp3d_check($row && $row['active']===$active && $this->matches($run) && in_array($row['kind'],['usb','qr'],true)
            && $this->matches(json_decode($row['offer'],true,24,JSON_THROW_ON_ERROR))
            && (($row['state']==='delivered' && !$row['listener'] && !$row['recipient'] && !$row['claimed']) ||
                ($row['state']==='claimed' && $row['listener'] && $row['recipient'] && $row['claimed'])),
            'Check the original handoff, recipient and damage report. Sealed kits cannot be reissued.',409);
        return $row;
    }

    private function canRepair(): void
    {
        $this->d->requireCap('sell');
        $this->d->requireCap('manufacture');
        vp3d_check($this->d->current(),'Restore the approved edition before replacing a card.',409);
    }

    // One unit per repair. A sold position never becomes available stock.
    private function repair(array $b): array
    {
        $this->canRepair();
        $run=$this->run($b['run']??null);
        $station=vp3b_hex($b['station']??null);
        $request=vp3b_hex($b['request']??null);
        $unit=vp3b_hex($b['unit']??null);
        $order=vp3b_hex($b['order']??null);
        vp3d_check(($b['proof']??null)===true && ($b['custody']??null)===true,
            'Check a test print and isolate every damaged card and exposed insert.');
        $prior=$this->query('SELECT * FROM production_jobs WHERE run=? AND request=?',[$run['id'],$request])->fetch(PDO::FETCH_ASSOC);
        if ($prior) {
            $cell=json_decode($prior['cells'],true,8,JSON_THROW_ON_ERROR)[0];
            vp3d_check($prior['station']===$station && ($cell['order']??null)===$order && $cell['unit']===$unit,
                'This request belongs to another service attempt.',409);
            return $this->open($prior,$run);
        }
        $u=$this->repairCell($run,$unit,$order,null);
        $hash=$this->approvalHash($u,$b['approval']??'');
        vp3d_check($this->query('DELETE FROM card_service_approvals WHERE unit=? AND proof=? AND expires>?',
            [$unit,$hash,time()])->rowCount()===1,'Obtain a fresh independent recipient approval.',403);
        $id=vp3b_id();
        // A discarded insert never becomes active on a later attempt.
        $generation=(int)$u['high_water']+2;
        $this->query('UPDATE units SET generation=? WHERE id=?',[$generation-1,$unit]);
        $this->query('DELETE FROM challenges WHERE unit=?',[$unit]);
        $this->query('UPDATE production_cells SET active=?,high_water=?,attempts=attempts+1 WHERE unit=?',
            [$id,$generation,$unit]);
        $slot=(int)$u['slot'];
        $mode=$run['kind']==='usb'?'write':'reprint';
        $cells=[compact('order','unit','slot','generation')+['before'=>$u['state']]];
        $job=['id'=>$id,'station'=>$station,'mode'=>$mode,'cells'=>vp3b_encode($cells),'status'=>'open'];
        $result=$this->manifest($job,$run);
        $this->query('INSERT INTO production_jobs(id,run,request,station,mode,cells,signature,status,created)
            VALUES(?,?,?,?,?,?,?,?,?)',[$id,$run['id'],$request,$station,$mode,$job['cells'],$result['signature'],'open',time()]);
        $this->record('repair-started',$run['id'],[$slot],$id);
        $this->d->audit('repair.original-order',$unit,['order'=>$order,'job'=>$id]);
        return $result;
    }

    public static function stopRepair(Vp3Dispatch $d,string $unit): void
    {
        $d->sql('DELETE FROM card_service_approvals WHERE unit=?',[$unit]);
        $row=$d->sql('SELECT u.run,u.slot,c.active FROM units u JOIN production_cells c ON c.unit=u.id
            WHERE u.id=? AND u.order_id IS NOT NULL AND c.active IS NOT NULL',[$unit])->fetch();
        if (!$row) return;
        $d->sql("UPDATE production_jobs SET status='held' WHERE id=?",[$row['active']]);
        $d->sql('UPDATE production_cells SET active=NULL WHERE unit=?',[$unit]);
        (new self($d))->record('repair-held',$row['run'],[(int)$row['slot']],$row['active']);
    }

    private function begin(string $op, array $b): array
    {
        $run = $this->run($b['run'] ?? null);
        vp3d_check($this->matches($run), 'This release has changed. Resume with the original approved edition.',409);
        $mode = $op==='start' ? 'write' : $op;
        $station = vp3b_hex($b['station'] ?? null);
        $request = vp3b_hex($b['request'] ?? null);
        $slots = $mode==='write' ? [$b['slot'] ?? null] : ($b['slots'] ?? null);
        vp3d_check(is_array($slots) && array_is_list($slots) && count($slots)>=1 && count($slots)<=100,
            'Select 1–100 positions for one run.');
        foreach ($slots as $slot) vp3d_check(is_int($slot),'Select valid positions.');
        sort($slots,SORT_NUMERIC);
        vp3d_check(count(array_unique($slots))===count($slots), 'Do not include a position twice.');
        if ($mode==='write') vp3d_check(in_array($run['kind'],['usb','collector'],true),'Choose USB stock.');
        else {
            vp3d_check($run['kind']==='qr' || ($mode==='reprint' && $run['kind']==='usb'),
                'Collector kits cannot issue codes. Standard USB inserts are paired while writing.');
            vp3d_check(($b['proof'] ?? null)===true, 'Check a harmless test print first.');
            if ($mode==='reprint') vp3d_check(($b['custody'] ?? null)===true,
                'Inspect and secure each selected unsold original before reprinting.');
        }
        $previous = $this->query('SELECT * FROM production_jobs WHERE run=? AND request=?',
            [$run['id'],$request])->fetch(PDO::FETCH_ASSOC);
        if ($previous) {
            $cells = json_decode($previous['cells'],true,8,JSON_THROW_ON_ERROR);
            vp3d_check(!isset($cells[0]['order']) && $previous['mode']===$mode && $previous['station']===$station && array_column($cells,'slot')===$slots,
                'This request is already associated with another batch.',409);
            return $this->open($previous,$run);
        }
        $id = vp3b_id();
        $cells = [];
        foreach ($slots as $slot) {
            $u = $this->cell($run, $slot);
            $controlled = $u['state']==='quarantine' && ($b['controlled'] ?? false)===true;
            $verified = (bool)$u['verified'];
            $allowed = match ($mode) {
                'write' => $u['state']==='pending' || ($controlled && $run['kind']!=='collector'),
                'print' => $u['state']==='pending' || ($controlled && !$verified),
                'reprint' => $verified && ($u['state']==='ready' || $controlled)
            };
            vp3d_check($allowed && !$u['active'], "Position $slot cannot be replaced or started again. Inspect it first.",409);
            // A spoiled insert is never made usable by a future job. Increment even
            // when the previous pending generation was aborted before activation.
            $generation = 1+(int)$u['high_water'];
            $cells[]=['slot'=>$slot,'unit'=>$u['id'],'generation'=>$generation,'before'=>$u['state']];
            $this->query('UPDATE production_cells SET attempts=attempts+1,active=?,high_water=? WHERE unit=?',
                [$id,$generation,$u['id']]);
            $this->query('UPDATE units SET state=? WHERE id=?',[$mode==='write'?'writing':'printing',$u['id']]);
        }
        $job = ['id'=>$id,'station'=>$station,'mode'=>$mode,'cells'=>vp3b_encode($cells),'status'=>'open'];
        $result=$this->manifest($job,$run);
        $this->query('INSERT INTO production_jobs(id,run,request,station,mode,cells,signature,status,created)
            VALUES(?,?,?,?,?,?,?,?,?)',[$id,$run['id'],$request,$station,$mode,$job['cells'],$result['signature'],'open',time()]);
        $this->record($mode,$run['id'],$slots,$id);
        return $result;
    }

    private function manifest(array $job, array $run): array
    {
        $cards = [];
        foreach (json_decode($job['cells'], true, 8, JSON_THROW_ON_ERROR) as $cell) {
            $slot = $cell['slot'];
            $unit = $cell['unit'];
            $repair=isset($cell['order']);
            if ($repair) {
                $this->canRepair();
                $u=$this->repairCell($run,$unit,$cell['order'],$job['id']);
                vp3d_check((int)$u['slot']===$slot && (int)$u['generation']+1===$cell['generation'],
                    'The original service position changed.',409);
                $this->d->checkRepairDelivery($u);
            } else $u = $this->cell($run,$slot);
            $generation = $cell['generation'];
            vp3d_check($u['id']===$unit && $u['active']===$job['id'] && (int)$u['high_water']===$generation &&
                $u['state']===($repair?$cell['before']:($job['mode']==='write'?'writing':'printing')), 'Production assignment changed.',409);
            $serial = strtoupper(substr($run['id'],0,7)).'-'.sprintf('%03d',$slot);
            $insert = strtoupper(substr($this->d->token('insert', "$unit:$generation"),0,10));
            $card = compact('slot','unit','serial','insert','generation');
            if ($run['kind']!=='collector') {
                if ($repair && $u['state']==='claimed') {
                    $card['restore']=true;
                    $card['code']=$unit;
                    $card['url']=explode('#',$this->d->url($unit,$generation),2)[0].'#'.$unit;
                } else {
                    $card['code']=$this->d->code($unit,$generation);
                    $card['url']=$this->d->url($unit,$generation);
                }
            }
            if ($run['kind']==='usb') {
                $card['voucher']=strtoupper(substr($this->d->token('service', "$unit:$generation"),0,32));
                if ($job['mode']==='write') {
                    $factory=$this->d->factory($unit,$repair);
                    if ($repair) {
                        $original=$this->query("SELECT readback FROM production_jobs
                            WHERE run=? AND status='finish' AND mode='write'
                            AND json_extract(cells,'$[0].unit')=? ORDER BY rowid LIMIT 1",[$run['id'],$unit])->fetchColumn();
                        vp3d_check($original && hash_equals($original,$factory['digest']),
                            'Restore the exact USB image from the original verified write.',409);
                    }
                    $card+=array_intersect_key($factory,array_flip(['digest','bytes','rootId','children']));
                }
            }
            $cards[]=$card;
        }
        $payload=['job'=>$job['id'],'run'=>$run['id'],'kind'=>$run['kind'],'station'=>$job['station'],
            'mode'=>$job['mode'],'edition'=>$run['edition'],'revision'=>$run['revision'],'digest'=>$run['digest'],'cards'=>$cards];
        if ($repair) $payload['repair']=$cell['order'];
        $payload['signature']=$this->d->token('production',vp3b_hash($payload));
        return $payload;
    }

    private function open(array $job,array $run): array
    {
        vp3d_check(in_array($job['status'],['open','verified'],true) && $this->matches($run),
            'This job is closed or the edition changed. Reopen the production report.',409);
        $manifest=$this->manifest($job,$run);
        vp3d_check(hash_equals($job['signature'],$manifest['signature']), 'The insert or source changed. Hold the affected stock.',409);
        $manifest['verified']=$job['status']==='verified';
        return $manifest;
    }

    private function decide(string $op, array $b): array
    {
        $id = vp3b_hex($b['job'] ?? null);
        $job = $this->query('SELECT * FROM production_jobs WHERE id=?',[$id])->fetch(PDO::FETCH_ASSOC);
        vp3d_check($job && $job['station']===($b['station'] ?? null), 'Resume at the original station or hold the stock for inspection.',409);
        $run = $this->run($job['run']);
        if ($op==='resume') return $this->open($job,$run);
        $decision=vp3b_hash([$op,$b]);
        if (($job['decision'] ?? null)===$decision) {
            return $op==='verify' ? ['verified'=>$job['status']==='verified'] : $this->snapshot($run);
        }
        $manifest = $this->open($job,$run);
        if ($op!=='abort') vp3d_check($job['signature']===($b['signature'] ?? null),
            'Check the signed production job before continuing.',409);
        $cards = $manifest['cards'];
        $slots = array_column($cards,'slot');
        $spoiled = [];
        $repair=isset($manifest['repair']);
        if ($repair && in_array($op,['confirm','finish'],true)) {
            vp3d_check(($b['recipientChecked']??false)===true && empty($b['spoiled']),
                'Confirm the original recipient and the intact replacement before handoff.',409);
        }
        if ($job['mode']==='write') {
            $c = $cards[0];
            $collector = $run['kind']==='collector';
            if ($op==='verify') {
                vp3d_check($job['status']==='open', 'Read-back is already complete.',409);
                $expected = $collector ? $this->d->collectorFile($c['unit']) : $c;
                $verified=($b['digest'] ?? null)===$expected['digest'] && ($b['bytes'] ?? null)===$expected['bytes'];
                $this->query('UPDATE production_jobs SET status=?,decision=?,readback=? WHERE id=?',
                    [$verified?'verified':'failed',$decision,$verified?$expected['digest']:null,$id]);
                if (!$verified) {
                    if ($repair) self::stopRepair($this->d,$c['unit']);
                    else $this->quarantine($c['unit']);
                }
                $this->record($verified?'verified':'failed-readback',$run['id'],$slots,$id);
                return ['verified'=>$verified];
            }
            vp3d_check($op==='finish' && $job['status']==='verified', 'Read the written file back before matching the insert.',409);
            vp3d_check(($b['ejected'] ?? null)===true && ($b['custody'] ?? null)===true &&
                strtoupper(trim((string)($b['insert'] ?? '')))===$c['insert'],
                'Safely eject the card and check the public reference on the sealed insert.',409);
            if ($collector) {
                $unit = $this->d->unit($c['unit']);
                vp3d_check(!empty($unit['recipient']) && ($b['collectorSealed'] ?? null)===true,
                    'Verify and seal the matching offline collector kit.',409);
                vp3d_check($this->d->collectorFile($c['unit'])['digest']===$job['readback'],
                    'The offline kit changed after verification.',409);
            }
        } else {
            vp3d_check($job['status']==='open' && in_array($op,['confirm','abort'],true),
                'Use a print confirmation for this job.',409);
            if ($op==='confirm') {
                vp3d_check(($b['matched'] ?? null)===true && ($b['custody'] ?? null)===true,
                    'Match the printed serials and confirm seller custody.');
                $spoiled=$b['spoiled'] ?? [];
                vp3d_check(is_array($spoiled) && array_is_list($spoiled) && count($spoiled)<=count($slots), 'Invalid spoiled positions.');
                foreach ($spoiled as $slot) vp3d_check(in_array($slot,$slots,true), 'Only mark cells from this sheet.');
            } else {
                vp3d_check(($b['destroyed'] ?? null)===true, 'Account for and destroy every unused copy from this job.');
            }
        }
        foreach (json_decode($job['cells'],true,8,JSON_THROW_ON_ERROR) as $cell) {
            if ($repair) {
                if ($op==='abort') {
                    self::stopRepair($this->d,$cell['unit']);
                    continue;
                }
                $this->query('UPDATE units SET generation=? WHERE id=?',[$cell['generation'],$cell['unit']]);
                $this->query('UPDATE production_cells SET active=NULL WHERE unit=?',[$cell['unit']]);
                $this->query('UPDATE test_positions SET hold=NULL WHERE order_id=? AND unit=?',[$cell['order'],$cell['unit']]);
                $this->record('repair-handed-over',$run['id'],[$cell['slot']],$id);
                continue;
            }
            if (in_array($cell['slot'],$spoiled,true) || ($op==='abort' && $job['mode']!=='reprint')) {
                $this->quarantine($cell['unit']);
                continue;
            }
            if ($op==='abort') {
                $this->query('UPDATE units SET state=? WHERE id=?',[$cell['before'],$cell['unit']]);
                $this->query('UPDATE production_cells SET active=NULL WHERE unit=?',[$cell['unit']]);
                continue;
            }
            $this->query("UPDATE units SET state='ready',generation=? WHERE id=?",[$cell['generation'],$cell['unit']]);
            $this->query('UPDATE production_cells SET active=NULL,verified=1 WHERE unit=?',[$cell['unit']]);
        }
        $this->query('UPDATE production_jobs SET status=?,decision=? WHERE id=?',[$op,$decision,$id]);
        $this->record($op,$run['id'],$slots,$id);
        if ($spoiled) $this->record('spoiled',$run['id'],$spoiled,$id);
        return $this->snapshot($run);
    }

    private function quarantine(string $unit): void
    {
        $this->query("UPDATE units SET state='quarantine' WHERE id=?",[$unit]);
        $this->query('UPDATE production_cells SET active=NULL WHERE unit=?',[$unit]);
    }

    private function isolate(string $op, array $b): array
    {
        $run = $this->run($b['run'] ?? null);
        $slot = $b['slot'] ?? null;
        if ($op==='hold' && is_int($slot)) {
            $sold=$this->query("SELECT u.id,c.active FROM units u JOIN production_cells c ON c.unit=u.id
                WHERE u.run=? AND u.slot=? AND u.order_id IS NOT NULL AND c.active IS NOT NULL",
                [$run['id'],$slot])->fetch(PDO::FETCH_ASSOC);
            if ($sold) {
                $this->canRepair();
                vp3d_check(($b['job']??null)===$sold['active'],'Check the active replacement attempt.',409);
                self::stopRepair($this->d,$sold['id']);
                return $this->snapshot($run);
            }
        }
        $u = $this->cell($run,$slot);
        if ($op==='cancel') {
            vp3d_check(in_array($u['state'],['pending','cancelled'],true) && !$u['active'] && !(int)$u['attempts'],
                'Only a never-exposed position can be cancelled.',409);
            if ($u['state']!=='cancelled') {
                $this->query("UPDATE units SET state='cancelled' WHERE id=?",[$u['id']]);
                $this->record('cancelled',$run['id'],[$slot]);
            }
        } elseif ($u['state']!=='quarantine') {
            vp3d_check(in_array($u['state'],['writing','pending','ready','printing'],true),
                'Use recipient support for distributed or disputed copies.',409);
            $reason = $b['reason'] ?? 'inspection';
            vp3d_check(in_array($reason,['inspection','interrupted','damaged','missing','mismatch'],true),
                'Choose an inspection reason.');
            $slots=[$slot];
            if ($u['active']) {
                // A second station may stop a job, never continue writing it.
                // Preserve all potentially exposed cells pending an inspection.
                vp3d_check(($b['job'] ?? null)===$u['active'],'Select the exact open attempt to quarantine.',409);
                $cells = $this->query('SELECT cells FROM production_jobs WHERE id=?',[$u['active']])->fetchColumn();
                $slots = array_column(json_decode($cells,true,8,JSON_THROW_ON_ERROR),'slot');
                $this->query("UPDATE production_jobs SET status='held' WHERE id=?",[$u['active']]);
            }
            foreach ($slots as $affected) {
                $cell = $this->cell($run,$affected);
                vp3d_check($cell['active']===$u['active'], 'Production assignment changed.',409);
                $this->quarantine($cell['id']);
            }
            $this->record('hold-'.$reason,$run['id'],$slots,$u['active']);
        }
        return $this->snapshot($run);
    }
}
