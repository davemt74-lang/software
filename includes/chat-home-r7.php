<?php
declare(strict_types=1);

/** Owner-only, read-only projection of the existing pinned feed. No history writes. */
function vp3_home_feed_r7(PDO $db, int $owner): array
{
    require_once __DIR__.'/main-feed-v1.php';
    require_once __DIR__.'/private-owner-chat-v1.php';
    $feed = vp3_saved_main_feed_v1($db, $owner);
    if ($owner <= 0 || !$feed || $feed['conversation_id'] < 1) {
        throw new RuntimeException('Main Feed is unavailable.');
    }
    $agent = (int)$feed['agent_id'];
    $conversation = (int)$feed['conversation_id'];
    vp3_private_owner_chat_scope_v1($db,['id'=>$owner],$agent,$conversation,false,true);
    // Only simple text with no special source, grants, shared context, actions,
    // attachment metadata or private channel. Leave rich history to Cloud Chat's
    // own scope-aware replay. Do not project live phone content on a disconnected
    // surface that cannot revalidate a phone revocation.
    $excludePhone = '';
    $phoneReferences = [
        'vp3_paired_phone_turns_v1'=>['user_message_id','assistant_message_id'],
        'vp3_phone_chat_turns_v1'=>['user_message_id','assistant_message_id'],
        'vp3_paired_phone_owner_replies_v1'=>['owner_message_id'],
        'vp3_phone_chat_posts_v1'=>['message_id'],
        'vp3_phone_arrival_briefings_v1'=>['assistant_message_id'],
        'vp3_phone_local_approvals_v1'=>['result_message_id'],
        'vp3_trip_pickup_replies_v1'=>['message_id'],
    ];
    foreach ($phoneReferences as $table=>$columns) {
        if (!schema_metadata_table_exists($db, $table)) continue;
        foreach ($columns as $column) {
            $excludePhone .= " AND NOT EXISTS (SELECT 1 FROM $table p WHERE p.$column=m.id)";
        }
    }
    $q = $db->prepare("SELECT m.id,m.role,SUBSTR(m.message,1,6000) AS message FROM chat_messages m
        JOIN chat_conversations c ON c.id=m.conversation_id
        WHERE c.id=? AND c.user_id=? AND COALESCE(c.user_agent_id,0)=?
        AND ((m.role='user' AND m.user_id=c.user_id) OR (m.role='assistant' AND m.user_id IS NULL))
        $excludePhone AND (m.context_json IS NULL OR m.context_json IN ('','{}'))
        ORDER BY m.id DESC LIMIT 12");
    $q->bindValue(1, $conversation, PDO::PARAM_INT);
    $q->bindValue(2, $owner, PDO::PARAM_INT);
    $q->bindValue(3, $agent, PDO::PARAM_INT);
    $q->execute();
    $history = [];
    foreach (array_reverse($q->fetchAll(PDO::FETCH_ASSOC)) as $row) {
        $history[] = [
            'id'=>(string)$row['id'], 'author'=>$row['role']==='user' ? 'owner' : 'agent',
            'text'=>(string)$row['message'],
        ];
    }
    if (vp3_saved_main_feed_v1($db, $owner) !== $feed) throw new RuntimeException('Feed changed.');
    return ['owner'=>(string)$owner,'agent'=>(string)$agent,'thread'=>(string)$conversation,'history'=>$history];
}

/** The private composer has no ordinary Chat, tracking, upload or tool runtime. */
function vp3_home_draft_r7(array $scope, string $returnUrl): never
{
    $nonce=base64_encode(random_bytes(18));
    header("Content-Security-Policy: default-src 'none'; base-uri 'none'; frame-ancestors 'none'; form-action 'none'; connect-src 'none'; script-src 'nonce-$nonce'; style-src 'nonce-$nonce'; img-src data:");
    header('Permissions-Policy: microphone=(), camera=(), display-capture=(), geolocation=(), usb=()');
    header('Cache-Control: private, no-store, max-age=0');
    header('Referrer-Policy: no-referrer');
    header('Cross-Origin-Opener-Policy: same-origin');
    header('Cross-Origin-Resource-Policy: same-origin');
    header('X-Content-Type-Options: nosniff');
    header('X-Robots-Tag: noindex, noarchive');
    header('Content-Type: text/html; charset=utf-8');
    // No draft, attachment or user-controlled HTML in this template. Render
    // reviewed local assets inline to avoid third-party or cached runtimes.
    $script=file_get_contents(__DIR__.'/../chat-home-r7.js');
    $style=file_get_contents(__DIR__.'/../chat-home-r7.css');
    if (!$script || !$style) { http_response_code(503); exit('Private editor unavailable.'); }
    $json=json_encode($scope, JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_INVALID_UTF8_SUBSTITUTE|JSON_THROW_ON_ERROR);
    ?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover">
<title>Private draft · VP3 Main Feed</title>
<link rel="icon" href="data:,">
<style nonce="<?= $nonce ?>"><?= $style ?></style>
</head>
<body>
<main>
<header>
  <div><span class="eyebrow">VP3 / AGENT CHAT</span><h1>Main Feed</h1></div>
  <a id="return" href="<?= htmlspecialchars($returnUrl,ENT_QUOTES,'UTF-8') ?>">Return to Cloud Chat</a>
</header>
<section class="privacy">
  <div><strong>Private draft</strong><span class="tag">This tab only</span></div>
  <p>Saving to HomeServer is unavailable. Your drafts stay in this tab, outside Cloud Chat and agent history.</p>
  <p>Leaving or reloading discards all drafts. Close this tab before signing out elsewhere.</p>
</section>
<div id="thread" role="log" aria-label="Recent plain text from Main Feed and local drafts"></div>
<section class="editor">
  <label for="text">New private draft</label>
  <p id="voice-locked">Voice and camera are off. Add one PNG, JPEG or WebP image up to 8 MB.</p>
  <textarea id="text" aria-describedby="voice-locked" rows="3" maxlength="6000" autocomplete="off" spellcheck="false" autocorrect="off" autocapitalize="off" translate="no" placeholder="Type a private draft" disabled></textarea>
  <div class="tools">
    <label class="attach">Add image<input id="image" type="file" accept="image/png,image/jpeg,image/webp" disabled></label>
    <button id="clear" type="button" disabled>Discard</button>
    <button class="primary" id="hold" type="button" disabled>Hold in tab</button>
  </div>
  <div id="status" role="status">Enable JavaScript to use the private editor.</div>
</section>
</main>
<script type="module" nonce="<?= $nonce ?>">
<?= $script ?>

mountHomeDraft(<?= $json ?>);
// Remove the inline history snapshot after it has been rendered.
document.querySelector('script[nonce]')?.remove();
</script>
</body>
</html>
<?php
    exit;
}
