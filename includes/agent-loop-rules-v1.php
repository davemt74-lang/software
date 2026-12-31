<?php
declare(strict_types=1);

require_once __DIR__.'/agent-specialist-catalog-v1.php';

/**
 * A link requests a fresh check against the recipient's own authorized inputs.
 * It carries no source material and grants no rights to inspect, publish or act.
 * The worker checks both endpoints and deduplicates by source revision.
 */
define('VP3_LOOP_LINKS_V1', array_intersect_key([
    // Workout observations stay between this owner, Fitness and OB1.
    'fitness'=>[],
    'production'=>[
        'video'=>'Check approved takes for a replacement for a missing shot.',
        'planning'=>'Review capture windows for conflicts with the current schedule.',
    ],
    'tasks'=>[
        'planning'=>'Check the next open occurrence against the calendar.',
        'mission'=>'Check whether a milestone still depends on an open task.',
    ],
    'planning'=>[
        'operator'=>'Check outstanding callbacks against confirmed time windows.',
        'location'=>'Recheck travel margins where an approved arrival is available.',
    ],
    'research'=>[
        'annotation'=>'Check cited passages against the current document version.',
        'brainstorm'=>'Reconsider proposals affected by a new or disputed finding.',
    ],
    'brainstorm'=>[
        'mission'=>'Check whether a proposed next step resolves a milestone dependency.',
        'app-suggestions'=>'Compare the proposed workflow with existing app capabilities.',
    ],
    'education'=>[
        'curiosity'=>'Check which learning questions remain unanswered.',
        'tasks'=>'Check for outstanding practice tasks tied to a learning goal.',
    ],
    'curiosity'=>[
        'research'=>'Look for existing sources that could answer an open question.',
        'brainstorm'=>'Consider alternative approaches to a question that remains open.',
    ],
    'profile'=>[
        'operator'=>'Check whether a requested callback remains unanswered.',
        'tasks'=>'Check for open follow-ups from a visitor conversation.',
    ],
    'media'=>[
        'production'=>'Check whether the correct recording is available for a production.',
        'image-generator'=>'Review existing artwork requests associated with a recording.',
    ],
    'gmail'=>[
        'tasks'=>'Check whether the latest reply resolves a follow-up.',
        'planning'=>'Recheck pending meeting requests against confirmed dates.',
    ],
    'github'=>[
        'coding'=>'Check the failing case against the exact repository revision.',
        'development'=>'Check whether a watched issue affects an authorized agent workflow.',
    ],
    'coding'=>[
        'canvas'=>'Check the saved app version for a matching code change.',
        'hardware'=>'Check whether a software change affects a device test.',
    ],
    'app-suggestions'=>[
        'canvas'=>'Look for a saved app that already covers the proposed workflow.',
        'coding'=>'Check existing implementations for a reusable solution.',
    ],
    'transcripts'=>[
        'tasks'=>'Check outstanding commitments against an authorized transcript.',
        'production'=>'Check whether a recorded decision changes a capture requirement.',
    ],
    'video'=>[
        'media'=>'Verify playback availability for a reviewed cut.',
        'transcripts'=>'Check whether transcript timestamps still match a reviewed clip.',
    ],
    'image-generator'=>[
        'marketing'=>'Check campaign assets for an approved image revision.',
        'video'=>'Check whether a cut still depends on an earlier image version.',
    ],
    'annotation'=>[
        'education'=>'Check lesson references for revised or missing passages.',
        'tasks'=>'Check whether an annotated follow-up remains open.',
    ],
    'canvas'=>[
        'commerce'=>'Check whether a saved business app reflects the current order state.',
        'mission'=>'Check whether a required app revision is available for a milestone.',
    ],
    'mission'=>[
        'research'=>'Look for missing evidence behind an open milestone.',
        'planning'=>'Recheck time windows for work that depends on a milestone.',
    ],
    'connected-sites'=>[
        'github'=>'Check watched issues for a matching site ticket.',
        'commerce'=>'Check whether a site issue affects an outstanding order.',
    ],
    'advertising'=>[
        'marketing'=>'Compare active placements with the current campaign period.',
        'image-generator'=>'Review approved creative requests for a placement.',
    ],
    'marketing'=>[
        'profile'=>'Check for changes in visitor engagement during a campaign.',
        'connected-sites'=>'Check for site issues that could affect campaign results.',
    ],
    'hardware'=>[
        'eyes'=>'Check for an authorized observation of a device under test.',
        'production'=>'Review equipment requirements for upcoming captures.',
    ],
    'commerce'=>[
        'advertising'=>'Check whether a promoted product is still available.',
        'app-suggestions'=>'Look for repeat order handling steps an existing app could simplify.',
    ],
    'eyes'=>[
        'annotation'=>'Check for an existing annotation on a shared page.',
        'video'=>'Check for an approved take related to a visual review.',
    ],
    'location'=>[
        'tasks'=>'Check for open tasks tied to an approved arrival.',
        'production'=>'Review whether an arrival affects a capture window.',
    ],
    'operator'=>[
        'transcripts'=>'Check for an authorized transcript of a completed call.',
        'gmail'=>'Check for an outstanding email follow-up to a call.',
    ],
    'development'=>[
        'coding'=>'Check for a reproducible case on the current workflow revision.',
        'connected-sites'=>'Look for a related ticket on an authorized site.',
    ],
], vp3_specialist_catalog_v1()));

