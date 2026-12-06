<?php
declare(strict_types=1);

require dirname(__DIR__).'/includes/advertising-campaigns-v1.php';

$db = new PDO(getenv('AD_TEST_DSN'), 'root', getenv('AD_TEST_PASSWORD'), [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_EMULATE_PREPARES => false,
]);
function table_exists(string $name): bool
{
    global $db;
    $query = $db->prepare('SELECT 1 FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name=?');
    $query->execute([$name]);
    return (bool)$query->fetchColumn();
}
function url(string $path): string {return $path;}
function verify(bool $result, string $label): void
{
    if (!$result) throw new RuntimeException($label);
    echo "PASS $label\n";
}
$db->exec('CREATE TABLE users(id INT PRIMARY KEY,is_active TINYINT NOT NULL)');
$db->exec('CREATE TABLE agent_commerce_products_v800(id BIGINT PRIMARY KEY,owner_user_id INT,is_active TINYINT)');
$db->exec('INSERT INTO users VALUES(17,1)');
vp3_ad_install($db);
vp3_ad_install($db);
$photo = file_get_contents(__DIR__.'/fixtures/advertising-espresso.jpg');
$campaign = [
    'id'=>bin2hex(random_bytes(16)), 'revision'=>0, 'source'=>'external', 'brand'=>'Coffee Studio',
    'product'=>'Stoneware espresso cup', 'product_url'=>'https://store.example/cup',
    'affiliate_url'=>'https://affiliate.example/shop?ref=vp3&product=cup', 'category'=>'cup',
    'keywords'=>'espresso, brown', 'status'=>'active', 'ppr'=>'0.35', 'ppc'=>'0.15',
];
vp3_ad_save($db,17,$campaign,$photo);
$key = 'ad-'.$campaign['id'].'-1';
$ranked = vp3_ad_rank($db,['analysis'=>'complete','advertising_keywords'=>['brown espresso cup']]);
verify($ranked['winner']===$key && $ranked['campaign']['affiliate_url']===$campaign['affiliate_url'], 'MySQL matches product keywords and preserves affiliate parameters');
$db->beginTransaction();
$row = vp3_ad_live($db,$key,true,true);
verify($row['artwork']===$photo && $row['mime']==='image/jpeg', 'MySQL returns exact versioned artwork under row lock');
$db->commit();
$campaign['status']='paused';
$campaign['revision']=1;
vp3_ad_save($db,17,$campaign,null);
verify(vp3_ad_live($db,$key)===null,'MySQL retires the old image revision on pause');
try {
    vp3_ad_save($db,17,$campaign,null);
    throw new RuntimeException('Stale update unexpectedly succeeded');
} catch (DomainException $e) {
    verify($e->getCode()===409,'MySQL rejects stale campaign edits');
}
