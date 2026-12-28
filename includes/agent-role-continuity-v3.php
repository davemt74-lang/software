<?php
declare(strict_types=1);

require_once __DIR__.'/agent-role-journal-v3.php';
require_once __DIR__.'/agent-ob1-scheduling-v9.php';
require_once __DIR__.'/agent-specialist-runtime-v1.php';
require_once __DIR__.'/agent-initiative-specialist-registry-v1.php';

/** Roles share owner preferences. Access, source revisions and progress are separately scoped. */
function vp3_role_profile_v3(array $user,string $id):array
{
    $role=$id==='ob1'?'main':(vp3_specialist_catalog_v1()[$id]['soul_role']??null);
    if(!$role)throw new InvalidArgumentException('Unknown specialist.');
    if(!function_exists('agent_brain_user_dir')){
        // Minimal installations without the private brain store have packaged roles only.
        if(!defined('STONEFELLOW_ROOT')||function_exists('agent_brain_schema_ready'))return ['revision'=>hash('sha256',"packaged/$role"),'version'=>0,'content'=>''];
        require_once __DIR__.'/agent-brain-v82.php';
    }
    require_once __DIR__.'/agent-brain-soul-v1.php';
    return agent_brain_soul_profile_v1($user,$role);
}

function vp3_role_preferences_v3(array $profile):?array
{
    if($profile['version']===0&&($profile['role']??null)!=='main')return null;
    if($profile['content']==='')return null;
    return ['version'=>$profile['version'],'revision'=>$profile['revision'],'text'=>$profile['content'],
        'characters'=>mb_strlen($profile['content']),'shortened'=>false];
}

final class Vp3RoleContextLimitV3 extends LengthException {}

