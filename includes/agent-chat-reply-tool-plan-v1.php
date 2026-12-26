<?php
declare(strict_types=1);
require_once __DIR__.'/chat-owner-history-v1.php';

/** An explicit instruction to generate the preceding offered image, never bare assent. */
function vp3_agent_chat_reply_image_reference_v1(string $text): bool
{
    $details = '\s+with\s+(?:those|these|the) details';
    return preg_match('~\A\s*(?:please\s+)?(?:go ahead and\s+)?(?:generate|create|make|draw)\s+(?:it'.$details.'|(?:that|this|the) (?:image|picture|photo(?:graph)?)(?:'.$details.')?)(?:\s*,?\s+please)?[.!]?\s*\z~iu', $text) === 1;
}

const VP3_IMAGE_POLITE_V1='(?:(?:please|go ahead and)[\s,]+|(?:can|could|would|will) you\s+|I (?:want|need) you to\s+|let[’\x27]?s\s+)*';
const VP3_IMAGE_VERB_V1='(?:generate|create|draw|make|render|design|produce)';
const VP3_IMAGE_ART_V1='(?:logos?|graphics?|posters?|stickers?|thumbnails?|banners?|illustrations?|artworks?|portraits?|wallpapers?|(?:album|single|book|record|podcast|EP)[ -]covers?|(?:album|cover|concept|digital|single) art|t[ -]?shirt designs?)';

/** A reply to an unfinished brief can close it without starting a paid job. */
function vp3_agent_chat_image_paused_v1(string $text): bool
{
    $cancel='(?:no(?:pe)?|nah|cancel|stop|skip|abort|nevermind|never mind|forget (?:it|that)|scratch that|drop it|leave it|disregard|I (?:changed|change|have changed) my mind|(?:(?:I|we) )?(?:don[’\x27]?t|do not))';
    $defer='(?:pause|wait|hold (?:on|off|up)|not (?:now|yet|today|right now|anymore)|later|maybe (?:later|another|next)|give me (?:a|one) (?:second|minute|moment)|let me (?:think|decide|check|review))';
    return preg_match('~\A\s*(?:(?:please|actually|ok(?:ay)?|no)[\s,]+)*(?:'.$cancel.'|'.$defer.')\b~iu',$text)===1;
}

