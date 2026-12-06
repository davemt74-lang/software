import assert from 'node:assert/strict';
import fs from 'node:fs';
import net from 'node:net';
import os from 'node:os';
import path from 'node:path';
import {spawn, execFileSync} from 'node:child_process';
import {fileURLToPath} from 'node:url';

// Real shipped API, native review and production account/plugin/entitlement
// helpers. Only the login/bootstrap and deterministic independent-change seam
// belong to this isolated fixture; no service response is mocked.
const repository=path.resolve(path.dirname(fileURLToPath(import.meta.url)),'..');
const root=fs.mkdtempSync(path.join(os.tmpdir(),'vp3-catalog-authority-api-'));
const php=process.env.VP3_PHP_BINARY||process.env.PHP_BINARY||'php';
const quote=value=>`'${String(value).replaceAll('\\','\\\\').replaceAll("'","\\'")}'`;
let server,logs='',checks=0;
const check=(condition,label)=>{assert.ok(condition,label);checks++;};
try{
  fs.mkdirSync(path.join(root,'includes'));fs.mkdirSync(path.join(root,'api'));
  fs.copyFileSync(path.join(repository,'api/music-catalog-review-v1.php'),path.join(root,'api/music-catalog-review-v1.php'));
  fs.writeFileSync(path.join(root,'includes/music-catalog-review-v1.php'),`<?php require_once ${quote(path.join(repository,'includes/music-catalog-review-v1.php'))};`);
  fs.writeFileSync(path.join(root,'includes/bootstrap.php'),`<?php
declare(strict_types=1);
session_save_path(dirname(__DIR__));session_start();define('STONEFELLOW_ROOT',dirname(__DIR__));
$config=['base_path'=>'','uploads'=>['max_artist_audio_bytes'=>1048576,'max_artist_image_bytes'=>1048576]];
require ${quote(path.join(repository,'tests/fixtures/music-catalog-review-authority-v1.php'))};
$GLOBALS['catalogAuthorityPDO']=catalog_authority_connection('sqlite:'.STONEFELLOW_ROOT.'/data.sqlite');
$GLOBALS['catalogAuthorityActor']=(int)($_SERVER['HTTP_X_USER']??11);
$race=$_SERVER['HTTP_X_CATALOG_AUTHORITY_RACE']??'';
if(in_array($race,['permission','catalog','party','ordinary'],true)){
    $seed=json_decode(file_get_contents(STONEFELLOW_ROOT.'/seed.json'),true,32,JSON_THROW_ON_ERROR);$fired=false;
    $GLOBALS['catalogAuthorityObserver']=static function(string $phase,string $sql,array $args)use($race,$seed,&$fired):void{
        if($fired)return;
        $source=$phase==='before'&&str_starts_with($sql,'SELECT * FROM music_recordings_v1 WHERE workspace_id=? AND catalog_track_id=?')&&($args[1]??0)===$seed['shared_catalog_ids'][2];
        $party=$phase==='after'&&str_starts_with($sql,'SELECT party_id,name,ipi,pro FROM music_parties_v1 WHERE ')&&str_contains($sql,'ORDER BY name,party_id LIMIT 26');
        if(($race==='party'&&!$party)||($race!=='party'&&!$source))return;$fired=true;
        $peer=catalog_authority_connection('sqlite:'.STONEFELLOW_ROOT.'/data.sqlite');
        if($race==='permission')$peer->exec("DELETE FROM role_permissions WHERE role='artist' AND permission_key='account.access'");
        elseif($race==='catalog')$peer->prepare('UPDATE artist_catalog_tracks_v181 SET workspace_id=2 WHERE id=?')->execute([$seed['shared_catalog_ids'][0]]);
        elseif($race==='ordinary')$peer->prepare('UPDATE artist_catalog_tracks_v181 SET title=? WHERE id=?')->execute(['Ordinary current edit',$seed['shared_catalog_ids'][0]]);
        else $peer->prepare('UPDATE music_parties_v1 SET workspace_id=2 WHERE party_id=?')->execute([$seed['target_party']['party_id']]);
    };
}
`);
  fs.writeFileSync(path.join(root,'_session.php'),`<?php require __DIR__.'/includes/bootstrap.php';header('Content-Type: application/json');echo json_encode(['csrf_token'=>csrf_token()]);`);
  const run=code=>execFileSync(php,['-r','require $argv[1];'+code,path.join(root,'includes/bootstrap.php')],{encoding:'utf8',cwd:repository});
  const seed=JSON.parse(run('db()->exec(\'PRAGMA journal_mode=WAL\');$seed=catalog_authority_seed(db());file_put_contents(STONEFELLOW_ROOT.\'/seed.json\',json_encode($seed,JSON_THROW_ON_ERROR));echo json_encode($seed,JSON_THROW_ON_ERROR);'));
  const socket=net.createServer();await new Promise((resolve,reject)=>{socket.once('error',reject);socket.listen(0,'127.0.0.1',resolve);});
  const port=socket.address().port;await new Promise(resolve=>socket.close(resolve));
  server=spawn(php,['-d','display_errors=stderr','-d','opcache.enable_cli=0','-S',`127.0.0.1:${port}`,'-t',root],{stdio:['ignore','pipe','pipe']});
  server.stderr.on('data',bytes=>{logs+=bytes;});server.on('error',error=>{logs+=error.stack;});
  const base=`http://127.0.0.1:${port}`;let session;
  for(let attempt=0;attempt<80;attempt++){
    try{session=await fetch(base+'/_session.php',{signal:AbortSignal.timeout(1500)});break;}catch{if(server.exitCode!==null)break;await new Promise(resolve=>setTimeout(resolve,25));}
  }
  check(session?.ok,'actual PHP authority fixture starts: '+logs);
  const {csrf_token:csrf}=await session.json();const cookie=session.headers.get('set-cookie')?.split(';')[0];
  check(Boolean(csrf&&cookie),'production CSRF token and isolated login session are present');
  const request=async(action,input={},race='',token=csrf)=>{
    const response=await fetch(base+'/api/music-catalog-review-v1.php',{method:'POST',signal:AbortSignal.timeout(15000),headers:{'Content-Type':'application/json',Cookie:cookie,'X-User':'11',...(race?{'X-Catalog-Authority-Race':race}:{})},body:JSON.stringify({protocol:'vp3_music_catalog_review_v1',workspace_id:1,csrf_token:token,action,...input})});
    const text=await response.text();let data;try{data=JSON.parse(text);}catch{throw new Error('Actual API did not return JSON: '+text+'\n'+logs);}
    check(response.headers.get('cache-control')==='no-store, private','every actual API response remains private and noncacheable');
    return {status:response.status,data,text};
  };
  let response=await request('list',{query:'Shared composition'});
  check(response.status===200&&response.data.items.length===3,'authorized baseline uses actual catalog records');
  check(response.data.owner_user_id===11&&response.data.workspace.id===1,'canonical API scope and protocol remain intact');
  response=await request('list',{query:'Shared composition'},'permission');
  check(response.status===403&&response.data.code==='permission_denied','a real independently committed late account revocation is denied by the API');
  check(!response.text.includes('Shared composition')&&!response.text.includes('Original Composer'),'denied API output contains no collected row or credit facts');
  response=await request('read',{catalog_track_ids:seed.shared_catalog_ids});
  check(response.status===403,'following request cannot borrow the previous account grant');
  run('db()->exec("INSERT INTO role_permissions VALUES(\'artist\',\'account.access\')");');
  response=await request('read',{catalog_track_ids:seed.shared_catalog_ids},'catalog');
  check(response.status===409&&response.data.conflict===true,'a catalog move during actual selection read becomes an explicit refresh conflict');
  check(!response.text.includes('Original Composer')&&!response.data.selection,'withdrawn selected source is not released through source options');
  run(`db()->exec('UPDATE artist_catalog_tracks_v181 SET workspace_id=1 WHERE id=${seed.shared_catalog_ids[0]}');`);
  response=await request('parties',{query:'Corrected Composer'},'party');
  check(response.status===404&&response.data.code==='unavailable','moved contributor facts are unavailable in actual party search');
  check(!response.text.includes('Corrected Composer')&&!response.text.includes(seed.target_party.ipi),'party error does not release collected contributor facts');
  run(`db()->prepare('UPDATE music_parties_v1 SET workspace_id=1 WHERE party_id=?')->execute([${quote(seed.target_party.party_id)}]);`);
  response=await request('read',{catalog_track_ids:seed.shared_catalog_ids},'ordinary');
  check(response.status===409&&response.data.code==='conflict','ordinary same-workspace edit is a refresh conflict, not access revocation');
  response=await request('read',{catalog_track_ids:[seed.shared_catalog_ids[0]]});
  check(response.status===200&&response.data.selection.items[0].title==='Ordinary current edit','explicit fresh selection reads current facts after the conflict');
  response=await request('list',{},'','invalid-csrf');check(response.status===419,'canonical CSRF boundary remains enforced');
  check(!/PHP (?:Warning|Fatal error|Parse error)|Uncaught/.test(logs),'actual authority HTTP path has no PHP warnings or uncaught errors: '+logs);
  console.log(`MUSIC_CATALOG_REVIEW_AUTHORITY_API_V1=PASS ${checks} checks; actual API and production permissions/plugin/entitlement services`);
}finally{
  if(server&&server.exitCode===null){server.kill();await new Promise(resolve=>{server.once('exit',resolve);setTimeout(resolve,1000).unref();});}
  fs.rmSync(root,{recursive:true,force:true});
}
