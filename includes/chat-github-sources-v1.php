<?php
declare(strict_types=1);
require_once __DIR__.'/agent-github-specialist-v1.php';
if(!function_exists('vp3_specialist_management_access_v1'))require_once __DIR__.'/agent-specialist-management-v1.php';
require_once __DIR__.'/private-owner-chat-v1.php';

/** Current source authority is independent of phone settings and proactive updates. */
function vp3_chat_sources_github_grant_v1(PDO $pdo,array $scope,bool $background=false,bool $currentRead=false,?string $revision=null):array
{
    $private=vp3_private_owner_chat_scope_v1($pdo,$scope['user'],(int)$scope['agent_id'],(int)$scope['conversation_id'],$currentRead);
    if($currentRead){
        // This existing helper revalidates locked connection/App/policy rows; it
        // does not load native Phone code or require escalation/Phone tables.
        require_once __DIR__.'/agent-github-escalations-v1.php';
        $ctx=vp3_github_escalation_grant_v1($pdo,$private['user'],$revision,true);
    }else $ctx=vp3_github_grant_v1($pdo,$private['user'],$revision);
    if(empty($ctx['policy']['agent_read'])||$background&&empty($ctx['policy']['updates']))
        throw new Vp3DevelopmentGitHubErrorV1($background?'Enable GitHub updates and Agent reading before watching these PRs.':'Enable GitHub Agent reading to select PR sources.',403);
    $access=vp3_specialist_management_access_v1($pdo,$ctx['user'],'github',$background);
    if(empty($access['allowed']))throw new Vp3DevelopmentGitHubErrorV1('The GitHub specialist is unavailable for this request.',403);
    return $ctx+['scope'=>$private];
}

function vp3_chat_sources_github_repository_v1(array $ctx,int $id):array
{
    foreach($ctx['policy']['repositories']??[] as $repository)if((int)($repository['id']??0)===$id&&$id>0)return $repository;
    throw new Vp3DevelopmentGitHubErrorV1('This repository is no longer permitted.',403);
}

function vp3_chat_sources_github_authority_v1(PDO $pdo,array $scope,array $origin,bool $currentRead=false):array
{
    if(($origin['kind']??null)!=='github_pr'||!is_int($origin['repository_id']??null)||!is_int($origin['installation_id']??null)
        ||!is_int($origin['number']??null)||$origin['number']<1||$origin['number']>2147483647
        ||!is_string($origin['grant_stamp']??null)||preg_match('/\A[a-f0-9]{64}\z/D',$origin['grant_stamp'])!==1)
        throw new Vp3DevelopmentGitHubErrorV1('Choose a valid reviewed GitHub source.',422);
    $ctx=vp3_chat_sources_github_grant_v1($pdo,$scope,false,$currentRead);
    $repo=vp3_chat_sources_github_repository_v1($ctx,$origin['repository_id']);
    if(!hash_equals($origin['grant_stamp'],$ctx['stamp'])||(int)$repo['installation_id']!==$origin['installation_id'])
        throw new Vp3DevelopmentGitHubErrorV1('GitHub source access changed. Review this selection again.',409);
    return $ctx+['repository'=>$repo];
}

