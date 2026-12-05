<?php
declare(strict_types=1);
// Exercise the production controller's real include graph in a clean process.
$_SERVER['REQUEST_METHOD']='GET';
$_SERVER['SCRIPT_NAME']='/api/agent-eyes-photoshoot.php';
ob_start();
require dirname(__DIR__).'/api/agent-eyes-photoshoot.php';
$json=json_decode((string)ob_get_clean(),true);
if(http_response_code()!==405||($json['ok']??null)!==false)throw new LogicException('Camera endpoint method check failed.');
if(!vp3_initiative_image_prompt_valid_v1('Prepare the rehearsal lighting')||!function_exists('vp3_visual_finding')
    ||!function_exists('vp3_initiative_transient_route_current_v1')||!function_exists('ai_generate_chat_response'))
    throw new LogicException('Missing native camera reasoning dependency.');
if(!str_contains(ai_system_prompt([],null,['surface'=>'eyes_photographer']),'Before capture choose skip, ask, or capture'))
    throw new LogicException('Photographer model prompt unavailable.');
echo "Production controller, Top of Mind visual evidence, runtime routing and photographer prompt loaded.\n";
