<?php
declare(strict_types=1);

/**
 * Illustrative design assumptions, not manufacturer specifications. No real
 * device, inventory or supplier lookup is used by these calculations.
 */
function vp3_lab_catalog_v1():array
{
    $parts=[
        'core'=>['slot'=>'board','name'=>'Compact controller','input'=>5000,'rail'=>3300,'limit'=>500,'ma'=>85,
            'ports'=>['ADC'=>1,'I2C'=>2,'GPIO'=>2,'I2S'=>2],'cents'=>1700],
        'vision'=>['slot'=>'board','name'=>'Media controller','input'=>5000,'rail'=>3300,'limit'=>1050,'ma'=>150,
            'ports'=>['ADC'=>2,'I2C'=>3,'GPIO'=>3,'I2S'=>2,'DVP'=>1,'SPI'=>2],'cents'=>2950],
        'mini'=>['slot'=>'board','name'=>'Low power controller','input'=>3300,'rail'=>3300,'limit'=>180,'ma'=>32,
            'ports'=>['ADC'=>1,'I2C'=>1,'GPIO'=>1],'cents'=>950],
        'pack'=>['slot'=>'power','name'=>'Standard supply','mv'=>5000,'limit'=>900,'mah'=>2000,'cents'=>1400],
        'plus'=>['slot'=>'power','name'=>'Extended supply','mv'=>5000,'limit'=>1600,'mah'=>5000,'cents'=>2350],
        'small'=>['slot'=>'power','name'=>'Compact supply','mv'=>3300,'limit'=>250,'mah'=>950,'cents'=>825],
        'pad'=>['slot'=>'sensor','name'=>'Pressure layer','port'=>'ADC','mv'=>3300,'ma'=>12,'cents'=>1175],
        'digital'=>['slot'=>'sensor','name'=>'Digital pressure grid','port'=>'I2C','mv'=>3300,'ma'=>32,'cents'=>2250],
        'mic'=>['slot'=>'sensor','name'=>'Digital microphone','port'=>'I2S','mv'=>3300,'ma'=>15,'cents'=>650],
        'analog'=>['slot'=>'sensor','name'=>'Analog microphone','port'=>'ADC','mv'=>3300,'ma'=>8,'cents'=>475],
        'cam'=>['slot'=>'sensor','name'=>'Camera module','port'=>'DVP','mv'=>3300,'ma'=>220,'cents'=>1650],
        'compactCam'=>['slot'=>'sensor','name'=>'Low resolution camera','port'=>'SPI','mv'=>3300,'ma'=>105,'cents'=>1150],
        'audio'=>['slot'=>'output','name'=>'Speaker module','port'=>'I2S','mv'=>3300,'ma'=>340,'cents'=>800],
        'buzzer'=>['slot'=>'output','name'=>'Tone indicator','port'=>'GPIO','mv'=>3300,'ma'=>42,'cents'=>275],
        'display'=>['slot'=>'output','name'=>'Color display','port'=>'SPI','mv'=>3300,'ma'=>165,'cents'=>1450],
        'oled'=>['slot'=>'output','name'=>'Small display','port'=>'I2C','mv'=>3300,'ma'=>30,'cents'=>835],
        'led'=>['slot'=>'light','name'=>'Status light','port'=>'GPIO','mv'=>3300,'ma'=>15,'cents'=>125],
        'strip'=>['slot'=>'light','name'=>'Light strip','port'=>'GPIO','mv'=>5000,'ma'=>245,'cents'=>560],
        'motion'=>['slot'=>'extra','name'=>'Motion sensor','port'=>'GPIO','mv'=>3300,'ma'=>25,'cents'=>540],
        'climate'=>['slot'=>'extra','name'=>'Room sensor','port'=>'I2C','mv'=>3300,'ma'=>10,'cents'=>390],
    ];
    $profiles=[
        'mat'=>['name'=>'Smart Welcome Mat','sensor'=>['pad','digital'],'output'=>['buzzer'],'signal'=>'Pressure','event'=>'Step detected',
            'release'=>'Pressure released','threshold'=>60,'budget'=>6500,'models'=>['core','pack','pad','led']],
        'audio'=>['name'=>'VP3 Audio Assistant','sensor'=>['mic','analog'],'output'=>['audio','buzzer'],'signal'=>'Sound level','event'=>'Sound detected',
            'release'=>'Room quiet','threshold'=>50,'budget'=>5800,'models'=>['core','pack','mic','audio','led']],
        'camera'=>['name'=>'VP3 Camera Assistant','sensor'=>['cam','compactCam'],'output'=>['display','oled'],'signal'=>'Frame change','event'=>'Scene changed',
            'release'=>'Scene stable','threshold'=>35,'budget'=>9500,'models'=>['vision','plus','cam','display','led']],
    ];
    foreach($profiles as $key=>&$profile){
        $items=[];
        foreach($profile['models'] as $model)$items[$parts[$model]['slot']]=['model'=>$model,'cents'=>$parts[$model]['cents']];
        $profile['draft']=['name'=>$profile['name'],'profile'=>$key,'threshold'=>$profile['threshold'],'budget'=>$profile['budget'],'notes'=>'','parts'=>$items];
        unset($profile['models']);
    }
    unset($profile);
    return ['parts'=>$parts,'profiles'=>$profiles,'ports'=>['ADC','GPIO','I2C','I2S','SPI','DVP']];
}

