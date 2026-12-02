<?php
declare(strict_types=1);
require_once __DIR__.'/profile-browser-phone-schema-v1.php';

/** Owner-only, read-only setup information. Never return carrier credentials or change a grant. */
function vp3_profile_phone_readiness_v1(PDO $pdo,array $ownerState,bool $canManagePhone): array
{
    $owner=(int)$ownerState['owner_user_id'];
    $profile=profile_for_user($pdo,$owner,false);
    $published=!empty($ownerState['active'])&&$profile&&vp3_profile_phone_public_v1($pdo,$profile)['enabled'];
    $storage=vp3_profile_browser_phone_ready_v1($pdo)&&function_exists('vp3_phone_workspace_schema_ready_v1')&&vp3_phone_workspace_schema_ready_v1($pdo);
    $configured=function_exists('vp3_phone_browser_config_state_v1')&&!empty(vp3_phone_browser_config_state_v1()['ready']);
    $lineReady=false;
    if($storage&&(int)$ownerState['number_id']>0){
        $q=$pdo->prepare('SELECT browser_enabled FROM phone_browser_numbers_v1 b JOIN phone_cloud_numbers_v100 n ON n.id=b.phone_number_id AND n.owner_user_id=b.owner_user_id AND n.agent_id=b.agent_id WHERE n.id=? AND n.owner_user_id=?');
        $q->execute([(int)$ownerState['number_id'],$owner]);$lineReady=(bool)$q->fetchColumn();$q->closeCursor();
    }
    $voicemail=function_exists('vp3_phone_voicemail_ready_v1')&&vp3_phone_voicemail_ready_v1($pdo);
    $checks=[
        ['id'=>'publication','label'=>'Public Profile phone line','ready'=>(bool)$published,
            'message'=>$published?'Your approved line is published.':'Enable your public Profile Agent and save its current phone line.',
            'href'=>$published?'':url('/profile-agent.php?tab=agent'),'action'=>'Review Profile calling'],
        ['id'=>'storage','label'=>'Browser call database','ready'=>$storage,
            'message'=>$storage?'Browser call storage is installed.':'Run Database Upgrade after uploading the complete release.',
            'href'=>!$storage&&$canManagePhone?url('/upgrade.php'):'','action'=>'Open Database Upgrade'],
        ['id'=>'configuration','label'=>'Browser phone connection','ready'=>$configured,
            'message'=>$configured?'The browser phone connection is configured.':'An administrator must complete Browser phone in Admin → Phone, including its Voice API key, TwiML App and HTTPS callbacks.',
            'href'=>!$configured&&$canManagePhone?url('/admin/phone.php#browser-phone'):'','action'=>'Open Browser phone setup'],
        ['id'=>'line','label'=>'Browser calling for this line','ready'=>$lineReady,
            'message'=>$lineReady?'Browser calling is enabled for your published line.':(!$storage?'Check this line after Database Upgrade.':'In Admin → Phone → Registered number inventory, enable browser calling for this exact line and save browser phone preferences.'),
            'href'=>!$lineReady&&$storage&&$canManagePhone?url('/admin/phone.php#numbers'):'','action'=>'Open phone line settings'],
        ['id'=>'voicemail','label'=>'Browser voicemail database','ready'=>$voicemail,
            'message'=>$voicemail?'Voicemail storage is installed.':'Run Database Upgrade to install browser voicemail.',
            'href'=>!$voicemail&&$canManagePhone?url('/upgrade.php'):'','action'=>'Open Database Upgrade'],
    ];
    $browserReady=(bool)$published&&$storage&&$configured&&$lineReady;
    return ['contract'=>'vp3.profile-phone-readiness.v1','browser_ready'=>$browserReady,'voicemail_ready'=>$browserReady&&$voicemail,'checks'=>$checks];
}
