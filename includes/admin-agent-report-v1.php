<?php
declare(strict_types=1);

require_once __DIR__.'/admin-agent-identity-v1.php';

const VP3_ADMIN_REPORT_V1='vp3_admin_report_v1';
const VP3_ADMIN_REPORT_STORED_V1='A private Admin dashboard report is available in this conversation.';
class Vp3AdminReportExceptionV1 extends RuntimeException {}

function vp3_admin_report_dependencies_v1():void
{
    // Ordinary member Chat only identifies the tool; platform readers load on an explicit Admin read.
    require_once __DIR__.'/admin-agent-v1.php';
    require_once __DIR__.'/agent-tool-receipts-v1.php';
    require_once __DIR__.'/admin-dashboard-v1.php';
    require_once __DIR__.'/admin-dashboard-ui-v1.php';
    require_once __DIR__.'/chat-execution-v019.php';
}

function vp3_admin_report_views_v1():array
{return ['overview','growth','sales','campaigns','rewards','ai','subscriptions','operations','music','attention'];}

/** Identification is not authorization; a retired identity still fails closed in its own route. */
function vp3_admin_report_agent_v1(PDO $pdo,array $user,array $principal):bool
{
    if(($principal['kind']??'')!=='user_agent'||(int)($principal['owner_user_id']??0)!==(int)($user['id']??0))return false;
    try{$q=$pdo->prepare('SELECT 1 FROM user_agents WHERE id=? AND owner_user_id=? AND agent_key=? AND agent_role=?');
        $q->execute([(int)($principal['agent_id']??0),(int)$user['id'],VP3_ADMIN_AGENT_KEY_V1,'platform_admin']);return (bool)$q->fetchColumn();
    }catch(PDOException){return false;}
}

function vp3_admin_report_request_v1(string $query):bool
{
    if(preg_match('/\b(?:build|implement|design|tutorial|hypothetical|brainstorm|suggest features)\b/iu',$query))return false;
    if(preg_match('/^\s*(?:please\s+)?(?:send|email|delete|refund|activate|pause|disable|enable|publish|cancel)\b/iu',$query))return false;
    return (bool)(preg_match('/\b(?:dashboard|statistics|stats|analytics|what changed|usage|tokens|costs?|sales|orders|merchants?|locations?|products?|campaigns?|rewards?|subscri(?:ptions?|bers?)|listens?|listening|workers?|notifications?|failed jobs|payment issues|attention needed|churn|retention|royalties|profit)\b/iu',$query)
        &&preg_match('/\b(?:explain|show|read|review|summari[sz]e|compare|report|who|which|how (?:many|much)|what|why|total|highest|most|top|stats|analytics|statistics)\b/iu',$query));
}

function vp3_admin_report_route_v1(PDO $pdo,array $user,array $principal,array $input):bool
{return empty($input['ephemeral_protocol'])&&!isset($input['initiative_reply'])&&!array_key_exists('gmail_capture_v1',$input)&&is_string($input['message']??null)
    &&vp3_admin_report_request_v1($input['message'])&&vp3_admin_report_agent_v1($pdo,$user,$principal);}

function vp3_admin_report_capable_v1(PDO $pdo,array $user,array $principal,int $cid=0):bool
{
    if(!vp3_admin_report_agent_v1($pdo,$user,$principal))return false;
    try{$auth=vp3_admin_report_authority_v1($pdo,$user,$principal,$cid);return $auth['platform']||$auth['ai']||$auth['music'];}
    catch(Throwable){return false;}
}

function vp3_admin_report_authority_v1(PDO $pdo,array $user,array $principal,int $cid=0,?callable $authority=null):array
{
    vp3_admin_report_dependencies_v1();
    if($authority)$authority();
    $auth=vp3_dashboard_authority_v1($pdo,$user);
    if(!has_permission('chat.access',$auth['user'],true)||!has_permission('account.access',$auth['user'],true))throw new RuntimeException('Current Chat and account access are required.',403);
    $live=vp3_admin_agent_authorize_v1($pdo,$auth['user']);
    if(!vp3_admin_report_agent_v1($pdo,$live,$principal))throw new RuntimeException('Open the separate Admin Agent to read platform reports.',403);
    $agent=vp3_admin_agent_find_v1($pdo,$live);
    if(!$agent||(int)$agent['id']!==(int)$principal['agent_id']||$cid<0
        ||$cid>0&&!vp3_agent_chat_conversation_v380($pdo,$cid,(int)$live['id'],$agent))throw new RuntimeException('The Admin conversation changed.',403);
    return $auth+['agent'=>$agent];
}

