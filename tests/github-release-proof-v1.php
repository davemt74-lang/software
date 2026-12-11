<?php
declare(strict_types=1);
require __DIR__.'/fixtures/github-release-native-v1.php';
$f=r10_fixture();
$expectedRuns=count($f['build']['policy']['required_workflows'])+1;
$expectedChecks=$expectedRuns-1+count($f['build']['policy']['required_checks']);
$proof=vp3_github_release_inspect_v1($f['release_context'],'r10_get');
csg_check($proof['commit']===$f['build']['commit']&&count($proof['prs'])===3,'release proof pins the actual default-branch commit and every selected merged PR');
csg_check(count($proof['runs'])===$expectedRuns&&count($proof['checks'])===$expectedChecks&&$proof['artifact_id']===901,'release proof retains all configured workflows, exact checks and one official artifact');
csg_check(!$proof['branch_rules_certified']&&!$proof['merge_authorized']&&!$proof['deployment_authorized'],'release evidence confers no branch-rule, merge or deployment authority');
csg_check($proof['producer']['attempt']===2&&$proof['package_sha256']===$f['build']['package_sha256'],'package evidence binds exact producer attempt and provider digest');
$first=vp3_github_release_fingerprint_v1($proof);$same=vp3_github_release_inspect_v1($f['release_context'],'r10_get');csg_check($first===vp3_github_release_fingerprint_v1($same),'observed time and response ordering do not manufacture new release consent');
$GLOBALS['r10Mode']='empty_run_list';$same=vp3_github_release_inspect_v1($f['release_context'],'r10_get');csg_check(count($same['runs'])===$expectedRuns,'empty Actions collections recover complete run identities through current check details and direct metadata reads');
foreach(['unmerged','pr_changed','not_included','truncated_tree','check_wrong_head','check_wrong_suite','check_pending','check_skip','check_fail','missing_browser','no_checks','short_checks','run_pending','run_wrong_head','run_wrong_repo','run_wrong_event','missing_required_workflow','legacy_overflow','legacy_failure','duplicate_artifact','artifact_expired','artifact_foreign','artifact_wrong_head','artifact_wrong_id','artifact_no_digest','branch_changed'] as $mode){$GLOBALS['r10Mode']=$mode;$GLOBALS['r10Reads']=[];csg_reject(fn()=>vp3_github_release_inspect_v1($f['release_context'],'r10_get'),'release refuses '.$mode,[409]);}
$policy=$f['build']['policy'];foreach(['required_workflows','required_checks','required_files'] as $field){$invalid=$policy;$invalid[$field]=[];csg_reject(fn()=>vp3_github_release_policy_v1($invalid),'empty required policy '.$field.' cannot weaken acceptance',[422]);}
$invalid=$policy;$invalid['required_workflows']=['https://attacker.test/ci'];csg_reject(fn()=>vp3_github_release_policy_v1($invalid),'provider or owner input cannot replace committed workflow paths',[422]);
$invalid=$policy;$invalid['product']='homeserver';csg_reject(fn()=>vp3_github_release_policy_v1($invalid),'a Cloud source policy cannot be relabelled as a native HomeServer installer',[422]);
$duplicate=static fn($path)=>['total_count'=>2,'items'=>[['id'=>1],['id'=>1]]];csg_reject(fn()=>vp3_github_release_pages_v1($duplicate,'/fixed','items'),'duplicate pagination records cannot conceal missing acceptance evidence',[409]);
foreach(['../private/key','/absolute','dir//file','dir\\file','dir/./file','C:/config'] as $path)csg_reject(fn()=>vp3_github_release_path_v1($path),'package paths reject traversal and platform ambiguity',[422]);
echo 'GITHUB_RELEASE_PROOF_V1=PASS '.($GLOBALS['csgChecks']??0).' checks; '.$f['pdo']->getAttribute(PDO::ATTR_DRIVER_NAME).PHP_EOL;
