<?php
declare(strict_types=1);

require_once __DIR__.'/agent-customization-v1.php';

// An approved preference is an enumerated presentation or ranking choice.
// No owner text, credentials, tool arguments or capability grants can be stored.
const VP3_PREF_FIELDS_V1=[
    'length'=>['Answer length','short'=>'Short answers','detail'=>'More detail'],
    'language'=>['Terminology','plain'=>'Plain language','technical'=>'Technical terms'],
    'support'=>['Supporting detail','proof'=>'Show evidence','example'=>'Give an example','next'=>'Give a next step'],
    'questions'=>['When to ask','batch'=>'Group questions','single'=>'One question at a time'],
    'priority'=>['Project priority','quality'=>'First-pass quality','accuracy'=>'Accuracy','speed'=>'Speed',
        'cost'=>'Lower recorded cost','interruptions'=>'Fewer interruptions'],
    'frequency'=>['Improvement reports','weekly'=>'At most weekly','manual'=>'Only when I open Improvements']
];
const VP3_PREF_CUES_V1=[
    'short'=>'Lead with the answer and use at most three short supporting points unless accuracy needs more.',
    'detail'=>'Include the reasoning, tradeoffs and practical verification steps.',
    'plain'=>'Use plain language and explain unfamiliar terms on first use.',
    'technical'=>'Use precise domain terminology and keep relevant units and identifiers.',
    'proof'=>'Identify the evidence, distinguish assumptions and state important uncertainties.',
    'example'=>'Include a short worked example, clearly identified as an example.',
    'next'=>'Finish with one concrete next step the owner can review.',
    'batch'=>'Group nonurgent questions at a natural stopping point. Ask immediately for required approval or safety information.',
    'single'=>'Ask only the most important outstanding question first. Keep every required approval and safety check.'
];
const VP3_PREF_SOURCES_V1=['correction'=>'Chat corrections','rating'=>'Reply ratings','request'=>'Explicit requests',
    'project'=>'Project outcomes','phone'=>'Saved phone priorities','review'=>'Dismissed suggestions'];
const VP3_PREF_EVENTS_V1=['approved','changed','dismissed','restored','removed','rollback','renewed'];

function vp3_pref_need_v1(bool $ok,int $code=409):void
{
    if(!$ok)throw new RuntimeException('Reopen your private preferences and review the current choices.',$code);
}

function vp3_pref_hash_v1(array $a):string
{
    return hash('sha256',json_encode($a,JSON_THROW_ON_ERROR));
}

function vp3_pref_empty_v1(string $scope):array
{
    return ['version'=>1,'scope'=>$scope,'paused'=>false,'after'=>0,'fences'=>[],'omit'=>[],'rules'=>[],'previous'=>[],
        'dismissed'=>[],'history'=>[]];
}

function vp3_pref_choice_v1(mixed $field,mixed $value):bool
{
    return is_string($field)&&is_string($value)&&!is_numeric($value)&&isset(VP3_PREF_FIELDS_V1[$field][$value]);
}

