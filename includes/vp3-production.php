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
        if (!self::writable($d,$unit)) return false;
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
        foreach ($slots as &$cell) {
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
            vp3d_check($previous['mode']===$mode && $previous['station']===$station && array_column($cells,'slot')===$slots,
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
            $u = $this->cell($run,$slot);
            $unit = $cell['unit'];
            $generation = $cell['generation'];
            vp3d_check($u['id']===$unit && $u['active']===$job['id'] && (int)$u['high_water']===$generation &&
                $u['state']===($job['mode']==='write'?'writing':'printing'), 'Production assignment changed.',409);
            $serial = strtoupper(substr($run['id'],0,7)).'-'.sprintf('%03d',$slot);
            $insert = strtoupper(substr($this->d->token('insert', "$unit:$generation"),0,10));
            $card = compact('slot','unit','serial','insert','generation');
            if ($run['kind']!=='collector') {
                $card['code']=$this->d->code($unit,$generation);
                $card['url']=$this->d->url($unit,$generation);
            }
            if ($run['kind']==='usb') {
                $card['voucher']=strtoupper(substr($this->d->token('service', "$unit:$generation"),0,32));
                if ($job['mode']==='write') {
                    $factory=$this->d->factory($unit);
                    $card+=array_intersect_key($factory,array_flip(['digest','bytes','rootId','children']));
                }
            }
            $cards[]=$card;
        }
        $payload=['job'=>$job['id'],'run'=>$run['id'],'kind'=>$run['kind'],'station'=>$job['station'],
            'mode'=>$job['mode'],'edition'=>$run['edition'],'revision'=>$run['revision'],'digest'=>$run['digest'],'cards'=>$cards];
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
        if ($job['mode']==='write') {
            $c = $cards[0];
            $collector = $run['kind']==='collector';
            if ($op==='verify') {
                vp3d_check($job['status']==='open', 'Read-back is already complete.',409);
                $expected = $collector ? $this->d->collectorFile($c['unit']) : $c;
                $verified=($b['digest'] ?? null)===$expected['digest'] && ($b['bytes'] ?? null)===$expected['bytes'];
                $this->query('UPDATE production_jobs SET status=?,decision=?,readback=? WHERE id=?',
                    [$verified?'verified':'failed',$decision,$verified?$expected['digest']:null,$id]);
                if (!$verified) $this->quarantine($c['unit']);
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
