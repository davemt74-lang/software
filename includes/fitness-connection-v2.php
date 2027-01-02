<?php
declare(strict_types=1);
require_once __DIR__.'/connected-sites-v100.php';
require_once __DIR__.'/fitness-reports-v1.php';

function vp3_fitness_private_v2(array $user): bool
{
    return (int)($user['id']??0)>0 && !empty($user['is_active']) && empty($user['participant_id'])
        && (!function_exists('vp3_participant_scope_v1') || vp3_participant_scope_v1()===null);
}

function vp3_fitness_grant_v2(PDO $db,int $owner,bool $lock=false): ?array
{
    if (!$lock && !schema_metadata_table_exists($db,'user_connected_sites')) return null;
    $stmt=$db->prepare("SELECT id,status,metadata_json FROM user_connected_sites
        WHERE user_id=? AND app_key='fitness' AND client_id='fitness'".($lock?vp3_specialist_management_lock_v1($db):''));
    $stmt->execute([$owner]);
    $row=$stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row || $row['status']!=='active') return null;
    $meta=json_decode((string)($row['metadata_json']??''),true);
    // Identity-only grants issued by the previous companion did not carry metadata.
    $row['linked']=$row['metadata_json']===null || ($meta['fitness_status']??'')==='confirmed';
    return $row;
}

function vp3_fitness_link_v2(PDO $db,array $user): array
{
    if (!vp3_fitness_private_v2($user)) throw new RuntimeException('Open your personal VP3 account.',403);
    $id=(int)$user['id'];
    $grant=vp3_fitness_grant_v2($db,$id);
    $linked=!empty($grant['linked']);
    $data=['linked'=>$linked,'pending'=>$grant!==null&&!$linked,'id'=>(int)($grant['id']??0),
        'enabled'=>false,'active'=>false,'can_enable'=>false,'consent'=>false,'revision'=>'','reason'=>'unavailable'];
    try {
        $state=vp3_specialist_management_state_v1($db,$user);
        if (!$state['ready']) return array_replace($data,['reason'=>'upgrade_required']);
        $item=array_column($state['specialists'],null,'id')['fitness']??null;
        if (!$item) return $data;
        $slots=$state['slots'];
        $full=!$slots['legacy'] && $slots['limit']!==null && $slots['selected']>=$slots['limit'];
        $allowed=$item['available'] && !$full && !$item['enabled'];
        $active=$linked && $item['active'];
        $consent=$active && schema_metadata_table_exists($db,'vp3_fit_consent_v1') && vp3_fit_approval_v1($db,$id)!=='';
        return array_replace($data,['enabled'=>$item['enabled'],'active'=>$active,'can_enable'=>$linked&&$allowed,
            'eligible'=>$allowed,'consent'=>$consent,'revision'=>$state['revision'],
            'reason'=>$item['available']&&!$item['enabled']&&$full?'slots_exceeded':$item['reason']]);
    } catch (Throwable $e) {
        // Identity sign-in must remain usable during a specialist schema upgrade.
        return $data;
    }
}

function vp3_fitness_switch_v2(PDO $db,array $user,bool $enable,string $revision): void
{
    $status=vp3_fitness_link_v2($db,$user);
    if ($status['revision']===''||!hash_equals($status['revision'],$revision)) {
        throw new RuntimeException('Reload Connections before saving.',409);
    }
    if ($enable&&!$status['can_enable']) throw new RuntimeException('Check your connection, plan and available slots.',409);
    if (!$enable&&!$status['enabled']) return;
    $changes=['enabled'=>$enable];
    if ($enable) $changes['activity_mode']='on_request';
    vp3_specialist_management_update_v1($db,$user,'fitness',$revision,$changes);
}

// The OAuth grant is issued before Fitness can verify the local account.
// Only an acknowledged, consumed code for this owner can finish a new link.
// Authorization records the choice to activate, never consent to reports.
function vp3_fitness_confirm_v2(PDO $db,array $user,string $proof): array
{
    if (!vp3_fitness_private_v2($user)||!preg_match('/^[a-f0-9]{64}$/D',$proof)) return ['state'=>'disconnected'];
    $db->beginTransaction();
    try {
        $row=vp3_fitness_grant_v2($db,(int)$user['id'],true);
        $meta=json_decode((string)($row['metadata_json']??''),true)?:[];
        if (!$row || !hash_equals((string)($meta['fitness_proof']??''),$proof)) {
            $db->rollBack();
            return ['state'=>'disconnected'];
        }
        $stmt=$db->prepare('SELECT id FROM user_connected_site_codes WHERE connection_id=? AND code_hash=?
            AND used_at IS NOT NULL AND expires_at>NOW()');
        $stmt->execute([$row['id'],$proof]);
        if (!$stmt->fetchColumn()) {
            $db->rollBack();
            return ['state'=>'disconnected'];
        }
        $revision=$meta['fitness_enable']??'';
        unset($meta['fitness_proof'],$meta['fitness_enable']);
        // Revoke clears metadata but reuses the row id. Repeated sign-in keeps the same announcement.
        if (!$row['linked']) $meta['fitness_feed_link_v1']=bin2hex(random_bytes(12));
        $meta['fitness_status']='confirmed';
        $db->prepare('UPDATE user_connected_sites SET metadata_json=? WHERE id=?')
            ->execute([json_encode($meta,JSON_THROW_ON_ERROR),$row['id']]);
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
    try {
        if ($revision==='') return ['state'=>'linked'];
        vp3_fitness_switch_v2($db,$user,true,$revision);
        return ['state'=>'activated'];
    } catch (Throwable $e) {
        // The link is still valid if eligibility or the settings revision changed.
        return ['state'=>'linked-review'];
    } finally {
        // Confirmation is committed. A busy or unopened Main Feed can catch up in private Chat.
        try {
            require_once __DIR__.'/fitness-main-feed-v1.php';
            $grant=vp3_fitness_grant_v2($db,(int)$user['id']);
            if ($grant) vp3_fitness_feed_sync_v1($db,$user,$grant);
        } catch (Throwable) {
            // Feed availability cannot change the verified sign-in result.
        }
    }
}

// Called only inside the owner's revoke transaction. No additional slot
// can be enabled this way, even for accounts whose package has expired.
function vp3_fitness_release_v2(PDO $db,int $id): void
{
    if (!$db->inTransaction()) throw new LogicException('Expected a revocation transaction.');
    $rollout=vp3_specialist_management_rollout_v1($db);
    if ($rollout===null) return;
    $stmt=$db->prepare('SELECT * FROM users WHERE id=?'.vp3_specialist_management_lock_v1($db));
    $stmt->execute([$id]);
    $user=$stmt->fetch(PDO::FETCH_ASSOC);
    if (!$user) return;
    $record=vp3_specialist_management_record_v1($db,$user,$rollout,true);
    if (empty($record['preferences']['fitness']['enabled'])) return;
    $p=&$record['preferences']['fitness'];
    $p['enabled']=false;
    $p['generation']++;
    $record['revision']=bin2hex(random_bytes(32));
    vp3_specialist_management_write_record_v1($db,$id,$record);
}
