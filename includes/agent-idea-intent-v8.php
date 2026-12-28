<?php
declare(strict_types=1);

/**
 * Normalize the requested change and its target, independently of an explanation,
 * score or source revision. Keep qualifiers (names, negation, versions, numbers)
 * for unfamiliar objectives. A proposal cannot supply its own identity or priority.
 */
function vp3_idea_intent_v8(string $objective):array
{
    $text=mb_strtolower(trim($objective),'UTF-8');
    $text=preg_replace('/\b(?:album\s+art|sleeve|cover\s+(?:artwork|art|image|design))\b/u','cover',$text);
    $text=preg_replace('/\b(?:time\s*line|scheduling|dates?|timing|calendar|deadlines?|timetable)\b/u','schedule',$text);
    $text=preg_replace('/\b(?:loans?|borrowing|borrowed)\b/u','borrow',$text);
    $text=preg_replace('/\b(?:rentals?|renting|hire)\b/u','rent',$text);
    $words=preg_split('/[^\pL\pN]+/u',$text,-1,PREG_SPLIT_NO_EMPTY);
    $kind='proposal';
    foreach(['cancel','reschedule','borrow','lend','rent','buy','crop','render','approve','schedule','cover'] as $verb){
        if(in_array($verb,$words,true)){$kind=$verb;break;}
    }
    $ignore='a an the and of for to by on with in this that our your my its from about at is be or could can should please '
        .'idea ideas option options concept concepts consider explore suggest propose prepare create make try draft design new another';
    if($kind==='cover')$ignore.=' cover art artwork visual image graphic sketch';
    if(in_array($kind,['schedule','reschedule','borrow','rent'],true))
        $ignore.=' check assess review verify confirm investigate identify potential flag risk risks conflict conflicts issue issues problem problems';
    if($kind==='schedule')$ignore.=' schedule';
    // Direction and negation matter. Moving Monday to Tuesday is distinct
    // from the reverse. Keep word order outside well-defined visual synonyms.
    if(preg_match('/\b(?:from|into|before|after|instead|not|without|between|replace|swap)\b/u',$text)
        ||preg_match('/\b\S+\s+to\s+\S+/u',$text))$ignore='a an the please';
    $tokens=array_values(array_diff($words,explode(' ',$ignore)));
    if(!$tokens&&$kind==='proposal')$tokens=$words;
    if($kind==='cover'&&$ignore!=='a an the please')sort($tokens,SORT_STRING);
    return ['change'=>$kind,'key'=>hash('sha256',json_encode([$kind,$tokens],JSON_THROW_ON_ERROR))];
}

/** A dated consequence must come from a current native record. Never parse the model's rationale as a date. */
function vp3_idea_priority_v8(array $idea,array $primary,int $now):string
{
    if(str_contains($primary['kind']??'','readiness')||($primary['kind']??'')==='creative_starter')return 'low';
    $change=vp3_idea_intent_v8($idea['objective'])['change'];
    if(in_array($change,['cover','crop','render'],true))return 'low';
    $priority=$primary['priority']??'normal';
    if(!in_array($priority,['high','normal','low'],true))$priority='normal';
    if(!in_array($change,['schedule','reschedule','borrow','rent'],true))return $priority;
    $due=$primary['due_at']??$primary['deadline_at']??$primary['due_date']??null;
    if(!is_string($due)||!preg_match('/^\d{4}-\d{2}-\d{2}(?:[T ]\d{2}:\d{2}(?::\d{2})?(?:Z|[+-]\d{2}:\d{2})?)?$/D',$due))return $priority;
    $at=strtotime($due);
    $errors=date_parse($due);
    if(!$at||$errors['warning_count']||$errors['error_count'])return $priority;
    if($at<$now)return 'normal';
    return $at-$now<=86400?'high':$priority;
}