/** A visual noun does not turn planning or deferred instructions into paid work. */
function vp3_agent_chat_image_intent_allowed_v1(string $text): bool
{
    $edit='(?:generate|create|design|produce|render|draw|make|edit|modify|transform|restyle|remix|rework|change|turn|add|put|place|move|position|reposition|arrange|remove|erase|replace|recolor|blur|brighten|darken|resize|rotate|crop|flip|mirror|center|centre|align)';
    if(vp3_agent_chat_image_paused_v1($text))return false;
    // A capability question may include a format, feature or source, but no scene.
    if(preg_match('~\A\s*(?:(?:can|could|would|will|do) you|are you able to)\s+(?:actually |still |even |also )?(?:generate|create|edit|make|draw|render|design|produce)\s+(?:an? )?(?:(?:high[ -]resolution|high[ -]quality|3d|4k|transparent|animated|multiple)\s+)*(?:images?|photos?|pictures?|'.VP3_IMAGE_ART_V1.')(?:\s+(?:with|without|using|from|based on)\s+(?:(?:an?|the|my|reference|uploaded|attached|multiple)\s+)*(?:text|transparency|transparent backgrounds?|references?|images?|photos?|pictures?|attachments?))?\s*[?!.]*\z~iu',$text))return false;
    if(preg_match('~\b(?:(?:wait|hold off|ask me|check with me)\s+(?:for|until|before)|(?:before|until|only (?:after|when|if))\s+(?:generating|creating|making|starting|I|we|my approval)|(?:show|give|send|write|draft|review|approve|preview)\s+(?:me\s+)?(?:(?:the|a|your|image)\s+){0,3}prompt\b|(?:confirm|ask me|estimate (?:the )?cost|show me (?:the )?(?:price|cost)) first|(?:do not|don[’\x27]?t)\s+(?:start|proceed|begin))\b~iu',$text))return false;
    if(preg_match('~\A\s*(?:can|could|would|will|do) you (?:actually |still |even |also )?(?:generate|create|edit|make|draw|render|design|produce) (?:an? )?(?:images?|photos?|pictures?|'.VP3_IMAGE_ART_V1.')(?: (?:here|in (?:this |the )?chat|from here|at all|with (?:a )?reference(?: (?:photos?|images?))?s?|without (?:a )?reference(?: (?:photos?|images?))?s?|yet|now))*\s*[?!.]*\z~iu',$text))return false;
    return preg_match('~\b(?:images?|logos?|covers?|posters?|designs?|pictures?|photos?|graphics?|illustrations?)\s+(?:prompts?|descriptions?|ideas?|instructions?|guides?|tutorials?|generators?|tools?|apps?|editors?|templates?|requests?|files?|search|gallery|captions?|metadata|alt text|analysis|code|api|workflow|support|generation|editing)\b~iu',$text)===0
        &&preg_match('~\A\s*'.VP3_IMAGE_POLITE_V1.VP3_IMAGE_VERB_V1.'\s+(?:(?!(?:of|showing|depicting|featuring|with)\b)[\p{L}\p{N}-]+\s+){0,6}(?:prompts?|instructions?|descriptions?|ideas?|tutorials?|plans?|steps?)\b~iu',$text)===0
        &&preg_match('~\b(?:prompt only|only (?:a |the )?prompt|without (?:generating|creating|making)|don[’\x27]t actually|no need to (?:generate|create)|before (?:you|we)|if (?:I|we) (?:approve|agree|confirm))\b~iu',$text)===0
        &&preg_match('~https?://|www\.|[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]~iu',$text)===0
        &&preg_match('~\b(?:(?:do not|don[’\x27]t|never)\s+'.$edit.'\b|(?:only|just)\s+(?:brainstorm|discuss|describe|plan|write|suggest)\b|(?:hypothetically|not yet|not now|maybe later)\b|'.$edit.'\b[^.!?\r\n]{0,160}\b(?:later|tomorrow|next week|when I|after I)\b)~iu',$text)===0
        &&preg_match('~\bimage\s+(?:generation|editing)\s+(?:support|feature|tool|system|code|api|workflow)\b~iu',$text)===0
        &&preg_match('~(?:\b(?:and(?:\s+then)?|then)\s+|[.,;]\s*)(?:send|publish|post|upload|approve|share)\b~iu',$text)===0;
}

function vp3_agent_chat_image_uses_reference_v1(string $text): bool
{
    return vp3_agent_chat_image_output_command_v1($text)!==$text
        ||preg_match('~\b(?:the above|(?:in|of|from|based on|with|using|use|like)\s+(?:(?:my|the|our|that|this|both|these|those)\s+)(?:(?:last|previous|original|recent|uploaded|attached|reference|two|three|four|[1-4])\s+)*(?:images?|pictures?|photo(?:graph)?s?|screenshots?|attachments?)|(?:uploaded|attached|provided)\s+(?:artwork|logos?)|(?:the )?prompt above|what (?:we (?:just )?discussed|I described earlier))\b~iu',$text)===1
        ||preg_match('~\b(?:(?:this|that|these|those|both|attached|uploaded|selected|previous|saved|reference|original|above|provided|base)\s+(?:(?:two|three|four|[1-4]|attached|reference|reviewed|uploaded)\s+){0,3}(?:images?|photos?|pictures?|screenshots?|files?)|(?:use|using|from|based on|with|of)\s+(?:(?:the|my|these|this|those|both|all)\s+)*(?:attached|uploaded|references?|attachments?)|(?:this|these|it) as (?:an? )?references?)\b~iu',$text)===1;
}

