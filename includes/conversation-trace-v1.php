<?php
declare(strict_types=1);

/**
 * Request-local spans for a single authorized Chat send. No persistence.
 * Only project this data at the final HTTP boundary, after replay/storage.
 */
final class Vp3ConversationTraceV1
{
    private const LIMIT=48;
    private int $origin;
    private array $events=[];
    private array $active=[];
    private bool $token=false;
    private bool $overflow=false;
    private const STAGES=['request','session','history','calendar','planner','context','memory','knowledge',
        'route','execution','specialist','answer','provider','token','persist','done','error'];
    private const REASONS=['plain_chat','invalid_plan','provider_unavailable','provider_timeout','provider_failed',
        'incomplete_response','empty_response','rate_limited','authentication','authorization','usage_limit',
        'homeserver_unavailable','homeserver_not_paired','homeserver_offline','relay_unreachable','timeout',
        'local_retrieval','request_failed','access_changed','session_changed','invalid_request','unavailable',
        'storage','replayed','tool_failed','tool_blocked','clarification_required','interrupted','truncated','no_access','tool_receipt'];
    public static function start():void
    {
        if(($_SERVER['HTTP_X_VP3_CONVERSATION_TRACE']??null)!=='1')return;
        $GLOBALS['vp3_conversation_trace_v1']=new self();
    }

    private function __construct()
    {
        $elapsed=max(0,min(3600,microtime(true)-(float)($_SERVER['REQUEST_TIME_FLOAT']??microtime(true))));
        $this->origin=hrtime(true)-(int)round($elapsed*1e9);
        $this->events[]=['stage'=>'server.request','at_ms'=>0,'status'=>'started'];
        if(class_exists('Vp3CloudProcessV1',false)&&method_exists('Vp3CloudProcessV1','sessionReadyMs')){
            $session=Vp3CloudProcessV1::sessionReadyMs();
            if($session!==null)$this->events[]=['stage'=>'server.session','at_ms'=>0,'duration_ms'=>min($this->ms(),$session),'status'=>'ok'];
        }
    }

    private function ms():int{return max(0,min(3600000,(int)round((hrtime(true)-$this->origin)/1e6)));}

    private function labels(array $meta):array
    {
        $safe=[];
        foreach([
            'provider'=>['openai','anthropic','homeserver','local','ollama','vp3_cloud','user_provider'],
            'route'=>['vp3_cloud','vp3_tool','homeserver_local','user_provider','vp3_retrieval','homeserver','cloud','tool'],
            'reason'=>self::REASONS
        ] as $key=>$allowed)if(in_array($meta[$key]??null,$allowed,true))$safe[$key]=$meta[$key];
        $model=$meta['model']??null;
        // Favour withholding a custom deployment name over exposing a URL, key or local path.
        if(is_string($model)&&strlen($model)<=64&&preg_match(
            '/\A(?:(?:chat)?gpt-\d+(?:\.\d+)?o?|o[1-9]|claude(?:-(?:opus|sonnet|haiku))?-\d+(?:[.-]\d+)?|'
            .'(?:llama|mistral|gemma|qwen|deepseek|phi)[-0-9.]*)(?:-(?:nano|mini|pro|turbo|latest|preview|chat|'
            .'luna|terra|sol|opus|sonnet|haiku|instruct|\d{4}-\d{2}-\d{2}|\d{8}))*(:[0-9.]+b)?\z/iD',$model
        ))$safe['model']=$model;
        if(in_array($meta['attempt']??null,[1,2],true))$safe['attempt']=$meta['attempt'];
        return $safe;
    }

    public function begin(string $stage,array $meta=[]):void
    {
        if(!in_array($stage,self::STAGES,true))return;
        if(count($this->events)>=self::LIMIT-2){$this->overflow=true;return;}
        $this->active[$stage][]=count($this->events);
        $this->events[]=['stage'=>'server.'.$stage,'at_ms'=>$this->ms(),'status'=>'started']+$this->labels($meta);
    }

    public function end(string $stage,string $status='ok',array $meta=[]):void
    {
        if(empty($this->active[$stage]))return;
        $index=array_pop($this->active[$stage]);
        $event=&$this->events[$index];
        $event['duration_ms']=max(0,$this->ms()-$event['at_ms']);
        $event['status']=in_array($status,['ok','skipped','error','fallback'],true)?$status:'error';
        $event+=$this->labels($meta);
    }

    public function skip(string $stage,string $reason):void
    {
        $this->begin($stage);
        $this->end($stage,'skipped',['reason'=>$reason]);
    }

    public function firstToken():void
    {
        if($this->token||empty($this->active['provider']))return;
        $this->token=true;
        $this->begin('token');
        $this->end('token');
    }

    public function providerEnd(mixed $result):void
    {
        $result=is_array($result)?$result:[];
        $status=!empty($result['ok'])?'ok':(!empty($result['partial'])?'fallback':'error');
        $reason=match((int)($result['status']??$result['http_code']??0)){
            401=>'authentication',403=>'authorization',408,504=>'provider_timeout',429=>'rate_limited',
            default=>$status==='fallback'?'incomplete_response':'provider_failed'
        };
        $this->end('provider',$status,$status==='ok'?[]:['reason'=>$reason]);
    }