function vp3_lab_int_v1(mixed $v,int $min,int $max,string $name):int
{
    if(!is_int($v)||$v<$min||$v>$max)throw new InvalidArgumentException("Review $name. Enter a whole number from $min to $max.");
    return $v;
}

function vp3_lab_draft_v1(mixed $draft):array
{
    if(!is_array($draft))throw new InvalidArgumentException('Enter a prototype design.');
    vp3_hardware_fields_v1($draft,['name','profile','budget','threshold','notes','parts']);
    $catalog=vp3_lab_catalog_v1();$profile=$draft['profile']??null;
    if(!is_string($profile)||!isset($catalog['profiles'][$profile]))throw new InvalidArgumentException('Select a prototype template.');
    $raw=$draft['parts']??null;
    if(!is_array($raw))throw new InvalidArgumentException('Choose components.');
    $slots=['board','power','sensor','output','light','extra','custom'];
    vp3_hardware_fields_v1($raw,$slots);
    foreach(['board','power','sensor'] as $slot)if(!isset($raw[$slot]))throw new InvalidArgumentException('A controller, power supply and sensor are required.');
    $parts=[];
    foreach($slots as $slot){
        if(!array_key_exists($slot,$raw))continue;
        $p=$raw[$slot];
        if(!is_array($p))throw new InvalidArgumentException('Invalid component.');
        $cost=vp3_lab_int_v1($p['cents']??null,0,9999999,'part cost in cents');
        if($slot==='custom'){
            vp3_hardware_fields_v1($p,['name','port','mv','ma','cents']);
            if(!in_array($p['port']??null,$catalog['ports'],true))throw new InvalidArgumentException('Select the component interface.');
            $parts[$slot]=['name'=>vp3_hardware_text_v1($p['name']??null,60,true),'port'=>$p['port'],
                'mv'=>vp3_lab_int_v1($p['mv']??null,100,24000,'component millivolts'),
                'ma'=>vp3_lab_int_v1($p['ma']??null,1,10000,'component milliamps'),'cents'=>$cost];
            continue;
        }
        vp3_hardware_fields_v1($p,['model','cents']);$m=$p['model']??null;
        if(!is_string($m)||($catalog['parts'][$m]['slot']??null)!==$slot
            ||(isset($catalog['profiles'][$profile][$slot])&&!in_array($m,$catalog['profiles'][$profile][$slot],true)))
            throw new InvalidArgumentException('Select a component supported by this template.');
        $parts[$slot]=['model'=>$m,'cents'=>$cost];
    }
    return ['name'=>vp3_hardware_text_v1($draft['name']??null,80,true),'profile'=>$profile,
        'threshold'=>vp3_lab_int_v1($draft['threshold']??null,10,100,'trigger percentage'),
        'budget'=>vp3_lab_int_v1($draft['budget']??null,0,99999999,'project budget in cents'),
        'notes'=>vp3_hardware_text_v1($draft['notes']??'',1200),'parts'=>$parts];
}

