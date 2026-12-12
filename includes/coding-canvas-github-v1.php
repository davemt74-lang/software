<?php
declare(strict_types=1);
require_once __DIR__.'/agent-connection-github-v1.php';
require_once __DIR__.'/coding-canvas-store-v1.php';

function vp3_canvas_github_key_v1(int $owner,int $agent,string $id,int $revision):string
{return 'canvas_github_v1.'.$owner.'.'.$agent.'.'.$id.'.'.$revision;}
function vp3_canvas_github_exact_v1(PDO $pdo,array $actor,int $agent,string $id,int $revision,string $hash,bool $manage=false):array
{
    $actor=vp3_github_user_v1($pdo,$actor);
    try{vp3_coding_canvas_authority_v1($pdo,$actor,$agent,$manage);}catch(RuntimeException $error){if($error instanceof PDOException||$error->getCode()!==0)throw $error;throw new Vp3DevelopmentGitHubErrorV1('This Canvas Agent is unavailable.',403);}
    $row=vp3_coding_canvas_require_row_v1($pdo,(int)$actor['id'],$agent,vp3_coding_canvas_id_v1($id));
    $details=vp3_coding_canvas_details_v1($pdo,$row,$revision);
    if(!preg_match('/\A[a-f0-9]{64}\z/D',$hash)||!hash_equals($details['revision']['source_hash']??'',$hash))throw new Vp3DevelopmentGitHubErrorV1('The Canvas source changed. Reopen this version.',409);
    return $details;
}
function vp3_canvas_github_context_v1(PDO $pdo,array $actor,int $agent,string $id,int $revision,string $hash):array
{
    vp3_canvas_github_exact_v1($pdo,$actor,$agent,$id,$revision,$hash);$saved=vp3_github_setting_v1($pdo,vp3_canvas_github_key_v1((int)$actor['id'],$agent,$id,$revision));
    $result=['binding'=>null,'expected'=>hash('sha256',json_encode($saved,JSON_THROW_ON_ERROR)),'repositories'=>[],'connected'=>false,'code_read'=>false];
    try{$ctx=vp3_github_grant_v1($pdo,$actor);$result['repositories']=$ctx['policy']['repositories'];$result['connected']=true;$result['code_read']=$ctx['policy']['code_read'];
        if($saved&&hash_equals($saved['grant_stamp']??'',$ctx['stamp'])&&in_array($saved['repository_id'],array_column($ctx['policy']['repositories'],'id'),true)){
            unset($saved['grant_stamp']);$result['binding']=$saved;
        }
    }catch(Vp3DevelopmentGitHubErrorV1){}
    return $result;
}
function vp3_canvas_github_save_v1(PDO $pdo,array $actor,int $agent,string $id,int $revision,string $hash,string $expected,?int $repository,string $branch='',?callable $http=null,?string $reviewedCommit=null):array
{
    vp3_canvas_github_exact_v1($pdo,$actor,$agent,$id,$revision,$hash,true);$next=[];$ctx=null;
    if($repository!==null){
        if($repository<1||strlen($branch)>180||$branch===''||preg_match('/[\x00-\x20\\\\~^:?*\[\]]/',$branch)||str_contains($branch,'..')||str_contains($branch,'@{')||str_starts_with($branch,'/')||str_ends_with($branch,'/')||str_ends_with($branch,'.lock'))throw new Vp3DevelopmentGitHubErrorV1('Enter a valid repository branch.',422);
        $ctx=vp3_github_repo_access_v1($pdo,$actor,$repository,false,$http);$repo=$ctx['repository'];
        $remote=$ctx['client']->get('/repos/'.$repo['full_name'].'/branches/'.rawurlencode($branch));$commit=$remote['commit']['sha']??null;
        if(!is_string($commit)||!preg_match('/\A[a-f0-9]{40}\z/D',$commit)||($remote['name']??'')!==$branch)throw new Vp3DevelopmentGitHubErrorV1('The selected branch could not be verified.',409);
        $previous=vp3_canvas_github_context_v1($pdo,$actor,$agent,$id,$revision,$hash)['binding'];
        $refresh=$previous&&$previous['repository_id']===$repository&&$previous['branch']===$branch&&$previous['commit']!==$commit;
        if(($refresh||$reviewedCommit!==null)&&!hash_equals($commit,$reviewedCommit??''))
            throw new Vp3DevelopmentGitHubErrorV1('The branch moved. Check the branch and review its latest commit before updating the pin.',409);
        $next=['repository_id'=>$repository,'repository'=>$repo['full_name'],'branch'=>$branch,'commit'=>$commit,'canvas_source_hash'=>$hash,
            'grant_stamp'=>$ctx['stamp'],'attached_at'=>gmdate(DATE_ATOM),'url'=>'https://github.com/'.$repo['full_name'].'/tree/'.$commit];
    }
    $owner=(int)$actor['id'];$key=vp3_canvas_github_key_v1($owner,$agent,$id,$revision);
    section12_owner_transaction($pdo,$owner,static function()use($pdo,$actor,$agent,$id,$revision,$hash,$expected,$ctx,$next,$key):void{
        vp3_canvas_github_exact_v1($pdo,$actor,$agent,$id,$revision,$hash,true);$saved=vp3_github_setting_v1($pdo,$key);
        if(!hash_equals(hash('sha256',json_encode($saved,JSON_THROW_ON_ERROR)),$expected))throw new Vp3DevelopmentGitHubErrorV1('This Canvas repository link changed. Reload it first.',409);
        if($ctx){$current=vp3_github_grant_v1($pdo,$actor,$ctx['policy']['revision']);if(!hash_equals($ctx['stamp'],$current['stamp']))throw new Vp3DevelopmentGitHubErrorV1('GitHub access changed.',409);}
        vp3_github_save_setting_v1($pdo,$key,$next);
    });return vp3_canvas_github_context_v1($pdo,$actor,$agent,$id,$revision,$hash);
}
/** Compare the selected branch to its immutable pin, with no change to that pin. */
function vp3_canvas_github_compare_v1(PDO $pdo,array $actor,int $agent,string $id,int $revision,string $hash,string $expected,?callable $http=null):array
{
    $context=vp3_canvas_github_context_v1($pdo,$actor,$agent,$id,$revision,$hash);
    $b=$context['binding'];
    if(!$b||!hash_equals($context['expected'],$expected))
        throw new Vp3DevelopmentGitHubErrorV1('Reopen the current repository link.',409);
    $ctx=vp3_github_repo_access_v1($pdo,$actor,$b['repository_id'],false,$http);
    if($ctx['repository']['full_name']!==$b['repository'])
        throw new Vp3DevelopmentGitHubErrorV1('The repository was renamed. Reattach it before continuing.',409);
    $remote=$ctx['client']->get('/repos/'.$b['repository'].'/branches/'.rawurlencode($b['branch']));
    $head=$remote['commit']['sha']??null;
    if(!is_string($head)||!preg_match('/\A[a-f0-9]{40}\z/D',$head)||($remote['name']??'')!==$b['branch'])
        throw new Vp3DevelopmentGitHubErrorV1('The selected branch could not be verified.',409);
    $after=vp3_canvas_github_context_v1($pdo,$actor,$agent,$id,$revision,$hash);
    if(!$after['binding']||!hash_equals($expected,$after['expected']))
        throw new Vp3DevelopmentGitHubErrorV1('The repository link or permission changed. Reload it.',409);
    return ['repository'=>$b['repository'],'branch'=>$b['branch'],'commit'=>$b['commit'],'head'=>$head,'moved'=>$head!==$b['commit']];
}

