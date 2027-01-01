<?php
declare(strict_types=1);

require_once __DIR__.'/fitness-connection-v2.php';
require_once __DIR__.'/fitness-report-nutrition-v29.php';
require_once __DIR__.'/agent-chat-boundary-v380.php';

const VP3_FIT_PLAN_REVIEW_V28='https://fitness.vp3.me/#plan-review';

// A request is a routing hint only. Do not let a workout word in a scheduling,
// publishing, customer or third-party command claim the member's private data.
function vp3_fit_question_v28(string $query): bool
{
    if (!isset(vp3_specialist_catalog_v1()['fitness']) || strlen($query)>500) return false;
    $q=trim($query);
    if (preg_match('/\b(?:remind|reminder|send|email|text|post|schedule|book|cancel|delete|upload|search|publish|invite|client|patient|customer|their|her|his|your|our)\b/iu',$q)) return false;
    if (preg_match('/^(?:(?:please\s+)?(?:ask|\/ask)\s+)?(?:vp3\s+)?fitness specialist\b/iu',$q)) return true;
    return (bool)preg_match('/\b(?:my (?:latest |last |recent |shared |weekly |prior |previous |vp3 )*(?:meals?|food(?: diary)?|diet|nutrition|nutrients?|protein|carbs?|hydration|workouts?|fitness (?:progress|report|history|summary|records?|specialist)|workout (?:time|plan))|how (?:did|have) I (?:do|done) (?:in|on) (?:the |my )?(?:latest |last )?workout)\b/iu',$q)
        && (bool)preg_match('/\b(?:compare|review|summari[zs]e|show|suggest|recommend|plan|progress|report|how|what|which|changed|improv\w+|stats|history|next|summary)\b/iu',$q);
}