/** Extract the output command separately from the number of input photos. */
function vp3_agent_chat_image_output_command_v1(string $text): string
{
    $source='(?:(?:this|that|these|those|the|my|both|all|two|three|four|[1-4]|attached|uploaded|selected|reference|base|provided)\s+){0,5}(?:images?|photos?|pictures?|references?|attachments?|it|this|these|the attached)';
    $prefix='~\A\s*'.VP3_IMAGE_POLITE_V1.'(?:use|using|based on|with|from)\s+'.$source
        .'(?:\s+as\s+(?:(?:an?|the)\s+)?(?:references?|inspiration|base))?[\s,.:;-]+(?:(?:and|to)\s+)?(?='.VP3_IMAGE_POLITE_V1.VP3_IMAGE_VERB_V1.'\s)~iu';
    return preg_replace($prefix,'',$text,1)??$text;
}

/** Direct requests for finished visual work. Keep its type in the provider prompt. */
function vp3_agent_chat_image_brief_v1(string $text,bool $attached=false): ?string
{
    $command='\A\s*'.VP3_IMAGE_POLITE_V1.VP3_IMAGE_VERB_V1.'\s+(?:me\s+)?';
    $skip='(?:a|an|the|one|two|three|four|five|six|seven|eight|nine|ten|[0-9]+)';
    $modifier='(?!(?:of|for|with|about|from|using|to|that|an?|and|or|if|how|prompt|ideas?|plan|list|website|app|code|guide|report|email|task|reminder|calendar|file|text|video|song|draft)\b)(?:[0-9]{1,2}:[0-9]{1,2}|[\p{L}\p{N}’\x27-]+)';
    $noun='(?:'.VP3_IMAGE_ART_V1.'|images?|pictures?|photos?|photographs?|renders?)';
    if(!preg_match('~'.$command.'(?:'.$skip.'\s+)?(?<modifiers>(?:'.$modifier.'\s+){0,7}?)(?<noun>'.$noun.')(?<tail>[^;]*)\z~iu',$text,$parts))return null;
    $tail=trim($parts['tail']);
    if($tail===''||preg_match('~\A[.!?]+\z~',$tail)){
        if(trim($parts['modifiers'])===''&&!$attached)return null;
        if(preg_match('~\A(?:can|could|would|will) you\b~iu',trim($text))&&trim($parts['modifiers'])==='')return null;
    }elseif(!preg_match('~\A(?:(?:of|for|with|showing|depicting|featuring|using|from|based on|in|that (?:says|shows|depicts|features|looks like|reads|represents)|where|inspired by|like|titled|called|saying|reading)\s+|[,:.\-]\s*).{3,}\z~isu',$tail))return null;
    return trim($text);
}

function vp3_agent_chat_image_missing_reference_v1(string $text): bool
{
    return !vp3_agent_chat_reply_image_reference_v1($text)&&vp3_agent_chat_image_uses_reference_v1($text)&&vp3_agent_chat_image_intent_allowed_v1($text)
        &&vp3_agent_chat_image_brief_v1(vp3_agent_chat_image_output_command_v1($text),true)!==null;
}

/** Show the literal brief only. The next turn must explicitly authorize
 * generation and still match that same owner request and assistant offer. */
function vp3_agent_chat_image_preview_v1(string $text): ?array
{
    if(!preg_match('~\A(?<brief>.+?)[\s,.;]+(?:but\s+)?(?:please\s+)?(?:just\s+)?(?:show|give|send)\s+me\s+(?:a|the|your)\s+(?:image\s+)?prompt(?:\s+first|\s+before (?:generating|creating)(?: it)?)?\s*[.!]?\s*\z~isu',$text,$parts))return null;
    return vp3_agent_chat_reply_image_plan_v1(trim($parts['brief']));
}

function vp3_agent_chat_image_preview_answer_v1(array $plan): string
{
    $count=(int)($plan['count']??1);
    $outputs=$count===1?'1 image':$count.' images';
    return 'Here is the image I would generate: '.$plan['prompt']."\n\n".$outputs.' · '.$plan['size'].' · '.$plan['background']." background\nShould I generate it?";
}

function vp3_agent_chat_image_direct_v1(string $text): bool
{
    return vp3_agent_chat_reply_image_plan_v1($text)!==null||vp3_agent_chat_image_needs_scene_v1($text)
        ||vp3_agent_chat_image_missing_reference_v1($text);
}

