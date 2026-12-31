<?php
declare(strict_types=1);

// Phase 3. Only the host may supply scope, authorization and private file references.
final class Vp3BuilderProblem extends RuntimeException {}

function vp3b_require($ok, string $message, int $status = 422): void {
    if (!$ok) throw new Vp3BuilderProblem($message, $status);
}

function vp3b_private_headers(array $shellScripts = [], array $shellStyles = [], bool $memberLogout = false): void {
    $hashes = static fn(array $values): string => implode('', array_map(
        static fn(string $value): string => " 'sha256-".base64_encode(hash('sha256',$value,true))."'", $values
    ));
    $scripts = $hashes($shellScripts);
    $styles = $shellStyles ? " style-src-attr 'unsafe-hashes'".$hashes($shellStyles).";" : '';
    $forms = $memberLogout ? "'self'" : "'none'";
    header('Cache-Control: private, no-store, max-age=0');
    header('Pragma: no-cache');
    header('X-Content-Type-Options: nosniff');
    header('Cross-Origin-Resource-Policy: same-origin');
    header('Referrer-Policy: no-referrer');
    header("Content-Security-Policy: default-src 'none'; script-src 'self'$scripts; style-src 'self';$styles img-src 'self' blob:; media-src 'self' blob:; connect-src 'self'; base-uri 'none'; frame-ancestors 'none'; form-action $forms");
}

function vp3d_enabled(): bool {
    return getenv('VP3_DISPATCH_MODE')==='private-test';
}

function vp3b_page(array $ctx): void {
    vp3b_private_headers();
    require __DIR__ . '/vp3-builder-page.php';
}

function vp3b_hex($value, int $length = 32): string {
    vp3b_require(is_string($value) && preg_match('/\A[a-f0-9]{'.$length.'}\z/', $value), 'Invalid identifier.');
    return $value;
}

function vp3b_text($value, int $length = 512): string {
    vp3b_require(is_string($value) && strlen($value) <= $length && !preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f]/', $value),
        'Check text length and remove control characters.');
    return $value;
}

function vp3b_rows($list, int $max): array {
    vp3b_require(is_array($list) && array_is_list($list) && count($list) <= $max, "Use up to $max items.");
    foreach ($list as $row) vp3b_require(is_array($row), 'Invalid list.');
    return $list;
}

function vp3b_encode($value): string {
    return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
}

function vp3b_hash($value): string {
    return hash('sha256', vp3b_encode($value));
}

function vp3b_dir(string $path): string {
    vp3b_require(!is_link($path) && (is_dir($path) || @mkdir($path, 0700, true) || is_dir($path)),
        'Private storage unavailable.', 503);
    return $path;
}

function vp3b_atomic(string $path, array $data): void {
    $json = vp3b_encode($data);
    $tmp = $path.'.'.bin2hex(random_bytes(12));
    try {
        vp3b_require(file_put_contents($tmp, $json) === strlen($json) && rename($tmp, $path),
            'Could not save this revision.', 507);
    } finally {
        if (is_file($tmp)) unlink($tmp);
    }
}

function vp3b_read(string $path): array {
    vp3b_require(is_file($path), 'Private item not found.', 404);
    return json_decode(file_get_contents($path), true, 40, JSON_THROW_ON_ERROR);
}

function vp3b_remove(string $path): void {
    if (is_dir($path) && !is_link($path)) {
        foreach (new FilesystemIterator($path) as $entry) vp3b_remove($entry->getPathname());
        rmdir($path);
    } elseif (file_exists($path) || is_link($path)) unlink($path);
}

function vp3b_id(): string {
    return bin2hex(random_bytes(16));
}

function vp3b_locked(string $path, callable $work) {
    $fp = fopen($path, 'c');
    vp3b_require($fp && flock($fp, LOCK_EX | LOCK_NB), 'Another edit or job is in progress. Try again.', 409);
    try { return $work(); } finally { fclose($fp); }
}

// This readiness check exercises the same CLI and private job volume as a
// real request. No browser-facing switch can grant merchant permissions.
function vp3b_worker_seconds(): int {
    $raw=getenv('VP3_WORKER_TIMEOUT_SECONDS');
    $budget=$raw===false ? 180 : filter_var($raw,FILTER_VALIDATE_INT);
    $host=(int)ini_get('max_execution_time');
    vp3b_require(is_int($budget) && $budget>=5 && $budget<=180 && (!$host || $host>=10),
        'Check the private worker time limit.',503);
    return $host>0 ? min($budget,$host-3) : $budget;
}

function vp3b_worker_path(string $worker): bool {
    if (!str_starts_with($worker,'/') || is_link($worker) || !is_file($worker) || !is_readable($worker)) return false;
    $path=realpath($worker);
    if (!$path) return false;
    if (PHP_SAPI!=='cli') {
        foreach ([dirname(__DIR__),$_SERVER['DOCUMENT_ROOT']??''] as $doc) {
            if ($doc!=='' && ($doc=realpath($doc)) && str_starts_with($path,$doc.'/')) return false;
        }
    }
    return true;
}

