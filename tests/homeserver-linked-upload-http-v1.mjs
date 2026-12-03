import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import path from 'node:path';
import {githubWatchFixture} from './fixtures/chat-github-watches-browser-v1.mjs';
const f=await githubWatchFixture({coordination:true});let checks=0;const check=(v,label)=>{assert.ok(v,label);checks++;};
try{
  await fs.writeFile(path.join(f.root,'native-evidence-upload.php'),`<?php require __DIR__.'/includes/bootstrap.php';require_once getenv('VP3_CSG_HTTP_SOURCE').'/includes/homeserver-linked-release-v1.php';header('Content-Type: application/json');try{vp3_dev_pr_authorize_v1(db(),current_user()??[]);$q=db()->query('SELECT portable_sha256 FROM homeserver_releases WHERE id=7');$e=vp3_homeserver_linked_upload_v1($_FILES['release_evidence']??[],(string)$q->fetchColumn());echo json_encode(['ok'=>true,'evidence'=>$e]);}catch(Throwable $error){$s=(int)$error->getCode();http_response_code(in_array($s,[401,403,409,422],true)?$s:422);echo json_encode(['ok'=>false]);}`);
  const evidence=f.value('json_decode($pdo->query("SELECT evidence_json FROM homeserver_linked_release_evidence_v1 WHERE release_id=7")->fetchColumn(),true)');const minimum=evidence.required_schema_version;delete evidence.required_schema_version;
  const raw={linked_release:evidence,source_commit:evidence.release_commit,source_tree:evidence.tree_sha,files:{'HomeServer.exe':evidence.running_binary_sha256},current_schema_version:minimum};
  async function upload(content,actor='2',include=true){const body=new FormData();if(include)body.append('release_evidence',new Blob([content],{type:'application/json'}),'RELEASE.json');const r=await fetch(f.base+'/native-evidence-upload.php',{method:'POST',headers:{Cookie:f.cookie,'X-Test-User':actor},body});return {status:r.status,data:await r.json()};}
  let r=await upload(JSON.stringify(raw));check(r.status===200&&r.data.evidence.running_binary_sha256===evidence.running_binary_sha256,'real multipart upload accepts matching source-bound native distribution metadata');
  r=await upload('\uFEFF'+JSON.stringify(raw));check(r.status===200,'Windows UTF-8 BOM does not alter parsed native metadata');
  r=await upload(JSON.stringify(raw),'1');check(r.status===403,'ordinary users cannot use native publisher admission');
  for(const content of ['x'.repeat(32769),'[]','not json',JSON.stringify({...raw,files:{'HomeServer.exe':'a'.repeat(64)}}),JSON.stringify({...raw,linked_release:{...evidence,signature_verified:true}})]){r=await upload(content);check(r.status===422,'actual file upload refuses oversized, malformed or rebound source evidence');}
  r=await upload('', '2',false);check(r.status===200&&r.data.evidence===null,'omitting optional sidecar preserves legacy upload admission');
  check(Number(f.scalar('SELECT COUNT(*) FROM homeserver_linked_release_evidence_v1'))===1,'validation alone never publishes or changes native release evidence');check(!/Fatal|Uncaught|Warning:/.test(f.logs),'actual multipart validation has no PHP failures');console.log('HOMESERVER_LINKED_UPLOAD_HTTP_V1=PASS '+checks+' checks');
}finally{await f.close();}
