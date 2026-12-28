<?php
declare(strict_types=1);

/** One monthly series uses the existing 16-character recurrence field.
 * A single date follows start_local. For a set of dates, bit zero represents
 * day one. The UI and Agent exchange only calendar day numbers.
 */
function vp3_calendar_month_rule_v1(mixed $days,int $firstDay):string
{
    if(!is_array($days)||!array_is_list($days)||!$days||count($days)>31)
        throw new InvalidArgumentException('Choose one or more days of the month.');
    $mask=0;
    foreach($days as $day){
        if(!is_int($day)||$day<1||$day>31)throw new InvalidArgumentException('Choose calendar dates from 1 through 31.');
        $mask|=1<<($day-1);
    }
    $anchor=1<<($firstDay-1);
    if(!($mask&$anchor))throw new InvalidArgumentException('The start date must be one of the selected monthly dates.');
    return $mask===$anchor?'monthly':sprintf('monthly:%08x',$mask);
}

function vp3_calendar_month_days_v1(array $row):array
{
    $rule=$row['recurrence']??'none';
    if($rule==='monthly'){
        $day=(int)substr((string)($row['start_local']??''),8,2);
        if($day>=1&&$day<=31)return [$day];
    }elseif(!str_starts_with($rule,'monthly:'))return [];
    elseif(preg_match('/^monthly:([0-7][a-f0-9]{7})$/D',$rule,$match)){
        $mask=hexdec($match[1]);$days=[];
        for($day=1;$day<=31;$day++)if($mask&(1<<($day-1)))$days[]=$day;
        if($days)return $days;
    }
    throw new InvalidArgumentException('Check the saved monthly reminder dates.');
}

function vp3_calendar_repeat_label_v1(array $row):string
{
    $days=vp3_calendar_month_days_v1($row);
    if($days)return 'Monthly on '.implode(', ',array_map(static fn(int $day):string=>
        $day.(in_array($day,[11,12,13],true)?'th':match($day%10){1=>'st',2=>'nd',3=>'rd',default=>'th'}),$days));
    return ['none'=>'once','once'=>'once','daily'=>'daily','weekdays'=>'weekdays','weekly'=>'weekly'][$row['recurrence']??'none']??'unknown';
}

function vp3_calendar_public_rule_v1(array $row):array
{
    if($days=vp3_calendar_month_days_v1($row)){
        $row['recurrence']='monthly';
        $row['month_days']=$days;
    }
    return $row;
}

/** Visit actual local calendar dates. Missing dates and DST gaps are skipped.
 * Always start each new month on day one so short months never shift a series.
 */
function vp3_calendar_next_month_date_v1(array $days,DateTimeImmutable $anchor,DateTimeImmutable $after):DateTimeImmutable
{
    $zone=$anchor->getTimezone();
    $month=max($anchor,$after->setTimezone($zone))->modify('first day of this month')->setTime(12,0);
    for($n=0;$n<14;$n++,$month=$month->modify('first day of next month')){
        foreach($days as $day){
            if($day>(int)$month->format('t'))continue;
            $wall=$month->format('Y-m-').sprintf('%02d',$day).'T'.$anchor->format('H:i:s');
            $at=new DateTimeImmutable($wall,$zone);
            if($at->format('Y-m-d\TH:i:s')===$wall&&$at>=$anchor&&$at>$after)return $at;
        }
    }
    throw new RuntimeException('Could not find the next monthly reminder date.');
}

/** Validate an explicitly requested date list against the Agent's proposal.
 * Never infer authorization, dates or timing from a saved reminder title.
 */
function vp3_calendar_check_month_request_v1(string $query,array $schedule):void
{
    $monthly=preg_match('/\b(?:(?:each|every) month|of the month|monthly(?=\s+(?:on|at|every|starting)\b|[.!?]?$))\b/iu',$query);
    $day='(?:0?[1-9]|[12][0-9]|3[01])(?:st|nd|rd|th)?\b';
    $dates=$day.'(?:\s*(?:,\s*(?:and\s+)?|and\s+|&\s*)(?:the\s+)?'.$day.')*';
    $explicit=preg_match('/\b(?:on (?:the )?|(?:each|every) month (?:on )?(?:the )?)('.$dates.')/iu',$query,$parts)
        ||preg_match('/\b('.$dates.')\s+of (?:each|every|the) month\b/iu',$query,$parts);
    // A pair of dates can also describe a one-off request in a named month.
    if(!$monthly&&($schedule['recurrence']??null)!=='monthly')return;
    if(($schedule['recurrence']??null)!=='monthly')throw new InvalidArgumentException('monthly_dates_mismatch');
    if(!$explicit)return;
    preg_match_all('/\d+/',$parts[1],$matches);
    $days=array_unique(array_map('intval',$matches[0]));sort($days);
    if(!is_string($schedule['start_local']??null))throw new InvalidArgumentException('monthly_dates_mismatch');
    $first=(int)substr($schedule['start_local'],8,2);
    $proposed=$schedule['month_days']??[$first];
    if(!is_array($proposed)||!array_is_list($proposed)||!in_array($first,$days,true))
        throw new InvalidArgumentException('monthly_dates_mismatch');
    sort($proposed);
    if($days!==$proposed)throw new InvalidArgumentException('monthly_dates_mismatch');
}
