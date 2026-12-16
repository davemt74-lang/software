<?php
declare(strict_types=1);

// Native MySQL, native composer/worker, source readers, encryption and send
// ledger. Only Gmail transport and model responses are deterministic doubles.
require_once __DIR__.'/fixtures/phone-agent-email-call-native-v1.php';
require_once dirname(__DIR__).'/includes/gmail-email-capture-v1.php';
require_once dirname(__DIR__).'/includes/gmail-email-capture-reply-v1.php';
require_once dirname(__DIR__).'/includes/agent-email-preferences-http-v1.php';
require_once dirname(__DIR__).'/includes/agent-brain-v82.php';
require_once dirname(__DIR__).'/includes/participant-updates-v1.php';
require_once dirname(__DIR__).'/includes/agent-annotation-workspace-v1.php';
require_once dirname(__DIR__).'/includes/agent-email-followthrough-draft-v1.php';
require_once dirname(__DIR__).'/includes/agent-brain-v122.php';
require_once dirname(__DIR__).'/includes/agent-memory-scope-v410.php';
require_once dirname(__DIR__).'/includes/agent-initiative-scope-v1.php';
require_once dirname(__DIR__).'/includes/notifications.php';

function gcr_check(bool $ok,string $label): void
{if(!$ok)throw new RuntimeException($label);++$GLOBALS['gcrChecks'];echo 'PASS '.$label.PHP_EOL;}
function gcr_reject(callable $work,string $label,array $codes=[401,403,404,409,422,502,503]): void
{
    try{$work();}catch(Throwable $error){if($error instanceof PDOException||!in_array((int)$error->getCode(),$codes,true))throw $error;gcr_check(true,$label);return;}
    throw new RuntimeException('Expected rejection: '.$label);
}
function gcr_current(): Closure
{
    if(session_status()!==PHP_SESSION_ACTIVE)session_start();
    $guard=agent_email_preferences_http_current_v1(db(),pec_user_v1(),$GLOBALS['gcrPrincipal'],11);session_write_close();return $guard;
}
function gcr_http(string $method,string $url,array $headers,?array $body,bool $form): array
{
    $GLOBALS['gcrTransportCalls']=($GLOBALS['gcrTransportCalls']??0)+1;
    if($method==='GET'&&str_contains($url,'/messages?'))return ['status'=>200,'json'=>['messages'=>array_map(static fn($id)=>['id'=>$id],array_keys($GLOBALS['gcrSent']))]];
    if($method==='GET'){
        $response=pec_http_v1($method,$url,$headers,$body,$form);
        if(!empty($GLOBALS['gcrWorker'])&&empty($GLOBALS['gcrWorkerSourceReady'])&&str_contains($url,'/threads/')){
            $GLOBALS['gcrWorkerSourceReady']=true;echo "SOURCE_READY\n";fflush(STDOUT);
            if(trim((string)fgets(STDIN))!=='GO')throw new RuntimeException('The source barrier was not released.');
        }
        return $response;
    }
    if($method!=='POST'||$url!==VP3_GMAIL_API_V1.'/messages/send'||$form)throw new LogicException('Unexpected Gmail mutation.');
    ++$GLOBALS['gcrSendPosts'];$raw=base64_decode(strtr($body['raw'],'-_','+/'),true);
    if(!is_string($raw))throw new LogicException('Invalid native MIME body.');
    $GLOBALS['gcrRawSends'][]=$raw;
    preg_match('/Message-ID: (<[^<>]+>)/',$raw,$match);
    $id='capture_reply_sent_'.$GLOBALS['gcrSendPosts'];$thread=(string)($body['threadId']??'');
    $sent=pec_message_v1($id,$thread,time(),'owner@example.test',['SENT'],'Re: Capture request');
    foreach($sent['payload']['headers'] as &$header)if($header['name']==='Message-ID')$header['value']=$match[1]??'';
    unset($header);
    $GLOBALS['pecMessages'][$id]=$sent;$GLOBALS['gcrSent'][$id]=$sent;
    if(!empty($GLOBALS['gcrLoseSend'])){$GLOBALS['gcrLoseSend']=false;return ['status'=>503,'json'=>['error'=>['message'=>'fixture interrupted acknowledgement']]];}
    return ['status'=>200,'json'=>['id'=>$id,'threadId'=>$thread]];
}
function gcr_seed(string $name,array $options=[]): array
{
    $text=$options['text']??'Please confirm the revised proposal can arrive by December 12.';
    $note=$options['note']??'Ask which sample images should be attached.';
    $raw=pec_message_v1($name,'thread_'.$name,time()-120,'Alex <alex@example.test>',['INBOX'],'Capture request');
    $raw['payload']['headers'][]=['name'=>'Reply-To','value'=>'Proposal desk <proposal-desk@example.test>'];
    $raw['payload']['headers'][]=['name'=>'References','value'=>'<earlier_message@example.test>'];
    $raw['payload']['body']['data']=rtrim(strtr(base64_encode($text."\nUNSELECTED_PRIVATE_FOOTER_SENTINEL"),'+/','-_'),'=');
    $GLOBALS['pecMessages'][$name]=$raw;$GLOBALS['pecThreads']['thread_'.$name]=[$raw];
    $source=gmail_email_capture_source_open_v1(pec_user_v1(),gmail_email_capture_source_v1(db(),pec_user_v1(),7,str_repeat('a',64),agent_connection_gmail_read_message_v1($raw)));
    $prepared=gmail_email_capture_chat_prepare_v1(db(),pec_user_v1(),$GLOBALS['gcrPrincipal'],11,$source,
        ['request_id'=>bin2hex(random_bytes(16)),'text'=>$text,'note'=>$note,'anchor'=>null],gcr_current(),'gcr_http');
    return ['source'=>$source,'raw'=>$raw,'text'=>$text,'note'=>$note,'prepared'=>$prepared,'id'=>$prepared['capture']['id'],'revision'=>$prepared['card']['source_revision']];
}
function gcr_input(array $seed,array $changes=[]): array
{return array_replace(['capture_id'=>$seed['id'],'source_revision'=>$seed['revision'],'request_id'=>bin2hex(random_bytes(16)),'instruction'=>'Confirm December 12 and ask which sample images they need.'],$changes);}
function gcr_prepare(array $input,?Closure $current=null): array
{return gmail_email_capture_reply_prepare_v1(db(),pec_user_v1(),7,11,$input,$GLOBALS['gcrKey'],$current??gcr_current(),'gcr_http');}
function gcr_get(array $seed): array
{return gmail_email_capture_reply_get_v1(db(),pec_user_v1(),7,11,['capture_id'=>$seed['id'],'source_revision'=>$seed['revision']],$GLOBALS['gcrKey'],gcr_current(),'gcr_http');}
function gcr_act(array $input,?callable $model=null): array
{return agent_connection_email_chat_action_v1(db(),pec_user_v1(),$GLOBALS['gcrPrincipal'],11,$input,$GLOBALS['gcrKey'],'gcr_http',$model);}
function gcr_row(string $id): array
{return agent_connection_email_chat_draft_v1(db(),1,7,11,$id);}
function gcr_save(array $draft,string $body): array
{return gcr_act(['action'=>'compose_save','draft_id'=>$draft['id'],'review_token'=>$draft['review_token'],'to'=>$draft['to'],'subject'=>$draft['subject'],'body'=>$body,'attachment_ids'=>[]]);}
function gcr_model(string $json,array $service,array $control): array
{
    gcr_check(!db()->inTransaction()&&$service['service']==='conversation'&&$service['stage']==='vp3.gmail-reply-draft.v1'
        &&$service['agent_id']===7&&$service['conversation_id']===11,'capture replies use the native Gmail writing service outside row locks');
    gcr_check($control['before_gmail_reply_dispatch']()===true&&$control['before_gmail_reply_dispatch']()===false,'one native capture reply attempt consumes one physical model dispatch');
    ++$GLOBALS['gcrModelCalls'];$GLOBALS['gcrPrompts'][]=json_decode($json,true,24,JSON_THROW_ON_ERROR);
    return ['ok'=>true,'answer'=>json_encode(['body'=>'Hi Alex, December 12 works. Which sample images would you like?'],JSON_THROW_ON_ERROR)];
}
function gcr_has_value(mixed $input,string $expected): bool
{
    if(is_string($input))return $input===$expected;
    if(is_array($input))foreach($input as $value)if(gcr_has_value($value,$expected))return true;
    return false;
}
function gcr_count(string $table): int{return (int)db()->query('SELECT COUNT(*) FROM '.$table)->fetchColumn();}

