<?php
declare(strict_types=1);

require_once dirname(__DIR__).'/includes/gmail-email-capture-input-v1.php';

$captureInputChecks=0;
function capture_input_check(bool $condition,string $label): void
{if(!$condition)throw new RuntimeException($label);++$GLOBALS['captureInputChecks'];echo 'PASS '.$label.PHP_EOL;}
function capture_input_result(array $date,string $coverage='readable'): array
{
    return gmail_email_capture_result_v1(json_encode(['coverage'=>$coverage,'summary'=>'Reviewed email selection.',
        'extracted_text'=>'Selected invitation.','product_query'=>'','dates'=>[$date]],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE));
}
function capture_input_reject(array $date,string $label): void
{
    try{capture_input_result($date);}catch(DomainException $error){
        capture_input_check($error->getCode()===502,$label);return;
    }
    throw new RuntimeException('Expected invalid provider result: '.$label);
}

$legacy=['title'=>'Camera workshop','start_local'=>'2026-12-12T10:00','end_local'=>'2026-12-12T11:30',
    'timezone'=>'America/Phoenix','note'=>'Confirm your attendance.'];
$date=capture_input_result($legacy)['dates'][0];
capture_input_check(array_intersect_key($date,$legacy)===$legacy,'Older saved results retain their original complete dates, time zone and note');
capture_input_check($date['start_date']==='2026-12-12'&&$date['start_time']==='10:00'
    &&$date['end_date']==='2026-12-12'&&$date['end_time']==='11:30'&&$date['location']==='',
    'Legacy complete dates expose matching editable components without requiring new provider fields');

$date=capture_input_result(['title'=>'Registration closes','start_date'=>'2026-12-12','note'=>'No time was stated.'])['dates'][0];
capture_input_check($date['start_date']==='2026-12-12'&&$date['start_time']===''&&$date['start_local']===''
    &&$date['end_date']===''&&$date['end_time']===''&&$date['end_local']==='',
    'A date-only deadline survives without an invented midnight, duration or end date');
$date=capture_input_result(['title'=>'Call time','start_time'=>'14:30'])['dates'][0];
capture_input_check($date['start_time']==='14:30'&&$date['start_date']===''&&$date['start_local']==='',
    'A time-only excerpt does not acquire the current date or an invented year');
$date=capture_input_result(['start_date'=>'2028-02-29','start_time'=>'09:30','end_date'=>'2028-02-29',
    'end_time'=>'10:45','timezone'=>'America/Phoenix','location'=>'Studio 2, 100 Main Street'])['dates'][0];
capture_input_check($date['start_local']==='2028-02-29T09:30'&&$date['end_local']==='2028-02-29T10:45'
    &&$date['location']==='Studio 2, 100 Main Street','Complete valid components derive compatible legacy local values and preserve the explicit venue');
$date=capture_input_result(['start_date'=>'2026-12-12','start_time'=>'10:00','end_time'=>'11:00'])['dates'][0];
capture_input_check($date['start_local']==='2026-12-12T10:00'&&$date['end_time']==='11:00'&&$date['end_date']===''&&$date['end_local']==='',
    'A known end time does not silently copy an unspecified end date');

foreach (['2026-02-29','2026-02-30','2026-13-01','2026-2-1','0000-01-01'] as $invalid) {
    $date=capture_input_result(['start_date'=>$invalid,'start_time'=>'10:00'])['dates'][0];
    capture_input_check($date['start_date']===''&&$date['start_time']==='10:00'&&$date['start_local']==='',
        'Invalid calendar date '.$invalid.' is left for review without discarding its independently valid time');
}
foreach (['24:00','12:60','9:00','10pm'] as $invalid) {
    $date=capture_input_result(['start_date'=>'2026-12-12','start_time'=>$invalid])['dates'][0];
    capture_input_check($date['start_date']==='2026-12-12'&&$date['start_time']===''&&$date['start_local']==='',
        'Invalid wall-clock time '.$invalid.' does not become a normalized or guessed event time');
}
$date=capture_input_result(['start_date'=>'2026-03-08','start_time'=>'02:30','timezone'=>'America/New_York'])['dates'][0];
capture_input_check($date['start_date']==='2026-03-08'&&$date['start_time']===''&&$date['start_local']==='',
    'A daylight-saving gap preserves the date but removes its nonexistent local time');
$date=capture_input_result(['start_local'=>'2026-03-08T02:30','timezone'=>'America/New_York'])['dates'][0];
capture_input_check($date['start_local']===''&&$date['start_time']==='','An invalid legacy local time remains unusable after reopening');
$date=capture_input_result(['start_date'=>'2026-12-12','start_time'=>'00:00','timezone'=>'Invalid/Zone'])['dates'][0];
capture_input_check($date['timezone']===''&&$date['start_time']==='00:00'&&$date['start_local']==='2026-12-12T00:00',
    'An explicitly stated midnight remains valid while an unknown time zone remains blank for review');
capture_input_reject($legacy+['start_date'=>'2026-12-13'],'Conflicting complete and separate start dates reject the provider result');
capture_input_reject($legacy+['start_time'=>'09:00'],'Conflicting complete and separate start times reject the provider result');
capture_input_reject($legacy+['end_time'=>'12:00'],'Conflicting complete and separate end times reject the provider result');
capture_input_reject($legacy+['start_date'=>['2026-12-12']],'Structured date components cannot become editable text');
capture_input_reject($legacy+['location'=>str_repeat('x',501)],'An oversized venue is a retained provider-format failure');
capture_input_reject($legacy+['location'=>"Studio\0hidden"],'Control bytes cannot enter a suggested venue');
capture_input_reject($legacy+['recipient'=>'attendee@example.test'],'Suggested dates cannot introduce action authority or recipients');
$date=capture_input_result($legacy+['location'=>str_repeat('é',500)])['dates'][0];
capture_input_check(mb_strlen($date['location'])===500,'The venue bound counts Unicode characters rather than truncating source text');
capture_input_check(capture_input_result($legacy+['start_date'=>'2026-12-12'],'unreadable')['dates']===[],
    'Unreadable captures cannot provide action dates even when a provider returns plausible fields');

$emailContract=vp3_tool_json_contract_v1('vp3.gmail-email-capture.v1');
$browserContract=vp3_tool_json_contract_v1('vp3.browser-page-capture.v1');
capture_input_check(str_contains($emailContract,'received email date')&&str_contains($browserContract,'provided current_date')
    &&!str_contains($browserContract,'received email date')&&str_contains($browserContract,'start_date'),
    'The shared browser capture contract retains its own relative-date clock while gaining partial date suggestions');
echo 'GMAIL_EMAIL_CAPTURE_INPUT=PASS ('.$captureInputChecks.' checks)'.PHP_EOL;