function vp3b_preflight(string $worker,string $role,string $storage,array $input=[]): ?array {
    $job=null;
    $child=null;
    try {
        if (!function_exists('proc_open') || !function_exists('proc_terminate') ||
            !function_exists('proc_get_status') || !function_exists('proc_close') ||
            !function_exists('finfo_open') || !function_exists('disk_free_space') ||
            !in_array('sqlite',PDO::getAvailableDrivers(),true) ||
            !vp3b_worker_path($worker) || !is_writable($storage) || disk_free_space($storage)<16777216) return null;
        $worker=realpath($worker);
        $base=realpath($storage);
        if (!$base || !$worker || $base==='/') return null;
        foreach ([dirname(__DIR__),$_SERVER['DOCUMENT_ROOT']??''] as $doc) {
            if (!$doc || !($doc=realpath($doc))) continue;
            if (str_starts_with($base.'/',$doc.'/')) return null;
        }
        $seconds=min(vp3b_worker_seconds(),10);
        $jobs=vp3b_dir($base.'/jobs');
        $job=vp3b_dir($jobs.'/'.vp3b_id());
        $challenge=vp3b_id();
        vp3b_atomic($job.'/input.json',['environment'=>'test','role'=>$role,'challenge'=>$challenge]+$input);
        $child=@proc_open([getenv('VP3_BUILDER_NODE') ?: 'node','--max-old-space-size=256',$worker,'preflight',$job],
            [['file','/dev/null','r'],['file',$job.'/result','w'],['file','/dev/null','w']],$pipes,$job,
            ['PATH'=>getenv('PATH') ?: '/usr/local/bin:/usr/bin:/bin','HOME'=>$job,'TMPDIR'=>$job,'LANG'=>'C.UTF-8']);
        if (!is_resource($child)) return null;
        $deadline=hrtime(true)+$seconds*1000000000;
        while (($state=proc_get_status($child))['running']) {
            if (hrtime(true)>$deadline) return null;
            usleep(15000);
        }
        if ($state['exitcode']!==0 || !is_file($job.'/checked') || !is_file($job.'/linked') ||
            is_link($job.'/checked') || is_link($job.'/linked') ||
            file_get_contents($job.'/checked',false,null,0,64)!==$challenge ||
            file_get_contents($job.'/linked',false,null,0,64)!==$challenge) return null;
        $r=json_decode(file_get_contents($job.'/result',false,null,0,2048),true,8,JSON_THROW_ON_ERROR);
        return ($r['challenge']??null)===$challenge && ($r['role']??null)===$role &&
            ($r['protocol']??null)===1 ? $r : null;
    } catch (Throwable) {
        return null;
    } finally {
        if (is_resource($child)) {
            if (proc_get_status($child)['running']) proc_terminate($child,9);
            proc_close($child);
        }
        if ($job) vp3b_remove($job);
    }
}


final class Vp3PrivateBuilder {
    private const OUTPUT = ['media.vp3', 'backup.vp3b', 'secret', 'review.html', 'snapshot.vp3t', 'root'];
    private const PROFILE = 'vp3m/1.0/test/3';
    private const MAX_BYTES = 536870912;
    private string $root;
    private string $worker;
    private int $chunk;

    public function __construct(private array $ctx) {
        $this->check(false);
        vp3b_require(!empty($ctx['scope']) && in_array($ctx['brand'], ['vp3','stoneward'], true), 'Select an artist.', 403);
        $doc = realpath($_SERVER['DOCUMENT_ROOT'] ?? '') ?: dirname(__DIR__);
        $base = getenv('VP3_BUILDER_STORAGE') ?: dirname($doc).'/.vp3-builder-'.substr(hash('sha256',$doc),0,16);
        vp3b_require(str_starts_with($base, '/') && !is_link($base), 'Configure private storage.', 503);
        $base = realpath(vp3b_dir($base));
        vp3b_require($base && !str_starts_with($base.'/', $doc.'/') && !str_starts_with($base.'/', dirname(__DIR__).'/'),
            'Storage must be outside the web root.', 503);
        $this->root = vp3b_dir($base.'/'.vp3b_hash([$ctx['brand'],$ctx['scope']]));
        foreach (['objects','drafts','uploads','previews','jobs','editions'] as $name) vp3b_dir($this->root.'/'.$name);
        $this->worker = getenv('VP3_BUILDER_WORKER') ?: dirname(__DIR__).'/tools/vp3m/build-edition.mjs';
        $limit = ini_parse_quantity(ini_get('post_max_size'));
        $this->chunk = min(1048576, $limit > 0 ? $limit : 1048576);
    }

    private function check(bool $publish): void {
        vp3b_require((!$publish || !empty($this->ctx['publish'])) &&
            (!isset($this->ctx['authorized']) || ($this->ctx['authorized'])($publish)),
            'Artist permission changed. Reopen your workspace.', 403);
    }

    private function space(int $required): void {
        vp3b_require(disk_free_space($this->root) >= $required + 16777216, 'Free more space in private storage.', 507);
    }

    private function workerAvailable(): bool {
        return vp3b_preflight($this->worker,'builder',$this->root)!==null;
    }

    private function draftPath($id): string {
        return $this->root.'/drafts/'.vp3b_hex($id).'.json';
    }

    private function create(array $b): array {
        $release = vp3b_text($b['release'] ?? '');
        $id = substr(vp3b_hash($release !== '' ? ['release',$release] : ['new',vp3b_hex($b['request'] ?? null)]),0,32);
        $path = $this->draftPath($id);
        return vp3b_locked($path.'.lock', function () use ($b,$release,$id,$path) {
            if (is_file($path)) return vp3b_read($path);
            $kind = $b['kind'] ?? 'album';
            vp3b_require(in_array($kind, ['single','ep','album'], true), 'Choose a release format.');
            $d = ['kind'=>$kind,'title'=>vp3b_text($b['title'] ?? ''),'artist'=>vp3b_text($this->ctx['title']),
                'release'=>$release,'notes'=>'','fields'=>[],'files'=>[],
                'booklet'=>[],'videos'=>[],'credits'=>'','theme'=>'','dedication'=>'','playerNote'=>'','ask'=>'','link'=>'','live'=>'','tracks'=>[],'photos'=>[],'sources'=>[],'deferred'=>[]];
            if (isset($b['from'])) {
                $d = vp3b_read($this->draftPath($b['from']));
                $d['release'] = '';
                if (isset($b['edit'])) $this->edit($d,$b['edit']);
                if (isset($d['orderReview'])) $d['orderReview']=$this->reviewOrder($d);
            }
            $d['id'] = $id;
            $d['rev'] = 1;
            $d['updated'] = time();
            $d['candidate'] = null;
            $d['editions'] = [];
            vp3b_atomic($path,$d);
            return $d;
        });
    }

    private function origin($value): string {
        vp3b_require(in_array($value, ['unknown','capture','generated','import','mix','synth','sample'], true), 'Choose an origin.');
        return $value;
    }