/** One batch shares its absolute deadline and repository verification across PRs. */
final class Vp3ChatGitHubReadBatchV1
{
    private array $repositories=[];
    private float $deadline;
    private $http;
    public function __construct(private PDO $pdo,private array $scope,?callable $http=null,?float $deadline=null)
    {
        $this->deadline=min($deadline??microtime(true)+30,microtime(true)+30);
        $transport=$http??'vp3_dev_pr_http_v1';
        $this->http=function(string $path,string $token,int $timeout)use($transport):array{
            $left=(int)(($this->deadline-microtime(true))*1000);
            if($left<150)throw new Vp3DevelopmentGitHubErrorV1('GitHub verification reached its time limit. Your selection is kept.',503);
            return $transport($path,$token,min($timeout,$left));
        };
    }
    public function context(int $repository):array
    {
        if($this->pdo->inTransaction())throw new LogicException('Verify GitHub sources outside a database transaction.');
        if(microtime(true)>=$this->deadline)throw new Vp3DevelopmentGitHubErrorV1('GitHub verification reached its time limit. Your selection is kept.',503);
        if(isset($this->repositories[$repository]))return $this->repositories[$repository];
        $ctx=vp3_chat_sources_github_grant_v1($this->pdo,$this->scope);
        vp3_chat_sources_github_repository_v1($ctx,$repository);
        $backoff=vp3_github_setting_v1($this->pdo,'agent_github_watch_backoff_v1.'.(int)$ctx['user']['id']);
        if(hash_equals((string)($backoff['stamp']??''),$ctx['stamp'])&&(int)($backoff['until']??0)>time())
            throw new Vp3DevelopmentGitHubErrorV1('GitHub requests are paused until the provider permits another check.',429,(int)$backoff['until']-time());
        if((int)($ctx['row']['access_expires_at']??0)>0&&(int)$ctx['row']['access_expires_at']<=time()+60&&$this->deadline-microtime(true)<12.2)
            throw new Vp3DevelopmentGitHubErrorV1('There is not enough time to refresh GitHub access. Your selection is kept.',503);
        try{$verified=vp3_github_repo_access_v1($this->pdo,$ctx['user'],$repository,false,$this->http);}
        catch(Vp3DevelopmentGitHubErrorV1 $error){$this->backoff($ctx,$error);throw $error;}
        if(!hash_equals($ctx['stamp'],$verified['stamp']))throw new Vp3DevelopmentGitHubErrorV1('GitHub access changed during verification.',409);
        return $this->repositories[$repository]=$verified;
    }
    public function read(array $origin):array
    {
        $authority=vp3_chat_sources_github_authority_v1($this->pdo,$this->scope,$origin);
        $ctx=$this->context($origin['repository_id']);
        if(!hash_equals($ctx['stamp'],$authority['stamp']))throw new Vp3DevelopmentGitHubErrorV1('GitHub access changed during verification.',409);
        try{$record=vp3_github_fetch_pr_v1($ctx,$origin['number']);}
        catch(Vp3DevelopmentGitHubErrorV1 $error){$this->backoff($ctx,$error);throw $error;}
        vp3_chat_sources_github_authority_v1($this->pdo,$this->scope,$origin);
        return $record;
    }
    public function backoff(array $ctx,Vp3DevelopmentGitHubErrorV1 $error):void
    {
        if($error->getCode()!==429)return;
        $owner=(int)$ctx['user']['id'];$until=time()+min(86400,max(60,$error->retryAfter));
        section12_owner_transaction($this->pdo,$owner,function()use($ctx,$owner,$until):void{
            $current=vp3_chat_sources_github_grant_v1($this->pdo,$this->scope,false,true);
            if(!hash_equals($ctx['stamp'],$current['stamp']))return;
            $old=vp3_github_setting_v1($this->pdo,'agent_github_watch_backoff_v1.'.$owner);
            if(hash_equals((string)($old['stamp']??''),$ctx['stamp']))$until=max($until,(int)($old['until']??0));
            vp3_github_save_setting_v1($this->pdo,'agent_github_watch_backoff_v1.'.$owner,['stamp'=>$ctx['stamp'],'until'=>$until]);
        });
    }
}