function vp3_role_prompt_v3(array $request):string
{
    // The transport budget is in bytes. Preserve multi-byte text and never cut a directive.
    $json=json_encode($request,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
    if(strlen($json)>200000)throw new Vp3RoleContextLimitV3('Planning context exceeded the request limit.');
    return $json;
}

function vp3_role_epoch_v3(array $user,string $id,?array $state=null,?array $profile=null):string
{
    $stamp=$id==='ob1'?null:vp3_specialist_runtime_stamp_v1($state);
    return vp3_role_hash_v3([$stamp,($profile??vp3_role_profile_v3($user,$id))['revision']]);
}

/** Compute the explanation and digest on the server. Nothing in this record grants authority. */
function vp3_role_guard_v3(array $user,array $goal,string $capability):array
{
    $role=vp3_initiative_goal_specialist_v1($goal)??'ob1';
    $tool=$goal['tool']??$capability;
    $reason=match(true){
        $role==='media'&&$tool==='connected-sites.scan'=>'stoneward',
        $role==='tasks'&&$tool==='reminders.read'=>'office_reminder',
        $role==='app-suggestions'=>'app_proposal',
        $role==='eyes'&&isset($goal['eyes_visit_ref'])=>'eyes_visit',
        $tool==='coordination.review'=>'coordination',
        vp3_initiative_tool_specialist_v1($tool)===$role=>'executor',
        default=>'native_source'
    };
    $revision=vp3_role_profile_v3($user,$role)['revision'];
    $digest=vp3_role_hash_v3([vp3_role_scope_v3($user,$goal['binding']),$capability,$tool,$role,$reason,
        $goal['primary']??null,$goal['_specialist_management']??null,$revision,
        $capability==='initiative.plan'?vp3_role_profile_v3($user,'ob1')['revision']:null]);
    return compact('role','reason','digest');
}

function vp3_role_assert_v3(PDO $pdo,array $user,array $goal,string $capability,array $inputs=[]):void
{
    if(isset($goal['_role_guard_v3'])&&$goal['_role_guard_v3']!==vp3_role_guard_v3($user,$goal,$capability))
        throw new Vp3InitiativeSourcesChangedV1('specialist_reports','superseded');
    if(!$inputs)return;
    require_once __DIR__.'/agent-specialist-work-cycle-v1.php';
    $current=vp3_specialist_cycle_access_v1($pdo,$user);
    foreach($inputs as $id=>$epoch){
        if(($id!=='ob1'&&empty($current[$id]['allowed']))||vp3_role_epoch_v3($user,$id,$current[$id]??null)!==$epoch)
            throw new Vp3InitiativeSourcesChangedV1('specialist_reports','superseded');
    }
}

/** Pages are read-only. A successful OB1 transaction alone advances a role's last consumed reference. */
function vp3_role_page_v3(array $items,array $positions,int $limit):array
{
    $groups=[];$out=[];
    foreach($items as $ref=>$item)$groups[$item['specialist']][$ref]=$item;
    foreach($groups as $id=>$group){
        $offset=0;
        if(isset($positions[$id])&&count($group)>$limit){
            foreach(array_keys($group) as $i=>$ref){
                if(hash('sha256',$ref)===$positions[$id]){$offset=$i+1;break;}
            }
        }
        if($offset>=count($group))$offset=0;
        $out+=array_slice($group,$offset,max(0,$limit),true);
    }
    return array_intersect_key($items,$out);
}

/** A native result must still be available for every use. The journal never rehydrates content. */
function vp3_role_report_id_v3(array $report):string
{
    $id=$report['specialist']??'';
    return $id==='email'?'gmail':$id;
}

/** Called by the server worker with its current owner lock. No provider or content is stored. */
function vp3_role_stage_v3(PDO $db,array $user,array $policy,array $authority,int $now):array
{
    require_once __DIR__.'/agent-specialist-work-cycle-v1.php';
    $scope=vp3_role_scope_v3($user,$policy);
    $access=vp3_specialist_cycle_access_v1($db,$user);
    require_once __DIR__.'/agent-owner-decisions-v6.php';
    vp3_owner_prune_v6($db,$now);
    $live=[];$epochs=[];$coverage=$authority['coverage']??[];
    foreach($authority['report_keys'] as $key=>$report){
        $id=vp3_role_report_id_v3($report);
        if(empty($access[$id]['allowed'])||($coverage[$id]??'')==='unavailable')continue;
        $epochs[$id]??=vp3_role_epoch_v3($user,$id,$access[$id]);
        $live[$key]=vp3_role_record_v3($db,$scope,$id,'report',$key,$epochs[$id],$key,
            'verified',1,$now,$now,$now+86400);
    }
    $waiting=[];$project=[];
    foreach(vp3_role_rows_v3($db,$scope,'report',$now) as $row){
        $id=$row['role_id'];$key=$row['evidence'];$entry=$row['entry_key'];
        if($row['status']==='withdrawn')continue;
        if(($live[$key]??null)!==$entry){
            // A limited or failed read cannot establish absence. No old content is served in either case.
            $newerScan=$id==='gmail'&&isset($authority['current_scan'])&&$authority['current_scan']!==$key;
            if(empty($access[$id]['allowed'])||$newerScan||in_array($coverage[$id]??null,['empty','complete','denied'],true)){
                $db->prepare("UPDATE vp3_role_journal_v3 SET status='withdrawn' WHERE entry_key=? AND ".VP3_ROLE_WHERE_V3)
                    ->execute([$entry,...$scope]);
            }
            continue;
        }
        if(!$row['mind_epoch'])$project[]=$entry;
        if(!$row['ob1_epoch'])$waiting[]=$key;
    }
    vp3_attention_revisit_v8($db,$scope,$live,$authority['report_keys'],$now);
    // This is the persistent Top of Mind projection, not a claim that the owner saw a report.
    vp3_role_accept_v3($db,$scope,$project,'mind',$now);
    foreach($coverage as $id=>$status){
        if(empty($access[$id]['allowed']))continue;
        $epochs[$id]??=vp3_role_epoch_v3($user,$id,$access[$id]);
        $key=vp3_role_record_v3($db,$scope,$id,'coverage',"$now/$status",$epochs[$id],
            vp3_role_hash_v3([$id,$status]),$status,0,$now,$now,$now+86400);
        vp3_role_replace_v3($db,$scope,$id,'coverage',$key);
    }
    // Bound maintenance to a short batch. Native delivery receipts and open obligations never age out here.
    $expired=$db->prepare('SELECT id FROM vp3_role_journal_v3 WHERE expiry_epoch>0 AND expiry_epoch<=? ORDER BY expiry_epoch,id LIMIT 64');
    $expired->execute([$now]);
    $ids=$expired->fetchAll(PDO::FETCH_COLUMN);
    if($ids)$db->exec('DELETE FROM vp3_role_journal_v3 WHERE id IN ('.implode(',',array_map('intval',$ids)).')');
    return vp3_ob1_report_order_v4($waiting,$authority['report_keys'],$db,$scope,$now);
}

/** The native mailbox scan may accelerate a private read. This never authorizes Chat or a tool.
 * Reserve the other place for the oldest unread receipt, including after a worker restart.
 */
function vp3_ob1_report_order_v4(array $keys,array $native,PDO $db,array $scope,int $now):array
{
    require_once __DIR__.'/agent-report-attention-v8.php';
    $urgent=vp3_attention_first_v8($db,$scope,$keys,$native,$now);
    if($urgent!==null){
        unset($keys[array_search($urgent,$keys,true)]);
        return [$urgent,...array_values($keys)];
    }
    // A verified time-sensitive customer decision gets one place. Keep the other
    // in arrival order so repeated business activity cannot starve other roles.
    foreach($keys as $index=>$key){
        $report=$native[$key];
        if(($report['specialist']??null)!=='commerce'||empty($report['customer_decision']))continue;
        unset($keys[$index]);
        return [$key,...array_values($keys)];
    }
    foreach($keys as $index=>$key){
        $report=$native[$key];
        if(($report['specialist']??null)!=='email'||($report['latest_completed_scan']['important']??0)<1)continue;
        unset($keys[$index]);
        return [$key,...array_values($keys)];
    }
    // Keep the oldest unread receipt. Use the second routine slot for
    // another role, preferring a verified decision over routine activity.
    if(count($keys)>1){
        $keys=array_values($keys);
        $first=vp3_role_report_id_v3($native[$keys[0]]);
        // Never displace a distinct second specialist already due for review.
        if(vp3_role_report_id_v3($native[$keys[1]])!==$first)return $keys;
        $other=null;
        foreach($keys as $i=>$key){
            if(!$i||vp3_role_report_id_v3($native[$key])===$first)continue;
            $other??=$i;
            if(vp3_engagement_prompt_v1($native[$key],$now)!==null){$other=$i;break;}
        }
        if($other!==null&&$other>1){
            $second=array_splice($keys,$other,1);
            array_splice($keys,1,0,$second);
        }
    }
    return $keys;
}

/** Select exact IDs in durable arrival order. A failed run consumes none. */
function vp3_role_select_v3(PDO $db,array $user,array $policy,array $native,array $epochs,string $reader,int $limit=2,?array &$prior=null):array
{
    if(!in_array($reader,['mind','ob1'],true))throw new LogicException('Invalid report reader.');
    $batch=[];
    foreach(vp3_role_rows_v3($db,vp3_role_scope_v3($user,$policy),'report',time()) as $row){
        $key=$row['evidence'];$id=$row['role_id'];
        if($row['status']!=='verified'||($epochs[$id]??null)!==$row['authority'])continue;
        if($row[$reader.'_epoch']){
            if($prior!==null&&$reader==='ob1'&&$row['run_id']>0)$prior[$key]=$row['entry_key'];
            continue;
        }
        if(!isset($native[$key])||vp3_role_report_id_v3($native[$key])!==$id)continue;
        $batch[$key]=$row['entry_key'];
    }
    if($limit<1)return [];
    if($reader==='ob1'&&$limit>1){
        $keys=vp3_ob1_report_order_v4(array_keys($batch),$native,$db,vp3_role_scope_v3($user,$policy),time());
        $batch=array_replace(array_fill_keys($keys,''),$batch);
    }
    return array_slice($batch,0,$limit,true);
}

function vp3_role_plan_reports_v3(PDO $db,array $user,array $policy,array $epochs,array $reports,
    array &$authority,?string $only,array &$selected,?array $reserved=null):array
{
    if(!vp3_role_ready_v3($db))return $reports;
    $native=$only!==null?[$only=>$reports[0]]:$authority['report_keys'];
    $native=array_filter($native,static fn($report)=>($authority['coverage'][vp3_role_report_id_v3($report)]??null)!=='unavailable');
    if($reserved!==null){
        // An exact, scoped receipt reservation is only a filter. Never
        // rehydrate a report or recover a lost permission from a digest.
        if(!array_is_list($reserved)||count($reserved)>VP3_OB1_REPORTS_V9
            ||array_filter($reserved,static fn($key)=>!is_string($key)||!preg_match('/^[a-f0-9]{64}$/D',$key)))
            throw new Vp3InitiativeSourcesChangedV1('specialist_reports','superseded');
        $native=array_intersect_key($native,array_flip($reserved));
    }
    if($native&&$reserved===null){
        // Results may arrive after scheduling, including for previously queued jobs during an upgrade.
        // A partial page can add entries. It can never prove withdrawal of a different report.
        require_once __DIR__.'/agent-initiative-followthrough-v1.php';
        vp3_initiative_followthrough_transaction_v1($db,static function()use($db,$user,$policy,$native){
            vp3_initiative_owner_lock_v1($db,$user);
            $live=vp3_initiative_access_v1($db,$user,$policy);
            vp3_role_stage_v3($db,$live,$policy,['report_keys'=>$native],time());
        });
    }
    $prior=[];
    $selected=$native?vp3_role_select_v3($db,$user,$policy,$native,$epochs,'ob1',VP3_OB1_REPORTS_V9,$prior):[];
    if($selected)$selected=array_intersect_key($selected,array_flip(vp3_ob1_report_batch_v9(array_keys($selected),$native)));
    if($only!==null){
        if(!$selected)throw new Vp3InitiativeSourcesChangedV1('specialist_reports','superseded');
        return $reports;
    }
    // A changed task outside this batch must not invalidate unrelated work.
    $authority['tasks']=array_filter($authority['tasks']??[],static fn($proof)=>isset($selected[$proof]));
    // Running work and unkeyed status summaries do not consume completed report slots.
    $out=[];
    foreach($reports as $report){
        if(!isset($epochs[vp3_role_report_id_v3($report)]))continue;
        if(!in_array($report,$authority['report_keys'],true))$out[]=$report;
    }
    foreach($selected as $key=>$entry)$out[]=$native[$key];
    // A related report may have arrived after the first assessment. Match
    // the prior scoped receipt only to a freshly read, content-addressed row.
    // These contextual rows never enter $selected or advance a reader again.
    unset($authority['comparison_context']);
    if($selected&&$prior){
        $priorNative=array_filter(array_intersect_key($authority['report_keys'],$prior),
            static function($row,$key)use($authority,$epochs,$prior,$user,$policy){
                $role=vp3_role_report_id_v3($row);
                return isset($epochs[$role])&&($authority['coverage'][$role]??null)!=='unavailable'
                    &&vp3_role_hash_v3($row)===$key
                    &&vp3_role_hash_v3([vp3_role_scope_v3($user,$policy),$role,'report',$key,$epochs[$role]])===$prior[$key];
            },ARRAY_FILTER_USE_BOTH);
        $partners=vp3_ob1_report_partners_v11(array_keys($selected),array_keys($priorNative),$native+$priorNative);
        foreach($partners as $key){
            // Keep each native row byte-for-byte intact for downstream
            // receipt matching. Transport hints live outside the report.
            if(count($out)>=12)break;
            $context=$priorNative[$key];
            if(strlen(json_encode([...$out,$context],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES))>24000)continue;
            $authority['comparison_context'][$key]=$prior[$key];
            $out[]=$context;
        }
    }
    // Recheck only authorities that informed the request. Another role's
    // changing report belongs to a different reservation.
    $used=array_fill_keys(array_map('vp3_role_report_id_v3',$out),true);
    if(!isset($used['research']))$authority['research']=[];
    if(!isset($used['gmail']))$authority['gmail']=null;
    // A private alternative belongs to the exact evidence disagreement.
    // It can exist even when no board item or public report is eligible.
    if(!isset($used['brainstorm']))unset($authority['brainstorm']);
    if(!isset($used['curiosity']))unset($authority['curiosity_analysis'],$authority['curiosity_reply_drafts']);
    return $out;
}

function vp3_role_check_reports_v3(PDO $db,array $user,array $policy,array $selected,bool $recheckNative,array $context=[]):void
{
    // The journal position is bookkeeping. A current native receipt and its consent remain mandatory.
    if($recheckNative){
        $current=[];
        vp3_initiative_specialist_reports_v1($db,$user,$policy,[],$current,true);
        if(array_diff_key($selected+$context,$current['report_keys']))throw new Vp3InitiativeSourcesChangedV1('specialist_reports','superseded');
    }
    $active=$prior=[];
    foreach(vp3_role_rows_v3($db,vp3_role_scope_v3($user,$policy),'report',time()) as $row){
        if($row['status']!=='verified')continue;
        if(!$row['ob1_epoch'])$active[$row['evidence']]=$row['entry_key'];
        elseif($row['run_id']>0)$prior[$row['evidence']]=$row['entry_key'];
    }
    if(array_diff_assoc($selected,$active)||array_diff_assoc($context,$prior))throw new Vp3InitiativeSourcesChangedV1('specialist_reports','superseded');
}

function vp3_role_assessed_v3(PDO $db,array $user,array $policy,int $run,array $epochs,array $selected,
    array $evidence,array $inspections,array $advance):void
{
    $scope=vp3_role_scope_v3($user,$policy);$now=time();
    if($advance){
        $pages=[];
        foreach($evidence as $ref=>$item){
            if(($item['kind']??'')==='specialist_finding'&&isset($epochs[$item['specialist']])
                &&in_array('specialist_'.$item['specialist'],$advance,true))
                $pages[$item['specialist']]=hash('sha256',$ref);
        }
        foreach($pages as $id=>$position){
            $key=vp3_role_record_v3($db,$scope,$id,'page',(string)$run,$epochs[$id],$position,'read',1,$now,$now,$now+86400,$run);
            vp3_role_replace_v3($db,$scope,$id,'page',$key);
        }
    }
    vp3_role_accept_v3($db,$scope,array_values($selected),'ob1',$now,$run);
    vp3_role_ack_inspections_v7($db,$scope,$epochs,$inspections,$now,$run);
    $versions=array_column($evidence,'revision','ref');
    vp3_role_record_v3($db,$scope,'ob1','assessment',(string)$run,$epochs['ob1'],
        vp3_role_hash_v3([$versions,$selected,$inspections,$epochs]),'verified',count($versions)+count($selected),$now,$now,$now+86400,$run);
}
/** Private read model. No report IDs, Soul text, source references or lease tokens leave the worker. */
function vp3_role_progress_v3(PDO $db,array $user,array $policy,array $access,int $now,?array &$proof=null):array
{
    $proof=[];
    if(empty($policy['enabled'])||!vp3_role_ready_v3($db))return [];
    $scope=vp3_role_scope_v3($user,$policy);$out=[];$epochs=[];
    foreach(['coverage','inspection','report'] as $kind){
        $rows=$kind==='inspection'?vp3_role_waiting_v7($db,$scope,$now):vp3_role_rows_v3($db,$scope,$kind,$now);
        foreach($rows as $row){
            $id=$row['role_id'];
            if(empty($access[$id]['allowed'])||$access[$id]['activity_mode']!=='proactive'||($row['status']??null)==='withdrawn')continue;
            try{$epochs[$id]??=vp3_role_epoch_v3($user,$id,$access[$id]);}
            catch(RuntimeException $error){$out[$id]=['report_status'=>'unavailable'];continue;}
            if($epochs[$id]!==$row['authority'])continue;
            $out[$id]??=['waiting_reports'=>0,'last_ob1_epoch'=>null,'last_projection_epoch'=>null];
            if($kind==='coverage'){$out[$id]['report_status']=$row['status'];continue;}
            if($kind==='inspection'){
                $out[$id]['waiting_inspection']=true;
                $out[$id]['pending_inspections']=(int)$row['waiting'];
                continue;
            }
            if(!$row['mind_epoch'])continue;
            $out[$id]['last_projection_epoch']=max((int)$row['mind_epoch'],(int)$out[$id]['last_projection_epoch']);
            if(!$row['ob1_epoch'])++$out[$id]['waiting_reports'];
            else $out[$id]['last_ob1_epoch']=max((int)$row['ob1_epoch'],(int)$out[$id]['last_ob1_epoch']);
        }
    }
    $q=$db->prepare("SELECT authority,observed_epoch,run_id FROM vp3_role_journal_v3 WHERE ".VP3_ROLE_WHERE_V3."
        AND kind='assessment' AND role_id='ob1' AND expiry_epoch>? ORDER BY id DESC LIMIT 1");
    $q->execute([...$scope,$now]);
    if($last=$q->fetch(PDO::FETCH_ASSOC)){
        try{
            $epochs['ob1']=vp3_role_epoch_v3($user,'ob1');
            if($last['authority']===$epochs['ob1']){
                $out['ob1']=['last_assessment_epoch'=>(int)$last['observed_epoch']];
                $proof=['run'=>(int)$last['run_id'],'epochs'=>$epochs];
            }
        }catch(RuntimeException $error){$out['ob1']=['report_status'=>'unavailable'];}
    }
    return $out;
}