    private function edit(array &$d, array $edit): void {
        foreach (['artist','title','notes'] as $key) $d[$key] = vp3b_text($edit[$key] ?? null, $key==='notes' ? 65536 : 512);
        vp3b_require(in_array($edit['kind'] ?? null,['single','ep','album'],true), 'Choose a format.');
        $d['kind'] = $edit['kind'];
        $d['fields'] = [];
        foreach (vp3b_rows($edit['fields'] ?? [],32) as $row) {
            $d['fields'][] = [vp3b_text($row[0] ?? null,128),vp3b_text($row[1] ?? null,4096)];
        }
        $d['deferred'] = [];
        foreach (vp3b_rows($edit['deferred'] ?? [],32) as $row) $d['deferred'][] = ['label'=>vp3b_text($row['label'] ?? null)];
        $d['photos'] = [];
        foreach (vp3b_rows($edit['photos'] ?? [],128) as $photo) {
            $sid = vp3b_hex($photo['source'] ?? null);
            vp3b_require(($d['files'][$sid]['type'] ?? '')==='photo', 'Select a draft photo.');
            $d['photos'][] = ['source'=>$sid,'alt'=>vp3b_text($photo['alt'] ?? ''),'caption'=>vp3b_text($photo['caption'] ?? '',4096)];
        }
        foreach (['credits'=>65536,'dedication'=>4096,'playerNote'=>4096,'ask'=>4096,'link'=>2048,'live'=>4096] as $key=>$limit)
            $d[$key] = vp3b_text($edit[$key] ?? '', $limit);
        $d['theme'] = $edit['theme'] ?? '';
        vp3b_require(in_array($d['theme'],['','Studio','Amber','Ink'],true),'Choose a supported player theme.');
        if ($d['link']!=='') {
            $link = parse_url($d['link']);
            $host = strtolower($link['host'] ?? '');
            vp3b_require(is_array($link) && strtolower($link['scheme'] ?? '')==='https' &&
                !array_intersect(['user','pass','query','fragment'],array_keys($link)) &&
                ($link['port'] ?? 443)===443 && filter_var($d['link'],FILTER_VALIDATE_URL) &&
                preg_match('/^(?:[a-z0-9-]+\.)+[a-z]{2,63}$/D',$host) &&
                !preg_match('/\.(?:local|localhost|internal|invalid|test|home|lan|onion|arpa)$|(?:^|\.)xn--/D',$host) &&
                !str_contains($d['link'],'\\'), 'Use a public HTTPS website without credentials, query or fragment.');
        }
        $d['booklet'] = [];
        foreach (vp3b_rows($edit['booklet'] ?? [],20) as $page) {
            $d['booklet'][] = ['title'=>vp3b_text($page['title'] ?? '',110),
                'language'=>vp3b_text($page['language'] ?? '',63),'body'=>vp3b_text($page['body'] ?? '',65536)];
        }
        $d['videos'] = [];
        $seen = [];
        foreach (vp3b_rows($edit['videos'] ?? [],4) as $v) {
            $sid = vp3b_hex($v['source'] ?? null);
            vp3b_require(!isset($seen[$sid]) && ($d['files'][$sid]['type'] ?? '')==='video','Choose a distinct draft video.');
            $seen[$sid] = true;
            $d['videos'][] = ['source'=>$sid,'title'=>vp3b_text($v['title'] ?? '',128),'alt'=>vp3b_text($v['alt'] ?? ''),
                'language'=>vp3b_text($v['language'] ?? '',63),'captions'=>vp3b_text($v['captions'] ?? '',65536)];
        }
        $d['tracks'] = [];
        $ids = [];
        foreach (vp3b_rows($edit['tracks'] ?? [],40) as $track) {
            $sid = vp3b_hex($track['source'] ?? null);
            $id = vp3b_hex($track['id'] ?? null);
            vp3b_require(!isset($ids[$id]) && ($d['files'][$sid]['type'] ?? '')==='audio', 'Choose distinct track positions and draft sources.');
            $ids[$id] = true;
            $translations = [];
            foreach (vp3b_rows($track['translations'] ?? [],8) as $entry) {
                $translations[] = ['language'=>vp3b_text($entry['language'] ?? '',63),
                    'text'=>vp3b_text($entry['text'] ?? '',65536),'cues'=>vp3b_text($entry['cues'] ?? '',65536)];
            }
            $d['tracks'][] = ['translations'=>$translations,'language'=>vp3b_text($track['language'] ?? '',63),
                'variant'=>vp3b_text($track['variant'] ?? ''),'lyricCues'=>vp3b_text($track['lyricCues'] ?? '',65536),
                'id'=>$id,'source'=>$sid,'title'=>vp3b_text($track['title'] ?? null),
                'lyrics'=>vp3b_text($track['lyrics'] ?? '',65536),'notes'=>vp3b_text($track['notes'] ?? '',32768)];
            $source = $edit['sources'][$sid] ?? null;
            vp3b_require(is_array($source), 'Review the recording origins.');
            $required = array_column($d['files'][$sid]['required'],null,'id');
            $parts = [];
            foreach (vp3b_rows($source['parts'] ?? [],128) as $part) {
                $entry = ['role'=>vp3b_text($part['role'] ?? null,128),'origin'=>$this->origin($part['origin'] ?? null),
                    'credit'=>vp3b_text($part['credit'] ?? '')];
                if (isset($part['id'])) {
                    $key = vp3b_hex($part['id']);
                    $known = $required[$key] ?? null;
                    vp3b_require($known && $known['role']===$entry['role'] && $known['revision']===($part['revision'] ?? null),
                        'Review the original part and revision.',409);
                    $entry += $known;
                    unset($required[$key]);
                }
                $parts[] = $entry;
            }
            vp3b_require(!$required, 'All referenced parts and returns are required.');
            $d['sources'][$sid] = ['origin'=>$this->origin($source['origin'] ?? null),
                'credit'=>vp3b_text($source['credit'] ?? ''),'parts'=>$parts];
        }
        vp3b_require(strlen(vp3b_encode($d)) <= 4194304,'Shorten the release text or use fewer parts.');
    }

    private function fileType(string $path): string {
        $magic = file_get_contents($path,false,null,0,16);
        if (str_starts_with($magic,"\xff\xd8\xff") || str_starts_with($magic,"\x89PNG\r\n\x1a\n")) {
            $size = @getimagesize($path);
            vp3b_require($size && $size[0]<=4096 && $size[1]<=4096 && $size[0]*$size[1]<=8388608 &&
                filesize($path)<=8388608,'Choose a smaller JPEG or PNG.');
            return 'photo';
        }
        if (substr($magic,4,4)==='ftyp' && in_array(substr($magic,8,4),['isom','iso2','mp41','mp42','avc1'],true)) {
            vp3b_require(filesize($path)<=24*1048576,'Keep each MP4 at or below 24 MiB.');
            return 'video';
        }
        vp3b_require((str_starts_with($magic,'RIFF') && substr($magic,8,4)==='WAVE') ||
            str_starts_with($magic,'ID3') || (strlen($magic)>=2 && ord($magic[0])===255 && (ord($magic[1])&224)===224),
            'Use an original MP3, PCM WAV, JPEG, PNG or H.264 MP4. Open protected copies in the player.');
        return 'audio';
    }