function vp3_canvas_github_preview_v1(PDO $pdo,array $actor,int $agent,string $id,int $revision,string $hash,string $expected,string $path,?callable $http=null):array
{
    $context=vp3_canvas_github_context_v1($pdo,$actor,$agent,$id,$revision,$hash);$binding=$context['binding'];
    if(!$binding||!hash_equals($context['expected'],$expected))throw new Vp3DevelopmentGitHubErrorV1('Reopen the current repository link.',409);
    if($path===''||strlen($path)>200||str_starts_with($path,'/')||preg_match('/[\x00-\x1f\\\\]/',$path)||array_intersect(explode('/',$path),['.','..','']))throw new Vp3DevelopmentGitHubErrorV1('Enter a relative source-file path.',422);
    $ctx=vp3_github_repo_access_v1($pdo,$actor,$binding['repository_id'],true,$http);
    if($ctx['repository']['full_name']!==$binding['repository'])throw new Vp3DevelopmentGitHubErrorV1('The repository name changed. Reattach it.',409);
    $resource='/repos/'.$binding['repository'].'/contents/'.implode('/',array_map('rawurlencode',explode('/',$path))).'?ref='.$binding['commit'];
    $file=$ctx['client']->get($resource);$content=($file['encoding']??'')==='base64'&&is_string($file['content']??null)?base64_decode(str_replace(["\n","\r"],'',$file['content']),true):false;
    if(($file['type']??'')!=='file'||!is_int($file['size']??null)||$file['size']>40000||$content===false||strlen($content)!==$file['size']||str_contains($content,"\0")||!mb_check_encoding($content,'UTF-8'))throw new Vp3DevelopmentGitHubErrorV1('Preview supports UTF-8 source files up to 40 KB.',422);
    $after=vp3_canvas_github_context_v1($pdo,$actor,$agent,$id,$revision,$hash);vp3_github_grant_v1($pdo,$actor,$ctx['policy']['revision']);
    if(!$after['binding']||!hash_equals($expected,$after['expected']))throw new Vp3DevelopmentGitHubErrorV1('The repository link changed during this read.',409);
    return ['path'=>$path,'content'=>$content,'commit'=>$binding['commit'],'repository'=>$binding['repository'],'untrusted'=>true];
}