    public function goal(mixed $goal):void
    {
        if(!is_array($goal)||!function_exists('vp3_initiative_goal_specialist_v1'))return;
        try{$this->specialist(vp3_initiative_goal_specialist_v1($goal));}catch(Throwable){}
    }

    public function specialist(mixed $role,bool $fromReceipt=false,string $status='ok'):void
    {
        if(!is_string($role))return;
        if(!in_array($role,['production','tasks','planning','research','brainstorm','education','curiosity','profile',
            'media','gmail','github','coding','app-suggestions','transcripts','video','image-generator','annotation',
            'canvas','mission','connected-sites','advertising','marketing','hardware','commerce','eyes','location',
            'operator','development','ob1'],true))return;
        if(count($this->events)>=self::LIMIT-2){$this->overflow=true;return;}
        $event=['stage'=>'server.specialist','at_ms'=>$this->ms(),'specialist'=>$role,'status'=>in_array($status,['ok','skipped','error'],true)?$status:'error'];
        if($fromReceipt)$event['reason']='tool_receipt';
        $this->events[]=$event;
    }

    private function execution(array $payload):void
    {
        $execution=is_array($payload['execution']??null)?$payload['execution']:[];
        $receipt=is_array($payload['tool_receipt']??null)?$payload['tool_receipt']:[];
        $receiptReason=match($receipt['status']??null){
            'failed'=>'tool_failed','blocked'=>'tool_blocked','clarification_required'=>'clarification_required',default=>null
        };
        $receiptStatus=$receiptReason===null?'ok':($receiptReason==='tool_failed'?'error':'skipped');
        if(($receipt['contract']??null)==='vp3.tool-receipt.v1'&&is_string($receipt['capability']??null)){
            // Tool ownership is distinct from an explicitly selected participant.
            $prefix=explode('.',$receipt['capability'],2)[0];
            $role=match($prefix){
                'images'=>'image-generator','reminders','tasks'=>'tasks','calendar','scheduling','team_scheduling'=>'planning',
                'email','gmail'=>'gmail','github'=>'github','transcripts'=>'transcripts','video'=>'video',
                'music','tv','media','youtube'=>'media','profile'=>'profile','operator'=>'operator',
                'location'=>'location','research'=>'research','commerce'=>'commerce',
                'artist','topic'=>in_array($receipt['capability'],['artist.research','topic.research'],true)?'research':null,
                'photos'=>'media',default=>null
            };
            $this->specialist($role,true,$receiptStatus);
        }
        if(!$execution&&!$receipt)return;
        $reason=$execution['failure_class']??null;
        if(!$reason||$reason==='none')$reason=$execution['fallback_reason']??null;
        $this->begin('execution');
        $this->end('execution',$receiptStatus!=='ok'?$receiptStatus:(!empty($execution['fallback_used'])?'fallback':'ok'),[
            'route'=>$execution['source']??($receipt?'vp3_tool':null),
            'reason'=>$receiptReason??$reason,
            'provider'=>$execution['provider']??null,'model'=>$execution['model']??null
        ]);
    }

    /** Never copy a trace from a prior request or serialize a caught exception. */
    public function response(array $payload,?Throwable $error=null):array
    {
        $ok=!$error&&!empty($payload['ok'])&&($payload['type']??null)!=='error';
        $reason=match(true){
            $error instanceof PDOException=>'storage',
            $error instanceof Vp3ChatSessionExceptionV8=>'session_changed',
            in_array((int)($error?->getCode()??0),[401,403,419],true)=>'access_changed',
            (int)($error?->getCode()??0)===503=>'unavailable',
            $error instanceof DomainException||$error instanceof InvalidArgumentException
                ||in_array($error?->getMessage(),['Enter a message.','That message is too long.'],true)=>'invalid_request',
            default=>'request_failed'
        };
        foreach($this->active as $stage=>$open)foreach($open as $_){
            $this->end($stage,'error',['reason'=>$ok?'interrupted':$reason]);
        }
        if($ok&&empty($payload['replayed']))$this->execution($payload);
        $total=$this->ms();
        $terminal=['stage'=>$ok?'server.done':'server.error','status'=>$ok?'ok':'error','at_ms'=>$total];
        if(!$ok)$terminal['reason']=$reason;
        elseif(!empty($payload['replayed']))$terminal['reason']='replayed';
        elseif($this->overflow)$terminal['reason']='truncated';
        $this->events[]=$terminal;
        $payload['conversation_trace_v1']=['duration_ms'=>$total,'events'=>$this->events];
        unset($GLOBALS['vp3_conversation_trace_v1']);
        if(!headers_sent())header('Server-Timing: vp3_conversation;dur='.$total,false);
        return $payload;
    }
}
