<?php
declare(strict_types=1);
require_once __DIR__.'/phone-project-decisions-v1.php';

/** The cue is available only during generation. No method text is serialized.
 * Only calls that actually built the Cloud model context receive a receipt. */
final class VP3StrategyTurnV1 implements JsonSerializable
{
    private bool $used=false;
    public function __construct(private array $marker,private string $cue){}
    public function instruction():string{$this->used=true;return $this->cue;}
    public function jsonSerialize():?array{return $this->used?$this->marker:null;}
}

function vp3_strategy_marker_v1(array $t,int $i):array
{
    $arm=$i<count($t['votes'])||!$t['kept']?vp3_decision_arm_v1($t['id'],'transfer',$i):'B';
    return ['run'=>$t['id'],'index'=>$i,'arm'=>$arm];
}

function vp3_strategy_score_v1(array $t):array
{
    $wins=$losses=$ties=$streak=0;$rollback=false;
    $counts=['A'=>[0,0],'B'=>[0,0]];$watch=[0,0];
    $pair=[];
    foreach($t['votes'] as $i=>$v){
        $arm=vp3_strategy_marker_v1($t,$i)['arm'];
        $pair[$arm]=(int)$v[2];$counts[$arm][0]+=$pair[$arm];$counts[$arm][1]++;
        if($arm==='B'){
            $streak=$v[2]?0:$streak+1;
            if($streak>=2)$rollback=true;
        }
        if($i%2){
            if($pair['A']===$pair['B'])$ties++;
            elseif($pair['B'])$wins++;else $losses++;
        }
    }
    if($t['offset'])$streak=0;
    foreach($t['watch'] as $v){
        $watch[1]++;$watch[0]+=(int)$v[2];$streak=$v[2]?0:$streak+1;
        if($streak>=2)$rollback=true;
    }
    $n=$wins+$losses+$ties;
    $interval=vp3_decision_interval_v1($wins,$n);
    $qualified=$n>=6&&$interval[0]>50&&count($t['votes'])===$n*2;
    $confidence=$qualified?'High':($n>=3?'Moderate':'Low');
    return compact('counts','watch','wins','losses','ties','interval','qualified','rollback','confidence')+['pairs'=>$n];
}

/** Rejoin every rated answer to the original owner message. Bind hashes to
 * the contents and arm, and keep unrelated turns out of the denominator. */
