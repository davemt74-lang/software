<?php
declare(strict_types=1);
if(!defined('VP3_PROFILE_IMAGE_TEST_HELPERS_ONLY'))define('VP3_PROFILE_IMAGE_TEST_HELPERS_ONLY',true);
require_once dirname(__DIR__).'/profile-image-edit-v1.php';
require_once dirname(__DIR__,2).'/includes/profile-image-owner-notice-v1.php';

function image_notice_setup_v1(): void
{
    edit_setup();$p=db();
    if(!column_exists('notifications','read_at'))$p->exec('ALTER TABLE notifications ADD COLUMN read_at DATETIME NULL');
    vp3_profile_attention_ensure_schema_pa4b($p);
    $GLOBALS['pa3Now']=(int)floor(microtime(true)*1000);
}
function image_notice_complete_v1(int $cid=0,array $extra=[]): array
{
    $receipt=image_notice_admit_v1($cid,null,$extra);$result=edit_dispatch($receipt);
    if(($result['reason']??'')!=='completed')throw new RuntimeException('Fixture render did not complete: '.json_encode($result));
    return ['receipt'=>$receipt,'row'=>edit_row($receipt)];
}
/** Keep the controlled PA3 clock aligned with image admission's real UTC clock. */
function image_notice_admit_v1(int $cid=0,?string $request=null,array $extra=[],?string $bytes=null,int $visitor=0,string $browser='b',string $prompt='Match the catalog style and keep my face.'): array
{
    $p=db();$observer=$p->afterSql;$GLOBALS['pa3Now']=(int)floor(microtime(true)*1000);
    $p->afterSql=static function(string $sql,PA3PDO $connection)use($observer):void{$GLOBALS['pa3Now']=(int)floor(microtime(true)*1000);if($observer)$observer($sql,$connection);};
    try{return edit_admit($cid,$request,$extra,$bytes,$visitor,$browser,$prompt);}finally{$p->afterSql=$observer;}
}
function image_notice_read_v1(array $fixture): ?array
{return vp3_profile_image_owner_notice_v1(db(),1,(int)$fixture['row']['conversation_id'],$fixture['row']['request_id']);}
function image_notice_delivery_fixture_v1(array $turn,int $chatCid=11,int $chatAid=7): array
{
    $p=db();$owner=(int)$turn['owner_user_id'];$marker=['profile_handoff'=>['contract'=>VP3_PROFILE_HANDOFF_PA3,'turn_id'=>(int)$turn['id'],'revision'=>(int)$turn['version'],'conversation_id'=>(int)$turn['conversation_id']]];
    $p->prepare("INSERT INTO chat_messages(conversation_id,user_id,role,message,context_json,created_at) VALUES(?,NULL,'assistant','Profile visitor conversation.',?,?)")->execute([$chatCid,json_encode($marker,JSON_THROW_ON_ERROR),gmdate('Y-m-d H:i:s')]);$mid=(int)$p->lastInsertId();$id=bin2hex(random_bytes(16));
    $p->prepare('INSERT INTO profile_agent_handoff_deliveries_pa3(delivery_id,turn_id,owner_user_id,tab_id,chat_conversation_id,chat_agent_id,chat_message_id,turn_version,conversation_epoch,created_at_ms) VALUES(?,?,?,?,?,?,?,?,?,?)')->execute([$id,(int)$turn['id'],$owner,bin2hex(random_bytes(16)),$chatCid,$chatAid,$mid,(int)$turn['version'],(int)$turn['conversation_epoch'],vp3_profile_handoff_now_pa3()]);
    return ['delivery_id'=>$id,'chat_message_id'=>$mid];
}
function image_notice_cleanup_v1(): void
{
    if(is_dir(STONEFELLOW_ROOT)){$it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator(STONEFELLOW_ROOT,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);foreach($it as $entry)$entry->isDir()?rmdir($entry->getPathname()):unlink($entry->getPathname());rmdir(STONEFELLOW_ROOT);}
}