/** A direct request with its scene omitted can explicitly open an image brief. */
function vp3_agent_chat_image_needs_scene_v1(string $text): bool
{
    return vp3_agent_chat_image_intent_allowed_v1($text)&&preg_match('~\A\s*'.VP3_IMAGE_POLITE_V1.VP3_IMAGE_VERB_V1.'\s+(?:me\s+)?(?:(?:an?|one|two|three|four|[1-4])\s+)?(?:new\s+)?(?:image|picture|photo(?:graph)?|render|illustration)s?[.!]?\s*\z~iu',$text) === 1;
}

/** Read only an explicit quantity immediately after the image command. */
function vp3_agent_chat_image_count_v1(string $text): int
{
    $numbers=['zero'=>0,'one'=>1,'two'=>2,'three'=>3,'four'=>4,'five'=>5,'six'=>6,'seven'=>7,'eight'=>8,
        'nine'=>9,'ten'=>10,'eleven'=>11,'twelve'=>12,'thirteen'=>13,'fourteen'=>14,'fifteen'=>15,
        'sixteen'=>16,'seventeen'=>17,'eighteen'=>18,'nineteen'=>19,'twenty'=>20,'thirty'=>30,
        'forty'=>40,'fifty'=>50,'sixty'=>60,'seventy'=>70,'eighty'=>80,'ninety'=>90,'hundred'=>100,
        'thousand'=>1000,'million'=>1000000,'dozen'=>12];
    $command='\A\s*'.VP3_IMAGE_POLITE_V1.VP3_IMAGE_VERB_V1.'\s+(?:me\s+)?';
    $quantity='(?<count>[+-]?[0-9]+(?:\.[0-9]+)?|'.implode('|',array_keys($numbers)).')';
    // A quantity can describe the output noun ("three album cover images"), but
    // never a scene introduced by "of", "with", etc. ("an image of three cats").
    $boundary='(?:of|for|with|showing|depicting|in|on|at|from|to|using|based|and|or|but|if|when|before|after|a|an|the|my|this|that|these|those)';
    $descriptors='(?<descriptors>(?:(?!'.$boundary.'\b)(?:[0-9]{1,2}:[0-9]{1,2}|[0-9]+[dK]|[\p{L}][\p{L}\p{N}\x{2019}\x27-]*)\s+){0,8})';
    $noun='(?:images?|pictures?|photos?|photographs?|renders?|illustrations?|versions?|variations?|'.VP3_IMAGE_ART_V1.')\b';
    if(!preg_match('~'.$command.'(?:a\s+(?:set|batch|series|collection)\s+of\s+)?'.$quantity.'\s+'.$descriptors.$noun.'~iu',$text,$match))return 1;
    $value=strtolower($match['count']);
    if(str_contains($value,'.'))return 0; // Invalid explicit quantities fail normal plan validation.
    if(preg_match('~\A(?:hundred|thousand|million|dozen)\b~iu',$match['descriptors']))return 5;
    return $numbers[$value]??(int)$value;
}

