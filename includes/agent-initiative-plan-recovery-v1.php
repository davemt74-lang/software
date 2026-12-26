<?php
declare(strict_types=1);

/**
 * One OB1 assessment, never a preparation, delivery or Canvas discovery.
 * Only the existing server readers may mark inputs obsolete. Neither an AI
 * answer nor a browser-supplied revision can make a stale source current.
 */
final class Vp3Ob1PlanChangesV1
{
    private array $events=[];
    private array $blocked=[];
    private array $specialists=[];
    private array $held=[];
    private array $omittedMissions=[];
    private const MISSION_CAUSES=[
        'changed'=>['revised','revision'],'withdrawn'=>['removed','missing'],'revoked'=>['access','permissions'],
        'invalid'=>['superseded','invalid'],'unavailable'=>['superseded','unavailable'],
    ];
    private ?Vp3InitiativeSourcesChangedV1 $late=null;
    private array $positions;
    private array $freshActivity=[];
    private array $refreshed=[];
    private int $deferred=0;
    private const REASONS=['revision','title','detail','state','context','outside_window','missing','report','permissions','invalid','unavailable'];
    private const CHANNELS=['notifications','brain','history','eyes','combined',''];
    public string $stage='collecting';

    public function __construct(private readonly string $scope,array $sources)
    {
        $this->positions=array_flip(array_keys($sources));
    }

    private function record(string $key,string $family,string $kind,string $why,string $channel=''): void
    {
        if(!Vp3InitiativeSourcesChangedV1::diagnostic($family,$kind,$this->stage))$family='review_inputs';
        // Correlate the same input within this policy without exposing private
        // reference strings, old/new values, tokens or provider responses.
        $tag=substr(hash_hmac('sha256',$key,$this->scope),0,10);
        $this->events[$key.'|'.$this->stage]=[$family,$kind,$this->stage,$tag,$why,$channel];
        if($this->stage==='before_save')$this->late??=new Vp3InitiativeSourcesChangedV1($family,$kind);
    }

    /** Only an unsubmitted OB1 assessment may narrow its inputs. The caller
     * rechecks every retained source and refuses an empty assessment. */
    public function omitMission(string $ref,string $cause):bool
    {
        if($this->stage!=='collecting'||$this->deferred||!isset($this->positions[$ref])
            ||!str_starts_with($ref,'mission:')||!isset(self::MISSION_CAUSES[$cause]))return false;
        $this->omittedMissions[$ref]=$cause;
        [$kind,$why]=self::MISSION_CAUSES[$cause];
        $this->record($ref,'missions',$kind,$why);
        return true;
    }

    public function source(string $ref,string $family,string $coverage,?array $old,?array $current): bool
    {
        $window=$family==='activity_situations'&&$coverage==='limited';
        $kind=$current===null?'removed':'revised';
        $why=match(true){
            $coverage==='forbidden'=>'permissions',
            $current===null=>$window?'outside_window':'missing',
            $old===null=>'revision',
            ($old['title']??null)!==($current['title']??null)=>'title',
            ($old['state']??null)!==($current['state']??null)=>'state',
            ($old['activity_context']??null)!==($current['activity_context']??null)=>'context',
            ($old['detail']??null)!==($current['detail']??null)=>'detail',
            default=>'revision',
        };
        if($family==='activity_situations'&&$this->stage==='before_request'&&!$this->deferred
            &&(!$this->refreshed||isset($this->refreshed[$ref]))
            &&in_array($coverage,['ready','limited'],true)&&isset($this->positions[$ref])
            &&str_starts_with($ref,'activity-situation:')&&($old['ref']??null)===$ref&&($current['ref']??null)===$ref
            &&($old['kind']??null)==='activity_situation'&&($current['kind']??null)==='activity_situation'
            &&isset($old['activity_context']['object_ref'])
            &&$old['activity_context']['object_ref']===($current['activity_context']['object_ref']??null)
            &&($old['activity_context']['advisory_only']??null)===true
            &&($old['activity_context']['action_authority']??null)===false
            &&($old['activity_context']['capture_authority']??null)===false
            &&($current['activity_context']['advisory_only']??null)===true
            &&($current['activity_context']['action_authority']??null)===false
            &&($current['activity_context']['capture_authority']??null)===false
            &&is_string($current['revision']??null)&&preg_match('/\A[a-f0-9]{64}\z/D',$current['revision'])){
            $this->freshActivity[$ref]=$current['revision'];
        }elseif($this->stage==='before_request'){
            // A mixed set with any ineligible change cannot be refreshed.
            $this->freshActivity=[];
        }
        $channel='';
        if($family==='activity_situations'&&$coverage!=='forbidden'){
            $kinds=array_unique(array_column($current['activity_context']['sources']??$old['activity_context']['sources']??[],'kind'));
            $prior=$old['activity_revisions']??null;
            $fresh=$current['activity_revisions']??null;
            if(is_array($prior)&&is_array($fresh)){
                $changed=[];
                foreach(['notifications','brain','history','eyes'] as $name){
                    if(($prior[$name]??null)!==($fresh[$name]??null))$changed[]=$name;
                }
                if($changed)$kinds=$changed;
            }
            $channel=count($kinds)>1?'combined':($kinds[0]??'');
            if(!in_array($channel,self::CHANNELS,true))$channel='';
        }
        $this->record($ref,$family,$coverage==='forbidden'?'access':$kind,$why,$channel);
        // A missing or restricted input after dispatch may reflect revocation.
        // Only accept a verified replacement or a known bounded-feed eviction.
        if($this->deferred && $this->stage==='collecting')return false;
        if(!isset($this->positions[$ref])||$family===''||!in_array($this->stage,['collecting','before_save'],true)
            ||(!$window&&($coverage!=='ready'||($current===null&&$this->stage==='before_save')))
            ||in_array($family,['live_context','screen_followup','eyes_visit','curiosity_analysis','review_inputs'],true))return false;
        $this->blocked[$ref]=true;
        return true;
    }

