<?php
declare(strict_types=1);
require_once __DIR__.'/chat-sources-github-native-v1.php';
require_once __DIR__.'/../../includes/chat-github-dependencies-v1.php';
function gd_fixture():array
{
    $f=csg_fixture(true);$pdo=$f['pdo'];vp3_github_dependencies_install_v1($pdo);csg_load_groups();
    foreach([17,18,19] as $number)$GLOBALS['csgPrStates'][$number]='passed';
    $list=vp3_chat_sources_github_list_v1($pdo,$f['scope'],7,'',null,'csg_http');$selected=[];
    foreach(array_slice($list['items'],0,3) as $item)$selected[]=['ref'=>$item['ref'],'review_ids'=>[]];
    $source=vp3_chat_sources_review_v1($pdo,$f['scope'],$selected,'csg_http');
    $created=vp3_chat_github_watch_create_v1($pdo,$f['scope'],csg_watch_input($source,$f['scope']),'csg_http');
    vp3_github_watch_tick_v1($pdo,null,'csg_http');$group=vp3_chat_github_watch_group_v1($pdo,$f['scope'],$created['group']['id']);
    $ids=array_column($group['members'],'watch_id');$edges=[['dependent'=>$ids[0],'requires'=>$ids[1]],['dependent'=>$ids[1],'requires'=>$ids[2]]];
    return $f+['group'=>$group,'ids'=>$ids,'edges'=>$edges];
}
function gd_review(array $f,?array $edges=null):array{return vp3_github_dependencies_review_v1($f['pdo'],$f['scope'],$f['group']['id'],$edges??$f['edges']);}
function gd_save(array $f,array $review,?callable $current=null):array
{return vp3_github_dependencies_save_v1($f['pdo'],$f['scope'],$f['group']['id'],$review['edges'],$review['plan_revision'],$review['review_revision'],$current);}
function gd_refresh(array $f,?callable $http=null):array
{
    $f['pdo']->exec("UPDATE agent_github_watches_v1 SET next_due_epoch=0,retry_until=0 WHERE status='active'");vp3_github_watch_tick_v1($f['pdo'],null,$http??'csg_http');
    return vp3_chat_github_watch_group_v1($f['pdo'],$f['scope'],$f['group']['id']);
}