/** Accept the owner's literal new-image brief or an exact adjacent image proposal. */
function vp3_agent_chat_reply_image_plan_v1(string $text, ?array $previousAssistant = null): ?array
{
    if(!vp3_agent_chat_image_intent_allowed_v1($text))return null;
    if(vp3_agent_chat_image_uses_reference_v1($text)
        &&($previousAssistant===null||!vp3_agent_chat_reply_image_reference_v1($text)))return null;
    $command = '~\A\s*'.VP3_IMAGE_POLITE_V1.VP3_IMAGE_VERB_V1.'\s+(?:me\s+)?';
    $formatPattern = '(?:(?<format>square|landscape|portrait)\s+)?';
    $image = '(?:image|picture|photo(?:graph)?|render|illustration)s?';
    $quantity='(?:an?|one|two|three|four|five|six|seven|eight|nine|ten|[1-9][0-9]?)';
    $literal = $command.'(?:'.$quantity.'\s+)?(?:(?:new|different|distinct)\s+)?'.$formatPattern.$image.'(?:\s+(?:of|showing|depicting|with|for)\s+|\s*:\s*)(?<prompt>.+?)\s*\z~isu';
    $subjectFirst = $command.'(?:an?|one)\s+(?:new\s+)?'.$formatPattern.'(?<subject>[\p{L}\p{N}][\p{L}\p{N}\x{2019}\x27 -]{1,100}?)\s+'.$image.'(?<details>\s+(?:of|showing|depicting|with|for)\s+.+?)?[.!?]?\s*\z~isu';
    $format = '';
    if (preg_match($literal, $text, $match) === 1) {
        $prompt = $match['prompt'];
        $format = strtolower($match['format']);
    } elseif (preg_match($subjectFirst, $text, $match) === 1) {
        if (preg_match('~\b(?:to|that|which|will|can|could|should|from|using|based on|tasks?|reminders?|email|calendar|website|prompts?|plans?|suggestions?)\b~iu', $match['subject']) === 1) return null;
        $prompt = $match['subject'].($match['details'] ?? '');
        $format = strtolower($match['format']);
    } elseif (($brief=vp3_agent_chat_image_brief_v1($text))!==null) {
        $prompt=$brief;
        if(preg_match($command.'(?:'.$quantity.'\s+)?(landscape|portrait|square)\s+~iu',$text,$m))$format=strtolower($m[1]);
    } elseif (vp3_agent_chat_reply_image_reference_v1($text) && $previousAssistant !== null) {
        $prompt = vp3_agent_chat_reply_image_offer_v1($previousAssistant);
    } else {
        return null;
    }
    if (!is_string($prompt)) return null;
    $prompt = trim($prompt);
    if (!vp3_agent_chat_reply_image_prompt_valid_v1($prompt)) return null;

    $size=vp3_agent_chat_image_output_size_v1($text,$format);
    $transparent=vp3_agent_chat_image_transparent_v1($prompt);
    require_once __DIR__.'/agent-image-generation-v1.php';
    $count=vp3_agent_chat_image_count_v1($text);
    return vp3_image_text_plan_v1(['prompt'=>$prompt, 'size'=>$size, 'background'=>$transparent?'transparent':'opaque',...($count!==1?['count'=>$count]:[])]);
}

/** Respect explicit output directions, without mistaking the scene for a format. */
function vp3_agent_chat_image_output_size_v1(string $text,string $format=''): string
{
    if(preg_match('~\b(?:in |as |format[ :]+|orientation[ :]+)(?:a )?(landscape|portrait|square)(?: format| orientation| mode)?\s*[.!?,]?\s*\z|\b(landscape|portrait|square) (?:format|orientation|mode|aspect ratio)\b|[,;]\s*(landscape|portrait|square)\s*[.!?]?\s*\z~iu',$text,$match)){
        $format=$match[1]?:($match[2]?:$match[3]);
    }elseif($format===''&&preg_match('~\b(16:9|9:16|3:2|2:3|1:1)\b~',$text,$match)){
        $format=match($match[1]){'16:9','3:2'=>'landscape','9:16','2:3'=>'portrait',default=>'square'};
    }
    return vp3_agent_chat_image_size_v1($format);
}

function vp3_agent_chat_image_transparent_v1(string $text): bool
{
    return preg_match('~\b(?:transparent background|background (?:to |is |should be )?transparent|(?:remove|erase)\s+(?:(?:the|its)\s+)?background|take (?:the )?background out)\b~iu',$text)===1
        &&preg_match('~\b(?:(?:without|no|not)\s+(?:an?\s+)?transparent background|background (?:is )?not transparent|(?:remove|erase) (?:the )?background and (?:add|replace|put|use))\b~iu',$text)===0;
}

function vp3_agent_chat_image_size_v1(string $format): string
{
    return match (strtolower($format)) {
        'landscape'=>'1536x1024',
        'portrait'=>'1024x1536',
        default=>'1024x1024',
    };
}

