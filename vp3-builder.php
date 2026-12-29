<?php
declare(strict_types=1);
require __DIR__.'/includes/bootstrap.php';
require_once __DIR__.'/includes/vp3-builder-host.php';
require_login();
vp3b_page(vp3b_music_context(false));
