<?php
declare(strict_types=1);

/** Only member workspaces with a corresponding private finding report. */
function vp3_agent_page_specialist_v1(string $page): ?string
{
    return match ($page) {
        'media-library.php', 'music-library.php', 'music-workspace.php' => 'media',
        'calendar.php', 'calendar-event.php', 'scheduling.php', 'scheduling-type.php' => 'planning',
        'canvases.php' => 'canvas',
        'artist-listening.php', 'transcriptions.php' => 'transcripts',
        default => null,
    };
}