function vp3_agent_chat_reply_image_prompt_valid_v1(string $prompt): bool
{
    return mb_strlen($prompt) >= 3 && mb_strlen($prompt) <= 4000
        && preg_match('~https?://|www\.|[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]~iu', $prompt) === 0
        && preg_match('~\A(?:(?:it|that|this|same|above|previous|the usual)[.!?]*|(?:those|these|the) details[.!?]*)\z~iu', $prompt) === 0
        && preg_match('~\b(?:this|that|the same|the existing|the original|(?:my|the|this|that) (?:uploaded|saved|attached|previous)|the above)\s+(?:image|picture|photo(?:graph)?|screenshot|attachment)\b~iu', $prompt) === 0
        && preg_match('~\b(?:use|using|based on|from)\s+(?:(?:the|my|that|this|an?)\s+)?(?:attached|uploaded|existing|original|previous|saved|reference)\s+(?:image|picture|photo(?:graph)?|screenshot|attachment)\b~iu', $prompt) === 0
        && preg_match('~\b(?:and then|then)\s+(?:send|publish|post|upload|approve|share)\b~iu', $prompt) === 0;
}

/** An unrelated proactive post does not replace an active owner request. */
function vp3_agent_chat_image_turns_v1(PDO $pdo, int $conversationId, int $userMessageId): array
{
    $stmt = $pdo->prepare('SELECT id,role,user_id,message,context_json FROM chat_messages WHERE conversation_id=? AND id<? ORDER BY id DESC LIMIT 8');
    $stmt->execute([$conversationId, $userMessageId]);
    $rows = [];
    $ownerRows = vp3_chat_owner_history_v1(array_reverse($stmt->fetchAll(PDO::FETCH_ASSOC)));
    foreach (array_reverse($ownerRows) as $row) {
        $context = json_decode((string)$row['context_json'], true, 32);
        if ($row['role'] === 'assistant' && $row['user_id'] === null && ($context['source'] ?? null) === 'agent_initiative'
            && is_int($context['initiative_run_id'] ?? null) && $context['initiative_run_id'] > 0
            && !isset($context['initiative_followthrough'])) continue;
        $rows[] = $row;
        if (count($rows) === 2) break;
    }
    return $rows;
}

function vp3_agent_chat_previous_image_turn_v1(PDO $pdo, int $conversationId, int $userMessageId): ?array
{
    return vp3_agent_chat_image_turns_v1($pdo,$conversationId,$userMessageId)[0] ?? null;
}

function vp3_agent_chat_image_scene_v1(string $text): ?string
{
    $detail = trim(preg_replace('~\A\s*(?:yes|sure|okay|ok)\b[\s,:-]*~iu', '', $text) ?? $text);
    if (mb_strlen($detail) > 650 || !vp3_agent_chat_image_intent_allowed_v1($detail) || !vp3_agent_chat_reply_image_prompt_valid_v1($detail))return null;
    $instruction='(?:add|check|read|change|remove|update|move|put|save|list|set|clear|mark|rename|call|start|turn|look up|run|listen|review|reply|close|switch|go|search|find|show|tell|play|schedule|remind|send|publish|post|share|upload|edit|delete|open|write|summarize|generate|make|create|draw|render)';
    $conversation='(?:no|yes|sure|ok(?:ay)?|sounds good|thanks|thank you|hello|hi|do|can|could|would|what|where|when|how|why|who|(?:I|we) (?:need|want|have|am|like|enjoy|watch|prefer))';
    if(preg_match('~[?\r\n]|\A\s*(?:(?:please|instead|actually)[\s,]+)*(?:'.$instruction.'|'.$conversation.')\b~iu',$detail))return null;
    return $detail;
}

/** Interpret a brief scene fragment only while an image exchange is active. */
function vp3_agent_chat_image_detail_v1(string $text, string $brief = ''): ?string
{
    $detail=vp3_agent_chat_image_scene_v1($text);
    if ($detail===null) return null;
    if (preg_match('~\b(?:background|landscape|portrait|lighting|golden hour|sunrise|sunset|photo(?:realistic)?|monochrome|black and white|color|snow(?:y|fall)?|mountains?|watercolou?r|painting|pixel art|illustration|cartoon|cinematic|wide angle|style)\b~iu', $detail)) return $detail;
    preg_match_all('~\b[\p{L}]{4,}\b~u', mb_strtolower($brief), $briefWords);
    preg_match_all('~\b[\p{L}]{4,}\b~u', mb_strtolower($detail), $detailWords);
    $shared = array_intersect($detailWords[0], $briefWords[0]);
    return array_diff($shared,['with','that','this','from','make','generate','create','photo','image','picture']) !== [] ? $detail : null;
}

