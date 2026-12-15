<?php
declare(strict_types=1);

function ad_workspace_open(string $memberHeaderTitle,array $links):void
{
    ?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?=e($memberHeaderTitle)?> · VP3</title>
    <link rel="stylesheet" href="<?=e(url('/chat.css?v=82'))?>">
    <link rel="stylesheet" href="<?=e(url('/advertising-workspace.css?v=1-shopping'))?>">
</head>
<body>
<div class="chat-app">
    <?php require __DIR__.'/main-sidebar.php'; ?>
    <div class="chat-sidebar-backdrop" id="chatSidebarBackdrop"></div>
    <main class="chat-main advertising-main" aria-labelledby="advertising-title">
        <?php require __DIR__.'/member-header.php'; ?>
        <div class="advertising-scroll">
            <div class="advertising-workspace">
                <h1 id="advertising-title"><?=e($memberHeaderTitle)?></h1>
                <nav class="advertising-links" aria-label="Related pages">
                    <?php foreach($links as $label=>$path): ?>
                    <a href="<?=e(url($path))?>"><?=e($label)?></a>
                    <?php endforeach; ?>
                </nav>
    <?php
}

function ad_workspace_close():void
{
    ?>
            </div>
        </div>
    </main>
</div>
</body>
</html>
    <?php
}