function vp3_chat_sources_github_repositories_v1(PDO $pdo,array $scope,string $query=''):array
{
    $query=trim($query);if(mb_strlen($query)>120)throw new DomainException('Search repository names using up to 120 characters.',422);
    try{$ctx=vp3_chat_sources_github_grant_v1($pdo,$scope);}
    catch(Vp3DevelopmentGitHubErrorV1){return ['available'=>false,'reason'=>'github_unavailable','repositories'=>[],
        'default_repository_id'=>null,'github_revision'=>null,'coverage'=>'unconfigured','truncated'=>false];}
    $all=$ctx['policy']['repositories']??[];$filtered=array_values(array_filter($all,static fn($r)=>$query===''||mb_stripos((string)$r['full_name'],$query)!==false));
    $rows=array_map(static fn($r)=>['id'=>(int)$r['id'],'full_name'=>$r['full_name'],'installation_id'=>(int)$r['installation_id']],array_slice($filtered,0,20));
    return ['available'=>true,'reason'=>'ready','repositories'=>$rows,'default_repository_id'=>count($all)===1?(int)$all[0]['id']:null,
        'github_revision'=>$ctx['policy']['revision'],'coverage'=>count($filtered)>20?'partial':'ready','truncated'=>count($filtered)>20];
}

function vp3_chat_sources_github_origin_v1(array $ctx,int $number):array
{
    return ['kind'=>'github_pr','grant_stamp'=>$ctx['stamp'],'repository_id'=>(int)$ctx['repository']['id'],
        'installation_id'=>(int)$ctx['repository']['installation_id'],'number'=>$number];
}

function vp3_chat_sources_github_list_v1(PDO $pdo,array $scope,int $repository,string $query='',?string $cursor=null,?callable $http=null,?float $deadline=null):array
{
    $query=trim($query);if(mb_strlen($query)>120||preg_match('/[\p{C}"\\\\:]/u',$query))throw new DomainException('Search by title words or a PR number.',422);
    $batch=new Vp3ChatGitHubReadBatchV1($pdo,$scope,$http,$deadline);$ctx=$batch->context($repository);$repo=$ctx['repository']['full_name'];$page=1;
    if($cursor!==null&&$cursor!==''){
        $saved=vp3_chat_sources_open_v1($scope,'github-page',$cursor);
        if(($saved['repository_id']??null)!==$repository||($saved['query']??null)!==$query||($saved['grant_stamp']??null)!==$ctx['stamp']
            ||!is_int($saved['page']??null)||$saved['page']<1||$saved['page']>100)throw new DomainException('Restart this PR search.',409);
        $page=$saved['page'];
    }
    $partial=false;$next=null;$search=false;
    try{
        if(preg_match('/\A#?([1-9][0-9]{0,9})\z/D',$query,$match)){
            if((int)$match[1]>2147483647)throw new DomainException('Choose a valid PR number.',422);
            try{$rows=[$ctx['client']->get('/repos/'.$repo.'/pulls/'.(int)$match[1])];}
            catch(Vp3DevelopmentGitHubErrorV1 $e){if($e->getCode()!==404)throw $e;$rows=[];}
        }elseif($query===''){
            $rows=$ctx['client']->get('/repos/'.$repo.'/pulls?state=all&sort=updated&direction=desc&per_page=10&page='.$page);
            if(!array_is_list($rows))throw new Vp3DevelopmentGitHubErrorV1('GitHub returned an incomplete PR list.',503);
            $next=count($rows)===10&&$page<100?$page+1:null;$partial=$page===100&&count($rows)===10;
        }else{
            $search=true;$result=$ctx['client']->get('/search/issues?'.http_build_query(['q'=>'repo:'.$repo.' is:pull-request in:title "'.$query.'"',
                'sort'=>'updated','order'=>'desc','per_page'=>10,'page'=>$page],'','&',PHP_QUERY_RFC3986));
            if(!is_array($result['items']??null)||!array_is_list($result['items'])||!is_int($result['total_count']??null))
                throw new Vp3DevelopmentGitHubErrorV1('GitHub returned an incomplete PR search.',503);
            $rows=$result['items'];$partial=!empty($result['incomplete_results'])||$result['total_count']>1000;
            $next=count($rows)===10&&$page<100&&$page*10<$result['total_count']?$page+1:null;
        }
    }catch(Vp3DevelopmentGitHubErrorV1 $error){$batch->backoff($ctx,$error);throw $error;}
    $items=[];$seen=[];
    foreach(array_slice($rows,0,10) as $row){
        $number=$row['number']??null;$url='https://github.com/'.$repo.'/pull/'.(is_int($number)?$number:0);
        if(!is_int($number)||$number<1||$number>2147483647||isset($seen[$number])||$search&&!is_array($row['pull_request']??null)
            ||isset($row['html_url'])&&$row['html_url']!==$url||isset($row['base']['repo']['id'])&&(int)$row['base']['repo']['id']!==$repository)
            throw new Vp3DevelopmentGitHubErrorV1('A PR search result did not match the permitted repository.',503);
        $seen[$number]=true;$origin=vp3_chat_sources_github_origin_v1($ctx,$number);
        $state=!empty($row['merged_at'])||!empty($row['pull_request']['merged_at'])?'merged':(!empty($row['draft'])?'draft':(($row['state']??'open')==='closed'?'closed':'open'));
        $items[]=['key'=>'github_pr:'.$repository.':'.$number,'kind'=>'github_pr','title'=>vp3_dev_pr_text_v1($row['title']??'PR #'.$number,180),
            'from'=>vp3_dev_pr_text_v1($row['user']['login']??'',40),'received_at'=>'','snippet'=>$repo.' #'.$number.' · '.$state,
            'source_chat_id'=>$scope['conversation_id'],'source_chat_title'=>'This Chat','ref'=>vp3_chat_sources_token_v1($scope,'selection',$origin),
            'coverage'=>'not_read','attachment_count'=>0,'github'=>['repository_id'=>$repository,'repository'=>$repo,'number'=>$number,'state'=>$state]];
    }
    $current=vp3_chat_sources_github_grant_v1($pdo,$scope);
    if(!hash_equals($current['stamp'],$ctx['stamp']))throw new Vp3DevelopmentGitHubErrorV1('GitHub access changed. Restart this search.',409);
    return ['items'=>$items,'coverage'=>$partial?'partial':'ready','truncated'=>$partial,'github_revision'=>$ctx['policy']['revision'],
        'next_cursor'=>$next===null?null:vp3_chat_sources_token_v1($scope,'github-page',['repository_id'=>$repository,'query'=>$query,'grant_stamp'=>$ctx['stamp'],'page'=>$next])];
}

