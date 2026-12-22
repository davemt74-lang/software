<?php
declare(strict_types=1);

vp3_ad_install($pdo);
$campaign=str_repeat('c',32);$placement=str_repeat('d',32);
$pdo->prepare("INSERT INTO vp3_ad_campaigns_v1 VALUES(?,1,1,'active','test',101,?,10,0,'image/png','test',CURRENT_TIMESTAMP)")
    ->execute([$campaign,json_encode(['brand'=>'DO NOT COPY','product'=>'DO NOT COPY','affiliate_url'=>'https://example.test','tracking_parameter'=>'t'])]);
$pdo->exec("INSERT INTO vp3_ad_wallets(brand,balance,after_deposit) VALUES(1,5000,5000);
    INSERT INTO vp3_ad_budgets(campaign,lifetime_cap,spent) VALUES('$campaign',1000,10);
    INSERT INTO vp3_ad_variants VALUES('option','$campaign',1,1,'X','S','','','',1000,1000,1,1,NULL,'',1,1);
    INSERT INTO vp3_ad_placements VALUES('$placement','key','$campaign',1,2,1,101,0,'',0,0,10,0,'','','',0,1);
    INSERT INTO vp3_ad_events VALUES('a','$placement','$campaign',0,'render','','',NULL,10,0,0,'',1,1);");
