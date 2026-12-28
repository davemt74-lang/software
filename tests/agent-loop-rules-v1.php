<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') exit(64);
require_once dirname(__DIR__).'/includes/agent-specialist-catalog-v1.php';
require_once dirname(__DIR__).'/includes/agent-loop-rules-v1.php';

$check = static function (bool $valid, string $case): void {
    if (!$valid) throw new RuntimeException($case);
};
$catalog = vp3_specialist_catalog_v1();
$roles = array_keys($catalog);
$check(count($roles) === 28 && !array_diff($roles, array_keys(VP3_LOOP_LINKS_V1))
    && !array_diff(array_keys(VP3_LOOP_LINKS_V1), $roles), 'Incomplete specialist coverage');
$labels = vp3_loop_labels_v1();
$seen = [];
$cases = 0;
$run = static function (string $role, array $facts) use ($labels, $check, &$seen, &$cases): array {
    $decision = vp3_loop_rule_v1($role, $facts);
    $check($decision === vp3_loop_rule_v1($role, $facts), "$role inconsistent decision");
    foreach (['action', 'reason'] as $field) {
        $code = $decision[$field];
        $check(!empty($labels[$code]), "$role missing DDD label for $code");
        $seen[$code] = true;
    }
    $check(is_bool($decision['inspect']) && in_array($decision['interval'], [10,15,30,60], true),
        "$role invalid scheduling result");
    $cases++;
    return $decision;
};

$quiet = ['coverage'=>'ready', 'found'=>4];
$update = ['changed'=>true] + $quiet;
$verified = ['reports'=>1, 'verified_report_changed'=>true];
$links = [];
foreach ($roles as $role) {
    $fresh = $run($role, $update);
    $links[$role] = $fresh['peers'];
    $check($fresh['action'] === 'compare' && $fresh['reason'] === 'changed_source'
        && !$fresh['inspect'] && count($fresh['peers']) === 2, "$role fresh evidence");
    foreach ($fresh['peers'] as $peer) {
        $check(isset($catalog[$peer]) && $peer !== $role && !isset(VP3_LOOP_LINKS_V1[$peer][$role]),
            "$role invalid or reciprocal peer $peer");
        $check(vp3_loop_purpose_v1($role, $peer) !== '', "$role missing peer check purpose");
        $only = $run($role, ['eligible_peers'=>[$peer,'arbitrary','ob1']] + $update);
        $check($only['peers'] === [$peer], "$role peer filter");
    }
    $check(vp3_loop_purpose_v1($role, 'ob1') !== '' && vp3_loop_purpose_v1('ob1', $role) !== ''
        && vp3_loop_purpose_v1($role, 'unknown') === '', "$role coordination purposes");
    foreach ([[], null, ['other']] as $grants) {
        $check(!$run($role, ['eligible_peers'=>$grants] + $update)['peers'], "$role disabled peers");
    }
    foreach (['ready','limited','queue_only'] as $coverage) {
        $d = $run($role, ['coverage'=>$coverage] + $verified);
        $check($d['reason'] === 'new_report' && $d['peers'] === $links[$role],
            "$role missed a verified report with $coverage coverage");
        $repeat = $run($role, ['coverage'=>$coverage,'reports'=>1]);
        $check(!$repeat['peers'], "$role re-offered an old report");
    }
    foreach ([['coverage'=>'unavailable'], ['coverage'=>'unconfigured'], ['coverage'=>'unknown'],
        ['reports'=>0], ['verified_report_changed'=>1], ['eligible_peers'=>[]]] as $invalid) {
        $check(!$run($role, $invalid + $verified + $quiet)['peers'], "$role unverified report routing");
    }
    foreach ([
        [[], 'watch', 'no_change', false],
        [['due'=>true], 'inspect', 'review_due', true],
        [['coverage'=>'unknown'], 'inspect', 'review_due', true],
        [['waiting'=>1], 'advance', 'queued_work', false],
        [['running'=>1], 'monitor', 'active_work', false],
        [['expired'=>1,'waiting'=>3], 'recover', 'expired_work', true],
        [['inbox'=>1], 'compare', 'peer_input', true],
        [['finished'=>true], 'verify', 'step_finished', true],
        [['paused'=>2], 'watch', 'paused_work', false],
        [['reports'=>1], 'compare', 'new_report', false],
        [['changed'=>true,'found'=>0], 'verify', 'cleared_source', false],
        [['changed'=>'false','inbox'=>-3,'due'=>1], 'watch', 'no_change', false],
    ] as [$input, $action, $reason, $inspect]) {
        $d = $run($role, $input + $quiet);
        $check($d['action'] === $action && $d['reason'] === $reason && $d['inspect'] === $inspect
            && !$d['peers'], "$role invalid $reason or spurious handoff");
    }
    foreach (['limited','queue_only','unavailable','unconfigured'] as $coverage) {
        $input = ['coverage'=>$coverage, 'inbox'=>1] + $update;
        $d = $run($role, $input);
        $expected = in_array($coverage, ['limited','queue_only'], true) ? 'partial_source' : 'source_missing';
        $check($d['reason'] === $expected && !$d['inspect'] && !$d['peers'], "$role $coverage retry storm");
        $next = $run($role, ['waiting'=>1,'paused'=>5] + $input);
        $check($next['action'] === 'advance' && !$next['peers'], "$role $coverage blocked independent tasks");
        $retry = $run($role, ['due'=>true] + $input);
        $check($retry['inspect'] === ($coverage !== 'unconfigured') && !$retry['peers'], "$role $coverage retry");
    }
    $single = $run($role, ['waiting'=>1] + $quiet);
    $many = $run($role, ['waiting'=>4,'running'=>2,'paused'=>10] + $quiet);
    $check($many['interval'] < $single['interval'] && $single['interval'] < $run($role, $quiet)['interval'],
        "$role workload did not change cadence");
}

// Check possible routes only. A handoff never propagates without a new native change.
foreach ($roles as $role) {
    $reachable = [$role];
    for ($i = 0; $i < count($reachable); $i++) {
        foreach ($links[$reachable[$i]] as $peer) {
            if (!in_array($peer, $reachable, true)) $reachable[] = $peer;
        }
    }
    $check(!array_diff($roles, $reachable), "$role disconnected from team");
}
foreach ([['inbox'=>1], ['reports'=>3], ['finished'=>true], ['due'=>true], $update, $verified + $quiet] as $input) {
    $d = $run('ob1', $input);
    $check($d['action'] === 'coordinate' && !$d['inspect'] && !$d['peers'], 'OB1 coordination');
}
$check(!$run('ob1', [])['inspect'] && vp3_loop_purpose_v1('unknown', 'ob1') === '', 'OB1 missing scope');
try {
    vp3_loop_rule_v1('unknown', $update);
    throw new RuntimeException('Unknown specialist accepted');
} catch (InvalidArgumentException $expected) {}
$check(!array_diff_key($labels, $seen), 'Untested DDD labels');
printf("PASS 28 specialists + OB1, %d rule cases, %d bounded peer routes\n", $cases, array_sum(array_map('count', $links)));
