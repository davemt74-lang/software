<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/includes/agent-artist-research-v1.php';

$checks=0;
function research_brief_check(bool $value,string $label): void
{
    if(!$value)throw new RuntimeException('FAIL '.$label);
    ++$GLOBALS['checks'];echo 'PASS '.$label.PHP_EOL;
}
$pdo=new PDO('sqlite::memory:');$plan=['mode'=>'direct','artist'=>'Dawn Ensemble','location'=>'Phoenix','focus'=>'overview'];
$searches=[];$reads=[];$models=0;$authorityChecks=0;
$authority=static function()use(&$authorityChecks):void{++$authorityChecks;};
$keys=['news','shows','merch','videos'];
$quotes=['news'=>'A new recording was announced in the artist public release notes.',
    'shows'=>'The venue calendar lists a performance with current event details.',
    'merch'=>'The artist shop lists the available recordings and merchandise.',
    'videos'=>'The channel describes this video as a live performance recording.'];
$transport=[
    'search'=>static function(string $query,int $limit,int $timeout)use(&$searches,$keys):array{
        $key=$keys[count($searches)];$searches[$key]=$query;
        research_brief_check($limit===6&&$timeout===3,'overview discovery remains bounded for '.$key);
        return ['ok'=>true,'results'=>[['url'=>'https://artist.example/'.$key,'title'=>'Public '.$key.' source'],
            ['url'=>'https://artist.example/'.$key.'/second','title'=>'Another '.$key.' lead']]];
    },
    'request'=>static function(string $url,array $domains,callable $charge,mixed $transport,int $timeout)use(&$reads,$quotes):array{
        $key=basename($url);$reads[]=$key;$charge();
        research_brief_check($domains===['artist.example']&&$timeout===3,'page request remains pinned and bounded for '.$key);
        return ['status'=>200,'content_type'=>'text/plain','body'=>$quotes[$key].' More context is available on this controlled public page.'];
    },
    'model'=>static function(string $prompt,string $protocol)use(&$models,$quotes):string{
        ++$models;$input=json_decode($prompt,true,16,JSON_THROW_ON_ERROR);
        research_brief_check($protocol==='vp3.artist-research.v1'&&count($input['sources'])===4,'one governed synthesis sees the four fetched excerpts');
        $findings=[];foreach($input['sources'] as $source){
            $quote=array_values(array_filter($quotes,static fn(string $quote):bool=>str_contains($source['excerpt'],$quote)))[0];
            $findings[]=['source'=>$source['source'],'quote'=>$quote];
        }
        return json_encode(['findings'=>$findings],JSON_THROW_ON_ERROR);
    },
];
$result=vp3_public_research_collect_v1($pdo,['id'=>1],17,$plan,$authority,$transport);
research_brief_check(array_keys($searches)===$keys&&$reads===$keys&&$models===1&&$authorityChecks>=18,'overview covers each requested area once within one bounded collection');
research_brief_check(count($result['sources'])===6&&vp3_public_research_result_valid_v1($result,'artist'),'six-source bound and ordinary canonical result validation remain intact');
$brief=$result['brief'];
research_brief_check(array_column($brief['sections'],'key')===$keys&&array_column($brief['sections'],'coverage')===array_fill(0,4,'page_excerpt'),'brief discloses actual page coverage for every overview area');
foreach($brief['sections'] as $section){
    research_brief_check(count($section['findings'])===1&&$section['findings'][0]['quote']===$quotes[$section['key']]
        &&str_contains($result['answer'],'“'.$section['findings'][0]['quote'].'”'),'brief finding remains the exact attributed canonical draft excerpt for '.$section['key']);
}
research_brief_check(count($brief['next_steps'])===4&&count($brief['limitations'])===2,'source-linked next steps and timing/search limits are explicit');
research_brief_check(str_starts_with($result['answer'],'Public source excerpts for Dawn Ensemble'),'existing excerpt artifact heading and body shape are preserved');

$source='native-artist-interest:'.hash('sha256','dawn ensemble');
$tool=['draft'=>$result['answer'],'sources'=>$result['sources'],
    'tool_receipt'=>vp3_tool_receipt_v1('artist.research','search','read_complete','',0,6),
    'output'=>['type'=>'initiative_artist_research','status'=>'read_complete','reason'=>'','checked_at'=>$result['checked_at'],
        'source_ref'=>$source,'source_revision'=>str_repeat('a',64),'public_subject'=>$plan['artist'],'research_focus'=>'overview','brief_v1'=>$brief]];