function vp3_strategy_evidence_v1(PDO $pdo,array $ctx,string $kind,array $t):array
{
    [$uid,$aid,$cid]=$ctx;
    $votes=$t['votes'];$all=[...$votes,...$t['watch']];
    $n=count($all)+$t['offset'];$floor=$all?end($all)[0]:$t['floor'];
    $ids=array_column($all,0);
    $extra=$ids?'OR a.id IN ('.implode(',',array_fill(0,count($ids),'?')).')':'';
    $phone=schema_metadata_table_exists($pdo,'vp3_paired_phone_turns_v1')?
        'AND NOT EXISTS(SELECT 1 FROM vp3_paired_phone_turns_v1 p WHERE p.conversation_id=u.conversation_id AND p.user_message_id=u.id)':'';
    $q=$pdo->prepare("SELECT a.id,a.message,a.context_json,a.created_at,u.id AS question,u.message AS request,u.context_json AS input
        FROM chat_messages a JOIN chat_conversations c ON c.id=a.conversation_id
        JOIN chat_messages u ON u.id=CAST(JSON_EXTRACT(CASE WHEN JSON_VALID(a.context_json) THEN a.context_json ELSE '{}' END,'$.chat_user_message_id') AS SIGNED)
            AND u.conversation_id=a.conversation_id
        WHERE c.id=? AND c.user_id=? AND CAST(COALESCE(c.user_agent_id,0) AS CHAR)=?
            AND a.role='assistant' AND a.user_id IS NULL AND u.role='user' AND u.user_id=? AND u.id>? AND u.id<a.id
            AND ((a.id>? AND a.context_json LIKE ?) $extra) $phone ORDER BY a.id LIMIT 65");
    $q->execute([$cid,$uid,(string)$aid,$uid,$t['floor'],$floor,'%'.$t['id'].'%',...$ids]);
    $seen=[];$pending=null;$previous=$t['floor'];
    foreach($q->fetchAll(PDO::FETCH_ASSOC) as $row){
        $id=(int)$row['id'];$mid=(int)$row['question'];
        $meta=json_decode($row['context_json'],true,32);$input=json_decode($row['input']??'{}',true,16);
        $m=$meta['everyday_learning_v1']??null;$slot=$m['strategy_v1']??null;$index=$slot['index']??-1;
        if(!is_array($m)||!is_array($input)||!is_int($index)||$index<0||$index>$n||$mid<=$previous
            ||($m['kind']??null)!==$kind||!in_array($m['source']??null,['request','named'],true)
            ||($meta['chat_user_message_id']??null)!==$mid||!vp3_everyday_clean_v1($meta,$input)
            ||!empty($meta['tool_receipt'])||trim($row['message'])===''||($m['request']??null)!==hash('sha256',$row['request'])
            ||$slot!==vp3_strategy_marker_v1($t,$index))continue;
        $time=strtotime($row['created_at'].' UTC');
        if(!$time||((!$t['kept']||$index<count($votes))&&$time>=$t['until']))continue;
        $hash=vp3_strategy_hash_v1([$id,$mid,$row['request'],$row['message'],$slot]);
        if($index===$n&&$id>$floor){
            $pending=['id'=>$id,'hash'=>$hash,'arm'=>$slot['arm'],'at'=>str_replace(' ','T',$row['created_at']).'Z'];
            break;
        }
        if(($index<count($votes)?$index:$index-$t['offset'])!==count($seen))continue;
        $seen[]=[$id,$hash];$previous=$id;
    }
    $valid=$seen===array_map(static fn($v)=>[$v[0],$v[1]],$all);
    return [$valid,$valid?$pending:null];
}

function vp3_strategy_status_v1(PDO $pdo,array $ctx,string $kind,array $t,array $roles,array $sources):array
{
    $s=$sources[$t['source']]??null;$role=$roles[$kind]??null;
    $adapt=$s&&$role?vp3_strategy_adapt_v1($s,$kind,$role):null;
    $base=['kind'=>$kind,'name'=>$role['name']??'Unavailable specialist','source'=>$t['source']];
    if(!$adapt||$adapt['binding']!==$t['binding']||$role['busy']){
        return $base+['stage'=>'suspended','next'=>'Access, the saved method or a local preference changed. The original is in use.'];
    }
    [$valid,$pending]=vp3_strategy_evidence_v1($pdo,$ctx,$kind,$t);
    if(!$valid)return $base+['stage'=>'suspended','next'=>'Evidence changed or is missing. End this comparison before starting over.'];
    $r=vp3_strategy_score_v1($t);
    $ended=!$t['kept']&&($t['until']<=time()||count($t['votes'])>=24);
    $stage=match(true){
        $r['rollback']=>'restored',
        $t['kept']=>'kept',
        $pending!==null=>'rate',
        $r['qualified']=>'review',
        $ended=>'ended',
        default=>'trial'
    };
    $next=match($stage){
        'restored'=>'Two consecutive B replies needed changes. The previous approach is back in use.',
        'ended'=>'No clear gain. The original is back in use.',
        'review'=>'B improved helpfulness. Review the evidence before keeping it.',
        'kept'=>'The approved approach is active for matching requests.',
        'rate'=>'Rate the reply before the next test.',
        default=>'Try a matching request in Chat. Only rated replies advance the comparison.'
    };
    $prefix=$role['name'].': '.($s['context']?ucfirst($s['context']).' project. ':'');
    return $base+$r+['stage'=>$stage,'next'=>$next,'pending'=>$pending,'until'=>$t['until'],
        'title'=>$s['title'],'from'=>$s['from'],'cue'=>$adapt['cue'],'baseline'=>$adapt['baseline'],'prefix'=>$prefix,
        'available'=>!$r['rollback']&&!$ended&&(!$pending||$t['kept'])];
}

// Check the cheap target lookup first. A paused or removed source can never
// leave an instruction running in the recipient's ordinary Chat.
function vp3_strategy_turn_v1(PDO $pdo,array $user,int $aid,int $cid,string $scope,string $kind,string $query,int $mid):?VP3StrategyTurnV1
{
    $uid=(int)$user['id'];$b=vp3_strategy_read_v1($pdo,$uid,$aid,$scope)['body'];$t=$b['trials'][$kind]??null;
    if(!$t||$mid<=$t['floor']||!vp3_monitor_feed_v1($pdo,$uid,$aid,$cid))return null;
    [$roles,$sources]=vp3_strategy_catalog_v1($pdo,$user,$aid,$cid,$scope);
    $s=$sources[$t['source']]??null;
    if(!$s||!isset($roles[$kind]))return null;
    if($s['project']){
        // A routine method cannot be inferred from a bare request.
        $label=preg_quote($roles[$kind]['name'],'~');
        if(!preg_match('~\A'.$label.':\s*'.$s['context'].' project\.\s+\S~iu',trim($query)))return null;
    }
    $state=vp3_strategy_status_v1($pdo,[$uid,$aid,$cid],$kind,$t,$roles,$sources);
    if(empty($state['available']))return null;
    $i=count($t['votes'])+count($t['watch'])+$t['offset'];
    $mark=vp3_strategy_marker_v1($t,$i);
    return new VP3StrategyTurnV1($mark,$mark['arm']==='B'?$state['cue']:'');
}
