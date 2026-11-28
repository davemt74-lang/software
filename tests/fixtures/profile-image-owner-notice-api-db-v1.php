<?php
declare(strict_types=1);
$config=$argv[2]??throw new RuntimeException('Fixture configuration required.');
if(($argv[1]??'')==='cleanup'){require __DIR__.'/profile-handoff-api-pa3-db.php';exit;}
putenv('VP3_PA3_CONFIG='.$config);define('STONEFELLOW_ROOT',dirname($config).'/private-site');
require __DIR__.'/profile-image-owner-notice-v1.php';
$action=$argv[1]??'';
if($action==='init'){
    image_notice_setup_v1();$f=image_notice_complete_v1();$row=$f['row'];
    echo json_encode(['cid'=>(int)$row['conversation_id'],'request_id'=>$row['request_id'],'result_message_id'=>(int)$row['result_message_id'],'view'=>image_notice_read_v1($f),'driver'=>$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)],JSON_THROW_ON_ERROR);exit;
}
if($action==='png'){echo base64_encode(edit_png((int)($argv[3]??2),(int)($argv[4]??11)));exit;}
if($action==='state'){$out=[];foreach(['profile_image_edits_v1','profile_agent_messages','profile_events','agent_attention_items','notifications','agent_workflow_receipts','agent_workflow_runs'] as $table)$out[$table]=pa3_count($table);echo json_encode($out,JSON_THROW_ON_ERROR);exit;}
if($action==='change'){
    switch($argv[3]??''){
        case 'unselected_reference':
            $bytes=edit_png(2,13);file_put_contents(media_studio_user_root(1).'/style-13.png',$bytes);
            $pdo->prepare('INSERT INTO user_media_assets VALUES(?,?,?,?,?,?,?,?,?)')->execute([13,1,'photo','Private unused source','image/png','private/user-media/1/style-13.png',strlen($bytes),'upload','2026-11-18 00:00:00']);break;
        case 'catalog_off':$pdo->exec('UPDATE profile_image_settings_v1 SET enabled=0');$pdo->exec('UPDATE profile_image_catalogs_v1 SET approved=0,default_price_cents=100,revision=revision+1');break;
        case 'profile_off':$pdo->exec('UPDATE user_profiles SET is_public=0,profile_agent_enabled=0,profile_agent_id=8 WHERE user_id=1');$pdo->exec('UPDATE user_agents SET is_active=0 WHERE id=7');break;
        case 'reference_bytes':file_put_contents(media_studio_user_root(1).'/style-11.png',edit_png(2,93));break;
        case 'reference_deleted':$pdo->exec('DELETE FROM user_media_assets WHERE id=11');break;
        case 'reference_revision':$pdo->exec("UPDATE user_media_assets SET updated_at='2026-11-19 00:00:00' WHERE id=11");break;
        case 'reference_foreign':
            $pdo->exec('DELETE FROM profile_image_catalog_refs_v1 WHERE asset_id=11');
            $pdo->exec('DELETE FROM vp3_media_collection_assets_v1 WHERE asset_id=11');
            $pdo->exec('UPDATE user_media_assets SET user_id=4 WHERE id=11');break;
        case 'result_missing':$r=$pdo->query('SELECT request_id FROM profile_image_edits_v1 LIMIT 1')->fetchColumn();unlink(vp3_profile_image_edit_path_v1(1,$r));break;
        case 'result_bytes':$r=$pdo->query('SELECT request_id FROM profile_image_edits_v1 LIMIT 1')->fetchColumn();file_put_contents(vp3_profile_image_edit_path_v1(1,$r),edit_png(1024,33));break;
        case 'receipt':$pdo->exec("UPDATE agent_workflow_receipts SET result_json='{}'");break;
        case 'row_state':$pdo->exec("UPDATE profile_image_edits_v1 SET state='failed'");break;
        case 'owner_inactive':$pdo->exec('UPDATE users SET is_active=0 WHERE id=1');break;
        case 'account':$pdo->exec("DELETE FROM role_permissions WHERE permission_key='account.access'");break;
        case 'profile':$pdo->exec("DELETE FROM role_permissions WHERE permission_key='profile_agent.access'");break;
        case 'profile_chat':$pdo->exec("DELETE FROM role_permissions WHERE permission_key='profile_chat.access'");break;
        case 'main_chat':$pdo->exec("DELETE FROM role_permissions WHERE permission_key='chat.access'");break;
        default:throw new RuntimeException('Unknown mutation.');
    }exit;
}
throw new RuntimeException('Unknown fixture action.');