    private function resolve(string $ref): array {
        $file = ($this->ctx['resolve'])($ref);
        vp3b_require(is_array($file) && !empty($file['revision']) && is_file($file['path']) && is_readable($file['path']),
            'Original missing or unavailable. Check the selected take.',409);
        return $file;
    }

    private function add(array &$d, string $name, string $ref, array $file, bool $occurrence=false): void {
        $path = $file['path'];
        $bytes = filesize($path);
        vp3b_require($bytes>0 && $bytes<=self::MAX_BYTES,'Check source size.');
        $type = $this->fileType($path);
        $digest = hash_file('sha256',$path);
        if (isset($file['digest'])) vp3b_require($digest===$file['digest'] && $type===($file['type'] ?? $type),
            'Media changed. Refresh your selection.',409);
        $revision = (string)($file['revision'] ?? $digest);
        $sid = substr(vp3b_hash([$digest,$ref,$revision]),0,32);
        foreach ($d['files'] as $key=>$row) {
            vp3b_require($key===$sid || $row['digest']!==$digest || ($ref!=='' && $row['ref']===$ref),
                'This master already exists. Repeat the track in the track list.');
        }
        $list = ['photo'=>'photos','video'=>'videos','audio'=>'tracks'][$type];
        $d[$list] ??= [];
        if ($occurrence) vp3b_require($type==='audio','Select an approved audio master.',409);
        if (!$occurrence && in_array($sid,array_column($d[$list],'source'),true)) return;
        vp3b_require(count($d[$list])<['photos'=>128,'tracks'=>40,'videos'=>4][$list] && count($d['files'])<256,'This draft has reached its intake limit.');
        $object = $this->root.'/objects/'.$digest;
        if (!is_file($object)) {
            $this->space($bytes);
            $tmp = $object.'.'.vp3b_id();
            try {
                vp3b_require(copy($path,$tmp) && hash_file('sha256',$tmp)===$digest && rename($tmp,$object),
                    'Source changed while copying. Select it again.',409);
            } finally { if (is_file($tmp)) unlink($tmp); }
        }
        $parts = $file['knownParts'] ?? [];
        vp3b_require(count($parts)<=128, 'More than 128 recording parts. Resolve the source before importing.');
        $d['files'][$sid] ??= compact('type','bytes','name','ref','digest','revision') + ['required'=>$parts];
        if ($type==='audio') {
            $d['sources'][$sid] ??= ['origin'=>'unknown','credit'=>'','parts'=>$parts];
            $d['tracks'][] = ['id'=>vp3b_id(),'source'=>$sid,'title'=>preg_replace('/\.(wav|mp3)$/i','',$name),'lyrics'=>'','notes'=>''];
        } elseif ($type==='video') {
            $d['videos'][] = ['source'=>$sid,'title'=>'Film '.(count($d['videos'])+1),'alt'=>'','language'=>'','captions'=>''];
        } else {
            $d['photos'][] = ['source'=>$sid,'caption'=>'','alt'=>''];
        }
    }

    // The release is a sequence of positions. The same private master may
    // appear more than once, without copying another position's lyrics or cues.
    private function choices(string $release): array {
        $items=$order=[];
        $rows=$release!=='' && isset($this->ctx['releaseLibrary'])
            ? ($this->ctx['releaseLibrary'])($release) : ($this->ctx['library'])();
        foreach ($rows as $row) {
            $item=array_intersect_key($row,array_flip(['id','title','artist','album','release','eligible','reason']));
            if ($release!=='' && ($item['release']??'')===$release) {
                $item['position']=count($order)+1;
                $order[]=array_intersect_key($item,array_flip(['id','title','eligible','position']))+
                    ['version'=>$row['version']??null];
            }
            $items[]=$item;
        }
        return ['items'=>$items,'order'=>$order,'listing'=>vp3b_hash([$release,$rows])];
    }

    private function importList(array &$d,array $b): void {
        $list=$this->choices($d['release']);
        vp3b_require(($b['listing']??null)===$list['listing'],
            'The library changed. Reopen it and check the track order before importing.',409);
        $selection=$b['selection']??null;
        vp3b_require(is_array($selection) && array_is_list($selection) && $selection &&
            count($selection)+count($d['tracks'])<=40,'Select up to 40 positions in total.');
        $last=-1;
        $resolved=[];
        foreach ($selection as $i) {
            vp3b_require(is_int($i) && $i>$last && !empty($list['items'][$i]['eligible']),
                'Check the selected recording positions.',409);
            $last=$i;
            $item=$list['items'][$i];
            $ref=vp3b_text($item['id']);
            $file=$resolved[$ref]??=$this->resolve($ref);
            $this->add($d,vp3b_text($item['title']),$ref,$file,true);
            $d['imported'][]=['position'=>$item['position']??null,'title'=>$item['title'],
                'id'=>$d['tracks'][array_key_last($d['tracks'])]['id']];
        }
        if ($d['release']!=='') $d['intended']=$list['order'];
        vp3b_require($list['listing']===$this->choices($d['release'])['listing'],
            'The recordings changed during import. Review the release again.',409);
    }

    private function reviewOrder(array $d): string {
        return vp3b_hash([$d['release'],$d['intended']??[],$d['imported']??[],$d['tracks']]);
    }

    private function snapshot(array &$d,string $choice): void {
        vp3b_require(isset($this->ctx['snapshots']) && !empty($d['release']),'Choose a release.',404);
        $item = ($this->ctx['snapshots'])($d['release'],$choice);
        $type = $item['type'] ?? '';
        vp3b_require(in_array($type,['photo','video','page'],true),'This item changed or is online only. Refresh the list.',409);
        $title = vp3b_text($item['title'],512);
        if ($type==='page') {
            $d['booklet'] ??= [];
            vp3b_require(count($d['booklet'])<20,'Use up to 20 booklet pages.');
            $d['booklet'][] = ['title'=>vp3b_text($title,110),'body'=>vp3b_text($item['body'],65536),'language'=>''];
        } else {
            $list = $type==='photo'?'photos':'videos';
            $index = count($d[$list] ?? []);
            $this->add($d,$title,'',$item);
            vp3b_require(isset($d[$list][$index]),'Already included.');
            $d[$list][$index]['alt'] = vp3b_text($item['alt']);
            if ($type==='video') $d[$list][$index]['title'] = vp3b_text($title,128);
            else $d[$list][$index]['caption'] = vp3b_text($item['caption'],4096);
        }
        vp3b_require(strlen(vp3b_encode($d))<=4194304,'Shorten your draft.');
    }

