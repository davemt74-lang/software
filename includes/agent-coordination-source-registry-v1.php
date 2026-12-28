<?php
declare(strict_types=1);

require_once __DIR__.'/agent-specialist-starters-v1.php';

/**
 * Declare the specialist owning each source family, its native reference format,
 * and whether it participates in discovery or only exact saved-source reads.
 * Adapters keep ownership of data access and return the shared items/coverage result.
 */
function vp3_coordination_source_registry_v1(): array
{
    static $registry = null;
    return $registry ??= [
        'annotation'=>['specialist'=>'annotation','sweep'=>'always','native_ref'=>'(?:(?:browser|email):[a-f0-9]{32}|note:[1-9][0-9]{0,18})',
            'read'=>static function(PDO $pdo,array $scope,array $binding,?array $refs):array{require_once __DIR__.'/agent-annotation-workspace-v1.php';return vp3_coordination_annotation_sources_v1($pdo,$scope,$refs);}],
        'github'=>['specialist'=>'github','sweep'=>'always','native_ref'=>'[a-f0-9]{64}',
            'read'=>static function(PDO $pdo,array $scope,array $binding,?array $refs,DateTimeImmutable $now):array{require_once __DIR__.'/agent-github-specialist-v1.php';return vp3_coordination_github_sources_v1($pdo,$scope,$refs,$now);}],
        'gmail'=>[
            'specialist'=>'gmail',
            'sweep'=>'always',
            'native_ref'=>'[a-f0-9]{64}',
            'read'=>static fn(PDO $pdo, array $scope, array $binding, ?array $refs): array =>
                vp3_coordination_gmail_sources_v1($pdo,$scope,$binding,$refs),
        ],
        'office'=>[
            'specialist'=>'tasks',
            'sweep'=>'always',
            'native_ref'=>'(?:task|task-list|reminder):[1-9][0-9]{0,17}',
            'read'=>static fn(PDO $pdo, array $scope, array $binding, ?array $refs, DateTimeImmutable $now,
                ?int $officeBefore): array => vp3_coordination_office_sources_v1($pdo,$scope,$binding,$refs,$now,$officeBefore),
        ],
        'planning'=>[
            'specialist'=>'planning',
            'sweep'=>'always',
            'native_ref'=>'(?:calendar:event:[1-9][0-9]{0,17}(?:@[0-9]{8}T[0-9]{6}Z)?|scheduling:booking:[1-9][0-9]{0,17}|readiness:start)',
            'read'=>static fn(PDO $pdo, array $scope, array $binding, ?array $refs, DateTimeImmutable $now): array =>
                vp3_coordination_planning_sources_v1($pdo,$scope,$refs,$now,($binding['enabled']??false)===true),
        ],
        'media'=>[
            'specialist'=>'media',
            'sweep'=>'always',
            'native_ref'=>'(?:(?:resume|track|youtube|research|listen|studio):[1-9][0-9]{0,15}|youtube-play:[A-Za-z0-9_-]{11}|stoneward:[a-f0-9]{32}:(?:resume-)?[a-f0-9]{64})',
            'read'=>static fn(PDO $pdo, array $scope, array $binding, ?array $refs, DateTimeImmutable $now): array =>
                vp3_coordination_media_sources_v1($pdo,$scope,$binding,$refs,$now),
        ],
        'canvas'=>[
            'specialist'=>'canvas',
            'sweep'=>'always',
            'native_ref'=>'[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}:[a-f0-9]{64}',
            'read'=>static fn(PDO $pdo, array $scope, array $binding, ?array $refs, DateTimeImmutable $now): array =>
                vp3_coordination_read_canvas_sources_v1($pdo,$scope,$refs,$now),
        ],
        'connected-sites'=>[
            'specialist'=>'connected-sites',
            'sweep'=>'always',
            'native_ref'=>'[a-f0-9]{64}',
            'read'=>static function(PDO $pdo,array $scope,array $binding,?array $refs,DateTimeImmutable $now): array {
                if(!table_exists('vp3_gelato_connections_v1')&&!table_exists('music_provider_ops_v1'))return ['items'=>[],'coverage'=>'unconfigured'];
                require_once __DIR__.'/connected-sites-reports-v1.php';
                return vp3_coordination_connected_sites_sources_v1($pdo,$scope,$refs,$now);
            },
        ],
        'transcript'=>[
            'specialist'=>'transcripts',
            'sweep'=>'always',
            'native_ref'=>'[1-9][0-9]{0,17}',
            'read'=>static function(PDO $pdo,array $scope,array $binding,?array $refs,DateTimeImmutable $now): array {
                require_once __DIR__.'/agent-coordination-transcripts-v1.php';
                return vp3_coordination_transcripts_sources_v1($pdo,$scope,$binding,$refs,$now);
            },
        ],
        'profile'=>[
            'specialist'=>'profile',
            'sweep'=>'always',
            'native_ref'=>'(?:(?:conversation|event|call|followup|reply):[1-9][0-9]{0,17}|analytics:v1:(?:1|7|30):[1-9][0-9]{8,9}:[esu]:[A-Za-z0-9_-]{2,100}|ft:v1:[a-f0-9]{32}:(?:1|7|30):[1-9][0-9]{8,9}:[esu]:[A-Za-z0-9_-]{2,100})',
            'read'=>static function(PDO $pdo,array $scope,array $binding,?array $refs,DateTimeImmutable $now): array {
                require_once __DIR__.'/agent-coordination-profile-v1.php';
                return vp3_coordination_profile_sources_v1($pdo,$scope,$binding,$refs,$now);
            },
        ],
        'operator'=>[
            'specialist'=>'operator',
            'sweep'=>'enabled',
            'native_ref'=>'followup:[a-f0-9]{32}',
            'read'=>static function(PDO $pdo,array $scope,array $binding,?array $refs,DateTimeImmutable $now): array {
                require_once __DIR__.'/schema-metadata.php';
                if(!has_permission('artist_listening.access',$scope['user'])
                    ||!schema_metadata_table_exists($pdo,'phone_recording_jobs_v1')) return ['items'=>[],'coverage'=>'unconfigured'];
                require_once __DIR__.'/agent-operator-followups-v1.php';
                return vp3_coordination_operator_sources_v1($pdo,$scope,$refs,$now);
            },
        ],
        'marketing'=>[
            'specialist'=>'marketing',
            'sweep'=>'enabled',
            'native_ref'=>'(?:campaign-(?:optimization|readiness|outcome|performance|work|brief):[1-9][0-9]{0,17}|product-plan:[1-9][0-9]{0,15}|ft:v1:[a-f0-9]{32}:(?:1|7|30):[1-9][0-9]{8,9}:[esu]:[A-Za-z0-9_-]{2,100})',
            'read'=>static function(PDO $pdo,array $scope,array $binding,?array $refs,DateTimeImmutable $now): array {
                require_once __DIR__.'/agent-coordination-marketing-v1.php';
                return vp3_coordination_marketing_sources_v1($pdo,$scope,$refs,$now);
            },
        ],
        'curiosity'=>[
            'specialist'=>'curiosity',
            'sweep'=>'enabled',
            'native_ref'=>'[a-f0-9]{32}:[a-f0-9]{32}',
            'read'=>static fn(PDO $pdo, array $scope, array $binding, ?array $refs, DateTimeImmutable $now): array =>
                vp3_coordination_curiosity_sources_v1($pdo,$scope,$refs,$now),
        ],
        'casual'=>[
            'specialist'=>'casual',
            'sweep'=>'never',
            'native_ref'=>'(?:media|music|youtube|youtube_history|email|today|resume|'
                .implode('|',array_map('preg_quote',array_keys(VP3_SPECIALIST_STARTERS_V1))).')',
            'read'=>static fn(PDO $pdo, array $scope, array $binding, array $refs, DateTimeImmutable $now,
                ?int $officeBefore, bool $usePostedCasual): array =>
                vp3_coordination_casual_sources_v1($pdo,$scope,$binding,$refs,$now,$usePostedCasual),
        ],
    ];
}

