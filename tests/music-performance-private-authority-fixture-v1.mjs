import assert from 'node:assert/strict';
import {appendFileSync,readFileSync,writeFileSync} from 'node:fs';
import {join} from 'node:path';
import {startMusicPerformanceFixture} from './music-performance-fixture-v1.mjs';

/** Canonical PR980 HTTP fixture plus observation and an independent SQLite writer.
 * Production readers, policies, sources, snapshots, classifiers, binders and
 * controllers remain unchanged. The disposable observer never supplies a query
 * result. It commits a real access/source change at a named production boundary. */
export async function startMusicPerformancePrivateAuthorityFixture(){
  const f=await startMusicPerformanceFixture();
  try{
    const config=join(f.root,'private-performance-race.json');
    const trace=join(f.root,'private-performance-trace.ndjson');
    writeFileSync(config,'{}');writeFileSync(trace,'');
    const modelPath=join(f.root,'tests/fixtures/initiative-chat-loop-http.php');
    const model=readFileSync(modelPath,'utf8');
    const boundary="$protocol=$options['protocol']??'';";
    assert.equal(model.split(boundary).length,2,'The inherited real transport observation boundary is unique.');
    writeFileSync(modelPath,model.replace(boundary,`${boundary}
    db()->prepare('INSERT INTO fixture_private_performance_model(protocol,history_json,context_json,prompt) VALUES(?,?,?,?)')
      ->execute([$protocol,json_encode($history,JSON_THROW_ON_ERROR),json_encode($context,JSON_THROW_ON_ERROR),$prompt]);`));
    appendFileSync(join(f.root,'includes/bootstrap.php'),`\n
class PrivatePerformanceAuthorityStatement extends PDOStatement
{
    protected function __construct(){}
    public function execute(?array $params=null):bool
    {
        $ok=parent::execute($params);
        private_performance_authority_observe($this->queryString,$params??[]);
        return $ok;
    }
}
function private_performance_authority_log(array $event):void
{file_put_contents(dirname(__DIR__).'/private-performance-trace.ndjson',json_encode($event,JSON_THROW_ON_ERROR)."\\n",FILE_APPEND);}
function private_performance_authority_observe(string $sql,array $args):void
{
    if(!empty($GLOBALS['privatePerformanceObserving']))return;
    $GLOBALS['privatePerformanceObserving']=true;
    try{
        $stack=array_column(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS,45),'function');
        if(in_array('vp3_music_performance_aggregate_v1',$stack,true)
            &&preg_match('/\\bFROM\\s+(?:music_listening_sessions_v1|music_provider_sessions_v1|track_play_sessions)\\b/i',$sql))
            private_performance_authority_log(['kind'=>'aggregate','sql'=>$sql]);
        if(in_array('vp3_music_performance_chat_project_v1',$stack,true))$GLOBALS['privatePerformanceProjected']=true;
        if(in_array('vp3_music_performance_workspaces_v1',$stack,true)&&in_array('vp3_music_performance_chat_execute_v1',$stack,true))
            $GLOBALS['privatePerformanceChoicesRead']=true;
        $path=dirname(__DIR__).'/private-performance-race.json';
        $control=json_decode((string)file_get_contents($path),true,32,JSON_THROW_ON_ERROR);
        if(empty($control['mode'])||!empty($control['fired']))return;
        $mode=$control['mode'];$fire=false;
        if($mode==='history_later')$fire=!empty($GLOBALS['privatePerformanceProjected'])&&in_array('vp3_coordination_chat_history_v1',$stack,true);
        if($mode==='tom_later')$fire=in_array('vp3_top_of_mind_specialists_v1',$stack,true);
        if($mode==='release_after_bind')$fire=in_array('vp3_music_performance_runtime_finish_v1',$stack,true)
            &&in_array('vp3_agent_chat_followthrough_owner_v2160',$stack,true);
        if($mode==='clarification_later')$fire=!empty($GLOBALS['privatePerformanceChoicesRead'])
            &&str_starts_with($sql,'INSERT INTO chat_messages')
            &&(str_contains($sql,"'assistant'")||in_array('assistant',$args,true));
        if(!$fire)return;
        if(db()->inTransaction())throw new LogicException('The HTTP release race must run after the canonical transaction commits.');
        $writer=new PDO(getenv('VP3_IMAGE_TEST_DSN'),null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
        if($mode==='release_after_bind'){
            $q=$writer->prepare('SELECT assistant_message_id FROM music_performance_snapshots_v1 WHERE request_key=?');
            $q->execute([hash('sha256',$control['request_id'])]);
            if((int)$q->fetchColumn()<1)return;
        }
        $writer->beginTransaction();
        if($mode==='clarification_later'&&($control['change']??'policy')==='source')
            $writer->exec('UPDATE artist_workspaces_v181 SET artist_user_id=2 WHERE id=330');
        elseif(($control['change']??'policy')==='source')
            $writer->exec('UPDATE artist_catalog_tracks_v181 SET source_track_id=999 WHERE id=331');
        else $writer->exec("INSERT INTO user_agent_data_rules(agent_id,resource_type,resource_id,access_mode) VALUES(7,'music_performance','330','deny')");
        $writer->commit();
        $control['fired']=true;$control['independent_connection']=true;$control['main_transaction']=db()->inTransaction();
        $control['projected_before_change']=!empty($GLOBALS['privatePerformanceProjected']);$control['stack']=$stack;$control['sql']=$sql;
        $control['choices_collected_before_change']=!empty($GLOBALS['privatePerformanceChoicesRead']);
        file_put_contents($path,json_encode($control,JSON_THROW_ON_ERROR));
        private_performance_authority_log(['kind'=>'revocation','mode'=>$mode,'stack'=>$stack]);
    }finally{$GLOBALS['privatePerformanceObserving']=false;}
}
db()->setAttribute(PDO::ATTR_STATEMENT_CLASS,[PrivatePerformanceAuthorityStatement::class,[]]);
`);
    // WAL permits a second real connection to commit while the request still
    // holds a completed SELECT cursor; no data or authority response is mocked.
    await f.rows('PRAGMA journal_mode=WAL');
    await f.rows('CREATE TABLE fixture_private_performance_model(id INTEGER PRIMARY KEY,protocol TEXT,history_json TEXT,context_json TEXT,prompt TEXT)');
    // A genuine later history collector must inspect this unavailable reminder
    // after the earlier performance row has already been projected.
    await f.rows("INSERT INTO chat_messages(conversation_id,role,message,context_json) VALUES(14,'assistant',?,?)",
      ['An older follow-through reminder.',JSON.stringify({source:'agent_initiative_reminder',initiative_reminder:{message_id:999999},skip_brain_archive:true})]);
    const arm=(mode,extra={})=>{writeFileSync(config,JSON.stringify({mode,fired:false,...extra}));writeFileSync(trace,'');};
    const disarm=()=>writeFileSync(config,'{}');
    return {...f,arm,disarm,
      race:()=>JSON.parse(readFileSync(config,'utf8')),
      trace:()=>readFileSync(trace,'utf8').trim().split('\n').filter(Boolean).map(line=>JSON.parse(line)),
      resetTrace:()=>writeFileSync(trace,''),
      clearPolicy:()=>f.rows("DELETE FROM user_agent_data_rules WHERE resource_type='music_performance'"),
      restoreSource:()=>f.rows('UPDATE artist_catalog_tracks_v181 SET source_track_id=331 WHERE id=331'),
      load:(cid=14)=>f.json('/api/chat-v236.php?agent=7',{action:'load',conversation_id:cid,csrf_token:'fixture'}),
      top:()=>f.json('/api/agent-top-of-mind-v1.php?agent_id=7&conversation_id=14&scope=chat',undefined,{'X-VP3-Working-Attention':f.binding}),
      voice:async(body)=>{const value=await f.request('/api/chat-stream-v121.php?agent=7',{csrf_token:'fixture',conversation_id:14,...body,agent_context:{user_agent_id:7,...body.agent_context}});
        return {...value,events:value.raw.trim().split('\n').filter(Boolean).map(line=>JSON.parse(line))};},
      get logs(){return f.logs;},get cookie(){return f.cookie;}};
  }catch(error){f.close();throw error;}
}