    // Reclaim abandoned uploads only. Never walk editions or remove a live transfer.
    private function reapUploads(): void {
        $budget = 16;
        foreach (new FilesystemIterator($this->root.'/uploads') as $item) {
            if ($item->getExtension()!=='json' || $item->getMTime()>=time()-172800) continue;
            $prefix = substr($item->getPathname(),0,-5);
            $fp = fopen($prefix.'.lock','c');
            if (!$fp) continue;
            try {
                if (!flock($fp,LOCK_EX | LOCK_NB)) continue;
                clearstatcache(true,$prefix.'.json');
                if (is_file($prefix.'.json') && filemtime($prefix.'.json')<time()-172800) {
                    vp3b_remove($prefix.'.part');
                    unlink($prefix.'.json');
                }
            } finally { fclose($fp); }
            if (!--$budget) break;
        }
    }

    // A token commits to the ordered per-block SHA-256 hex digests. No original
    // filename is used as a path. Re-selecting the same file resumes at offset.
    private function transfer(string $op, array $b, ?array &$d = null): array {
        $id = vp3b_hex($b['id'] ?? null);
        $token = vp3b_hex($b['token'] ?? null,64);
        if ($op==='begin') $this->reapUploads();
        $path = $this->root.'/uploads/'.vp3b_hash([$id,$this->ctx['actor'] ?? '',$token]);
        return vp3b_locked($path.'.lock',function () use ($op,$id,$path,$b,$token,&$d) {
            $meta = $path.'.json';
            $part = $path.'.part';
            if (is_file($meta) && filemtime($meta)<time()-172800) {
                vp3b_remove($part);
                unlink($meta);
            }
            if ($op==='begin') {
                $size = $b['size'] ?? 0;
                $name = vp3b_text($b['name'] ?? null);
                vp3b_require(is_int($size) && $size>0 && $size<=self::MAX_BYTES, 'Select a file up to 512 MiB.');
                if (!is_file($meta)) {
                    $this->space(2*$size);
                    vp3b_remove($part);
                    vp3b_atomic($meta,compact('size','name')+['chunk'=>$this->chunk,'hashes'=>[]]);
                }
            }
            $m = vp3b_read($meta);
            $offset = min($m['size'],count($m['hashes'])*$m['chunk']);
            vp3b_require($m['chunk']===$this->chunk, 'Host upload limits changed. Restart the transfer.',409);
            if ($op==='begin') {
                vp3b_require($m['size']===$size, 'Select the same source to resume.',409);
                return compact('offset');
            }
            if ($op==='chunk') {
                $bytes = file_get_contents('php://input',false,null,0,$this->chunk+1);
                $hash = vp3b_hex($b['hash'] ?? null,64);
                vp3b_require((string)$offset===($b['offset'] ?? '') && $offset<$m['size'] &&
                    strlen($bytes)===min($this->chunk,$m['size']-$offset) && hash('sha256',$bytes)===$hash,
                    'Upload interrupted. Select the same file to resume.',409);
                $fp = fopen($part,'c+b');
                try {
                    vp3b_require($fp && fseek($fp,$offset)===0 && fwrite($fp,$bytes)===strlen($bytes) &&
                        ftruncate($fp,$offset+strlen($bytes)) && fflush($fp), 'Private storage is full.',507);
                } finally { if ($fp) fclose($fp); }
                $m['hashes'][] = $hash;
                vp3b_atomic($meta,$m);
                return ['offset'=>$offset+strlen($bytes)];
            }
            vp3b_require($offset===$m['size'] && is_file($part) && filesize($part)===$offset &&
                hash('sha256',implode('',$m['hashes']))===$token, 'Incomplete transfer. Re-select the original.',409);
            $fp = fopen($part,'rb');
            try {
                foreach ($m['hashes'] as $hash) vp3b_require(hash('sha256',fread($fp,$m['chunk']))===$hash,'Changed transfer.',409);
            } finally { fclose($fp); }
            $this->add($d,$m['name'],'',['path'=>$part]);
            unlink($meta);
            unlink($part);
            return [];
        });
    }

    private function source(array $d, string $sid): array {
        $f = $d['files'][$sid] ?? null;
        vp3b_require($f,'Unknown recording.',404);
        $path = $this->root.'/objects/'.$f['digest'];
        vp3b_require(is_file($path) && hash_file('sha256',$path)===$f['digest'],'Damaged private source.',409);
        if ($f['ref']!=='') {
            $live = $this->resolve($f['ref']);
            vp3b_require((string)$live['revision']===$f['revision'] && ($live['knownParts'] ?? [])===$f['required'] &&
                hash_file('sha256',$live['path'])===$f['digest'], 'The selected master or credits changed. Remove the track and import again.',409);
        }
        return ['path'=>$path,'digest'=>$f['digest'],'revision'=>$f['revision'],'knownParts'=>$f['required']];
    }

    private function cacheKey(array $f): string {
        return vp3b_hash([self::PROFILE,$this->ctx['authority'] ?? '',$f['digest'],$f['revision'],$f['ref']]);
    }

    private function job(string $task,array $input,callable $accept) {
        vp3b_require($this->workerAvailable(),'Private packaging is unavailable on this host. The draft is saved.',503);
        return vp3b_locked($this->root.'/jobs/worker.lock',function () use ($task,$input,$accept) {
            $dir = vp3b_dir($this->root.'/jobs/'.vp3b_id());
            $child = null;
            try {
                vp3b_atomic($dir.'/input.json',$input);
                $node = getenv('VP3_BUILDER_NODE') ?: 'node';
                $child = proc_open([$node,'--max-old-space-size=256',$this->worker,$task,$dir],
                    [['file','/dev/null','r'],['file',$dir.'/result','w'],['file','/dev/null','w']],$pipes,$dir,
                    ['PATH'=>getenv('PATH') ?: '/usr/local/bin:/usr/bin:/bin','HOME'=>$dir,'TMPDIR'=>$dir,'LANG'=>'C.UTF-8']);
                vp3b_require(is_resource($child),'Private worker unavailable.',503);
                $deadline = microtime(true)+vp3b_worker_seconds();
                do {
                    $state = proc_get_status($child);
                    if (!$state['running']) break;
                    vp3b_require(microtime(true)<$deadline,'Private processing timed out. Retry this revision.',504);
                    usleep(30000);
                } while (true);
                $result = json_decode(file_get_contents($dir.'/result',false,null,0,1048576),true);
                vp3b_require($state['exitcode']===0 && is_array($result) && empty($result['error']),
                    is_string($result['message'] ?? null) ? substr($result['message'],0,300) : 'Processing failed. Check the original and worker configuration.');
                return $accept($dir,$result);
            } finally {
                if (is_resource($child)) {
                    if (proc_get_status($child)['running']) proc_terminate($child,9);
                    proc_close($child);
                }
                vp3b_remove($dir);
            }
        });
    }

