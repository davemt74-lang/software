<?php
declare(strict_types=1);

require_once __DIR__.'/vp3-builder-core.php';
require_once __DIR__.'/vp3-orders.php';
require_once __DIR__.'/vp3-production.php';
require_once __DIR__.'/vp3-edition-history.php';

function vp3d_check($ok,string $msg,int $status=422): void {
    vp3b_require($ok,$msg,$status);
}

// This isolated register has no production transport, checkout, or credentials.
final class Vp3Dispatch {
    use Vp3EditionHistory;
    public readonly PDO $db;
    private string $key;
    public readonly array $offer;

    public function __construct(
        public readonly string $dir,
        public readonly string $store,
        public readonly string $edition,
        array $offer,
        private array $options=[]
    ) {
        vp3b_hex($store);
        vp3b_hex($edition);
        vp3d_check(($options['environment'] ?? 'test')==='test' && ($offer['environment'] ?? 'test')==='test'
            && (PHP_SAPI==='cli' || vp3d_enabled()),'Private rehearsal unavailable.',403);
        $this->offer=$offer+['environment'=>'test','amount'=>1000,'currency'=>'USD'];
        vp3b_dir($dir);
        $this->db=self::database($dir);
        $this->db->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS units (
 id TEXT PRIMARY KEY, store TEXT NOT NULL, edition TEXT NOT NULL, kind TEXT NOT NULL,
 run TEXT, slot INTEGER, state TEXT NOT NULL, generation INTEGER NOT NULL DEFAULT 1,
 order_id TEXT, line TEXT, ordinal INTEGER, register_id TEXT, listener TEXT, recipient TEXT,
 claimed INTEGER, created INTEGER NOT NULL, UNIQUE(run,slot)
);
CREATE INDEX IF NOT EXISTS stock_by_offer ON units(store,edition,kind,state);
CREATE TABLE IF NOT EXISTS file_ids (
 file_id TEXT PRIMARY KEY, unit TEXT NOT NULL REFERENCES units(id), position INTEGER NOT NULL,
 UNIQUE(unit,position)
);
CREATE TABLE IF NOT EXISTS sealed_offers (
 store TEXT NOT NULL, edition TEXT NOT NULL, offer TEXT NOT NULL, PRIMARY KEY(store,edition)
);
CREATE TABLE IF NOT EXISTS dispatch_config (name TEXT PRIMARY KEY, value TEXT NOT NULL);
CREATE TABLE IF NOT EXISTS dispatch_events (
 seq INTEGER PRIMARY KEY, store TEXT NOT NULL, edition TEXT NOT NULL,
 event TEXT NOT NULL, ref TEXT NOT NULL, detail TEXT NOT NULL, at INTEGER NOT NULL
);
CREATE TABLE IF NOT EXISTS test_profiles (listener TEXT PRIMARY KEY, recipient TEXT UNIQUE NOT NULL);
CREATE TABLE IF NOT EXISTS replacement_credentials (
 listener TEXT NOT NULL REFERENCES test_profiles(listener), version INTEGER NOT NULL CHECK(version>1),
 recipient TEXT UNIQUE NOT NULL, PRIMARY KEY(listener,version)
);
CREATE TABLE IF NOT EXISTS owner_assistance (
 unit TEXT PRIMARY KEY REFERENCES units(id), recipient TEXT NOT NULL, proof TEXT NOT NULL, expires INTEGER NOT NULL
);
CREATE TABLE IF NOT EXISTS guest_routes (
 unit TEXT PRIMARY KEY REFERENCES units(id), listener TEXT NOT NULL, recipient TEXT NOT NULL,
 generation INTEGER NOT NULL, verified INTEGER NOT NULL
);
CREATE TABLE IF NOT EXISTS challenges (
 id TEXT PRIMARY KEY, unit TEXT NOT NULL, generation INTEGER NOT NULL, listener TEXT NOT NULL,
 recipient TEXT NOT NULL, answer TEXT NOT NULL, expires INTEGER NOT NULL, collector INTEGER NOT NULL
);
CREATE INDEX IF NOT EXISTS challenge_deadline ON challenges(expires);
CREATE TABLE IF NOT EXISTS assistance_challenges (
 nonce TEXT PRIMARY KEY REFERENCES challenges(id) ON DELETE CASCADE, proof TEXT NOT NULL, version INTEGER NOT NULL
);
CREATE TABLE IF NOT EXISTS deliveries (
 unit TEXT PRIMARY KEY, recipient TEXT NOT NULL, digest TEXT NOT NULL, bytes INTEGER NOT NULL, issued INTEGER NOT NULL
);
CREATE TABLE IF NOT EXISTS delivery_replacements (
 unit TEXT NOT NULL REFERENCES deliveries(unit), recipient TEXT NOT NULL, version INTEGER NOT NULL,
 previous TEXT NOT NULL, digest TEXT, bytes INTEGER, issued INTEGER,
 PRIMARY KEY(unit,version), UNIQUE(unit,recipient), UNIQUE(unit,previous)
);
SQL);
        Vp3Orders::install($this->db);
        Vp3Production::install($this->db);
        $this->installHistory();
        $this->sql("INSERT OR IGNORE INTO dispatch_config VALUES('test-key',?)",[bin2hex(random_bytes(32))]);
        $this->key=hex2bin($this->sql("SELECT value FROM dispatch_config WHERE name='test-key'")->fetchColumn());
    }

    public static function database(string $dir): PDO {
        $db=new PDO('sqlite:'.$dir.'/dispatch-test.sqlite',null,null,[
            PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
        $db->exec('PRAGMA busy_timeout=8000;PRAGMA foreign_keys=ON;PRAGMA synchronous=FULL');
        return $db;
    }

    public function sql(string $query,array $args=[]): PDOStatement {
        $stmt=$this->db->prepare($query);
        $stmt->execute($args);
        return $stmt;
    }

    public function atomic(callable $fn): mixed {
        $this->db->exec('BEGIN IMMEDIATE');
        try {
            $result=$fn();
            $this->db->exec('COMMIT');
            return $result;
        } catch (Throwable $e) {
            $this->db->exec('ROLLBACK');
            throw $e;
        }
    }

    public function token(string $purpose,string $data): string {
        return hash_hmac('sha256',vp3b_encode(['vp3-test-v1',$this->store,$this->edition,$purpose,$data]),$this->key);
    }

    public function code(string $unit,int $generation): string {
        return vp3b_hex($unit).'-'.substr($this->token('invite',"$unit/$generation"),0,32);
    }

    public function url(string $unit,int $generation): string {
        return ($this->options['origin'] ?? 'https://example.invalid').'/vp3-claim.php#'.$this->code($unit,$generation);
    }

    public function returnCode(array $u): string {
        return $u['id'].'-'.substr($this->token('preflight',$u['id'].'/'.$u['generation']),0,32);
    }

    public function returnRoute(array $u): ?array {
        return $this->sql('SELECT listener,recipient FROM guest_routes WHERE unit=? AND generation=?',
            [$u['id'],$u['generation']])->fetch() ?: null;
    }

    public function claimsPaused(): bool {
        return ($this->options['claimsPaused'] ?? false) === true;
    }

    public function sourceReview(): ?string {
        return $this->options['sourceReview']??null;
    }

    // Tie a new run or reservation to the exact reviewed request. Retries
    // may repeat the same idempotency key but cannot allocate other stock.
    public function reviewStock(array $request): string {
        vp3d_check($this->current() && $this->sourceReview() &&
            ($request['edition']??null)===$this->edition && in_array($request['action']??null,['reserve','create'],true),
            'Confirm current rights for this frozen edition.',403);
        $this->requireCap($request['action']==='reserve'?'sell':'manufacture');
        vp3b_hex($request['request']??null);
        return $this->token('stock-review',vp3b_hash([$this->sourceReview(),$request]));
    }

    public function current(): bool {
        return ($this->options['current'] ?? true)===true;
    }

    public function allowed(string $capability): bool {
        if (!in_array($capability,['sell','manufacture','publish'],true)) return false;
        return ($this->options[$capability] ?? (PHP_SAPI==='cli'))===true;
    }

    public function requireCap(string $capability): void {
        vp3d_check($this->allowed($capability),'This seller has no current permission for that action.',403);
    }

    public function audit(string $event,string $ref,array $detail=[]): void {
        $this->sql('INSERT INTO dispatch_events(store,edition,event,ref,detail,at) VALUES(?,?,?,?,?,?)',
            [$this->store,$this->edition,$event,$ref,vp3b_encode($detail),time()]);
    }

    public function allocate(string $kind,?string $run=null,?int $slot=null): string {
        $digital=$kind==='digital';
        vp3d_check($digital ? ($run===null && $slot===null) :
            (in_array($kind,['usb','qr','collector'],true) && $run && $slot>0),'Choose a valid dispatch type.');
        $this->requireCap($digital?'sell':'manufacture');
        $id=vp3b_id();
        $this->sql('INSERT INTO units(id,store,edition,kind,run,slot,state,created) VALUES(?,?,?,?,?,?,?,?)',
            [$id,$this->store,$this->edition,$kind,$run,$slot,$digital?'reserved':'pending',time()]);
        $children=($this->offer['kind'] ?? 'single')==='single' ? 0 : (int)($this->offer['tracks'] ?? 0);
        vp3d_check($children>=0 && $children<=40,'Invalid wrapper count.');
        for ($n=0;$n<=$children;$n++) {
            $this->sql('INSERT INTO file_ids VALUES(?,?,?)',[vp3b_id(),$id,$n]);
        }
        $this->audit('reserved-unit',$id,['kind'=>$kind,'slot'=>$slot]);
        return $id;
    }

    public function unit(string $id): array {
        $row=$this->sql('SELECT * FROM units WHERE id=? AND store=? AND edition=?',
            [vp3b_hex($id),$this->store,$this->edition])->fetch();
        vp3d_check($row,'Item unavailable for this edition.',404);
        return $row;
    }

    public function saveOffer(string $source): void {
        $this->requireCap('publish');
        $dest=$this->dir.'/offers/'.vp3b_hex($this->edition);
        $digest=vp3b_hex($this->offer['dispatchDigest'],64);
        $this->atomic(function () use ($source,$dest,$digest) {
            $encoded=vp3b_encode($this->offer);
            $row=$this->sql('SELECT offer FROM sealed_offers WHERE store=? AND edition=?',[$this->store,$this->edition])->fetchColumn();
            vp3d_check(!$row || hash_equals($row,$encoded),'Frozen offer changed. Create a new edition.',409);
            if (!$row) {
                vp3d_check(is_file($source) && !is_link($source) && hash_file('sha256',$source)===$digest,
                    'Restore the original frozen edition before distribution.',409);
                vp3b_dir(dirname($dest));
                $tmp=$dest.'.'.vp3b_id();
                try {
                    vp3d_check(copy($source,$tmp) && hash_file('sha256',$tmp)===$digest &&
                        rename($tmp,$dest),'Unable to archive the issue material.',507);
                } finally { if (is_file($tmp)) unlink($tmp); }
                $this->sql('INSERT INTO sealed_offers VALUES(?,?,?)',[$this->store,$this->edition,$encoded]);
                $this->audit('archived',$this->edition,['revision'=>$this->offer['revision']]);
            }
        });
    }

    private ?string $verifiedProfile=null;

    // Invoke once per HTTP request, before taking the SQLite write lock.
    // An older order never needs this probe to read its archived media.
    public function inspectWorker(): ?string {
        $this->verifiedProfile=null;
        $path=$this->dir.'/offers/'.$this->edition;
        $digest=$this->offer['dispatchDigest']??'';
        if (!is_file($path) || is_link($path) || !preg_match('/^[0-9a-f]{64}$/D',$digest)) return null;
        $r=vp3b_preflight($this->options['worker']??'','dispatch',$this->dir,
            ['dispatch'=>$path,'dispatchDigest'=>$digest,'edition'=>$this->edition]);
        return $this->verifiedProfile=($r && ($r['digest']??null)===$digest &&
            ($r['edition']??null)===$this->edition && in_array($r['profile']??null,['VP3M 1.0','VP3M 1.1'],true))
            ? $r['profile'] : null;
    }

    public function requireFulfillment(): void {
        // Standalone ledger tests supply no HTTP site or register issuer.
        if (PHP_SAPI==='cli' && !isset($this->options['site'])) {
            if (!array_key_exists('worker',$this->options)) return;
            $this->inspectWorker();
        }
        vp3d_check($this->verifiedProfile!==null,
            'Private fulfillment is unavailable. Keep the original order and retry when the issuer is ready.',503);
    }

    private function worker(string $action,array $data,callable $accept,array $records=[]): mixed {
        $worker=$this->options['worker'] ?? '';
        vp3d_check(vp3b_worker_path($worker) && function_exists('proc_open'),
            'Install the private VP3 dispatch worker outside the storefront.',503);
        $job=vp3b_dir($this->dir.'/jobs/'.vp3b_id());
        $proc=null;
        try {
            foreach ($records as $i=>$bytes) {
                vp3d_check(file_put_contents($job.'/history-'.$i,$bytes)===strlen($bytes),'Could not stage the approved history.',507);
            }
            vp3b_atomic($job.'/input.json',['environment'=>'test']+$data);
            $proc=proc_open([getenv('VP3_BUILDER_NODE') ?: 'node','--max-old-space-size=256',$worker,$action,$job],
                [['file','/dev/null','r'],['file',$job.'/out','w'],['file','/dev/null','w']],$pipes,$job,
                ['PATH'=>getenv('PATH') ?: '/usr/local/bin:/usr/bin:/bin','HOME'=>$job,'TMPDIR'=>$job,'LANG'=>'C.UTF-8']);
            vp3d_check(is_resource($proc),'Worker unavailable.',503);
            $until=microtime(true)+vp3b_worker_seconds();
            while (($state=proc_get_status($proc))['running']) {
                vp3d_check(microtime(true)<$until,'Worker timed out. Resume the same unit.',504);
                usleep(30000);
            }
            $result=json_decode(file_get_contents($job.'/out',false,null,0,1048576),true);
            vp3d_check($state['exitcode']===0 && is_array($result) && !isset($result['error']),
                'Could not verify the private issue. Preserve your reference and retry.',409);
            return $accept($job,$result);
        } finally {
            if (is_resource($proc)) {
                if (proc_get_status($proc)['running']) proc_terminate($proc,9);
                proc_close($proc);
            }
            vp3b_remove($job);
        }
    }

    public function path(string $id): string {
        return $this->dir.'/stock/'.vp3b_hex($id);
    }

    private function retain(string $job,string $folder,array $files,array $metadata): void {
        $tmp=vp3b_dir($job.'/ready');
        foreach ($files as $name) {
            $path=$job.'/'.$name;
            vp3d_check(is_file($path) && !is_link($path) && filesize($path)>0 && rename($path,$tmp.'/'.$name),
                'Incomplete issue. Retry this unit.',409);
            $metadata['hashes'][$name]=hash_file('sha256',$tmp.'/'.$name);
        }
        if (isset($metadata['hashes']['media.vp3'])) {
            // Bind the range table to the verified immutable delivery. This
            // index contains only ciphertext digests, never the listening key.
            $fp=fopen($tmp.'/media.vp3','rb');
            $chunks=[];
            try {
                while (!feof($fp)) {
                    $piece=fread($fp,262144);
                    vp3d_check($piece!==false,'Unable to index this copy.',409);
                    if ($piece==='') break;
                    $chunks[]=hash('sha256',$piece);
                }
            } finally { fclose($fp); }
            $metadata['parts']=$chunks;
            $metadata['partsSeal']=$this->token('media-parts',vp3b_hash([
                $metadata['unit'],$metadata['hashes']['media.vp3'],$metadata['bytes'],$chunks]));
        }
        vp3b_atomic($tmp.'/index.json',$metadata);
        vp3d_check(!file_exists($folder) && rename($tmp,$folder),'Issue already in progress.',409);
    }

    // Require the actual retained owner file before servicing a claimed
    // card. No personal bytes or credentials ever go back to the station.
    public function checkRepairDelivery(array $u): void {
        if ($u['state']!=='claimed') return;
        $unit=$u['id'];
        $record=$this->delivery($unit,$u['recipient']);
        $version=$this->credential($u['listener'],$u['recipient']);
        vp3d_check($version && !empty($record['digest']),'Finish the original delivery before repair.',409);
        $this->checkReplacementInventory($unit);
        $folder=$this->path($unit).($record['previous']?'/personal-v'.$version:'/personal');
        $index=vp3b_read($folder.'/index.json');
        vp3d_check($index['unit']===$unit && $index['edition']===$this->edition && $index['recipient']===$u['recipient'] &&
            $index['digest']===$record['digest'] && is_file($folder.'/media.vp3') &&
            hash_file('sha256',$folder.'/media.vp3')===$record['digest'],
            'Restore the original personal file before servicing this card.',409);
        if ($u['kind']==='qr') $this->factory($unit,true);
    }

    public function factory(string $unit,bool $retained=false): array {
        $this->unit($unit);
        if (PHP_SAPI==='cli' && isset($this->options['factory'])) return ($this->options['factory'])($unit);
        $folder=$this->path($unit);
        vp3b_dir(dirname($folder));
        return vp3b_locked($folder.'.lock',function () use ($unit,$folder,$retained) {
            $ids=$this->sql('SELECT file_id FROM file_ids WHERE unit=? ORDER BY position',[$unit])->fetchAll(PDO::FETCH_COLUMN);
            if ($retained) {
                vp3d_check(is_dir($folder) && !is_link($folder) && is_file($folder.'/factory.vp3') &&
                    !is_link($folder.'/factory.vp3'),'Restore the verified original factory file.',409);
            }
            if (!is_dir($folder)) {
                vp3d_check(!$this->sql('SELECT 1 FROM deliveries WHERE unit=?',[$unit])->fetchColumn(),
                    'Restore the original delivery. This unit cannot be reissued.',409);
                $input=['dispatch'=>$this->dir.'/offers/'.$this->edition,'dispatchDigest'=>$this->offer['dispatchDigest'],
                    'edition'=>$this->edition,'unit'=>$unit,'fileIds'=>$ids];
                $u=$this->unit($unit);
                if ($u['run'] && $this->press($u['run'])) {
                    $run=$this->sql('SELECT * FROM production_runs WHERE id=?',[$u['run']])->fetch();
                    $input['numbered']=['run'=>$u['run'],'number'=>(int)$u['slot'],'total'=>(int)$run['quantity'],'issued'=>(int)$run['created']];
                }
                $this->worker('factory',$input,function ($job,$meta) use ($unit,$folder,$ids) {
                    vp3d_check($meta['edition']===$this->edition && $meta['unit']===$unit &&
                        [$meta['rootId'],...$meta['children']]===$ids &&
                        $meta['digest']===hash_file('sha256',$job.'/factory.vp3') &&
                        $meta['bytes']===filesize($job.'/factory.vp3') &&
                        $meta['unitDigest']===hash_file('sha256',$job.'/unit.private'),'Factory file changed.',409);
                    $this->retain($job,$folder,['factory.vp3','unit.private','review.html','snapshot.vp3t','root'],$meta);
                });
            }
            $meta=vp3b_read($folder.'/index.json');
            vp3d_check($meta['unit']===$unit && $meta['edition']===$this->edition && [$meta['rootId'],...$meta['children']]===$ids &&
                $meta['digest']===hash_file('sha256',$folder.'/factory.vp3'),'Stock failed read-back.',409);
            if ($retained) {
                vp3d_check(filesize($folder.'/factory.vp3')===$meta['bytes'] && is_file($folder.'/unit.private') &&
                    !is_link($folder.'/unit.private') && hash_file('sha256',$folder.'/unit.private')===$meta['unitDigest'],
                    'The original USB image or issue data needs repair.',409);
            }
            return array_intersect_key($meta,array_flip(['bytes','digest','rootId','children']));
        });
    }

    public function collectorFile(string $unit): array {
        if (PHP_SAPI==='cli' && isset($this->options['collector'])) return ($this->options['collector'])($unit);
        $row=$this->unit($unit);
        vp3d_check($row['kind']==='collector' && $row['recipient'],'A sealed collector kit is required.',409);
        $file=vp3b_read($this->path($unit).'/personal/index.json');
        vp3d_check($file['recipient']===$row['recipient'],'Check the sealed kit.',409);
        return ['digest'=>$file['digest'],'bytes'=>$file['bytes']];
    }

    private function eligible(array $u,string $listener,string $recipient,string $code,bool $collector): void {
        $assigned=$u['recipient']!==null;
        vp3d_check($collector || $assigned || !$this->claimsPaused(),
            'New activations are paused. Keep your code and try again later.',503);
        if ($collector) {
            vp3d_check($u['kind']==='collector' && $u['state']==='writing' && Vp3Production::writable($this,$u['id']),
                'Select a collector kit in the active write job.',409);
        } else {
            $route=$u['kind']==='digital' ? $this->returnRoute($u) : null;
            if (!$assigned && !$route && $u['kind']==='digital') {
                $prior=$this->sql('SELECT prior.listener,prior.recipient FROM edition_packages e
                    LEFT JOIN units prior ON prior.id=e.previous_unit
                    WHERE e.order_id=? AND e.unit=? AND e.previous_unit IS NOT NULL',
                    [$u['order_id'],$u['id']])->fetch();
                vp3d_check(!$prior || ($prior['listener']===$listener && hash_equals($prior['recipient'],$recipient)),
                    'Use the original edition’s current listener backup to accept an optional upgrade.',403);
            }
            if ($route && !$assigned) {
                vp3d_check($route['listener']===$listener && hash_equals($route['recipient'],$recipient),
                    'Use the original listener backup to resume this delivery.',403);
            }
            if ($u['state']==='reserved' && $u['kind']==='digital' &&
                hash_equals($this->returnCode($u),$code)) return;
            vp3d_check($u['kind']!=='collector' && ($assigned ? $u['state']==='claimed' :
                ($u['state']==='delivered' && ($route || hash_equals($this->code($u['id'],(int)$u['generation']),$code)))),
                'This invitation is unavailable. Check the private handoff.',403);
        }
        vp3d_check(!$assigned || ($u['listener']===$listener && hash_equals($u['recipient'],$recipient)),
            'Use the original listener backup to resume this delivery.',403);
    }

    // A unit keeps its first delivery forever. A pending replacement has a
    // recipient and a predecessor but no digest until its media is retained.
    private function delivery(string $unit,string $recipient): ?array {
        return $this->sql('SELECT digest, NULL AS previous FROM deliveries WHERE unit=? AND recipient=?
            UNION ALL SELECT digest,previous FROM delivery_replacements WHERE unit=? AND recipient=?',
            [$unit,$recipient,$unit,$recipient])->fetch() ?: null;
    }

    private function credential(string $listener,string $recipient): ?int {
        $version=$this->sql('SELECT 1 FROM test_profiles WHERE listener=? AND recipient=?
            UNION ALL SELECT version FROM replacement_credentials WHERE listener=? AND recipient=?',
            [$listener,$recipient,$listener,$recipient])->fetchColumn();
        return $version===false ? null : (int)$version;
    }

    // All approved updates live in the authenticated register. Unknown files
    // and observations for an exact prior file must never migrate silently.
    private function checkReplacementInventory(string $unit): void {
        $folder=$this->path($unit);
        $message='Keep the original kit. Additional files or updates need review before replacement.';
        $known=['factory.vp3','unit.private','review.html','snapshot.vp3t','root','index.json','personal.lock'];
        $directories=[$folder];
        vp3d_check(is_dir($folder) && !is_link($folder),$message,409);
        foreach (new FilesystemIterator($folder) as $entry) {
            vp3d_check(!$entry->isLink(),$message,409);
            if ($entry->isFile() && in_array($entry->getFilename(),$known,true)) continue;
            vp3d_check($entry->isDir() && preg_match('/^personal(?:-v[0-9]+)?$/D',$entry->getFilename()),$message,409);
            $directories[]=$entry->getPathname();
            foreach (new FilesystemIterator($entry->getPathname()) as $file) {
                vp3d_check(!$file->isLink() && $file->isFile() &&
                    in_array($file->getFilename(),['index.json','media.vp3'],true),$message,409);
            }
        }
        foreach ($directories as $dir) {
            $index=vp3b_read($dir.'/index.json');
            vp3d_check(!array_intersect(['updates','approvedUpdates','sidecars','witness','proof','incident'],array_keys($index)) &&
                !array_diff(array_keys($index['hashes'] ?? []),$dir===$folder?$known:['media.vp3']),$message,409);
        }
    }

    private function supportable(array $u): void {
        vp3d_check($u['kind']!=='collector' && $u['state']==='claimed' && $u['recipient'] && !$this->claimsPaused()
            && $this->sql("SELECT 1 FROM test_positions p JOIN test_orders o ON p.order_id=o.id
                WHERE o.id=? AND o.store=? AND o.edition=? AND p.unit=? AND o.settled IS NOT NULL
                AND p.refund IS NULL AND (p.hold IS NULL OR p.hold='lost')",
                [$u['order_id'],$this->store,$this->edition,$u['id']])->fetchColumn()
            && !empty($this->delivery($u['id'],$u['recipient'])['digest']),
            'This copy is unavailable for assisted replacement.',403);
        $this->checkReplacementInventory($u['id']);
        $records=$this->signedHistory($u['id']);
        $this->updateRows($u['id'],$u['recipient'],count($records));
    }

    // Private test operator only. Approve after independently verifying the
    // recipient through the original channel. No store role grants this action.
    public function approveAssistance(string $unit,string $order): string {
        vp3d_check(PHP_SAPI==='cli','Operator verification required.',403);
        return $this->atomic(function () use ($unit,$order) {
            $u=$this->unit($unit);
            $this->supportable($u);
            vp3d_check($u['order_id']===vp3b_hex($order),'Check the original order.',403);
            $approval=bin2hex(random_bytes(32));
            $this->sql('INSERT OR REPLACE INTO owner_assistance VALUES(?,?,?,?)',
                [$unit,$u['recipient'],$this->token('operator-approval',$unit.$approval),time()+900]);
            $this->audit('assistance-approved',$unit);
            return $approval;
        });
    }

    // Only returned after a successful owner challenge. An order number,
    // service reference, invitation or personal file cannot recover this proof.
    private function receipt(array $u): string {
        return $this->token('owner-receipt',$u['id'].$u['recipient']);
    }

    public function assistance(array $b): array {
        $u=$this->unit(vp3b_hex($b['unit'] ?? null));
        $this->supportable($u);
        $row=$this->sql('SELECT * FROM owner_assistance WHERE unit=? AND recipient=?',[$u['id'],$u['recipient']])->fetch();
        $approval=$this->token('operator-approval',$u['id'].vp3b_hex($b['approval'] ?? null,64));
        $receipt=vp3b_hex($b['receipt'] ?? null,64);
        vp3d_check($row && $row['expires']>time() && hash_equals($row['proof'],$approval)
            && hash_equals($this->receipt($u),$receipt),'Check both recovery proofs or request a fresh approval.',403);
        $latest=(int)$this->sql('SELECT COALESCE(MAX(version),1) FROM replacement_credentials WHERE listener=?',
            [$u['listener']])->fetchColumn();
        return ['listener'=>$u['listener'],'version'=>$latest+1,
            'canReuse'=>$latest>$this->credential($u['listener'],$u['recipient'])];
    }

    private function checkTarget(array $u,string $recipient,int $version,array $target): void {
        $known=$this->credential($u['listener'],$recipient);
        $current=$this->credential($u['listener'],$u['recipient']);
        vp3d_check($current && $version>$current && ($known===$version ||
            (!$known && $version===$target['version'] &&
            !$this->sql('SELECT 1 FROM test_profiles WHERE recipient=? UNION ALL
                SELECT 1 FROM replacement_credentials WHERE recipient=?',[$recipient,$recipient])->fetchColumn())),
            'Use a new credential or the newer backup for this listener.',409);
    }

    public function challenge(array $b,bool $collector=false): array {
        $unit=vp3b_hex($b['unit'] ?? null);
        $recipient=vp3b_hex($b['recipient'] ?? null,64);
        $listener=vp3b_hex($b['listener'] ?? null);
        $code=vp3b_text($b['code'] ?? '',90);
        $u=$this->unit($unit);
        $replace=!$collector && ($b['replace'] ?? false)===true;
        $version=$b['version'] ?? 1;
        vp3d_check(is_int($version) && $version>=1,'Invalid credential version.');
        if ($replace) {
            $target=$this->assistance($b);
            vp3d_check($listener===$target['listener'],'Check the original listener.',403);
            $this->checkTarget($u,$recipient,$version,$target);
        } else {
            $this->eligible($u,$listener,$recipient,$code,$collector);
            vp3d_check($version===($this->credential($listener,$recipient) ?? 1),'Check the credential version.',409);
        }
        $this->sql('DELETE FROM challenges WHERE expires<=?',[time()]);
        vp3d_check((int)$this->sql('SELECT count(*) FROM challenges WHERE unit=?',[$unit])->fetchColumn()<25,
            'Too many attempts. Wait two minutes and retry.',429);
        $r=$this->worker('challenge',compact('unit','recipient'),static fn($_,$r)=>$r);
        $nonce=vp3b_id();
        $purpose=$replace?'replacement-proof':($u['state']==='reserved'?'preflight-proof':'proof');
        $answer=$this->token($purpose,$nonce.vp3b_hex($r['expected'],64));
        $this->sql('INSERT INTO challenges VALUES(?,?,?,?,?,?,?,?)',
            [$nonce,$unit,$u['generation'],$listener,$recipient,$answer,time()+120,(int)$collector]);
        if ($replace) {
            $this->sql('INSERT INTO assistance_challenges VALUES(?,?,?)',
                [$nonce,$this->token('operator-approval',$unit.$b['approval']),$version]);
        }
        $reply=['nonce'=>$nonce,'challenge'=>$r['challenge'],'title'=>$this->offer['title'],'unit'=>$unit,
            'preflight'=>$u['state']==='reserved'];
        if ($u['kind']==='usb') {
            $reply['usb']=array_intersect_key($this->factory($unit),array_flip(['digest','bytes']));
        }
        return $reply;
    }

    // Consume the nonce and persist the unique assignment before doing media I/O.
    // A lost response or failed worker leaves an owner-bound, resumable delivery.
    public function confirm(array $b,bool $collector=false): array {
        $unit=vp3b_hex($b['unit'] ?? null);
        $nonce=vp3b_hex($b['nonce'] ?? null);
        $proof=vp3b_hex($b['answer'] ?? null,64);
        $code=vp3b_text($b['code'] ?? '',90);
        vp3d_check(($b['confirmed'] ?? null)===true && ($b['saved'] ?? null)===true,
            'Save recovery material and confirm this listener before assignment.');
        $owner=$this->atomic(function () use ($nonce,$proof,$unit,$collector,$code,$b) {
            $replacement=$this->sql('SELECT * FROM assistance_challenges WHERE nonce=?',[$nonce])->fetch();
            $r=$this->sql('SELECT * FROM challenges WHERE id=? AND unit=?',[$nonce,$unit])->fetch();
            $this->sql('DELETE FROM challenges WHERE id=? AND unit=?',[$nonce,$unit]);
            $u=$this->unit($unit);
            $purpose=$replacement?'replacement-proof':($u['state']==='reserved'?'preflight-proof':'proof');
            if (!$r || $r['expires']<=time() || (bool)$r['collector']!==$collector ||
                !hash_equals($r['answer'],$this->token($purpose,$nonce.$proof))) return null;
            vp3d_check($r['generation']===$u['generation'],'Start again with the current claim.',409);
            if ($replacement) {
                vp3d_check(!$collector && ($b['replace'] ?? false)===true && $r['listener']===$u['listener'],
                    'Confirm this credential replacement.',403);
                $target=$this->assistance($b);
                $version=$replacement['version'];
                $this->checkTarget($u,$r['recipient'],$version,$target);
                vp3d_check($this->sql('DELETE FROM owner_assistance WHERE unit=? AND proof=?',
                    [$unit,$replacement['proof']])->rowCount()===1,'Approval changed. Start again.',409);
                $previous=$this->delivery($unit,$u['recipient'])['digest'];
                if (!$this->credential($r['listener'],$r['recipient'])) {
                    $this->sql('INSERT INTO replacement_credentials VALUES(?,?,?)',[$r['listener'],$version,$r['recipient']]);
                }
                $this->sql('INSERT INTO delivery_replacements(unit,recipient,version,previous) VALUES(?,?,?,?)',
                    [$unit,$r['recipient'],$version,$previous]);
                $records=$this->signedHistory($unit);
                if ($records) $this->revisionJob($unit,$r['recipient'],$records);
                $this->sql('UPDATE units SET recipient=? WHERE id=?',[$r['recipient'],$unit]);
                $this->audit('replacement-authorized',$unit,compact('version','previous'));
                return $r['recipient'];
            }
            $this->eligible($u,$r['listener'],$r['recipient'],$code,$collector);
            if (!$this->credential($r['listener'],$r['recipient'])) {
                vp3d_check(!$this->sql('SELECT 1 FROM replacement_credentials WHERE recipient=?',[$r['recipient']])->fetchColumn(),
                    'Credential belongs to another profile.',409);
                $this->sql('INSERT OR IGNORE INTO test_profiles VALUES(?,?)',[$r['listener'],$r['recipient']]);
                vp3d_check($this->credential($r['listener'],$r['recipient'])===1,
                    'The private listener does not match this recovery profile.',409);
            }
            if ($u['state']==='reserved') {
                $fresh=$this->sql('INSERT OR IGNORE INTO guest_routes VALUES(?,?,?,?,?)',
                    [$unit,$r['listener'],$r['recipient'],$r['generation'],time()])->rowCount();
                if ($fresh) $this->audit('guest-route-verified',$unit);
                return false;
            }
            if (!$u['recipient']) {
                $this->sql('UPDATE units SET listener=?,recipient=?,state=?,claimed=? WHERE id=? AND recipient IS NULL',
                    [$r['listener'],$r['recipient'],$collector?'writing':'claimed',$collector?null:time(),$unit]);
                $this->audit($collector?'kit-sealed':'owner-assigned',$unit);
            }
            return $r['recipient'];
        });
        vp3d_check($owner!==null,'Expired or invalid proof. Confirm your profile again.',403);
        if ($owner===false) return ['preflight'=>true,'unit'=>$unit];
        $this->factory($unit);
        $folder=$this->path($unit);
        $result=vp3b_locked($folder.'/personal.lock',function () use ($unit,$folder,$owner) {
            $index=vp3b_read($folder.'/index.json');
            $u=$this->unit($unit);
            $version=$this->credential($u['listener'],$owner);
            vp3d_check($version && $u['recipient']===$owner,'Resume with the current credential.',409);
            $record=$this->delivery($unit,$owner);
            $previous=$record['previous'] ?? null;
            $dest=$folder.($previous?'/personal-v'.$version:'/personal');
            $prior=$record['digest'] ?? null;
            if (!is_dir($dest)) {
                vp3d_check(!$prior,'Restore the original personal copy before resuming.',409);
                $args=['factory'=>$folder.'/factory.vp3','private'=>$folder.'/unit.private','unitDigest'=>$index['unitDigest'],
                    'edition'=>$this->edition,'unit'=>$unit,'recipient'=>$owner,'version'=>$version];
                if ($previous) {
                    $this->checkReplacementInventory($unit);
                    $args['previous']=$previous;
                }
                $operation=$previous?'replace':($version===1?'personal':'assign-current');
                $this->worker($operation,$args,function ($job,$meta) use ($dest,$owner,$unit,$version,$previous) {
                    vp3d_check($meta['edition']===$this->edition && $meta['unit']===$unit &&
                        $meta['digest']===hash_file('sha256',$job.'/media.vp3') &&
                        $meta['bytes']===filesize($job.'/media.vp3'),'Issue failed verification.',409);
                    $this->retain($job,$dest,['media.vp3'],['recipient'=>$owner,'version'=>$version,'previous'=>$previous]+$meta);
                });
            }
            $meta=vp3b_read($dest.'/index.json');
            vp3d_check(($meta['version'] ?? 1)===$version && ($meta['previous'] ?? null)===$previous &&
                (!$prior || $prior===$meta['digest']) && $meta['recipient']===$owner && $meta['unit']===$unit && $meta['edition']===$this->edition &&
                hash_file('sha256',$dest.'/media.vp3')===$meta['digest'],'Restore the previously delivered file.',409);
            return ['version'=>$version,'bytes'=>$meta['bytes'],'digest'=>$meta['digest'],'unit'=>$unit,'edition'=>$this->edition,
                'rootId'=>$index['rootId'],'children'=>$index['children']];
        });
        $this->atomic(function () use ($unit,$owner,$result,$collector) {
            if ($collector) vp3d_check(Vp3Production::writable($this,$unit),'Kit write is no longer active.',409);
            vp3d_check($this->unit($unit)['recipient']===$owner,'Resume with the current credential.',409);
            $previous=$this->delivery($unit,$owner)['previous'] ?? null;
            if ($previous) {
                $new=$this->sql('UPDATE delivery_replacements SET digest=?,bytes=?,issued=?
                    WHERE unit=? AND recipient=? AND digest IS NULL',[$result['digest'],$result['bytes'],time(),$unit,$owner])->rowCount();
            } else {
                $new=$this->sql('INSERT OR IGNORE INTO deliveries VALUES(?,?,?,?,?)',
                    [$unit,$owner,$result['digest'],$result['bytes'],time()])->rowCount();
            }
            vp3d_check($this->delivery($unit,$owner)['digest']===$result['digest'],'Restore the saved delivery.',409);
            $this->audit($new?($previous?'replaced':'issued'):'resumed',$unit,['digest'=>$result['digest'],'version'=>$result['version']]);
        });
        return $result;
    }

    public function handoff(array $delivery): array {
        return $this->atomic(function () use ($delivery) {
            $unit=$delivery['unit'];
            $u=$this->unit($unit);
            vp3d_check($this->delivery($unit,$u['recipient'])['digest']===$delivery['digest'],
                'Resume with the current credential.',409);
            vp3d_cookie($unit,$this->ticket($unit,time()+900));
            // Damage to optional statements stops history export and any
            // replacement, without taking the original album away.
            try {
                $updates=$this->updateRows($unit,$u['recipient'],count($this->signedHistory($unit)));
                return $delivery+['receipt'=>$this->receipt($u),'updates'=>$updates];
            } catch (Vp3BuilderProblem $failure) {
                if ($failure->getCode()!==409) throw $failure;
                return $delivery+['receipt'=>$this->receipt($u),'updatesUnavailable'=>true];
            }
        });
    }

    public function ticket(string $unit,int $expiry): string {
        $row=$this->unit($unit);
        return $expiry.'.'.$this->token('download',$unit.'/'.$row['recipient'].'/'.$expiry);
    }

    // Serve a bounded authenticated window. Whole downloads and older units
    // without a range index retain the original full-file verification path.
    public function range(string $unit,string $path,string $digest): bool {
        $request=$_SERVER['HTTP_RANGE'] ?? null;
        if (!$request || dirname(dirname($path))!==$this->path($unit) || basename($path)!=='media.vp3' ||
            !preg_match('/^personal(?:-v[0-9]+)?$/D',basename(dirname($path)))) return false;
        $meta=vp3b_read(dirname($path).'/index.json');
        if (!isset($meta['parts'])) return false;
        $size=$meta['bytes'];
        $etag='"'.$digest.'"';
        vp3d_check(is_file($path) && !is_link($path) && filesize($path)===$size &&
            hash_equals($this->token('media-parts',vp3b_hash([$unit,$digest,$size,$meta['parts']])),
                $meta['partsSeal'] ?? ''),'Private media changed. Restore your verified copy.',409);
        header('ETag: '.$etag);
        header('Accept-Ranges: bytes');
        if (($_SERVER['HTTP_IF_RANGE'] ?? $etag)!==$etag) {
            http_response_code(412);
            return true;
        }
        $start=$size;
        $end=$size-1;
        if (preg_match('/^bytes=(\d*)-(\d*)$/D',$request,$match)) {
            if ($match[1]==='') $start=max(0,$size-(int)$match[2]);
            else {
                $start=(int)$match[1];
                if ($match[2]!=='') $end=min($end,(int)$match[2]);
            }
        }
        if ($start>$end) {
            header('Content-Range: bytes */'.$size);
            http_response_code(416);
            return true;
        }
        $fp=fopen($path,'rb');
        try {
            $offset=intdiv($start,262144)*262144;
            vp3d_check($fp && fseek($fp,$offset)===0,'Cannot read this copy.',409);
            header('Content-Type: application/octet-stream');
            header("Content-Range: bytes $start-$end/$size");
            header('Content-Length: '.($end-$start+1));
            http_response_code(206);
            if ($_SERVER['REQUEST_METHOD']==='HEAD') return true;
            while ($offset<=$end && !connection_aborted()) {
                $piece=fread($fp,262144);
                if (!$piece || !hash_equals($meta['parts'][intdiv($offset,262144)] ?? '',hash('sha256',$piece))) {
                    // Never send damaged bytes. A partial transfer fails the
                    // reader's length check even if headers have already gone.
                    if (!headers_sent()) {
                        header_remove('Content-Length');
                        header_remove('Content-Range');
                        http_response_code(409);
                    }
                    return true;
                }
                $from=max(0,$start-$offset);
                echo substr($piece,$from,min(262144,$end+1-$offset)-$from);
                $offset+=262144;
            }
        } finally { if ($fp) fclose($fp); }
        return true;
    }

    public function download(string $unit,string $name,string $ticket): array {
        $row=$this->unit($unit);
        $expiry=(int)explode('.',$ticket)[0];
        vp3d_check($expiry>time() && $expiry<=time()+900 && $row['recipient'] &&
            hash_equals($this->ticket($unit,$expiry),$ticket),'Resume with your listener backup.',403);
        if ($row['kind']==='collector') {
            vp3d_check(Vp3Production::writable($this,$unit),'Kit has left the write station.',403);
        } else vp3d_check($row['state']==='claimed','Claim the file first.',403);
        if (preg_match('/^approved-([1-9][0-9]{0,2})\.vp3u$/D',$name,$match)) {
            $rows=$this->updateRows($unit,$row['recipient'],count($this->signedHistory($unit)));
            $seq=(int)$match[1];
            vp3d_check(isset($rows[$seq-1]),'Update unavailable.',404);
            $bytes=base64_decode($this->sql('SELECT ciphertext FROM test_sealed_updates WHERE unit=? AND recipient=? AND seq=?',
                [$unit,$row['recipient'],$seq])->fetchColumn(),true);
            $digest=$rows[$seq-1]['digest'];
            vp3d_check($bytes!==false && hash_equals($digest,hash('sha256',$bytes)),'Restore the saved update.',409);
            return [null,$digest,$bytes];
        }
        vp3d_check(in_array($name,['media.vp3','review.html','root','snapshot.vp3t'],true),'File unavailable.',404);
        $dir=$this->path($unit);
        if ($name==='media.vp3') {
            $record=$this->delivery($unit,$row['recipient']);
            vp3d_check(!empty($record['digest']),'Delivery still pending.',409);
            $folder=$record['previous']?'/personal-v'.$this->credential($row['listener'],$row['recipient']):'/personal';
            return [$dir.$folder.'/media.vp3',$record['digest']];
        }
        $index=vp3b_read($dir.'/index.json');
        return [$dir.'/'.$name,$index['hashes'][$name]];
    }
}

function vp3d_config(): array {
    vp3d_check(vp3d_enabled(),'The private rehearsal is disabled.',404);
    $dir=(string)getenv('VP3_DISPATCH_STORAGE');
    $site=(string)getenv('VP3_DISPATCH_SITE');
    $origin=(string)getenv('VP3_DISPATCH_ORIGIN');
    vp3d_check(preg_match('/\A[a-zA-Z0-9._-]{1,80}\z/',$site) &&
        preg_match('~\A(?:https://[a-z0-9.-]+|http://(?:localhost|127\.0\.0\.1))(?::[0-9]{1,5})?\z~',$origin),
        'Configure the test installation and issuer address.',503);
    vp3d_check(str_starts_with($dir,'/') && !is_link($dir),'Configure a private test register.',503);
    $dir=realpath(vp3b_dir($dir));
    foreach ([realpath($_SERVER['DOCUMENT_ROOT'] ?? '') ?: dirname(__DIR__),dirname(__DIR__)] as $doc) {
        vp3d_check($dir && $dir!=='/' && !str_starts_with($dir.'/',$doc.'/'),'Keep the register outside web roots.',503);
    }
    $worker=getenv('VP3_DISPATCH_WORKER') ?: dirname(getenv('VP3_BUILDER_WORKER') ?: dirname(__DIR__).'/tools/vp3m/build-edition.mjs').'/dispatch.mjs';
    return compact('dir','site','origin','worker')+['environment'=>'test',
        'claimsPaused'=>getenv('VP3_DISPATCH_CLAIMS_PAUSED')==='1'];
}

function vp3d_authority(array $ctx,array $row,array $settings,?string $root=null,array $request=[]): Vp3Dispatch {
    $brand=$ctx['brand'];
    require_once ($brand==='vp3'?__DIR__:dirname(__DIR__).'/api').'/vp3-ownership-policy.php';
    $site=$settings['site'];
    $store=substr(vp3b_hash(['test',$site,$brand,$ctx['scope']]),0,32);
    // A Stoneward handover preserves the seller. Grants still use the current actor.
    $seller=substr(vp3b_hash([$store,$ctx['sellerActor'] ?? $ctx['actor']]),0,32);
    $edition=$row['edition'];
    $offer=['edition'=>$edition,'title'=>$row['title'],'kind'=>$row['kind'],'artist'=>$row['artist'],
        'tracks'=>$row['tracks'],'bytes'=>$row['bytes'],'digest'=>$row['digest'],'dispatchDigest'=>$row['inventory']['dispatch.private'],
        'merchant'=>'test-'.$store,'seller'=>$seller,'currency'=>'USD','amount'=>$row['price'],'environment'=>'test',
        'revision'=>vp3b_hash([$row['binding'],$row['inventory'],$row['price'],$row['frozen']])];
    $offer+=array_intersect_key($row,array_flip(['trackSlots','quality','includedExtras']));
    $target=['environment'=>'test','store'=>$brand,'installation'=>$site,'merchant'=>$offer['merchant'],'seller'=>$seller,
        'artist'=>$seller,'publisher'=>$seller,'site'=>$site,'origin'=>str_starts_with($settings['origin'],'http://')
            ? 'https://'.$store.'.test.invalid' : $settings['origin'],
        'workspace'=>$store,'edition'=>$edition,'offer_digest'=>$offer['revision'],'grant_revision'=>'private-test-v1'];
    // Only explicit local operator configuration can grant a rehearsal capability.
    $operations=['publish'];
    foreach (['sell'=>'VP3_DISPATCH_SELLERS','manufacture'=>'VP3_DISPATCH_MAKERS'] as $cap=>$env) {
        $allowed=array_map('trim',explode(',',(string)getenv($env)));
        if (in_array($brand.':'.$ctx['actor'],$allowed,true)) $operations[]=$cap;
    }
    $grant=$target+['issuer'=>'vp3','active'=>(bool)$ctx['publish'],'verified_site'=>true,
        'seller_approved'=>true,'operations'=>$operations,'valid_from'=>0,'valid_until'=>PHP_INT_MAX];
    $current=true;
    $hosted=[];
    $receipt=vp3b_hash(['private-master-v1',$brand,$ctx['scope'],$edition,$row['digest'],
        $row['binding'],$row['pins'],$row['trackSlots']??[]]);
    $canReview=$root && !empty($ctx['publish']) && !empty($ctx['csrf']) && isset($ctx['hostedPin'])
        && ($row['sourceReceipt']??null)===$receipt;
    foreach ($row['pins'] as $sid=>$pin) {
        try {
            $live=($ctx['resolve'])($pin['ref']);
            if ($live && (string)$live['revision']===$pin['revision'] &&
                is_file($live['path']) && hash_file('sha256',$live['path'])===$pin['digest']) continue;
        } catch (Throwable) { /* A hosting switch can block the ordinary master resolver. */ }
        // No publisher capability is inferred from a stream. Only a pre-existing
        // approval can enter this path, using its exact vaulted original.
        try {
            if (!$canReview) throw new RuntimeException();
            $object=$root.'/objects/'.vp3b_hex($pin['digest'],64);
            if (is_link($object) || !is_file($object) || hash_file('sha256',$object)!==$pin['digest'])
                throw new RuntimeException();
            $prior=($ctx['hostedPin'])($pin['ref'],$object);
            if (!$prior || ($prior['path']??null)!==$object || $prior['revision']!==$pin['revision']
                || empty($prior['hosting'])) throw new RuntimeException();
            $hosted[$sid]=$prior['hosting'];
        } catch (Throwable) {
            $current=false;
            break;
        }
    }
    if ($current && $hosted) {
        $settings['sourceReview']=hash_hmac('sha256',vp3b_encode([$receipt,$target,$ctx['actor'],$hosted]),$ctx['csrf']);
        $current=($request['masterRights']??false)===true && is_string($request['masterApproval']??null)
            && hash_equals($settings['sourceReview'],$request['masterApproval']);
    } elseif (isset($request['masterApproval'])) {
        $current=false;
    }
    $settings['current']=$current;
    foreach (['publish','sell','manufacture'] as $cap) {
        $settings[$cap]=($cap==='publish' || $current) &&
            \VP3\Ownership\Policy::authorized($target,$grant,$cap,time());
    }
    return new Vp3Dispatch($settings['dir'],$store,$edition,$offer,$settings);
}

function vp3d_cookie(string $unit,string $value): void {
    setcookie('vp3_test_'.$unit,$value,['expires'=>time()+900,'path'=>'/vp3-claim.php',
        'secure'=>!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS']!=='off','httponly'=>true,'samesite'=>'Strict']);
}

function vp3d_open_unit(string $unit): Vp3Dispatch {
    $settings=vp3d_config();
    $dir=$settings['dir'];
    vp3d_check(is_file($dir.'/dispatch-test.sqlite'),'Unknown private handoff.',404);
    $db=Vp3Dispatch::database($dir);
    $stmt=$db->prepare('SELECT u.store,u.edition,o.offer FROM units u JOIN sealed_offers o
        ON u.edition=o.edition AND u.store=o.store WHERE u.id=?');
    $stmt->execute([vp3b_hex($unit)]);
    $row=$stmt->fetch();
    $stmt->closeCursor();
    unset($stmt,$db);
    vp3d_check($row,'Unknown private handoff.',404);
    return new Vp3Dispatch($dir,$row['store'],$row['edition'],json_decode($row['offer'],true,16,JSON_THROW_ON_ERROR),
        $settings+['sell'=>false,'manufacture'=>false,'publish'=>false]);
}

function vp3d_route(array $ctx,array $draft,string $root,string $op,array $b): ?array {
    $settings=vp3d_config();
    $edition=vp3b_hex($b['edition'] ?? null);
    $row=array_column($draft['editions'],null,'edition')[$edition] ?? null;
    vp3d_check(isset($row['inventory']['dispatch.private'],$row['frozen']),
        'Build a new test edition with private distribution enabled. Existing personal files cannot become stock.',409);
    // Keep the short-lived approval out of download URLs and access logs.
    $approval=$op==='factory' ? ['masterRights'=>true,
        'masterApproval'=>$_SERVER['HTTP_X_VP3_SOURCE_REVIEW']??null] : $b;
    $d=vp3d_authority($ctx,$row,$settings,$root,$approval);
    $stockApproval=$b['stockApproval']??null;
    unset($b['masterApproval'],$b['masterRights'],$b['stockApproval']);
    $d->saveOffer($root.'/editions/'.$edition.'/dispatch.private');
    if ($op==='factory') {
        if ($d->sourceReview()) $d->requireCap('manufacture');
        $unit=vp3b_hex($b['unit'] ?? null);
        $stock=$d->unit($unit);
        $station=['station'=>$_SERVER['HTTP_X_VP3_STATION'] ?? '', 'job'=>$_SERVER['HTTP_X_VP3_JOB'] ?? '',
            'signature'=>$_SERVER['HTTP_X_VP3_SIGNATURE'] ?? ''];
        vp3d_check($stock['kind']==='usb' && Vp3Production::station($d,$unit,$station),
            'Open the matching USB job first.',403);
        $meta=$d->factory($unit,true);
        header('Content-Disposition: attachment; filename="VP3-'.$unit.'.vp3"');
        vp3b_stream($d->path($unit).'/factory.vp3',$meta['digest']);
        return null;
    }
    $action=vp3b_text($b['action'] ?? '',40);
    if ($op==='collector') {
        vp3d_check(Vp3Production::station($d,vp3b_hex($b['unit'] ?? null),$b),'Use the original collector work station.',403);
        if ($action==='challenge') return $d->challenge($b,true);
        vp3d_check($action==='confirm','Select a collector action.');
        $delivery=$d->confirm($b,true);
        vp3d_cookie($delivery['unit'],$d->ticket($delivery['unit'],time()+900));
        return $delivery;
    }
    $newStock=($op==='orders' && $action==='reserve') || ($op==='production' && $action==='create');
    if ($newStock && $d->sourceReview() && $d->current()) {
        vp3d_check(is_string($stockApproval) && hash_equals($d->reviewStock($b),$stockApproval),
            'Confirm current rights for this exact request.',403);
    }
    $profile=null;
    if ($op==='dispatch' || ($op==='orders' && in_array($action,['reserve','simulate','handoff'],true)) ||
        ($op==='production' && $action==='create')) {
        $profile=$d->inspectWorker();
    }
    return $d->atomic(function () use ($op,$action,$d,$b,$ctx,$profile) {
        if ($op==='dispatch') {
            if (isset($b['reviewStock'])) {
                vp3d_check($profile && is_array($b['reviewStock']) && ($b['reviewStock']['id']??null)===$b['id'],
                    'Check the edition and quantity before requesting stock.',409);
                return ['stockApproval'=>$d->reviewStock($b['reviewStock'])];
            }
            $offer=$d->offer;
            unset($offer['dispatchDigest']);
            return ['offer'=>$offer,'profile'=>$profile,'fulfillmentReady'=>$profile!==null,'sourceReview'=>$d->sourceReview(),'sell'=>$profile!==null && $d->allowed('sell'),'manufacture'=>$profile!==null && $d->allowed('manufacture'),
                'test'=>true,'productionSales'=>false,'publisher'=>$d->allowed('publish'),'claimsPaused'=>$d->claimsPaused(),'claimBase'=>getenv('VP3_DISPATCH_ORIGIN').'/vp3-claim.php','events'=>$d->sql('SELECT event,ref,at FROM dispatch_events
                 WHERE store=? AND edition=? ORDER BY seq DESC LIMIT 30',[$d->store,$d->edition])->fetchAll()];
        }
        if ($op==='orders' && $action==='simulate' && in_array($b['result'] ?? '',['cleared','partial','free'],true)) {
            $waiting=$d->sql("SELECT count(*) FROM units u LEFT JOIN guest_routes r ON u.id=r.unit AND u.generation=r.generation
                WHERE u.store=? AND u.edition=? AND u.order_id=? AND u.kind='digital' AND u.state='reserved' AND r.unit IS NULL",
                [$d->store,$d->edition,vp3b_hex($b['order'] ?? null)])->fetchColumn();
            vp3d_check(!$waiting,'Verify a private return route for each digital recipient before payment.',409);
        }
        $out=match ($op) {
            'orders'=>Vp3Orders::execute($d,$action,$b),
            'production'=>Vp3Production::execute($d,$action,$b),
            default=>throw new Vp3BuilderProblem('Unknown distribution operation.',400)
        };
        if ($op==='orders') {
            $withRoutes=static function (array $order) use ($d): array {
                foreach ($order['units'] as &$item) {
                    if ($item['kind']!=='digital' || $item['state']!=='reserved') continue;
                    $u=$d->unit($item['id']);
                    $item['verifiedRoute']=(bool)$d->returnRoute($u);
                    if (!$item['verifiedRoute']) {
                        $item['setup']=getenv('VP3_DISPATCH_ORIGIN').'/vp3-claim.php#'.$d->returnCode($u);
                    }
                }
                return $order;
            };
            if (isset($out['order'])) $out['order']=$withRoutes($out['order']);
            if (isset($out['orders'])) $out['orders']=array_map($withRoutes,$out['orders']);
        }
        if ($d->sourceReview() && $d->current() &&
            (($op==='orders' && $action==='reserve') || ($op==='production' && $action==='create'))) {
            $d->audit('frozen-master-reviewed',$d->edition,['operation'=>$action,'publisher'=>$d->offer['seller']]);
        }
        vp3d_check(($ctx['authorized'])(true),'Publisher permission changed.',403);
        return $out;
    });
}
