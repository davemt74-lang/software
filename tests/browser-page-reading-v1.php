<?php
declare(strict_types=1);
require __DIR__.'/browser-page-capture-v1.php';
$start=$checks;
$adopted=browser_page_prepare_v1($pdo,$owner,$session,$agent,array_replace($new,['conversation_id'=>(int)$fresh['conversation_id']]),$live);
cc_check($adopted['id']===$fresh['id'],'A first-account capture reopens its exact receipt after adopting the newly created native Chat');
cc_reject(fn()=>browser_page_prepare_v1($pdo,$owner,$session,$agent,array_replace($new,['conversation_id'=>14]),$live),'A receipt created in a new Chat cannot be moved to another existing Chat');
cc_reject(fn()=>browser_page_prepare_v1($pdo,$owner,$session,$agent,array_replace_recursive($new,['conversation_id'=>(int)$fresh['conversation_id'],'source'=>['text'=>'Changed source']]),$live),'Canonical Chat adoption cannot replay a changed source');
$readingText='Camera workshop December 12, 2027 at 10:00. Bring an Example Camera.';
$readingAnswer=['coverage'=>'readable','summary'=>'A camera workshop with equipment to prepare.',
    'highlights'=>[['text'=>'The workshop has a stated date.','quote'=>'December 12, 2027 at 10:00']],
    'questions'=>[['question'=>'What should I learn before attending?','quote'=>'Camera workshop']],
    'product'=>['query'=>'Example Camera','quote'=>'Example Camera'],
    'dates'=>[['title'=>'Workshop','start_local'=>'2027-12-12T10:00','end_local'=>'','timezone'=>'America/Phoenix','note'=>'Review before saving.','quote'=>'December 12, 2027 at 10:00']]];