/** All recommendations and totals are derived from the validated configuration. */
function vp3_lab_review_v1(array $design):array
{
    $catalog=vp3_lab_catalog_v1();$parts=[];$ports=[];$load=0;$cost=0;$issues=[];$advice=[];
    foreach($design['parts'] as $slot=>$p){
        $part=$slot==='custom'?$p:$catalog['parts'][$p['model']];
        $part['cents']=$p['cents'];$parts[$slot]=$part;$cost+=$part['cents'];
    }
    $board=$parts['board'];$supply=$parts['power'];
    $problem=static function($slot,$code,$message,$fix)use(&$issues){$issues[]=compact('slot','code','message','fix');};
    if($board['input']!==$supply['mv']){
        $fix=$board['input']===3300?'Choose Compact supply or change controllers.':'Choose Standard or Extended supply.';
        $problem('power','input','Controller input is '.$board['input'].' mV. Supply is '.$supply['mv'].' mV.',$fix);
    }
    foreach($parts as $slot=>$part){
        if(!isset($part['port']))continue;
        $load+=$part['ma'];$port=$part['port'];$ports[$port]=($ports[$port]??0)+1;
        if($part['mv']!==$board['rail'])$problem($slot,'voltage',$part['name'].' requires '.$part['mv'].' mV. The modeled rail supplies '.$board['rail'].' mV.',
            $slot==='light'?'Use Status light or remove this module.':'Choose a compatible module or review its voltage rating.');
        $count=$board['ports'][$port]??0;
        if($ports[$port]>$count)$problem($slot,'connector',$part['name'].' needs '.$port.'. This design uses '.$ports[$port].' of '.$count.' available connections.',
            $count?'Remove a shared module or select a controller with more connections.':'Change the interface or choose a controller that supports '.$port.'.');
    }
    if($load>$board['limit'])$problem('board','rail','Modules draw '.$load.' mA against a '.$board['limit'].' mA rail.',
        'Reduce module demand or choose a higher-capacity controller.');
    // Simple linear supply model. No allowance for conversion losses or duty cycle.
    $total=$load+$board['ma'];$margin=$supply['limit']-$total;
    if($margin<0)$problem('power','capacity','Estimated draw exceeds supply capacity by '.abs($margin).' mA.',
        'Reduce demand or select a higher-capacity supply matching the controller.');
    if(!isset($parts['output'])&&$design['profile']!=='mat')$problem('output','output','The assistant has no local output.',
        $design['profile']==='audio'?'Add a speaker or tone indicator.':'Add a display to preview the camera response.');
    if($issues)$advice[]='Resolve the '.count($issues).' compatibility finding'.(count($issues)===1?'':'s').' before interpreting a virtual test.';
    if($margin>=0&&$margin*5<$supply['limit'])$advice[]='Supply headroom is below 20%. Compare a larger matching supply against its added cost.';
    if($cost>$design['budget'])$advice[]='The design is $'.number_format(($cost-$design['budget'])/100,2).' over budget. Review '.array_values($parts)[array_search(max(array_column($parts,'cents')),array_column($parts,'cents'))]['name'].' first.';
    $advice[]=match($design['profile']){
        'mat'=>'Test a light touch just below '.$design['threshold'].'%, hold a full step, release and step again. Expect two distinct arrivals.',
        'audio'=>'Test background sound immediately below '.$design['threshold'].'%, then cross the threshold and check for a single response.',
        'camera'=>'Compare a steady scene to a change above '.$design['threshold'].'%. Hold that level to check for duplicate events.',
    };
    if(isset($parts['custom']))$advice[]='Verify the pin mapping, connector fit and firmware support for '.$parts['custom']['name'].' separately.';
    $advice[]='Model estimates use continuous current. Confirm peak load and actual runtime on a physical prototype.';
    return ['parts'=>$parts,'cents'=>$cost,'ports'=>$ports,'draw'=>$total,'margin'=>$margin,'module_ma'=>$load,
        'hours'=>$issues?null:round($supply['mah']/$total,1),'issues'=>$issues,'advice'=>$advice];
}

