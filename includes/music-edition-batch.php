<?php
declare(strict_types=1);

/** Standalone rehearsal. This file does not load the application, artist
 * database, product store, payment gateway or a production signing key. */
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require_once __DIR__.'/music-provider-v1.php';

function music_batch_db(string $root,bool $create=false):PDO {
    $path=$root.'/rehearsal.sqlite';
    if(is_link($path)||($create?file_exists($path):!is_file($path)))throw new RuntimeException('Invalid rehearsal directory.');
    $db=new PDO('sqlite:'.$path,null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
    $db->exec('PRAGMA busy_timeout=5000');
    if(!$create){
        $db->query('SELECT slot FROM fixture_units LIMIT 0');
        return $db;
    }
    $db->exec('CREATE TABLE music_provider_settings_v1(id INTEGER PRIMARY KEY, created_ms INTEGER)');
    music_edition_install($db);
    $db->exec('CREATE TABLE fixture_units(slot INTEGER PRIMARY KEY,unit_id TEXT UNIQUE NOT NULL,insert_digest TEXT NOT NULL,claimant TEXT)');
    $db->exec('CREATE TABLE fixture_carriers(serial INTEGER PRIMARY KEY,slot INTEGER NOT NULL,digest TEXT NOT NULL,passed INTEGER NOT NULL)');
    $db->exec('CREATE UNIQUE INDEX one_working_copy ON fixture_carriers(slot) WHERE passed=1');
    return $db;
}

function music_batch_write(string $path,string $bytes):void {
    $f=@fopen($path,'xb');
    if(!$f)throw new RuntimeException('Choose a new private rehearsal directory.');
    try{
        if(fwrite($f,$bytes)!==strlen($bytes)||!fflush($f))throw new RuntimeException('Incomplete copy. Stop this rehearsal.');
    }finally{fclose($f);}
}

/** One second of generated PCM silence, encrypted in the same local pilot
 * format used by the retained reader. The key is never written onto a drive. */
function music_batch_fixture(int $slot):array {
    $wav='RIFF'.pack('V',16036).'WAVEfmt '.pack('VvvVVvv',16,1,1,8000,16000,2,16).'data'.pack('V',16000).str_repeat("\0",16000);
    $json=json_encode(['title'=>sprintf('Practice edition %03d',$slot),'notes'=>'One second of silence. No commercial entitlement.',
        'tracks'=>1,'files'=>[['name'=>'silence.wav','size'=>strlen($wav),'type'=>'audio/wav']]],JSON_THROW_ON_ERROR);
    $header="VP3P\1";$key=random_bytes(32);$iv=random_bytes(12);
    $body=openssl_encrypt(pack('V',strlen($json)).$json.$wav,'aes-256-gcm',$key,OPENSSL_RAW_DATA,$iv,$tag,$header,16);
    if($body===false)throw new RuntimeException('Encryption unavailable.');
    return [$header.$iv.$body.$tag,bin2hex($key)];
}

/** The simulated insert survives a bad carrier. Replacing a drive copies
 * exactly the original edition and never authorizes a second delivery. */
function music_batch_prepare(PDO $db,string $root):array {
    if(!mkdir($root.'/inserts',0700)||!mkdir($root.'/carriers',0700))throw new RuntimeException('Could not create private rehearsal folders.');
    $serial=0;
    for($slot=1;$slot<=100;$slot++){
        [$file,$secret]=music_batch_fixture($slot);
        $order=['merchant'=>hash('sha256','fixture'),'workspace_id'=>1,'site_id'=>'00000000-0000-4000-8000-000000000001',
            'grant_revision'=>1,'edition'=>hash('sha256',$file),'unit_id'=>bin2hex(random_bytes(32)),'amount'=>100,'currency'=>'USD'];
        music_edition_unit($db,$order,'reserve');
        music_edition_unit($db,$order,'confirm',hash('sha256','simulated payment '.$slot));
        music_edition_unit($db,$order,'issue');
        $insert=$root.'/inserts/'.sprintf('unit-%03d.key',$slot);
        music_batch_write($insert,$secret);
        $digest=hash('sha256',$secret);
        if(!hash_equals($digest,(string)hash_file('sha256',$insert)))throw new RuntimeException('Insert verification failed.');
        $db->prepare('INSERT INTO fixture_units (slot,unit_id,insert_digest) VALUES(?,?,?)')->execute([$slot,$order['unit_id'],$digest]);
        for($attempt=1;$attempt<=2;$attempt++){
            $serial++;
            $path=$root.'/carriers/'.sprintf('drive-%03d-unit-%03d.vp3',$serial,$slot);
            $inject=$attempt===1&&in_array($slot,[4,75],true);
            music_batch_write($path,$inject?substr($file,0,-24):$file);
            $actual=(string)hash_file('sha256',$path);
            $ok=hash_equals($order['edition'],$actual);
            $db->prepare('INSERT INTO fixture_carriers(serial,slot,digest,passed) VALUES(?,?,?,?)')->execute([$serial,$slot,$actual,(int)$ok]);
            if($ok)break;
            if(!unlink($path)||!$inject)throw new RuntimeException('Carrier read-back failed. Do not deliver.');
        }
    }
    return ['consumed'=>$serial,'usable'=>(int)$db->query('SELECT COUNT(*) FROM fixture_carriers WHERE passed=1')->fetchColumn(),
        'failed'=>(int)$db->query('SELECT COUNT(*) FROM fixture_carriers WHERE passed=0')->fetchColumn()];
}

function music_batch_unit(PDO $db,int $slot):array {
    $q=$db->prepare('SELECT u.*,f.slot,f.claimant FROM music_provider_units_v1 u JOIN fixture_units f ON f.unit_id=u.unit_id WHERE f.slot=?');
    $q->execute([$slot]);
    return $q->fetch()?:throw new InvalidArgumentException('Unknown fixture unit.');
}

function music_batch_token(array $unit):string {
    return hash('sha256',$unit['issue_ref'].':'.$unit['claim_generation']);
}

/** Scanning is a read. A separate confirmed action consumes the code.
 * Interrupted deliveries resume with the same claimant proof and receipt. */
function music_batch_claim(PDO $db,int $slot,string $token,bool $confirm=false,string $buyer=''):array {
    return music_provider_v1_atomic($db,static function()use($db,$slot,$token,$confirm,$buyer){
        $unit=music_batch_unit($db,$slot);
        if($unit['unit_state']!=='issued'||!hash_equals(music_batch_token($unit),$token))
            music_provider_v1_error('unit_used',409,'The rehearsal code is no longer available.');
        if(!$confirm)return ['confirmation_required'=>true,'slot'=>$slot];
        if(!preg_match('/^[a-f0-9]{64}$/D',$buyer))music_provider_v1_error('invalid_buyer',422,'Use a private rehearsal proof.');
        music_edition_unit($db,$unit,'claim',$token);
        $db->prepare('UPDATE fixture_units SET claimant=? WHERE slot=?')->execute([hash('sha256',$buyer),$slot]);
        return music_batch_resume($db,$slot,$buyer);
    });
}

function music_batch_resume(PDO $db,int $slot,string $buyer):array {
    $unit=music_batch_unit($db,$slot);
    if($unit['unit_state']!=='claimed'||!hash_equals((string)$unit['claimant'],hash('sha256',$buyer)))
        music_provider_v1_error('recovery_denied',403,'This receipt cannot be resumed.');
    return ['slot'=>$slot,'edition'=>$unit['edition'],'receipt'=>hash('sha256','practice:'.$unit['issue_ref'])];
}

/** Reprint all remaining cells under the same issuer lock. If another
 * claimant won, leave its exact position empty, without shifting others. */
function music_batch_sheets(PDO $db,bool $reprint=false):array {
    return music_provider_v1_atomic($db,static function()use($db,$reprint){
        $cells=array_fill(0,104,null);
        for($slot=1;$slot<=100;$slot++){
            $unit=music_batch_unit($db,$slot);
            if($unit['unit_state']!=='issued')continue;
            if($reprint)$unit=music_edition_unit($db,$unit,'replace_code',music_batch_token($unit));
            $cells[$slot-1]=['slot'=>$slot,'code'=>music_batch_token($unit)];
        }
        return array_chunk($cells,8);
    });
}

function music_batch_print(array $pages):string {
    $lib=file_get_contents(dirname(__DIR__).'/assets/vendor/qrcode-generator-2.0.4.js');
    if(!$lib)throw new RuntimeException('QR renderer missing.');
    $html=<<<'HTML'
<!doctype html><html lang="en"><head><meta charset="UTF-8">
<title>VP3 · Practice inserts</title>
<meta http-equiv="Content-Security-Policy" content="default-src 'none'; style-src 'unsafe-inline'; script-src 'unsafe-inline'">
<style>
@page{size:letter portrait;margin:.25in}*{box-sizing:border-box}
body{margin:0;background:#e8edf4;color:#132234;font:11pt system-ui,sans-serif}
section{margin:12px auto;background:white;width:8in;height:10.4in;display:grid;grid-template-columns:repeat(2,1fr);grid-template-rows:repeat(4,1fr);break-after:page}
section:last-child{break-after:auto}article{display:flex;align-items:center;padding:.16in;gap:.08in;border:.5pt dashed #8795a9}
article:empty{border-color:transparent}svg{width:1.72in;height:1.72in;flex-shrink:0}strong{display:block;font-size:15pt;margin-bottom:8pt}
small{color:#42546a;font-size:9pt}aside{padding:1em;text-align:center}
@media print{section{margin:0}aside{display:none}body{background:white}}
</style></head><body><aside>Print at 100% on US Letter. These inserts are for testing only.</aside>
HTML;
    foreach($pages as $index=>$cells){
        $html.='<section>';
        foreach($cells as $item){
            if(!$item){$html.='<article></article>';continue;}
            $slot=(int)$item['slot'];$code=htmlspecialchars($item['code'],ENT_QUOTES,'UTF-8');
            $html.=sprintf('<article data-token="%s"><div><strong>VP3 · %03d</strong>Practice insert<br>Sample only<br><small>Sheet %d of %d<br>No cash value</small></div></article>',$code,$slot,$index+1,count($pages));
        }
        $html.='</section>';
    }
    return $html.'<script>'.$lib."</script>\n".<<<'HTML'
<script>
for(const card of document.querySelectorAll('[data-token]')){
  const qr=qrcode(0,'M');
  qr.addData('VP3-TEST:'+card.dataset.token);
  qr.make();
  card.insertAdjacentHTML('afterbegin',qr.createSvgTag(3,12));
}
</script></body></html>
HTML;
}

function music_batch_cleanup(string $root):void {
    if(!is_dir($root)||is_link($root))return;
    $files=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);
    foreach($files as $file)if($file->isLink()||$file->isFile())unlink($file->getPathname());else rmdir($file->getPathname());
    rmdir($root);
}