/** Bounded natural-language selectors. Unsupported periods and metrics ask for clarification. */
function vp3_admin_report_plan_v1(string $query,string $defaultZone='UTC',?DateTimeImmutable $clock=null):array
{
    vp3_admin_report_dependencies_v1();
    if(!mb_check_encoding($query,'UTF-8')||mb_strlen($query)>6000)throw new InvalidArgumentException('Use a reporting question of at most 6,000 characters.',422);
    $anchor=null;
    if(preg_match('/\bas of (\d{4}-\d{2}-\d{2})[ T](\d{2}:\d{2}:\d{2})(?:Z| UTC)\b/iu',$query,$stamp)){
        $anchor=$stamp[1].'T'.$stamp[2].'Z';$query=str_replace($stamp[0],'',$query);
    }
    if(preg_match('/\b(?:last week|this month|last month|quarter|yesterday|custom|between|since|as of|churn|retention|royalties|profit)\b|\b\d{4}-\d{2}-\d{2}/iu',$query))
        throw new InvalidArgumentException('Choose today, this calendar week, the last 7 calendar days, the last 30 calendar days, or all recorded time. This report does not calculate churn, retention, royalties or profit.',422);
    $period='30d';$matches=[];
    if(preg_match('/\btoday\b/iu',$query))$matches[]='today';
    if(preg_match('/\bthis (?:calendar )?week\b/iu',$query))$matches[]='week';
    if(preg_match('/\b(?:last|past) (?:7|seven) (?:calendar )?days\b|\b(?:last|past) week\b/iu',$query))$matches[]='7d';
    if(preg_match('/\b(?:last|past) (?:30|thirty) (?:calendar )?days\b/iu',$query))$matches[]='30d';
    if(preg_match('/\ball[ -]time\b|\ball (?:recorded|retained) (?:time|history)\b/iu',$query))$matches[]='all';
    if(count($matches)>1)throw new InvalidArgumentException('Choose one reporting period so the totals and comparisons have the same boundaries.',422);
    if($matches)$period=$matches[0];
    if(preg_match('/\b(?:last|past)\s+\d+\s+(?:calendar\s+)?days\b/iu',$query)&&!$matches)throw new InvalidArgumentException('This report supports today, this calendar week, 7 or 30 calendar days, or all recorded time.',422);
    $zone=$defaultZone;
    if(preg_match_all('~\b[A-Za-z_]+(?:/[A-Za-z0-9_+\-]+){1,2}\b|\bUTC\b~',$query,$zones)){
        $choices=array_unique($zones[0]);if(count($choices)!==1)throw new InvalidArgumentException('Choose one IANA reporting timezone.',422);$zone=reset($choices);
    }
    $rank=preg_match('/\b(?:most|highest|high|top) (?:model )?tokens\b|\b(?:ranked|rank|sort) by (?:model )?tokens\b|\bhigh[ -]token\b/iu',$query)?'tokens':'cost';
    $view='overview';$selected=[];
    foreach(['growth'=>'accounts signed in|business growth|merchants?|locations?|products?|new accounts|registered accounts',
        'sales'=>'sales|commerce|orders|refunds|payments collected','campaigns'=>'campaigns?','rewards'=>'rewards?|redemptions?',
        'ai'=>'tokens?|AI (?:usage|cost)|costs?|expensive|high[ -]usage','subscriptions'=>'subscriptions?|subscribers?|recurring|MRR',
        'operations'=>'workers?|jobs|phone notifications?|push notifications?','music'=>'music|listens?|listening'] as $kind=>$pattern)
        if(preg_match('/\b(?:'.$pattern.')\b/iu',$query))$selected[]=$kind;
    if(preg_match('/\b(?:attention needed|failed|failures|payment issues)\b/iu',$query))$view='attention';
    elseif(!preg_match('/\b(?:dashboard|overview)\b/iu',$query)&&count($selected)===1)$view=$selected[0];
    if(preg_match('/\b(?:account|user|campaign|merchant|location|product|order|reward)\s*#?\d+\b/iu',$query))throw new InvalidArgumentException('For an exact record or account, open its source records from the dashboard. This summary ranks the top ten AI accounts.',422);
    return ['view'=>$view,'options'=>vp3_dashboard_options_v1(['period'=>$period,'timezone'=>$zone,'rank'=>$rank]+($anchor!==null?['as_of'=>$anchor]:[]),$clock)];
}

/** Labels remain data in Markdown and cannot introduce links or instructions into a model. */
function vp3_admin_report_label_v1(string $label):string
{
    $label=mb_strimwidth(preg_replace('/[\p{C}\s]+/u',' ',$label)??'',0,120,'…');
    return str_replace(['\\','[',']','(',')','`','*','_','<','>','#','!','|'],['\\\\','\\[','\\]','\\(','\\)','\\`','\\*','\\_','&lt;','&gt;','\\#','\\!','\\|'],$label);
}

