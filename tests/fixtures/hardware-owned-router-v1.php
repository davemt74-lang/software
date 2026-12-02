<?php
declare(strict_types=1);
// Opt in only in this disposable browser fixture. Production APIs are unchanged.
define('VP3_HARDWARE_OWNED_BROWSER_FIXTURE',true);
return require __DIR__.'/hardware-store-router-v1.php';
