<?php
declare(strict_types=1);
require __DIR__.'/agent-github-http-v1.php';
require_once $source.'/includes/agent-github-watches-v1.php';
// The fixture installs once, outside the product request and worker implementation.
if(!setting('fixture_github_watches_installed','')){
    vp3_github_watches_install_v1($pdo);
    foreach([1,3] as $owner){
        $policy=vp3_github_setting_v1($pdo,vp3_github_policy_key_v1($owner));
        $policy['updates']=true;vp3_github_save_setting_v1($pdo,vp3_github_policy_key_v1($owner),$policy);
    }
    $pdo->prepare('INSERT INTO settings(setting_key,setting_value) VALUES(?,?)')->execute(['fixture_github_watches_installed','1']);
}
// Render the real member header/sidebar while unrelated voice and runtime services stay isolated.
$GLOBALS['VP3_AGENT_ORB_RENDERED']=true;
function member_navigation_menu_links(array $user):array{return [
    ['key'=>'chat','label'=>'Agent Chat','url'=>'/chat.php','group'=>'agent'],
    ['key'=>'connections','label'=>'Connections','url'=>'/connections.php','group'=>'workspace'],
    ['key'=>'account','label'=>'Account','url'=>'/account.php','group'=>'account']
];}
function member_agent_voice_toggle_html(array $user):string{return '';}
