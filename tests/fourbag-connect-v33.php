<?php
declare(strict_types=1);
// Exercise the Cloud side with a disposable private directory and SQLite. No network is needed.
if (PHP_SAPI!=='cli' || function_exists('db')) exit(64);
putenv('VP3_FITNESS_CLIENT_SECRET='.bin2hex(random_bytes(32)));
putenv('VP3_FOURBAG_URL=https://fourbag.invalid');
require __DIR__.'/fixtures/specialist-soul-v5.php';
require __DIR__.'/fixtures/initiative-scope-ready-v1.php';
require __DIR__.'/fixtures/specialist-controls-v5.php';
require __DIR__.'/fixtures/initiative-live-route-v5.php';
require __DIR__.'/fixtures/connected-sources-v5.php';
require_once dirname(__DIR__).'/includes/connected-sites-chat-v1.php';
require_once dirname(__DIR__).'/includes/fourbag-v33.php';

$pdo->exec("ALTER TABLE chat_conversations ADD COLUMN is_shared INTEGER DEFAULT 0;
    UPDATE chat_conversations SET is_shared=1 WHERE id=171");
$principal=vp3_initiative_principal_v1($pdo,$one,17);
$plan=static fn(string $text)=>vp3_connected_sites_chat_request_v1($pdo,$one,$principal,$text,170);
$ask=static fn(string $text,int $cid=170)=>vp3_connected_sites_chat_v1($pdo,$one,$principal,$text,$cid,12,$plan($text))['answer'];
scope_check($plan('Fourbag message Lee: how was your workout?')===['fourbag_v33'=>true],
    'Explicit Fourbag message keeps its destination even with a workout reference');
scope_check($plan('Compare my meals and workouts')===['fitness_review_v28'=>true],
    'Nutrition and workout reviews retain their Fitness route');
scope_check(str_contains($ask('Fourbag help'),'Fourbag stats'),'Private help is available before linking');
scope_check(str_contains($ask('Fourbag stats',171),'private owner Chat'),'Shared Chat cannot read player data');
scope_check(str_contains($ask('Fourbag stats'),'Finish or resume your Fourbag link'),'No implicit account link');
scope_check(!vp3_fb33_private(array_replace($one,['participant_id'=>4]))
    &&!vp3_fb33_private(array_replace($one,['is_active'=>false])),'Participant and inactive accounts denied');

function fourbag_refused(callable $action, string $reason):void
{
    try { $action(); } catch(VP3FourbagException33) { scope_check(true,$reason); return; }
    throw new RuntimeException($reason);
}
$state=bin2hex(random_bytes(32));
$verifier=bin2hex(random_bytes(32));
$id=bin2hex(random_bytes(12));
$review=['user_id'=>1,'state'=>$state,'challenge'=>hash('sha256',$verifier),'id'=>$id,'until'=>time()+600];
fourbag_refused(fn()=>vp3_fb33_consent($pdo,$one,array_replace($review,['user_id'=>2]),[]),'Mismatched owner rejected');
fourbag_refused(fn()=>vp3_fb33_consent($pdo,$one,array_replace($review,['until'=>time()-1]),[]),'Expired request rejected');
fourbag_refused(fn()=>vp3_fb33_consent($pdo,$one,$review,['agenda'=>'read','register'=>'auto']),'Tournament entry requires review');
fourbag_refused(fn()=>vp3_fb33_consent($pdo,$one,$review,['register'=>'ask']),'Registration requires schedule access');
$code=vp3_fb33_consent($pdo,$one,$review,[]);
$proof=compact('code','verifier','state');
$approved=vp3_fb33_exchange($pdo,$proof);
scope_check($approved['id']===$id&&count($approved['rights'])===11&&!array_diff($approved['rights'],['off']),
    'All eleven permissions default to off');
fourbag_refused(fn()=>vp3_fb33_exchange($pdo,$proof),'Approval can be used only once');
$row=vp3_fb33_row($pdo,1);
scope_check(!str_contains($row['token_enc'],$approved['token'])&&vp3_fb33_token($row)===$approved['token']
    &&vp3_fb33_row($pdo,2)===null,'Stored token is private to its owner');
fourbag_refused(fn()=>vp3_fb33_token(array_replace($row,['owner_id'=>2])),'Wrong owner cannot reuse the link');
fourbag_refused(fn()=>vp3_fb33_consent($pdo,$one,$review,[]),'A second link cannot overwrite an existing player');