    private function prepare(array &$d, string $sid): void {
        $this->check(false);
        $file = $this->source($d,$sid);
        $f = &$d['files'][$sid];
        vp3b_require(in_array($f['type'],['audio','video'],true),'Select an audio or video source.');
        $file['video'] = $f['type']==='video';
        $ext = $file['video'] ? '.mp4' : '.mp3';
        $key = $this->cacheKey($f);
        $dir = $this->root.'/previews/'.$key;
        $this->space($f['bytes'] + 16777216);
        if (!is_file($dir.'.json') || !is_file($dir.$ext) ||
            hash_file('sha256',$dir.$ext)!==vp3b_read($dir.'.json')['digest']) {
            $this->job('prepare',$file,function ($job,$result) use ($dir,$key,$ext) {
                $prepared = $job.'/preview'.$ext;
                vp3b_require(is_file($prepared) && $result['digest']===hash_file('sha256',$prepared) && $result['bytes']===filesize($prepared) &&
                    rename($prepared,$dir.$ext), 'Prepared media failed verification.',409);
                vp3b_atomic($dir.'.json',['key'=>$key]+array_intersect_key($result,
                    array_flip(['quality','digest','detail','bytes','sourceType'])));
            });
        }
        $this->source($d,$sid);
        $f['preview'] = vp3b_read($dir.'.json');
    }

    // Recreate the job from authoritative sources at build and freeze. Never
    // accept a path, evidence receipt, approval binding or claim from the client.
    private function package(array $d,array $approved): array {
        $this->check(true);
        if ($d['release']!=='' && isset($this->ctx['releaseLibrary'])) {
            $order=$this->choices($d['release'])['order'];
            // Older single-source drafts have no saved comparison. Never
            // assume those drafts captured a multi-track release correctly.
            vp3b_require(isset($d['intended']) ? $d['intended']===$order : count($order)<=1 || $d['kind']==='single',
                'The release order or masters changed. Review the current release order in Tracks.',409);
        }
        vp3b_require(trim($d['title'])!=='' && trim($d['artist'])!=='' && $d['tracks'] && !$d['deferred'] &&
            ($d['kind']!=='single' || count($d['tracks'])===1), 'Check title, artist, track count and held items.');
        $draft = array_intersect_key($d,array_flip(['title','artist','kind','notes','fields','tracks','photos',
            'credits','theme','dedication','playerNote','ask','link','booklet','videos']));
        $files = [];
        $needed = [];
        foreach (array_merge($d['tracks'],$d['photos'],$d['videos'] ?? []) as $item) {
            $sid = $item['source'];
            if (isset($files[$sid])) continue;
            $f = $d['files'][$sid];
            $files[$sid] = $this->source($d,$sid);
            if ($f['type']==='photo') continue;
            if ($f['type']==='audio') $draft['sources'][$sid] = $d['sources'][$sid];
            $p = $f['preview'] ?? null;
            $preview = $this->root.'/previews/'.($p['key'] ?? '').($f['type']==='video'?'.mp4':'.mp3');
            vp3b_require($p && $p['key']===$this->cacheKey($f) && is_file($preview) &&
                ($approved[$sid] ?? null)===$p['digest'] && hash_file('sha256',$preview)===$p['digest'],
                'Prepare and approve the exact delivery audio and videos.',409);
            $needed[$sid] = $p['digest'];
            $files[$sid] += ['approved'=>$p['digest'],'quality'=>$p['quality'],'detail'=>$p['detail']];
        }
        vp3b_require(count($approved)===count($needed), 'The track list changed.',409);
        $input = ['environment'=>'test','draft'=>$draft,'files'=>$files];
        $bound=[self::PROFILE,$this->ctx['authority'] ?? '',$this->ctx['actor'] ?? '',$input];
        if (isset($d['orderReview'])) $bound[]=$this->reviewOrder($d);
        $binding=vp3b_hash($bound);
        return [$input,$binding];
    }