function vp3_admin_report_parts_v1(array $report,string $view):array
{
    $parts=[];$o=$report['options'];$g=$report['groups'];$n=static fn(int $v):string=>number_format($v);
    $add=static function(string $section,string $title,array $lines,array $links=[],string $state='ready')use(&$parts):void{$parts[]=['section'=>$section,'title'=>$title,'lines'=>$lines,'links'=>$links,'state'=>$state];};
    foreach($g as $section=>$s){
        if($view!=='overview'&&$view!=='attention'&&($view==='growth'?!in_array($section,['users','merchants','products'],true):$section!==$view))continue;
        if($s['state']!=='ready'){$add($section,ucfirst($section),[$s['message']],[],$s['state']);continue;}
        if($view==='attention'){
            if($section==='subscriptions'&&$s['attention']['payment_attention'])$add($section,'Payment attention',[$n($s['attention']['payment_attention']).' production subscriptions are past due or unpaid.'],[['kind'=>'billing']]);
            if($section==='campaigns'&&$s['failures']['current']['failed'])$add($section,'Campaign failures',[$n($s['failures']['current']['failed']).' messages recorded a delivery failure in this period.'],[['kind'=>'delivery_failures']]);
            if($section==='ai')foreach($s['leaders'] as $row)if($row['token_spike'])$add($section,'AI usage rise',[vp3_admin_report_label_v1($row['display_name']).': '.$n($row['model_tokens']).' reported tokens; at least twice a nonzero comparable prior period. This alone is not an abuse finding.'],[['kind'=>'usage','account'=>$row['user_id']]]);
            if($section==='operations'){
                if($s['jobs']['state']==='ready')$add($section,'Workflow review',[$n($s['jobs']['current']['failed']).' currently failed jobs; '.$n($s['jobs']['current']['expired_leases']).' executing jobs have expired leases.'],[['kind'=>'jobs','status'=>'failed','period'=>'all']]);
                if($s['push']['state']==='ready')$add($section,'Phone notification failures',[$n($s['push']['cohort']['failed']).' events queued in this period are currently failed.'],[['kind'=>'phone']]);
            }
            continue;
        }
        switch($section){
            case 'users':$add($section,'Accounts',[$n($s['current']['total']).' registered; '.$n($s['current']['active']).' currently enabled.',
                $n($s['created']['current']['new_users']).' new accounts. '.vp3_dashboard_delta_v1($s['created']['current']['new_users'],$s['created']['previous']['new_users']??null).'.',
                $n($s['logins']['signed_in']).' enabled accounts have a recorded login in this period. A recorded login does not prove product engagement.'],[['kind'=>'users']]);break;
            case 'merchants':$add($section,'Merchants and locations',[$n($s['current']['total']).' merchants ('.$n($s['current']['active']).' active); '.$n($s['locations']['total']).' locations ('.$n($s['locations']['active']).' active). Sandbox merchants are excluded.',
                $n($s['created']['current']['new_merchants']).' new merchants. '.vp3_dashboard_delta_v1($s['created']['current']['new_merchants'],$s['created']['previous']['new_merchants']??null).'.'],[['kind'=>'merchants','period'=>'all'],['kind'=>'locations','period'=>'all']]);break;
            case 'products':$add($section,'Commerce products',[$n($s['current']['total']).' products; '.$n($s['current']['active']).' active. Active is separate from public publication status.'],[['kind'=>'products','period'=>'all']]);break;
            case 'sales':$lines=[$n($s['orders']['current']['placed']).' orders placed. '.vp3_dashboard_delta_v1($s['orders']['current']['placed'],$s['orders']['previous']['placed']??null).'.'];$prior=array_column($s['money']['previous']??[],null,'currency');
                foreach($s['money']['current'] as $row){$line=vp3_dashboard_money_v1($row['gross_cents'],$row['currency']).' collected; '.vp3_dashboard_money_v1($row['refund_cents'],$row['currency']).' completed refunds; '.vp3_dashboard_money_v1($row['net_cents'],$row['currency']).' net movement; '.$n($row['paid_orders']).' distinct paid orders.';
                    if($s['money']['previous']!==null){$p=$prior[$row['currency']]??['gross_cents'=>0,'net_cents'=>0];$line.=' Comparable prior collected: '.vp3_dashboard_money_v1($p['gross_cents'],$row['currency']).'; net: '.vp3_dashboard_money_v1($p['net_cents'],$row['currency']).'.';}$lines[]=$line;}
                if(!$s['money']['current'])$lines[]='No completed payment or refund records in this period.';$lines[]=$s['coverage'];$add($section,'Commerce and sales',$lines,[['kind'=>'payments'],['kind'=>'refunds']]);break;
            case 'campaigns':$add($section,'Campaigns',[$n($s['current']['total']).' production campaigns: '.$n($s['current']['active']).' active, '.$n($s['current']['draft']).' draft, '.$n($s['current']['completed']).' completed.',
                $n($s['deliveries']['current']['sent']).' messages sent. '.vp3_dashboard_delta_v1($s['deliveries']['current']['sent'],$s['deliveries']['previous']['sent']??null).'.',
                $n($s['cohort']['current']['delivered']).' delivered and '.$n($s['cohort']['current']['viewed']).' viewed reports for that sent cohort; '.$n($s['failures']['current']['failed']).' failure events in the period.',$s['coverage']],[['kind'=>'campaigns','period'=>'all'],['kind'=>'deliveries'],['kind'=>'delivery_failures']]);break;
            case 'rewards':$add($section,'Rewards',[$n($s['catalog']['total']).' definitions; '.$n($s['catalog']['active']).' active.',
                $n($s['issued']['current']['issued']).' issuance records ('.$n($s['issued']['current']['units']).' units); '.$n($s['sent']['current']['sent']).' sent rewards.',
                $n($s['claimed']['current']['redeemed_rewards']).' rewards redeemed ('.$n($s['claimed']['current']['redeemed_units']).' units; '.$n($s['claimed']['current']['redemptions']).' successful redemption records).',
                $n($s['current']['outstanding_units']).' current valid outstanding units; '.$n($s['current']['expired']).' expired rewards.',$s['coverage']],[['kind'=>'rewards'],['kind'=>'reward_sends'],['kind'=>'claims']]);break;
            case 'ai':$a=$s['activity']['current'];$lines=[$n($a['model_tokens']).' reported model tokens. '.vp3_dashboard_delta_v1($a['model_tokens'],$s['activity']['previous']['model_tokens']??null).'.',
                $n($s['debits']['current']['charged_tokens']).' VP3 tokens charged; '.vp3_dashboard_cost_v1($a['known_cost_micros']).' known execution estimates.',
                $n($a['unknown_cost_requests']).' unpriced provider executions; '.$n($a['unknown_usage_requests']).' with unreported usage; '.$n($a['historical_debits']).' historical debit-only entries.',
                'Top accounts ranked by '.($o['rank']==='tokens'?'reported tokens':'known estimated cost').'; current balances are separate from this activity period.'];$links=[['kind'=>'usage']];
                if($s['activity']['previous']!==null)$lines[]='Comparable prior known execution estimate: '.vp3_dashboard_cost_v1($s['activity']['previous']['known_cost_micros']).'. Cost coverage may be incomplete in either period.';
                foreach($s['leaders'] as $row){$b=$row['balance'];$balance=!empty($b['unlimited'])?'Unlimited':(in_array($b['status'],['available','period_closed','renewal_due'],true)?$n($b['remaining']).' VP3 tokens remaining':'balance '.str_replace('_',' ',$b['status']));
                    $lines[]=vp3_admin_report_label_v1($row['display_name']).' (account #'.$row['user_id'].'): '.$n($row['model_tokens']).' tokens; '.vp3_dashboard_cost_v1($row['known_cost_micros']).'; '.$n($row['unknown_cost_requests']).' unpriced executions; '.$balance.'. '.vp3_dashboard_delta_v1($row['model_tokens'],$row['previous']['model_tokens']??null).'.';
                    $links[]=['kind'=>'usage','account'=>$row['user_id']];}
                foreach(['models'=>'Models','specialists'=>'Specialists','funding'=>'Funding'] as $kind=>$label){$breakdown=[];
                    foreach($s[$kind] as $row){$name=match($kind){'models'=>trim($row['provider'].' / '.$row['model']),'specialists'=>vp3_specialist_catalog_v1()[$row['specialist_key']]['label']??'Unattributed',default=>vp3_dashboard_funding_label_v1($row['funding'])};$breakdown[]=vp3_admin_report_label_v1($name).': '.$n($row['model_tokens']).' tokens';}
                    if($breakdown)$lines[]=$label.': '.implode('; ',$breakdown).'.';}
                $lines[]=$s['coverage'];$add($section,'AI usage',$lines,$links);break;
            case 'subscriptions':$lines=[$n($s['current']['accounts']).' current subscribed accounts; '.$n($s['paid']['paid_accounts']).' production paid accounts.',
                $n($s['paid']['scheduled_cancellations']).' contracts scheduled to cancel; '.$n($s['attention']['payment_attention']).' production subscriptions past due or unpaid; '.$n($s['paid']['unpriced_contracts']).' missing recurring price mappings.'];
                foreach($s['runRate'] as $row)$lines[]='Current monthly recurring run-rate: '.vp3_dashboard_money_v1($row['mrr_cents'],$row['currency']).' across '.$n($row['contracts']).' mapped contracts.';
                $lines[]=$s['coverage'];$add($section,'Subscriptions',$lines,[['kind'=>'billing']]);break;
            case 'operations':$lines=['Agent worker observation: '.str_replace('_',' ',$s['worker']['state']??'unknown').'.'];
                if($s['jobs']['state']==='ready')$lines[]=$n($s['jobs']['current']['queued']).' queued/approved jobs; '.$n($s['jobs']['current']['failed']).' failed; '.$n($s['jobs']['current']['expired_leases']).' expired executing leases.';else $lines[]=$s['jobs']['message'];
                if($s['push']['state']==='ready'){$p=$s['push']['cohort'];$lines[]=$n($p['queued_events']).' phone events queued; '.$n($p['failed']).' currently failed; '.$n($p['provider_accepted']).' provider acceptances; '.$n($p['device_reported']).' device display reports; '.$n($p['opened']).' authenticated opens.';}else $lines[]=$s['push']['message'];
                $lines[]=$s['coverage'];$add($section,'Operations',$lines,[['kind'=>'runtime'],['kind'=>'phone']]);break;
            case 'music':$m=$s['report'];$a=$m['summary'];$lines=['All retained audience history, independent of the selected activity period: '.$n($a['qualified_plays']).' qualified listens; '.vp3_admin_music_duration_v1($a['listening_ms']).' accepted listening; '.$n($a['starts']).' starts; '.$n($a['completed_plays']).' completed plays.'];
                foreach(['native'=>'VP3 Player','provider'=>'Connected artist sites'] as $key=>$name)$lines[]=$name.': '.($m['channels'][$key]===null?'measurements unavailable.':$n($m['channels'][$key]['qualified_plays']).' qualified listens.');
                foreach($m['groups']['rows'] as $row)$lines[]=vp3_admin_report_label_v1($row['workspace_name']).': '.$n($row['metrics']['qualified_plays']).' qualified listens; '.vp3_admin_music_duration_v1($row['metrics']['listening_ms']).'.';
                $lines[]='Known previews and private/test traffic are excluded. Removed or untracked history is unknown; these totals do not establish unique listeners or royalty amounts.';$add($section,'Music and listening',$lines,[['kind'=>'listening']]);break;
        }
    }
    return $parts;
}

