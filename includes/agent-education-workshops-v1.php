<?php
declare(strict_types=1);

/** Explicit, self-contained practice. No retrieval, provider call or inference about the owner. */
function vp3_education_workshops_v1(): array
{
    return [
        'transcripts'=>[
            'lesson'=>[
                'learn_about_owner'=>'Would you like to practice turning tentative statements into questions or into action items?',
                'share'=>'“Maybe we could film on Friday if the studio is free.” This gives you a possible date and an unresolved dependency. Neither a studio booking nor a crew commitment has been confirmed.',
                'learning_goal'=>'Practice separating a suggestion from a decision in a transcript.',
                'teach'=>'Choose what to put in the meeting notes. Compare what a producer would believe after reading each version.'
            ],
            'discovery'=>[
                'kind'=>'story','title'=>'Is Friday booked?','topic'=>'Reading meeting transcripts',
                'why'=>'One word can turn a possibility into an accidental promise.',
                'question'=>'What would you write in the handoff?',
                'choices'=>[
                    ['label'=>'Shoot confirmed for Friday','result'=>'The crew may travel to an unbooked studio. “Maybe” leaves the date open. Ask who can confirm availability.'],
                    ['label'=>'Friday proposed, check studio availability','result'=>'This keeps the date tentative and makes the missing confirmation visible. A useful follow-up asks who will check and by when.'],
                    ['label'=>'No schedule was discussed','result'=>'This avoids a false commitment but drops a useful lead. Record Friday as a candidate and keep the condition attached.']
                ]
            ]
        ],
        'media'=>[
            'lesson'=>[
                'learn_about_owner'=>'Would you rather experiment with the tempo of a track or the length of a shot?',
                'share'=>'At 120 beats per minute, two beats pass each second. Eight beats take four seconds. A cut every eight beats lets four shots fit into a sixteen-second sequence.',
                'learning_goal'=>'Practice lining up a video cut with a musical phrase.',
                'teach'=>'Set the beat count to eight. Change the tempo from 120 to 96 and watch the shot grow from four seconds to five. Try counting along to a music video.'
            ],
            'discovery'=>[
                'kind'=>'snippet','title'=>'Cut a video to the beat','topic'=>'Timing an edit',
                'why'=>'Compare two edit rhythms before trimming your footage.',
                'question'=>'Which rhythm would suit the edit?',
                'inputs'=>[['label'=>'Beats per shot','min'=>1,'max'=>32,'initial'=>8],['label'=>'Tempo in BPM','min'=>60,'max'=>180,'initial'=>120]],
                'program'=>['x0',60,'*','x1','/'],'output'=>'Seconds per shot',
                'choices'=>[
                    ['label'=>'Quick cuts','result'=>'At 120 BPM, four beats give you two seconds. Try matching one clear movement to each cut.'],
                    ['label'=>'Hold a wide shot','result'=>'At 120 BPM, sixteen beats give you eight seconds. That leaves time to notice movement in the background.']
                ]
            ]
        ],
        'commerce'=>[
            'lesson'=>[
                'learn_about_owner'=>'Which first-use constraint matters most to you when comparing equipment?',
                'share'=>'Imagine trying a new audio interface. Before committing to a recording setup, try a short take, listen for background noise, and note how long it takes to get ready.',
                'learning_goal'=>'Explore how a first-use test can guide a setup decision.',
                'teach'=>'These scores are illustrative. Shift the weights toward setup speed, then toward repeatability. Watch which setup comes out ahead.'
            ],
            'discovery'=>[
                'kind'=>'lab','title'=>'Plan a first recording test','topic'=>'Testing new equipment',
                'why'=>'Use the gear you already have to compare setups before buying accessories.',
                'axes'=>['Fast setup','Repeatability','Portability'],'question'=>'Which setup would you test first?',
                'choices'=>[
                    ['label'=>'Leave it wired at the desk','ratings'=>[9,10,2],'result'=>'Keeping positions fixed makes takes easier to compare. Label each cable before moving the setup.'],
                    ['label'=>'Pack a small recording kit','ratings'=>[5,6,10],'result'=>'A portable setup changes with the room. Keep a short checklist and record the same test phrase each time.'],
                    ['label'=>'Use a marked portable stand','ratings'=>[6,9,7],'result'=>'Marking height and distance gives a repeatable starting point. Compare two takes after moving the stand.']
                ]
            ]
        ]
    ];
}

function vp3_education_workshop_menu_v1(PDO $pdo,array $user): array
{
    $entries=[];
    require_once __DIR__.'/agent-education-sources-v1.php';
    $allowed=vp3_education_catalog_v1($pdo,$user);
    foreach(vp3_education_workshops_v1() as $family=>$sample){
        if(isset($allowed[$family])){
            $a=$sample['discovery'];
            $entries[]=['family'=>$family,'kind'=>$a['kind'],'title'=>$a['title'],'presentation'=>vp3_learning_mode_v1($a)];
        }
    }
    return $entries;
}

/** Recommend at most one unfinished lesson. Explicit feedback and quiz results are different signals. */
function vp3_education_next_v1(array $items): ?array
{
    foreach($items as $item){
        if($item['stage']==='completed')continue;
        $label=match($item['stage']){
            'practice'=>'Try a variation',
            'check'=>$item['checks']?'Review the worked answer':'Make a prediction',
            'apply'=>'Apply it to a project'
        };
        return ['id'=>$item['id'],'title'=>$item['title'],'label'=>$label];
    }
    return null;
}

/** Read-only owner diagnostics. Do not start an assessment or fetch any source material. */
function vp3_education_readiness_v1(PDO $pdo,array $user,array $binding,array $body): array
{
    require_once __DIR__.'/agent-initiative-runtime-v1.php';
    require_once __DIR__.'/agent-initiative-model-v1.php';
    $aid=vp3_initiative_binding_agent_v1($binding);$cid=(int)$binding['conversation_id'];
    $model=vp3_initiative_inference_health_v1($pdo,$user,$aid,false,true);
    $worker=vp3_initiative_worker_health_v1($pdo,$user,$aid,$cid,true);
    $active=isset($body['trial'])&&vp3_learning_current_v1($pdo,$user,$aid,$body['trial']);
    $next=(int)($body['next_at']??0);
    $reason=match(true){
        !empty($body['paused'])=>'paused',
        $active=>'active',
        !vp3_specialist_runtime_access_v1($pdo,$user,'education',true)['allowed']=>'education_on_request',
        !vp3_specialist_runtime_access_v1($pdo,$user,'curiosity',true)['allowed']=>'curiosity_off',
        $next>time()=>'cooldown',
        empty($worker['execution_ready'])=>'worker_waiting',
        default=>'eligible'
    };
    return ['reason'=>$reason,'next_at'=>$next,'worker'=>$worker['runner_state']??'unknown',
        'last_success'=>$worker['runner_last_success_at']??'','worker_reason'=>$worker['reason']??'unavailable',
        'model'=>!empty($model['ready'])?'ready':($model['model_diagnostic']??$model['policy_reason']??$model['reason']??'unknown'),
        'route'=>$model['route']??'none'];
}