function vp3_pref_valid_v1(array $b):bool
{
    $hash=static fn($s)=>is_string($s)&&preg_match('/\A[a-f0-9]{64}\z/',$s);
    $uint=static fn($n)=>is_int($n)&&$n>=0;
    if(array_keys($b)!==array_keys(vp3_pref_empty_v1(''))||$b['version']!==1||!$hash($b['scope'])
        ||!is_bool($b['paused'])||!$uint($b['after']))return false;
    foreach(['rules','previous','dismissed','omit','history','fences'] as $k)if(!is_array($b[$k]))return false;
    if(count($b['history'])>24||!array_is_list($b['history']))return false;
    foreach($b['history'] as $e){
        if(!is_array($e)||array_keys($e)!==['field','value','event','at']||!vp3_pref_choice_v1($e['field'],$e['value'])
            ||!in_array($e['event'],VP3_PREF_EVENTS_V1,true)||!$uint($e['at']))return false;
    }
    foreach($b['fences'] as $k=>$floor)if(!isset(VP3_PREF_FIELDS_V1[$k])||!$uint($floor))return false;
    foreach($b['omit'] as $k=>$ids){
        if(!isset(VP3_PREF_FIELDS_V1[$k])||!is_array($ids)||!array_is_list($ids)||count($ids)>160)return false;
        foreach($ids as $ref)if(!$hash($ref))return false;
    }
    foreach($b['dismissed'] as $k=>$mark)if(!isset(VP3_PREF_FIELDS_V1[$k])||!$hash($mark))return false;
    foreach(['rules','previous'] as $list)foreach($b[$list] as $k=>$r){
        if(!is_array($r)||array_keys($r)!==['value','run','since','until','origin','votes']
            ||!vp3_pref_choice_v1($k,$r['value'])||!$hash($r['run'])||!$uint($r['since'])||!$uint($r['until'])
            ||$r['until']!==$r['since']+90*86400||!in_array($r['origin'],['owner','suggestion'],true)
            ||!is_array($r['votes'])||count($r['votes'])>8||!array_is_list($r['votes']))return false;
        foreach($r['votes'] as $v)if(!is_array($v)||array_keys($v)!==[0,1]||!$hash($v[0])||!is_bool($v[1]))return false;
        if(count(array_unique(array_column($r['votes'],0)))!==count($r['votes']))return false;
    }
    return strlen(json_encode($b,JSON_THROW_ON_ERROR))<60000;
}

function vp3_pref_read_v1(PDO $pdo,int $uid,int $aid,string $scope,bool $lock=false):array
{
    $row=vp3_personal_setting_read_v1($pdo,$uid,$aid,'directory','personal_preferences',$lock);
    if($row['revision'])vp3_pref_need_v1(is_array($row['body'])&&vp3_pref_valid_v1($row['body']));
    if(($row['body']['scope']??null)!==$scope)$row['body']=vp3_pref_empty_v1($scope);
    return $row;
}

function vp3_pref_active_v1(array $b,int $now):array
{
    if($b['paused'])return [];
    return array_filter($b['rules'],static fn($r)=>$r['since']<=$now&&$r['until']>$now);
}

function vp3_pref_live_v1(PDO $pdo,int $uid,int $aid,int $cid,string $scope):array
{
    try{
        if(!table_exists('agent_personal_settings_v1')||!vp3_monitor_feed_v1($pdo,$uid,$aid,$cid))return [];
        return vp3_pref_active_v1(vp3_pref_read_v1($pdo,$uid,$aid,$scope)['body'],time());
    }catch(Throwable $e){
        error_log('Personal preferences unavailable ['.get_class($e).'].');return [];
    }
}

function vp3_pref_event_v1(array &$b,string $field,string $value,string $event,int $at):void
{
    array_unshift($b['history'],compact('field','value','event','at'));
    $b['history']=array_slice($b['history'],0,24);
}

function vp3_pref_restore_v1(array &$b,string $field,int $now,string $event):void
{
    $old=$b['rules'][$field];$prior=$b['previous'][$field]??null;
    unset($b['previous'][$field],$b['rules'][$field]);
    if($prior&&$prior['until']>$now){
        $prior['votes']=[];$prior['run']=bin2hex(random_bytes(32));$b['rules'][$field]=$prior;
    }
    vp3_pref_event_v1($b,$field,$old['value'],$event,$now);
}

// This runs inside a verified rating or project transaction. A changed rating
// for one item cannot count twice. Old receipts cannot affect a replacement.
function vp3_pref_vote_v1(PDO $pdo,int $uid,int $aid,string $scope,array $runs,string $receipt,?bool $positive):void
{
    if(!$runs||!$pdo->inTransaction())return;
    $row=vp3_pref_read_v1($pdo,$uid,$aid,$scope,true);$b=$row['body'];$now=time();
    $live=vp3_pref_active_v1($b,$now);
    foreach($runs as $k=>$run){
        if(!isset($live[$k])||$live[$k]['run']!==$run)continue;
        $votes=$live[$k]['votes'];
        $idx=array_search($receipt,array_column($votes,0),true);
        if($positive===null){
            if($idx!==false)array_splice($votes,$idx,1);
            $b['rules'][$k]['votes']=$votes;
            continue;
        }
        if($idx===false)array_unshift($votes,[$receipt,$positive]);
        else $votes[$idx][1]=$positive;
        $b['rules'][$k]['votes']=array_slice($votes,0,8);
        if(count($votes)>=2&&!$votes[0][1]&&!$votes[1][1])vp3_pref_restore_v1($b,$k,$now,'rollback');
    }
    if($row['body']!==$b)vp3_personal_setting_store_v1($pdo,$uid,$aid,'directory','personal_preferences',$row['revision'],$b);
}

