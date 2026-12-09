import assert from 'node:assert/strict';
import {appendFileSync, copyFileSync, readFileSync, writeFileSync} from 'node:fs';
import {join} from 'node:path';
import {startMusicHistoryRuntimeFixture} from './music-history-runtime-fixture-v1.mjs';

const fixture = await startMusicHistoryRuntimeFixture();
try {
  copyFileSync('chat-recall.php', join(fixture.root, 'chat-recall.php'));
  const router = join(fixture.root, 'router.php');
  writeFileSync(router, readFileSync(router, 'utf8').replace("if($path==='/health')",
    "if($path==='/chat-recall.php'){require __DIR__.'/chat-recall.php';return;}\nif($path==='/health')"));
  appendFileSync(join(fixture.root, 'includes/bootstrap.php'), `
$GLOBALS['initiativeBrainAccess']=true;
$GLOBALS['initiativeScreenAccess']=true;
if(!function_exists('e')){function e($s){return htmlspecialchars((string)$s,ENT_QUOTES,'UTF-8');}}
if(!function_exists('verify_csrf')){function verify_csrf(){return csrf_token()===($_POST['csrf_token']??'');}}
`);
  const sql = async (statement, args=[]) => assert.equal((await fixture.control(statement,args)).data.ok,true);
  for(const column of ['conversation_id INTEGER','source_message_id INTEGER','role TEXT','message_text TEXT']){
    await sql('ALTER TABLE agent_chat_archive ADD COLUMN '+column);
  }
  await sql('CREATE TABLE IF NOT EXISTS knowledge_items(id INTEGER PRIMARY KEY,track_id INTEGER,folder_id INTEGER,title TEXT,description TEXT,file_name TEXT,file_path TEXT,file_type TEXT,mime_type TEXT,file_size INTEGER,content_text TEXT,visibility TEXT,is_published INTEGER,created_by_user_id INTEGER,knowledge_scope TEXT)');
  await sql('CREATE TABLE IF NOT EXISTS knowledge_chunks(knowledge_id INTEGER,chunk_index INTEGER,chunk_text TEXT)');
  await sql('CREATE TABLE IF NOT EXISTS artist_transcript_folders_v177(id INTEGER PRIMARY KEY,created_by_user_id INTEGER,folder_name TEXT,sort_order INTEGER,created_at TEXT,updated_at TEXT)');
  await sql("INSERT INTO artist_transcript_folders_v177(id,created_by_user_id,folder_name,sort_order) VALUES(71,1,'Lighting',0)");
  const message='We decided to use amber lighting.';
  await sql("INSERT INTO chat_messages(id,conversation_id,user_id,role,message) VALUES(1789,14,1,'user',?)",[message]);
  await sql("INSERT INTO agent_chat_archive(id,user_id,user_agent_id,conversation_id,source_message_id,role,message_text,created_at) VALUES(1789,1,7,14,1789,'user',?,'2026-12-01 16:00:00')",[message]);
  const question='/recall amber lighting';
  const checkResult = result => {
    assert.ok(result.answer?.includes(message), JSON.stringify(result).slice(0,1200));
    assert.ok(result.sources.some(source=>source.url?.endsWith('conversation_id=14&message_id=1789')));
    const action=result.actions.find(action=>action.url?.includes('/chat-recall.php?'));
    assert.ok(action);
    return action.url;
  };
  const typed=await fixture.chat(question);
  const link=checkResult(typed.data);
  const streamed=await fixture.request('/api/chat-stream-v121.php?agent=7',{agent_id:7,conversation_id:14,csrf_token:'fixture',message:question});
  const events=streamed.raw.trim().split('\n').map(line=>JSON.parse(line));
  checkResult(events.find(event=>event.type==='done')?.data??{});
  const page=await fixture.request(link);
  assert.equal(page.response.status,200);
  assert.ok(page.raw.includes('Select post 1789') && page.raw.includes(message));
  const form={action:'review',kind:'summary','source[]':page.raw.match(/value="(1789\.[a-f0-9]{64})"/)[1]};
  const post = fields => fetch(new URL(link,fixture.base),{method:'POST',headers:{Cookie:fixture.cookie},body:new URLSearchParams(fields),redirect:'manual'});
  assert.equal((await post({...form,csrf_token:'wrong'})).status,403);
  const review=await post({...form,csrf_token:'fixture'});
  assert.equal(review.status,200,await review.clone().text());
  assert.ok((await review.text()).includes('Save to Knowledge'));
  const save=await post({...form,action:'save',csrf_token:'fixture',folder:'71',title:'Lighting summary',body:'We decided to use amber lighting. [1]'});
  assert.equal(save.status,303,await save.clone().text());
  assert.match(save.headers.get('location'),/knowledge\.php\?edit=\d+#chat-recall-citations$/);
  const stored=(await fixture.state()).chat_messages.filter(row=>row.id>1789&&row.role==='assistant');
  assert.ok(stored.length>=2 && stored.every(row=>!row.message.includes('amber')));
  console.log('PASS typed and streamed recall, live citations and review action, source selection, CSRF, and private history.');
} finally {fixture.close();}