    /**
     * The transport guard rejected an unsent packet. Rebuild from the current
     * version of the SAME advisory item exactly once, under the existing lease.
     * The caller repeats all reads, permissions, guidance and dispatch guards.
     */
    public function refreshActivity(array &$payload): bool
    {
        if($this->stage!=='before_request'||$this->deferred||!$this->freshActivity)return false;
        // Several advisory items can change in a single source read. Validate
        // the complete set before updating any reference, then rebuild once.
        foreach($this->freshActivity as $ref=>$revision){
            if(!isset($payload['sources'][$ref])||isset($payload['capability_sources'][$ref])
                ||($payload['canonical_sources'][$ref]??$payload['sources'][$ref])!==$payload['sources'][$ref])return false;
        }
        if($this->refreshed){
            // Repeated churn on the SAME optional input must not block
            // independent work. Never dispatch an empty assessment or trim
            // a job. Regenerate the whole unsent prompt from verified sources.
            $stable=array_diff_key($payload['sources'],$this->freshActivity);
            if(!$stable||array_diff_key($this->freshActivity,$this->refreshed))return false;
            self::narrow($payload,$stable);
            $this->deferred=count($this->freshActivity);
        }else{
            foreach($this->freshActivity as $ref=>$revision){
                $payload['sources'][$ref]=$revision;
                if(isset($payload['canonical_sources'][$ref]))$payload['canonical_sources'][$ref]=$revision;
            }
            $this->refreshed=$this->freshActivity;
        }
        $this->freshActivity=[];
        $this->stage='collecting';
        return true;
    }

    public function canRefreshActivity(string $ref): bool
    {
        return $this->stage==='before_request'&&isset($this->freshActivity[$ref]);
    }

    public function omittedMissionCount(): int{return count($this->omittedMissions);}
    public function rebuilt(): bool{return (bool)$this->refreshed;}
    public function deferred(): bool{return $this->deferred>0;}

    public function report(string $family,string $kind,string $id): void
    {
        if($this->stage!=='before_save')throw new LogicException('Report scope must be checked before dispatch.');
        $this->record('report:'.$family.':'.$id,$family,$kind,'report');
        $this->specialists[match($family){'curiosity_analysis'=>'curiosity',default=>$family}]=true;
    }

    public static function narrow(array &$payload,array $evidence): void
    {
        foreach(['sources','canonical_sources','capability_sources'] as $key){
            if(isset($payload[$key]))$payload[$key]=array_intersect_key($payload[$key],$evidence);
        }
        if(isset($payload['eyes_visit_ref'])&&!isset($evidence[$payload['eyes_visit_ref']]))unset($payload['eyes_visit_ref']);
    }

    public function changedAfterRequest(): bool{return $this->late!==null;}