$normalized=vp3_initiative_research_tool_result_v1($tool);
research_brief_check($normalized===$tool&&vp3_initiative_research_tool_result_v1($normalized)===$normalized,'new brief survives exact canonical normalization without changing the receipt');
$legacy=$tool;unset($legacy['output']['public_subject'],$legacy['output']['research_focus'],$legacy['output']['brief_v1']);
research_brief_check(vp3_initiative_research_tool_result_v1($legacy)===$legacy,'older canonical research without a brief remains valid');
$bad=$tool;$bad['output']['public_subject']='Another Artist';
research_brief_check(vp3_initiative_research_tool_result_v1($bad)===null,'a changed public subject cannot reuse the original interest source');
$bad=$tool;$bad['output']['brief_v1']['sections'][0]['findings'][0]['quote']='Tickets are guaranteed to be available at the venue today.';
research_brief_check(vp3_initiative_research_tool_result_v1($bad)===null,'a fabricated finding cannot enter the structured brief');
$bad=$tool;$bad['output']['brief_v1']['sections'][0]['findings'][0]['source']=$brief['sections'][1]['source_ids'][0];
research_brief_check(vp3_initiative_research_tool_result_v1($bad)===null,'a finding cannot silently move to another section or source');
$bad=$tool;$bad['output']['brief_v1']['next_steps'][0]['label']='I booked the show for you.';
research_brief_check(vp3_initiative_research_tool_result_v1($bad)===null,'a next-step label cannot claim an unperformed action');
$bad=$tool;$bad['output']['brief_v1']['checked_at']='2001-01-01T00:00:00Z';
research_brief_check(vp3_initiative_research_tool_result_v1($bad)===null,'brief timestamps must match the original evidence');
$bad=$tool;$bad['output']['brief_v1']['sections'][]=['coverage'=>'page_excerpt'];
research_brief_check(vp3_initiative_research_tool_result_v1($bad)===null,'malformed extra sections are rejected without being silently dropped');

$n=0;$partial=vp3_public_research_collect_v1($pdo,['id'=>1],17,$plan,$authority,[
    'search'=>static function()use(&$n):array{
        ++$n;if($n===1)return ['ok'=>false];if($n===2)return ['ok'=>true,'results'=>[]];
        return ['ok'=>true,'results'=>[['url'=>'https://artist.example/lead-'.$n,'title'=>'Public lead '.$n]]];
    },
    'request'=>static fn()=>['status'=>503,'content_type'=>'text/plain','body'=>'Unavailable'],
    'model'=>static function():string{throw new LogicException('No model is needed without opened page evidence.');},
]);
research_brief_check(vp3_public_research_result_valid_v1($partial,'artist')
    &&array_column($partial['brief']['sections'],'coverage')===['unavailable','no_matches','search_match','search_match'],
    'unavailable search, empty search and unopened search leads stay distinct');
research_brief_check(array_sum(array_map(static fn(array $section):int=>count($section['findings']),$partial['brief']['sections']))===0,
    'search-only leads never become verified page findings');
$topic=['mode'=>'direct','topic'=>'Public recording techniques'];$calls=0;
$empty=vp3_public_research_collect_v1($pdo,['id'=>1],17,$topic,$authority,['search'=>static function()use(&$calls):array{++$calls;return ['ok'=>true,'results'=>[]];}]);
research_brief_check($calls===1&&$empty['status']==='no_matches'&&vp3_public_research_result_valid_v1($empty,'topic')
    &&$empty['brief']['sections'][0]['coverage']==='no_matches'&&$empty['brief']['next_steps']===[],
    'an empty topic search has an honest useful empty brief without fake actions');
$pdo->beginTransaction();
try{vp3_public_research_collect_v1($pdo,['id'=>1],17,$topic,$authority,[]);throw new LogicException('Provider work accepted an open transaction.');}
catch(RuntimeException $error){research_brief_check($error->getCode()===503,'provider collection refuses an inherited database transaction');}
$pdo->rollBack();
echo 'MEDIA_RESEARCH_BRIEF_V1=PASS ('.$checks.' cases)'.PHP_EOL;
