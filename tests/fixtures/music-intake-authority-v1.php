<?php
declare(strict_types=1);

/**
 * Import the canonical permission readers into the existing isolated metadata
 * host. Only the public has_permission name is adapted: the host already owns
 * that entry point and delegates it to this exact production implementation.
 */
function music_intake_authority_load_permissions_v1(): void
{
    if(function_exists('music_intake_authority_has_permission_v1'))return;
    $source=file_get_contents(dirname(__DIR__,2).'/includes/permissions.php');
    foreach(['permission_current_read_suffix_v1','user_roles','valid_role','user_account_types_for_user_id','user_roles_for_user',
        'permission_catalog','permissions_schema_ready','default_role_permissions','role_has_permission','has_permission'] as $name){
        if(!preg_match('/^function '.preg_quote($name,'/').'\([^\n]*\n?\s*\{[\s\S]*?^\}/m',$source,$match))throw new RuntimeException('Missing canonical permission helper: '.$name);
        $definition=$match[0];
        if($name==='has_permission')$definition=preg_replace('/^function has_permission\(/','function music_intake_authority_has_permission_v1(',$definition,1);
        elseif(function_exists($name))throw new RuntimeException('The authority fixture must use the canonical helper: '.$name);
        eval($definition);
    }
    $GLOBALS['musicSongTestPermissionResolver']=static fn(string $permission,?array $user):bool=>music_intake_authority_has_permission_v1($permission,$user);
}

function music_intake_authority_seed_v1(PDO $pdo): void
{
    $pdo->exec('CREATE TABLE permissions(permission_key VARCHAR(120) PRIMARY KEY)');
    $pdo->exec('CREATE TABLE role_permissions(role VARCHAR(32) NOT NULL,permission_key VARCHAR(120) NOT NULL,PRIMARY KEY(role,permission_key))');
    $pdo->exec("INSERT INTO permissions(permission_key) VALUES('account.access'),('chat.access')");
    foreach(['artist','manager','producer'] as $role){
        foreach(['account.access','chat.access'] as $permission)$pdo->prepare('INSERT INTO role_permissions(role,permission_key) VALUES(?,?)')->execute([$role,$permission]);
    }
    $pdo->exec("UPDATE users SET role='artist' WHERE id IN(11,14)");
    $pdo->exec("UPDATE users SET role='manager' WHERE id=12");
    $pdo->exec("UPDATE users SET role='producer' WHERE id=13");
}

/** Disposable HTTP fixture fault, never loaded by the application. */
class MusicIntakeAuthorityHttpStatementV1 extends PDOStatement
{
    protected function __construct(){}
    public function execute(?array $params=null): bool
    {
        $plan=STONEFELLOW_ROOT.'/intake-authority-revoke.json';
        if(PHP_SAPI==='cli-server'&&is_file($plan)){
            $input=json_decode((string)file_get_contents($plan),true,8,JSON_THROW_ON_ERROR);
            $route=parse_url((string)($_SERVER['REQUEST_URI']??''),PHP_URL_PATH);
            $matches=match($input['boundary']??'before-lock'){
                'intake-page'=>$route==='/music-intake.php'&&str_starts_with($this->queryString,'SELECT a.*,(SELECT COUNT(*) FROM artist_catalog_tracks_v181'),
                'project-page'=>$route==='/music-project-import.php'&&str_contains($this->queryString,'FROM track_projects p'),
                default=>db()->inTransaction()&&(bool)preg_match('/\ASELECT id FROM artist_workspaces_v181 WHERE id=\?\s*(?:FOR UPDATE)?\z/D',$this->queryString),
            };
            if(!$matches)return parent::execute($params);
            unlink($plan);
            $writer=new PDO('sqlite:'.STONEFELLOW_ROOT.'/data.sqlite',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_TIMEOUT=>1]);
            $writer->beginTransaction();
            $writer->prepare("DELETE FROM role_permissions WHERE role=? AND permission_key='account.access'")->execute([$input['role']]);
            $writer->commit();
            file_put_contents(STONEFELLOW_ROOT.'/intake-authority-revoked.json',json_encode([
                'independent_connection'=>true,'committed'=>true,'primary_in_transaction'=>db()->inTransaction(),
                'before_sql'=>$this->queryString,'role'=>$input['role'],'boundary'=>$input['boundary']??'before-lock',
            ],JSON_THROW_ON_ERROR));
        }
        return parent::execute($params);
    }
}
