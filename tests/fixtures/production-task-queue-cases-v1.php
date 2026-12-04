<?php
declare(strict_types=1);

$zone=(int)gmdate('G')>=23?'America/Phoenix':'UTC';
$local=static fn(int $epoch)=> (new DateTimeImmutable('@'.$epoch))->setTimezone(new DateTimeZone($zone))->format('Y-m-d\TH:i');
$queue=static fn(int $actor,string $filter='open',?string $team=null,mixed $cursor='')=>vp3_production_task_queue_v1(
    $pdo,$actor,['scope'=>$team?'team':'mine','filter'=>$filter,'timezone'=>$zone,'cursor'=>$cursor]+($team?['production_id'=>$team]:[]),$authority
);
$ids=static fn(array $page):array=>array_column($page['items'],'id');
$startCalls=$GLOBALS['email_http_calls'];
$secondProduction=str_repeat('d',32);
$act=static fn(int $actor,string $production,string $action,array $data=[])=>vp3_desk_call_v1(
    $pdo,$actor,$action,['production_id'=>$production,'operation_id'=>bin2hex(random_bytes(16))]+$data,$authority
);
vp3_production_owner_v1($pdo,1,'production_save',[
    'id'=>$secondProduction,'operation_id'=>bin2hex(random_bytes(16)),'expected_revision'=>0,
    'title'=>'Second set','brief'=>'','project_id'=>0,
],$authority);
$act(1,$secondProduction,'member_save',['email'=>'member@example.test','role'=>'editor','expected_revision'=>0]);
$otherMail=$attach($input($reader('second-set-queue'),['production_id'=>$secondProduction,'shared'=>true]));
$taskFor=static function(string $name,int $who,string $when='',string $p='',string $email='',int $rev=3)use($act,$pid,$linkedMail,$zone):string {
    return $act(1,$p?:$pid,'task_create_from_email',[
        'id'=>bin2hex(random_bytes(16)),'email_id'=>$email?:$linkedMail['id'],'expected_revision'=>$rev,'title'=>$name,
        'note'=>'','assignee_id'=>$who,'due_local'=>$when,'reminder_local'=>'','timezone'=>$zone,
    ])['id'];
};
$now=time();
$late=$taskFor('Queue overdue',2,$local($now-1800));
$today=$taskFor('Queue due today',2,$local($now+600));
$upcoming=$taskFor('Queue upcoming',2,$local($now+172800),$secondProduction,$otherMail['id'],1);
$undated=$taskFor('Queue no date',2);
$unassigned=$taskFor('Queue unassigned',0);
$mine=$ids($queue(2));
yes(in_array($late,$mine,true)&&in_array($upcoming,$mine,true)&&!in_array($unassigned,$mine,true),'My Production Tasks uses the current assignee across productions');
yes(in_array($late,$ids($queue(2,'overdue')),true)&&!in_array($today,$ids($queue(2,'overdue')),true),'overdue depends on the actual due time');
yes(in_array($today,$ids($queue(2,'today')),true)&&!in_array($late,$ids($queue(2,'today')),true),'Due today uses the selected timezone and leaves overdue tasks in their own view');
yes(in_array($upcoming,$ids($queue(2,'upcoming')),true)&&in_array($undated,$ids($queue(2,'unscheduled')),true),'upcoming and undated work appears in the right task views');
yes(in_array($unassigned,$ids($queue(1,'unassigned',$pid)),true)&&!in_array($upcoming,$ids($queue(1,'open',$pid)),true),'the owner sees unassigned work on the selected Team Tasks desk');
no(fn()=>$queue(2,'open',$pid),403,'a member cannot open the owner’s Team Tasks');
no(fn()=>$queue(4,'open',$pid),404,'an outsider cannot read a team queue');
yes($queue(3)['items']===[]&&$queue(4)['items']===[],'viewers and outsiders receive no production tasks assigned to someone else');

$call(2,'task_status',['id'=>$today,'expected_revision'=>1,'completed'=>true]);
yes(in_array($today,$ids($queue(2,'completed')),true)&&!in_array($today,$ids($queue(2,'open')),true),'both queue views use the same durable task status');
$call(2,'task_status',['id'=>$today,'expected_revision'=>2,'completed'=>false]);
yes(in_array($today,$ids($queue(1,'today',$pid)),true),'the team queue sees a reopened task without a duplicate record');

$privateStory=$linkedMail['folder_id'];
$storyView=$call(1,'node_read',['id'=>$privateStory])['node'];
$call(1,'node_edit',['id'=>$privateStory,'expected_revision'=>$storyView['revision'],'title'=>'','note'=>'','shared'=>false]);
$rows=array_column($queue(2,'overdue')['items'],null,'id');
yes($rows[$late]['email_id']===$linkedMail['id']&&$rows[$late]['story_id']===null,'a visible task exposes links only to sources the assignee can still open');
$call(1,'node_edit',['id'=>$privateStory,'expected_revision'=>$storyView['revision']+1,'title'=>'','note'=>'','shared'=>true]);

$extra=[];
for($i=0;$i<29;$i++)$extra[]=$taskFor('Queue pagination '.$i,2);
$first=$queue(2,'unscheduled');
$next=$queue(2,'unscheduled',null,$first['next_cursor']);
yes(count($first['items'])===25&&count($next['items'])>=5&&!array_intersect($ids($first),$ids($next))&&
    !array_diff($extra,array_merge($ids($first),$ids($next))),'the real SQL cursor visits both pages in stable order');
no(fn()=>$queue(1,'unscheduled',null,$first['next_cursor']),409,'a task page cannot move to another account');
no(fn()=>$queue(2,'today',null,$first['next_cursor']),409,'a task page cannot move to another filter');
no(fn()=>$queue(2,'open',null,'invalid'),422,'the queue rejects malformed cursors');
yes($GLOBALS['email_http_calls']===$startCalls+1,'task lists, filters and status changes perform no Gmail requests after the test source is attached');

$act(1,$secondProduction,'member_remove',['user_id'=>2,'expected_revision'=>1]);
yes(!in_array($upcoming,$ids($queue(2,'upcoming')),true)&&in_array($upcoming,$ids($queue(1,'unassigned',$secondProduction)),true),'membership removal updates My and Team Tasks on their next read');