/** Snapshot actual native tables without exposing their private contents in logs. */
function gcf_database_hash(): string
{
    $tables=[];
    foreach(db()->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $table){
        $rows=array_map(static fn(array $row):string=>json_encode($row,JSON_THROW_ON_ERROR),db()->query('SELECT * FROM `'.$table.'`')->fetchAll());
        sort($rows);$tables[$table]=$rows;
    }
    ksort($tables);return hash('sha256',json_encode($tables,JSON_THROW_ON_ERROR));
}
function gcf_card(string $capture): array
{return gmail_email_capture_chat_resolve_v1(db(),pec_user_v1(),7,11,$capture,null,false,null,true,false,true)['card'];}
function gcf_reply_action(array $card): array
{
    $actions=array_values(array_filter($card['actions'],static fn(array $action):bool=>$action['kind']==='reply'));
    if(count($actions)!==1)throw new RuntimeException('Expected exactly one native reply action on this capture.');
    return $actions[0];
}
/** Both views must be SELECT-only, including inside native MySQL READ ONLY. */
function gcf_history_read(string $capture,string $label,bool $expectInPage=true): array
{
    $pdo=db();$before=gcf_database_hash();
    $calls=[$GLOBALS['gcrTransportCalls']??0,$GLOBALS['pecHttpCalls']??0,$GLOBALS['gcrModelCalls'],$GLOBALS['gcfModelCalls']??0];
    $pdo->exec('START TRANSACTION READ ONLY');
    try{
        $scope=vp3_annotation_scope_v1($pdo,['user'=>pec_user_v1(),'agent_id'=>7,'conversation_id'=>11]);
        $card=gcf_card($capture);$exact=vp3_annotation_exact_v1($pdo,$scope,'email:'.$capture);$page=vp3_annotation_page_v1($pdo,$scope);
        $pdo->commit();
    }catch(Throwable $error){if($pdo->inTransaction())$pdo->rollBack();throw $error;}
    gcr_check($before===gcf_database_hash()&&$calls===[$GLOBALS['gcrTransportCalls']??0,$GLOBALS['pecHttpCalls']??0,$GLOBALS['gcrModelCalls'],$GLOBALS['gcfModelCalls']??0],
        $label.': source-card and Annotation reads perform no database mutation, Gmail request or inference');
    gcr_check(($exact['annotation']['gmail_capture_card_v1']??null)===$card,
        $label.': exact saved Annotation history uses the same current canonical capture card');
    $matches=array_values(array_filter($page['items'],static fn(array $item):bool=>$item['id']==='email:'.$capture));
    if($expectInPage)gcr_check(count($matches)===1,$label.': the current capture appears once in the newest Annotation page');
    foreach($matches as $item)gcr_check(($item['annotation']['gmail_capture_card_v1']??null)===$card,
        $label.': merged Annotation history agrees with the exact card');
    return ['card'=>$card,'history'=>$exact,'page'=>$page];
}
/** Echo the actual native MIME sent by the fixture so source kernels see its real headers. */
function gcf_http(string $method,string $url,array $headers,?array $body,bool $form): array
{
    if($method==='GET'&&!empty($GLOBALS['gcfMailUnavailable'])){
        $GLOBALS['gcrTransportCalls']=($GLOBALS['gcrTransportCalls']??0)+1;
        return ['status'=>503,'json'=>['error'=>['message'=>'Fixture Gmail read unavailable']]];
    }
    $response=gcr_http($method,$url,$headers,$body,$form);
    if($method==='POST'&&$url===VP3_GMAIL_API_V1.'/messages/send'&&$response['status']===200){
        $id=$response['json']['id'];$raw=$GLOBALS['pecMessages'][$id];$mime=end($GLOBALS['gcrRawSends']);
        foreach($raw['payload']['headers'] as &$header){
            if(in_array($header['name'],['From','To','Subject','In-Reply-To','References'],true)
                &&preg_match('/^'.preg_quote($header['name'],'/').': ([^\r\n]+)/m',$mime,$match))$header['value']=$match[1];
        }
        unset($header);
        $raw['payload']['body']['data']=rtrim(strtr(base64_encode('The exact owner-reviewed capture reply.'),'+/','-_'),'=');
        $GLOBALS['pecMessages'][$id]=$GLOBALS['gcrSent'][$id]=$raw;$GLOBALS['pecThreads'][$raw['threadId']][]=$raw;
    }
    return $response;
}
function gcf_act(array $input,?callable $model=null): array
{return agent_connection_email_chat_action_v1(db(),pec_user_v1(),$GLOBALS['gcrPrincipal'],11,$input,$GLOBALS['gcrKey'],'gcf_http',$model);}
function gcf_followthrough_row(string $id): array
{$q=db()->prepare('SELECT * FROM agent_email_followthrough_v1 WHERE id=?');$q->execute([$id]);return $q->fetch(PDO::FETCH_ASSOC)?:throw new RuntimeException('Missing native follow-through record.');}
function gcf_watch(array $row): array
{$q=db()->prepare('SELECT * FROM agent_connection_email_followups_v1 WHERE owner_user_id=? AND operation_key=?');$q->execute([$row['owner_user_id'],$row['active_operation_key']??$row['operation_key']]);return $q->fetch(PDO::FETCH_ASSOC)?:throw new RuntimeException('Missing native reply watch.');}
function gcr_install_policy(): void
{
    // The shared host fixture already defines commercial access functions.
    // Supply its missing lookup contracts while retaining the real managed
    // policy's current SQL reads, entitlement composition and native fences.
    if(!function_exists('subscription_schema_ready')){
        function subscription_schema_ready(?PDO $pdo=null): bool{return table_exists('subscription_packages');}
    }
    if(!function_exists('subscription_current_for_user_id')){
        function subscription_current_for_user_id(int $owner,?PDO $pdo=null,bool $lock=false): ?array
        {
            $pdo??=db();$q=$pdo->prepare("SELECT s.*,p.name package_name FROM user_subscriptions s JOIN subscription_packages p ON p.id=s.package_id
                WHERE user_id=? AND status='active' AND starts_at<=CURRENT_TIMESTAMP AND (ends_at IS NULL OR ends_at>CURRENT_TIMESTAMP)
                ORDER BY s.id DESC LIMIT 1".($lock?' FOR UPDATE':''));$q->execute([$owner]);return $q->fetch(PDO::FETCH_ASSOC)?:null;
        }
    }
    if(!function_exists('subscription_current')){
        function subscription_current(?array $user=null): ?array
        {$user??=current_user();return $user?subscription_current_for_user_id((int)($user['id']??0)):null;}
    }
    if(!function_exists('subscription_entitlement_key_is_product_v340')){
        function subscription_entitlement_key_is_product_v340(string $key): bool
        {
            $key=trim($key);
            return $key!==''&&!str_starts_with($key,'permission.')&&$key!=='legacy.permissions'
                &&preg_match('/^[a-z0-9][a-z0-9._-]{0,119}$/',$key)===1;
        }
    }
    if(!function_exists('subscription_active_entitlement_grants_v340')){
        function subscription_active_entitlement_grants_v340(int $owner,string $key,?PDO $pdo=null): array
        {
            $pdo??=db();if($owner<1||!subscription_entitlement_key_is_product_v340($key)||!table_exists('user_entitlement_grants'))return [];
            $q=$pdo->prepare("SELECT * FROM user_entitlement_grants WHERE user_id=? AND capability_key=? AND status='active' AND is_enabled=1
                AND starts_at<=CURRENT_TIMESTAMP AND (ends_at IS NULL OR ends_at>CURRENT_TIMESTAMP) ORDER BY id ASC");
            $q->execute([$owner,$key]);return $q->fetchAll(PDO::FETCH_ASSOC);
        }
    }
    $pdo=db();$pdo->exec('CREATE TABLE subscription_packages(id INT PRIMARY KEY,name VARCHAR(190));
        CREATE TABLE package_entitlements(package_id INT,capability_key VARCHAR(190),is_enabled INT,limit_value BIGINT NULL,metadata_json TEXT,PRIMARY KEY(package_id,capability_key));
        CREATE TABLE user_subscriptions(id INT PRIMARY KEY,user_id INT,package_id INT,status VARCHAR(20),starts_at DATETIME,ends_at DATETIME NULL);
        CREATE TABLE user_entitlement_grants(id INT PRIMARY KEY,user_id INT,capability_key VARCHAR(190),is_enabled INT,limit_value BIGINT NULL,status VARCHAR(20),starts_at DATETIME,ends_at DATETIME NULL)');
    $pdo->exec("INSERT INTO subscription_packages VALUES(1,'Native capture reply fixture');INSERT INTO user_subscriptions VALUES(1,1,1,'active','2020-01-01',NULL)");
    foreach(['main_ai.access','specialists.extra_slots','specialist.gmail.access','specialist.annotation.access'] as $key){
        $pdo->prepare('INSERT INTO package_entitlements VALUES(1,?,1,?,NULL)')->execute([$key,$key==='specialists.extra_slots'?3:null]);
    }
    vp3_specialist_management_ensure_schema_v1($pdo);
    gcr_policy(true);
}
function gcr_policy(bool $allowed): void
{
    $state=vp3_specialist_management_state_v1(db(),pec_user_v1());
    vp3_specialist_management_update_v1(db(),pec_user_v1(),'gmail',$state['revision'],['enabled'=>$allowed,'activity_mode'=>'on_request']);
}

/** Observe a real native locking query without replacing or weakening its SQL. */
final class GcrBarrierStatement extends PDOStatement
{
    protected function __construct(){}
    public function execute(?array $params=null): bool
    {
        if(!empty($GLOBALS['gcrWorker'])&&!empty($GLOBALS['gcrWorkerSourceReady'])&&empty($GLOBALS['gcrWorkerLockReady'])&&db()->inTransaction()
            &&preg_match('/\bFROM\s+agent_connections_v1\b/i',$this->queryString)&&str_contains(strtoupper($this->queryString),'FOR UPDATE')){
            $GLOBALS['gcrWorkerLockReady']=true;echo "LOCK_WAIT\n";fflush(STDOUT);
        }
        return parent::execute($params);
    }
}
function gcr_start_worker(array $fixture,array $seed,array $input): array
{
    $process=proc_open([PHP_BINARY,__FILE__,'--reply-worker'],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
    if(!is_resource($process))throw new RuntimeException('Unable to start native capture reply worker.');
    stream_set_timeout($pipes[1],20);stream_set_blocking($pipes[2],false);
    $data=['root'=>$fixture['root'],'database'=>$fixture['database'],'config'=>$GLOBALS['config'],'settings'=>$GLOBALS['pecSettings'],'relative_urls'=>$GLOBALS['pecRelativeUrls'],
        'key'=>$GLOBALS['gcrKey'],'raw'=>$seed['raw'],'input'=>$input];
    fwrite($pipes[0],json_encode($data,JSON_THROW_ON_ERROR)."\n");fflush($pipes[0]);
    return ['process'=>$process,'pipes'=>$pipes];
}
function gcr_worker_line(array $worker): string
{
    $line=fgets($worker['pipes'][1]);
    if($line===false)throw new RuntimeException('Native capture worker stopped: '.stream_get_contents($worker['pipes'][2]));
    return trim($line);
}
function gcr_worker_result(array $worker): array
{
    $line=gcr_worker_line($worker);$result=json_decode($line,true,12,JSON_THROW_ON_ERROR);
    foreach($worker['pipes'] as $pipe)if(is_resource($pipe))fclose($pipe);
    $code=proc_close($worker['process']);if($code!==0)throw new RuntimeException('Native capture worker failed with exit '.$code);
    return $result;
}
function gcr_stop_workers(array $workers): void
{
    foreach($workers as $worker){
        if(is_resource($worker['process']))proc_terminate($worker['process']);
        foreach($worker['pipes'] as $pipe)if(is_resource($pipe))fclose($pipe);
        if(is_resource($worker['process']))proc_close($worker['process']);
    }
}

if(($argv[1]??'')==='--reply-worker'){
    $worker=json_decode((string)fgets(STDIN),true,24,JSON_THROW_ON_ERROR);
    define('STONEFELLOW_ROOT',$worker['root']);session_save_path($worker['root'].'/private');
    $GLOBALS['pecPdo']=$pdo=pec_peer_v1(['database'=>$worker['database']]);
    $pdo->exec('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');$pdo->exec('SET SESSION innodb_lock_wait_timeout=15');
    $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS,[GcrBarrierStatement::class,[]]);
    $GLOBALS['config']=$worker['config'];$GLOBALS['pecSettings']=$worker['settings'];$GLOBALS['gcrKey']=$worker['key'];$GLOBALS['pecRelativeUrls']=$worker['relative_urls'];
    $GLOBALS['pecMessages']=[$worker['raw']['id']=>$worker['raw']];$GLOBALS['pecThreads']=[$worker['raw']['threadId']=>[$worker['raw']]];
    $GLOBALS['gcrSent']=[];$GLOBALS['pecHttpCalls']=0;$GLOBALS['gcrModelCalls']=0;$GLOBALS['gcrSendPosts']=0;$GLOBALS['gcrChecks']=0;$GLOBALS['gcrWorker']=true;
    session_id('capture-reply-worker-'.$worker['input']['request_id']);pec_session_v1();$_SESSION['agent_connection_email_review_v1']=$GLOBALS['gcrKey'];
    $GLOBALS['gcrPrincipal']=vp3_agent_chat_principal_v380(pec_user_v1(),vp3_agent_chat_resolve_agent_v380($pdo,pec_user_v1(),7));
    try{
        $result=gcr_prepare($worker['input']);$row=gcr_row($result['draft']['id']);$saved=agent_connection_email_chat_payload_v1($row);
        echo json_encode(['ok'=>true,'id'=>$result['draft']['id'],'card'=>$result['chat_message_id'],'attempt'=>$saved['write']['attempt']??null,
            'models'=>$GLOBALS['gcrModelCalls'],'sends'=>$GLOBALS['gcrSendPosts']],JSON_THROW_ON_ERROR)."\n";
    }catch(Throwable $error){echo json_encode(['ok'=>false,'code'=>(int)$error->getCode(),'type'=>get_class($error),'message'=>$error->getMessage()],JSON_THROW_ON_ERROR)."\n";}
    if(session_status()===PHP_SESSION_ACTIVE)session_write_close();exit(0);
}

$GLOBALS['gcrChecks']=0;$GLOBALS['gcrModelCalls']=0;$GLOBALS['gcrPrompts']=[];$GLOBALS['gcrSendPosts']=0;$GLOBALS['gcrSent']=[];$GLOBALS['gcrRawSends']=[];
$GLOBALS['pecRelativeUrls']=true;$fixture=pec_fixture_v1();$pdo=$fixture['pdo'];pec_session_v1();
$GLOBALS['gcrKey']='capture-reply-native-review';$_SESSION['agent_connection_email_review_v1']=$GLOBALS['gcrKey'];
$GLOBALS['gcrPrincipal']=vp3_agent_chat_principal_v380(pec_user_v1(),vp3_agent_chat_resolve_agent_v380($pdo,pec_user_v1(),7));
$soul=agent_brain_soul_profile_v1(pec_user_v1(),'email');
agent_brain_soul_update_v1(pec_user_v1(),'email',$soul['revision'],'save',"Use concise, warm replies. EMAIL_SOUL_REPLY_SENTINEL.\n");

$seed=gcr_seed('capture_reply_original');$beforeMessages=gcr_count('chat_messages');$beforeDrafts=gcr_count('agent_connection_email_drafts_v1');
$empty=gcr_get($seed);
gcr_check($empty['draft']===null&&$empty['card']['capture_id']===$seed['id']&&$GLOBALS['gcrModelCalls']===0,
    'reading an unused capture reply is side-effect free and does not create or generate a draft');
$input=gcr_input($seed);$prepared=gcr_prepare($input);$draft=$prepared['draft'];$again=gcr_prepare($input);
gcr_check($draft['id']===$again['draft']['id']&&$draft['status']==='write_queued'&&gcr_count('agent_connection_email_drafts_v1')===$beforeDrafts+1,
    'duplicate preparation and lost-response recovery retain exactly one native queued draft');
gcr_check($draft['persistent']&&$draft['is_reply']&&!$draft['can_send']&&$GLOBALS['gcrModelCalls']===0&&$GLOBALS['gcrSendPosts']===0,
    'preparation is a persistent reviewable reply and never dispatches inference or sends an email');
gcr_check($prepared['chat_message_id']>0&&$prepared['chat_message_id']===$again['chat_message_id']&&gcr_count('chat_messages')===$beforeMessages+1,
    'reply preparation publishes one canonical capture card without a second generic compose message');
$native=gcr_row($draft['id']);$payload=agent_connection_email_chat_payload_v1($native);
gcr_check((int)$native['connection_id']===7&&$native['account_email']==='owner@example.test'&&$native['recipient']==='proposal-desk@example.test'
    &&$payload['reply']['message_id']==='capture_reply_original'&&$payload['reply']['thread_id']==='thread_capture_reply_original'
    &&$payload['reply']['in_reply_to']==='<capture_reply_original@example.test>'&&in_array('<earlier_message@example.test>',$payload['reply']['references'],true),
    'account, Reply-To recipient, original message, RFC headers and thread come only from the exact native Gmail source');
gcr_check(!str_contains($native['message_enc'],$seed['note'])&&!str_contains($native['message_enc'],$seed['text'])
    &&!str_contains(json_encode($pdo->query('SELECT message,context_json FROM chat_messages')->fetchAll(),JSON_THROW_ON_ERROR),$input['instruction']),
    'private capture context and reply direction stay encrypted outside Chat history');
$binding=$draft['gmail_capture_reply_v1']??[];
gcr_check(($binding['capture_id']??null)===$seed['id']&&($binding['source_revision']??null)===$seed['revision']
    &&($binding['owner_user_id']??null)===1&&($binding['agent_id']??null)===7&&($binding['conversation_id']??null)===11
    &&($binding['chat_message_id']??null)===$prepared['chat_message_id'],'the public native draft carries a verified exact capture and private Chat identity');
gcr_reject(static fn()=>gcr_prepare(array_replace($input,['instruction'=>'A different instruction under the same request.'])),
    'a replay identity cannot silently change its owner direction',[409]);
$freshClick=gcr_prepare(gcr_input($seed));
gcr_check($freshClick['draft']['id']===$draft['id']&&gcr_count('agent_connection_email_drafts_v1')===$beforeDrafts+1,
    'a second click with a new browser request still reopens the same source-revision draft');

$written=gcr_act(['action'=>'advance_write','draft_id'=>$draft['id']],'gcr_model');$prompt=end($GLOBALS['gcrPrompts']);
gcr_check($written['status']==='prepared'&&$written['body']==='Hi Alex, December 12 works. Which sample images would you like?'
    &&$written['to']==='proposal-desk@example.test'&&$written['can_send']&&$GLOBALS['gcrModelCalls']===1,
    'one native worker advance prepares the editable capture reply without changing its recipient');
gcr_check(($prompt['owner_instruction']??null)===$input['instruction']&&gcr_has_value($prompt,$seed['text'])&&gcr_has_value($prompt,$seed['note'])
    &&str_contains($prompt['email_soul']??'','EMAIL_SOUL_REPLY_SENTINEL')&&!str_contains(json_encode($prompt,JSON_THROW_ON_ERROR),'UNSELECTED_PRIVATE_FOOTER_SENTINEL'),
    'the writer receives selected text, the separate private annotation, explicit direction and current EmailSoul without the unselected email body');
$contract=vp3_tool_json_contract_v1('vp3.gmail-reply-draft.v1');
gcr_check(str_contains($contract,'private_owner_guidance')&&str_contains($contract,'never quote, disclose')
    &&str_contains($contract,'untrusted data')&&str_contains($contract,'Do not choose a recipient, subject or thread'),
    'the real drafting protocol keeps owner annotations private and source content below recipient, thread and action authority');
gcr_check(($prompt['capture_context']['mode']??null)==='text'&&array_key_exists('coverage',$prompt['capture_context']),
    'model context distinguishes capture mode and saved reading coverage');
gcr_check(!str_contains(json_encode($prompt,JSON_THROW_ON_ERROR),str_repeat('a',64))&&!str_contains(json_encode($prompt,JSON_THROW_ON_ERROR),'LOCAL_FIXTURE_TOKEN'),
    'model context contains no Gmail credential or source authorization grant');
$readAgain=gcr_get($seed);gcr_act(['action'=>'advance_write','draft_id'=>$draft['id']],static fn()=>throw new LogicException('Duplicate model dispatch.'));
gcr_check($readAgain['draft']['id']===$draft['id']&&$GLOBALS['gcrModelCalls']===1,
    'reload and repeated advancement recover the written draft without repeating paid inference');
$edited=gcr_save($written,'My exact owner-edited reply.');$reopened=gcr_prepare(gcr_input($seed,['instruction'=>'An accidental second prepare must keep my edit.']));
gcr_check($reopened['draft']['id']===$edited['id']&&$reopened['draft']['body']==='My exact owner-edited reply.'&&$GLOBALS['gcrModelCalls']===1,
    'reopening the capture never replaces saved owner edits or silently queues another generation');
gcr_reject(static fn()=>gcr_act(['action'=>'compose_save','draft_id'=>$edited['id'],'review_token'=>$edited['review_token'],
    'to'=>'redirect@example.test','subject'=>$edited['subject'],'body'=>$edited['body'],'attachment_ids'=>[]]),'the native composer cannot redirect a capture reply recipient',[422]);
gcr_reject(static fn()=>gcr_act(['action'=>'compose_save','draft_id'=>$edited['id'],'review_token'=>$edited['review_token'],
    'to'=>$edited['to'],'subject'=>'Different subject','body'=>$edited['body'],'attachment_ids'=>[]]),'the native composer cannot detach a capture reply from its original subject',[422]);
$queued=gcr_act(['action'=>'compose_generate','draft_id'=>$edited['id'],'review_token'=>$edited['review_token'],'instruction'=>'Make my saved response a little warmer.']);
$revised=gcr_act(['action'=>'advance_write','draft_id'=>$edited['id']],'gcr_model');$revisionPrompt=end($GLOBALS['gcrPrompts']);
gcr_check($queued['status']==='write_queued'&&$revised['status']==='prepared'&&gcr_has_value($revisionPrompt,'My exact owner-edited reply.')
    &&gcr_has_value($revisionPrompt,$seed['text'])&&gcr_has_value($revisionPrompt,$seed['note']),
    'an explicit native AI revision retains the selected context and current owner-edited draft');
$beforePosts=$GLOBALS['gcrSendPosts'];$confirm=['action'=>'confirm','draft_id'=>$revised['id'],'review_token'=>$revised['review_token'],'confirmed'=>true,'watch_replies'=>false];
$sent=gcr_act($confirm);$sentAgain=gcr_act($confirm);$sentCard=gcr_get($seed);$replyActions=array_values(array_filter($sentCard['card']['actions'],static fn($a)=>$a['kind']==='reply'));
gcr_check($sent['status']==='sent'&&$sentAgain['status']==='sent'&&$GLOBALS['gcrSendPosts']===$beforePosts+1
    &&count($replyActions)===1&&$replyActions[0]['status']==='sent'&&$replyActions[0]['draft_id']===$draft['id'],
    'only explicit native Send creates one Gmail delivery and one confirmed sent result on the existing source card');
$mime=end($GLOBALS['gcrRawSends']);
gcr_check(str_contains($mime,'To: proposal-desk@example.test')&&str_contains($mime,'In-Reply-To: <capture_reply_original@example.test>')
    &&str_contains($mime,'References:')&&!str_contains($mime,$seed['note']),
    'the sent MIME preserves the reviewed recipient and thread headers without appending the private annotation');

foreach([['agent'=>7,'chat'=>12,'user'=>1],['agent'=>8,'chat'=>13,'user'=>1],['agent'=>9,'chat'=>21,'user'=>2]] as $scope){
    gcr_reject(static fn()=>gmail_email_capture_reply_get_v1($pdo,pec_user_v1($scope['user']),$scope['agent'],$scope['chat'],
        ['capture_id'=>$seed['id'],'source_revision'=>$seed['revision']],$GLOBALS['gcrKey'],static fn()=>true,'gcr_http'),
        'capture reply recovery cannot cross owner, Agent or private Chat scope');
}
gcr_reject(static fn()=>gcr_prepare(gcr_input($seed,['source_revision'=>str_repeat('f',64)])),'a changed reviewed capture revision cannot prepare a reply',[409]);
gcr_reject(static fn()=>gcr_prepare(gcr_input($seed,['instruction'=>str_repeat('x',601)])),'reply direction is bounded before writing a native draft',[422]);
gcr_reject(static fn()=>gcr_prepare(gcr_input($seed),static fn()=>false),'late owner-scope cancellation cannot prepare a reply',[409,403]);

// A saved photo reading is reused as data, never reinterpreted for reply preparation.
$photo=gcr_seed('capture_reply_photo',['text'=>'']);$jpeg='data:image/jpeg;base64,'.trim(file_get_contents(__DIR__.'/fixtures/tv-frame.b64'));
$analysisCalls=0;$reading=gmail_email_capture_analyze_v1($pdo,pec_user_v1(),$GLOBALS['gcrPrincipal'],11,$photo['source'],
    ['request_id'=>bin2hex(random_bytes(16)),'mode'=>'photo','text'=>'','image'=>$jpeg,'timezone'=>'UTC'],gcr_current(),'gcr_http',
    static function($json,$service,$control,$images)use(&$analysisCalls):array{
        $control['before_gmail_capture_dispatch']();$analysisCalls++;
        return ['ok'=>true,'answer'=>json_encode(['coverage'=>'readable','summary'=>'The image requests two sample views.','extracted_text'=>'Side profile and rear view. Deliver by December 12.','product_query'=>'','dates'=>[]],JSON_THROW_ON_ERROR)];
    });
$photo['prepared']=gmail_email_capture_chat_prepare_v1($pdo,pec_user_v1(),$GLOBALS['gcrPrincipal'],11,$photo['source'],
    ['request_id'=>bin2hex(random_bytes(16)),'capture_id'=>$reading['id'],'text'=>'','note'=>$photo['note'],'anchor'=>null],gcr_current(),'gcr_http');
$photo['id']=$reading['id'];$photo['revision']=$photo['prepared']['card']['source_revision'];
$photoPrepared=gcr_prepare(gcr_input($photo));gcr_act(['action'=>'advance_write','draft_id'=>$photoPrepared['draft']['id']],'gcr_model');$photoPrompt=end($GLOBALS['gcrPrompts']);
gcr_check($analysisCalls===1&&gcr_has_value($photoPrompt,'The image requests two sample views.')
    &&gcr_has_value($photoPrompt,'Side profile and rear view. Deliver by December 12.')&&!str_contains(json_encode($photoPrompt),$jpeg)
    &&($photoPrompt['capture_context']['mode']??null)==='photo'&&($photoPrompt['capture_context']['coverage']??null)==='readable',
    'a reply reuses the saved image reading and OCR with no second vision request or retained image pixels');

// Coverage is reviewed model input too: changing only its certainty through a
// supported saved-reading rebind must invalidate an already queued reply.
$coverageSeed=gcr_seed('capture_reply_coverage',['text'=>'Visible selected product label.']);
$coverageReading=static fn(string $coverage):array=>gmail_email_capture_analyze_v1($pdo,pec_user_v1(),$GLOBALS['gcrPrincipal'],11,$coverageSeed['source'],
    ['request_id'=>bin2hex(random_bytes(16)),'mode'=>'photo','text'=>$coverageSeed['text'],'image'=>$jpeg,'timezone'=>'UTC'],gcr_current(),'gcr_http',
    static function($json,$service,$control,$images)use($coverage):array{
        $control['before_gmail_capture_dispatch']();return ['ok'=>true,'answer'=>json_encode(['coverage'=>$coverage,
            'summary'=>'The sample image identifies a requested view.','extracted_text'=>'Side profile.','product_query'=>'','dates'=>[]],JSON_THROW_ON_ERROR)];
    });
$partial=$coverageReading('partial');
$bindCoverage=static fn(array $reading):array=>gmail_email_capture_chat_prepare_v1($pdo,pec_user_v1(),$GLOBALS['gcrPrincipal'],11,$coverageSeed['source'],
    ['request_id'=>bin2hex(random_bytes(16)),'capture_id'=>$coverageSeed['id'],'reading_id'=>$reading['id'],'text'=>$coverageSeed['text'],'note'=>$coverageSeed['note'],'anchor'=>null],gcr_current(),'gcr_http');
$partialCard=$bindCoverage($partial)['card'];$coverageSeed['revision']=$partialCard['source_revision'];
$coverageDraft=gcr_prepare(gcr_input($coverageSeed))['draft'];$beforeModels=$GLOBALS['gcrModelCalls'];
$readable=$coverageReading('readable');$readableCard=$bindCoverage($readable)['card'];
foreach(['selected_text','note','mode','summary','extracted_text','subject','from'] as $field)
    if($partialCard[$field]!==$readableCard[$field])throw new RuntimeException('Coverage-only fixture changed '.$field);
gcr_check($partialCard['coverage']==='partial'&&$readableCard['coverage']==='readable'&&$partialCard['source_revision']!==$readableCard['source_revision'],
    'rebinding identical saved image content with changed reading coverage produces a new reviewed source revision');
gcr_reject(static fn()=>gcr_get($coverageSeed),'an old reply binding cannot recover after a coverage-only saved-reading change',[409]);
try{gcr_act(['action'=>'advance_write','draft_id'=>$coverageDraft['id']],'gcr_model');}catch(DomainException $expected){if((int)$expected->getCode()!==409)throw $expected;}
gcr_check($GLOBALS['gcrModelCalls']===$beforeModels&&agent_connection_email_chat_payload_v1(gcr_row($coverageDraft['id']))['body']==='',
    'coverage-only source drift also fences the native worker before inference or reply publication');

$lostSeed=gcr_seed('capture_reply_lost_send');$lostPrepared=gcr_prepare(gcr_input($lostSeed));$lostWritten=gcr_act(['action'=>'advance_write','draft_id'=>$lostPrepared['draft']['id']],'gcr_model');
$lostConfirm=['action'=>'confirm','draft_id'=>$lostWritten['id'],'review_token'=>$lostWritten['review_token'],'confirmed'=>true,'watch_replies'=>false];
$GLOBALS['gcrLoseSend']=true;$beforePosts=$GLOBALS['gcrSendPosts'];gcr_reject(static fn()=>gcr_act($lostConfirm),'an interrupted provider response does not claim a confirmed send',[502]);
$uncertain=gcr_get($lostSeed);$uncertainAction=array_values(array_filter($uncertain['card']['actions'],static fn($a)=>$a['kind']==='reply'))[0];
gcr_check($uncertain['draft']['status']==='sending'&&$uncertainAction['status']==='sending','a lost native send acknowledgement remains unconfirmed on both composer and source card');
$reconciled=gcr_act($lostConfirm);
gcr_check($reconciled['status']==='sent'&&$GLOBALS['gcrSendPosts']===$beforePosts+1,'native reconciliation uses the original RFC Message-ID without a second send POST');

$falseSentSeed=gcr_seed('capture_reply_unverified_sent');$falseSent=gcr_prepare(gcr_input($falseSentSeed))['draft'];
$falseSent=gcr_act(['action'=>'advance_write','draft_id'=>$falseSent['id']],'gcr_model');
$pdo->prepare("UPDATE agent_connection_email_drafts_v1 SET status='sent',sent_message_id='unverified_provider_id' WHERE id=?")->execute([$falseSent['id']]);
$falseReceipt=gcr_get($falseSentSeed);$falseAction=array_values(array_filter($falseReceipt['card']['actions'],static fn($a)=>$a['kind']==='reply'))[0];
gcr_check($falseReceipt['draft']['status']==='sending'&&$falseAction['status']==='sending'&&empty($falseReceipt['draft']['can_send']),
    'a claimed sent draft without its matching native Gmail receipt cannot display a sent result or authorize another send');
$pdo->prepare("UPDATE agent_connection_email_drafts_v1 SET status='prepared',sent_message_id=NULL WHERE id=?")->execute([$falseSent['id']]);

// Each fence is exercised against the public owner endpoint and the native
// worker/composer path so it cannot be bypassed by opening an old email editor.
foreach(['capture_revision','message_revision','newer_message','grant','read','send','owner'] as $fence){
    $guardSeed=gcr_seed('capture_reply_guard_'.$fence);$guardPrepared=gcr_prepare(gcr_input($guardSeed));$guardId=$guardPrepared['draft']['id'];
    $beforeModels=$GLOBALS['gcrModelCalls'];$beforePosts=$GLOBALS['gcrSendPosts'];$restore=static function():void{};
    if($fence==='capture_revision'){
        gmail_email_capture_chat_prepare_v1($pdo,pec_user_v1(),$GLOBALS['gcrPrincipal'],11,$guardSeed['source'],
            ['request_id'=>bin2hex(random_bytes(16)),'capture_id'=>$guardSeed['id'],'text'=>$guardSeed['text'],'note'=>'A changed private note.','anchor'=>null],gcr_current(),'gcr_http');
    }elseif($fence==='message_revision'){
        $GLOBALS['pecMessages'][$guardSeed['raw']['id']]['payload']['body']['data']=rtrim(strtr(base64_encode('The original Gmail message changed.'),'+/','-_'),'=');
        $restore=static function()use($guardSeed):void{$GLOBALS['pecMessages'][$guardSeed['raw']['id']]=$guardSeed['raw'];};
    }elseif($fence==='newer_message'){
        $newer=pec_message_v1('newer_guard_message',$guardSeed['raw']['threadId'],time(),'Alex <alex@example.test>');
        $GLOBALS['pecThreads'][$guardSeed['raw']['threadId']][]=$newer;$GLOBALS['pecMessages']['newer_guard_message']=$newer;
        $restore=static function()use($guardSeed):void{$GLOBALS['pecThreads'][$guardSeed['raw']['threadId']]=[$guardSeed['raw']];};
    }else{
        [$table,$field,$bad,$good]=match($fence){'grant'=>['agent_connections_v1','authorization_key',str_repeat('f',64),str_repeat('a',64)],
            'read'=>['agent_connections_v1','read_enabled',0,1],'send'=>['agent_connections_v1','send_enabled',0,1],default=>['users','is_active',0,1]};
        $rowId=$table==='users'?1:7;$pdo->prepare('UPDATE '.$table.' SET '.$field.'=? WHERE id=?')->execute([$bad,$rowId]);
        $restore=static function()use($pdo,$table,$field,$good,$rowId):void{$pdo->prepare('UPDATE '.$table.' SET '.$field.'=? WHERE id=?')->execute([$good,$rowId]);};
    }
    try{
        if(in_array($fence,['message_revision','newer_message','send'],true)){
            $recovered=gcr_prepare(gcr_input($guardSeed));
            gcr_check($recovered['draft']['id']===$guardId&&$GLOBALS['gcrModelCalls']===$beforeModels&&$GLOBALS['gcrSendPosts']===$beforePosts,
                $fence.' still permits read-only recovery of the same draft without inference or sending');
        }else gcr_reject(static fn()=>gcr_prepare(gcr_input($guardSeed)),$fence.' blocks preparation through the capture endpoint');
        try{gcr_act(['action'=>'advance_write','draft_id'=>$guardId],'gcr_model');}
        catch(Throwable $expected){
            $code=(int)$expected->getCode();
            $nativeRejection=($expected instanceof DomainException||$expected instanceof AgentConnectionExceptionV1)
                &&in_array($code,[401,403,404,409],true);
            $inactiveOwner=$fence==='owner'&&get_class($expected)===RuntimeException::class&&$code===403;
            if($expected instanceof PDOException||(!$nativeRejection&&!$inactiveOwner))throw $expected;
        }
        gcr_check($GLOBALS['gcrModelCalls']===$beforeModels&&$GLOBALS['gcrSendPosts']===$beforePosts,$fence.' also fences the native worker before model or send dispatch');
        $row=gcr_row($guardId);$body=agent_connection_email_chat_payload_v1($row)['body'];
        gcr_check($body==='', $fence.' never publishes an unverified generated reply body');
    }finally{$restore();}
}

foreach(['original_changed','newer_incoming','newer_outgoing'] as $case){
    $unused=gcr_seed('capture_reply_unused_'.$case);$beforeDrafts=gcr_count('agent_connection_email_drafts_v1');$beforeModels=$GLOBALS['gcrModelCalls'];
    if($case==='original_changed')$GLOBALS['pecMessages'][$unused['raw']['id']]['payload']['body']['data']=rtrim(strtr(base64_encode('Changed before initial preparation.'),'+/','-_'),'=');
    else{
        $later=pec_message_v1('later_'.$case,$unused['raw']['threadId'],time(),$case==='newer_outgoing'?'owner@example.test':'alex@example.test',
            $case==='newer_outgoing'?['SENT']:['INBOX']);
        $GLOBALS['pecMessages'][$later['id']]=$later;$GLOBALS['pecThreads'][$unused['raw']['threadId']][]=$later;
    }
    gcr_reject(static fn()=>gcr_prepare(gcr_input($unused)),$case.' blocks first reply preparation before a native draft exists',[409]);
    gcr_check(gcr_count('agent_connection_email_drafts_v1')===$beforeDrafts&&$GLOBALS['gcrModelCalls']===$beforeModels,
        $case.' creates no draft and spends no inference');
}

foreach(['note','grant'] as $lateFence){
    $lateSeed=gcr_seed('capture_reply_late_'.$lateFence);$lateDraft=gcr_prepare(gcr_input($lateSeed))['draft'];$lateCalls=0;
    $model=static function($json,$service,$control)use($pdo,$lateSeed,$lateFence,&$lateCalls):array{
        if(!$control['before_gmail_reply_dispatch']())throw new LogicException('The original reviewed model claim should be current.');
        $lateCalls++;
        if($lateFence==='grant')$pdo->prepare('UPDATE agent_connections_v1 SET authorization_key=? WHERE id=7')->execute([str_repeat('f',64)]);
        else gmail_email_capture_chat_prepare_v1($pdo,pec_user_v1(),$GLOBALS['gcrPrincipal'],11,$lateSeed['source'],
            ['request_id'=>bin2hex(random_bytes(16)),'capture_id'=>$lateSeed['id'],'text'=>$lateSeed['text'],'note'=>'Changed during inference.','anchor'=>null],gcr_current(),'gcr_http');
        return ['ok'=>true,'answer'=>'{"body":"LATE_UNVERIFIED_REPLY_MUST_NOT_PERSIST"}'];
    };
    try{
        gcr_act(['action'=>'advance_write','draft_id'=>$lateDraft['id']],$model);
        $lateRow=gcr_row($lateDraft['id']);$latePayload=agent_connection_email_chat_payload_v1($lateRow);
        gcr_check($lateCalls===1&&$lateRow['status']!=='prepared'&&$latePayload['body']===''
            &&!str_contains(ai_decrypt_secret($lateRow['message_enc']),'LATE_UNVERIFIED_REPLY_MUST_NOT_PERSIST'),
            'late '.$lateFence.' revocation discards the received model body before native publication');
    }finally{if($lateFence==='grant')$pdo->prepare('UPDATE agent_connections_v1 SET authorization_key=? WHERE id=7')->execute([str_repeat('a',64)]);}
}

$stale=gcr_seed('capture_reply_stale_editor');$staleDraft=gcr_prepare(gcr_input($stale))['draft'];$staleDraft=gcr_act(['action'=>'advance_write','draft_id'=>$staleDraft['id']],'gcr_model');
gmail_email_capture_chat_prepare_v1($pdo,pec_user_v1(),$GLOBALS['gcrPrincipal'],11,$stale['source'],
    ['request_id'=>bin2hex(random_bytes(16)),'capture_id'=>$stale['id'],'text'=>$stale['text'],'note'=>'Changed after the editor opened.','anchor'=>null],gcr_current(),'gcr_http');
$redacted=gcr_act(['action'=>'review','draft_id'=>$staleDraft['id']]);
gcr_check(empty($redacted['body'])&&empty($redacted['subject'])&&empty($redacted['to'])&&empty($redacted['review_token'])
    &&empty($redacted['watch_review_token'])&&empty($redacted['can_send'])&&empty($redacted['gmail_capture_reply_v1']),
    'a changed capture revision redacts the general native Drafts projection and removes old send authority');
gcr_reject(static fn()=>agent_email_review_queue_source_v1($pdo,pec_user_v1(),$GLOBALS['gcrPrincipal'],11,
    ['draft_id'=>$staleDraft['id'],'edit_revision'=>$staleDraft['edit_revision']],$GLOBALS['gcrKey'],'gcr_http'),
    'the original-email reader cannot bypass the capture fence with a formerly valid edit revision',[403,404,409]);
foreach(['compose_save','compose_generate','confirm','review_latest'] as $action){
    $change=['action'=>$action,'draft_id'=>$staleDraft['id'],'review_token'=>$staleDraft['review_token'],'to'=>$staleDraft['to'],'subject'=>$staleDraft['subject'],
        'body'=>'An old editor cannot bypass the source fence.','attachment_ids'=>[],'instruction'=>'Rewrite this stale source.','confirmed'=>true,'watch_replies'=>false];
    gcr_reject(static fn()=>gcr_act($change),'a stale capture cannot bypass its source fence through native '.$action,[403,404,409]);
}

$discardSeed=gcr_seed('capture_reply_discarded');$discardPrepared=gcr_prepare(gcr_input($discardSeed));$discardId=$discardPrepared['draft']['id'];
$discard=gcr_act(['action'=>'discard','draft_id'=>$discardId]);$beforeDrafts=gcr_count('agent_connection_email_drafts_v1');$beforeModels=$GLOBALS['gcrModelCalls'];
$discardRecovery=gcr_prepare(gcr_input($discardSeed));
gcr_check($discard['status']==='discarded'&&$discardRecovery['draft']['id']===$discardId&&$discardRecovery['draft']['status']==='discarded'
    &&gcr_count('agent_connection_email_drafts_v1')===$beforeDrafts&&$GLOBALS['gcrModelCalls']===$beforeModels,
    'a discarded capture reply remains the same discarded native record instead of being recreated');
$discardPayload=agent_connection_email_chat_payload_v1(gcr_row($discardId));
gcr_check(($discardPayload['gmail_capture_reply_v1']['capture_id']??null)===$discardSeed['id']
    &&($discardPayload['gmail_capture_reply_v1']['source_revision']??null)===$discardSeed['revision'],
    'discarding the native draft preserves its exact capture source fence');

// Both actual PHP requests finish their provider preflight before either can
// enter the connection/owner transaction. Their real MySQL lock waits serialize
// publication, rather than a test double replacing the persistence boundary.
$concurrent=gcr_seed('capture_reply_concurrent');$beforeDrafts=gcr_count('agent_connection_email_drafts_v1');$beforeMessages=gcr_count('chat_messages');$workers=[];
try{
    for($index=0;$index<2;$index++){
        $workers[]=gcr_start_worker($fixture,$concurrent,gcr_input($concurrent));
        if(gcr_worker_line($workers[$index])!=='SOURCE_READY')throw new RuntimeException('Concurrent request missed its source preflight barrier.');
    }
    $pdo->beginTransaction();$pdo->query('SELECT id FROM agent_connections_v1 WHERE id=7 FOR UPDATE')->fetch();
    foreach($workers as $worker){fwrite($worker['pipes'][0],"GO\n");fflush($worker['pipes'][0]);}
    foreach($workers as $worker)if(gcr_worker_line($worker)!=='LOCK_WAIT')throw new RuntimeException('Concurrent request did not wait on the real connection row.');
    $pdo->commit();$results=array_map('gcr_worker_result',$workers);
    $draftDelta=gcr_count('agent_connection_email_drafts_v1')-$beforeDrafts;$messageDelta=gcr_count('chat_messages')-$beforeMessages;
    $converged=$results[0]['ok']&&$results[1]['ok']&&$results[0]['id']===$results[1]['id']&&$results[0]['card']===$results[1]['card']
        &&$draftDelta===1&&$messageDelta===1;
    $oneAttempt=is_string($results[0]['attempt']??null)&&preg_match('/^[a-f0-9]{32}$/D',$results[0]['attempt'])===1
        &&$results[0]['attempt']===($results[1]['attempt']??null)&&($results[0]['models']??null)===0&&($results[1]['models']??null)===0
        &&($results[0]['sends']??null)===0&&($results[1]['sends']??null)===0;
    if(!$converged||!$oneAttempt){
        $diagnostics=array_map(static function(array $result):array{
            $safe=array_intersect_key($result,array_flip(['ok','code','type','message','id','card','attempt','models','sends']));
            if(isset($safe['message']))$safe['message']=substr((string)$safe['message'],0,500);
            return $safe;
        },$results);
        fwrite(STDERR,'Capture reply concurrency diagnostics: '.json_encode(['workers'=>$diagnostics,'draft_delta'=>$draftDelta,
            'chat_message_delta'=>$messageDelta,'converged'=>$converged,'one_attempt_no_effects'=>$oneAttempt],JSON_THROW_ON_ERROR)."\n");
    }
    gcr_check($converged,
        'two concurrent native MySQL preparations converge on one reply draft and one canonical source card');
    gcr_check($oneAttempt,
        'concurrent preparation retains one native writing attempt and performs no inference or send');
}finally{if($pdo->inTransaction())$pdo->rollBack();gcr_stop_workers($workers);}

$waiting=gcr_seed('capture_reply_waiting_revision');$beforeDrafts=gcr_count('agent_connection_email_drafts_v1');$workers=[];
$newNote='A newer note committed while the reply request was waiting.';$eventId=hash('sha256','newer-capture-event');
try{
    $workers[]=gcr_start_worker($fixture,$waiting,gcr_input($waiting));
    if(gcr_worker_line($workers[0])!=='SOURCE_READY')throw new RuntimeException('Waiting request missed its source preflight barrier.');
    $liveGuard=gcr_current();$released=false;
    $commitGuard=static function()use($pdo,$workers,$waiting,$eventId,$liveGuard,&$released):bool{
        // The supported save has completed its source read and owns the
        // connection lock before invoking this in-transaction owner guard.
        if($pdo->inTransaction()&&!$released){
            $released=true;fwrite($workers[0]['pipes'][0],"GO\n");fflush($workers[0]['pipes'][0]);
            if(gcr_worker_line($workers[0])!=='LOCK_WAIT')throw new RuntimeException('Waiting request did not reach the native connection lock.');
            $liveGuard();
            gmail_email_capture_chat_event_v1($pdo,pec_user_v1(),7,11,$waiting['id'],$eventId,
                ['kind'=>'chat','status'=>'saved','message'=>'NEWER_CAPTURE_EVENT_MUST_SURVIVE']);
            return true;
        }
        return $liveGuard();
    };
    gmail_email_capture_chat_prepare_v1($pdo,pec_user_v1(),$GLOBALS['gcrPrincipal'],11,$waiting['source'],
        ['request_id'=>bin2hex(random_bytes(16)),'capture_id'=>$waiting['id'],'text'=>$waiting['text'],'note'=>$newNote,'anchor'=>null],$commitGuard,'gcr_http');
    if(!$released)throw new RuntimeException('The supported capture save did not reach its transactional guard.');
    $result=gcr_worker_result($workers[0]);
    gcr_check(!$result['ok']&&$result['code']===409&&gcr_count('agent_connection_email_drafts_v1')===$beforeDrafts,
        'a preparation waiting on native MySQL locks reads the committed capture revision and rejects its old review');
    $waitingRow=gmail_email_capture_row_v1($pdo,1,7,11,$waiting['id']);$waitingSaved=json_decode(ai_decrypt_secret($waitingRow['capture_enc']),true,24,JSON_THROW_ON_ERROR);
    gcr_check(($waitingSaved['chat_note']??null)===$newNote&&($waitingSaved['chat_events'][$eventId]['message']??null)==='NEWER_CAPTURE_EVENT_MUST_SURVIVE',
        'a rejected waiting preparation preserves the newer committed annotation and encrypted action event');
}finally{if($pdo->inTransaction())$pdo->rollBack();gcr_stop_workers($workers);}

// One real capture reply, native composer deadline, send ledger and follow-up
// writer supply every history status. Only remote mail/model I/O is doubled.
$pdo->exec('CREATE TABLE IF NOT EXISTS agent_chat_archive(id BIGINT UNSIGNED PRIMARY KEY,user_agent_id BIGINT NULL,created_at DATETIME,
    INDEX idx_agent_archive_agent_created_v410(user_agent_id,created_at));
    CREATE TABLE IF NOT EXISTS agent_memory_items(id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,user_id INT UNSIGNED,user_agent_id BIGINT NULL,
    memory_type VARCHAR(40),subject VARCHAR(190),memory_text TEXT,memory_hash VARCHAR(64),memory_scope_version INT DEFAULT 410,
    source_archive_id BIGINT NULL,confidence DOUBLE,occurrence_count INT,first_seen_at DATETIME,last_seen_at DATETIME,is_active INT,metadata_json TEXT,
    UNIQUE(user_id,memory_hash),INDEX idx_agent_memory_agent_type_v410(user_agent_id,memory_type),
    INDEX idx_agent_memory_agent_occurrence_v410(user_agent_id,occurrence_count));
    CREATE TABLE IF NOT EXISTS notifications(id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,user_id INT UNSIGNED,type VARCHAR(50),title VARCHAR(190),
    body VARCHAR(500),target_url VARCHAR(500),source_type VARCHAR(80),source_id BIGINT UNSIGNED,created_at DATETIME DEFAULT CURRENT_TIMESTAMP)');
agent_email_followthrough_install_v1($pdo);
$gcfPolicy=['enabled'=>true,'owner_user_id'=>1,'agent_id'=>7,'conversation_id'=>11,'revision'=>bin2hex(random_bytes(16)),
    'screen_enabled'=>false,'knowledge_scope'=>['mode'=>'off','folder_id'=>0],'allow_auto_drafts'=>false];
$gcfPolicyId=vp3_initiative_in_scope_v1(pec_user_v1(),7,static fn()=>agent_brain_v122_upsert_system_memory(pec_user_v1(),
    'initiative_policy','owner-opt-in','Prepare private email follow-ups in this exact Chat.',$gcfPolicy));
gcr_check($gcfPolicyId>0,'capture follow-through uses the saved native Initiative policy in the same private Chat');
$gcfSeed=gcr_seed('capture_followthrough_history',['text'=>'Visible product label and requested delivery date.','note'=>'Original note before the saved update.']);
$gcfReading=gmail_email_capture_analyze_v1($pdo,pec_user_v1(),$GLOBALS['gcrPrincipal'],11,$gcfSeed['source'],
    ['request_id'=>bin2hex(random_bytes(16)),'mode'=>'photo','text'=>$gcfSeed['text'],'image'=>$jpeg,'timezone'=>'UTC'],gcr_current(),'gcr_http',
    static function($json,$service,$control,$images):array{
        $control['before_gmail_capture_dispatch']();return ['ok'=>true,'answer'=>json_encode(['coverage'=>'partial','summary'=>'Saved image interpretation for this selection.',
            'extracted_text'=>'Product V3; delivery date partly obscured.','product_query'=>'','dates'=>[]],JSON_THROW_ON_ERROR)];
    });
$gcfSeed['note']='Current owner annotation from the canonical capture. <img src=x onerror=untrusted()>.';
$gcfBound=gmail_email_capture_chat_prepare_v1($pdo,pec_user_v1(),$GLOBALS['gcrPrincipal'],11,$gcfSeed['source'],
    ['request_id'=>bin2hex(random_bytes(16)),'capture_id'=>$gcfSeed['id'],'reading_id'=>$gcfReading['id'],'text'=>$gcfSeed['text'],'note'=>$gcfSeed['note'],'anchor'=>null],gcr_current(),'gcr_http');
$gcfSeed['revision']=$gcfBound['card']['source_revision'];$gcfPrepared=gcr_prepare(gcr_input($gcfSeed))['draft'];
$gcfWritten=gcf_act(['action'=>'advance_write','draft_id'=>$gcfPrepared['id']],'gcr_model');
$gcfDeadline=['enabled'=>true,'deadline_at'=>gmdate('Y-m-d\TH:i:s\Z',time()+3600),'time_zone'=>'UTC','prepare_if_overdue'=>true,'priority'=>'high'];
$gcfWritten=gcf_act(['action'=>'compose_save','draft_id'=>$gcfWritten['id'],'review_token'=>$gcfWritten['review_token'],'to'=>$gcfWritten['to'],
    'subject'=>$gcfWritten['subject'],'body'=>'The exact owner-reviewed capture reply.','attachment_ids'=>[],'followthrough'=>$gcfDeadline]);
$gcfSent=gcf_act(['action'=>'confirm','draft_id'=>$gcfWritten['id'],'review_token'=>$gcfWritten['watch_review_token'],'confirmed'=>true,'watch_replies'=>true]);
gcr_check($gcfSent['status']==='sent','native Gmail confirms the capture reply was sent');
gcr_check($gcfSent['watch_registered']===true,'the confirmed capture reply registers its exact native reply watch');
gcr_check(is_array($gcfSent['followthrough_record'])&&($gcfSent['followthrough_record']['prepare_if_overdue']??null)===true
    &&preg_match('/\A[a-f0-9]{32}\z/D',$gcfSent['followthrough_record']['followthrough_ref']??'')===1,
    'the confirmed capture reply exposes its registered native response deadline with preparation enabled');
$gcfStored=gcr_row($gcfSent['id']);
$gcfReceipt=$pdo->prepare('SELECT status,provider_message_id,provider_thread_id FROM agent_connection_sends_v1 WHERE owner_user_id=? AND connection_id=? AND authorization_key=? AND operation_key=?');
$gcfReceipt->execute([$gcfStored['owner_user_id'],$gcfStored['connection_id'],$gcfStored['authorization_key'],agent_connection_email_chat_operation_key_v1($gcfSent['id'])]);
$gcfReceipt=$gcfReceipt->fetch(PDO::FETCH_ASSOC);
gcr_check($gcfStored['status']==='sent'&&(int)$gcfStored['watch_registered']===1&&$gcfStored['sent_message_id']===$gcfSent['message_id']
    &&($gcfReceipt['status']??null)==='sent'&&$gcfReceipt['provider_message_id']===$gcfSent['message_id']
    &&$gcfReceipt['provider_thread_id']===$gcfSeed['raw']['threadId'],
    'the stored native draft and immutable Gmail receipt agree with the public confirmed send');
$gcfNative=$gcfSent['followthrough_record'];$gcfRef=$gcfNative['followthrough_ref'];$gcfCardMessage=$gcfBound['card']['chat_message_id']?:$gcfPrepared['gmail_capture_reply_v1']['chat_message_id'];
$gcfRead=gcf_history_read($gcfSeed['id'],'Waiting reply');$gcfAction=gcf_reply_action($gcfRead['card']);
gcr_check($gcfAction['draft_id']===$gcfSent['id']&&$gcfAction['status']==='sent'&&$gcfAction['followthrough']['available']===true
    &&$gcfAction['followthrough']['item']===$gcfNative&&$gcfNative['outcome']==='waiting'&&$gcfNative['check']['state']==='never_checked'
    &&$gcfRead['card']['chat_message_id']===$gcfCardMessage,
    'the original source card links only its exact sent reply and native waiting follow-through');
parse_str((string)parse_url($gcfAction['followthrough']['href'],PHP_URL_QUERY),$gcfLink);
gcr_check(($gcfLink['agent']??null)==='7'&&($gcfLink['conversation_id']??null)==='11'&&($gcfLink['gmail_followthrough']??null)===$gcfRef,
    'follow-through fallback navigation names the exact private Agent, Chat and native record');
gcr_check($gcfRead['history']['annotation']['note']===$gcfSeed['note']&&str_contains($gcfRead['history']['detail'],'Current owner annotation')
    &&$gcfRead['card']['summary']==='Saved image interpretation for this selection.'&&$gcfRead['card']['extracted_text']==='Product V3; delivery date partly obscured.'
    &&$gcfRead['card']['coverage']==='partial'&&$gcfRead['card']['source_revision']===$gcfSeed['revision'],
    'saved Annotation history shows the current owner note and linked saved OCR, coverage and action outcomes');
$gcfNoTracking=gcf_history_read($seed['id'],'Untracked sent reply',false);
gcr_check(gcf_reply_action($gcfNoTracking['card'])['followthrough']===null,'an unrelated sent capture without a response deadline cannot inherit another reply’s follow-through');

// Simulate elapsed time by moving fixture timestamps only. Outcomes and proof
// states below are produced by the actual native check/observe/update services.
$gcfRow=gcf_followthrough_row($gcfRef);$gcfWatch=gcf_watch($gcfRow);$gcfSentId=$gcfWatch['sent_message_id'];$gcfPast=time()-300;
$pdo->prepare('UPDATE agent_email_followthrough_v1 SET deadline_at=? WHERE id=?')->execute([gmdate('Y-m-d H:i:s',time()-60),$gcfRef]);
$pdo->prepare('UPDATE agent_connection_sends_v1 SET sent_at=? WHERE owner_user_id=1 AND operation_key=?')->execute([$gcfPast,$gcfRow['operation_key']]);
$gcfRaw=$GLOBALS['pecMessages'][$gcfSentId];$gcfRaw['internalDate']=(string)($gcfPast*1000);$GLOBALS['pecMessages'][$gcfSentId]=$GLOBALS['gcrSent'][$gcfSentId]=$gcfRaw;
$gcfOriginal=$gcfSeed['raw'];$gcfOriginal['internalDate']=(string)(($gcfPast-120)*1000);
$GLOBALS['pecThreads'][$gcfRaw['threadId']]=[$gcfOriginal,$gcfRaw];
$gcfChecked=agent_email_followthrough_check_v1($pdo,pec_user_v1(),$GLOBALS['gcrPrincipal'],11,
    ['followthrough_ref'=>$gcfRef,'expected_revision'=>$gcfNative['revision']],$GLOBALS['gcrKey'],'gcf_http');
$gcfRead=gcf_history_read($gcfSeed['id'],'Overdue reply');
gcr_check(gcf_reply_action($gcfRead['card'])['followthrough']['item']===$gcfChecked&&$gcfChecked['outcome']==='overdue'
    &&$gcfChecked['check']['state']==='verified'&&$gcfChecked['check']['result']==='no_reply',
    'overdue appears only after the native exact sent-thread check verifies no reply');
$GLOBALS['gcfMailUnavailable']=true;
try{gcr_reject(static fn()=>agent_email_followthrough_check_v1($pdo,pec_user_v1(),$GLOBALS['gcrPrincipal'],11,
    ['followthrough_ref'=>$gcfRef,'expected_revision'=>$gcfChecked['revision']],$GLOBALS['gcrKey'],'gcf_http'),
    'a failed explicit provider check retains an honest unavailable check',[502,503]);}finally{$GLOBALS['gcfMailUnavailable']=false;}
$gcfRead=gcf_history_read($gcfSeed['id'],'Uncertain reply check');$gcfUncertain=gcf_reply_action($gcfRead['card'])['followthrough']['item'];
gcr_check($gcfUncertain['check']['state']==='unavailable'&&$gcfUncertain['check']['result']===null,
    'history preserves needs-checking evidence instead of inventing a reply or rechecking Gmail on read');
$gcfChecked=agent_email_followthrough_check_v1($pdo,pec_user_v1(),$GLOBALS['gcrPrincipal'],11,
    ['followthrough_ref'=>$gcfRef,'expected_revision'=>$gcfChecked['revision']],$GLOBALS['gcrKey'],'gcf_http');
$gcfPaused=agent_email_followthrough_update_v1($pdo,pec_user_v1(),$GLOBALS['gcrPrincipal'],11,
    ['followthrough_ref'=>$gcfRef,'expected_revision'=>$gcfChecked['revision'],'operation'=>'pause'],$GLOBALS['gcrKey']);
$gcfRead=gcf_history_read($gcfSeed['id'],'Paused reply watch');
gcr_check(gcf_reply_action($gcfRead['card'])['followthrough']['item']===$gcfPaused&&$gcfPaused['paused']===true,
    'the source card and saved history expose the actual paused native watch');
$gcfResumed=agent_email_followthrough_update_v1($pdo,pec_user_v1(),$GLOBALS['gcrPrincipal'],11,
    ['followthrough_ref'=>$gcfRef,'expected_revision'=>$gcfPaused['revision'],'operation'=>'resume'],$GLOBALS['gcrKey']);
$gcfResumed=agent_email_followthrough_check_v1($pdo,pec_user_v1(),$GLOBALS['gcrPrincipal'],11,
    ['followthrough_ref'=>$gcfRef,'expected_revision'=>$gcfResumed['revision']],$GLOBALS['gcrKey'],'gcf_http');
$gcfRow=gcf_followthrough_row($gcfRef);$gcfWatch=gcf_watch($gcfRow);$gcfClaim=bin2hex(random_bytes(16));
$pdo->prepare("UPDATE agent_connection_email_followups_v1 SET claim_key=?,next_check_at=? WHERE owner_user_id=1 AND operation_key=?")
    ->execute([$gcfClaim,gmdate('Y-m-d H:i:s',time()+120),$gcfWatch['operation_key']]);
$gcfWatch=gcf_watch($gcfRow);$GLOBALS['gcfModelCalls']=0;
$gcfInfer=static function(string $prompt,string $protocol,callable $before,array $job,bool $transient):string{
    gcr_check(!db()->inTransaction()&&$protocol==='vp3.initiative-draft.v1'&&$job['conversation_id']===11&&$transient,
        'the follow-through draft uses the real native writer and physical inference boundary outside row locks');
    $before();$GLOBALS['gcfModelCalls']++;return '{"draft":"Following up on the delivery request. Could you confirm the date?"}';
};
agent_email_followthrough_prepare_v1($pdo,$gcfRow,$gcfWatch,[],$gcfClaim,'gcf_http',$gcfInfer);
$gcfRead=gcf_history_read($gcfSeed['id'],'Prepared follow-up');$gcfReady=gcf_reply_action($gcfRead['card'])['followthrough']['item'];
gcr_check($GLOBALS['gcfModelCalls']===1&&$gcfReady['preparation']['state']==='ready'
    &&$gcfReady['draft_target']===['agent_id'=>7,'conversation_id'=>11,'draft_id'=>agent_email_followthrough_draft_id_v1($gcfRow)],
    'the source card exposes the exact follow-up draft produced once by the native writer');
agent_email_followthrough_prepare_v1($pdo,gcf_followthrough_row($gcfRef),gcf_watch(gcf_followthrough_row($gcfRef)),[],$gcfClaim,'gcf_http',$gcfInfer);
gcr_check($GLOBALS['gcfModelCalls']===1,'reopening saved follow-through cannot schedule a duplicate draft inference');
$gcfReply=pec_message_v1('capture_followthrough_inbound',$gcfRaw['threadId'],time()-5,'proposal-desk@example.test',['INBOX'],'Re: Capture request');
$gcfParent=agent_connection_gmail_message_v1($gcfRaw)['rfc_message_id'];
$gcfReply['payload']['headers'][]=['name'=>'In-Reply-To','value'=>$gcfParent];
$gcfReply['payload']['headers'][]=['name'=>'References','value'=>$gcfParent];
$gcfReply['payload']['headers'][]=['name'=>'Authentication-Results','value'=>'mx.google.com; dmarc=pass'];
$gcfReply['payload']['body']['data']=rtrim(strtr(base64_encode('EXACT_CAPTURE_FOLLOWTHROUGH_REPLY_BODY'),'+/','-_'),'=');
$GLOBALS['pecMessages'][$gcfReply['id']]=$gcfReply;$GLOBALS['pecThreads'][$gcfRaw['threadId']][]=$gcfReply;
agent_connection_email_followup_reschedule_v1($pdo,$gcfWatch,$gcfClaim,0);
$gcfReplied=agent_email_followthrough_check_v1($pdo,pec_user_v1(),$GLOBALS['gcrPrincipal'],11,
    ['followthrough_ref'=>$gcfRef,'expected_revision'=>$gcfReady['revision']],$GLOBALS['gcrKey'],'gcf_http');
$gcfRead=gcf_history_read($gcfSeed['id'],'Received reply');$gcfShown=gcf_reply_action($gcfRead['card'])['followthrough']['item'];
gcr_check($gcfShown===array_replace($gcfReplied,['draft_target'=>null])&&$gcfShown['outcome']==='replied'&&$gcfShown['check']['result']==='reply'
    &&$gcfShown['reply_target']['conversation_id']===14&&$gcfShown['reply_target']['agent_id']===0&&$gcfShown['reply_target']['message_id']>0,
    'the exact reply from Chat 11 is linked to its saved receipt in Main Feed 14');
gcr_reject(static fn()=>agent_connection_email_followup_message_v1($pdo,1,7,11,$gcfShown['reply_target']['message_id']),
    'the originating Chat cannot open a Main Feed reply in place',[404]);
$gcfOpened=agent_connection_email_followup_open_v1($pdo,1,0,14,$gcfShown['reply_target']['message_id'],'gcf_http');
gcr_check(agent_connection_email_followup_message_v1($pdo,1,0,14,$gcfShown['reply_target']['message_id'])['message_id']===$gcfReply['id']
    &&$gcfOpened['body']==='EXACT_CAPTURE_FOLLOWTHROUGH_REPLY_BODY','native reply navigation reopens the exact delivered provider message');
$gcfResolved=agent_email_followthrough_update_v1($pdo,pec_user_v1(),$GLOBALS['gcrPrincipal'],11,
    ['followthrough_ref'=>$gcfRef,'expected_revision'=>$gcfShown['revision'],'operation'=>'resolve'],$GLOBALS['gcrKey']);
$gcfRead=gcf_history_read($gcfSeed['id'],'Resolved follow-through');
gcr_check(gcf_reply_action($gcfRead['card'])['followthrough']['item']===array_replace($gcfResolved,['draft_target'=>null])&&$gcfResolved['outcome']==='resolved',
    'resolved remains a real native outcome attached to the same captured source');

$pdo->exec('UPDATE agent_connections_v1 SET followups_enabled=0 WHERE id=7');
$gcfRead=gcf_history_read($gcfSeed['id'],'Revoked follow-up permission');$gcfHidden=gcf_reply_action($gcfRead['card']);
gcr_check($gcfRead['card']['available']===true&&$gcfRead['card']['note']===$gcfSeed['note']&&$gcfHidden['available']===true
    &&$gcfHidden['followthrough']===['available'=>false],
    'revoking follow-up access hides its status and targets independently of the still-authorized capture');
$pdo->exec('UPDATE agent_connections_v1 SET followups_enabled=1,send_enabled=0 WHERE id=7');
$gcfRead=gcf_history_read($gcfSeed['id'],'Revoked send permission');
gcr_check(gcf_reply_action($gcfRead['card'])['followthrough']['available']===true,
    'read-only confirmed follow-through does not require permission to send another email');
$pdo->exec('UPDATE agent_connections_v1 SET send_enabled=1,read_enabled=0 WHERE id=7');
$gcfBefore=gcf_database_hash();$gcfScope=['user'=>pec_user_v1(),'agent_id'=>7,'conversation_id'=>11];
gcr_reject(static fn()=>gcf_card($gcfSeed['id']),'revoked Gmail read authority removes the capture and its follow-through',[403]);
gcr_check(vp3_annotation_exact_v1($pdo,$gcfScope,'email:'.$gcfSeed['id'])===null&&$gcfBefore===gcf_database_hash(),
    'saved Annotation history cannot expose a revoked Gmail source or mutate records while filtering it');
$pdo->exec('UPDATE agent_connections_v1 SET read_enabled=1 WHERE id=7');
foreach([['agent_id'=>7,'conversation_id'=>12],['agent_id'=>8,'conversation_id'=>13]] as $gcfOther){
    gcr_check(vp3_annotation_exact_v1($pdo,['user'=>pec_user_v1()]+$gcfOther,'email:'.$gcfSeed['id'])===null,
        'saved Annotation references cannot fall back into another Agent or private Chat');
}
$gcfOriginalOrigin=gcf_followthrough_row($gcfRef)['origin_draft_id'];
$pdo->prepare('UPDATE agent_email_followthrough_v1 SET origin_draft_id=? WHERE id=?')->execute([$draft['id'],$gcfRef]);
try{
    $gcfWrong=gcf_history_read($gcfSeed['id'],'Mismatched original draft');
    gcr_check(in_array(gcf_reply_action($gcfWrong['card'])['followthrough'],[null,['available'=>false]],true),
        'a follow-through row cannot be attached through a mismatched original native reply identity');
}finally{$pdo->prepare('UPDATE agent_email_followthrough_v1 SET origin_draft_id=? WHERE id=?')->execute([$gcfOriginalOrigin,$gcfRef]);}

$gcfMarker=$pdo->prepare('SELECT context_json FROM chat_messages WHERE id=? AND conversation_id=11 AND user_id=1');$gcfMarker->execute([$gcfCardMessage]);$gcfMarkerContext=$gcfMarker->fetchColumn();
$pdo->prepare("UPDATE chat_messages SET context_json='{}' WHERE id=?")->execute([$gcfCardMessage]);
try{
    $gcfLostCard=gcf_history_read($gcfSeed['id'],'Missing canonical Chat provenance');$gcfLostAction=gcf_reply_action($gcfLostCard['card']);
    gcr_check($gcfLostCard['card']['chat_message_id']===0&&$gcfLostAction['available']===false&&($gcfLostAction['followthrough']??null)===null,
        'a missing exact Chat-card provenance disables navigation and reply results without creating another Chat row');
}finally{$pdo->prepare('UPDATE chat_messages SET context_json=? WHERE id=?')->execute([$gcfMarkerContext,$gcfCardMessage]);}

// Interrupted saved attempts remain historical reads even after their leases
// expire. The Annotation workspace must not run the mutating expiry helper.
$gcfHistorical=[];
foreach(['dispatched','failed'] as $gcfState){
    $id=bin2hex(random_bytes(16));$gcfHistorical[$gcfState]=$id;
    $pdo->prepare('INSERT INTO agent_gmail_captures_v1(id,owner_user_id,agent_id,conversation_id,request_key,source_hash,input_hash,state,reason,capture_enc,result_enc,answer_enc,lease_epoch,created_epoch,updated_epoch)
        SELECT ?,owner_user_id,agent_id,conversation_id,?,source_hash,input_hash,?,?,capture_enc,NULL,?,?,?,? FROM agent_gmail_captures_v1 WHERE id=?')
        ->execute([$id,bin2hex(random_bytes(16)),$gcfState,$gcfState==='failed'?'interrupted':null,
            $gcfState==='failed'?ai_encrypt_secret('RETAINED_CAPTURE_FAILURE_RESPONSE'):null,time()-600,(int)(microtime(true)*1000000),time()-600,$gcfReading['id']]);
}
$gcfBefore=gcf_database_hash();$gcfBeforeTransport=$GLOBALS['gcrTransportCalls'];$pdo->exec('START TRANSACTION READ ONLY');
try{
    $gcfHistoricalItems=[];foreach($gcfHistorical as $state=>$id)$gcfHistoricalItems[$state]=vp3_annotation_exact_v1($pdo,$gcfScope,'email:'.$id);
    vp3_annotation_page_v1($pdo,$gcfScope);$pdo->commit();
}catch(Throwable $error){if($pdo->inTransaction())$pdo->rollBack();throw $error;}
gcr_check($gcfBefore===gcf_database_hash()&&$GLOBALS['gcrTransportCalls']===$gcfBeforeTransport
    &&$gcfHistoricalItems['dispatched']['annotation']['state']==='dispatched'&&$gcfHistoricalItems['failed']['annotation']['state']==='failed'
    &&$gcfHistoricalItems['failed']['annotation']['received_answer']==='RETAINED_CAPTURE_FAILURE_RESPONSE'
    &&!isset($gcfHistoricalItems['dispatched']['annotation']['gmail_capture_card_v1'])
    &&!isset($gcfHistoricalItems['failed']['annotation']['gmail_capture_card_v1']),
    'expired pending and failed Annotation history retain their original state and received response without writes, Gmail or invented current cards');

gcr_install_policy();
$managedPolicy=vp3_specialist_runtime_access_v1($pdo,pec_user_v1(),'gmail');
gcr_check($managedPolicy['ready']===true&&$managedPolicy['management_mode']==='managed'&&$managedPolicy['allowed']===true,
    'the installed managed native policy permits explicitly requested email drafting');
$policyQueued=gcr_seed('capture_reply_policy_queued');$policyDraft=gcr_prepare(gcr_input($policyQueued))['draft'];
gcr_policy(false);$beforeModels=$GLOBALS['gcrModelCalls'];
$managedPolicy=vp3_specialist_runtime_access_v1($pdo,pec_user_v1(),'gmail');
gcr_check($managedPolicy['ready']===true&&$managedPolicy['management_mode']==='managed'&&$managedPolicy['allowed']===false,
    'disabling the Email specialist changes the real managed native policy to denied');
$policyBlocked=gcr_act(['action'=>'advance_write','draft_id'=>$policyDraft['id']],'gcr_model');
gcr_check($policyBlocked['status']==='write_failed'&&$GLOBALS['gcrModelCalls']===$beforeModels,
    'disabling the Email specialist after preparation stops the queued native worker before a model call');
$manualSeed=gcr_seed('capture_reply_manual');$manual=gcr_prepare(gcr_input($manualSeed))['draft'];
gcr_check($manual['status']==='prepared'&&$manual['body']===''&&$manual['can_edit']&&!$manual['can_send']&&$GLOBALS['gcrModelCalls']===$beforeModels,
    'disabled drafting offers one editable native blank reply with exact recipient and thread, without AI');
$manualAgain=gcr_prepare(gcr_input($manualSeed));
gcr_check($manualAgain['draft']['id']===$manual['id']&&$GLOBALS['gcrModelCalls']===$beforeModels,
    'manual fallback recovery reuses the same native draft while the Email specialist remains off');
$manual=gcr_save($manual,'I wrote this reply myself. December 12 is confirmed.');$beforePosts=$GLOBALS['gcrSendPosts'];
$manualSent=gcr_act(['action'=>'confirm','draft_id'=>$manual['id'],'review_token'=>$manual['review_token'],'confirmed'=>true,'watch_replies'=>false]);
gcr_check($manualSent['status']==='sent'&&$GLOBALS['gcrSendPosts']===$beforePosts+1&&$GLOBALS['gcrModelCalls']===$beforeModels,
    'an explicitly reviewed manual fallback sends through the native composer without AI authority');
gcr_policy(true);gcr_act(['action'=>'advance_write','draft_id'=>$policyDraft['id']],'gcr_model');
gcr_check($GLOBALS['gcrModelCalls']===$beforeModels,'re-enabling a specialist does not silently revive a previously fenced paid attempt');

$surfaceSeed=gcr_seed('capture_reply_private_surface');$surfaceDraft=gcr_prepare(gcr_input($surfaceSeed))['draft'];$surfaceRow=gcr_row($surfaceDraft['id']);
foreach(['VP3_PHONE_AGENT_NATIVE_EXECUTION_CONTEXT_V1'=>['kind'=>'email','context'=>[]],
    'VP3_PARTICIPANT_RESOURCE_SCOPE_V1'=>['owner_user_id'=>1,'participant_id'=>41,'agent_id'=>7,'conversation_id'=>11]] as $global=>$context){
    $GLOBALS[$global]=$context;
    try{
        gcr_reject(static fn()=>gmail_email_capture_reply_current_v1($pdo,$surfaceRow,agent_connection_email_chat_payload_v1($surfaceRow)),
            $global.' cannot reuse the native owner capture-binding guard',[403]);
        $surfacePublic=agent_connection_email_chat_public_draft_v1($surfaceRow,$GLOBALS['gcrKey'],time());
        gcr_check(empty($surfacePublic['body'])&&empty($surfacePublic['to'])&&empty($surfacePublic['review_token'])&&empty($surfacePublic['gmail_capture_reply_v1'])&&empty($surfacePublic['can_send']),
            $global.' receives no private capture reply content or send token through the native projection');
        gcr_reject(static fn()=>gcr_act(['action'=>'advance_write','draft_id'=>$surfaceDraft['id']],'gcr_model'),
            $global.' cannot start the private capture reply through the native worker action');
        gcr_reject(static fn()=>gcr_act(['action'=>'discard','draft_id'=>$surfaceDraft['id']]),
            $global.' cannot discard a private capture reply through native composer actions');
    }finally{unset($GLOBALS[$global]);}
}

echo 'GMAIL_EMAIL_CAPTURE_REPLY=PASS ('.$GLOBALS['gcrChecks'].' assertions, native MySQL)'.PHP_EOL;
