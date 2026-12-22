<?php
declare(strict_types=1);

require_once __DIR__.'/agent-artist-research-v1.php';

/** Recover only quotes preserved by the original public research collector. The caller owns receipt and scope verification. */
function vp3_initiative_research_artifact_v1(array $toolResult): ?array
{
    $research=vp3_initiative_research_tool_result_v1($toolResult);
    if(($research['output']['status']??null)!=='read_complete')return null;
    [$heading,$lines]=array_pad(explode("\n\n",$research['draft'],3),2,'');
    $prefix='Public source excerpts for ';
    if(!str_starts_with($heading,$prefix)||strpbrk($heading,"\r\n")!==false||strlen($heading)<=strlen($prefix))return null;
    $topic=$research['output']['public_topic']??null;
    if($topic!==null&&$heading!==$prefix.$topic)return null;

    $sources=[];
    foreach($research['sources'] as $source)$sources[$source['title']][]=$source;
    $facts=[];$seen=[];
    foreach(array_slice(explode("\n",$lines),0,4) as $line){
        if(!str_starts_with($line,'“'))continue;
        $matches=[];
        foreach($sources as $title=>$candidates){
            $suffix='” — '.$title;
            if(!str_ends_with($line,$suffix))continue;
            $quote=substr($line,strlen('“'),-strlen($suffix));
            if(mb_strlen($quote)<12||vp3_artist_research_text_v1($quote,220)!==$quote
                ||preg_match('~https?://|[<>]~iu',$quote)!==0)continue;
            foreach($candidates as $source)$matches[]=[$quote,$source];
        }
        if(count($matches)!==1)continue;
        [$quote,$source]=$matches[0];
        if($source['coverage']!=='page_excerpt'||isset($seen[$quote]))continue;
        $seen[$quote]=true;
        $facts[]=['quote'=>$quote,'source_title'=>$source['title'],'source_url'=>$source['url']];
    }
    if(!$facts)return null;
    return ['artifact_type'=>'public_research_excerpts','checked_at'=>$research['output']['checked_at'],'facts'=>$facts];
}
/** The search receipt describes the operation. Only evidence recovered from a verified
 * page can support a quotation. Two copies of one excerpt count as one observation.
 */
function vp3_research_evidence_review_v5(array $research):array
{
    $opened=[];$leads=0;
    foreach($research['sources'] as $source){
        if($source['coverage']==='page_excerpt')$opened[$source['url']]=$source['evidence_hash'];
        else ++$leads;
    }
    $artifact=vp3_initiative_research_artifact_v1($research);
    $passages=[];
    foreach($artifact['facts']??[] as $fact){
        $digest=$opened[$fact['source_url']]??null;
        if($digest!==null)$passages[$digest]=true;
    }
    $state=match(true){
        (bool)$passages=>'quoted',
        (bool)$opened=>'page_without_quote',
        $leads>0=>'leads_only',
        default=>'no_evidence',
    };
    return ['page_excerpts'=>count($opened),'search_leads'=>$leads,'distinct_excerpts'=>count($passages),
        'verification'=>$state,'source_date'=>'unknown','next_check'=>match($state){
            'quoted'=>'Compare the original passage, publication date and scope with the specific claim. Keep conflicting evidence.',
            'page_without_quote'=>'Find the exact supporting words in an opened original page.',
            'leads_only'=>'Open an original page and locate the supporting passage before relying on these links.',
            default=>'Check for a current primary source before drawing a conclusion.',
        }];
}
