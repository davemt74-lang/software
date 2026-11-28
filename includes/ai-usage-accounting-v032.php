<?php
declare(strict_types=1);

require_once __DIR__.'/ai-service-usage-v1.php';

const VP3_AI_USAGE_ACCOUNTING_V032='ai-usage-accounting-v032-20260909';

function ai_usage_accounting_v032_schema_ready(?PDO $pdo=null): bool
{
    $pdo??=db();
    return (bool)$pdo&&table_exists('ai_execution_ledger');
}

function ai_usage_accounting_v032_route_schema_ready(?PDO $pdo=null): bool
{
    $pdo??=db();
    if(!$pdo||!table_exists('ai_execution_ledger')||!function_exists('column_exists'))return false;
    foreach(['runtime_version','requested_route','attempted_route','actual_route','route_reason','fallback_reason'] as $column){
        if(!column_exists('ai_execution_ledger',$column))return false;
    }
    return true;
}

function ai_usage_accounting_v032_ensure_schema(?PDO $pdo=null): void
{
    $pdo??=db();
    if(!$pdo)throw new RuntimeException('Database connection is unavailable.');
    $pdo->exec("CREATE TABLE IF NOT EXISTS ai_execution_ledger (
      id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
      user_id INT UNSIGNED NOT NULL,
      agent_id BIGINT UNSIGNED NULL,
      conversation_id BIGINT UNSIGNED NULL,
      cloud_ledger_id BIGINT UNSIGNED NULL,
      trace_id VARCHAR(120) NOT NULL DEFAULT '',
      source VARCHAR(40) NOT NULL,
      provider VARCHAR(80) NOT NULL DEFAULT '',
      model VARCHAR(160) NOT NULL DEFAULT '',
      input_tokens INT UNSIGNED NOT NULL DEFAULT 0,
      output_tokens INT UNSIGNED NOT NULL DEFAULT 0,
      total_tokens INT UNSIGNED NOT NULL DEFAULT 0,
      cloud_tokens_charged INT UNSIGNED NOT NULL DEFAULT 0,
      estimated_cost_micros BIGINT UNSIGNED NULL,
      cost_currency CHAR(3) NOT NULL DEFAULT 'USD',
      cost_rate_source VARCHAR(40) NOT NULL DEFAULT 'unconfigured',
      homeserver_state VARCHAR(30) NOT NULL DEFAULT 'not_used',
      fallback_used TINYINT(1) NOT NULL DEFAULT 0,
      failure_class VARCHAR(40) NOT NULL DEFAULT 'none',
      latency_ms INT UNSIGNED NOT NULL DEFAULT 0,
      run_id BIGINT UNSIGNED NULL,
      runtime_version VARCHAR(16) NOT NULL DEFAULT '',
      requested_route VARCHAR(32) NOT NULL DEFAULT '',
      attempted_route VARCHAR(48) NOT NULL DEFAULT '',
      actual_route VARCHAR(48) NOT NULL DEFAULT '',
      route_reason VARCHAR(80) NOT NULL DEFAULT '',
      fallback_reason VARCHAR(80) NOT NULL DEFAULT '',
      created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
      INDEX idx_ai_execution_user_time (user_id,created_at,id),
      INDEX idx_ai_execution_agent_time (agent_id,created_at,id),
      INDEX idx_ai_execution_conversation (conversation_id,id),
      INDEX idx_ai_execution_source_time (source,created_at,id),
      INDEX idx_ai_execution_provider_model (provider,model,created_at,id),
      INDEX idx_ai_execution_trace (trace_id,id),
      UNIQUE KEY uq_ai_execution_cloud_ledger (cloud_ledger_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $adds=[
        'runtime_version'=>"ALTER TABLE ai_execution_ledger ADD COLUMN runtime_version VARCHAR(16) NOT NULL DEFAULT '' AFTER run_id",
        'requested_route'=>"ALTER TABLE ai_execution_ledger ADD COLUMN requested_route VARCHAR(32) NOT NULL DEFAULT '' AFTER runtime_version",
        'attempted_route'=>"ALTER TABLE ai_execution_ledger ADD COLUMN attempted_route VARCHAR(48) NOT NULL DEFAULT '' AFTER requested_route",
        'actual_route'=>"ALTER TABLE ai_execution_ledger ADD COLUMN actual_route VARCHAR(48) NOT NULL DEFAULT '' AFTER attempted_route",
        'route_reason'=>"ALTER TABLE ai_execution_ledger ADD COLUMN route_reason VARCHAR(80) NOT NULL DEFAULT '' AFTER actual_route",
        'fallback_reason'=>"ALTER TABLE ai_execution_ledger ADD COLUMN fallback_reason VARCHAR(80) NOT NULL DEFAULT '' AFTER route_reason",
    ];
    foreach($adds as $column=>$ddl)if(function_exists('column_exists')&&!column_exists('ai_execution_ledger',$column))$pdo->exec($ddl);
    vp3_ai_service_usage_ensure_schema_v1($pdo);
}

function ai_usage_accounting_v032_rate_catalog(): array
{
    global $config;
    return is_array($config['ai_cost_rates']??null)?$config['ai_cost_rates']:[];
}

function ai_usage_accounting_v032_rate(string $provider,string $model): ?array
{
    $provider=strtolower(trim($provider));$model=trim($model);
    if($provider===''||$model==='')return null;
    $catalog=ai_usage_accounting_v032_rate_catalog();
    $keys=[$provider.':'.$model,$provider.':*','*:'.$model,'*:*'];
    foreach($keys as $key){
        $row=$catalog[$key]??null;
        if(!is_array($row))continue;
        $input=$row['input_per_million_usd']??null;$output=$row['output_per_million_usd']??null;
        if(!is_numeric($input)||!is_numeric($output)||!is_finite((float)$input)||!is_finite((float)$output)||(float)$input<0||(float)$output<0)continue;
        return ['input_per_million_usd'=>(float)$input,'output_per_million_usd'=>(float)$output,'key'=>$key];
    }
    return null;
}

function ai_usage_accounting_v032_cost(array $execution): array
{
    $source=(string)($execution['source']??'');
    if(in_array($source,['homeserver_local','vp3_retrieval','vp3_tool'],true))return ['micros'=>0,'rate_source'=>'local_zero'];
    if(($execution['service_status']??'')==='rejected')return ['micros'=>0,'rate_source'=>'provider_rejected'];
    $usage=is_array($execution['usage']??null)?$execution['usage']:[];
    $tokens=vp3_ai_service_usage_tokens_v1($usage);
    if((array_key_exists('usage_known',$execution)&&!$execution['usage_known'])
        ||(array_key_exists('usage_split_known',$execution)&&!$execution['usage_split_known'])
        ||$tokens===null||empty($tokens['split_known']))return ['micros'=>null,'rate_source'=>'unknown_usage'];
    $input=$tokens['input_tokens'];$output=$tokens['output_tokens'];
    $rate=ai_usage_accounting_v032_rate((string)($execution['provider']??''),(string)($execution['model']??''));
    if(!$rate)return ['micros'=>null,'rate_source'=>'unconfigured'];
    $usd=(($input/1000000)*$rate['input_per_million_usd'])+(($output/1000000)*$rate['output_per_million_usd']);
    return ['micros'=>max(0,(int)round($usd*1000000)),'rate_source'=>'config:'.$rate['key']];
}

function ai_usage_accounting_v032_cloud_ledger(PDO $pdo,int $userId,string $traceId,?string $requestKey=null): ?array
{
    if($userId<1||($traceId===''&&$requestKey===null)||!table_exists('ai_usage_ledger'))return null;
    try{
        // Direct transports supply their server-generated request key: never guess
        // another debit from a shared trace when that exact debit does not exist.
        if($requestKey!==null){
            $stmt=$pdo->prepare('SELECT id,credit_tokens_used,package_tokens_used,total_tokens FROM ai_usage_ledger WHERE user_id=? AND request_key=? LIMIT 1');
            $stmt->execute([$userId,$requestKey]);return $stmt->fetch()?:null;
        }
        $legacy=vp3_ai_service_usage_ready_v1($pdo)?" AND (request_key IS NULL OR request_key NOT LIKE 'service:%')":'';
        $stmt=$pdo->prepare('SELECT id,credit_tokens_used,package_tokens_used,total_tokens FROM ai_usage_ledger WHERE user_id=? AND trace_id=?'.$legacy.' ORDER BY id DESC LIMIT 1');$stmt->execute([$userId,$traceId]);return $stmt->fetch()?:null;
    }catch(Throwable $e){return null;}
}

function ai_usage_accounting_v032_record(PDO $pdo,array $user,int $agentId,int $conversationId,array $execution): void
{
    $userId=max(0,(int)($user['id']??0));if($userId<1)return;
    try{
        if(!ai_usage_accounting_v032_schema_ready($pdo))return;
        if(vp3_ai_service_usage_attach_v1($pdo,$userId,$agentId,$conversationId,$execution))return;
        $source=(string)($execution['source']??'vp3_retrieval');$allowed=['homeserver_local','user_provider','vp3_cloud','vp3_retrieval','vp3_tool'];if(!in_array($source,$allowed,true))$source='vp3_retrieval';
        $usage=is_array($execution['usage']??null)?$execution['usage']:[];
        $tokens=vp3_ai_service_usage_tokens_v1($usage);
        $local=in_array($source,['homeserver_local','vp3_retrieval','vp3_tool'],true);
        $input=$tokens['input_tokens']??0;$output=$tokens['output_tokens']??0;$total=$tokens['total_tokens']??0;
        $trace=function_exists('agent_runtime_v125_trace_id')?trim((string)agent_runtime_v125_trace_id()):'';
        $requestKey=array_key_exists('cloud_request_key',$execution)?(string)$execution['cloud_request_key']:null;
        $cloud=$source==='vp3_cloud'?ai_usage_accounting_v032_cloud_ledger($pdo,$userId,$trace,$requestKey):null;
        $cloudLedgerId=$cloud?(int)$cloud['id']:null;
        $cloudCharged=$source==='vp3_cloud'?max(0,(int)($execution['cloud_tokens_debited']??0)):0;
        if($cloud)$cloudCharged=max(0,(int)$cloud['credit_tokens_used']+(int)$cloud['package_tokens_used']);
        $cost=ai_usage_accounting_v032_cost($execution);
        $base=[$userId,$agentId>0?$agentId:null,$conversationId>0?$conversationId:null,$cloudLedgerId,mb_strimwidth($trace,0,120,''),$source,mb_strimwidth(trim((string)($execution['provider']??'')),0,80,''),mb_strimwidth(trim((string)($execution['model']??'')),0,160,''),$input,$output,$total,$cloudCharged,$cost['micros'],'USD',mb_strimwidth((string)$cost['rate_source'],0,40,''),mb_strimwidth((string)($execution['homeserver']??'not_used'),0,30,''),!empty($execution['fallback_used'])?1:0,mb_strimwidth((string)($execution['failure_class']??'none'),0,40,''),max(0,(int)($execution['latency_ms']??0)),(int)($execution['run_id']??0)>0?(int)$execution['run_id']:null];
        $columns=['user_id','agent_id','conversation_id','cloud_ledger_id','trace_id','source','provider','model','input_tokens','output_tokens','total_tokens','cloud_tokens_charged','estimated_cost_micros','cost_currency','cost_rate_source','homeserver_state','fallback_used','failure_class','latency_ms','run_id'];
        if(ai_usage_accounting_v032_route_schema_ready($pdo)){
            foreach(['runtime_version'=>16,'requested_route'=>32,'attempted_route'=>48,'actual_route'=>48,'route_reason'=>80,'fallback_reason'=>80] as $key=>$length){
                $columns[]=$key;$base[]=mb_strimwidth((string)($execution[$key]??''),0,$length,'');
            }
        }
        if(vp3_ai_service_usage_ready_v1($pdo)){
            $known=$local||($tokens!==null&&(!array_key_exists('usage_known',$execution)||!empty($execution['usage_known'])));
            $split=$local||($known&&!empty($tokens['split_known'])&&(!array_key_exists('usage_split_known',$execution)||!empty($execution['usage_split_known'])));
            $metadata=[
                'usage_known'=>$known?1:0,'usage_split_known'=>$split?1:0,
                'service_key'=>mb_strimwidth((string)($execution['service_key']??''),0,40,''),
                'service_stage'=>mb_strimwidth((string)($execution['service_stage']??''),0,80,''),
                'service_status'=>mb_strimwidth((string)($execution['service_status']??($local?'completed':($known?'completed':'unknown'))),0,16,''),
                'credential_source'=>mb_strimwidth((string)($execution['credential_source']??($source==='user_provider'?'own_key':($source==='vp3_cloud'?'system':''))),0,20,''),
                'provider_request_id'=>mb_strimwidth((string)($execution['provider_request_id']??''),0,160,''),
                'is_background'=>!empty($execution['is_background'])?1:0,
            ];
            $attempt=(string)($execution['service_attempt_key']??'');
            if(preg_match('/\A[a-f0-9]{64}\z/D',$attempt))$metadata['service_attempt_key']=$attempt;
            foreach($metadata as $key=>$value){$columns[]=$key;$base[]=$value;}
        }
        if(is_string($execution['specialist_key']??null)&&preg_match('/\A[a-z][a-z0-9-]{0,39}\z/D',$execution['specialist_key'])
            &&is_string($execution['specialist_soul_revision']??null)&&preg_match('/\A[a-f0-9]{64}\z/D',$execution['specialist_soul_revision'])
            &&is_int($execution['specialist_soul_version']??null)&&$execution['specialist_soul_version']>=0
            &&vp3_ai_service_usage_specialist_ready_v1($pdo)){
            // Store the selected version on this existing attempt, atomically
            // with its accounting row. Never persist the private Soul content.
            foreach(['specialist_key','specialist_soul_revision','specialist_soul_version'] as $key){
                $columns[]=$key;$base[]=$execution[$key];
            }
        }
        $stmt=$pdo->prepare('INSERT INTO ai_execution_ledger ('.implode(',',$columns).') VALUES ('.implode(',',array_fill(0,count($columns),'?')).')');
        $stmt->execute($base);
    }catch(PDOException $e){if((string)$e->getCode()==='23000')return;error_log('VP3 AI execution accounting failed: '.$e->getMessage());}catch(Throwable $e){error_log('VP3 AI execution accounting failed: '.$e->getMessage());}
}

function ai_usage_accounting_v032_format_cost(?int $micros): string
{
    if($micros===null)return '—';if($micros===0)return '$0.00';$usd=$micros/1000000;return $usd<0.0001?'$'.number_format($usd,6):($usd<0.01?'$'.number_format($usd,4):'$'.number_format($usd,2));
}

function ai_usage_accounting_v032_format_aggregate_cost(int $micros,int $unknown): string
{
    if($micros<=0&&$unknown>0)return '—';$label=ai_usage_accounting_v032_format_cost(max(0,$micros));return $unknown>0?$label.' + unknown':$label;
}

function ai_usage_accounting_v032_token_label(array $row): string
{
    if(empty($row['usage_known'])&&array_key_exists('usage_known',$row)){
        return match($row['service_status']??''){
            'pending'=>'Awaiting provider usage',
            'rejected'=>'Provider rejected',
            default=>'Usage unreported',
        };
    }
    $input=(int)($row['input_tokens']??0);$output=(int)($row['output_tokens']??0);$total=(int)($row['total_tokens']??0);
    if((int)($row['usage_split_known']??1)===0||$input+$output!==$total)return number_format($total).' total';
    return number_format($input).' in / '.number_format($output).' out';
}

function ai_usage_accounting_v032_service_label(array $row): string
{
    $service=trim((string)($row['service_key']??''));
    if($service==='')return '';
    $stage=trim((string)($row['service_stage']??''));
    $label=ucwords(str_replace('_',' ',$service));
    if($stage!==''&&$stage!==$service)$label.=' · '.ucwords(str_replace('_',' ',$stage));
    if(!empty($row['is_background']))$label.=' · Background';
    if((int)($row['run_id']??0)>0)$label.=' · Job #'.(int)$row['run_id'];
    return $label;
}

function ai_usage_accounting_v032_token_csv(array $row): array
{
    if((int)($row['usage_known']??1)===0)return ['','',''];
    if((int)($row['usage_split_known']??1)===0)return ['','',(int)$row['total_tokens']];
    return [(int)$row['input_tokens'],(int)$row['output_tokens'],(int)$row['total_tokens']];
}

function ai_usage_accounting_v032_service_csv_columns(): array
{
    return ['service','stage','credential_source','service_status','usage_known','usage_units','usage_unit','background','provider_request_id'];
}

function ai_usage_accounting_v032_service_csv(array $row): array
{
    return [(string)($row['service_key']??''),(string)($row['service_stage']??''),(string)($row['credential_source']??''),
        (string)($row['service_status']??'legacy'),array_key_exists('usage_known',$row)?(int)$row['usage_known']:'',
        $row['usage_units']??'',(string)($row['usage_unit']??''),(int)($row['is_background']??0),
        (string)($row['provider_request_id']??'')];
}

function ai_usage_accounting_v032_user_state(PDO $pdo,int $userId,int $limit=100): array
{
    $empty=['total_requests'=>0,'total_tokens'=>0,'cloud_tokens'=>0,'local_requests'=>0,'cloud_requests'=>0,'estimated_cost_micros'=>0,'unknown_cost_requests'=>0,'today'=>[],'month'=>[],'by_source'=>[],'by_model'=>[],'by_agent'=>[],'recent'=>[]];if($userId<1||!ai_usage_accounting_v032_schema_ready($pdo))return $empty;
    $summary=$pdo->prepare("SELECT COUNT(*) total_requests,COALESCE(SUM(total_tokens),0) total_tokens,COALESCE(SUM(cloud_tokens_charged),0) cloud_tokens,COALESCE(SUM(source='homeserver_local'),0) local_requests,COALESCE(SUM(source='vp3_cloud'),0) cloud_requests,COALESCE(SUM(estimated_cost_micros),0) estimated_cost_micros,COALESCE(SUM(estimated_cost_micros IS NULL),0) unknown_cost_requests FROM ai_execution_ledger WHERE user_id=?");$summary->execute([$userId]);$s=$summary->fetch()?:[];
    $periodQuery=static function(string $where)use($pdo,$userId):array{$stmt=$pdo->prepare("SELECT COUNT(*) requests,COALESCE(SUM(total_tokens),0) total_tokens,COALESCE(SUM(cloud_tokens_charged),0) cloud_tokens,COALESCE(SUM(estimated_cost_micros),0) estimated_cost_micros,COALESCE(SUM(estimated_cost_micros IS NULL),0) unknown_cost_requests FROM ai_execution_ledger WHERE user_id=? AND {$where}");$stmt->execute([$userId]);return $stmt->fetch()?:[];};
    $today=$periodQuery('created_at>=CURDATE()');$month=$periodQuery("created_at>=DATE_FORMAT(CURDATE(),'%Y-%m-01')");
    $bySource=$pdo->prepare('SELECT source,COUNT(*) requests,SUM(total_tokens) total_tokens,SUM(cloud_tokens_charged) cloud_tokens,COALESCE(SUM(estimated_cost_micros),0) estimated_cost_micros,COALESCE(SUM(estimated_cost_micros IS NULL),0) unknown_cost_requests FROM ai_execution_ledger WHERE user_id=? GROUP BY source ORDER BY requests DESC,source');$bySource->execute([$userId]);
    $byModel=$pdo->prepare("SELECT provider,model,source,COUNT(*) requests,SUM(input_tokens) input_tokens,SUM(output_tokens) output_tokens,SUM(total_tokens) total_tokens,SUM(cloud_tokens_charged) cloud_tokens,COALESCE(SUM(estimated_cost_micros),0) estimated_cost_micros,COALESCE(SUM(estimated_cost_micros IS NULL),0) unknown_cost_requests FROM ai_execution_ledger WHERE user_id=? GROUP BY provider,model,source ORDER BY total_tokens DESC,requests DESC LIMIT 50");$byModel->execute([$userId]);
    $byAgent=[];if(table_exists('user_agents')){$stmt=$pdo->prepare("SELECT l.agent_id,COALESCE(a.display_name,'System Agent') agent_name,COUNT(*) requests,SUM(l.total_tokens) total_tokens,SUM(l.cloud_tokens_charged) cloud_tokens FROM ai_execution_ledger l LEFT JOIN user_agents a ON a.id=l.agent_id WHERE l.user_id=? GROUP BY l.agent_id,a.display_name ORDER BY requests DESC,total_tokens DESC LIMIT 50");$stmt->execute([$userId]);$byAgent=$stmt->fetchAll()?:[];}
    $recent=$pdo->prepare('SELECT * FROM ai_execution_ledger WHERE user_id=? ORDER BY id DESC LIMIT '.max(1,min(500,$limit)));$recent->execute([$userId]);
    return array_merge($empty,['total_requests'=>(int)($s['total_requests']??0),'total_tokens'=>(int)($s['total_tokens']??0),'cloud_tokens'=>(int)($s['cloud_tokens']??0),'local_requests'=>(int)($s['local_requests']??0),'cloud_requests'=>(int)($s['cloud_requests']??0),'estimated_cost_micros'=>(int)($s['estimated_cost_micros']??0),'unknown_cost_requests'=>(int)($s['unknown_cost_requests']??0),'today'=>$today,'month'=>$month,'by_source'=>$bySource->fetchAll()?:[],'by_model'=>$byModel->fetchAll()?:[],'by_agent'=>$byAgent,'recent'=>$recent->fetchAll()?:[]]);
}

function ai_usage_accounting_v032_admin_state(PDO $pdo,int $limit=200): array
{
    $empty=['requests'=>0,'users'=>0,'tokens'=>0,'cloud_tokens'=>0,'local_requests'=>0,'estimated_cost_micros'=>0,'unknown_cost_requests'=>0,'recent'=>[],'by_source'=>[]];if(!ai_usage_accounting_v032_schema_ready($pdo))return $empty;
    $s=$pdo->query("SELECT COUNT(*) requests,COUNT(DISTINCT user_id) users,COALESCE(SUM(total_tokens),0) tokens,COALESCE(SUM(cloud_tokens_charged),0) cloud_tokens,COALESCE(SUM(source='homeserver_local'),0) local_requests,COALESCE(SUM(estimated_cost_micros),0) estimated_cost_micros,COALESCE(SUM(estimated_cost_micros IS NULL),0) unknown_cost_requests FROM ai_execution_ledger")->fetch()?:[];
    $recent=$pdo->query("SELECT l.*,u.display_name user_name,u.email user_email,a.display_name agent_name FROM ai_execution_ledger l INNER JOIN users u ON u.id=l.user_id LEFT JOIN user_agents a ON a.id=l.agent_id ORDER BY l.id DESC LIMIT ".max(1,min(500,$limit)))->fetchAll()?:[];
    $by=$pdo->query('SELECT source,COUNT(*) requests,SUM(total_tokens) total_tokens,SUM(cloud_tokens_charged) cloud_tokens,COALESCE(SUM(estimated_cost_micros),0) estimated_cost_micros,COALESCE(SUM(estimated_cost_micros IS NULL),0) unknown_cost_requests FROM ai_execution_ledger GROUP BY source ORDER BY requests DESC,source')->fetchAll()?:[];
    return ['requests'=>(int)($s['requests']??0),'users'=>(int)($s['users']??0),'tokens'=>(int)($s['tokens']??0),'cloud_tokens'=>(int)($s['cloud_tokens']??0),'local_requests'=>(int)($s['local_requests']??0),'estimated_cost_micros'=>(int)($s['estimated_cost_micros']??0),'unknown_cost_requests'=>(int)($s['unknown_cost_requests']??0),'recent'=>$recent,'by_source'=>$by];
}

function ai_usage_accounting_v032_export(PDO $pdo,?int $userId=null,int $limit=10000): array
{
    if(!ai_usage_accounting_v032_schema_ready($pdo))return [];$limit=max(1,min(50000,$limit));if($userId!==null){$stmt=$pdo->prepare('SELECT * FROM ai_execution_ledger WHERE user_id=? ORDER BY id DESC LIMIT '.$limit);$stmt->execute([$userId]);return $stmt->fetchAll()?:[];}return $pdo->query('SELECT * FROM ai_execution_ledger ORDER BY id DESC LIMIT '.$limit)->fetchAll()?:[];
}

/** Observe legacy transports without changing their funding, policy or retries. */
function ai_usage_accounting_v032_observe_provider(PDO $pdo,array $user,string $provider,string $model,string $source,string $scope,array $response): string
{
    if((int)($user['id']??0)<1||!vp3_ai_service_usage_ready_v1($pdo))return '';
    $key=bin2hex(random_bytes(32));
    $usage=is_array($response['data']['usage']??null)?$response['data']['usage']:[];
    $tokens=vp3_ai_service_usage_tokens_v1($usage);
    $rejected=$tokens===null&&empty($response['ok'])&&in_array((int)($response['status']??0),[400,401,403,404,422,429],true);
    $status=$rejected?'rejected':($tokens===null?'unknown':(!empty($response['ok'])?'completed':'failed'));
    if($rejected)$usage=['input_tokens'=>0,'output_tokens'=>0,'total_tokens'=>0];
    ai_usage_accounting_v032_record($pdo,$user,0,0,[
        'source'=>$source,'provider'=>$provider,'model'=>$model,'usage'=>$usage,
        'cloud_request_key'=>'','service_key'=>'legacy','service_stage'=>$scope,
        'service_status'=>$status,'service_attempt_key'=>$key,
        'provider_request_id'=>is_string($response['data']['id']??null)?$response['data']['id']:'',
        'latency_ms'=>max(0,(int)($response['duration_ms']??0)),
        'failure_class'=>$status==='completed'?'none':'provider_'.$status,
    ]);
    return $key;
}

/** Attach the existing debit after legacy inference settles; never debit here. */
function ai_usage_accounting_v032_link_observation(PDO $pdo,array $user,string $key,string $requestKey): void
{
    $owner=(int)($user['id']??0);
    if($owner<1||$requestKey===''||!preg_match('/\A[a-f0-9]{64}\z/D',$key))return;
    try{
        $cloud=ai_usage_accounting_v032_cloud_ledger($pdo,$owner,'',$requestKey);
        if(!$cloud)return;
        $q=$pdo->prepare("UPDATE ai_execution_ledger SET cloud_ledger_id=?,cloud_tokens_charged=? WHERE user_id=? AND service_attempt_key=? AND source='vp3_cloud' AND service_key IN ('legacy','direct') AND cloud_ledger_id IS NULL");
        $q->execute([(int)$cloud['id'],max(0,(int)$cloud['credit_tokens_used']+(int)$cloud['package_tokens_used']),$owner,$key]);
    }catch(Throwable $error){error_log('VP3 legacy AI debit observation failed: '.$error->getMessage());}
}
