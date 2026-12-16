<?php
declare(strict_types=1);
?>
<link rel="stylesheet" href="<?= e(url('/assets/css/music-folder-v1.css?v='.filemtime(__DIR__.'/../assets/css/music-folder-v1.css'))) ?>">
<dialog id="musicFolder" aria-labelledby="musicFolderTitle" data-workspace="<?= $workspaceId ?>" data-owner="<?= (int)$user['id'] ?>"
    data-csrf="<?= e(csrf_token()) ?>" data-api="<?= e(url('/api/music-folder-v1.php')) ?>">
    <div class="mf-head">
        <div><small>Music Library · <?= e((string)$workspace['workspace_name']) ?></small>
            <h2 id="musicFolderTitle">Map folder on computer</h2></div>
        <form method="dialog"><button class="ml-btn" aria-label="Close">×</button></form>
    </div>
    <p role="status" aria-live="polite">Checking this workspace…</p>
    <div data-setup hidden>
        <p>Automatically add new MP3, WAV, M4A and OGG files as drafts in <strong><?= e((string)$workspace['workspace_name']) ?></strong>.
        Review each song in your private Main Feed before publishing.</p>
        <ol>
            <li><a download="VP3-Music-Folder.ps1" href="<?= e(url('/assets/music/VP3-Music-Folder.ps1')) ?>">Download Windows setup</a> on the computer with your music.</li>
            <li>Right-click the downloaded file and choose <strong>Run with PowerShell</strong>. On Windows 11, look under Show more options.</li>
            <li>Paste a one-time code when prompted. Choose one folder and confirm the destination. Existing files are skipped unless you include them during setup.</li>
        </ol>
        <button type="button" class="ml-btn primary" data-action="connect">Create connection code</button>
        <div data-pair hidden>
            <label>Private code · expires in 10 minutes<input type="text" autocomplete="off" spellcheck="false" readonly></label>
            <button class="ml-btn" type="button" data-copy>Copy code</button>
        </div>
    </div>
    <div data-active hidden>
        <p data-summary></p>
        <button class="ml-btn" type="button" data-action="pause">Pause uploads</button>
    </div>
    <p class="mf-note">Windows checks this folder every minute while you’re signed in and the computer is awake. You can close VP3. Subfolders are skipped. Original files stay on your computer.</p>
    <div class="mf-footer">
        <button class="ml-btn" type="button" data-action="status">Refresh status</button>
        <button class="ml-btn" type="button" data-action="disconnect" hidden>Disconnect</button>
    </div>
</dialog>
<script src="<?= e(url('/assets/js/music-folder-v1.js?v='.filemtime(__DIR__.'/../assets/js/music-folder-v1.js'))) ?>" defer></script>