function vp3_admin_report_link_v1(array $o,array $link):?array
{
    $kind=$link['kind']??'';$pages=['dashboard'=>['Dashboard','/admin/index.php'],'billing'=>['Billing','/admin/billing.php'],'runtime'=>['Runtime status','/admin/runtime-status.php'],'phone'=>['Phone notifications','/admin/phone.php#phone-push'],'listening'=>['Listening Analytics','/admin/listening.php#musicListeningTotals']];
    if(isset($pages[$kind]))return ['source'=>'admin-dashboard:'.$kind,'title'=>$pages[$kind][0],'url'=>url($pages[$kind][1])];
    $kinds=['users','merchants','locations','products','payments','refunds','orders','campaigns','deliveries','delivery_failures','rewards','reward_sends','claims','usage','jobs'];
    if(!in_array($kind,$kinds,true))return null;$extra=[];
    if(isset($link['account'])&&is_int($link['account'])&&$link['account']>0)$extra['account']=$link['account'];
    if(($link['period']??null)==='all')$extra['period']='all';
    if(($link['status']??null)==='failed')$extra['status']='failed';
    return ['source'=>'admin-dashboard:'.$kind,'title'=>ucfirst(str_replace('_',' ',$kind)).(isset($extra['account'])?' · account #'.$extra['account']:''),'url'=>vp3_dashboard_link_v1($o,$kind,$extra)];
}