function vp3_chat_sources_github_record_v1(array $record):array
{
    unset($record['observed_at'],$record['observed_epoch']);
    foreach(['checks','workflows'] as $key)if(isset($record[$key]))usort($record[$key],static fn($a,$b)=>strcmp(json_encode($a,JSON_THROW_ON_ERROR),json_encode($b,JSON_THROW_ON_ERROR)));
    return $record;
}

function vp3_chat_sources_github_source_v1(PDO $pdo,array $scope,array $origin,?callable $http=null,?float $deadline=null,?Vp3ChatGitHubReadBatchV1 $batch=null):array
{
    $batch??=new Vp3ChatGitHubReadBatchV1($pdo,$scope,$http,$deadline);$record=vp3_chat_sources_github_record_v1($batch->read($origin));
    $text=json_encode($record,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);
    if(mb_strlen($text)>24000)throw new DomainException('This PR summary is too large for a reviewed source. Select a smaller source set.',422);
    return ['key'=>'github_pr:'.$origin['repository_id'].':'.$origin['number'],'kind'=>'github_pr','origin'=>$origin,
        'title'=>$record['title'],'from'=>$record['author'],'received_at'=>'','text'=>$text,'note'=>'','attachments'=>[],'included_reviews'=>[],
        'coverage'=>'metadata_only','coverage_detail'=>'PR metadata, head/base and bounded check/workflow summaries with a changes-requested flag. Code, diffs, comments, logs and full review text are not included. Passing checks do not establish merge readiness.',
        'revision'=>vp3_chat_sources_hash_v1($record),'github'=>['repository_id'=>$origin['repository_id'],'repository'=>$record['repository'],
            'number'=>$origin['number'],'head'=>$record['head'],'base_sha'=>$record['base_sha'],'state'=>$record['state'],'url'=>$record['url']]];
}
