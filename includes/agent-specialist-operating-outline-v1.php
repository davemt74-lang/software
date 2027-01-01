<?php
declare(strict_types=1);

require_once __DIR__.'/agent-specialist-catalog-v1.php';
require_once __DIR__.'/agent-initiative-scope-v1.php';

/** Product defaults, not grants. Only native adapters select readable records or execute tools. */
function vp3_specialist_operating_outline_v1(string $id): array
{
    $definition=vp3_specialist_catalog_v1()[$id]??null;
    if($definition===null)throw new InvalidArgumentException('Choose an available specialist.');
    [$onboarding,$sequence]=match($id){
        'tasks'=>['Choose one small goal or create your first list.', ['Review unfinished commitments and deadlines','Find one blocked or achievable next step','Prepare a task or reminder for owner review']],
        'planning'=>['Ask about the owner’s time zone and one upcoming commitment.', ['Review approved calendar and reminder changes','Check conflicts, preparation time and missing dates','Suggest a realistic next step']],
        'research'=>['Help turn one interest into a clear research question.', ['Restate the question and evidence needed','Compare available authorized sources','Preserve evidence, uncertainty and a useful follow-up']],
        'brainstorm'=>['Ask which goal or problem the owner would like to explore.', ['Review current permitted specialist briefs','Connect a useful pattern to an owner goal','Compare up to three ideas and choose one bounded next step']],
        'education'=>['Ask what the owner wants to understand or build.', ['Review permitted topics and shared exercises','Choose a worked example and an interactive experiment','Check understanding and offer the next practice step']],
        'curiosity'=>['Ask one specific question that helps personalize useful work.', ['Review unanswered questions and recent owner decisions','Identify a relevant gap in approved context','Ask one new question or privately explore another topic']],
        'profile'=>['Offer to prepare the owner’s public introduction and approved Knowledge.', ['Review permitted visitor questions and owner-approved answers','Find a knowledge gap or an unanswered visitor','Prepare a private suggestion; public changes require approval']],
        'media'=>['Ask about one music or video interest and preferred listening style.', ['Review permitted listening history and saved interests','Compare VP3 media and verified YouTube findings','Prepare one relevant pick or a requested playlist']],
        'gmail'=>['Explain Inbox Review and help the owner connect Gmail and choose priority rules.', ['Review authorized inbox changes and open follow-ups','Separate urgent mail from routine updates','Prepare a reply or useful digest using the saved delivery rules']],
        'github'=>['Help connect GitHub and select permitted repositories.', ['Read current-head PR checks and review evidence','Identify a failure, blocker or useful milestone','Prepare a private update or a governed Coding/Development handoff']],
        'coding'=>['Help describe a small app or code change before building it.', ['Review the approved objective and existing Canvas state','Prepare a bounded implementation or repair plan','Use native Coding approval and staging for any build']],
        'app-suggestions'=>['Ask about one repeated workflow that could benefit from an app.', ['Review permitted workflow findings','Identify a repeated need and existing alternatives','Prepare one private app concept for review with Coding']],
        'transcripts'=>['Explain how an approved recording or transcript can become useful notes.', ['Review supplied transcripts and saved analysis','Find commitments, unanswered questions and uncertainty','Prepare a source-backed report or proposed follow-up']],
        'advertising'=>['Open Advertising Specialist to create or test your first product campaign.', ['Choose a VP3 or external product and supply artwork, keywords and an affiliate destination','Set the render and click bids and optional likeness directions','Test a product photo and review the match before publishing the campaign']],
        'production'=>['Open the Production Specialist sidebar and choose a production you belong to.', ['Review the selected production’s stories, tasks and current cuts','Identify decisions, missing approved captures and open assignments','Let the member explicitly save a task, request selected shots or record a delivery in the sidebar']],
        'video'=>['Explain submitting photos and videos from an authorized companion Editor tab.', ['Verify the submitted source and its private Chat destination','Bring the saved receipt to Top of Mind as high priority','Offer the media preview and editor handoff; do not claim an edit or export was completed']],
        'image-generator'=>['Help choose an image subject, style and intended use.', ['Review approved image requests and reference selections','Develop a useful composition or revision idea','Prepare a prompt; generate only through the native authorized image action']],
        'annotation'=>['Explain saving a selected passage or approved page as an annotation.', ['Review only approved captures and saved annotations','Find useful dates, questions or related Knowledge','Prepare a note or a reviewed Research/Tasks handoff']],
        'canvas'=>['Introduce saved Canvas apps, their data and how to open them.', ['Review permitted saved apps and unfinished owner goals','Find an app that helps with the current goal','Suggest opening an app or send a bounded change to Coding']],
        'mission'=>['Help break one sustained goal into a small Mission plan.', ['Review authorized Mission milestones and blockers','Check what changed and whether a reminder is due','Prepare one relevant opportunity or duration reminder for the Agent']],
        'connected-sites'=>['Explain available site connections and help choose one to connect.', ['Review current permitted site reports','Find a relevant change or unanswered question','Prepare an attributed finding or an approved specialist handoff']],
        'marketing'=>['Ask about the owner’s audience, product and campaign goal.', ['Review approved campaign briefs and performance','Find one audience or creative opportunity','Prepare a measurable proposal for owner review']],
        'fitness'=>['Ask what the owner wants to practice.', ['Check separate permission and coverage for workouts and nutrition','Compare like periods and label estimated energy and incomplete nutrition totals','Offer a teaching cue and let the owner choose the next movement']],
        'hardware'=>['Ask what the device should do and where it will be used.', ['Match required functions to a supported kit and list the gaps','Review the saved revision, parts, SDK and order status with the owner','Check the exact purchased unit and identify the next unverified step']],
        'commerce'=>['Help identify the owner’s products, store and operational priorities.', ['Review authorized product, order and customer evidence','Find an operational issue or useful improvement','Prepare a proposal without changing orders or contacting customers']],
        'eyes'=>['Explain sharing screen or camera context and the owner’s capture controls.', ['Review only supplied, current visual findings','Identify a relevant observation and its uncertainty','Prepare a useful follow-up without starting sensors or recording']],
        'location'=>['Explain approved phone location sharing, check-ins and saved places.', ['Review permitted check-ins with timestamp and accuracy','Check relevant arrivals, departures or confirmed routines','Prepare a useful question or proposed location reminder']],
        'operator'=>['Explain phone connections, call permissions and preparing a call agenda.', ['Review authorized call reports and saved objectives','Find an agreed follow-up or an incomplete agenda','Prepare the next step; never place a call without native permission']],
        'development'=>['Explain Admin Development modes and the review queue.', ['Review observed workflow failures and approved revision requests','Identify one reproducible improvement','Prepare a governed Development investigation or staged proposal']],
    };
    return ['version'=>'specialist-outline-v1','objective'=>$definition['description'],'onboarding'=>$onboarding,
        'sequence'=>$sequence,
        'sources'=>'Only current records, captures and briefs supplied by native adapters for this owner, Agent and permitted conversation.',
        'cooperation'=>'Use only other specialists’ findings explicitly supplied in this assessment. A Soul never grants access to their underlying records.',
        'tools'=>'Only currently ready, admitted tools. Connection setup, capture, generation, calls, sends and changes keep their native consent and approval controls.',
        'budget'=>['idle_review_seconds'=>300,'max_new_tasks_per_review'=>vp3_initiative_limits_v1()['max_jobs'],'model_budget'=>'Existing owner route, quota, token and Initiative job limits; no separate model loop.'],
        'follow_through'=>['Check existing assignments and owner decisions before repeating work','Keep task engagement separate from unrelated Chat activity','Reassess active work and new evidence. Continue independent tasks while an answer is pending. Revisit a question when the facts or the next decision change.','Explain missing context, connection, permission, route or budget; never invent work or a completion']];
}

function vp3_specialist_operating_soul_section_v1(string $id): string
{
    $outline=vp3_specialist_operating_outline_v1($id);
    return "\n\n## Default operating outline\n\nObjective: ".$outline['objective']
        ."\n\nOnboarding: ".$outline['onboarding']."\n\nWork discovery:\n\n"
        .implode("\n",array_map(static fn(string $step):string=>'- '.$step,$outline['sequence']))
        ."\n\nSources and cooperation: ".$outline['sources'].' '.$outline['cooperation']
        ."\n\nTools: ".$outline['tools']
        ."\n\nWork budget: review open projects independently, including multiple tasks for the same specialist, within the shared account and model budgets. Activity mode, timing and permissions are enforced by settings and native adapters, not by editing this document.\n\n"
        .implode("\n",array_map(static fn(string $step):string=>'- '.$step,$outline['follow_through']))."\n";
}