/** Stored evidence is projected only under the same current owner, named Agent and permissions. */
function vp3_admin_report_project_v1(PDO $pdo,array $user,array $principal,int $cid,array $row,?callable $authority=null):array
{
    $context=json_decode((string)($row['context_json']??''),true);$saved=$context['admin_report_v1']??null;
    $auth=vp3_admin_report_authority_v1($pdo,$user,$principal,$cid,$authority);
    if(!is_array($saved)||($row['role']??'')!=='assistant'||($saved['protocol']??'')!==VP3_ADMIN_REPORT_V1
        ||($saved['owner_id']??null)!==(int)$user['id']||($saved['agent_id']??null)!==(int)$principal['agent_id']||($saved['conversation_id']??null)!==$cid
        ||($saved['assistant_message_id']??null)!==(int)($row['id']??0)||!is_int($saved['user_message_id']??null)||!is_array($saved['parts']??null)||count($saved['parts'])>40||!is_array($saved['options']??null))throw new RuntimeException('The saved Admin report could not be verified.',403);
    $proof=$pdo->prepare("SELECT context_json FROM chat_messages WHERE id=? AND conversation_id=? AND role='assistant' AND user_id IS NULL");$proof->execute([(int)$row['id'],$cid]);$stored=$proof->fetchColumn();$proof->closeCursor();
    if(!is_string($stored)||!hash_equals($stored,(string)$row['context_json']))throw new RuntimeException('The saved Admin evidence changed.',403);
    $o=vp3_dashboard_options_v1(['period'=>$saved['options']['period']??'','timezone'=>$saved['options']['timezone']??'','rank'=>$saved['options']['rank']??'',
        'as_of'=>str_replace(' ','T',(string)($saved['options']['as_of']??'')).'Z']);
    $q=$pdo->prepare("SELECT 1 FROM chat_messages WHERE id=? AND conversation_id=? AND user_id=? AND role='user'");$q->execute([$saved['user_message_id'],$cid,(int)$user['id']]);
    if(!$q->fetchColumn())throw new RuntimeException('The original Admin report question is unavailable.',403);
    $label=match($o['period']){'today'=>'Today','week'=>'This calendar week (Monday to date)','7d'=>'Last 7 calendar days','30d'=>'Last 30 calendar days',default=>'All recorded time'};
    $lines=[$label.' · '.$o['timezone'].'. Reported at '.$o['as_of'].' UTC.'];
    $lines[]=$o['start']!==null?'Activity window: '.$o['start'].' UTC (inclusive) to '.$o['end'].' UTC (exclusive).':'Activity includes all retained records before '.$o['end'].' UTC.';
    if($o['previous_start']!==null)$lines[]='Comparable prior window: '.$o['previous_start'].' to '.$o['previous_end'].' UTC.';
    $lines[]='Inventory, statuses and balances reflect retained state when this report was read. Music is all retained audience history.';
    $sources=[];$withheld=false;$shown=0;$readyCount=0;
    foreach($saved['parts'] as $part){$section=$part['section']??'';$allowed=match($section){'ai'=>$auth['ai'],'music'=>$auth['music'],'notice'=>true,
        'users','merchants','products','sales','campaigns','rewards','subscriptions','operations'=>$auth['platform'],default=>false};
        if(!$allowed){$withheld=true;continue;}
        if(!is_string($part['title']??null)||!is_array($part['lines']??null)||count($part['lines'])>30||array_filter($part['lines'],static fn($line):bool=>!is_string($line)||strlen($line)>3500))throw new RuntimeException('The saved Admin report is invalid.',403);
        $lines[]="\n".$part['title']."\n".implode("\n",$part['lines']);$shown++;
        if(($part['state']??'ready')==='ready')$readyCount++;
        foreach(array_slice($part['links']??[],0,12) as $link)if(is_array($link)&&($source=vp3_admin_report_link_v1($o,$link))!==null)$sources[$source['url']]=$source;
    }
    if($withheld)$lines[]="\nSome report sections are unavailable under your current permissions.";
    if(!$shown)$lines[]='No report sections are available under your current permissions.';
    if(!empty($saved['causal_question']))$lines[]="\nThese records show what changed; they do not establish why it happened.";
    $sources=array_values($sources);foreach($sources as $source)$lines[]='['.$source['title'].']('.$source['url'].')';
    $status=!empty($saved['clarification'])?'clarification_required':($readyCount?'read_complete':($shown?'failed':'blocked'));
    return ['handled'=>true,'answer'=>implode("\n",$lines),'sources'=>$sources,'actions'=>[],'media'=>[],'stem_media'=>[],
        'tool_receipt'=>vp3_tool_receipt_v1('admin.dashboard.read','read',$status,match($status){'clarification_required'=>'invalid_plan','blocked'=>'permission_denied','failed'=>'check_failed',default=>''},(int)$row['id'],$readyCount?1:0),
        'admin_report_v1'=>['protocol'=>VP3_ADMIN_REPORT_V1,'as_of'=>$o['as_of'],'view'=>$saved['view']]];
}