    private function build(array &$d, array $b): void {
        vp3b_require(($b['rights'] ?? false)===true && is_array($b['approved'] ?? null),'Confirm the test rights and prepared audio.');
        if (isset($d['orderReview'])) vp3b_require(($b['orderReview']??null)===$this->reviewOrder($d),
            'The reviewed positions changed. Confirm the release order again.',409);
        $approved = $b['approved'];
        [$input,$binding] = $this->package($d,$approved);
        $this->space((vp3d_enabled()?5:3)*array_sum(array_column($d['files'],'bytes')));
        $input['enableDispatch']=vp3d_enabled();
        $d['candidate'] = $this->job('build',$input,function ($job,$r) use ($d,$binding,$approved) {
            vp3b_require($binding===$this->package($d,$approved)[1], 'Source approval changed.',409);
            $edition = vp3b_hex($r['edition'] ?? null);
            $dir = $this->root.'/editions/'.$edition;
            $inventory = [];
            $sealed=self::OUTPUT;
            $extra=[];
            if (vp3d_enabled()) {
                $sealed[]='dispatch.private';
                vp3b_require(isset($r['dispatchDigest']) && is_file($job.'/dispatch.private') &&
                    hash_file('sha256',$job.'/dispatch.private')===$r['dispatchDigest'],'Missing private dispatch inventory.',409);
                $pins=[];
                foreach (array_merge($d['tracks'],$d['photos'],$d['videos'] ?? []) as $item) {
                    $f=$d['files'][$item['source']];
                    if ($f['ref']!=='') $pins[$item['source']]=array_intersect_key($f,array_flip(['ref','revision','digest']));
                }
                $price=filter_var(getenv('VP3_DISPATCH_CENTS') ?: '1000',FILTER_VALIDATE_INT);
                vp3b_require(is_int($price) && $price>=1 && $price<=1000000,'Set a positive test price in cents.');
                $trackSlots=array_map(static fn($item)=>array_intersect_key($item,array_flip(['id','title'])),$d['tracks']);
                // Describe the approved files without exposing text, URLs, contributor data or a dedication.
                $profiles=[];
                $features=[];
                foreach ($d['tracks'] as $track) {
                    [$rate,$channels]=$d['files'][$track['source']]['preview']['detail'];
                    $profiles[($rate/1000).' kHz '.($channels===1?'mono':'stereo')]=true;
                    foreach (['variant'=>'Track versions','lyrics'=>'Lyrics','lyricCues'=>'Timed lyrics',
                        'translations'=>'Translations','notes'=>'Track notes'] as $field=>$label)
                        if (!empty($track[$field])) $features[$label]=true;
                }
                $quality='MP3 · '.implode(', ',array_keys($profiles));
                foreach (['booklet'=>'Booklet pages','photos'=>'Photos','videos'=>'Videos'] as $field=>$label)
                    if (!empty($d[$field])) $features[$label.' ('.count($d[$field]).')']=true;
                foreach ($d['videos'] ?? [] as $video)
                    if (!empty($video['captions'])) $features['Video captions']=true;
                foreach (['notes'=>'Liner notes','credits'=>'Credits','dedication'=>'Dedication',
                    'fields'=>'Album details','theme'=>'Player theme','playerNote'=>'Player note'] as $field=>$label)
                    if (!empty($d[$field])) $features[$label]=true;
                $includedExtras=array_keys($features);
                // Scope the authorization to exactly the approved edition,
                // private master revisions and ordered track occurrences.
                $sourceReceipt=vp3b_hash(['private-master-v1',$this->ctx['brand'],$this->ctx['scope'],
                    $edition,$r['digest'],$binding,$pins,$trackSlots]);
                $extra=compact('sourceReceipt','pins','price','trackSlots','quality','includedExtras')+['kind'=>$d['kind'],'artist'=>$d['artist'],'tracks'=>count($d['tracks'])];
            }
            foreach ($sealed as $file) {
                $path = $job.'/'.$file;
                vp3b_require(!is_link($path) && is_file($path) && filesize($path)>0,'Incomplete test edition.',409);
                $inventory[$file] = hash_file('sha256',$path);
            }
            vp3b_require(!file_exists($dir) && $inventory['media.vp3']===$r['digest'] && filesize($job.'/media.vp3')===$r['bytes'],
                'The packaged file failed verification.',409);
            $tmp = vp3b_dir($job.'/sealed');
            foreach ($sealed as $file) vp3b_require(rename($job.'/'.$file,$tmp.'/'.$file),'Could not stage test files.',507);
            vp3b_require(rename($tmp,$dir),'Could not preserve test files.',507);
            return $extra + compact('edition','binding','approved','inventory') + ['title'=>$d['title'],'sourceRev'=>$d['rev'],
                'digest'=>$r['digest'],'bytes'=>$r['bytes'],'facts'=>$r['facts'] ?? [],'created'=>time()];
        });
    }

    private function freeze(array &$d,array $b): void {
        $this->check(true);
        $c = $d['candidate'];
        vp3b_require($c && ($b['confirm'] ?? false)===true && ($b['digest'] ?? '')===$c['digest'] &&
            $c['binding']===$this->package($d,$c['approved'])[1], 'Review this edition again before freezing.',409);
        $dir = $this->root.'/editions/'.$c['edition'];
        foreach ($c['inventory'] as $name=>$digest) {
            vp3b_require(is_file($dir.'/'.$name) && hash_file('sha256',$dir.'/'.$name)===$digest,'The private edition changed.',409);
        }
        $d['editions'][] = $c + ['frozen'=>time()];
        $d['candidate'] = null;
    }

    private function send(array $d, array $b): void {
        $name = $b['name'] ?? '';
        $mime = 'application/octet-stream';
        if (in_array($name,['photo','audio','video'],true)) {
            $sid = vp3b_hex($b['source'] ?? null);
            $f = $d['files'][$sid] ?? null;
            vp3b_require($f && $f['type']===$name,'No preview.',404);
            if ($f['ref']!=='') $this->source($d,$sid);
            if ($name==='audio' || $name==='video') {
                vp3b_require(isset($f['preview']),'Prepare this media first.',404);
                $path = $this->root.'/previews/'.$f['preview']['key'].($name==='video'?'.mp4':'.mp3');
                $digest = $f['preview']['digest'];
                $mime = $name==='video'?'video/mp4':'audio/mpeg';
            } else {
                $digest = $f['digest'];
                $path = $this->root.'/objects/'.$digest;
                $mime = image_type_to_mime_type(getimagesize($path)[2]);
            }
        } else {
            $this->check(true);
            $edition = vp3b_hex($b['edition'] ?? null);
            $row = array_column($d['editions'],null,'edition')[$edition] ?? null;
            vp3b_require($row && in_array($name,self::OUTPUT,true),'Frozen file not found.',404);
            $path = $this->root.'/editions/'.$edition.'/'.$name;
            $digest = $row['inventory'][$name];
            header('Content-Disposition: attachment; filename="'.($name==='secret'?'secret.txt':$name).'"');
        }
        vp3b_stream($path,$digest,$mime);
    }

