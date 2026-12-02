<?php
declare(strict_types=1);

/** One saved browser-calling choice per owner. An assigned number inherits On. */
function vp3_phone_browser_settings_ready_v1(PDO $pdo): bool
{
    try{$pdo->query('SELECT owner_user_id,enabled,revision FROM phone_browser_account_settings_v1 WHERE 1=0');return true;}
    catch(PDOException){return false;}
}
function vp3_phone_browser_settings_install_v1(PDO $pdo): void
{
    if($pdo->inTransaction())throw new RuntimeException('Install browser calling settings outside a transaction.');
    $suffix=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci':'';
    $pdo->exec('CREATE TABLE IF NOT EXISTS phone_browser_account_settings_v1(owner_user_id BIGINT PRIMARY KEY,enabled SMALLINT NOT NULL DEFAULT 1,revision BIGINT NOT NULL DEFAULT 1)'.$suffix);
}
function vp3_phone_browser_settings_v1(PDO $pdo,int $owner): array
{
    $out=['owner_user_id'=>$owner,'available'=>false,'enabled'=>false,'revision'=>0];
    if($owner<1||!vp3_phone_browser_settings_ready_v1($pdo))return $out;
    $lock=$pdo->inTransaction()&&$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':'';
    $q=$pdo->prepare('SELECT enabled,revision FROM phone_browser_account_settings_v1 WHERE owner_user_id=?'.$lock);$q->execute([$owner]);$row=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();
    return ['owner_user_id'=>$owner,'available'=>true,'enabled'=>$row?(bool)$row['enabled']:true,'revision'=>(int)($row['revision']??0)];
}
/** Caller holds owner authorization. Serializing on users also handles an absent preference row. */
function vp3_phone_browser_settings_write_v1(PDO $pdo,int $owner,bool $enabled,?int $expected=null): array
{
    if(!vp3_phone_browser_settings_ready_v1($pdo))vp3_phone_workspace_error_v1('phone_upgrade_required',503,'Run Database Upgrade to save browser calling.');
    return vp3_phone_workspace_atomic_v1($pdo,function()use($pdo,$owner,$enabled,$expected){
        if($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite')$pdo->prepare('UPDATE users SET id=id WHERE id=?')->execute([$owner]);
        $q=$pdo->prepare('SELECT id FROM users WHERE id=?'.vp3_phone_workspace_lock_v1($pdo));$q->execute([$owner]);$found=$q->fetchColumn();$q->closeCursor();
        if(!$found)vp3_phone_workspace_error_v1('phone_account_changed',403,'Your account changed. Reload Phone.');
        $saved=vp3_phone_browser_settings_v1($pdo,$owner);
        if($expected!==null&&$expected!==$saved['revision'])vp3_phone_workspace_error_v1('phone_calling_changed',409,'Browser calling changed in another tab. Reload its saved setting.');
        if($expected===null&&$saved['enabled']===$enabled)return $saved;
        $revision=$saved['revision']+1;
        if($saved['revision']===0)$pdo->prepare('INSERT INTO phone_browser_account_settings_v1(owner_user_id,enabled,revision) VALUES(?,?,?)')->execute([$owner,$enabled?1:0,$revision]);
        else $pdo->prepare('UPDATE phone_browser_account_settings_v1 SET enabled=?,revision=? WHERE owner_user_id=?')->execute([$enabled?1:0,$revision,$owner]);
        if(!$enabled){
            $pdo->prepare('DELETE FROM phone_browser_presence_v1 WHERE owner_user_id=?')->execute([$owner]);
            $pdo->prepare("UPDATE phone_browser_calls_v1 SET state='canceled',ended_epoch=?,updated_epoch=? WHERE owner_user_id=? AND transport_kind='browser' AND state='prepared' AND intent_consumed_epoch=0 AND provider_call_sid IS NULL")->execute([time(),time(),$owner]);
            require_once __DIR__.'/profile-browser-phone-schema-v1.php';
            if(vp3_profile_browser_phone_ready_v1($pdo)){
                require_once __DIR__.'/profile-browser-phone-v1.php';
                $pending=$pdo->prepare("SELECT * FROM profile_browser_phone_calls_v1 WHERE owner_user_id=? AND state='prepared' AND provider_call_sid IS NULL".vp3_phone_workspace_lock_v1($pdo));
                $pending->execute([$owner]);$calls=$pending->fetchAll(PDO::FETCH_ASSOC);$pending->closeCursor();
                foreach($calls as $call)vp3_profile_browser_phone_settle_v1($pdo,$call,'canceled');
            }
        }
        return ['owner_user_id'=>$owner,'available'=>true,'enabled'=>$enabled,'revision'=>$revision];
    });
}
function vp3_phone_browser_settings_save_v1(PDO $pdo,array $user,array $input): array
{
    $user=vp3_phone_workspace_live_user_v1($pdo,$user);
    if(!vp3_phone_workspace_available_v1($pdo,$user))vp3_phone_workspace_error_v1('phone_assignment_required',403,'An assigned phone number is required.');
    if(array_diff(array_keys($input),['action','csrf_token','agent_id','conversation_id','enabled','revision'])||!is_bool($input['enabled']??null)||!is_int($input['revision']??null)||$input['revision']<0||$input['revision']>=9007199254740991)
        vp3_phone_workspace_error_v1('invalid_phone_request',422,'Choose a valid browser calling setting.');
    return vp3_phone_browser_settings_write_v1($pdo,(int)$user['id'],$input['enabled'],$input['revision']);
}
