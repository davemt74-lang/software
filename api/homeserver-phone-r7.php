<?php
declare(strict_types=1);

define('VP3_SPECIALIST_USAGE_READ_ONLY', true);
require_once dirname(__DIR__).'/includes/phone-diagnostics-bootstrap-r7.php';
require_once dirname(__DIR__).'/includes/phone-signal-r7.php';
phone_signal_request_r7(false);