function vp3_agent_chat_image_answer_scope_v1(string $text): bool
{
    return preg_match('~\b(?:generate|create|draw|make|render|illustrate|design)\b~iu',$text) === 1
        && preg_match('~\b(?:images?|pictures?|photo(?:graph)?s?|renders?|'.VP3_IMAGE_ART_V1.')\b~iu',$text) === 1;
}

/** A proposed tool call is not consent. Incomplete scene replies are bound
 * separately to the immediately preceding owner's image request. */
function vp3_agent_chat_image_model_request_v1(string $text): bool
{
    if(!vp3_agent_chat_image_intent_allowed_v1($text)||vp3_agent_chat_image_uses_reference_v1($text))return false;
    if(preg_match('~\A\s*'.VP3_IMAGE_POLITE_V1.'(?:draw|paint|sketch|illustrate)\s+(?!up\b).{3,}\z~isu',$text))return true;
    return preg_match('~\A\s*'.VP3_IMAGE_POLITE_V1.'(?:'.VP3_IMAGE_VERB_V1.'\s+|I(?: want| need| would like|[’\x27]d like)\s+(?:you to\s+'.VP3_IMAGE_VERB_V1.'\s+)?)(?:(?!(?:task|reminder|email|plan|prompt|list|website|app|story|calendar|code|draft|description)\b)[\p{L}\p{N}:\x27-]+\s+){0,8}(?:images?|pictures?|photo(?:graph)?s?|renders?|'.VP3_IMAGE_ART_V1.')\b~iu',$text)===1;
}

function vp3_agent_chat_image_prose_claim_v1(string $text,bool $imageContext): bool
{
    $image='(?:image|picture|photo(?:graph)?|illustration)';
    if(preg_match('~\b'.$image.' (?:has been|is) (?:queued|generating|rendering|generated)\b~iu',$text))return true;
    $claim='~\bI(?:[’\']ll|[’\']ve|[’\']m| will| have| am)\s+(?:(?:now|go ahead and)\s+)?'
        .'(?<verb>queue(?:d|ing)?|generat(?:e|ed|ing)|render(?:ed|ing)?)\b\s*(?<target>[^.!?\r\n]*)~iu';
    if(preg_match($claim,$text,$match)!==1)return false;
    $target=$match['target'];
    if(preg_match('~\b'.$image.'\b~iu',$target))return true;
    if(!$imageContext)return false;
    if(preg_match('~\A(?:it|this|that)\b(?:\s+(?:here|now|in|on|with|next|and)\b|\s*\z)~iu',$target))return true;
    return !str_starts_with(mb_strtolower($match['verb']),'queue')&&vp3_agent_chat_image_detail_v1($target)!==null;
}

/** Release complete sentences while verifying that general prose makes no image-job claim. */
final class Vp3ChatImageAnswerGuardV1
{
    private string $pending='';
    private bool $unverified=false;

    public function __construct(private bool $imageContext=false) {}

