<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require dirname(__DIR__).'/includes/music-edition-batch.php';
$help=<<<'TEXT'
Usage: php scripts/music-edition-batch.php [--output=/absolute/private/new-directory]

The default rehearsal deletes its temporary files. For printable sheets and
samples, choose a new directory outside public folders. Keep inserts and
drives separate. This does not write to a USB drive or create real orders.
TEXT;
if(($argv[1]??'')==='--help'){echo $help.PHP_EOL;exit;}
if($argc>2||($argc===2&&!str_starts_with($argv[1],'--output='))){fwrite(STDERR,$help.PHP_EOL);exit(2);}
$keep=$argc===2;
$root=$keep?substr($argv[1],9):sys_get_temp_dir().'/vp3-batch-'.bin2hex(random_bytes(12));
$oldMask=umask(0077);$created=false;$exit=0;
try{
    $parent=realpath(dirname($root));
    if(!preg_match('~^(?:/|[a-zA-Z]:[/\\\\])~D',$root)||!$parent||!is_dir($parent)||
        in_array(basename($root),['','.','..','/'],true)||is_link($root)||file_exists($root))
        throw new InvalidArgumentException('Choose an absolute, unused folder with an existing private parent directory.');
    $root=$parent.DIRECTORY_SEPARATOR.basename($root);
    foreach([dirname(__DIR__),$_SERVER['DOCUMENT_ROOT']??'',getenv('DOCUMENT_ROOT')?:''] as $public){
        if($public===''||!($base=realpath($public)))continue;
        if(str_starts_with(strtolower($root.DIRECTORY_SEPARATOR),strtolower(rtrim($base,DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR)))
            throw new InvalidArgumentException('Keep rehearsal output outside the web root.');
    }
    if(preg_match('~/(?:www|htdocs|public_html|wwwroot|webroot|public)(?:/|$)~i',str_replace('\\','/',$root)))
        throw new InvalidArgumentException('Keep fixtures outside public folders.');
    if(!mkdir($root,0700))throw new RuntimeException('Cannot create the rehearsal folder.');
    $created=true;$db=music_batch_db($root,true);
    $carriers=music_batch_prepare($db,$root);
    $pages=music_batch_sheets($db);
    music_batch_write($root.'/original.html',music_batch_print($pages));
    $proof=bin2hex(random_bytes(32));$code=$pages[0][0]['code'];
    music_batch_claim($db,1,$code);
    $receipt=music_batch_claim($db,1,$code,true,$proof);
    $resumed=$receipt===music_batch_resume(music_batch_db($root),1,$proof);
    $replayBlocked=false;
    try{music_batch_claim($db,1,$code,true,$proof);}
    catch(MusicProviderV1Exception $error){if($error->publicCode!=='unit_used')throw $error;$replayBlocked=true;}
    if(!$resumed||!$replayBlocked)throw new RuntimeException('Claim rehearsal failed.');
    $reprint=music_batch_sheets($db,true);
    music_batch_write($root.'/reprint.html',music_batch_print($reprint));
    // Verify duplicate refund delivery in a rolled-back simulation so the
    // retained database and reprint still describe the same issued set.
    $db->beginTransaction();
    try{
        $order=music_batch_unit($db,2);
        foreach([1,2] as $delivery)music_edition_unit($db,$order,'refund',$order['payment_ref']);
        if(music_batch_unit($db,2)['unit_state']!=='refunded'||music_batch_sheets($db)[0][1]!==null)
            throw new RuntimeException('Refund rehearsal failed.');
    }finally{$db->rollBack();}
    if(is_file(dirname(__DIR__).'/vp3-edition.html'))music_batch_write($root.'/reader.html',file_get_contents(dirname(__DIR__).'/vp3-edition.html'));
    echo json_encode(['rehearsal'=>true,'drives'=>$carriers,'sheets'=>count($pages),'unused'=>count($pages)*8-100,
        'claimed_cell_blank'=>$reprint[0][0]===null,'remaining_codes'=>count(array_filter(array_merge(...$reprint))),
        'resumed'=>$resumed,'replay_blocked'=>$replayBlocked,'refund_rehearsed'=>true,'retained'=>$keep],JSON_THROW_ON_ERROR).PHP_EOL;
}catch(Throwable $e){
    fwrite(STDERR,($e instanceof InvalidArgumentException?$e->getMessage():'Could not complete the edition rehearsal.').PHP_EOL);
    $exit=1;
}finally{
    unset($db);
    if($created&&(!$keep||$exit))music_batch_cleanup($root);
    umask($oldMask);
}
exit($exit);
