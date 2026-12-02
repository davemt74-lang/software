<?php
declare(strict_types=1);

/** This module deliberately does not load GitHub grants, credentials or source projections. */
function vp3_admin_github_status_actor_v1(PDO $pdo,array $actor):array
{
    $signed=current_user();
    if(!$signed||(int)$signed['id']!==(int)($actor['id']??0))throw new RuntimeException('Current administrator access required.',403);
    $q=$pdo->prepare('SELECT * FROM users WHERE id=? AND is_active=1');$q->execute([(int)$actor['id']]);$live=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();
    if(!$live||!user_has_role('admin',$live,true)||!has_permission('admin.access',$live,true)||!has_permission('users.manage',$live,true)
        ||function_exists('vp3_participant_scope_v1')&&vp3_participant_scope_v1()!==null)throw new RuntimeException('Current administrator access required.',403);
    return $live;
}
function vp3_admin_github_connection_status_v1(PDO $pdo,array $actor,int $before=0):array
{
    if($before<0||$before>2147483647)throw new RuntimeException('Choose a valid user page.',422);
    vp3_admin_github_status_actor_v1($pdo,$actor);
    try{$pdo->query('SELECT owner_user_id,provider,status FROM agent_connections_v1 WHERE 1=0');}
    catch(PDOException){return ['available'=>false,'users'=>[],'next_before'=>null,'reason'=>'upgrade_required'];}
    $params=[];$where='';if($before>0){$where=' WHERE u.id<?';$params[]=$before;}
    $q=$pdo->prepare("SELECT u.id,u.display_name,c.status AS github_status FROM users u LEFT JOIN agent_connections_v1 c ON c.owner_user_id=u.id AND c.provider='github'".$where.' ORDER BY u.id DESC LIMIT 21');
    $q->execute($params);$rows=$q->fetchAll(PDO::FETCH_ASSOC);$q->closeCursor();$more=count($rows)>20;$rows=array_slice($rows,0,20);$out=[];
    foreach($rows as $row){$state=match($row['github_status']){'connected'=>'connected','disconnected',null=>'disconnected',default=>'reauthorize'};
        $out[]=['user_id'=>(int)$row['id'],'display_name'=>(string)($row['display_name']?:'User #'.$row['id']),'status'=>$state];}
    vp3_admin_github_status_actor_v1($pdo,$actor);
    return ['available'=>true,'users'=>$out,'next_before'=>$more?(int)end($rows)['id']:null,'reason'=>'ready',
        'meaning'=>'Saved connection status only. User GitHub identities, repositories, PRs, code, logs and Chat are private. Sharing is not enabled.'];
}
