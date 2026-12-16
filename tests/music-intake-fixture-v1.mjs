import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import {execFileSync} from 'node:child_process';
import {createHash,randomUUID} from 'node:crypto';
import {fileURLToPath} from 'node:url';
import {startStemRecoveryFixture, stemRecoveryDescriptor, stemRecoveryFingerprint} from './music-stem-recovery-fixture-v1.mjs';

const repository=path.resolve(path.dirname(fileURLToPath(import.meta.url)),'..');
export const musicIntakeProtocol='vp3_music_intake_v1';
export const musicIntakeRoute='/api/music-intake-v1.php';
const php=value=>`json_decode(base64_decode('${Buffer.from(JSON.stringify(value)).toString('base64')}'),true,512,JSON_THROW_ON_ERROR)`;
export const intakeFingerprint=stemRecoveryFingerprint;
export const intakeDescriptor=(key,name,bytes,chunkBytes=65536)=>({...(key==='project'?{}:{key}),...stemRecoveryDescriptor(name,bytes,chunkBytes)});

/** Actual intake and v79 multipart controllers, canonical catalog/metadata writers,
 * file validators, native editor and SQLite. Only authentication, configuration
 * and unrelated member chrome use the existing isolated metadata-host adapters. */
export async function startMusicIntakeFixture({install=true}={}){
  const stem=await startStemRecoveryFixture();
  try{
    for(const file of [
      'api/music-intake-v1.php','music-intake.php','music-library.php','music-file-repair.php',
      'includes/music-folder-dialog-v1.php','assets/js/music-folder-v1.js','assets/css/music-folder-v1.css','music-studio.php','music-project-import.php',
      'includes/music-workspace-resources-v331.php','includes/music-song-metadata-form-v1.php','includes/music-catalog-review-v1.php',
      'assets/js/music-intake-v1.js','assets/css/music-intake-v1.css',
      'assets/js/music-song-metadata-form-v1.js','assets/css/music-song-metadata-form-v1.css',
      'assets/js/music-catalog-review-v1.js','assets/css/music-catalog-review-v1.css',
      'admin/stem-import-review-v79.js','admin/stem-browser-zip-v79.js','music-import-progress-v1.js','music-import-progress-v1.css',
      'chat.css','member-shell-v77.js','chat-header-ui.css','member-page-scroll.css','agent-ui-v034.css','stonefellow-ui.css',
    ]){
      const target=path.join(stem.root,file);fs.mkdirSync(path.dirname(target),{recursive:true});fs.copyFileSync(path.join(repository,file),target);
    }
    const visibility=fs.readFileSync(path.join(repository,'includes/permissions.php'),'utf8').match(/^function visibility_options\(\): array\s*\{[\s\S]*?^\}/m)?.[0];
    assert.ok(visibility,'Production visibility options helper is required');
    fs.appendFileSync(path.join(stem.root,'includes/bootstrap.php'),`
require_once __DIR__.'/music-workspace-resources-v331.php';
require_once __DIR__.'/music-intake-v1.php';
require_once __DIR__.'/music-catalog-review-v1.php';
$GLOBALS['musicSongTestPermissionResolver']=static fn(string $permission,?array $user):bool=>$user!==null
    &&in_array($permission,['account.access','chat.access'],true)&&empty($_SERVER['HTTP_X_TEST_ACCOUNT_DENIED']);
$config['uploads']=array_replace($config['uploads'],json_decode(file_get_contents(STONEFELLOW_ROOT.'/intake-host-config.json'),true,512,JSON_THROW_ON_ERROR));
function role_label(string $role):string{return ucfirst($role);}
${visibility}
if(PHP_SAPI==='cli-server'&&in_array(parse_url((string)($_SERVER['REQUEST_URI']??''),PHP_URL_PATH),['/api/music-intake-v1.php','/api/stem-direct-v79.php'],true)){
    // Read-only diagnostic on a separate descriptor of PHP's actual upload.
    // This never replaces the production stream, changes its position or relaxes
    // its size/hash checks. Auth fields, raw bytes and reply bodies are omitted.
    $chunkDiagnostic=null;
    if(parse_url((string)($_SERVER['REQUEST_URI']??''),PHP_URL_PATH)==='/api/music-intake-v1.php'&&($_POST['action']??null)==='chunk'){
        $upload=$_FILES['chunk']??[];$temporary=is_string($upload['tmp_name']??null)?$upload['tmp_name']:'';
        $uploaded=$temporary!==''&&is_uploaded_file($temporary);$probe=$uploaded?@fopen($temporary,'rb'):false;
        $stat=is_resource($probe)?fstat($probe):false;$rewind=is_resource($probe)?fseek($probe,0):null;$read=null;$sha=null;
        if(is_resource($probe)&&$rewind===0&&is_array($stat)&&$stat['size']<=1048576){$hash=hash_init('sha256');$read=hash_update_stream($hash,$probe);$sha=hash_final($hash);}
        if(is_resource($probe))fclose($probe);
        $session=$_POST['session_id']??null;$asset=$_POST['asset_key']??null;$index=$_POST['chunk_index']??null;
        $chunkDiagnostic=['session_id'=>is_string($session)&&preg_match('/^[a-f0-9]{32}$/D',$session)?$session:null,
            'asset_key'=>in_array($asset,['master','artwork'],true)?$asset:null,'chunk_index'=>is_string($index)&&preg_match('/^[0-9]{1,10}$/D',$index)?(int)$index:null,
            'requestContentLength'=>(int)($_SERVER['CONTENT_LENGTH']??0),'uploadReportedBytes'=>is_int($upload['size']??null)?$upload['size']:null,
            'uploadError'=>is_int($upload['error']??null)?$upload['error']:null,'uploadedFile'=>$uploaded,'probeOpened'=>$probe!==false,
            'probeStatBytes'=>is_array($stat)?$stat['size']:null,'probeRewindResult'=>$rewind,'probeReadBytes'=>$read,'probeSha256'=>$sha];
    }
    // Controlled transport fault: let the real controller/writer finish, then
    // discard exactly one successful acknowledgement. Browser file bytes travel
    // unchanged; WebKit's Inspector postData would otherwise corrupt binary data
    // when a test proxy tries to replay multipart through route.fetch().
    ob_start(static function(string $output)use($chunkDiagnostic):string{
        if($chunkDiagnostic!==null){
            $reply=json_decode($output,true);$message=is_array($reply)?($reply['error']??null):null;
            $guard=match($message){'The received chunk size does not match its immutable file position.'=>'size_or_rewind',
                'The received file chunk is incomplete.'=>'read_or_rewind',default=>null};
            $record=$chunkDiagnostic+['httpStatus'=>http_response_code(),'replyOk'=>is_array($reply)&&is_bool($reply['ok']??null)?$reply['ok']:null,
                'replyCode'=>is_array($reply)&&in_array($reply['code']??null,['invalid_request','conflict','expired','busy','upload_limit','permission_denied','sign_in_required','session_changed','unavailable','quota','request_failed'],true)?$reply['code']:null,'controllerGuard'=>$guard];
            $line=json_encode($record,JSON_THROW_ON_ERROR)."\\n";$journal=STONEFELLOW_ROOT.'/intake-chunk-diagnostics.jsonl';
            if((is_file($journal)?filesize($journal):0)+strlen($line)<=1048576){if(@file_put_contents($journal,$line,FILE_APPEND|LOCK_EX)===false)error_log('Intake diagnostic journal write failed.');}
            else @file_put_contents(STONEFELLOW_ROOT.'/intake-chunk-diagnostics-overflow','1');
        }
        $fault=STONEFELLOW_ROOT.'/intake-drop-ack.json';if(!is_file($fault))return $output;
        $plan=json_decode((string)file_get_contents($fault),true,512,JSON_THROW_ON_ERROR);
        $input=$_POST?:json_decode((string)file_get_contents('php://input'),true);
        $endpoint=str_contains((string)($_SERVER['REQUEST_URI']??''),'stem-direct')?'stem':'intake';
        if(($input['action']??null)!==$plan['action']||$endpoint!==$plan['endpoint'])return $output;
        unlink($fault);file_put_contents(STONEFELLOW_ROOT.'/intake-dropped-ack.json',json_encode(['action'=>$plan['action'],'endpoint'=>$endpoint,'status'=>http_response_code(),'body'=>$output],JSON_THROW_ON_ERROR));
        return '';
    });
}
`);
    const configure=values=>fs.writeFileSync(path.join(stem.root,'intake-host-config.json'),JSON.stringify({music_intake_chunk_bytes:65536,max_artist_audio_bytes:1048576,max_image_bytes:1048576,...values}));
    configure({});
    // v331's real post-request graph synchronizer expects the established
    // production credit foreign key; the minimal metadata host omits it.
    stem.run("db()->exec('ALTER TABLE track_credits ADD COLUMN track_id INTEGER');");
    fs.writeFileSync(path.join(stem.root,'includes/workspace-sidebar-v82.php'),`<link rel="stylesheet" href="/agent-ui-v034.css"><aside id="chatSidebar" class="chat-sidebar workspace-main-sidebar" data-shell-active="music_workspace"><div class="chat-sidebar-top"><a class="chat-brand" href="/music-library.php?workspace=1">VP3</a><button class="chat-icon-button mobile-only" id="closeChatSidebar" type="button" aria-label="Close menu">×</button></div><div class="chat-sidebar-sections"><nav class="chat-sidebar-nav" aria-label="VP3 workspace navigation"><a class="chat-sidebar-nav-link active" href="/music-intake.php?workspace=1" aria-current="page"><span>♫</span><strong>Music Library</strong></a></nav></div></aside>`);
    fs.writeFileSync(path.join(stem.root,'includes/member-header.php'),`<header class="chat-topbar member-header" data-member-header data-shell-active="music_workspace"><button class="chat-icon-button mobile-only" id="openChatSidebar" type="button" aria-label="Open VP3 navigation" aria-controls="chatSidebar">☰</button><div class="chat-topbar-title member-header-title"><strong><?= e($memberHeaderTitle??'Music Library') ?></strong><span><?= e($memberHeaderSubtitle??'') ?></span></div></header><link rel="stylesheet" href="/chat-header-ui.css" data-member-header-ui><link rel="stylesheet" href="/member-page-scroll.css" data-member-page-scroll><script src="/member-shell-v77.js" data-member-shell-runtime defer></script>`);
    if(install)stem.run('music_intake_schema_v1(db());');
    const artwork=Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aDw0AAAAASUVORK5CYII=','base64');
    const mp3=Buffer.from(JSON.parse(fs.readFileSync(path.join(repository,'tests/fixtures/stem-mp3-metadata-v1.json'),'utf8')).fixtures[0].base64,'base64');
    const rpp=Buffer.from('<REAPER_PROJECT 0.1 7.0\nTEMPO 123 4 4\nSAMPLERATE 48000\n<TRACK {00000000-0000-0000-0000-000000000001}\nNAME "Piano"\n<ITEM\nPOSITION 0\nLENGTH 1.25\n<SOURCE MP3\nFILE "Piano.mp3"\n>\n>\n>\n>\n');
    // This is an actual ZIP consumed by the production browser ZIP parser. Its
    // MP3 comes from the retained decoder fixture, rather than fabricated audio.
    const project=execFileSync('python3',['-c',`import io,zipfile,sys,json,base64
p=json.load(sys.stdin); b=io.BytesIO()
with zipfile.ZipFile(b,'w',zipfile.ZIP_STORED) as z:
 z.writestr('Session/Session.rpp',base64.b64decode(p['rpp']))
 z.writestr('Session/Piano.mp3',base64.b64decode(p['mp3']))
sys.stdout.buffer.write(b.getvalue())`],{input:JSON.stringify({rpp:rpp.toString('base64'),mp3:mp3.toString('base64')})});
    const files={master:stem.audio,artwork,project};
    const manifest=({master=files.master,artwork:art=null,project:zip=null,chunkBytes=65536,...fields}={})=>({
      batch_id:randomUUID(),item_id:randomUUID(),title:'Evening light',album_id:1,duration_seconds:12,
      assets:[intakeDescriptor('master','Evening light.wav',master,chunkBytes),...(art?[intakeDescriptor('artwork','Cover.png',art,chunkBytes)]:[])],
      project:zip?intakeDescriptor('project','Evening light REAPER.zip',zip,chunkBytes):null,...fields,
    });
    const request=async(action,fields={},options={})=>{
      const {user=11,token=stem.csrf,headers={},raw=false,bytes,fileName='chunk.part',fileFields={},contentType,body:bodyOverride}=options;
      let body;const values={protocol:musicIntakeProtocol,action,csrf_token:token,workspace_id:1,...fields};
      if(bytes!==undefined||options.multipart){
        body=new FormData();for(const [name,value]of Object.entries(values))if(value!==undefined)body.set(name,String(value));
        if(bytes!==undefined)body.set('chunk',new Blob([bytes]),fileName);
        for(const [name,value]of Object.entries(fileFields))body.set(name,new Blob([value]),name+'.bin');
      }else body=JSON.stringify(values);
      const response=await fetch(stem.base+musicIntakeRoute,{method:options.method||'POST',headers:{'X-User':String(user),Cookie:stem.cookie,Accept:'application/json',...((bytes===undefined&&!options.multipart)?{'Content-Type':contentType||'application/json'}:{}),...headers},body:bodyOverride??body});
      if(raw)return response;
      return {status:response.status,data:await stem.json(response),headers:response.headers};
    };
    const checked=async(promise,status=200)=>{
      const result=await promise;assert.equal(result.status,status,`${JSON.stringify(result.data)}\n${stem.logs}`);
      if(status===200)assert.equal(result.data.ok,true,JSON.stringify(result.data));return result.data;
    };
    const start=async(input=manifest(),options={})=>checked(request('start',input,options));
    const chunk=(session,role,index,bytes,options={})=>request('chunk',{session_id:typeof session==='string'?session:session.session_id,asset_key:role,chunk_index:index}, {...options,bytes});
    const upload=async(session,contents=files,options={})=>{
      let value=typeof session==='string'?(await checked(request('read',{session_id:session},options))).session:session;
      for(const asset of value.assets){
        const bytes=contents[asset.key];assert.ok(bytes,`Missing actual ${asset.key} bytes`);
        for(let index=asset.received_chunks;index<asset.total_chunks;index++)value=(await checked(chunk(value,asset.key,index,bytes.subarray(index*asset.chunk_bytes,(index+1)*asset.chunk_bytes),options))).session;
      }
      return value;
    };
    const commit=async(session,options={})=>(await checked(request('commit',{session_id:typeof session==='string'?session:session.session_id},options))).session;
    const coreSnapshot=()=>Object.fromEntries(Object.entries(stem.snapshot()).filter(([name])=>!name.startsWith('music_intake_')&&!name.startsWith('music_stem_recovery_')));
    const metadata=id=>JSON.parse(stem.run(`echo json_encode(music_song_metadata_v1_get(db(),1,${Number(id)},current_user()),JSON_THROW_ON_ERROR);`));
    const canonicalInput=(id,extra={})=>JSON.parse(stem.run(`echo json_encode(music_song_test_input(${Number(id)},${php(extra)}),JSON_THROW_ON_ERROR);`));
    const directory=(session,user=11,workspace=1)=>path.join(stem.root,'private/music-intake-v1','u'+user,'w'+workspace,typeof session==='string'?session:session.session_id);
    const dropAck=(action,endpoint='intake')=>fs.writeFileSync(path.join(stem.root,'intake-drop-ack.json'),JSON.stringify({action,endpoint}));
    const droppedAck=()=>JSON.parse(fs.readFileSync(path.join(stem.root,'intake-dropped-ack.json'),'utf8'));
    const chunkDiagnostics=()=>{
      const journal=path.join(stem.root,'intake-chunk-diagnostics.jsonl');
      if(!fs.existsSync(journal))return {available:false,overflow:false,rows:[]};
      const manifests=new Map(stem.query('SELECT session_id,manifest_json FROM music_intake_sessions_v1').map(row=>[row.session_id,JSON.parse(row.manifest_json)]));
      const knownFiles=[files.master,stem.wav,artwork],sha=bytes=>createHash('sha256').update(bytes).digest('hex');
      const rows=fs.readFileSync(journal,'utf8').trim().split('\n').map(line=>{
        const row=JSON.parse(line),asset=manifests.get(row.session_id)?.assets.find(asset=>asset.key===row.asset_key);
        const start=asset&&Number.isSafeInteger(row.chunk_index)&&row.chunk_index>=0&&row.chunk_index*asset.chunk_bytes<asset.size?row.chunk_index*asset.chunk_bytes:null;
        const end=start!==null?Math.min(asset.size,start+asset.chunk_bytes):null;
        const original=asset?knownFiles.find(bytes=>bytes.length===asset.size&&stemRecoveryFingerprint(bytes,asset.chunk_bytes)===asset.fingerprint):null;
        return {...row,expected:start!==null?{start,end,bytes:end-start,sha256:original?sha(original.subarray(start,end)):null}:null,
          streamObservation:'Independent read-only fixture probe; the production controller handle is not instrumented.'};
      });
      return {available:true,overflow:fs.existsSync(path.join(stem.root,'intake-chunk-diagnostics-overflow')),rows};
    };
    return {...stem,stem,files,artwork,mp3,project,rpp,manifest,request,checked,start,chunk,upload,commit,coreSnapshot,metadata,canonicalInput,directory,configure,
      dropAck,droppedAck,chunkDiagnostics,install:()=>stem.run('music_intake_schema_v1(db());'),get logs(){return stem.logs;}};
  }catch(error){stem.close();throw error;}
}