/** Pure, ordered samples. A held reading must fall below the release point to rearm. */
function vp3_lab_simulate_v1(array $draft,array $review,mixed $steps):array
{
    if(!is_array($steps)||!array_is_list($steps)||!$steps||count($steps)>32)
        throw new InvalidArgumentException('Choose between 1 and 32 samples.');
    if($review['issues'])throw new InvalidArgumentException('Resolve compatibility findings before running this design.');
    $profile=vp3_lab_catalog_v1()['profiles'][$draft['profile']];
    $held=false;$events=0;$alerts=0;$blocked=0;$low=0;$failures=0;$offline=0;$timeline=[];$output=0;
    foreach($steps as $s){
        if(!is_array($s))throw new InvalidArgumentException('Invalid test sample.');
        vp3_hardware_fields_v1($s,['level','battery','online','fault']);
        $level=vp3_lab_int_v1($s['level']??null,0,100,'signal percentage');
        $battery=vp3_lab_int_v1($s['battery']??null,0,100,'battery percentage');
        $online=$s['online']??null;$fault=$s['fault']??null;
        if(!is_bool($online)||!is_string($fault)||($fault!==''&&!isset($draft['parts'][$fault])))
            throw new InvalidArgumentException('Check the connection and installed component.');
        $messages=[];$trigger=false;$preview=null;$response=null;
        if($battery<=15){$low++;$messages[]=$battery?'Battery low':'Battery empty';}
        if(!$online){$offline++;$messages[]='Offline';}
        if($fault!==''){$failures++;$messages[]=$review['parts'][$fault]['name'].' fault';}
        $available=$battery>0&&!in_array($fault,['board','power','sensor'],true);
        if(!$available){$blocked++;$messages[]='Reading unavailable';}
        elseif(!$held&&$level>=$draft['threshold']){
            $held=true;$trigger=true;$events++;$messages[]=$profile['event'];
            if($online){
                $alerts++;
                $preview=match($draft['profile']){
                    'mat'=>'A visitor stepped on '.$draft['name'].'.',
                    'audio'=>'Sound reached '.$level.'% on '.$draft['name'].'.',
                    'camera'=>'The scene changed by '.$level.'% on '.$draft['name'].'.',
                };
            }else $messages[]='Notification suppressed';
            if(isset($draft['parts']['output'])&&$fault!=='output'){
                $response=$review['parts']['output']['name'].($draft['profile']==='camera'?' refreshed':' sounded');$output++;
            }
            if(isset($draft['parts']['light'])&&$fault!=='light')$messages[]='Light pulsed';
        }elseif($held&&$level<=$draft['threshold']-5){
            $held=false;$messages[]=$profile['release'];
        }else $messages[]=$held?'Signal held':'Standby';
        $timeline[]=compact('level','battery','online','fault','trigger','available','held','messages','preview','response');
    }
    $advice=[];
    if($blocked)$advice[]='Readings were unavailable for '.$blocked.' sample(s). Repeat the crossing after restoring power and sensing.';
    if($events>$alerts)$advice[]='An offline event had no notification. Test a local indicator during a connection loss.';
    if($low)$advice[]='Battery reached 15% or less. Compare runtime and cost with another compatible supply.';
    if($events>$output&&isset($draft['parts']['output']))$advice[]='A local response was missed. Repeat the test with the output restored.';
    if(!$events)$advice[]='No crossing recorded. Test a healthy reading at or above '.$draft['threshold'].'%.';
    elseif($held)$advice[]='The signal is still active. Reduce it to '.($draft['threshold']-5).'% or less before another crossing.';
    if(!$failures)$advice[]='Add a sensor fault and recovery sample to check for duplicate events.';
    return compact('timeline','events','alerts','blocked','low','failures','offline','output','advice');
}
