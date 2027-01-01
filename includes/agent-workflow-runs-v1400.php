<?php
declare(strict_types=1);

/**
 * VP3 Phase 14 — Agent Workflow Runs + Execution History.
 * Orchestration only: Calendar, Scheduling, Commerce, HomeServer and other
 * domain systems remain authoritative for their own mutations.
 */
const VP3_AGENT_WORKFLOW_RUNS_V1400='agent-workflow-runs-v1400-20260912';
const VP3_AGENT_WORKFLOW_RUN_LIMIT_V1400=50;

function agent_workflow_schema_ready_v1400(?PDO $pdo=null): bool
{
    $pdo??=db();
    if(!$pdo)return false;
    foreach(['agent_workflow_runs','agent_workflow_actions','agent_workflow_events'] as $table)if(!table_exists($table))return false;
    foreach(['owner_user_id','workflow_type','status','dedupe_key','requires_approval','execution_target'] as $column)if(!column_exists('agent_workflow_runs',$column))return false;
    foreach(['run_id','sequence_no','status','execution_target','requires_approval'] as $column)if(!column_exists('agent_workflow_actions',$column))return false;
    return true;
}

function agent_workflow_ensure_schema_v1400(?PDO $pdo=null): void
{
    $pdo??=db();
    if(!$pdo)throw new RuntimeException('Database connection is unavailable.');
    $pdo->exec("CREATE TABLE IF NOT EXISTS agent_workflow_runs (
      id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
      owner_user_id INT UNSIGNED NOT NULL,
      agent_id BIGINT UNSIGNED NULL,
      workflow_type VARCHAR(80) NOT NULL DEFAULT 'agent_next_action',
      origin VARCHAR(40) NOT NULL DEFAULT 'brain',
      source_kind VARCHAR(100) NOT NULL DEFAULT '',
      source_key VARCHAR(190) NOT NULL DEFAULT '',
      source_hash CHAR(40) NOT NULL DEFAULT '',
      dedupe_key CHAR(64) NOT NULL,
      title VARCHAR(190) NOT NULL,
      goal TEXT NULL,
      coding_provider_result_json MEDIUMTEXT NULL,
      decision_summary TEXT NULL,
      status VARCHAR(32) NOT NULL DEFAULT 'queued',
      risk_level VARCHAR(16) NOT NULL DEFAULT 'low',
      requires_approval TINYINT(1) NOT NULL DEFAULT 0,
      approval_status VARCHAR(24) NOT NULL DEFAULT 'not_required',
      execution_target VARCHAR(24) NOT NULL DEFAULT 'cloud',
      capability_key VARCHAR(160) NOT NULL DEFAULT '',
      current_action_id BIGINT UNSIGNED NULL,
      attempt_count INT UNSIGNED NOT NULL DEFAULT 0,
      last_error_class VARCHAR(80) NOT NULL DEFAULT '',
      started_at DATETIME NULL,
      approved_at DATETIME NULL,
      completed_at DATETIME NULL,
      cancelled_at DATETIME NULL,
      created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
      updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
      UNIQUE KEY uq_agent_workflow_owner_dedupe (owner_user_id,dedupe_key),
      INDEX idx_agent_workflow_owner_status (owner_user_id,status,updated_at,id),
      INDEX idx_agent_workflow_source (owner_user_id,source_kind,source_key),
      INDEX idx_agent_workflow_agent (agent_id,status,updated_at,id),
      CONSTRAINT fk_agent_workflow_owner FOREIGN KEY (owner_user_id) REFERENCES users(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $pdo->exec("CREATE TABLE IF NOT EXISTS agent_workflow_actions (
      id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
      run_id BIGINT UNSIGNED NOT NULL,
      owner_user_id INT UNSIGNED NOT NULL,
      sequence_no INT UNSIGNED NOT NULL,
      action_key VARCHAR(120) NOT NULL DEFAULT '',
      action_type VARCHAR(40) NOT NULL DEFAULT 'execute',
      label VARCHAR(190) NOT NULL,
      summary TEXT NULL,
      status VARCHAR(32) NOT NULL DEFAULT 'queued',
      requires_approval TINYINT(1) NOT NULL DEFAULT 0,
      execution_target VARCHAR(24) NOT NULL DEFAULT 'cloud',
      capability_key VARCHAR(160) NOT NULL DEFAULT '',
      attempt_count INT UNSIGNED NOT NULL DEFAULT 0,
      result_summary TEXT NULL,
      result_json MEDIUMTEXT NULL,
      error_class VARCHAR(80) NOT NULL DEFAULT '',
      started_at DATETIME NULL,
      completed_at DATETIME NULL,
      created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
      updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
      UNIQUE KEY uq_agent_workflow_action_sequence (run_id,sequence_no),
      INDEX idx_agent_workflow_action_owner (owner_user_id,status,run_id,sequence_no),
      CONSTRAINT fk_agent_workflow_action_run FOREIGN KEY (run_id) REFERENCES agent_workflow_runs(id) ON DELETE CASCADE,
      CONSTRAINT fk_agent_workflow_action_owner FOREIGN KEY (owner_user_id) REFERENCES users(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $pdo->exec("CREATE TABLE IF NOT EXISTS agent_workflow_events (
      id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
      run_id BIGINT UNSIGNED NOT NULL,
      owner_user_id INT UNSIGNED NOT NULL,
      event_type VARCHAR(60) NOT NULL,
      from_status VARCHAR(32) NOT NULL DEFAULT '',
      to_status VARCHAR(32) NOT NULL DEFAULT '',
      actor_kind VARCHAR(32) NOT NULL DEFAULT 'system',
      summary VARCHAR(500) NOT NULL DEFAULT '',
      metadata_json TEXT NULL,
      created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
      INDEX idx_agent_workflow_event_run (run_id,id),
      INDEX idx_agent_workflow_event_owner (owner_user_id,created_at,id),
      CONSTRAINT fk_agent_workflow_event_run FOREIGN KEY (run_id) REFERENCES agent_workflow_runs(id) ON DELETE CASCADE,
      CONSTRAINT fk_agent_workflow_event_owner FOREIGN KEY (owner_user_id) REFERENCES users(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
}

function agent_workflow_text_v1400(mixed $value,int $limit=500): string
{
    $text=preg_replace('/\s+/u',' ',trim((string)$value))??'';
    return mb_strimwidth($text,0,max(1,$limit),'…');
}

function agent_workflow_json_v1400(mixed $value): string
{
    $json=json_encode($value,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE);
    return is_string($json)?$json:'{}';
}

function agent_workflow_public_json_v1400(string $json,bool $storeInitiativeDraft=false): array
{
    $decoded=json_decode($json,true);
    if(!is_array($decoded))return [];
    $safe=[];
    foreach(array_slice($decoded,0,30,true) as $key=>$value){
        $key=agent_workflow_text_v1400($key,80);
        if($key===''||preg_match('/(?:token|secret|password|credential|authorization|cookie|prompt|reasoning)/i',$key))continue;
        if($key==='initiative_draft'){
            if($storeInitiativeDraft&&is_string($value)&&mb_strlen($value)<=8000)$safe[$key]=$value;
            continue;
        }
        if($key==='initiative_site_episode'||$key==='initiative_site_intent'){
            if($storeInitiativeDraft&&($decoded['initiative_delivery']??null)==='delivered'
                &&is_string($value)&&preg_match('/^[a-f0-9]{64}$/D',$value))$safe[$key]=$value;
            continue;
        }
        if($key==='ob1_delivery_v13'){
            if($storeInitiativeDraft&&is_array($value)&&is_int($value['prepared']??null)&&$value['prepared']>0){
                $times=[];
                foreach(['prepared','held','released','delivered','withheld','private'] as $field)
                    if(is_int($value[$field]??null)&&$value[$field]>=$value['prepared'])$times[$field]=$value[$field];
                if(isset($times['held'])&&is_string($value['initial_hold']??null)&&preg_match('/^[a-z_]{1,48}$/D',$value['initial_hold']))
                    $times['initial_hold']=$value['initial_hold'];
                $safe[$key]=$times;
            }
            continue;
        }
        if($key==='initiative_question_hold'){
            if($storeInitiativeDraft){
                require_once __DIR__.'/agent-work-protocol-v1.php';
                if($hold=vp3_agent_protocol_hold_v1($decoded))$safe[$key]=$hold;
            }
            continue;
        }
        if($key==='storage_diagnostic'){
            // Keep initiative database evidence for the scoped DDD reader only.
            if($storeInitiativeDraft&&is_array($value)){
                require_once __DIR__.'/agent-specialist-diagnostics-v1.php';
                $safe+=vp3_specialist_workflow_storage_v1($value,$decoded['failure_phase']??null,$decoded['failure_cause']??null);
            }
            continue;
        }
        if($key==='initiative_tool_result'){
            if($storeInitiativeDraft&&is_array($value))$safe[$key]=agent_workflow_initiative_result_v1400($value);
            continue;
        }
        if($key==='role_reviews_v8'){
            if($storeInitiativeDraft&&is_array($value)){
                require_once __DIR__.'/agent-review-decisions-v8.php';
                $safe[$key]=vp3_review_safe_v8($value);
            }
            continue;
        }
        if($key==='ob1_leadership_v14'){
            if($storeInitiativeDraft&&is_array($value)){
                require_once __DIR__.'/agent-ob1-leadership-v14.php';
                if($index=vp3_leadership_safe_v14($value))$safe[$key]=$index;
            }
            continue;
        }
        if($key==='ob1_strategy_v13'){
            if($storeInitiativeDraft&&is_array($value)){
                require_once __DIR__.'/agent-ob1-strategy-v13.php';
                if($strategy=vp3_strategy_safe_v13($value))$safe[$key]=$strategy;
            }
            continue;
        }
        if($key==='ob1_assignment_run_ids'){
            if($storeInitiativeDraft&&is_array($value)&&array_is_list($value)&&count($value)<=8
                &&!array_filter($value,static fn(mixed $id):bool=>!is_int($id)||$id<1)
                &&count(array_unique($value))===count($value))$safe[$key]=$value;
            continue;
        }
        if($key==='eyes_visit_ref'){
            require_once __DIR__.'/agent-live-context-v1.php';
            if($storeInitiativeDraft&&vp3_live_context_eyes_visit_ref_v1($value))$safe[$key]=$value;
            continue;
        }
        if($key==='image_asset_ids'){
            if(is_array($value)&&array_is_list($value)&&count($value)>=1&&count($value)<=4
                &&!array_filter($value,static fn(mixed $id):bool=>!is_int($id)||$id<1)
                &&count(array_unique($value))===count($value))$safe[$key]=$value;
            continue;
        }
        if($key==='specialist_receipt'){
            // A bounded identity receipt is safe to retain; the private Soul
            // document and arbitrary nested provider data never enter history.
            require_once __DIR__.'/agent-specialist-catalog-v1.php';
            if(is_array($value)&&count($value)===3
                &&is_string($value['specialist_key']??null)&&isset(vp3_specialist_catalog_v1()[$value['specialist_key']])
                &&is_string($value['specialist_soul_revision']??null)&&preg_match('/\A[a-f0-9]{64}\z/D',$value['specialist_soul_revision'])
                &&is_int($value['specialist_soul_version']??null)&&$value['specialist_soul_version']>=0){
                $safe[$key]=array_intersect_key($value,array_flip(['specialist_key','specialist_soul_revision','specialist_soul_version']));
            }
            continue;
        }
        if(is_scalar($value)||$value===null)$safe[$key]=agent_workflow_text_v1400($value??'',$key==='mission_output'?16000:500);
    }
    return $safe;
}

/** Private worker storage has a bounded schema; ordinary workflow projections omit it. */
function agent_workflow_initiative_result_v1400(array $value): array
{
    $output=$value['output']??null;
    if(($output['type']??null)==='initiative_youtube_offer'){
        require_once __DIR__.'/agent-initiative-youtube-offer-v1.php';
        return vp3_initiative_youtube_offer_normalize_v1($value)??[];
    }
    if(($output['type']??null)==='initiative_coordination'){
        require_once __DIR__.'/agent-coordination-work-v1.php';
        return vp3_coordination_result_normalize_v1($value)??[];
    }
    if(($output['type']??null)==='initiative_starter_playlist'){
        require_once __DIR__.'/agent-initiative-creative-starters-v1.php';
        return vp3_starter_playlist_tool_result_v1($value)??[];
    }
    if(($output['type']??null)==='initiative_brainstorm_report'){
        require_once __DIR__.'/agent-initiative-brainstorm-specialist-v1.php';
        return vp3_brainstorm_tool_result_v1($value)??[];
    }
    if(($output['type']??null)==='initiative_curiosity_analysis'){
        require_once __DIR__.'/agent-initiative-curiosity-analysis-v1.php';
        return vp3_curiosity_analysis_tool_result_v1($value)??[];
    }
    if(($output['type']??null)==='initiative_curiosity_gmail_reply'){
        require_once __DIR__.'/agent-curiosity-gmail-draft-v1.php';
        return vp3_curiosity_gmail_tool_result_v1($value)??[];
    }
    if(($output['type']??null)==='initiative_brainstorm'){
        require_once __DIR__.'/agent-initiative-brainstorm-v1.php';
        return vp3_initiative_brainstorm_tool_result_v1($value)??[];
    }
    if(($output['type']??null)==='initiative_canvas'){
        require_once __DIR__.'/agent-initiative-canvas-v1.php';
        return vp3_initiative_canvas_tool_result_v1($value)??[];
    }
    if(($output['type']??null)==='initiative_image_concept'){
        require_once __DIR__.'/agent-initiative-image-v1.php';
        return vp3_initiative_image_tool_result_v1($value)??[];
    }
    if(in_array($output['type']??null,['initiative_artist_research','initiative_topic_research'],true)){
        require_once __DIR__.'/agent-artist-research-v1.php';
        return vp3_initiative_research_tool_result_v1($value)??[];
    }
    $safe=[];
    if(is_string($value['draft']??null)&&mb_strlen($value['draft'])<=8000)$safe['draft']=$value['draft'];
    if(is_string($value['preparation_history_revision']??null)&&preg_match('/\A[a-f0-9]{64}\z/D',$value['preparation_history_revision'])){
        $safe['preparation_history_revision']=$value['preparation_history_revision'];
    }
    $sources=[];
    foreach(is_array($value['sources']??null)?array_slice($value['sources'],0,16):[] as $row){
        if(!is_array($row)||!is_string($row['source']??null)||!is_string($row['title']??null))continue;
        $source=['source'=>mb_substr($row['source'],0,190),'title'=>mb_substr($row['title'],0,190)];
        if(is_string($row['url']??null)&&str_starts_with($row['url'],'/')&&!str_starts_with($row['url'],'//')
            &&!str_contains($row['url'],'\\'))$source['url']=mb_substr($row['url'],0,1900);
        $sources[]=$source;
    }
    if($sources)$safe['sources']=$sources;
    if(function_exists('vp3_tool_receipt_normalize_v1')&&($receipt=vp3_tool_receipt_normalize_v1($value['tool_receipt']??null))!==null){
        $safe['tool_receipt']=$receipt;
    }
    if(!is_array($output))return $safe;
    if(($output['type']??'')==='initiative_chat_check_in'&&($output['status']??'')==='draft_ready'
        &&is_int($output['conversation_id']??null)&&$output['conversation_id']>0
        &&is_int($output['agent_id']??null)&&$output['agent_id']>=0
        &&is_string($output['conversation_revision']??null)&&preg_match('/\A[a-f0-9]{64}\z/D',$output['conversation_revision'])
        &&is_array($output['message_ids']??null)&&array_is_list($output['message_ids'])&&count($output['message_ids'])<=24
        &&(!array_key_exists('delivery_preference',$output)||in_array($output['delivery_preference'],['text','voice'],true))
        &&!array_filter($output['message_ids'],static fn(mixed $id):bool=>!is_int($id)||$id<1)){
        $safe['output']=array_intersect_key($output,array_flip(['type','status','conversation_id','agent_id','conversation_revision','message_ids','delivery_preference']));
        if(isset($output['eyes_visit_ref'])){
            require_once __DIR__.'/agent-live-context-v1.php';
            if(vp3_live_context_eyes_visit_ref_v1($output['eyes_visit_ref']))$safe['output']['eyes_visit_ref']=$output['eyes_visit_ref'];
        }
        if(isset($output['curiosity_email_reply'])){
            require_once __DIR__.'/agent-curiosity-gmail-outcomes-v1.php';
            $marker=vp3_curiosity_gmail_checkin_marker_v1($output['curiosity_email_reply']);
            if($marker!==null)$safe['output']['curiosity_email_reply']=$marker;
        }
    }elseif(($output['type']??'')==='initiative_record_read'&&in_array($output['tool']??'', ['brain.read','knowledge.search'],true)
        &&in_array($output['status']??'', ['read_complete','no_matches'],true)){
        $revisions=[];
        foreach(is_array($output['source_revisions']??null)?array_slice($output['source_revisions'],0,16,true):[] as $ref=>$revision){
            if(is_string($ref)&&strlen($ref)<=190&&is_string($revision)&&preg_match('/\A[a-f0-9]{64}\z/D',$revision))$revisions[$ref]=$revision;
        }
        $safe['output']=['type'=>$output['type'],'tool'=>$output['tool'],'status'=>$output['status'],'source_revisions'=>$revisions];
    }elseif(($output['type']??'')==='initiative_capability_read'){
        require_once __DIR__.'/agent-capability-contract-v1.php';
        $definition=is_string($output['tool']??null)?(vp3_capability_contract_adapters_v1()[$output['tool']]??null):null;
        $revisions=$output['source_revisions']??null;$receipt=$safe['tool_receipt']??null;
        $operation=match($output['tool']??null){'transcripts.read','products.content.prepare','live.context.read'=>'read',
            'missions.evidence.read'=>'inspect','tasks.lists.read'=>'show',default=>'list'};
        $valid=is_array($definition)&&($output['version']??null)===1
            &&in_array($output['status']??'', ['read_complete','no_matches'],true)
            &&is_int($output['owner_user_id']??null)&&$output['owner_user_id']>0
            &&is_int($output['agent_id']??null)&&$output['agent_id']>=0
            &&is_int($output['conversation_id']??null)&&$output['conversation_id']>0
            &&is_string($output['primary']??null)&&strlen($output['primary'])<=190
            &&preg_match($definition['source_pattern'],$output['primary'])===1
            &&is_array($revisions)&&count($revisions)>0&&count($revisions)<=5&&isset($revisions[$output['primary']])
            &&is_string($output['read_fingerprint']??null)&&preg_match('/\A[a-f0-9]{64}\z/D',$output['read_fingerprint'])
            &&is_string($output['coverage_fingerprint']??null)&&preg_match('/\A[a-f0-9]{64}\z/D',$output['coverage_fingerprint'])
            &&in_array($output['coverage_state']??'', ['ready','limited','bounded'],true)
            &&is_int($output['record_count']??null)&&$output['record_count']>=0&&$output['record_count']<=20
            &&is_array($receipt)&&$receipt['capability']===$definition['foreground_capability']
            &&$receipt['operation']===$operation&&$receipt['record_id']===0
            &&$receipt['status']===$output['status']&&$receipt['count']===$output['record_count']
            &&($output['status']==='no_matches'?($output['record_count']===0):($output['record_count']>0));
        if($valid)foreach($revisions as $ref=>$revision){
            if(!is_string($ref)||$ref===''||strlen($ref)>190||!is_string($revision)||!preg_match('/\A[a-f0-9]{64}\z/D',$revision)){$valid=false;break;}
        }
        if($valid){
            $safe['output']=array_intersect_key($output,array_flip(['type','version','tool','status','owner_user_id','agent_id',
                'conversation_id','primary','source_revisions','read_fingerprint','record_count','coverage_fingerprint','coverage_state']));
            if(in_array($output['tool'],['tasks.read','tasks.lists.read','reminders.read'],true)){
                require_once __DIR__.'/agent-tool-json-v1.php';
                $safe['output']+=vp3_initiative_office_report_details_v1($output,true);
            }
        }
    }elseif(($output['type']??'')==='initiative_workbench_review'&&($output['status']??'')==='review_required'){
        $action=$output['review_action']??null;
        if(is_array($action)&&in_array($action['tool']??'', ['product','screen','mission','marketing'],true)
            &&is_string($action['source_id']??null)&&$action['source_id']!==''&&strlen($action['source_id'])<=190
            &&is_string($action['source_revision']??null)&&preg_match('/\A[a-f0-9]{64}\z/D',$action['source_revision'])){
            $safe['output']=['type'=>$output['type'],'status'=>$output['status'],
                'review_action'=>array_intersect_key($action,array_flip(['tool','source_id','source_revision']))];
        }
    }elseif(($output['type']??'')==='initiative_specialist_review'&&($output['status']??'')==='approval_pending'
        &&is_string($output['mission_id']??null)&&preg_match('/\A[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}\z/D',$output['mission_id'])
        &&is_int($output['job_id']??null)&&$output['job_id']>0){
        $safe['output']=['type'=>$output['type'],'status'=>$output['status'],'mission_id'=>$output['mission_id'],'job_id'=>$output['job_id'],
            'review_url'=>'/missions.php?mission='.$output['mission_id']];
    }
    return $safe;
}

function agent_workflow_allowed_transition_v1400(string $from,string $to): bool
{
    $map=[
        'queued'=>['planning','cancelled'],
        'planning'=>['approval_pending','approved','failed','cancelled'],
        'approval_pending'=>['approved','cancelled'],
        'approved'=>['executing','cancelled'],
        'executing'=>['completed','failed','cancelled'],
        'failed'=>['queued','cancelled'],
        'completed'=>[],
        'cancelled'=>[],
    ];
    return in_array($to,$map[$from]??[],true);
}

function agent_workflow_event_v1400(PDO $pdo,int $ownerUserId,int $runId,string $eventType,string $fromStatus,string $toStatus,string $actorKind,string $summary,array $metadata=[]): void
{
    $stmt=$pdo->prepare('INSERT INTO agent_workflow_events (run_id,owner_user_id,event_type,from_status,to_status,actor_kind,summary,metadata_json) VALUES (?,?,?,?,?,?,?,?)');
    $stmt->execute([$runId,$ownerUserId,agent_workflow_text_v1400($eventType,60),agent_workflow_text_v1400($fromStatus,32),agent_workflow_text_v1400($toStatus,32),agent_workflow_text_v1400($actorKind,32),agent_workflow_text_v1400($summary,500),$metadata?agent_workflow_json_v1400($metadata):null]);
}

function agent_workflow_row_v1400(PDO $pdo,int $ownerUserId,int $runId,bool $forUpdate=false): ?array
{
    if($ownerUserId<1||$runId<1||!agent_workflow_schema_ready_v1400($pdo))return null;
    $stmt=$pdo->prepare('SELECT * FROM agent_workflow_runs WHERE id=? AND owner_user_id=? LIMIT 1'.($forUpdate?' FOR UPDATE':''));
    $stmt->execute([$runId,$ownerUserId]);$row=$stmt->fetch();
    return is_array($row)?$row:null;
}

function agent_workflow_actions_v1400(PDO $pdo,int $ownerUserId,int $runId): array
{
    $stmt=$pdo->prepare('SELECT * FROM agent_workflow_actions WHERE run_id=? AND owner_user_id=? ORDER BY sequence_no,id');$stmt->execute([$runId,$ownerUserId]);
    return $stmt->fetchAll()?:[];
}

function agent_workflow_events_v1400(PDO $pdo,int $ownerUserId,int $runId,int $limit=80): array
{
    $limit=max(1,min(200,$limit));$stmt=$pdo->prepare('SELECT * FROM agent_workflow_events WHERE run_id=? AND owner_user_id=? ORDER BY id DESC LIMIT '.$limit);$stmt->execute([$runId,$ownerUserId]);
    return $stmt->fetchAll()?:[];
}

/** These actions bind approval and source access to one saved owner Chat. */
function agent_workflow_owner_chat_action_v1400(array $row): bool
{
    return in_array($row['capability_key']??'',['initiative.action','meeting.chat_action'],true)
        ||in_array($row['source_kind']??'',['agent_initiative_action','meeting_chat_action'],true);
}

function agent_workflow_assert_generic_v1400(array $row): void
{
    if(agent_workflow_owner_chat_action_v1400($row))throw new RuntimeException('Review this action in its original owner Chat.',409);
}

function agent_workflow_public_action_v1400(array $row,bool $private=false): array
{
    return [
        'id'=>(int)($row['id']??0),'sequence_no'=>(int)($row['sequence_no']??0),'action_key'=>(string)($row['action_key']??''),'action_type'=>(string)($row['action_type']??''),
        'label'=>(string)($row['label']??''),'summary'=>(string)($row['summary']??''),'status'=>(string)($row['status']??''),'requires_approval'=>!empty($row['requires_approval']),
        'execution_target'=>(string)($row['execution_target']??'cloud'),'capability_key'=>(string)($row['capability_key']??''),'attempt_count'=>(int)($row['attempt_count']??0),
        'result_summary'=>(string)($row['result_summary']??''),'result'=>$private||agent_workflow_owner_chat_action_v1400($row)?[]:agent_workflow_public_json_v1400((string)($row['result_json']??'')),'error_class'=>(string)($row['error_class']??''),
        'started_at'=>(string)($row['started_at']??''),'completed_at'=>(string)($row['completed_at']??''),'updated_at'=>(string)($row['updated_at']??''),
    ];
}

function agent_workflow_public_event_v1400(array $row): array
{
    return ['id'=>(int)($row['id']??0),'event_type'=>(string)($row['event_type']??''),'from_status'=>(string)($row['from_status']??''),'to_status'=>(string)($row['to_status']??''),'actor_kind'=>(string)($row['actor_kind']??''),'summary'=>(string)($row['summary']??''),'metadata'=>agent_workflow_public_json_v1400((string)($row['metadata_json']??'')),'created_at'=>(string)($row['created_at']??'')];
}

function agent_workflow_public_run_v1400(PDO $pdo,array $row,bool $includeHistory=false): array
{
    $ownerUserId=(int)($row['owner_user_id']??0);$runId=(int)($row['id']??0);$private=agent_workflow_owner_chat_action_v1400($row);
    $out=[
        'id'=>$runId,'workflow_type'=>(string)($row['workflow_type']??''),'origin'=>(string)($row['origin']??''),'source_kind'=>(string)($row['source_kind']??''),'source_key'=>(string)($row['source_key']??''),
        'title'=>(string)($row['title']??''),'goal'=>$private||in_array($row['source_kind']??'',['agent_initiative','agent_initiative_action','coding_canvas'],true)?'':(string)($row['goal']??''),'decision_summary'=>(string)($row['decision_summary']??''),'status'=>(string)($row['status']??''),'risk_level'=>(string)($row['risk_level']??'low'),
        'requires_approval'=>!empty($row['requires_approval']),'approval_status'=>(string)($row['approval_status']??'not_required'),'execution_target'=>(string)($row['execution_target']??'cloud'),'capability_key'=>(string)($row['capability_key']??''),
        'current_action_id'=>(int)($row['current_action_id']??0),'attempt_count'=>(int)($row['attempt_count']??0),'last_error_class'=>(string)($row['last_error_class']??''),'started_at'=>(string)($row['started_at']??''),'approved_at'=>(string)($row['approved_at']??''),
        'completed_at'=>(string)($row['completed_at']??''),'cancelled_at'=>(string)($row['cancelled_at']??''),'created_at'=>(string)($row['created_at']??''),'updated_at'=>(string)($row['updated_at']??''),
    ];
    if($includeHistory&&$ownerUserId>0&&$runId>0){$out['actions']=array_map(static fn(array $action):array=>agent_workflow_public_action_v1400($action,$private),agent_workflow_actions_v1400($pdo,$ownerUserId,$runId));$out['events']=array_map('agent_workflow_public_event_v1400',agent_workflow_events_v1400($pdo,$ownerUserId,$runId));}
    return $out;
}

function agent_workflow_recent_v1400(PDO $pdo,array $user,int $limit=20): array
{
    $ownerUserId=(int)($user['id']??0);$limit=max(1,min(VP3_AGENT_WORKFLOW_RUN_LIMIT_V1400,$limit));
    if($ownerUserId<1||!agent_workflow_schema_ready_v1400($pdo))return [];
    $stmt=$pdo->prepare('SELECT * FROM agent_workflow_runs WHERE owner_user_id=? ORDER BY updated_at DESC,id DESC LIMIT '.$limit);$stmt->execute([$ownerUserId]);return $stmt->fetchAll()?:[];
}

function agent_workflow_active_summary_v1400(PDO $pdo,array $user,int $limit=6): array
{
    $ownerUserId=(int)($user['id']??0);$limit=max(1,min(12,$limit));if($ownerUserId<1||!agent_workflow_schema_ready_v1400($pdo))return [];
    $stmt=$pdo->prepare("SELECT * FROM agent_workflow_runs WHERE owner_user_id=? AND status NOT IN ('completed','cancelled') ORDER BY updated_at DESC,id DESC LIMIT ".$limit);$stmt->execute([$ownerUserId]);$out=[];
    foreach($stmt->fetchAll()?:[] as $row)$out[]=agent_workflow_public_run_v1400($pdo,$row,false);return $out;
}

function agent_workflow_find_brain_priority_v1400(array $user,string $key,string $hash=''): ?array
{
    $key=trim($key);$hash=trim($hash);if($key===''||!function_exists('agent_cognitive_loop_v310_state'))return null;
    $state=agent_cognitive_loop_v310_state($user);
    foreach((array)($state['priorities']??[]) as $priority){if(!is_array($priority))continue;if((string)($priority['key']??'')!==$key)continue;if($hash!==''&&(string)($priority['suggestion_hash']??'')!==$hash)continue;return $priority;}
    return null;
}

function agent_workflow_type_v1400(array $priority): string
{
    $source=(string)($priority['source']??'');$title=mb_strtolower((string)($priority['title']??''));
    // HomeServer is the execution target, not a separate calendar action type.
    if(str_starts_with($source,'homeserver_'))$source=substr($source,11);
    if($source==='calendar_conflict')return 'calendar_conflict_resolution';
    if(in_array($source,['calendar_upcoming','calendar_priority'],true))return 'calendar_commitment_prep';
    if(str_contains($title,'follow-up')||str_contains($title,'follow up'))return 'post_meeting_followup';
    if(str_contains($source,'commerce'))return 'commerce_followup';
    return 'agent_next_action';
}

function agent_workflow_capability_v1400(string $workflowType): string
{
    return match($workflowType){'calendar_conflict_resolution'=>'calendar.review_conflict','calendar_commitment_prep'=>'calendar.prepare_commitment','post_meeting_followup'=>'scheduling.prepare_followup','commerce_followup'=>'commerce.review_next_action',default=>'agent.next_action'};
}

function agent_workflow_execution_target_v1400(array $priority): string
{
    $source=mb_strtolower((string)($priority['source']??''));
    return str_starts_with($source,'homeserver_')||str_contains($source,'local_private')?'homeserver':'cloud';
}

/** A named local model can constrain an existing HomeServer job, never reroute a Cloud action. */
function agent_workflow_select_execution_r7(array $priority,bool $durable,mixed $choice): array
{
    if(!$durable||agent_workflow_execution_target_v1400($priority)!=='homeserver'
        ||(function_exists('vp3_participant_scope_v1')&&vp3_participant_scope_v1()!==null)){
        throw new RuntimeException('Only the owner can select a model for a HomeServer job.');
    }
    require_once __DIR__.'/homeserver-executor-r7.php';
    $execution=homeserver_executor_r7_request($choice);
    if(array_key_exists('execution_r7',$priority)&&homeserver_executor_r7_request($priority['execution_r7'])!==$execution){
        throw new RuntimeException('This priority already specifies a different HomeServer model.');
    }
    $priority['execution_r7']=$execution;
    return $priority;
}

function agent_workflow_create_from_priority_v1400(PDO $pdo,array $user,array $priority,?int $agentId=null): array
{
    require_once __DIR__.'/agent-specialist-native-v1.php';
    if(!agent_workflow_schema_ready_v1400($pdo))throw new RuntimeException('Agent Workflows are not ready. An administrator needs to run the database upgrade.');
    $ownerUserId=(int)($user['id']??0);if($ownerUserId<1)throw new RuntimeException('A signed-in account is required.');
    $key=agent_workflow_text_v1400($priority['key']??'',190);$hash=agent_workflow_text_v1400($priority['suggestion_hash']??$priority['hash']??'',40);$title=agent_workflow_text_v1400($priority['title']??'',190);
    if($key===''||$title==='')throw new RuntimeException('This Brain priority cannot start a workflow.');
    $source=agent_workflow_text_v1400($priority['source']??'agent_brain',100);$workflowType=agent_workflow_type_v1400($priority);$capability=agent_workflow_capability_v1400($workflowType);$target=agent_workflow_execution_target_v1400($priority);
    $created=['source'=>$source,'key'=>$key];
    if(array_key_exists('execution_r7',$priority)){
        if($target!=='homeserver')throw new RuntimeException('The requested workflow does not run on HomeServer.');
        require_once __DIR__.'/homeserver-executor-r7.php';
        $created['execution_r7']=homeserver_executor_r7_request($priority['execution_r7']);
    }
    $goal=agent_workflow_text_v1400($priority['prompt']??$title,2000);$decision=agent_workflow_text_v1400($priority['reason']??$title,1500);$dedupe=hash('sha256','brain|'.$ownerUserId.'|'.$key.'|'.$hash);
    $action=['source'=>$source,'title'=>$title,'prompt'=>$goal,'score'=>(float)($priority['score']??0.5),'hash'=>$hash!==''?$hash:sha1($source.'|'.$key),'action_id'=>(string)($priority['action_id']??'workflow-action-'.sha1($key))];
    $event=['id'=>(string)($priority['event_id']??'workflow-event-'.sha1($key))];
    $plan=function_exists('agent_action_v124_plan')?agent_action_v124_plan($action,$event,[]):['risk'=>['level'=>(string)($priority['risk_level']??'low'),'requires_approval'=>!empty($priority['requires_approval'])],'requires_approval'=>!empty($priority['requires_approval']),'steps'=>[['id'=>'execute','kind'=>'execute','label'=>'Execute next action','instruction'=>$goal,'requires_approval'=>!empty($priority['requires_approval'])]]];
    $risk=is_array($plan['risk']??null)?$plan['risk']:[];$requiresApproval=!empty($plan['requires_approval'])||!empty($risk['requires_approval']);$riskLevel=in_array((string)($risk['level']??''),['low','medium','high'],true)?(string)$risk['level']:'low';
    try{
        $pdo->beginTransaction();
        $stmt=$pdo->prepare("INSERT INTO agent_workflow_runs (owner_user_id,agent_id,workflow_type,origin,source_kind,source_key,source_hash,dedupe_key,title,goal,decision_summary,status,risk_level,requires_approval,approval_status,execution_target,capability_key) VALUES (?,?,?,?,?,?,?,?,?,?,?,'queued',?,?,?,?,?)");
        $stmt->execute([$ownerUserId,$agentId&&$agentId>0?$agentId:null,$workflowType,'brain',$source,$key,$hash,$dedupe,$title,$goal,$decision,$riskLevel,$requiresApproval?1:0,$requiresApproval?'pending':'not_required',$target,$capability]);$runId=(int)$pdo->lastInsertId();
        agent_workflow_event_v1400($pdo,$ownerUserId,$runId,'created','','queued','agent','Workflow created from canonical Agent Brain priority.',$created);
        $pdo->prepare("UPDATE agent_workflow_runs SET status='planning' WHERE id=? AND owner_user_id=?")->execute([$runId,$ownerUserId]);agent_workflow_event_v1400($pdo,$ownerUserId,$runId,'planned','queued','planning','system','Canonical v124 action plan attached to workflow.',['workflow_type'=>$workflowType]);
        $steps=array_values(array_filter((array)($plan['steps']??[]),'is_array'));if(!$steps)$steps=[['id'=>'execute','kind'=>'execute','label'=>'Execute next action','instruction'=>$goal,'requires_approval'=>$requiresApproval]];
        $insert=$pdo->prepare('INSERT INTO agent_workflow_actions (run_id,owner_user_id,sequence_no,action_key,action_type,label,summary,status,requires_approval,execution_target,capability_key) VALUES (?,?,?,?,?,?,?,?,?,?,?)');
        foreach($steps as $index=>$step){$stepRequires=!empty($step['requires_approval']);$kind=agent_workflow_text_v1400($step['kind']??'execute',40);$stepTarget=$kind==='execute'?$target:'cloud';$stepCapability=$kind==='execute'?$capability:'';$insert->execute([$runId,$ownerUserId,$index+1,agent_workflow_text_v1400($step['id']??('step-'.($index+1)),120),$kind,agent_workflow_text_v1400($step['label']??'Workflow action',190),agent_workflow_text_v1400($step['instruction']??'',1500),$stepRequires?'approval_pending':'queued',$stepRequires?1:0,$stepTarget,$stepCapability]);}
        if (($specialistId=vp3_specialist_native_capability_v1($capability))!==null) {
            vp3_specialist_native_job_v1($pdo,$user,$specialistId,true,'distributed',(string)$runId,true);
        }
        $final=$requiresApproval?'approval_pending':'approved';$pdo->prepare('UPDATE agent_workflow_runs SET status=?,approval_status=? WHERE id=? AND owner_user_id=?')->execute([$final,$requiresApproval?'pending':'not_required',$runId,$ownerUserId]);
        agent_workflow_event_v1400($pdo,$ownerUserId,$runId,$requiresApproval?'approval_requested':'approval_not_required','planning',$final,'system',$requiresApproval?'Workflow is waiting for explicit approval.':'Workflow plan is ready; no approval is required.',['risk_level'=>$riskLevel]);$pdo->commit();
        $row=agent_workflow_row_v1400($pdo,$ownerUserId,$runId);if(!$row)throw new RuntimeException('Workflow could not be loaded.');return agent_workflow_public_run_v1400($pdo,$row,true);
    }catch(PDOException $e){
        if($pdo->inTransaction())$pdo->rollBack();
        if((string)$e->getCode()==='23000'){
            $stmt=$pdo->prepare('SELECT * FROM agent_workflow_runs WHERE owner_user_id=? AND dedupe_key=? LIMIT 1');
            $stmt->execute([$ownerUserId,$dedupe]);$existing=$stmt->fetch();
            if(is_array($existing)){
                if(isset($created['execution_r7'])&&homeserver_executor_r7_job($pdo,$ownerUserId,(int)$existing['id'])!==$created['execution_r7']){
                    throw new RuntimeException('This workflow was already scheduled with another model.',409);
                }
                return agent_workflow_public_run_v1400($pdo,$existing,true);
            }
        }
        throw $e;
    }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
}

function agent_workflow_approve_v1400(PDO $pdo,array $user,int $runId,string $actorKind='user'): array
{
    $ownerUserId=(int)($user['id']??0);if($ownerUserId<1)throw new RuntimeException('A signed-in account is required.');
    $ownsTransaction=!$pdo->inTransaction();try{if($ownsTransaction)$pdo->beginTransaction();$row=agent_workflow_row_v1400($pdo,$ownerUserId,$runId,true);if(!$row)throw new RuntimeException('Workflow not found.');agent_workflow_assert_generic_v1400($row);if((string)$row['status']!=='approval_pending')throw new RuntimeException('This workflow is not waiting for approval.');
        $pdo->prepare("UPDATE agent_workflow_runs SET status='approved',approval_status='approved',approved_at=UTC_TIMESTAMP() WHERE id=? AND owner_user_id=? AND status='approval_pending'")->execute([$runId,$ownerUserId]);$pdo->prepare("UPDATE agent_workflow_actions SET status='queued' WHERE run_id=? AND owner_user_id=? AND status='approval_pending'")->execute([$runId,$ownerUserId]);agent_workflow_event_v1400($pdo,$ownerUserId,$runId,'approved','approval_pending','approved',$actorKind,$actorKind==='scheduler'?'Scheduled plan approved under the owner’s recurring grant.':'User explicitly approved the workflow plan.');if($ownsTransaction)$pdo->commit();
    }catch(Throwable $e){if($ownsTransaction&&$pdo->inTransaction())$pdo->rollBack();throw $e;}
    $row=agent_workflow_row_v1400($pdo,$ownerUserId,$runId);return agent_workflow_public_run_v1400($pdo,$row?:[],true);
}

function agent_workflow_cancel_v1400(PDO $pdo,array $user,int $runId,string $actorKind='user'): array
{
    $ownerUserId=(int)($user['id']??0);if($ownerUserId<1)throw new RuntimeException('A signed-in account is required.');
    try{$pdo->beginTransaction();$row=agent_workflow_row_v1400($pdo,$ownerUserId,$runId,true);if(!$row)throw new RuntimeException('Workflow not found.');agent_workflow_assert_generic_v1400($row);$from=(string)$row['status'];if(in_array($from,['completed','cancelled'],true))throw new RuntimeException('This workflow is already closed.');
        $pdo->prepare("UPDATE agent_workflow_runs SET status='cancelled',approval_status=IF(approval_status='pending','rejected',approval_status),cancelled_at=UTC_TIMESTAMP(),current_action_id=NULL WHERE id=? AND owner_user_id=?")->execute([$runId,$ownerUserId]);$pdo->prepare("UPDATE agent_workflow_actions SET status='cancelled',completed_at=COALESCE(completed_at,UTC_TIMESTAMP()) WHERE run_id=? AND owner_user_id=? AND status NOT IN ('completed','cancelled','failed')")->execute([$runId,$ownerUserId]);agent_workflow_event_v1400($pdo,$ownerUserId,$runId,'cancelled',$from,'cancelled',$actorKind,'Workflow cancelled before further execution.');$pdo->commit();
    }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
    $row=agent_workflow_row_v1400($pdo,$ownerUserId,$runId);return agent_workflow_public_run_v1400($pdo,$row?:[],true);
}

function agent_workflow_retry_v1400(PDO $pdo,array $user,int $runId): array
{
    $ownerUserId=(int)($user['id']??0);if($ownerUserId<1)throw new RuntimeException('A signed-in account is required.');
    try{$pdo->beginTransaction();$row=agent_workflow_row_v1400($pdo,$ownerUserId,$runId,true);if(!$row)throw new RuntimeException('Workflow not found.');agent_workflow_assert_generic_v1400($row);if((string)$row['status']!=='failed')throw new RuntimeException('Only a failed workflow can be retried.');
        if(($row['source_kind']??'')==='agent_initiative'&&($row['last_error_class']??'')==='outcome_uncertain')
            throw new RuntimeException('This attempt needs provider reconciliation before retry.',409);
        if (($row['source_kind'] ?? '') === 'coding_canvas') throw new RuntimeException('Start a new Coding Agent request from Chat.',409);
        $pdo->prepare("UPDATE agent_workflow_runs SET status='queued',last_error_class='',current_action_id=NULL,started_at=NULL,completed_at=NULL WHERE id=? AND owner_user_id=?")->execute([$runId,$ownerUserId]);$pdo->prepare("UPDATE agent_workflow_actions SET status=CASE WHEN requires_approval=1 AND ?='pending' THEN 'approval_pending' ELSE 'queued' END,result_summary='',result_json=NULL,error_class='',started_at=NULL,completed_at=NULL WHERE run_id=? AND owner_user_id=? AND status='failed'")->execute([(string)$row['approval_status'],$runId,$ownerUserId]);
        $next=(string)$row['approval_status']==='pending'?'approval_pending':'approved';$pdo->prepare('UPDATE agent_workflow_runs SET status=? WHERE id=? AND owner_user_id=?')->execute([$next,$runId,$ownerUserId]);agent_workflow_event_v1400($pdo,$ownerUserId,$runId,'retry_requested','failed',$next,'user','User requested a retry of the failed workflow.');$pdo->commit();
    }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
    $row=agent_workflow_row_v1400($pdo,$ownerUserId,$runId);return agent_workflow_public_run_v1400($pdo,$row?:[],true);
}

/** Server-side executor hook. Browser APIs do not expose this transition. */
function agent_workflow_claim_next_action_v1400(PDO $pdo,array $user,int $runId,string $executor='cloud'): ?array
{
    $ownerUserId=(int)($user['id']??0);if($ownerUserId<1||!in_array($executor,['cloud','homeserver'],true))return null;
    try{
        $pdo->beginTransaction();$run=agent_workflow_row_v1400($pdo,$ownerUserId,$runId,true);
        if(!$run||agent_workflow_owner_chat_action_v1400($run)||!in_array((string)$run['status'],['approved','executing'],true)){if($pdo->inTransaction())$pdo->rollBack();return null;}
        // The locked run row is the single-executor gate. A second caller must wait until the active action reports a result.
        if((string)$run['status']==='executing'&&(int)($run['current_action_id']??0)>0){$pdo->commit();return null;}
        // Global sequence wins over runtime affinity: neither Cloud nor HomeServer may skip an earlier queued step.
        $stmt=$pdo->prepare("SELECT * FROM agent_workflow_actions WHERE run_id=? AND owner_user_id=? AND status='queued' ORDER BY sequence_no,id LIMIT 1 FOR UPDATE");$stmt->execute([$runId,$ownerUserId]);$action=$stmt->fetch();
        if(!$action||agent_workflow_owner_chat_action_v1400($action)){$pdo->commit();return null;}
        if((string)($action['execution_target']??'cloud')!==$executor){$pdo->commit();return null;}
        $actionId=(int)$action['id'];$from=(string)$run['status'];$pdo->prepare("UPDATE agent_workflow_actions SET status='executing',attempt_count=attempt_count+1,started_at=COALESCE(started_at,UTC_TIMESTAMP()) WHERE id=? AND owner_user_id=? AND status='queued'")->execute([$actionId,$ownerUserId]);$pdo->prepare("UPDATE agent_workflow_runs SET status='executing',current_action_id=?,attempt_count=attempt_count+IF(status='approved',1,0),started_at=COALESCE(started_at,UTC_TIMESTAMP()) WHERE id=? AND owner_user_id=?")->execute([$actionId,$runId,$ownerUserId]);
        if($from==='approved')agent_workflow_event_v1400($pdo,$ownerUserId,$runId,'execution_started','approved','executing','executor','Workflow execution started.',['executor'=>$executor]);agent_workflow_event_v1400($pdo,$ownerUserId,$runId,'action_started','executing','executing','executor','Workflow action started.',['action_id'=>$actionId,'executor'=>$executor]);$pdo->commit();
        $action['status']='executing';$action['attempt_count']=(int)$action['attempt_count']+1;return agent_workflow_public_action_v1400($action);
    }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
}

/** Server-side structured-result hook for Cloud or paired HomeServer executors. */
function agent_workflow_record_action_result_v1400(PDO $pdo,array $user,int $runId,int $actionId,bool $success,string $summary,array $result=[],string $errorClass=''): array
{
    $ownerUserId=(int)($user['id']??0);if($ownerUserId<1)throw new RuntimeException('A signed-in account is required.');$summary=agent_workflow_text_v1400($summary,1500);$errorClass=agent_workflow_text_v1400($errorClass,80);
    try{
        $pdo->beginTransaction();$run=agent_workflow_row_v1400($pdo,$ownerUserId,$runId,true);if($run)agent_workflow_assert_generic_v1400($run);if(!$run||(string)$run['status']!=='executing'||(int)($run['current_action_id']??0)!==$actionId)throw new RuntimeException('Workflow action is not the active execution.');
        $stmt=$pdo->prepare('SELECT * FROM agent_workflow_actions WHERE id=? AND run_id=? AND owner_user_id=? LIMIT 1 FOR UPDATE');$stmt->execute([$actionId,$runId,$ownerUserId]);$action=$stmt->fetch();if(!$action||(string)$action['status']!=='executing')throw new RuntimeException('Workflow action is not executing.');agent_workflow_assert_generic_v1400($action);
        $safeResult=$result?agent_workflow_public_json_v1400(agent_workflow_json_v1400($result)):[];
        $actionStatus=$success?'completed':'failed';$pdo->prepare('UPDATE agent_workflow_actions SET status=?,result_summary=?,result_json=?,error_class=?,completed_at=UTC_TIMESTAMP() WHERE id=? AND owner_user_id=?')->execute([$actionStatus,$summary,$safeResult?agent_workflow_json_v1400($safeResult):null,$success?'':$errorClass,$actionId,$ownerUserId]);agent_workflow_event_v1400($pdo,$ownerUserId,$runId,$success?'action_completed':'action_failed','executing','executing','executor',$summary!==''?$summary:($success?'Workflow action completed.':'Workflow action failed.'),['action_id'=>$actionId,'error_class'=>$success?'':$errorClass]);
        if(!$success){$pdo->prepare("UPDATE agent_workflow_runs SET status='failed',current_action_id=NULL,last_error_class=? WHERE id=? AND owner_user_id=?")->execute([$errorClass!==''?$errorClass:'execution_failed',$runId,$ownerUserId]);agent_workflow_event_v1400($pdo,$ownerUserId,$runId,'failed','executing','failed','executor','Workflow stopped after an action failure.',['error_class'=>$errorClass]);}
        else{$pending=$pdo->prepare("SELECT COUNT(*) FROM agent_workflow_actions WHERE run_id=? AND owner_user_id=? AND status IN ('queued','approval_pending','executing')");$pending->execute([$runId,$ownerUserId]);if((int)$pending->fetchColumn()===0){$pdo->prepare("UPDATE agent_workflow_runs SET status='completed',current_action_id=NULL,last_error_class='',completed_at=UTC_TIMESTAMP() WHERE id=? AND owner_user_id=?")->execute([$runId,$ownerUserId]);agent_workflow_event_v1400($pdo,$ownerUserId,$runId,'completed','executing','completed','executor','Workflow completed and all observable actions are closed.');}else{$pdo->prepare('UPDATE agent_workflow_runs SET current_action_id=NULL WHERE id=? AND owner_user_id=?')->execute([$runId,$ownerUserId]);}}
        $pdo->commit();
    }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
    $row=agent_workflow_row_v1400($pdo,$ownerUserId,$runId);return agent_workflow_public_run_v1400($pdo,$row?:[],true);
}