function vp3_fit_private_chat_v28(PDO $db,array $user,int $agent,int $cid,bool $lock=false):bool
{
    if (!vp3_fitness_private_v2($user)||!has_permission('account.access',$user)||!has_permission('chat.access',$user)) return false;
    $row=vp3_agent_chat_conversation_v380($db,$cid,(int)$user['id'],$agent?['id'=>$agent]:null,
        $lock&&$db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql');
    return $row && empty($row['artist_workspace_id']) && empty($row['team_workspace_id']) && empty($row['is_shared']);
}

function vp3_fit_review_lines_v28(array $p):array
{
    if (!$p) return [];
    [$period,$lead,$tip]=vp3_fit_answers_v1($p);
    $out=[$period,$lead];
    if (!empty($p['detailed_weeks'][0]['reports'])) {
        $d=$p['detailed_weeks'][0];
        $out[]="Detailed reports cover {$d['reports']} of {$p['last_7_days_reports']} shared workouts, with {$d['reps']} detected reps across {$d['sets']} sets.";
    }
    $out[]=$tip;
    $name=$p['top_move'];
    if ($name && $p['suggested_review']!=='review_unknown') {
        [$time,,$sessions]=$p['move_timing'][$name];
        $target=min(45,(int)floor($time/max(1,$sessions)));
        if ($target>=10) $out[]="Optional routine for review — start with up to $target seconds of $name, pause to check the recording, then choose whether to repeat. Keep the same equipment and load for comparison.";
    }
    return $out;
}

// Determine both scopes before looking up reports. A nutrition-only turn must
// never fall back to workout data, even if that is the only permission.
function vp3_fit_intent_v29(string $query):array
{
    $food=(bool)preg_match('/\b(?:meals?|breakfast|lunch|dinner|snacks?|food|diet|diary|nutrition|nutrients?|protein|carbs?|fiber|sugar|sodium|hydration|water|intake|eaten|ate|eat|macros?)\b/iu',$query);
    $exercise=(bool)preg_match('/\b(?:workouts?|exercises?|training|tracked time|burned|burnt|sessions?|lifts?|reps?|sets?)\b/iu',$query);
    return [$food,$exercise||!$food];
}

function vp3_fit_chat_v28(PDO $db,array $user,array $principal,int $cid,string $query=''):array
{
    $result=['handled'=>true,'answer'=>'Open a private owner Chat to review Fitness reports.','sources'=>[],
        'connected_site_context_v1'=>['provider'=>'fitness']];
    try {
        if (!vp3_connected_sites_chat_allowed_v1($user,$principal) ||
            !vp3_fit_private_chat_v28($db,$user,(int)($principal['agent_id']??0),$cid)) return $result;
        [$food,$exercise]=vp3_fit_intent_v29($query);
        $result['answer']='There is no active Fitness report permission. Review account linking, Fitness Specialist access and sharing in VP3 Connections.';
        if (vp3_fit_access_v1($db,$user)!=='available') return $result;
        $owner=(int)$user['id'];
        $nutrition=$food?vp3_nutrition_grant_v29($db,$owner):'';
        $grant=$exercise&&vp3_fit_schema_ready_v1($db)?vp3_fit_approval_v1($db,$owner):'';
        $sections=[];$days=[];$endDay=null;$length=7;
        if ($food) {
            if ($nutrition==='') {
                $sections[]='Nutrition sharing is off. Open Fitness Specialist → Nutrition sharing in VP3 Connections, then preview a day in Fitness → Food & Diet.';
            } else {
                $days=vp3_nutrition_days_v29($db,$user,$nutrition);
                if ($days && !$exercise && preg_match('/\b(today|yesterday|latest day)\b/i',$query,$when)) {
                    $length=1;
                    $clock=new DateTimeImmutable('now',new DateTimeZone($days[0]['zone']));
                    $endDay=match(strtolower($when[1])) {
                        'today'=>$clock->format('Y-m-d'),
                        'yesterday'=>$clock->modify('-1 day')->format('Y-m-d'),
                        default=>$days[0]['day']
                    };
                    $days=vp3_nutrition_days_v29($db,$user,$nutrition,$endDay,$length);
                }
                $sections[]=$days?"Fitness Specialist · Shared nutrition\n\n".implode("\n\n",vp3_nutrition_lines_v29($days,$length)):
                    ($endDay?"No shared nutrition report for $endDay.":'No shared nutrition days yet.').' Preview and approve a day in Fitness → Food & Diet.';
            }
        }
        if ($exercise) {
            if ($grant==='') {
                if (!$food) return $result;
                $sections[]='Workout sharing is off. Choose Workout sharing in VP3 Connections to compare tracked activity.';
            } else {
                // Match workout start times to the same seven local diary dates.
                $until=$days?(new DateTimeImmutable($days[0]['day'],new DateTimeZone($days[0]['zone'])))->modify('+1 day'):null;
                $p=vp3_fit_progress_v1($db,$user,$until);
                $lines=vp3_fit_review_lines_v28($p);
                if (!$lines) {
                    $sections[]=$until?'No shared workouts started in the same seven diary days. Unshared activity is unknown.':
                        'No shared Fitness reports are available yet. Select a completed camera workout in Fitness to share it.';
                } else {
                    if ($until) {
                        array_unshift($lines,'Workout start times use the latest shared diary time zone. Each meal keeps its recorded local date.');
                    } else {
                        if ($p['end_day']!==gmdate('Y-m-d')) array_unshift($lines,'The comparison is anchored to your most recent shared workout. Newer activity may be missing.');
                        $lines=array_merge($lines,vp3_fit_brief_v1($db,$user));
                    }
                    $lines[]='Preview an editable routine in Fitness. Nothing is scheduled or saved until you choose it. '.VP3_FIT_PLAN_REVIEW_V28;
                    $sections[]="Fitness Specialist · Shared workouts\n\n".implode("\n\n",$lines);
                }
            }
        }
        if ($food && $exercise && $grant && $nutrition) $sections[]='Tracked activity is a gross estimate and cannot establish a daily energy balance.';
        if (vp3_fit_access_v1($db,$user)!=='available' || ($grant && !hash_equals($grant,vp3_fit_approval_v1($db,$owner)))
            || ($nutrition && (!hash_equals($nutrition,vp3_nutrition_grant_v29($db,$owner)) || $days!==vp3_nutrition_days_v29($db,$user,$nutrition,$endDay,$length)))
            || !vp3_fit_private_chat_v28($db,$user,(int)($principal['agent_id']??0),$cid)) return $result;
        $result['answer']=implode("\n\n",$sections);
    } catch(Throwable $e) {
        $result['answer']='Your private Fitness review is temporarily unavailable. Please retry from Fitness Specialist.';
    }
    return $result;
}