function vp3_admin_report_existing_v1(PDO $pdo,array $user,array $principal,string $request,int $requestedCid,string $queryHash):?array
{
    $digest=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite'?"CASE WHEN json_valid(m.context_json) THEN json_extract(m.context_json,'$.admin_report_v1.request_digest') ELSE NULL END":"CASE WHEN JSON_VALID(m.context_json) THEN JSON_UNQUOTE(JSON_EXTRACT(m.context_json,'$.admin_report_v1.request_digest')) ELSE NULL END";
    $q=$pdo->prepare("SELECT m.id,m.role,m.context_json,m.conversation_id FROM chat_messages m JOIN chat_conversations c ON c.id=m.conversation_id WHERE c.user_id=? AND c.user_agent_id=? AND m.role='assistant' AND ($digest)=? ORDER BY m.id DESC LIMIT 2");
    $q->execute([(int)$user['id'],(int)$principal['agent_id'],$request]);
    foreach($q->fetchAll(PDO::FETCH_ASSOC) as $row){$saved=json_decode((string)$row['context_json'],true)['admin_report_v1']??[];
        if(($saved['request_digest']??null)!==$request)continue;
        $sameConversation=($saved['requested_conversation_id']??null)===$requestedCid
            ||($saved['requested_conversation_id']??null)===0&&$requestedCid===(int)$row['conversation_id'];
        if(($saved['query_hash']??null)!==$queryHash||!$sameConversation)throw new RuntimeException('This report retry belongs to a different question or conversation.',409);
        return $row;}
    return null;
}

