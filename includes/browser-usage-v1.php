<?php
declare(strict_types=1);

/** Private to this owner and authorization. The browser never receives a device selector. */
function vp3_usage_binding_v1(): string
{
    $id = $_SESSION['vp3_web_login'] ?? '';
    $secret = $_SESSION['csrf_token'] ?? '';
    if (!is_string($id) || !preg_match('/^[a-f0-9]{32}$/D', $id) || !is_string($secret) || $secret === '') return '';
    return hash_hmac('sha256', 'usage|'.(int)($_SESSION['user_id'] ?? 0).'|'.$id, $secret);
}

/**
 * Active use is advisory and never extends authorization. Serialize only on the
 * current login, yielding to a restore or logout without locking the owner.
 * The profile lock also fences duplicate and out-of-order batches from one tab.
 */
function vp3_usage_record_v1(PDO $db, int $owner, string $login, string $revision, array $sample, int $now): void
{
    $tab = $sample['tab'] ?? '';
    $seq = filter_var($sample['seq'] ?? null, FILTER_VALIDATE_INT);
    $end = filter_var($sample['at'] ?? null, FILTER_VALIDATE_INT);
    $seconds = filter_var($sample['seconds'] ?? null, FILTER_VALIDATE_INT);
    if (!is_string($tab) || !preg_match('/^[0-9a-f]{24}$/D', $tab)
        || $seq < 1 || $seq > 2147483647 || $seconds === false || $seconds < 0 || $seconds > 30
        || !in_array($sample['active'] ?? '', ['0','1'], true)
        || !in_array($sample['gap'] ?? '', ['0','1'], true)
        || ($seconds === 0 && $sample['active'] === '1')
        || $end < $now - 90 || $end > $now + 5) {
        throw new InvalidArgumentException('Invalid usage interval.', 422);
    }
    $end = min($now, $end);
    $lock = '';
    if ($db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
        // Older engines have a bounded wait via the poll transaction wrapper.
        $version = (string)$db->getAttribute(PDO::ATTR_SERVER_VERSION);
        $maria = stripos($version,'MariaDB') !== false;
        if ($maria && str_starts_with($version,'5.5.5-')) $version = substr($version,6);
        $lock = ' FOR UPDATE';
        if (preg_match('/^\d+\.\d+\.\d+/', $version, $v)
            && version_compare($v[0], $maria ? '10.3.0' : '8.0.1','>=')) $lock .= ' NOWAIT';
    }
    $db->beginTransaction();
    try {
        $q = $db->prepare('SELECT signed_in_at FROM vp3_web_logins_v1
            WHERE id=? AND user_id=? AND password_revision=? AND revoked_at IS NULL AND expires_at>?'
            .$lock);
        $q->execute([$login,$owner,$revision,$now]);
        $signed = $q->fetchColumn();
        if ($signed === false || $end < (int)$signed) throw new DomainException('Sign-in changed.', 403);
        $q = $db->prepare('SELECT first_seq,last_seq,start_at,end_at,is_active FROM vp3_usage_intervals_v1
            WHERE login_id=? AND tab_key=? ORDER BY first_seq DESC LIMIT 1');
        $q->execute([$login,$tab]);
        $previous = $q->fetch(PDO::FETCH_ASSOC);
        $last = (int)($previous['last_seq'] ?? 0);
        $edge = (int)($previous['end_at'] ?? 0);
        if ($seq <= $last || $end < $edge) {
            $db->rollBack();
            throw new DomainException('Superseded usage interval.', 409);
        }
        $start = max((int)$signed, $edge, $end - $seconds);
        $active = (int)$sample['active'];
        $gap = $sample['gap'] === '1' || $seq !== $last + 1
            || (!empty($previous['is_active']) && $start > $edge + 2);
        // A continuous segment uses at most one row per five minutes. Never
        // join across a missing sample, even when both endpoints are fresh.
        if ($previous && !$gap && $edge === $start && $end - (int)$previous['start_at'] <= 300) {
            $q = $db->prepare('UPDATE vp3_usage_intervals_v1 SET end_at=?,last_seq=?,is_active=?
                WHERE login_id=? AND tab_key=? AND first_seq=?');
            $q->execute([$end,$seq,$active,$login,$tab,$previous['first_seq']]);
        } else {
            $q = $db->prepare('INSERT INTO vp3_usage_intervals_v1
                (login_id,tab_key,first_seq,last_seq,start_at,end_at,is_active,has_gap) VALUES (?,?,?,?,?,?,?,?)');
            $q->execute([$login,$tab,$seq,$seq,$start,$end,$active,(int)$gap]);
        }
        if ($end > $start) {
            $q = $db->prepare('UPDATE vp3_web_logins_v1 SET last_active_at=?
                WHERE id=? AND user_id=? AND (last_active_at IS NULL OR last_active_at<?)');
            $q->execute([$end,$login,$owner,$end]);
        }
        $db->commit();
    } catch (Throwable $error) {
        if ($db->inTransaction()) $db->rollBack();
        throw $error;
    }
}

/** Rows ordered by UTC start give a single-pass union at each reporting boundary. */
function vp3_usage_summary_v1(PDO $db, int $owner, string $login, string $revision, DateTimeZone $tz, int $now): array
{
    $day = (new DateTimeImmutable('@'.$now))->setTimezone($tz)->setTime(0,0);
    $from = ['today'=>$day->getTimestamp(), 'week'=>$day->modify('monday this week')->getTimestamp(),
             'month'=>$day->modify('first day of this month')->getTimestamp()];
    $seconds = array_fill_keys(array_keys($from), 0);
    $q = $db->prepare('SELECT id,browser,platform,device,signed_in_at,restored_at,last_seen_at,last_active_at,
         revoked_at,expires_at,password_revision,revoke_reason FROM vp3_web_logins_v1
         WHERE user_id=? AND ((revoked_at IS NULL AND expires_at>=?) OR revoked_at>=?)
         ORDER BY signed_in_at DESC,id');
    $cutoff = $now - 35 * 86400;
    $q->execute([$owner,$cutoff,$cutoff]);
    $profiles = [];
    $history = [];
    $current = false;
    $confirmed = 0;
    while ($row = $q->fetch(PDO::FETCH_ASSOC)) {
        $id = $row['id'];
        $ended = $row['revoked_at'] !== null || (int)$row['expires_at'] <= $now
            || !hash_equals($revision, (string)$row['password_revision']);
        $until = min($now, (int)($row['revoked_at'] ?? PHP_INT_MAX), (int)$row['expires_at']);
        if ($ended && $until < $cutoff) continue;
        $profile = [
            'label'=>implode(' · ', [$row['device'], $row['browser'], $row['platform']]),
            'current'=>!$ended && hash_equals($login, $id), 'signed'=>(int)$row['signed_in_at'],
            'restored'=>(int)$row['restored_at'], 'last'=>max((int)$row['last_seen_at'], (int)$row['last_active_at']),
            'lastActive'=>(int)$row['last_active_at'], 'duration'=>max(0, $until - (int)$row['signed_in_at']),
            'active'=>false, 'usage'=>$seconds,
        ];
        if ($ended) {
            $profile['ended'] = $row['revoked_at'] !== null || (int)$row['expires_at'] <= $now ? $until : null;
            $profile['reason'] = $row['revoked_at'] !== null
                ? ($row['revoke_reason'] === 'logout' ? 'Signed out' : 'Revoked')
                : ((int)$row['expires_at'] <= $now ? 'Expired' : 'Access changed');
            if ($profile['ended'] === null) $profile['duration'] = null;
            $history[$id] = $profile;
        } else {
            $current = $current || $profile['current'];
            // An authorization can outlive the browser's copy of its cookie.
            // Show every grant, but never label an old or unacknowledged
            // profile as confirmed merely because it has not yet expired.
            $profile['state'] = $profile['current'] ? 'current'
                : ($profile['last'] >= $now - 86400 ? 'recent' : 'unconfirmed');
            if ($profile['state'] !== 'unconfirmed') ++$confirmed;
            $profiles[$id] = $profile;
        }
    }
    if (!$current) throw new DomainException('Sign-in changed.', 403);
    $q = $db->prepare('SELECT a.login_id,a.tab_key,a.start_at,a.end_at,a.has_gap,a.is_active,a.last_seq
        FROM vp3_web_logins_v1 l JOIN vp3_usage_intervals_v1 a ON a.login_id=l.id
        WHERE l.user_id=? AND a.end_at>? AND a.start_at<=? ORDER BY a.start_at,a.end_at,a.last_seq LIMIT 50001');
    $q->execute([$owner,min($from),$now]);
    $cursor = 0;
    $perLogin = $recent = [];
    $partial = false;
    $rows = 0;
    while ($sample = $q->fetch(PDO::FETCH_ASSOC)) {
        if (++$rows > 50000) { $partial = true; break; }
        $id = $sample['login_id'];
        $start = (int)$sample['start_at'];
        $end = min((int)$sample['end_at'], $now);
        $partial = $partial || (bool)$sample['has_gap'];
        if (isset($profiles[$id]) && $end >= $now - 90) $recent[$id][$sample['tab_key']] = (bool)$sample['is_active'];
        if (isset($profiles[$id])) $profile = &$profiles[$id];
        elseif (isset($history[$id])) $profile = &$history[$id];
        else continue;
        foreach ($from as $period => $floor) {
            $seconds[$period] += max(0, $end - max($start, $floor, $cursor));
            $profile['usage'][$period] += max(0, $end - max($start, $floor, $perLogin[$id] ?? 0));
        }
        unset($profile);
        $perLogin[$id] = max($perLogin[$id] ?? 0, $end);
        $cursor = max($cursor, $end);
    }
    $active = 0;
    foreach ($recent as $id => $tabs) {
        if (in_array(true, $tabs, true)) { $profiles[$id]['active'] = true; ++$active; }
    }
    return ['timezone'=>$tz->getName(),'asOf'=>$now,'usage'=>$seconds,'partial'=>$partial,
        'authorized'=>count($profiles),'confirmed'=>$confirmed,'unconfirmed'=>count($profiles)-$confirmed,
        'active'=>$active,'profiles'=>array_values($profiles),'history'=>array_values($history)];
}
