<?php
declare(strict_types=1);

// Reuse the canonical Phone call, retained transcript and saved report fixture.
// Its authorization regressions run before the Profile owner-view integration.
require __DIR__.'/profile-browser-voice-owner-v1.php';
require_once dirname(__DIR__).'/includes/profile-voice-owner-view-v1.php';

$viewChecks=0;
function pvo_check(bool $ok,string $label): void{if(!$ok)throw new RuntimeException($label);$GLOBALS['viewChecks']++;echo 'PASS Profile owner voice view: '.$label.PHP_EOL;}
$q=$pdo->prepare('SELECT * FROM profile_agent_conversations WHERE id=?');$q->execute([(int)$call['conversation_id']]);$conversation=$q->fetch(PDO::FETCH_ASSOC);
$view=static fn(?array $owner=null,?array $thread=null):array=>vp3_profile_voice_owner_view_v1(db(),$owner??pa3_owner(),$thread??$conversation,[]);
$shown=$view();$recordings=$shown['voice_timeline']['calls'][0]['recordings']??[];
pvo_check($shown['voice_timeline']['ready']&&count($recordings)===2,'exact authorized Profile conversation attaches its existing Phone job and legacy audio');
$jobs=array_column($recordings,null,'id');
pvo_check($jobs['job-1']['audio_url']==='/api/phone-recording-audio-v1.php?id=job-1'&&$jobs['job-1']['transcript_url']==='/artist-listening.php?session=900'
    &&$jobs['job-1']['report_url']==='/artist-listening.php?session=900','owner links survive only the canonical call, session and private report authority checks');
pvo_check(array_keys($jobs['job-1'])===['id','kind','state','audio_url','transcript_url','report_url']
    &&!preg_match('/PRIVATE_PHONE|FOREIGN_TRANSCRIPT|provider_call_sid|recording_key|peer_e164/',json_encode($shown,JSON_THROW_ON_ERROR)),
    'the Profile view exposes a minimal owner-only link projection without private Phone text or provider metadata');
pvo_check($view(pa3_owner(4))['voice_timeline']['calls']===[],'another owner cannot borrow a Profile conversation to read its Phone artifacts');
$pdo->prepare('UPDATE profile_browser_phone_calls_v1 SET credential_hash=? WHERE public_id=?')->execute([str_repeat('0',64),$call['public_id']]);
pvo_check($view()['voice_timeline']['calls']===[],'a changed Profile conversation credential removes the call and every artifact link');
$pdo->prepare('UPDATE profile_browser_phone_calls_v1 SET credential_hash=? WHERE public_id=?')->execute([$call['credential_hash'],$call['public_id']]);
$pdo->exec('UPDATE artist_transcript_sessions_v172 SET discarded_at=CURRENT_TIMESTAMP WHERE id=900');
$records=$view()['voice_timeline']['calls'][0]['recordings'];
pvo_check(count($records)===1&&str_starts_with($records[0]['id'],'legacy-'),'discarding the retained job transcript removes its links while independent authorized legacy audio remains');
$pdo->exec('UPDATE artist_transcript_sessions_v172 SET discarded_at=NULL WHERE id=900');
$pdo->exec("DELETE FROM role_permissions WHERE permission_key='chat.access'");$denied=$view();
pvo_check(count($denied['voice_timeline']['calls'])===1&&$denied['voice_timeline']['calls'][0]['recordings']===[],
    'revoking private Phone access removes recording and report links without erasing confirmed Profile call history');
echo 'PROFILE_VOICE_OWNER_VIEW_V1=PASS ('.$viewChecks.' integration checks; '.db()->getAttribute(PDO::ATTR_DRIVER_NAME).')'.PHP_EOL;