/** Keep only opaque application receipts in the message context. */
final class VP3PreferenceTurnV1 implements JsonSerializable
{
    private bool $used=false;
    public function __construct(private array $rules){}
    public function instruction():string
    {
        $this->used=true;
        return implode(' ',array_map(static fn($r)=>VP3_PREF_CUES_V1[$r['value']],$this->rules))
            .' The current explicit request takes precedence over these defaults.';
    }
    public function jsonSerialize():?array
    {
        return $this->used?array_map(static fn($r)=>$r['run'],$this->rules):null;
    }
}

function vp3_pref_style_field_v1(string $choice):?string
{
    foreach(['length','language','support','questions'] as $k)if(vp3_pref_choice_v1($k,$choice))return $k;
    return null;
}

// Explicit presentation requests, never free-form text transformed into a cue.
function vp3_pref_explicit_v1(string $text):array
{
    $out=[];
    foreach(['short'=>'keep it short|briefly|be concise|short answer','detail'=>'in detail|more detail|step by step',
        'plain'=>'in plain language|in plain english|avoid jargon','technical'=>'use technical terms|use technical language',
        'proof'=>'show the evidence|include sources','example'=>'give me an example|show an example',
        'next'=>'give me a next step','batch'=>'group your questions|ask all questions together',
        'single'=>'one question at a time'] as $v=>$words){
        if(preg_match('/(?:^|[.:,!?]\s*)('.$words.')(?:[.,!?:]|$)/iu',trim($text)))$out[vp3_pref_style_field_v1($v)]=$v;
    }
    return $out;
}

function vp3_pref_turn_v1(PDO $pdo,int $uid,int $aid,int $cid,string $scope,string $query):?VP3PreferenceTurnV1
{
    $rules=vp3_pref_live_v1($pdo,$uid,$aid,$cid,$scope);
    $eligible=array_diff_key($rules,['priority'=>true,'frequency'=>true],vp3_pref_explicit_v1($query));
    return $eligible?new VP3PreferenceTurnV1($eligible):null;
}

function vp3_pref_rate_v1(PDO $pdo,int $uid,int $aid,int $cid,string $scope,array $entry,?string $choice):void
{
    $q=$pdo->prepare("SELECT context_json FROM chat_messages WHERE conversation_id=? AND id=? AND role='assistant' AND user_id IS NULL");
    $q->execute([$cid,$entry['reply']]);
    $m=json_decode((string)$q->fetchColumn(),true,32)['everyday_learning_v1']['preferences_v1']??[];
    if(!is_array($m)||!$m)return;
    $runs=array_intersect_key($m,array_flip(['length','language','support','questions']));
    $key=vp3_pref_style_field_v1($choice??'');
    $affected=$key?array_intersect_key($runs,[$key=>true]):$runs;
    $receipt=vp3_pref_hash_v1(['reply',$entry['question']]);
    vp3_pref_vote_v1($pdo,$uid,$aid,$scope,array_diff_key($runs,$affected),$receipt,null);
    vp3_pref_vote_v1($pdo,$uid,$aid,$scope,$affected,$receipt,$choice===null?null:$choice==='helpful');
}

function vp3_pref_report_due_v1(array $rules,int $last,int $now):bool
{
    return match($rules['frequency']['value']??'daily'){
        'manual'=>false,'weekly'=>$last<=$now-7*86400,default=>$last<=$now-86400
    };
}
