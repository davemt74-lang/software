<?php
declare(strict_types=1);

// Private test register only. Keep the signed correction and each delivered
// HPKE envelope separate. A listener retry returns exact bytes. Changing the
// listener key never edits the factory file or any older delivery.
trait Vp3EditionHistory
{
    private function installHistory(): void {
        $this->db->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS test_presses (
 run TEXT PRIMARY KEY REFERENCES production_runs(id), closed INTEGER, issued INTEGER,
 statement TEXT, fingerprint TEXT
);
CREATE TABLE IF NOT EXISTS test_statements (
 unit TEXT NOT NULL REFERENCES units(id), seq INTEGER NOT NULL, request TEXT NOT NULL,
 change_hash TEXT NOT NULL, signed TEXT NOT NULL, PRIMARY KEY(unit,seq), UNIQUE(unit,request)
);
CREATE TABLE IF NOT EXISTS test_sealed_updates (
 unit TEXT NOT NULL, recipient TEXT NOT NULL, seq INTEGER NOT NULL, digest TEXT NOT NULL,
 ciphertext TEXT NOT NULL, PRIMARY KEY(unit,recipient,seq),
 FOREIGN KEY(unit,seq) REFERENCES test_statements(unit,seq)
);
SQL);
    }

    private function revisionInput(): array {
        return ['dispatch'=>$this->dir.'/offers/'.$this->edition,'dispatchDigest'=>$this->offer['dispatchDigest'],
            'edition'=>$this->edition];
    }

    public function press(string $run): ?array {
        return $this->sql('SELECT p.closed,p.issued,p.statement,p.fingerprint FROM test_presses p
            JOIN production_runs r ON r.id=p.run WHERE p.run=? AND r.edition=? AND r.store=?',
            [$run,$this->edition,$this->store])->fetch() ?: null;
    }

    public function closePress(array $run): void {
        $this->requireCap('manufacture');
        $saved=$this->press($run['id']);
        vp3d_check($saved,'Only a numbered issue has a signed count.',409);
        if ($saved['closed']) return;
        // A verified card is counted once, independent of reprints, order
        // state, claim, cancellations and later support activity.
        $counts=$this->sql("SELECT COUNT(*) n,SUM(c.verified) issued,
            SUM(CASE WHEN c.active IS NOT NULL OR u.state='quarantine'
                OR (c.verified=0 AND u.state<>'cancelled') THEN 1 ELSE 0 END) open
            FROM production_cells c JOIN units u ON c.unit=u.id WHERE u.run=?",[$run['id']])->fetch();
        vp3d_check((int)$counts['n']===(int)$run['quantity'] && (int)$counts['open']===0,
            'Verify every released card and resolve incomplete or quarantined positions first.',409);
        $issued=(int)$counts['issued'];
        $closed=time();
        $data=['mode'=>'count','run'=>$run['id'],'total'=>(int)$run['quantity']]+compact('issued','closed');
        $this->worker('revision',$this->revisionInput()+$data,function ($job,$output) use ($run,$issued,$closed) {
            $statement=vp3b_text($output['statement'],4096);
            $fingerprint=vp3b_hex($output['fingerprint'],64);
            $this->sql('UPDATE test_presses SET closed=?,issued=?,statement=?,fingerprint=? WHERE run=? AND closed IS NULL',
                [$closed,$issued,$statement,$fingerprint,$run['id']]);
            $this->audit('production.closed',$run['id'],compact('issued','fingerprint'));
        });
    }

    private function signedHistory(string $unit): array {
        $rows=$this->sql('SELECT * FROM test_statements WHERE unit=? ORDER BY seq',[$unit])->fetchAll();
        $events=$this->sql("SELECT detail FROM dispatch_events WHERE store=? AND edition=? AND ref=?
            AND event='correction.approved' ORDER BY seq",[$this->store,$this->edition,$unit])->fetchAll(PDO::FETCH_COLUMN);
        vp3d_check(count($rows)===count($events),'Restore complete approved history before proceeding.',409);
        $records=[];
        foreach ($rows as $i=>$row) {
            $seq=$i+1;
            $box=base64_decode($row['signed'],true);
            vp3d_check(function_exists('sodium_crypto_secretbox_open'),'Restore sodium support for signed history.',409);
            $key=hex2bin($this->token('statement-key',vp3b_hash([$unit,$seq,$row['request'],$row['change_hash']])));
            vp3d_check($row['seq']===$seq && $box!==false && strlen($box)>40 &&
                $events[$i]===vp3b_encode(['seq'=>$seq,'digest'=>hash('sha256',$box)]),
                'Restore the approved signed history.',409);
            $signed=sodium_crypto_secretbox_open(substr($box,24),substr($box,0,24),$key);
            vp3d_check($signed!==false,'The signed history changed. Restore the original.',409);
            $records[]=$signed;
        }
        return $records;
    }

    private function updateRows(string $unit,string $recipient,int $expected): array {
        $rows=$this->sql('SELECT seq,digest,ciphertext FROM test_sealed_updates WHERE unit=? AND recipient=? ORDER BY seq',
            [$unit,$recipient])->fetchAll();
        vp3d_check(count($rows)===$expected,'Restore all approved updates.',409);
        $out=[];
        foreach ($rows as $i=>$row) {
            $cipher=base64_decode($row['ciphertext'],true);
            $seq=$i+1;
            vp3d_check($row['seq']===$seq && $cipher!==false && hash_equals($row['digest'],hash('sha256',$cipher)),
                'A sealed update is damaged. Restore the original.',409);
            $out[]=['name'=>'approved-'.$seq.'.vp3u','bytes'=>strlen($cipher),'digest'=>$row['digest']];
        }
        return $out;
    }

    private function revisionJob(string $unit,string $owner,array $records,array $params=[]): void {
        $folder=$this->path($unit);
        $meta=vp3b_read($folder.'/index.json');
        $count=count($records);
        $sign=(bool)$params;
        $input=$this->revisionInput()+['mode'=>$sign?'sign':'seal','unit'=>$unit,'recipient'=>$owner,
            'private'=>$folder.'/unit.private','unitDigest'=>$meta['unitDigest'],'count'=>$count]+$params;
        $this->worker('revision',$input,function ($job,$out) use ($count,$unit,$owner,$params,$sign) {
            $total=$count+(int)$sign;
            vp3d_check(($out['count']??0)===$total,'Incomplete update history.',409);
            if ($sign) {
                $request=$params['request'];
                $hash=$params['change_hash'];
                $key=hex2bin($this->token('statement-key',vp3b_hash([$unit,$total,$request,$hash])));
                $nonce=random_bytes(24);
                $signed=file_get_contents($job.'/signed');
                vp3d_check($signed!==false && strlen($signed)>0 && strlen($signed)<=1048576,'Invalid signed update.',409);
                $box=$nonce.sodium_crypto_secretbox($signed,$nonce,$key);
                $this->sql('INSERT INTO test_statements VALUES(?,?,?,?,?)',[$unit,$total,$request,$hash,base64_encode($box)]);
                $this->audit('correction.approved',$unit,['seq'=>$total,'digest'=>hash('sha256',$box)]);
            }
            // Preserve existing envelopes byte for byte, even if a second
            // correction supersedes one. A new recipient gets a full set.
            for ($i=$sign?$count:0;$i<$total;$i++) {
                $body=file_get_contents($job.'/wrapped-'.$i);
                vp3d_check($body!==false && strlen($body)>0 && strlen($body)<=1048576,'Incomplete owner envelope.',409);
                $this->sql('INSERT INTO test_sealed_updates VALUES(?,?,?,?,?)',
                    [$unit,$owner,$i+1,hash('sha256',$body),base64_encode($body)]);
            }
            $this->updateRows($unit,$owner,$total);
        },$records);
    }

    public function correction(string $op,array $input): array {
        $this->requireCap('publish');
        vp3d_check(function_exists('sodium_crypto_secretbox'),'Enable sodium for the private correction archive.',409);
        $unit=vp3b_hex($input['unit']??null);
        $u=$this->unit($unit);
        vp3d_check($u['state']==='claimed' && $u['kind']!=='collector' &&
            $u['order_id']===vp3b_hex($input['order']??null) &&
            !empty($this->delivery($unit,$u['recipient'])['digest']),
            'Select a delivered personal copy in this order.',409);
        $records=$this->signedHistory($unit);
        $this->updateRows($unit,$u['recipient'],count($records));
        if ($op==='credits') {
            $facts=$this->worker('revision',$this->revisionInput()+['mode'=>'list'],static fn($job,$meta)=>$meta['rows']);
            return ['facts'=>$facts,'count'=>count($records)];
        }
        $action=$input['decision']??'';
        vp3d_check(in_array($action,['corrected','withdrawn','disputed'],true) && ($input['approved']??false)===true,
            'Approve a specific correction or withdrawal.');
        $credit=trim(vp3b_text($input['credit']??'',256));
        if ($credit==='') $credit=null;
        $range=$input['range']??null;
        vp3d_check($range===null || (is_array($range) && array_is_list($range) && count($range)===1 &&
            is_array($range[0]) && array_is_list($range[0]) && count($range[0])===2 &&
            is_int($range[0][0]) && is_int($range[0][1]) && $range[0][0]>=0 && $range[0][1]>$range[0][0]),
            'Use a positive interval in original recording samples.');
        vp3d_check($action==='corrected'?($credit!==null || $range!==null):($credit===null && $range===null),
            'Select a changed credit or a narrower interval for a correction only.');
        $statement=vp3b_hex($input['statement']??null);
        $request=vp3b_hex($input['request']??null);
        $params=compact('action','credit','range','statement');
        $hash=vp3b_hash($params);
        $prior=$this->sql('SELECT change_hash FROM test_statements WHERE unit=? AND request=?',[$unit,$request])->fetchColumn();
        if ($prior!==false) vp3d_check($prior===$hash,'This request already signed another correction.',409);
        else {
            vp3d_check(($input['count']??null)===count($records) && count($records)<512,
                'Reload the correction history before signing.',409);
            $this->revisionJob($unit,$u['recipient'],$records,$params+['issued'=>time(),'request'=>$request,'change_hash'=>$hash]);
        }
        return ['count'=>count($records)+(int)($prior===false)];
    }
}
