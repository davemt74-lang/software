<?php
declare(strict_types=1);
define('STONEFELLOW_ROOT',sys_get_temp_dir().'/vp3-image-clock-'.bin2hex(random_bytes(8)));
mkdir(STONEFELLOW_ROOT,0700,true);
require __DIR__.'/fixtures/profile-image-notice-workspace-v1.php';
require __DIR__.'/fixtures/profile-specialist-workspace-v1.php';
require __DIR__.'/fixtures/profile-specialist-analytics-v1.php';
require __DIR__.'/fixtures/profile-analytics-period-data-v1.php';
try{
    pws_reset();profile_specialist_analytics_fixture_v1(db());profile_analytics_period_fixture_v1(db(),1,7,11);
    $pdo=db();$delayed=false;$observer=$pdo->afterSql;
    $pdo->prepare("UPDATE profile_agent_messages SET created_at=? WHERE sender_type='visitor'")->execute([gmdate('Y-m-d H:i:s',time()-10)]);
    // Simulate a loaded runner crossing a real UTC second during admission.
    // The real image/receipt/provenance checks must still complete exactly once.
    $pdo->beforeSql=static function(string $sql)use(&$delayed):void{
        if(!$delayed&&preg_match('/INSERT\s+INTO\s+profile_agent_messages\b/i',$sql)){$delayed=true;usleep(1100000);}
    };
    $seed=pwin_seed($pdo);
    if(!$delayed)throw new RuntimeException('Clock boundary was not exercised.');
    if($seed['provider_calls']!==1||$seed['result_message_id']<1)throw new RuntimeException('Image completion was not verified exactly once.');
    if($pdo->afterSql!==$observer)throw new RuntimeException('Fixture did not restore its SQL observer.');
    echo "PROFILE_IMAGE_NOTICE_FIXTURE_CLOCK_V1=PASS (3 cases)\n";
}finally{
    $entries=new RecursiveIteratorIterator(new RecursiveDirectoryIterator(STONEFELLOW_ROOT,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);
    foreach($entries as $entry)$entry->isDir()?rmdir($entry->getPathname()):unlink($entry->getPathname());
    rmdir(STONEFELLOW_ROOT);
}
