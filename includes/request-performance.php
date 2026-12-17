<?php
declare(strict_types=1);

/** Binary reads retain all account/resource gates but do not trigger unrelated maintenance. */
function request_performance_media_read(): bool
{
    return in_array($_SERVER['REQUEST_METHOD'] ?? '', ['GET','HEAD'], true)
        && in_array(basename((string)($_SERVER['SCRIPT_FILENAME'] ?? '')), [
            'media.php','stem-media-v34.php','artist-track-audio.php','artist-music-image.php',
        ], true);
}

/** History reads must not run unrelated queues or reconciliation before returning saved messages. */
function request_performance_chat_history_read(): bool
{
    static $read = null;
    if ($read !== null) return $read;
    $read = false;
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') return false;
    $script = realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? ''));
    if (!in_array($script, [STONEFELLOW_ROOT.'/api/chat.php', STONEFELLOW_ROOT.'/api/chat-v236.php'], true)) return false;
    // Match the controllers' JSON/form action parsing. This affects optional
    // maintenance only; authentication, subscription and permission gates still run.
    $raw = (string)file_get_contents('php://input', false, null, 0, 65537);
    if (strlen($raw) > 65536) return false;
    $input = json_decode($raw, true);
    if (!is_array($input)) $input = $_POST;
    return $read = in_array($input['action'] ?? 'send', ['list','load','messages_after'], true);
}

function request_performance_interactive_agent_request(): bool
{
    $script = realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? ''));
    return match ($_SERVER['REQUEST_METHOD'] ?? '') {
        'POST' => in_array($script, [STONEFELLOW_ROOT.'/api/chat-email-v1.php', STONEFELLOW_ROOT.'/api/chat-image-studio-v1.php'], true),
        'GET' => in_array($script, [STONEFELLOW_ROOT.'/chat.php', STONEFELLOW_ROOT.'/api/agent-chat-read-v1.php', STONEFELLOW_ROOT.'/api/agent-top-of-mind-v1.php', STONEFELLOW_ROOT.'/api/agent-activity-hub-v1.php'], true),
        default => false,
    };
}

/** Saved Phone tabs must not wait on unrelated request-driven queues. */
function request_performance_phone_state_read(): bool
{
    return ($_SERVER['REQUEST_METHOD'] ?? '') === 'GET'
        && realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === STONEFELLOW_ROOT.'/api/phone-workspace-v1.php'
        && ($_GET['action'] ?? 'state') === 'state';
}

/** Appointment delivery can wait on mail transport. Run request-driven maintenance only on its own surfaces. */
function request_performance_appointment_housekeeping(): bool
{
    $script = realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? ''));
    if ($script === STONEFELLOW_ROOT.'/api/agent-workflow-runs-v1400.php') {
        return ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';
    }
    return in_array($script, [
        STONEFELLOW_ROOT.'/appointment-lifecycle.php', STONEFELLOW_ROOT.'/public-booking.php',
        STONEFELLOW_ROOT.'/team-book.php', STONEFELLOW_ROOT.'/calendar.php',
        STONEFELLOW_ROOT.'/calendar-event.php', STONEFELLOW_ROOT.'/agent-workflows.php',
    ], true);
}

function request_performance_finish_response(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
    if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
}
