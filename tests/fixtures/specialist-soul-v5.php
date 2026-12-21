<?php
declare(strict_types=1);

define('STONEFELLOW_ROOT',sys_get_temp_dir().'/vp3-role-'.bin2hex(random_bytes(9)));
mkdir(STONEFELLOW_ROOT,0700);
register_shutdown_function(static function(){
    foreach(new RecursiveIteratorIterator(new RecursiveDirectoryIterator(STONEFELLOW_ROOT,FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST) as $entry){
        if($entry->isDir())rmdir($entry->getPathname());else unlink($entry->getPathname());
    }
    rmdir(STONEFELLOW_ROOT);
});
function agent_brain_user_dir(int $id):string{return STONEFELLOW_ROOT.'/'.$id;}
function agent_brain_user_soul_path(int $id):string{return agent_brain_user_dir($id).'/SOUL.md';}
function agent_brain_default_soul():string{return 'Account default operating instructions.';}
require_once dirname(__DIR__,2).'/includes/agent-brain-soul-v1.php';