function vp3_coordination_source_ref_valid_v1(string $ref): bool
{
    [$family,$native] = array_pad(explode(':',$ref,2),2,'');
    $pattern = vp3_coordination_source_registry_v1()[$family]['native_ref'] ?? null;
    if($pattern === null || preg_match('/\A(?:'.$pattern.')\z/D',$native) !== 1)return false;
    if($family==='profile'){
        require_once __DIR__.'/agent-profile-specialist-v1.php';
        return vp3_profile_specialist_ref_kind_v1($ref)!==null;
    }
    if($family==='marketing'&&!str_starts_with($native,'campaign-')){
        require_once __DIR__.'/agent-product-marketing-summary-v1.php';
        return vp3_product_marketing_ref_kind_v1($ref)!==null;
    }
    return true;
}

/** A source reader is not an assignment or an executor. Office and Transcript are
 * native namespaces. Casual Check-in is a separate, exact-read-only route.
 */
function vp3_coordination_source_owner_v4(string $ref):?string
{
    $family=explode(':',$ref,2)[0];
    return vp3_coordination_source_registry_v1()[$family]['specialist']??null;
}

function vp3_coordination_verified_source_v4(string $family,array $result):array
{
    $role=vp3_coordination_source_registry_v1()[$family]['specialist']??null;
    if(!$role||!is_array($result['items']??null)||!in_array($result['coverage']??null,['ready','limited','unavailable','unconfigured'],true))
        throw new InvalidArgumentException('Missing source evidence.');
    foreach($result['items'] as $ref=>$item){
        if(!is_string($ref)||!str_starts_with($ref,$family.':')||!vp3_coordination_source_ref_valid_v1($ref)
            ||!is_array($item)||($item['ref']??null)!==$ref||($item['specialist']??null)!==$role
            ||!is_string($item['revision']??null)||!preg_match('/^[a-f0-9]{64}$/D',$item['revision']))
            throw new InvalidArgumentException('Source family or revision changed.');
        if(!empty($item['limited'])&&$result['coverage']==='ready')$result['coverage']='limited';
    }
    return $result;
}