    /** Keep a row whole or omit it whole. Never trim a dependency from a job. */
    public function reconcile(array &$payload,array &$evidence,array &$jobs,array &$ideas,?array &$finding): void
    {
        if(!$this->late)return;
        $evidence=array_diff_key($evidence,$this->blocked);
        $keep=function(array $row)use($evidence):bool{
            if(!isset($evidence[$row['primary']])||!in_array($row['primary'],$row['refs'],true))return false;
            if($this->specialists&&isset($this->specialists[vp3_initiative_goal_specialist_v1($row)]))return false;
            foreach($row['refs'] as $ref){
                if(!isset($evidence[$ref]))return false;
                if($this->specialists&&isset($this->specialists[vp3_initiative_source_specialist_v1($evidence[$ref])]))return false;
            }
            return true;
        };
        $retained=array_values(array_filter($jobs,$keep));
        $retainedIdeas=array_values(array_filter($ideas,$keep));
        // A free-form cross-report finding has no independent source proof.
        // An empty or fully affected decision must still end as superseded.
        if(!$retained&&!$retainedIdeas)throw $this->late;
        $this->held=['ob1_jobs_held'=>count($jobs)-count($retained),'ob1_ideas_held'=>count($ideas)-count($retainedIdeas),
            'ob1_finding_held'=>(int)($finding!==null)];
        // The model saw the original, wider snapshot. Keep verified routing
        // and source identities only. Never forward a free-text fragment which
        // could quote the obsolete input, even on a seemingly independent row.
        $focus=static function(array $row)use($evidence):string{
            $source=$evidence[$row['primary']];
            $title=vp3_initiative_brainstorm_text_v1($source['title']??null,180);
            return $title!==null?'Review “'.$title.'” using the verified source.':'Review the verified source and prepare the next step.';
        };
        foreach($retained as $i=>$row)$retained[$i]['focus']=$focus($row);
        foreach($retainedIdeas as $i=>$row){
            $retainedIdeas[$i]['objective']=$focus($row);
            $retainedIdeas[$i]['rationale']='The supporting records were rechecked when another input changed.';
        }
        $jobs=$retained;$ideas=$retainedIdeas;$finding=null;
        self::narrow($payload,$evidence);
    }

    public function receipt(): array
    {
        if(!$this->events)return [];
        // Workflow scalar fields are limited to 500 characters.
        $items=[];
        foreach($this->events as $event){
            if(count($items)>=6||strlen(json_encode([...$items,$event],JSON_THROW_ON_ERROR))>490)break;
            $items[]=$event;
        }
        $counts=[];
        foreach(array_count_values($this->omittedMissions) as $cause=>$count)$counts['ob1_mission_'.$cause]=$count;
        return $counts+['ob1_review_version'=>3,'ob1_changes'=>json_encode($items,JSON_THROW_ON_ERROR),'ob1_change_count'=>count($this->events)]
            +($this->rebuilt()?['ob1_rebuilt'=>1]:[])
            +($this->deferred?['ob1_activity_deferred'=>$this->deferred]:[])+$this->held;
    }

    /** Project only allowlisted receipt data after exact action/receipt matching. */
    public static function diagnostics(array $receipt): array
    {
        $encoded=$receipt['ob1_changes']??null;
        if(!is_string($encoded)||strlen($encoded)>490)return [];
        $items=json_decode($encoded,true,4);
        if(!is_array($items)||!array_is_list($items)||!$items||count($items)>6)return [];
        $rows=[];
        foreach($items as $event){
            if(!is_array($event)||!array_is_list($event)||count($event)!==6)return [];
            [$family,$kind,$phase,$tag,$detail,$channel]=$event;
            $safe=Vp3InitiativeSourcesChangedV1::diagnostic($family,$kind,$phase);
            if(!$safe||!is_string($tag)||!preg_match('/\A[a-f0-9]{10}\z/D',$tag)||!in_array($detail,self::REASONS,true))return [];
            if(!in_array($channel,self::CHANNELS,true))return [];
            $rows[]=$safe+['input_code'=>$tag,'detail'=>$detail,'channel'=>$channel];
        }
        $result=['input_changes'=>$rows];
        $version=$receipt['ob1_review_version']??null;
        if(in_array($version,[2,'2',3,'3'],true))$result['ob1_review_version']=(int)$version;
        foreach(['ob1_change_count'=>1024,'ob1_rebuilt'=>1,'ob1_activity_deferred'=>8,'ob1_jobs_held'=>8,'ob1_ideas_held'=>8,'ob1_finding_held'=>1] as $key=>$max){
            $count=filter_var($receipt[$key]??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>0,'max_range'=>$max]]);
            if($count!==false)$result[$key]=$count;
        }
        foreach(self::MISSION_CAUSES as $cause=>$_){
            $key='ob1_mission_'.$cause;
            $count=filter_var($receipt[$key]??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>20]]);
            if($count!==false)$result[$key]=$count;
        }
        return $result;
    }
}
