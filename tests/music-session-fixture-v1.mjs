import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import {fileURLToPath} from 'node:url';
import {startMusicPreferencesFixture} from './music-preferences-fixture-v1.mjs';

const repository=path.resolve(path.dirname(fileURLToPath(import.meta.url)),'..');

/** Production session endpoint, SQL and existing players; inherited auth/provider fixtures only. */
export async function startMusicSessionFixture() {
  const fixture=await startMusicPreferencesFixture();
  try {
    fs.copyFileSync(path.join(repository,'api/music-session-v1.php'),path.join(fixture.root,'api/music-session-v1.php'));
    fs.appendFileSync(path.join(fixture.root,'includes/bootstrap.php'),
      "\nrequire_once STONEFELLOW_ROOT.'/includes/music-session-v1.php';\n");
    fixture.run('vp3_music_session_schema_v1(db());');
    const pageFile=path.join(fixture.root,'chat.php');
    let page=fs.readFileSync(pageFile,'utf8');
    assert.equal(page.split('echo $html;').length,2,'The inherited Music page output boundary changed.');
    page=page.replace('echo $html;',`$sessionConfig=['endpoint'=>'/api/music-session-v1.php','csrf'=>csrf_token(),
  'userId'=>(int)($_SERVER['HTTP_X_USER']??11),'agentId'=>(int)($_GET['agent_id']??7),
  'conversationId'=>(int)($_GET['conversation_id']??43)];
$sessionRuntime='<script>window.VP3_MUSIC_SESSION_V1_CONFIG='.json_encode($sessionConfig,JSON_HEX_TAG|JSON_HEX_AMP).';</script>'
  .'<script src="/assets/js/music-session-v1.js"></script>';
$html=str_replace('</head>','<link rel="stylesheet" href="/assets/css/music-session-v1.css"></head>',$html);
$html=str_replace('<script src="/chat.js"></script>',$sessionRuntime.'<script src="/chat.js"></script>',$html);
echo $html;`);
    fs.writeFileSync(pageFile,page);
    return {...fixture,
      entries:['result_native','result_youtube','result_other'].map(key=>fixture.preferences.selections[key]),
      sessionRequest:(action,fields={},options={})=>fixture.postJson('/api/music-session-v1.php',
        {action,agent_id:7,conversation_id:43,...fields},options),
      get logs(){return fixture.logs;}};
  } catch(error) {fixture.close();throw error;}
}