function vp3_loop_purpose_v1(string $from, string $to): string
{
    if ($to === 'ob1' && isset(VP3_LOOP_LINKS_V1[$from])) {
        return 'Compare the specialist update with open decisions and unresolved conflicts.';
    }
    if ($from === 'ob1' && isset(VP3_LOOP_LINKS_V1[$to])) {
        return 'Recheck the specialist evidence needed for an open decision.';
    }
    return VP3_LOOP_LINKS_V1[$from][$to] ?? '';
}

function vp3_loop_labels_v1(): array
{
    return [
        'recover'=>'Review interrupted work',
        'verify'=>'Verify the next step',
        'inspect'=>'Check current sources',
        'compare'=>'Compare evidence',
        'coordinate'=>'Review team decisions',
        'advance'=>'Review the next queued task',
        'monitor'=>'Follow work in progress',
        'watch'=>'Watch for changes',
        'blocked'=>'Check source access',
        'expired_work'=>'A work lease expired.',
        'source_missing'=>'The source is unavailable or has not been configured.',
        'partial_source'=>'Only part of the source can be checked.',
        'changed_source'=>'Source evidence changed.',
        'cleared_source'=>'The latest check found no remaining items.',
        'new_report'=>'A specialist report is pending review.',
        'peer_input'=>'Another role requested a fresh check.',
        'step_finished'=>'A work step finished.',
        'queued_work'=>'A task is waiting to advance.',
        'active_work'=>'Work is already in progress.',
        'review_due'=>'A source check is due.',
        'paused_work'=>'Remaining tasks are paused.',
        'no_change'=>'No new evidence or pending work.',
    ];
}

/**
 * Select one next action for DDD and a delay for the next local evaluation.
 * Inspect is an independent request for a native read, subject to the worker's
 * scope, leases and backoff. A missing source cannot stall unrelated work.
 */
function vp3_loop_rule_v1(string $role, array $facts): array
{
    $ob1 = $role === 'ob1';
    if (!$ob1 && !isset(VP3_LOOP_LINKS_V1[$role])) {
        throw new InvalidArgumentException('Unknown loop role.');
    }
    $count = static fn(string $key): int => is_int($facts[$key] ?? null) ? max(0, $facts[$key]) : 0;
    $waiting = $count('waiting');
    $running = $count('running');
    $expired = $count('expired');
    $inbox = $count('inbox');
    $reports = $count('reports');
    $found = $count('found');
    $coverage = $facts['coverage'] ?? 'unknown';
    $ready = $coverage === 'ready';
    $changed = $ready && ($facts['changed'] ?? false) === true;
    // A large inbox may always yield a partial scan. A separately verified
    // report can still warrant a check. Only the worker compares live report
    // revisions within the current grant. Counts alone never establish novelty.
    $newReport = $reports > 0 && ($facts['verified_report_changed'] ?? false) === true
        && in_array($coverage, ['ready', 'limited', 'queue_only'], true);
    $finished = ($facts['finished'] ?? false) === true;
    $due = ($facts['due'] ?? false) === true;
    $inspect = !$ob1 && $coverage !== 'unconfigured' && (
        $due || $coverage === 'unknown' || ($ready && ($inbox || $expired || $finished))
    );

    // A clock tick, a task completion or a peer request alone can never echo
    // back onto the graph. Neither can an empty or partial read by itself.
    $peers = [];
    if (!$ob1 && ($newReport || ($changed && $found > 0))) {
        $peers = array_keys(VP3_LOOP_LINKS_V1[$role]);
        if (array_key_exists('eligible_peers', $facts)) {
            $eligible = is_array($facts['eligible_peers']) ? $facts['eligible_peers'] : [];
            $peers = array_values(array_filter($peers, static fn($id) => in_array($id, $eligible, true)));
        }
    }

    $compare = $ob1 ? 'coordinate' : 'compare';
    $busy = $waiting + $running + $reports + $inbox > 1;
    [$action, $reason, $interval] = match (true) {
        $expired > 0 => ['recover', 'expired_work', 10],
        $newReport => [$compare, 'new_report', 10],
        $changed && $found > 0 => [$compare, 'changed_source', 10],
        $changed => ['verify', 'cleared_source', 15],
        $reports > 0 => [$compare, 'new_report', $busy ? 10 : 15],
        $inbox > 0 && ($ob1 || $inspect) => [$compare, 'peer_input', $busy ? 10 : 15],
        $finished => [$ob1 ? 'coordinate' : 'verify', 'step_finished', 10],
        $waiting > 0 => ['advance', 'queued_work', $busy ? 10 : 15],
        $running > 0 => ['monitor', 'active_work', $busy ? 10 : 15],
        $ob1 && $due => ['coordinate', 'review_due', 15],
        $inspect => ['inspect', 'review_due', 15],
        !$ob1 && in_array($coverage, ['limited','queue_only'], true) => ['verify', 'partial_source', 30],
        !$ob1 && !$ready => ['blocked', 'source_missing', 60],
        $count('paused') > 0 => ['watch', 'paused_work', 30],
        default => ['watch', 'no_change', 60],
    };
    return compact('action', 'reason', 'interval', 'inspect', 'peers');
}