    public function push(string $delta,bool $final=false): string
    {
        if($this->unverified)return '';
        $this->pending.=$delta;
        $out='';
        while($this->pending!==''){
            if(preg_match('~\A(?<sentence>.*?(?:[.!?](?=\s)|\n))(?<remaining>.*)\z~su',$this->pending,$parts)){
                $sentence=$parts['sentence'];
                $this->pending=$parts['remaining'];
            }elseif($final){
                $sentence=$this->pending;
                $this->pending='';
            }else break;
            $this->imageContext=$this->imageContext||vp3_agent_chat_image_answer_scope_v1($sentence);
            // Only a tool receipt can speak for this Chat's image capability.
            if($this->imageContext&&preg_match('~\A\s*(?:sorry[,\s]+)?I (?:can[’\x27]t|cannot|am unable to) (?:directly )?(?:generate|create|make|render) images? (?:in this chat|from here|here in (?:this )?chat)(?: from here)?(?:[,.!]|$)~iu',$sentence)){
                $this->unverified=true;
                $this->pending='';
                return $out.' No image job started. Try “Generate an image of …” followed by the scene, or attach a photo and describe the edit.';
            }
            if(vp3_agent_chat_image_prose_claim_v1($sentence,$this->imageContext)){
                $this->unverified=true;
                $this->pending='';
                return $out.' '.VP3_CHAT_UNVERIFIED_IMAGE_ANSWER_V1;
            }
            $out.=$sentence;
        }
        return $out;
    }
}

const VP3_CHAT_UNVERIFIED_IMAGE_ANSWER_V1='I couldn’t verify an image job. To create one, ask for an image and include the scene and style you want.';

function vp3_agent_chat_verified_image_answer_v1(string $answer,bool $imageContext=false): string
{
    $guard=new Vp3ChatImageAnswerGuardV1($imageContext);
    return trim($guard->push($answer,true));
}

/** A regular assistant turn can clarify the owner's image brief. */
function vp3_agent_chat_image_assistant_v1(array $row): bool
{
    if (($row['role'] ?? null) !== 'assistant' || !array_key_exists('user_id', $row) || $row['user_id'] !== null
        || !is_string($row['message'] ?? null) || mb_strlen($row['message']) > 4500) return false;
    $context = $row['context_json'] ?? null;
    $context = is_string($context) ? json_decode($context, true, 32) : $context;
    if (!is_array($context) || !in_array($context['source'] ?? null, [null, '', 'chat'], true)) return false;
    foreach (['initiative_followthrough','initiative_work','tool_receipt','canvas_media','skip_brain_archive',
        'stream_partial','transcript_context','task_context','connected_site_context_v1'] as $field) {
        if (!empty($context[$field])) return false;
    }
    $sources = $context['sources'] ?? [];
    if (!is_array($sources)) return false;
    foreach ($sources as $source) {
        if (($source['source'] ?? null) !== 'compute-routing:v019') return false;
    }
    return true;
}

function vp3_agent_chat_image_asked_for_details_v1(array $row): bool
{
    if (!vp3_agent_chat_image_assistant_v1($row)) return false;
    if (vp3_agent_chat_reply_image_offer_v1($row) !== null) return true;
    if (preg_match('~(?:\A|\s)(?:Want me to go ahead with .+? or would you like (?:a different|another) .+?|Should I include .+? or .+?|What (?:style|setting|lighting|composition|background|details)\b[^?]+|Would you like .+? or .+?)\?\s*\z~isu', $row['message']) === 1) return true;
    return vp3_agent_chat_image_answer_scope_v1($row['message'])
        && preg_match('~(?:\A|\s)Should it be [^?]+? or (?:a different|another) (?:scene|setting|style|background|composition)[^?]*\?\s*\z~iu',$row['message']) === 1;
}

/** Caller reads a saved assistant turn within the owner's authorized Chat. */
function vp3_agent_chat_reply_image_offer_v1(array $row): ?string
{
    if (!vp3_agent_chat_image_assistant_v1($row)) return null;
    $pattern = <<<'REGEX'
~\A\s*(?:I can (?:make|create|generate) that[.!]\s+)?Here(?:['’]s| is) the (?:image|picture|render|illustration) I(?:['’]d| would) (?:generate|create|make|draw)\s*(?:[:,–—-]\s*)?(?<prompt>.+?)\s+(?:Should I|Shall I|Would you like me to|Do you want me to)\s+(?:go ahead and\s+)?(?:generate|create|make|draw)\s+(?:it|this image|that image|the image)(?:\s+with\s+(?:those|these|the) details)?\?(?:\s+If you (?:want|would like) [^?]{3,300}[.!])?\s*\z~isu
REGEX;
    return preg_match($pattern, $row['message'], $match) === 1 ? $match['prompt'] : null;
}
