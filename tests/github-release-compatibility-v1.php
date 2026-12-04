<?php
declare(strict_types=1);
require __DIR__.'/../includes/github-release-compatibility-v1.php';
$checks=0;function check11(bool $v,string $label):void{global $checks;if(!$v)throw new RuntimeException($label);$checks++;}
$cloud=json_decode(file_get_contents(__DIR__.'/../VP3_LINKED_RELEASE.json'),true,16,JSON_THROW_ON_ERROR);$home=$cloud;$home['product']='homeserver';$home['peer']='cloud';
check11(vp3_github_linked_compatibility_v1($cloud,$home)['compatible'],'two-sided declared protocol support');
check11(!vp3_github_linked_compatibility_v1(null,$home)['compatible'],'unknown current source cannot be supported');
foreach([true,1.5,'1',0,1000001] as $bad){$h=$home;$h['provides']['https_relay']=$bad;check11(vp3_github_linked_compatibility_v1($cloud,$h)['state']==='unverified','typed bounded protocol versions required');}
$h=$home;$h['provides']['https_relay']=2;check11(vp3_github_linked_compatibility_v1($cloud,$h)['state']==='incompatible','Cloud rejects unsupported native protocol');
$c=$cloud;$c['provides']['workspace_sync']=2;check11(vp3_github_linked_compatibility_v1($c,$home)['state']==='incompatible','native requirements also constrain Cloud');
$h=$home;unset($h['provides']['https_relay']);check11(vp3_github_linked_compatibility_v1($cloud,$h)['reasons']===['cloud:https_relay:missing'],'missing protocol stays an explicit blocker');
foreach([['min'=>2,'max'=>1],['min'=>0,'max'=>1],['min'=>true,'max'=>1],['min'=>1,'max'=>1,'allow'=>true]] as $bad){$h=$home;$h['requires']['https_relay']=$bad;check11(vp3_github_linked_compatibility_v1($cloud,$h)['state']==='unverified','invalid or expanded range cannot grant support');}
$h=$home;$h['requires']['https_relay']=['max'=>1,'min'=>1];check11(vp3_github_linked_compatibility_v1($cloud,$h)['compatible'],'JSON key order does not change declared compatibility');
$v=vp3_github_linked_order_v1($cloud,$home,$cloud,$home);check11($v['orders']===[['cloud','homeserver'],['homeserver','cloud']]&&!$v['automatic_execution'],'two supported orders have no execution authority');
check11(vp3_github_linked_order_v1(null,$home,$cloud,$home)['state']==='unverified','missing baseline cannot choose an order');
$c2=$cloud;$h2=$home;$c2['provides']['https_relay']=2;$h2['provides']['https_relay']=2;$c2['requires']['https_relay']=['min'=>2,'max'=>2];$h2['requires']['https_relay']=['min'=>2,'max'=>2];
check11(vp3_github_linked_order_v1($cloud,$home,$c2,$h2)['state']==='bridge_release_required','compatible final pair with two unsafe intermediate pairs needs bridge release');
$c2['requires']['https_relay']=['min'=>1,'max'=>2];$home['requires']['https_relay']=['min'=>1,'max'=>2];check11(vp3_github_linked_order_v1($cloud,$home,$c2,$h2)['orders']===[['cloud','homeserver']],'Cloud-first order retains intermediate compatibility');
$c2['requires']['https_relay']=['min'=>2,'max'=>2];$home['requires']['https_relay']=['min'=>1,'max'=>1];$h2['requires']['https_relay']=['min'=>1,'max'=>2];$cloud['requires']['https_relay']=['min'=>1,'max'=>2];check11(vp3_github_linked_order_v1($cloud,$home,$c2,$h2)['orders']===[['homeserver','cloud']],'HomeServer-first order retains intermediate compatibility');
check11(vp3_github_linked_order_v1($c2,$h2,$c2,$h2,true,true)['state']==='targets_observed','both exact target flags retain zero-step observation');
echo 'GITHUB_RELEASE_COMPATIBILITY_V1=PASS '.$checks.' checks'.PHP_EOL;
