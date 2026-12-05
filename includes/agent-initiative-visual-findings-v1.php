<?php
declare(strict_types=1);
require_once __DIR__.'/agent-initiative-specialist-evidence-v1.php';
require_once __DIR__.'/agent-initiative-result-evidence-v1.php';
require_once __DIR__.'/agent-top-of-mind-v1.php';
require_once __DIR__.'/agent-specialist-runtime-v1.php';
require_once __DIR__.'/participant-creative-photos-v1.php';

const VP3_VISUAL_ORIGINS = [
    'top'=>'Top of Mind', 'tasks'=>'Tasks & Lists', 'planning'=>'Planning',
    'media'=>'Media', 'research'=>'Research', 'transcripts'=>'Transcriptions',
];

/** Read scoped reports for discovery or revalidate the exact references selected by a job. */
function vp3_visual_finding(PDO $pdo,array $user,array $binding,DateTimeImmutable $now,?array $refs=null): array
{
    if(empty($binding['enabled'])||vp3_participant_scope_v1()!==null||!agent_job_engine_schema_ready_v1900($pdo))return [];
    $agent=vp3_initiative_binding_agent_v1($binding);
    $requested=[];
    foreach($refs??[] as $ref){
        if(!is_string($ref)||strlen($ref)>190)continue;
        $parts=explode(':',$ref,3);
        if(count($parts)===3&&$parts[0]==='visual-idea'&&isset(VP3_VISUAL_ORIGINS[$parts[1]]))$requested[$parts[1]][]=$parts[2];
    }
    if($refs!==null&&!$requested)return [];
    vp3_initiative_access_v1($pdo,$user,$binding);

    $out=[];
    $add=static function(string $family,string $native,string $revision,string $title,string $description,int $rank,string $url)use(&$out,$refs):void{
        $ref='visual-idea:'.$family.':'.$native;
        if(strlen($ref)>190||($refs!==null&&!in_array($ref,$refs,true)))return;
        $subject=trim(mb_substr(preg_replace('/\s+/u',' ',trim($title))??'',0,150));
        if(!vp3_initiative_image_prompt_valid_v1($subject))return;
        $scene=vp3_participant_creative_theme($subject.' '.$description);
        $out[$ref]=[
            'ref'=>$ref,'kind'=>'visual_finding','origin'=>$family,'title'=>VP3_VISUAL_ORIGINS[$family].' visual idea',
            'subject'=>$subject,'scene'=>$scene,'detail'=>$subject,'rank'=>$rank,'url'=>$url,
            'revision'=>hash('sha256',json_encode([$ref,$revision,$subject,$scene],JSON_THROW_ON_ERROR)),
        ];
    };
    foreach(VP3_VISUAL_ORIGINS as $family=>$label){
        if($refs!==null&&!isset($requested[$family]))continue;
        $pins=$requested[$family]??null;
        $coverage=[];
        try{
            if($family==='top'){
                $eligible=[];
                foreach(vp3_initiative_runtime_runs_v1($pdo,(int)$user['id'],$agent,$binding) as $run){
                    $id=(int)$run['id'];
                    if($run['capability_key']!=='initiative.plan'||$run['status']!=='completed'||($pins!==null&&!in_array((string)$id,$pins,true)))continue;
                    $goal=json_decode((string)$run['goal'],true);
                    if(!is_array($goal['sources']??null)||!empty($goal['opportunity_lane'])
                        ||array_filter(array_keys($goal['sources']),static fn($key)=>preg_match('/gmail|mailbox|email|visual-idea:|brainstorm-context:|curiosity-context:/i',(string)$key)))continue;
                    $eligible[$id]=$run;
                }
                $finding=vp3_top_of_mind_latest_finding_v1($pdo,$user,$binding,$eligible,$now->getTimestamp(),true);
                if($finding!==null)$add($family,(string)$finding['run_id'],hash('sha256',$finding['text']),$finding['text'],'',0,url('/agent-workflows.php?id='.$finding['run_id']));
                continue;
            }
            if(!vp3_specialist_runtime_access_v1($pdo,$user,$family,true)['allowed'])continue;
            if($family==='research'){
                $rows=vp3_initiative_result_evidence_v1($pdo,$user,$binding,$now,$pins,$coverage);
                $rows=array_filter($rows,static fn($s)=>($s['artifact']['artifact_type']??null)==='public_research_excerpts');
            }else{
                $rows=vp3_initiative_specialist_evidence_v1($pdo,$user,$binding,$now,$pins,$coverage,3,$family);
            }
            foreach($rows as $source){
                if(($source['specialist']??'')!==$family||!empty($source['private_summary_only'])
                    ||in_array($source['routing']??'',['prepare','watch'],true)||str_contains($source['ref'],':readiness:'))continue;
                $rank=['high'=>1,'normal'=>2,'low'=>3][$source['priority']??'normal']??3;
                $add($family,$source['ref'],$source['revision'],$source['title'],$source['detail'],$rank,$source['url']);
            }
        }catch(RuntimeException|DomainException $error){
            // An unavailable optional source cannot displace another verified source, including playback.
            if($error instanceof PDOException&&(in_array((int)($error->errorInfo[1]??0),[1020,1205,1213],true)||(string)$error->getCode()==='40001'))throw $error;
        }
    }
    uasort($out,static fn($a,$b)=>$a['rank']<=>$b['rank']?:strcmp($a['ref'],$b['ref']));
    return $out;
}
