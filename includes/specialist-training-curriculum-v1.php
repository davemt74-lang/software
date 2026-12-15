<?php
declare(strict_types=1);

/** Group by canonical specialist. Each stable lesson key has its own verifier and progress. */
function vp3_training_curriculum_v1(): array
{
    return [
        'operator'=>['incoming'=>'Learn incoming calls','callback-review'=>'Prepare a return call from the original line','quiet-hours'=>'Review a scheduled call against quiet hours'],
        'tasks'=>['first-list'=>'My first list','shared-shopping'=>'Practice a shared shopping trip','recurring-reminder'=>'Set and revise a recurring reminder'],
        'planning'=>['reschedule'=>'Reschedule a practice event','conflicts'=>'Resolve a calendar conflict'],
        'research'=>['source'=>'Trace a finding to its source','comparison'=>'Compare two sources that disagree'],
        'production'=>['shot-list'=>'Save and reopen a story shot list','task-review'=>'Assign and review a production task'],
        'brainstorm'=>['constraint'=>'Revise an idea after a new constraint','selection'=>'Compare ideas and choose one to test'],
        'education'=>['learning-practice'=>'Reopen a private exercise and compare results','learning-check'=>'Check your understanding with a new example'],
        'curiosity'=>['question'=>'Answer or defer an Agent question','follow-up'=>'Review a follow-up to an earlier answer'],
        'profile'=>['visitor-preview'=>'Preview what a visitor can see','knowledge'=>'Choose knowledge for a public answer'],
        'media'=>['queue'=>'Reorder a queue and resume playback','playlist'=>'Save a playlist and find it again'],
        'gmail'=>['draft'=>'Draft a reply to an approved message','follow-up'=>'Track a follow-up on a practice conversation'],
        'github'=>['blocking-job'=>'Find the blocking job on a pull request','revision'=>'Verify which commit a check tested'],
        'coding'=>['check'=>'Check a saved project revision','review'=>'Review a proposed change before applying it'],
        'app-suggestions'=>['decision'=>'Review and decide on an app suggestion','handoff'=>'Prepare a selected suggestion for Coding'],
        'transcripts'=>['correction'=>'Review a transcript correction','timestamp'=>'Find the recording behind a timestamped note'],
        'video'=>['rough-cut'=>'Build a rough cut from approved takes','revision'=>'Reopen and compare two edit revisions'],
        'image-generator'=>['reference'=>'Revise an image from a reference','format'=>'Choose the right image dimensions for a placement'],
        'annotation'=>['highlight'=>'Reopen a saved highlight','handoff'=>'Turn an annotation into a research question'],
        'canvas'=>['reopen'=>'Save and reopen a canvas change','preview'=>'Preview a change before applying it'],
        'mission'=>['checkpoint'=>'Verify a mission checkpoint','blocker'=>'Record a blocker and choose the next step'],
        'connected-sites'=>['connection'=>'Read a site connection result','scope'=>'Review which site records the Agent can access'],
        'advertising'=>['first-campaign'=>'Test your first campaign','creative'=>'Compare two private campaign creatives'],
        'marketing'=>['follow-up'=>'Draft a campaign follow-up','creative-review'=>'Review artwork for a campaign draft'],
        'hardware'=>['design'=>'Preview a proposed device in Hardware Builds','verify'=>'Check the installation of one purchased unit'],
        'commerce'=>['refund'=>'Trace a test refund','payment'=>'Verify the payment status of a practice order'],
        'eyes'=>['sharing'=>'Start and stop a scoped sharing session','participant'=>'Review a participant recognition result'],
        'location'=>['trip'=>'End sharing on a practice trip','arrival'=>'Review a saved arrival and its destination'],
        'development'=>['result'=>'Review a workflow test result','revision'=>'Compare a proposed workflow revision with its baseline'],
    ];
}

function vp3_training_steps_v1(string $lesson): array
{
    return match ($lesson) {
        'learning-practice'=>['Open an exercise and save a practice attempt','Practice saved'],
        'learning-check'=>['Check a prediction against a worked example','Check completed'],
        'first-list'=>['Create a list','Add an item','Mark the item complete','Reopen the saved list','Lesson completed'],
        'reschedule'=>['Create a practice event','Reopen the saved event','Move the event to a different time','Verify the new time and time zone','Lesson completed'],
        'shared-shopping'=>['Claim the practice item','Approve and remember a replacement','Pick up the remembered replacement','Lesson completed'],
        'incoming'=>['Receive a call with Agent Voice on','Receive a second call with Agent Voice off','Open the matching voicemail','Review the original callback line','Lesson completed'],
    };
}
