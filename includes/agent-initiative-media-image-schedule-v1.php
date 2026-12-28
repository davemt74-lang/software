<?php
declare(strict_types=1);

require_once __DIR__.'/agent-initiative-discovery-capacity-v2.php';

require_once __DIR__.'/agent-initiative-runtime-v1.php';
require_once __DIR__.'/agent-initiative-followthrough-v1.php';
require_once __DIR__.'/agent-initiative-media-image-source-v1.php';
require_once __DIR__.'/agent-initiative-visual-findings-v1.php';

/** Admit one current finding or qualified play and suppress repeated concepts. */
function vp3_initiative_schedule_media_images_v1(PDO $pdo,array $user,array $binding,?DateTimeImmutable $now=null): string
{
    if($pdo->inTransaction()||($binding['enabled']??false)!==true||vp3_participant_scope_v1()!==null)return 'blocked';
    if(!agent_job_engine_schema_ready_v1900($pdo))return 'not_ready';
    $now??=new DateTimeImmutable('now',new DateTimeZone('UTC'));
    $agent=vp3_initiative_binding_agent_v1($binding);
    return vp3_initiative_in_scope_v1($user,$agent,static function()use($pdo,$user,$binding,$now,$agent):string{
        $live=vp3_initiative_access_v1($pdo,$user,$binding);
        if(!vp3_specialist_runtime_access_v1($pdo,$live,'image-generator',true)['allowed'])return 'blocked';
        $owner=(int)$live['id'];
        require_once __DIR__.'/agent-image-concept-actions.php';
        $pref=vp3_image_auto_preference($live,$agent,$binding['conversation_id']);
        if(!empty($pref['enabled'])){
            try{
                if(vp3_image_auto_scan($pdo,$live,$agent,$binding['conversation_id'],$pref))return 'queued';
            }catch(PDOException $error){throw $error;}
            catch(RuntimeException|DomainException $error){
                if(!in_array($error->getCode(),[403,404,409,503],true))throw $error;
            }
        }
        if(($pref['enabled']??true)&&table_exists('vp3_participant_creative_photos_v1')){
            require_once __DIR__.'/participant-creative-images-v1.php';
            try{
                if(vp3_participant_creative_schedule($pdo,$live,$binding,$now)==='queued')return 'queued';
            }catch(PDOException $error){throw $error;}
            catch(RuntimeException|DomainException $error){
                // A disabled paid route or an active generation still permits a written concept.
                if(!in_array((int)$error->getCode(),[403,404,409,503],true))throw $error;
            }
        }
        $principal=vp3_initiative_principal_v1($pdo,$live,$agent);
        $cid=$binding['conversation_id'];
        if(vp3_discovery_capacity_v2($pdo,$owner,$binding,'media_images')['full'])return 'capacity';
        $coverage=[];
        $candidates=vp3_initiative_media_image_evidence_v1($pdo,$live,$principal,$cid,$now,null,$coverage);
        if(vp3_initiative_media_image_enabled_v1($pdo,$live,$agent)){
            require_once __DIR__.'/media-library-lyrics.php';
            $candidates+=vp3_lyrics_evidence($pdo,$live,$principal,null);
            // A written brief has its own subject, source revision and reply target.
            $candidates=vp3_visual_finding($pdo,$live,$binding,$now)+$candidates;
        }
        $result=!$candidates?(($coverage['media_images']??null)==='unavailable'?'failed':'no_opportunity'):
            vp3_initiative_followthrough_transaction_v1($pdo,static function()use($pdo,$live,$binding,$candidates,$now,$owner,$agent,$cid):string{
            vp3_initiative_owner_lock_v1($pdo,$live);
            $fresh=vp3_initiative_access_v1($pdo,$live,$binding);
            if(!vp3_specialist_runtime_access_v1($pdo,$fresh,'image-generator',true)['allowed'])return 'blocked';
            $slots=vp3_discovery_capacity_v2($pdo,$owner,$binding,'media_images');
            if($slots['full'])return 'capacity';
            $principal=vp3_initiative_principal_v1($pdo,$fresh,$agent);
            $proof=[];
            $current=vp3_initiative_media_image_evidence_v1($pdo,$fresh,$principal,$cid,$now,array_keys($candidates),$proof);
            if (vp3_initiative_media_image_enabled_v1($pdo,$fresh,$agent)) {
                require_once __DIR__.'/media-library-lyrics.php';
                $current+=vp3_lyrics_evidence($pdo,$fresh,$principal,array_keys($candidates));
            }
            $visualRefs=array_values(array_filter(array_keys($candidates),static fn($ref)=>str_starts_with($ref,'visual-idea:')));
            if($visualRefs&&vp3_initiative_media_image_enabled_v1($pdo,$fresh,$agent))
                $current+=vp3_visual_finding($pdo,$fresh,$binding,$now,$visualRefs);
            $handled=false;
            foreach($candidates as $ref=>$pick){
                if(vp3_discovery_occupied_v2($slots,$ref)){$handled=true;continue;}
                if(($current[$ref]['revision']??null)!==$pick['revision'])continue;
                $sources=[$ref=>$pick['revision']];
                $hash=vp3_visual_subject_key_v5($pick,$agent,$cid);
                if(!isset($pick['asset'])){
                    // Respect pre-upgrade concepts created with the origin-specific identity.
                    $legacy=hash('sha256','visual-idea|'.$agent.'|'.$cid.'|'.$pick['origin'].'|'.$pick['subject']);
                    $exists=$pdo->prepare('SELECT 1 FROM agent_workflow_runs WHERE owner_user_id=? AND dedupe_key=?');
                    $exists->execute([$owner,hash('sha256','initiative.prepare|'.$legacy)]);
                    if($exists->fetchColumn()){$handled=true;continue;}
                }
                $work=['binding'=>$binding,'sources'=>$sources,'canonical_sources'=>$sources,'capability_sources'=>[],
                    'tool'=>'image.prepare','primary'=>$ref,'report'=>true,'opportunity_lane'=>'media_images',
                    'focus'=>'Prepare an original visual concept from this verified source for private review.'];
                if(vp3_initiative_enqueue_v1($pdo,$fresh,'initiative.prepare',$work,$hash))return 'queued';
                $handled=true;
            }
            if(($proof['media_images']??null)==='unavailable')return 'failed';
            return $handled?'already_handled':'no_opportunity';
        });
        if(in_array($result,['no_opportunity','already_handled'],true)&&vp3_initiative_media_image_enabled_v1($pdo,$live,$agent)){
            require_once __DIR__.'/agent-opportunity-board.php';
            foreach(vp3_opportunity_board($pdo,$live,$agent,$cid)['items'] as $card){
                if(!$card['can_prepare']||$card['priority']==='low'||count($card['contributors'])<2)continue;
                vp3_opportunity_action($pdo,$live,$agent,$cid,['action'=>'prepare','id'=>$card['id'],'revision'=>$card['revision']]);
                return 'queued';
            }
        }
        return $result;
    });
}
