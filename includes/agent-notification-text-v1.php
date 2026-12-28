<?php
declare(strict_types=1);
require_once __DIR__.'/phone-push-events-v1.php';

/** Formatting only. Callers first verify the saved post, current source and recipient.
 * Both installed workers accept at most 160 Unicode characters in the body. */
function vp3_alert_plain_v1(mixed $value,int $limit=160,bool $mailbox=false):string
{
    if(!is_string($value)||$value===''||$limit<2)return '';
    $text=html_entity_decode(mb_substr($value,0,1600),ENT_QUOTES|ENT_HTML5,'UTF-8');
    if($mailbox)$text=preg_replace('/<([^<>\s]+@[^<>\s]+)>/u','$1',$text)??'';
    $text=preg_replace('~\[([^\]\r\n]+)\]\([^)\r\n]+\)~u','$1',$text)??'';
    $text=preg_replace('~(?:https?://|www\.)\S+|(?:^|\s)/\S+\.php\S*~iu',' ',$text)??'';
    $text=preg_replace('/(?:^|\R)\s*(?:#{1,6}|[-*])\s+|[*\x60]{2,}/u',' ',$text)??'';
    $text=vp3_phone_push_caption_v1($text,1600);
    if(!$mailbox)$text=trim(preg_replace('/[\w.+-]+@[\w.-]+/u','',$text)??'');
    // Keep login codes and token-shaped strings off the lock screen.
    $text=preg_replace('/\b(?:Bearer\s+\S+|(?:sk-|gh[pousr]_)[\w-]{10,}|[a-f0-9]{32,})\b/i','[hidden]',$text)??'';
    if(vp3_alert_sensitive_v1($text))$text=vp3_alert_hide_code_v1($text);
    return vp3_phone_push_caption_v1($text,$limit);
}

function vp3_alert_sensitive_v1(string $text):bool
{
    return (bool)preg_match('/\b(?:otp|passcode|verification|one[ -]?time|security code|login code|sign[ -]?in code|2fa|authentication code|your code)\b/i',$text);
}

function vp3_alert_hide_code_v1(string $text):string
{
    return preg_replace('/(?<!\d)(?:\d[ -]?){3,7}\d(?!\d)/','[hidden]',$text)??'';
}

/** Lead with the actual question or decision. Drop repeated headings and duplicated summaries. */
function vp3_alert_lines_v1(string $label,array $lines):string
{
    $parts=[$label];
    foreach($lines as $line){
        $line=vp3_alert_plain_v1($line);
        if($line===''||mb_stripos(implode(' · ',$parts),$line)!==false)continue;
        if(count($parts)===1&&mb_stripos($line,$label.' · ')===0)$parts=[];
        $parts[]=$line;
        if(mb_strlen(implode(' · ',$parts))>=160)break;
    }
    return vp3_phone_push_caption_v1(implode(' · ',$parts),160);
}

/** Only the current authorized opportunity can supply a proposal. */
function vp3_alert_opportunity_v1(PDO $pdo,array $event,array $user):?string
{
    require_once __DIR__.'/agent-opportunity-board.php';
    $card=vp3_opportunity_event_card($pdo,$event,$user);
    if(!$card)return null;
    return vp3_alert_lines_v1('High priority',[$card['lead'],$card['objective'],$card['rationale']]);
}

