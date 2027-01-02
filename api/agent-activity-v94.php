<?php
declare(strict_types=1);
require dirname(__DIR__).'/includes/bootstrap.php';
header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store');
$user=current_user();if(!$user||!has_permission('chat.access',$user)){http_response_code(403);echo json_encode(['ok'=>false,'error'=>'Agent access unavailable.']);exit;}
$input=json_decode((string)file_get_contents('php://input'),true);if(!is_array($input))$input=$_POST;
if(!hash_equals(csrf_token(),(string)($input['csrf_token']??''))){http_response_code(419);echo json_encode(['ok'=>false,'error'=>'Session expired.']);exit;}
try{
  $action=(string)($input['action']??'heartbeat');$surface=preg_replace('/[^a-z0-9_-]/','',strtolower((string)($input['surface']??'chat')))?:'chat';$rawContext=$input['context']??[];if(is_string($rawContext))$rawContext=json_decode($rawContext,true);$context=is_array($rawContext)?$rawContext:[];
  if($action==='snapshot'){echo json_encode(['ok'=>true,'activity'=>agent_activity_v94_snapshot($user,$surface,$context),'trace_id'=>agent_runtime_v125_trace_id()],JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);exit;}
  if($action==='voice_health'){
    $voice=is_array($context['voice']??null)?$context['voice']:[];
    $health=agent_runtime_v125_health($user,$surface,$voice,$context);
    echo json_encode(['ok'=>true,'accepted'=>'voice_health','health'=>$health,'runtime'=>'phase5-v125'],JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);exit;
  }
  if($action!=='heartbeat')throw new RuntimeException('Unknown activity action.');
  // Validate a document's account binding before any activity write, including
  // stop/pagehide beacons. A previous account's CSRF token may still be valid.
  unset($context['_vp3_live_binding']);
  $pageBinding=(string)($_SERVER['HTTP_X_VP3_WORKING_ATTENTION']??($input['working_attention_binding']??''));
  if(array_key_exists('owner_user_id',$context)
      &&(!is_int($context['owner_user_id'])||$context['owner_user_id']!==(int)$user['id'])){
    throw new RuntimeException('Activity account changed. Refresh this page.',409);
  }
  if($pageBinding!==''&&(!function_exists('vp3_catch_up_page_binding_v1')
      ||!hash_equals(vp3_catch_up_page_binding_v1($user),$pageBinding))){
    throw new RuntimeException('Activity page changed. Refresh this page.',409);
  }
  if(array_key_exists('live_context',$context)){
    if($pageBinding===''||($context['owner_user_id']??null)!==(int)$user['id']
        ||!is_int($context['agent_id']??null)||$context['agent_id']<0
        ||!is_int($context['conversation_id']??null)||$context['conversation_id']<1){
      throw new RuntimeException('Live context binding is unavailable.',403);
    }
    require_once dirname(__DIR__).'/includes/agent-live-context-v1.php';
    if(!function_exists('vp3_agent_chat_resolve_agent_v380'))require_once dirname(__DIR__).'/includes/agent-chat-boundary-v380.php';
    $pdo=db();if(!$pdo instanceof PDO)throw new RuntimeException('Live context storage is unavailable.',503);
    $agent=vp3_agent_chat_resolve_agent_v380($pdo,$user,$context['agent_id']);
    $principal=vp3_agent_chat_principal_v380($user,$agent);
    $scope=vp3_live_context_scope_v1($pdo,$user,$principal,$context['conversation_id']);
    $context['_vp3_live_binding']=['owner_user_id'=>(int)$scope['user']['id'],'agent_id'=>$scope['agent_id'],
      'conversation_id'=>$scope['conversation_id'],'activity_tab'=>$context['activity_tab']??null,
      'visible'=>$context['visible']??null,'focused'=>$context['focused']??null];
  }
  $state=in_array((string)($input['state']??''),['working','paused','idle'],true)?(string)$input['state']:'idle';
  // A heartbeat never needs a full InnoDB lock timeout. Keep the existing
  // transaction and observation ordering, including live-context fencing.
  $pdo=db();
  if($surface==='chat'&&$pageBinding!==''&&is_file(dirname(__DIR__).'/includes/ddd-windows-v10.php')){
    require_once dirname(__DIR__).'/includes/ddd-windows-v10.php';
    vp3_ddd_observe_v10((int)$user['id'],($input['reason']??'')==='pagehide'?'depart':(!empty($context['visible'])?'beat':'hidden'),
      (int)($context['conversation_id']??0),(int)($context['agent_id']??-1),'',0,'',
      ['tab'=>$context['activity_tab']??'','seq'=>$context['activity_sequence']??null]);
  }
  $saved=false;
  $record=static function()use($user,$surface,$state,$context,$input,&$saved){
    return agent_activity_v94_record($user,$surface,$state,$context,(string)($input['reason']??'heartbeat'),saved:$saved);
  };
  try{$activity=$pdo instanceof PDO?request_performance_poll_transaction_v1($pdo,$record):$record();}
  catch(Throwable $failure){
    if($surface==='chat'&&$pageBinding!==''&&function_exists('vp3_ddd_observe_v10'))
      vp3_ddd_observe_v10((int)$user['id'],'save_failed',(int)($context['conversation_id']??0),(int)($context['agent_id']??-1));
    throw $failure;
  }
  if($saved&&class_exists('Vp3CloudProcessV1',false))Vp3CloudProcessV1::stage('activity_saved');
  $GLOBALS['STONEFELLOW_BACKGROUND_DRAIN_V125']=true;
  agent_runtime_v125_trace('activity.heartbeat',['user_id'=>(int)$user['id'],'surface'=>$surface,'state'=>$state]);
  $core=[];
  // Normal saved Chat entry activates the core loop through this existing
  // authenticated observation. Reads and background-tab polls never opt in.
  if($surface==='chat'&&$pageBinding!==''&&function_exists('vp3_catch_up_page_binding_v1')
      &&hash_equals(vp3_catch_up_page_binding_v1($user),$pageBinding)){
    $eligibleCore=is_int($context['conversation_id']??null)&&$context['conversation_id']>0
      &&($context['visible']??null)===true&&($context['focused']??null)===true
      &&($context['chat_focused']??null)===true&&is_bool($context['chat_busy']??null);
    $coreFailure=static fn(string $reason):array=>['owner_user_id'=>(int)$user['id'],
      'conversation_id'=>(int)($context['conversation_id']??0),'working_attention_binding'=>$pageBinding,'reason'=>$reason];
    try{
      $pdo=db();
      if(!$pdo instanceof PDO)throw new RuntimeException('Core storage is unavailable.',503);
      require_once dirname(__DIR__).'/includes/agent-initiative-runtime-v1.php';
      require_once dirname(__DIR__).'/includes/agent-initiative-lifecycle-v1.php';
      // Do not acquire a second owner lock for an ignored observation.
      // Preserve the existing storage error on a partial installation.
      $adoption=$saved?request_performance_poll_transaction_v1($pdo,
        static fn()=>vp3_initiative_adopt_activity_v1($pdo,$user,['surface'=>$surface]+$context))
        :['reason'=>!empty($activity['tracking_ready'])?'observation_not_current':'storage_unavailable'];
      if(class_exists('Vp3CloudProcessV1',false))Vp3CloudProcessV1::stage('adoption');
      if(!empty($adoption['accepted'])){
        // Health already loads the optional clock. A partial deployment must
        // still return the bound Chat context, even without the launcher.
        if($eligibleCore&&function_exists('vp3_timer_request_v1'))vp3_timer_request_v1('chat');
        $agentId=(int)$adoption['agent_id'];$conversationId=(int)$adoption['conversation_id'];
        $core['agent_core_context']=['owner_user_id'=>(int)$user['id'],'agent_id'=>$agentId,
          'conversation_id'=>$conversationId,'working_attention_binding'=>$pageBinding,
          'health'=>vp3_initiative_worker_health_v1($pdo,$user,$agentId,$conversationId)];
        try{
          require_once dirname(__DIR__).'/includes/ad-budget-alerts.php';
          $core['agent_core_context']['recovery_cards_posted']=request_performance_poll_transaction_v1($pdo,static fn()=>ad_recovery_announce($pdo,$user,$agentId,$conversationId,time()));
          $core['agent_core_context']['budget_cards_posted']=request_performance_poll_transaction_v1($pdo,static fn()=>ad_budget_announce($pdo,$user,$agentId,$conversationId,time()));
        }catch(Throwable $error){
          agent_runtime_v125_trace('advertising.budget_notice_unavailable',['user_id'=>(int)$user['id'],'error_class'=>get_class($error)]);
        }
        try{
          require_once dirname(__DIR__).'/includes/agent-token-balance-notice-v1.php';
          request_performance_poll_transaction_v1($pdo,static fn()=>vp3_token_balance_notice_sync_v1($pdo,$user));
        }catch(Throwable $error){
          agent_runtime_v125_trace('account.token_notice_unavailable',['user_id'=>(int)$user['id'],'error_class'=>get_class($error)]);
        }
      }elseif($eligibleCore&&in_array($adoption['reason']??'', ['storage_unavailable','context_unavailable'],true)){
        $core['agent_core_context_error']=$coreFailure($adoption['reason']);
      }
    }catch(Throwable $error){
      // Activity remains usable during an upgrade or route outage. Core health
      // is independently projected; never manufacture an active policy here.
      agent_runtime_v125_trace('agent_core.activation_unavailable',['user_id'=>(int)$user['id'],'error_class'=>get_class($error)]);
      if($eligibleCore)$core['agent_core_context_error']=$coreFailure('runtime_unavailable');
    }
  }
  if(class_exists('Vp3CloudProcessV1',false))Vp3CloudProcessV1::stage('notices');
  echo json_encode(['ok'=>true,'activity'=>$activity,'activity_saved'=>$saved,'server_time_ms'=>(int)floor(microtime(true)*1000),
    'owner_user_id'=>(int)$user['id'],'trace_id'=>agent_runtime_v125_trace_id()]+$core,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);
}catch(Throwable $e){
  if($e instanceof PDOException&&request_performance_poll_busy_v1($e)){
    if(class_exists('Vp3CloudProcessV1',false))Vp3CloudProcessV1::issue('activity_busy');
    http_response_code(409);header('Retry-After: 2');header('X-VP3-Activity-Issue: activity_busy');
    echo json_encode(['ok'=>false,'code'=>'activity_busy']);exit;
  }
  $status=in_array($e->getCode(),[403,409,503],true)?$e->getCode():400;
  $reason=match($status){409=>'activity_changed',503=>'activity_unavailable',default=>null};
  if($reason)header('X-VP3-Activity-Issue: '.$reason);
  if($reason&&class_exists('Vp3CloudProcessV1',false))Vp3CloudProcessV1::issue($reason);
  if($status===503)header('Retry-After: 3');
  agent_runtime_v125_trace('activity.error',['error_class'=>get_class($e)]);
  http_response_code($status);
  echo json_encode(['ok'=>false,'error'=>$e->getMessage(),'trace_id'=>agent_runtime_v125_trace_id()]+($reason?['code'=>$reason]:[]));
}
