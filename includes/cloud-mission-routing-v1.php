<?php
declare(strict_types=1);

// Shared by the Automatic composer and task.route. Keep this expression
// compatible with PCRE and browser RegExp (ASCII command boundaries).
const VP3_CLOUD_MISSION_COMMAND_V1='\\b(?:start|prepare|run|create)\\s+(?:(?:a|the)\\s+)?(?:cloud\\s+)?mission\\b';