    public function run(string $op,array $b): ?array {
        if ($op==='list') {
            $drafts = [];
            foreach (glob($this->root.'/drafts/*.json') as $path) {
                $d = vp3b_read($path);
                $drafts[] = array_intersect_key($d,array_flip(['id','title','kind','artist','rev','updated','release'])) +
                    ['count'=>count($d['tracks']),'frozen'=>count($d['editions'])];
            }
            usort($drafts,fn($a,$b)=>$b['updated']<=>$a['updated']);
            return ['drafts'=>$drafts,'publish'=>(bool)$this->ctx['publish'],'worker'=>$this->workerAvailable(),'chunk'=>$this->chunk];
        }
        if ($op==='library') {
            $release=isset($b['id']) ? vp3b_read($this->draftPath($b['id']))['release'] : '';
            $choices=$this->choices($release);
            unset($choices['order']);
            return $choices;
        }
        if ($op==='create') return ['draft'=>$this->create($b)];
        $path = $this->draftPath($b['id'] ?? null);
        $d = vp3b_read($path);
        if ($op==='open') return ['draft'=>$d];
        if ($op==='snapshots') {
            vp3b_require(isset($this->ctx['snapshots']) && !empty($d['release']),'Choose a release.',404);
            return ['items'=>($this->ctx['snapshots'])($d['release'],null)];
        }
        if (in_array($op,['orders','dispatch','production','factory','collector'],true)) {
            $this->check(true);
            vp3b_require(vp3d_enabled(),'Distribution is disabled.',404);
            require_once __DIR__.'/vp3-dispatch.php';
            return vp3d_route($this->ctx,$d,$this->root,$op,$b);
        }
        if ($op==='file') { $this->send($d,$b); return null; }
        if (in_array($op,['begin','chunk'],true)) return $this->transfer($op,$b);
        return vp3b_locked($path.'.lock',function () use ($op,$path,$b) {
            $d = vp3b_read($path);
            $request = vp3b_hash([$op,$b,$this->ctx['actor'] ?? '',$this->ctx['authority'] ?? '']);
            if (in_array($op,['build','freeze'],true)) $this->check(true);
            if (($d['last'] ?? '')===$request) return ['draft'=>$d];
            vp3b_require(($b['rev'] ?? null)===$d['rev'],'A newer revision exists. Save your edits as a copy or reopen the latest draft.',409);
            $old = $d;
            switch ($op) {
                case 'save': $this->edit($d,$b['edit'] ?? $b); break;
                case 'finish': $this->transfer($op,$b,$d); break;
                case 'snapshot': $this->snapshot($d,vp3b_hex($b['choice'] ?? null,64)); break;
                case 'import-list': $this->importList($d,$b); break;
                case 'refresh-order':
                    vp3b_require($d['release']!=='','Choose a linked release first.');
                    $list=$this->choices($d['release']);
                    vp3b_require(($b['listing']??null)===$list['listing'],'Check the release order again.',409);
                    $d['intended']=$list['order'];
                    break;
                case 'import':
                    $ref = vp3b_text($b['ref'] ?? null);
                    vp3b_require($ref!=='','Select a source.');
                    $this->add($d,vp3b_text($b['name'] ?? $ref),$ref,$this->resolve($ref));
                    break;
                case 'prepare': $this->prepare($d,vp3b_hex($b['source'] ?? null)); break;
                case 'build': $this->build($d,$b); break;
                case 'freeze': $this->freeze($d,$b); break;
                default: throw new Vp3BuilderProblem('Unknown request.',400);
            }
            if (isset($d['imported']) || isset($d['intended'])) $d['orderReview']=$this->reviewOrder($d);
            vp3b_require(strlen(vp3b_encode($d))<=4194304,'Shorten the release text or use fewer parts.');
            if ($old===$d) return ['draft'=>$d];
            $this->check(in_array($op,['build','freeze'],true));
            if ($op!=='build') $d['candidate'] = null;
            $d['last'] = $request;
            $d['rev']++;
            $d['updated'] = time();
            $d['editor'] = vp3b_hash([$this->ctx['scope'],$this->ctx['actor'] ?? '']);
            vp3b_atomic($path,$d);
            if ($old['candidate'] && $op!=='freeze') vp3b_remove($this->root.'/editions/'.$old['candidate']['edition']);
            return ['draft'=>$d];
        });
    }
}

function vp3b_api(array $ctx): void {
    vp3b_private_headers();
    header('Content-Type: application/json; charset=utf-8');
    $previous = umask(0077);
    try {
        $op = $_GET['op'] ?? 'list';
        $method = $_SERVER['REQUEST_METHOD'];
        vp3b_require(is_string($op) && ($method==='POST' || ($method==='GET' &&
            in_array($op,['open','list','file','library','factory'],true)) || ($method==='HEAD' && in_array($op,['file','factory'],true))), 'Method unavailable.',405);
        $body = $_GET;
        if ($method==='POST') {
            vp3b_require(!empty($ctx['csrf']) && hash_equals($ctx['csrf'],$_SERVER['HTTP_X_VP3_BUILDER'] ?? ''),
                'Session expired. Reopen the editor.',403);
            if ($op!=='chunk') {
                $raw = file_get_contents('php://input',false,null,0,4194305);
                vp3b_require(strlen($raw)<=4194304,'Save a smaller revision.',413);
                $body = json_decode($raw,true,40);
                vp3b_require(is_array($body),'Send a valid draft.',400);
            }
        }
        $result = (new Vp3PrivateBuilder($ctx))->run($op,$body);
        if ($result!==null) echo vp3b_encode($result);
    } catch (Throwable $ex) {
        if (headers_sent()) return;
        $known = $ex instanceof Vp3BuilderProblem;
        $status = $known && $ex->getCode()>=400 && $ex->getCode()<=599 ? $ex->getCode() : 500;
        http_response_code($status);
        header_remove('Content-Disposition');
        header('Content-Type: application/json; charset=utf-8');
        echo vp3b_encode(['error'=>$known ? $ex->getMessage() : 'Private processing failed. Reopen your last saved draft.']);
    } finally { umask($previous); }
}

function vp3b_stream(string $path,string $digest,string $mime='application/octet-stream'): void {
    vp3b_require(is_file($path) && hash_file('sha256',$path)===$digest,'File failed verification.',409);
    $size = filesize($path);
    $etag = '"'.$digest.'"';
    header('Content-Type: '.$mime);
    header('Accept-Ranges: bytes');
    header('ETag: '.$etag);
    $start = 0;
    $end = $size-1;
    if (isset($_SERVER['HTTP_RANGE']) && ($_SERVER['HTTP_IF_RANGE'] ?? $etag)===$etag) {
        if (!preg_match('/^bytes=(\d*)-(\d*)$/D',$_SERVER['HTTP_RANGE'],$match) ||
            ($match[1]==='' && $match[2]==='')) $start = $size;
        elseif ($match[1]==='') $start = max(0,$size-(int)$match[2]);
        else {
            $start = (int)$match[1];
            if ($match[2]!=='') $end = min($end,(int)$match[2]);
        }
        if ($start>$end) {
            header('Content-Range: bytes */'.$size);
            http_response_code(416);
            return;
        }
        http_response_code(206);
        header("Content-Range: bytes $start-$end/$size");
    }
    $left = $end-$start+1;
    header('Content-Length: '.$left);
    if ($_SERVER['REQUEST_METHOD']==='HEAD') return;
    $fp = fopen($path,'rb');
    fseek($fp,$start);
    while ($left>0 && !connection_aborted()) {
        $data = fread($fp,min($left,262144));
        if ($data===false || $data==='') break;
        echo $data;
        $left -= strlen($data);
    }
    fclose($fp);
}