$source=['text'=>$readingText,'page'=>['truncated'=>false]];
$parsed=browser_page_reading_result_v1(json_encode($readingAnswer,JSON_THROW_ON_ERROR),$source);
cc_check($parsed['reading']&&count($parsed['highlights'])===1&&count($parsed['questions'])===1&&$parsed['product_query']==='Example Camera'&&count($parsed['dates'])===1,'Reading keeps quoted highlights, questions, product and date suggestions');
$unsupported=$readingAnswer;$unsupported['highlights'][0]['quote']=$unsupported['questions'][0]['quote']=$unsupported['product']['quote']=$unsupported['dates'][0]['quote']='Invented source evidence';
$parsed=browser_page_reading_result_v1(json_encode($unsupported,JSON_THROW_ON_ERROR),$source);
cc_check($parsed['highlights']===[]&&$parsed['questions']===[]&&$parsed['product_query']===''&&$parsed['dates']===[],'Suggestions without a literal captured source quote are discarded');
cc_check(browser_page_reading_result_v1(json_encode($readingAnswer,JSON_THROW_ON_ERROR),['text'=>$readingText,'page'=>['truncated'=>true]])['coverage']==='partial','A truncated capture cannot claim full coverage');
$unreadable=$readingAnswer;$unreadable['coverage']='unreadable';$parsed=browser_page_reading_result_v1(json_encode($unreadable,JSON_THROW_ON_ERROR),$source);
cc_check($parsed['highlights']===[]&&$parsed['questions']===[]&&$parsed['product_query']===''&&$parsed['dates']===[],'Unreadable pages expose no actionable suggestions');
$unsafe=$readingAnswer;$unsafe['product']['query']='https://example.test/private?token=secret';
cc_check(browser_page_reading_result_v1(json_encode($unsafe,JSON_THROW_ON_ERROR),$source)['product_query']==='','Research phrases cannot carry source URLs or tokens');
$ambiguous=$readingAnswer;$ambiguous['dates'][0]['start_local']='2027-02-30T10:00';
cc_check(browser_page_reading_result_v1(json_encode($ambiguous,JSON_THROW_ON_ERROR),$source)['dates'][0]['start_local']==='','Invalid dates never become calendar proposals');
cc_reject(fn()=>browser_page_reading_result_v1(json_encode($readingAnswer+['tool'=>'save_calendar'],JSON_THROW_ON_ERROR),$source),'A model cannot introduce an executable action field');
$many=$readingAnswer;$many['questions']=array_fill(0,4,$readingAnswer['questions'][0]);
cc_reject(fn()=>browser_page_reading_result_v1(json_encode($many,JSON_THROW_ON_ERROR),$source),'Question suggestions are bounded');
$readingInput=array_replace_recursive($input,['request_id'=>substr(hash('sha256','page-reading-native'),0,32),'source'=>['text'=>$readingText,'page'=>['truncated'=>true]]]);
$page=browser_page_prepare_v1($pdo,$owner,$session,$agent,$readingInput,$live);
cc_check($page['source']['page']['truncated']&&$page['source']['text']===$readingText,'The native encrypted receipt freezes the actual page snapshot');
cc_reject(fn()=>browser_page_prepare_v1($pdo,$owner,$session,$agent,array_replace_recursive($readingInput,['source'=>['page'=>['truncated'=>false]]]),$live),'Changing coverage cannot reuse a prepared reading identity');
$empty=$readingInput;$empty['source']['text']='';
cc_reject(fn()=>browser_page_prepare_v1($pdo,$owner,$session,$agent,$empty,$live),'An empty page cannot start a reading');
$pageCalls=0;
$pageModel=static function($prompt,$service,$control,$images)use(&$pageCalls,$readingAnswer):array{
    ++$pageCalls;($control['before_browser_capture_dispatch'])();
    cc_check($service['stage']===BROWSER_PAGE_READING_V1&&$service['service']==='conversation'&&!$service['background']&&$control['protocol']===BROWSER_PAGE_READING_V1,'Page understanding uses the dedicated protocol on the native foreground Conversation service');
    $data=json_decode($prompt,true,32,JSON_THROW_ON_ERROR);
    cc_check($data['capture_truncated']===true&&!str_contains($prompt,'SOURCE_TOKEN')&&$images===[],'Only bounded page text and domain reach page inference, without URLs or image fetches');
    return ['ok'=>true,'answer'=>json_encode($readingAnswer,JSON_THROW_ON_ERROR)];
};
$ready=browser_page_analyze_v1($pdo,$owner,$session,$agent,$page['id'],['timezone'=>'America/Phoenix'],$live,$pageModel);
cc_check($ready['state']==='ready'&&$ready['result']['reading']&&$ready['result']['coverage']==='partial','A paid page reading is saved as a reusable native result');
browser_page_analyze_v1($pdo,$owner,$session,$agent,$page['id'],[],$live,$pageModel);
cc_check($pageCalls===1&&browser_page_status_v1($pdo,$owner,$session,$agent,$page['id'],$live)['result']['reading'],'Reopening and retrying a ready reading performs no additional model request');
$bad=browser_page_prepare_v1($pdo,$owner,$session,$agent,array_replace($readingInput,['request_id'=>substr(hash('sha256','page-reading-invalid-answer'),0,32)]),$live);
$badModel=static function($prompt,$service,$control):array{($control['before_browser_capture_dispatch'])();return ['ok'=>true,'answer'=>'{"arbitrary":"Unverified paid answer"}'];};
cc_reject(fn()=>browser_page_analyze_v1($pdo,$owner,$session,$agent,$bad['id'],[],$live,$badModel),'Malformed page answers do not become suggestions');
$badStatus=browser_page_status_v1($pdo,$owner,$session,$agent,$bad['id'],$live);
cc_check($badStatus['state']==='failed'&&str_contains($badStatus['received_answer'],'Unverified paid answer'),'Even an invalid paid page answer remains inspectable without another dispatch');
echo 'BROWSER_PAGE_READING=PASS ('.($checks-$start).' checks)'.PHP_EOL;
