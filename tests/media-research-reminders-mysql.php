<?php
declare(strict_types=1);
// Separate invocation means a fresh disposable native database for reminders.
$GLOBALS['mediaResearchMysqlReminderSuite']=true;
require __DIR__.'/media-research-mysql.php';