/** The data read is non-mutating; only this explicit Chat request persists its private turn. */
function vp3_admin_report_send_v1(PDO $pdo,array $user,array $principal,array $input,?callable $authority=null,array $context=[]):array
{
    try{return vp3_admin_report_send_inner_v1($pdo,$user,$principal,$input,$authority,$context);}
    catch(Throwable $error){$code=in_array((int)$error->getCode(),[403,404,409,422],true)?(int)$error->getCode():503;
        throw new Vp3AdminReportExceptionV1($error instanceof PDOException||$code===503?'The Admin report could not be verified. Try again or review the dashboard source status.':$error->getMessage(),$code,$error);}
}

function vp3_admin_report_send_inner_v1(PDO $pdo,array $user,array $principal,array $input,?callable $authority=null,array $context=[]):array
{
    if($pdo->inTransaction())throw new RuntimeException('Open the Admin report outside an existing transaction.',409);
    $cid=$input['conversation_id']??0;
    if(!is_int($cid)&&(!is_string($cid)||!preg_match('/^\d{1,15}$/D',$cid)))throw new RuntimeException('Choose a valid Admin conversation.',422);
    $cid=(int)$cid;$requestedCid=$cid;$query=$input['message']??null;
    if(!is_string($query)||!trim($query)||mb_strlen($query)>6000||!empty($input['ephemeral_protocol'])||isset($input['initiative_reply'])
        ||function_exists('vp3_participant_chat_actor_v1')&&vp3_participant_chat_actor_v1($pdo,$user,$input)!==null)throw new RuntimeException('Use the private Admin Agent to request this report.',403);
    $auth=vp3_admin_report_authority_v1($pdo,$user,$principal,$cid,$authority);$query=trim($query);$queryHash=hash('sha256',$query);
    $key=$input['idempotency_key']??null;$request='';
    if($key!==null){if(!is_string($key)||!preg_match('/^[A-Za-z0-9:_.-]{8,160}$/D',$key))throw new RuntimeException('The Admin report retry identity is invalid.',422);
        $request=hash('sha256','admin-report|'.$user['id'].'|'.$principal['agent_id'].'|'.$key);}
    $row=$request!==''?vp3_admin_report_existing_v1($pdo,$user,$principal,$request,$requestedCid,$queryHash):null;$replayed=$row!==null;
    if($row===null){
        $zone='UTC';
        if(function_exists('user_calendar_default_timezone_v1300'))try{$zone=user_calendar_default_timezone_v1300($pdo,$auth['user']);}catch(Throwable){}
        $clarification=false;
        try{$plan=vp3_admin_report_plan_v1($query,$zone,$context['clock']??null);}
        catch(InvalidArgumentException $error){$clarification=true;$plan=['view'=>'overview','options'=>vp3_dashboard_options_v1(['timezone'=>$zone],$context['clock']??null),'question'=>$error->getMessage()];}
        $o=$plan['options'];
        $parts=$clarification?[['section'=>'notice','title'=>'Choose a supported report','lines'=>[$plan['question']],'links'=>[]]]
            :vp3_admin_report_parts_v1(vp3_dashboard_report_v1($pdo,$auth['user'],['period'=>$o['period'],'timezone'=>$o['timezone'],'rank'=>$o['rank']],array_replace($context,['clock'=>new DateTimeImmutable($o['as_of'],new DateTimeZone('UTC'))])),$plan['view']);
        $pdo->beginTransaction();
        try{
            if($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'){$lock=$pdo->prepare('SELECT id FROM users WHERE id=? FOR UPDATE');$lock->execute([(int)$user['id']]);$lock->fetchColumn();$lock->closeCursor();}
            $auth=vp3_admin_report_authority_v1($pdo,$user,$principal,$cid,$authority);
            $row=$request!==''?vp3_admin_report_existing_v1($pdo,$user,$principal,$request,$requestedCid,$queryHash):null;
            if($row===null){
                if($cid===0)$cid=(int)vp3_agent_chat_create_conversation_v380($pdo,$auth['user'],$auth['agent'],'Admin dashboard report')['id'];
                $q=$pdo->prepare("INSERT INTO chat_messages(conversation_id,user_id,role,message,context_json) VALUES (?,?,'user',?,?)");$q->execute([$cid,(int)$user['id'],$query,'{"skip_brain_archive":true}']);$userMid=(int)$pdo->lastInsertId();
                $saved=['protocol'=>VP3_ADMIN_REPORT_V1,'owner_id'=>(int)$user['id'],'agent_id'=>(int)$principal['agent_id'],'conversation_id'=>$cid,'user_message_id'=>$userMid,'requested_conversation_id'=>$requestedCid,
                    'request_digest'=>$request,'query_hash'=>$queryHash,'view'=>$plan['view'],'options'=>$o,'parts'=>$parts,'clarification'=>$clarification,'causal_question'=>(bool)preg_match('/\bwhy\b/iu',$query)];
                $data=json_encode(['skip_brain_archive'=>true,'admin_report_v1'=>$saved],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
                if(strlen($data)>65000)throw new RuntimeException('The Admin report exceeded its safe response limit.',503);
                $q=$pdo->prepare("INSERT INTO chat_messages(conversation_id,user_id,role,message,context_json) VALUES (?,NULL,'assistant',?,?)");$q->execute([$cid,VP3_ADMIN_REPORT_STORED_V1,$data]);
                $assistantMid=(int)$pdo->lastInsertId();$saved['assistant_message_id']=$assistantMid;
                $data=json_encode(['skip_brain_archive'=>true,'admin_report_v1'=>$saved],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
                $pdo->prepare('UPDATE chat_messages SET context_json=? WHERE id=? AND conversation_id=?')->execute([$data,$assistantMid,$cid]);
                $row=['id'=>$assistantMid,'role'=>'assistant','context_json'=>$data,'conversation_id'=>$cid];
                $sentAt=(new DateTimeImmutable('now',new DateTimeZone('UTC')))->format('Y-m-d H:i:s');
                $pdo->prepare('UPDATE chat_conversations SET updated_at=? WHERE id=? AND user_id=?')->execute([$sentAt,$cid,(int)$user['id']]);
            }else $replayed=true;
            $pdo->commit();
        }catch(Throwable $error){if($pdo->inTransaction())$pdo->rollBack();throw $error;}
    }
    $cid=(int)$row['conversation_id'];$tool=vp3_admin_report_project_v1($pdo,$user,$principal,$cid,$row,$authority);$saved=json_decode($row['context_json'],true)['admin_report_v1'];
    return ['ok'=>true,'conversation_id'=>$cid,'user_message_id'=>$saved['user_message_id'],'assistant_message_id'=>(int)$row['id'],'agent_id'=>(int)$principal['agent_id'],
        'agent_name'=>'VP3 Admin','input_mode'=>($input['input_mode']??'')==='voice'?'voice':'text','execution'=>chat_execution_v019_tool(),'cards'=>[],'playlist_title'=>'','replayed'=>$replayed]+$tool;
}

function vp3_admin_report_history_v1(PDO $pdo,array $user,int $agentId,int $cid,array $rows,bool $forModel=false):array
{
    foreach($rows as &$row){$data=json_decode((string)($row['context_json']??''),true);if(!isset($data['admin_report_v1']))continue;
        $row['message']=VP3_ADMIN_REPORT_STORED_V1;$clean=['skip_brain_archive'=>true];
        if(!$forModel){try{$result=vp3_admin_report_project_v1($pdo,$user,['kind'=>'user_agent','owner_user_id'=>(int)$user['id'],'agent_id'=>$agentId],$cid,$row);
                $row['message']=$result['answer'];$clean+=['tool_receipt'=>$result['tool_receipt'],'sources'=>$result['sources'],'admin_report_reference_v1'=>$result['admin_report_v1']];
            }catch(Throwable){$row['message']='This private Admin report is unavailable under the current account, Agent or reporting permissions.';}}
        $row['context_json']=json_encode($clean,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);
    }unset($row);return $rows;
}
