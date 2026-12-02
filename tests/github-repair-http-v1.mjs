import assert from 'node:assert/strict';
import {githubWatchFixture} from './fixtures/chat-github-watches-browser-v1.mjs';

const f=await githubWatchFixture({repairs:true});let checks=0;
const check=(condition,label)=>{assert.ok(condition,label);checks++;};
const same=(actual,expected,label)=>{assert.deepEqual(actual,expected,label);checks++;};
async function call(action,fields={},expected=200){
  const r=await f.call(action,fields);same(r.status,expected,action+': '+JSON.stringify(r.data));
  check(r.headers.get('cache-control')?.includes('no-store'),'Private repair responses cannot be cached');return r.data;
}
try {
  const watch=f.scalar('SELECT id FROM agent_github_watches_v1'),group=f.scalar('SELECT id FROM chat_github_watch_groups_v1');
  const readCount=(await f.providerReads()).length;
  const review=(await call('repair_review',{watch_id:watch})).review;
  check(review.ready&&review.evidence.failed_jobs[0].job_id===201,'HTTP review returns exact native failure evidence');
  same((await f.providerReads()).length,readCount,'Review performs no provider read or inference');
  same(f.scalar('SELECT COUNT(*) FROM agent_development_revisions_v1'),0,'Reading a review reserves no coding job');
  await call('repair_review',{watch_id:watch,csrf_token:'stale'},419);
  await call('repair_review',{watch_id:watch,owner_key:'3'},409);
  await call('repair_review',{watch_id:watch,conversation_id:12},403);
  await call('repair_assign',{watch_id:watch,review_revision:review.review_revision,publish:true},422);
  const input={watch_id:watch,review_revision:review.review_revision};
  const saved=await Promise.all([call('repair_assign',input),call('repair_assign',input)]),id=saved[0].assignment.id;
  same(saved[1].assignment.id,id,'Concurrent assignment retries recover one durable assignment');
  same(f.scalar('SELECT COUNT(*) FROM agent_development_revisions_v1'),1,'Concurrent retries create only one native coding job');
  const context=f.scalar('SELECT context_json FROM chat_messages'),message=f.scalar('SELECT id FROM chat_messages');
  const job=f.value('vp3_dev_claim_v1($pdo,"gr_http")');same(job.id,id,'The established runner claims the reviewed job');
  f.run('vp3_dev_progress_v1($pdo,"'+id+'","'+job.lease+'","testing");');
  let projected=(await call('get',{group_id:group})).group;
  same(projected.members[0].repair.state,'testing','Live native progress returns to the original HTTP Chat card');
  const head='e'.repeat(40);
  f.run('vp3_dev_finish_v1($pdo,"'+id+'","'+job.lease+'",["head_sha"=>"'+head+'","artifact_sha"=>str_repeat("f",64),"bundle_sha"=>str_repeat("8",64),'
    +'"preview_url"=>vp3_dev_preview_origin_v1()."/revisions/'+head+'/","summary"=>"Fixture candidate verified.","checks"=>["Assigned failure reproduced.","Regression passed."]],"gr_http");');
  const publication=(await call('repair_publication_review',{assignment_id:id})).review;
  check(publication.ready&&!publication.assignment.publication_approved,'Candidate readiness does not authorize publication');
  await call('repair_publish',{assignment_id:id,review_revision:'0'.repeat(64)},409);
  await call('repair_publish',{assignment_id:id,review_revision:publication.review_revision});
  const publish=f.value('vp3_github_repair_publication_claim_v1($pdo,"gr_http")');same(publish.id,id,'Separate approval creates the exact publication lease');
  f.run('vp3_github_repair_publication_uncertain_v1($pdo,"'+id+'","'+publish.lease+'");');
  const absent=await call('repair_recover',{assignment_id:id});same(absent.confirmed,false,'Read-only recovery truthfully reports an unconfirmed publication');
  same(f.value('vp3_github_repair_publication_claim_v1($pdo,"gr_http")'),null,'An uncertain publication cannot redispatch a writer');
  await f.configure({published_pr:{number:99,head:{sha:head,ref:'vp3-repair/'+id,repo:{id:7}},
    base:{ref:'feature/17',repo:{id:7}},user:{id:1234},state:'open',merged:false,merged_at:null}});
  const recovered=await call('repair_recover',{assignment_id:id});check(recovered.confirmed,'Recovery verifies the exact saved branch, account and candidate');
  same(recovered.assignment.repair_number,99,'The verified repair receipt reaches the original assignment');
  same(f.scalar('SELECT COUNT(*) FROM agent_github_watches_v1'),2,'Recovery attaches one canonical repair watch');
  await call('repair_recover',{assignment_id:id});same(f.scalar('SELECT COUNT(*) FROM agent_github_watches_v1'),2,'Repeated recovery cannot duplicate watches');
  projected=(await call('get',{group_id:group})).group;
  same(projected.message_id,message,'Repair publication retains the original message identity');
  same(f.scalar('SELECT context_json FROM chat_messages'),context,'Dynamic repair evidence does not enter persisted generic model context');
  same(f.scalar('SELECT COUNT(*) FROM chat_messages'),1,'Progress never creates a replacement Chat card');
  f.run('$pdo->exec("UPDATE agent_connections_v1 SET read_enabled=0 WHERE owner_user_id=1");');
  projected=(await call('get',{group_id:group})).group;
  check(!projected.members[0].repair.available&&!('evidence' in projected.members[0].repair),'Revocation removes repair evidence from actual HTTP responses');
  console.log('GITHUB_REPAIR_HTTP_V1=PASS '+checks+' checks');
} finally {await f.close();}
