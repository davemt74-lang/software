<?php
declare(strict_types=1);
require __DIR__.'/includes/bootstrap.php';
require_once __DIR__.'/includes/agent-catch-up-v1.php';
require_once __DIR__.'/includes/production-desk-v1.php';
require_once __DIR__.'/includes/production-email-view-v1.php';
require __DIR__.'/production-email-provider-fixture.php';
$pdo=db();$user=current_user();if(!$user){http_response_code(401);exit;}
vp3_phone_agent_workspace_owner_v1($pdo,$user);$id=is_string($_GET['message']??null)?$_GET['message']:'reader';
$c=vp3_desk_email_connection_v1($pdo,(int)$user['id'],1);$token=vp3_desk_email_picker_access_v1($pdo,(int)$user['id'],$c,$productionEmailHttp);
$message=agent_connection_gmail_read_message_v1(agent_connection_gmail_get_v1($token,$id,true,$productionEmailHttp),true);
$message['capture_source']=gmail_email_capture_source_v1($pdo,$user,1,$c['authorization_key'],$message);
?><!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Email reader acceptance</title>
<style>body{font:16px system-ui,sans-serif;background:#f4f5f7;color:#111827;margin:0;padding:20px}main{max-width:800px;margin:auto}#reader{padding:20px;background:white;border:1px solid #cbd5e1;border-radius:12px}textarea{box-sizing:border-box;width:100%;min-height:70px}button{cursor:pointer}</style>
<link rel="stylesheet" href="/gmail-email-display-v1.css"><?=vp3_production_email_runtime_v1($user,vp3_catch_up_page_binding_v1($user))?>
<script src="/gmail-email-display-v1.js" defer></script></head><body><main><h1>Gmail message</h1><section id="reader"></section><label>Chat draft<textarea id="composer">Unsaved Chat reply stays here</textarea></label></main>
<script>window.addEventListener('DOMContentLoaded',()=>window.VP3GmailEmailDisplayV1.mount(document.getElementById('reader'),<?=json_encode($message,JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT)?>));</script></body></html>