/** Called after follow-through, authorization, current evidence and route checks. */
function vp3_alert_initiative_v1(array $loaded,string $role,bool $preview):string
{
    $goal=$loaded['goal'];
    $out=$loaded['context']['initiative_output']??[];
    $tool=$goal['tool']??'';
    $ref=$goal['primary']??'';
    $label=vp3_specialist_catalog_v1()[$role]['label']??'OB1';
    $draft=$loaded['message']['message']??'';
    $type=$out['type']??'';
    if($tool==='coordination.review'&&is_string($ref)&&str_starts_with($ref,'casual:starter-')){
        require_once __DIR__.'/agent-specialist-starters-v1.php';
        $example=VP3_SPECIALIST_STARTERS_V1[substr($ref,7)]??null;
        // Only a verbatim public onboarding question is safe without a private preview.
        if($example&&$example['specialist']===$role&&$example['question']===($out['question']??null)
            &&$draft===$example['question'])return vp3_alert_lines_v1($label,[$example['question']]);
    }
    $action=match($type){
        'initiative_image_concept'=>'Review an image concept before generation.',
        'initiative_chat_check_in'=>'A check-in question is waiting in Chat.',
        'initiative_youtube_offer'=>'Review a YouTube recommendation.',
        'initiative_starter_playlist'=>'A listening playlist is ready.',
        'initiative_brainstorm_report','initiative_brainstorm'=>'Review the proposed ideas and next steps.',
        'initiative_curiosity_analysis'=>'Review a new research finding.',
        'initiative_canvas'=>'Review a new Canvas draft.',
        'initiative_artist_research','initiative_topic_research'=>'Review the research findings and sources.',
        'initiative_coordination'=>match(true){
            $role==='annotation'=>match(true){
                str_starts_with($ref,'annotation:note:')=>'Review your saved note and the selected passage.',
                str_starts_with($ref,'annotation:email:')=>'Review a finding from your saved email annotation.',
                default=>'Review a finding from your saved page capture.',
            },
            ($out['question']??'')!==''=>'A question about a finding needs your input.',
            ($out['next_step']??'')!==''=>'Review the next step proposed for a finding.',
            default=>'A specialist report is ready for review.',
        },
        default=>match($tool){
            'work.prepare_private'=>'A private draft is ready for review.',
            'tasks.read','reminders.read'=>'Review your task and reminder summary.',
            'calendar.read'=>'Review your schedule.',
            'topic.research','artist.research'=>'Review the research findings.',
            'image.prepare'=>'Review an image concept.',
            'chat.check_in'=>'A check-in question is waiting in Chat.',
            default=>'Review a new result in Main Feed.',
        },
    };
    if(!$preview)return vp3_alert_lines_v1($label,[$action]);
    $question=$out['question']??'';
    $title=$out['title']??'';
    $summary=$out['summary']??'';
    $ideas=$out['ideas']??$out['opportunities']??[];
    $idea=is_array($ideas)?reset($ideas):null;
    $details=match($type){
        'initiative_coordination'=>$question!==''?[$question]:[$title,$summary,$out['next_step']??''],
        'initiative_brainstorm_report','initiative_brainstorm'=>[$idea['objective']??'',$idea['rationale']??''],
        'initiative_image_concept'=>['Review image concept',$out['prompt']??'',$out['purpose']??''],
        'initiative_canvas'=>[$out['proposal']['title']??'',$out['proposal']['prompt']??''],
        default=>[$question,$title,$summary,$out['next_step']??'',$draft],
    };
    $body=vp3_alert_lines_v1($label,$details);
    if($body===$label)$body=vp3_alert_lines_v1($label,[$draft]);
    return $body!==$label?$body:vp3_alert_lines_v1($label,[$action]);
}

/** Items come from the already validated Gmail card, never raw MIME or a new mailbox fetch. */
function vp3_alert_mail_preview_v1(array $items,int $total,bool $priority):string
{
    $first=$items[0];
    $flags=[];
    if($priority||!empty($first['important'])||!empty($first['triage']['alert']))$flags[]='Priority';
    if(($first['category']??null)==='reply')$flags[]='Reply';
    $prefix='Gmail · '.$total.' new email'.($total===1?'':'s').' · '.($flags?implode(' · ',$flags).' · ':'');
    $limit=min(count($items),$total,3);
    $rest=$total>$limit?' · +'.($total-$limit).' more':'';
    $space=160-mb_strlen($prefix.$rest)-3*($limit-1);
    $parts=[];
    foreach(array_slice($items,0,$limit) as $index=>$item){
        $budget=intdiv($space,$limit-$index);
        $from=vp3_alert_plain_v1($item['from']??'',min(54,intdiv($budget,2)),true)?:'Unknown sender';
        $subject=vp3_alert_plain_v1($item['subject']??'');
        if(vp3_alert_sensitive_v1($item['preview']??$item['summary']??''))$subject=vp3_alert_hide_code_v1($subject);
        $subject=vp3_phone_push_caption_v1($subject?:'(No subject)',max(2,$budget-mb_strlen($from)-3));
        $part=$from.' — '.$subject;
        $parts[]=$part;
        $space-=mb_strlen($part);
    }
    $body=$prefix.implode(' · ',$parts).$rest;
    if($limit===1){
        $due=$first['triage']['due_at']??$first['triage']['due_date']??'';
        $snippet=vp3_alert_plain_v1($first['preview']??$first['summary']??$first['triage']['reason']??'');
        if(vp3_alert_sensitive_v1($first['subject']??''))$snippet=vp3_alert_hide_code_v1($snippet);
        if(is_string($due)&&$due!=='')$body.=' · Due '.vp3_alert_plain_v1($due,32);
        if($snippet!==''&&mb_stripos($body,$snippet)===false)$body.=' · '.$snippet;
    }
    return vp3_phone_push_caption_v1($body,160);
}
