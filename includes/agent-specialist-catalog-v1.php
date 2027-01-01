<?php
declare(strict_types=1);

require_once __DIR__.'/fitness-client-v1.php';

/** Freeze the configured roster per request. Keep all known IDs for validating
 * saved controls across a temporary loss of the optional site's credentials. */
function vp3_specialist_catalog_v1(): array
{
    static $active = null;
    if ($active === null) {
        $active = vp3_specialist_definitions_v1();
        if (vp3_fitness_client_secret_v1() === '') unset($active['fitness']);
    }
    return $active;
}

/** Stable specialist identities. Display names and Soul text never select tools. */
function vp3_specialist_definitions_v1(): array
{
    static $catalog = null;
    if ($catalog !== null) return $catalog;
    $rows = [
        'production'=>['Production Specialist', 'basic', false, 'Review production decisions, assign team tasks and plan captures on request.'],
        'tasks'=>['Tasks & Lists', 'basic', true, 'Track tasks, lists, reminders and the next useful follow-up.'],
        'planning'=>['Planning & Scheduling', 'basic', true, 'Organize plans and time using the calendar access you approve.'],
        'research'=>['Research', 'basic', true, 'Investigate questions and preserve findings with their sources.'],
        'brainstorm'=>['Brainstorm', 'basic', true, 'Develop ideas and practical next steps for your projects.'],
        'education'=>['Education', 'basic', false, 'Teach with private interactive lessons, practice and skill checks from approved sources.'],
        'curiosity'=>['Curiosity', 'basic', true, 'Ask relevant questions and notice useful gaps in your shared context.'],
        'profile'=>['Profile', 'basic', false, 'Review your public Profile Agent and its visitor conversations.'],
        'media'=>['Media & Entertainment', 'basic', false, 'Discover music and video and follow up on your listening interests.'],
        'gmail'=>['Gmail', 'extra', false, 'Review connected email, prepare replies and track follow-through.'],
        'github'=>['GitHub', 'extra', false, 'Review permitted repository and pull-request evidence; hand coding work to Coding or Agent Development.'],
        'coding'=>['Coding', 'extra', false, 'Prepare and build approved code and interactive projects.'],
        'app-suggestions'=>['App Suggestions', 'extra', false, 'Suggest useful apps from your workflows; shares the Coding slot.'],
        'transcripts'=>['Transcriptions', 'extra', false, 'Review authorized recordings and their transcripts.'],
        'video'=>['Video Specialist', 'extra', false, 'Review submitted media and draft a rough cut from approved takes.'],
        'image-generator'=>['Agent Images', 'extra', false, 'Create and revise images from your approved requests.'],
        'annotation'=>['Annotation', 'extra', false, 'Read approved pages and email selections, preserve annotations and prepare reviewed follow-up.'],
        'canvas'=>['Canvas Apps', 'extra', false, 'Help you work with your saved interactive canvas apps.'],
        'mission'=>['Missions', 'extra', false, 'Coordinate sustained objectives and their verified outcomes.'],
        'connected-sites'=>['Connected Sites', 'extra', false, 'Review and coordinate work across your connected sites.'],
        'advertising'=>['Advertising Specialist', 'basic', false, 'Create product campaigns and match sponsored placements to shopping photos.'],
        'marketing'=>['Marketing', 'extra', false, 'Prepare marketing opportunities and review campaign results.'],
        'hardware'=>['Hardware Specialist', 'basic', false, 'Design a kit, compare components and check a purchased device with the existing Hardware Builds workspace.'],
        'commerce'=>['Commerce', 'extra', false, 'Review products, orders and the business work you authorize.'],
        'eyes'=>['Agent Eyes', 'extra', false, 'Use the screen or camera context you explicitly share.'],
        'location'=>['Location', 'extra', false, 'Use approved location and check-in information.'],
        'operator'=>['Operator', 'extra', false, 'Help with phone conversations and approved call follow-through.'],
        'development'=>['Agent Development', 'extra', false, 'Help develop and maintain your Agent workflows.'],
        'fitness'=>['Fitness Specialist', 'extra', false, 'Compare shared workouts, teach movement patterns and review separately approved nutrition totals and gaps.'],
    ];
    $catalog = [];
    foreach ($rows as $id=>[$label, $kind, $default, $description]) {
        $group = $kind === 'extra' ? ($id === 'app-suggestions' ? 'coding' : $id) : null;
        $catalog[$id] = ['id'=>$id, 'label'=>$label, 'kind'=>$kind, 'category'=>$kind,
            'default_enabled'=>$default, 'default_activity_mode'=>in_array($id,['video','production','advertising','education','hardware','fitness'],true)?'on_request':'proactive',
            'soul_role'=>$id === 'gmail' ? 'email' : $id,
            'slot_group'=>$group, 'uses_slot'=>$kind === 'extra', 'description'=>$description,
            'admin_only'=>$id === 'development',
            'capability_key'=>$kind === 'extra' ? 'specialist.'.$group.'.access' : null,
            'required_capabilities'=>array_merge(['main_ai.access'], match ($id) {
                'profile'=>['profile_agent.access'], 'transcripts'=>['transcription.access'], default=>[],
            }),
            'required_permissions'=>match ($id) {
                'profile'=>['profile_agent.access'], 'transcripts'=>['artist_listening.access'], default=>[],
            }];
    }
    return $catalog;
}

/** Historical names resolve to one ID; arbitrary request strings never become scope or file paths. */
function vp3_specialist_management_id_v1(string $specialist): string
{
    $id = match ($specialist) {
        'email'=>'gmail', 'image', 'images', 'image_generation'=>'image-generator',
        'missions'=>'mission', 'agent-eyes'=>'eyes', 'transcriptions', 'transcript'=>'transcripts',
        'annotations'=>'annotation', 'annotate'=>'annotation', 'canvas-apps'=>'canvas', 'agent-development'=>'development', 'brainstorming'=>'brainstorm',
        default=>$specialist,
    };
    if (!isset(vp3_specialist_catalog_v1()[$id])) throw new InvalidArgumentException('Choose an available specialist.');
    return $id;
}

/** Product controls only. No row here confers a security permission. */
function vp3_specialist_management_capability_catalog_v1(): array
{
    $out = ['specialists.extra_slots'=>['label'=>'Extra-value specialists included', 'type'=>'limit', 'category'=>'Specialists']];
    foreach (vp3_specialist_catalog_v1() as $id=>$row) {
        if ($row['kind'] !== 'extra' || $row['slot_group'] !== $id) continue;
        $out[$row['capability_key']] = ['label'=>($id==='fitness'?$row['label']:$row['label'].' specialist'), 'type'=>'boolean', 'category'=>'Specialists'];
    }
    return $out;
}
