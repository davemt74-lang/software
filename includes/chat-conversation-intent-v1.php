<?php
declare(strict_types=1);

/** Positive matches only. Ambiguous requests retain the normal tool checks. */
function vp3_plain_conversation_v1(string $query,array $principal,array $context): bool
{
    foreach(['image_reference','image_reference_asset_id','image_reference_asset_ids','working_context_ref',
        'transcript_selected_text','transcript_session_id','screen_observation','screen_observations','project_knowledge_r6','browser_context','voice_speaker','participant_id'] as $key){
        if(!empty($context[$key]))return false;
    }
    $text=trim($query," \t\n\r.!?");
    if($text===''||strlen($text)>240)return false;
    $name=trim((string)($principal['display_name']??''));
    if($name!=='')$text=preg_replace('~(?:^'.preg_quote($name,'~').'[, ]+|[, ]+'.preg_quote($name,'~').'$)~iu','',$text)??$text;
    if(preg_match('~^(?:(?:hello|hi|hey|good (?:morning|afternoon|evening|night))(?: there| again)?(?:[,! ]+|$))?(?:how are you(?: doing| feeling)?(?: today)?|how (?:is|was) your day(?: going)?|how[’\']s your day(?: going)?|how have you been|nice to (?:meet|see) you|how is it going|how’s it going|how\'s it going|are you there|can we talk|thank you(?: very much)?|thanks(?: a lot)?|tell me a joke)?$~iu',$text)&&$text!=='')return true;
    if(preg_match('~^(?:(?:what is|what’s|what\'s|calculate) +)?[0-9 ().]+(?:[+*/×÷%-][0-9 ().]+)+$~iu',$text))return true;
    $number='(?:zero|one|two|three|four|five|six|seven|eight|nine|ten|eleven|twelve|[0-9]+)';
    if(preg_match('~^(?:what is |calculate )?'.$number.' (?:times|plus|minus|divided by) '.$number.'$~iu',$text))return true;
    // A bounded factual question, with no reference to personal data, tools,
    // actions or prior turns. Do not drop capability or follow-up requests.
    $text=preg_replace('~^can you (?=explain )~iu','',$text)??$text;
    $definition=preg_match('~^(?:(?:what is|what are|what[’\']s|define) (?:a |an )?[\p{L}-]{2,30}|what (?:does|do) [\p{L}-]{2,30} mean)$~iu',$text);
    return ($definition||preg_match('~^(?:what is the capital of|what is the difference between|explain (?:how|why|the)|is (?:the|a|an)|why (?:is|does|do)|how (?:does|do)) [\p{L} -]{2,140}$~iu',$text)===1)
        &&!preg_match('~\b(?:i|we|me|us|he|she|they|our|my|you|your|mine|yours|his|hers|its|theirs|this|that|it|those|these|here|there|agents?|vp3|homeserver|chat|access|permissions?|enabled|available|working|offline|online|failed|unavailable|error|profile|device|status|server|service|workspace|tool|app|api|reminder|settings?|accounts?|calendar|events?|schedule|appointments?|mail|emails?|gmail|messages?|phones?|contacts?|calls?|reminders?|tasks?|lists?|drafts?|files?|knowledge|brain|participants?|tools?|images?|music|videos?|youtube|notifications?|today|tomorrow|now|latest|current|next|new|pending|due|recent|upcoming|left|missing|playing|happening|weather|news|time|date|yesterday|monday|tuesday|wednesday|thursday|friday|saturday|sunday|day|inbox|plans?|orders?|appointments?|alerts?|conversations?|photos?|pictures?|audio|documents?|screens?|suggestions?|projects?|reports?|recordings?|transcripts?|folders?|contacts?|meetings?|missions?|payments?|search|find|show|generate|create|add|check|send|open|save|delete|cancel|confirm|run|play|start|stop)\b~iu',$text);
}
