<?php
declare(strict_types=1);

require_once __DIR__.'/agent-annotation-workspace-v1.php';
require_once __DIR__.'/client-release-intelligence-v100.php';

/** Counts only. No device names, identifiers, browsing history or release changes. */
function vp3_annotation_companion_v1(PDO $pdo, int $owner): ?array
{
    if (!table_exists('extension_devices_v2000')) return null;
    $latest = client_release_browser_latest_v100()['version'] ?? '';
    $known = client_release_version_valid_v100($latest);
    $summary = ['active'=>0, 'stable'=>$known ? $latest : null, 'current'=>0,
        'ahead'=>0, 'update_available'=>0, 'unknown'=>0];
    $query = $pdo->prepare("SELECT extension_version, COUNT(*) AS n FROM extension_devices_v2000
        WHERE user_id=? AND device_status='active' AND revoked_at IS NULL GROUP BY extension_version");
    $query->execute([$owner]);
    foreach ($query as $row) {
        $state = $known ? client_release_version_state_v100((string)$row['extension_version'], $latest) : 'unknown';
        $summary['active'] += (int)$row['n'];
        $summary[$state] += (int)$row['n'];
    }
    return $summary;
}

/** Match a delivered owner message, a native saved Gmail card, or a completed page reading. */
function vp3_annotation_inventory_verified_v1(PDO $pdo, array $scope, string $kind, array $row): bool
{
    if ($kind === 'note') {
        $context = json_decode((string)$row['context_json'], true, 32, JSON_THROW_ON_ERROR);
        return !empty($row['public_id']) && ($context['browser_capture']['id'] ?? null) === $row['public_id'];
    }
    if (!preg_match('/\A[a-f0-9]{32}\z/D', (string)$row['id'])) return false;
    if ($kind === 'email') {
        require_once __DIR__.'/agent-connection-email-chat-v1.php';
        require_once __DIR__.'/gmail-email-capture-v1.php';
        gmail_email_capture_reply_owner_surface_v1();
        // Native read-only resolution checks the current grant, source hash and linked reading.
        $saved = gmail_email_capture_chat_resolve_v1($pdo, $scope['user'], $scope['agent_id'], $scope['conversation_id'],
            $row['id'], null, false, null, false, false, true);
        return ($saved['card']['available'] ?? false) === true;
    }
    $source = json_decode(ai_decrypt_secret($row['source_enc']), true, 32, JSON_THROW_ON_ERROR);
    $result = json_decode(ai_decrypt_secret($row['result_enc']), true, 32, JSON_THROW_ON_ERROR);
    return is_string($source['text'] ?? null) && in_array($source['mode'] ?? null, ['text','photo'], true)
        && is_string($result['summary'] ?? null) && trim($result['summary']) !== '';
}

/** Only on explicit request. Bound decryption and native grant checks independently per source.
 * An inaccessible row or truncated scan cannot establish an exact total, even when no rows verified.
 */
function vp3_annotation_inventory_v1(PDO $pdo, array $scope): array
{
    $scope = vp3_annotation_scope_v1($pdo, $scope);
    $unavailable = ['count'=>null, 'verified'=>0, 'first_at'=>null];
    $sources = [];
    foreach (vp3_annotation_sources_v1($scope) as $kind=>[$table, , $where, $time, $id, , $args]) {
        $sources[$kind] = $unavailable;
        try {
            if (!table_exists($table)) continue;
            if ($kind === 'note') {
                if (!table_exists('browser_shares_v2010') || !table_exists('chat_messages')) continue;
                $sql = "SELECT d.id, d.created_at, s.public_id, m.context_json FROM browser_capture_deliveries_r4 d
                    JOIN browser_shares_v2010 s ON s.id=d.browser_share_id AND s.sender_user_id=d.owner_user_id AND s.deleted_at IS NULL
                    JOIN chat_messages m ON m.id=d.chat_message_id AND m.conversation_id=d.conversation_id
                        AND m.user_id=d.owner_user_id AND m.role='user'";
            } elseif ($kind === 'email') {
                $sql = 'SELECT c.id, c.created_epoch FROM agent_gmail_captures_v1 c';
                $where .= " AND c.state IN ('ready','saved')";
            } else {
                $sql = 'SELECT c.id, c.created_epoch, c.source_enc, c.result_enc FROM browser_page_captures_v1 c';
                $where .= " AND c.state='ready'";
            }
            $limit = $kind === 'email' ? 8 : 32;
            $query = $pdo->prepare("$sql WHERE $where ORDER BY $time, $id LIMIT ".($limit + 1));
            $query->execute($args);
            $rows = $query->fetchAll(PDO::FETCH_ASSOC);
            $complete = count($rows) <= $limit;
            $verified = 0;
            $first = null;
            foreach (array_slice($rows, 0, $limit) as $row) {
                try {
                    if ($kind === 'note') {
                        $date = (string)$row['created_at'];
                        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $date, new DateTimeZone('UTC'));
                        $at = $parsed && $parsed->format('Y-m-d H:i:s') === $date ? $parsed->getTimestamp() : 0;
                    } else {
                        $epoch = filter_var($row['created_epoch'], FILTER_VALIDATE_INT) ?: 0;
                        $at = $kind === 'email' ? intdiv($epoch, 1000000) : $epoch;
                    }
                    if ($at < 1 || $at > time() || !vp3_annotation_inventory_verified_v1($pdo, $scope, $kind, $row)) {
                        $complete = false;
                        continue;
                    }
                    $first ??= gmdate('c', $at);
                    $verified++;
                } catch (PDOException $error) {
                    throw $error;
                } catch (Throwable) {
                    $complete = false;
                }
            }
            $sources[$kind] = ['count'=>$complete ? $verified : null, 'verified'=>$verified, 'first_at'=>$first];
        } catch (Throwable) {
            // Each source may be on a different storage version. Keep the others usable.
        }
    }
    try { $companion = vp3_annotation_companion_v1($pdo, (int)$scope['user']['id']); }
    catch (Throwable) { $companion = null; }
    vp3_annotation_scope_v1($pdo, $scope);
    return ['sources'=>$sources, 'browser_companion'=>$companion];
}
