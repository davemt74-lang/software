import assert from 'node:assert/strict';
import {githubWatchFixture} from './fixtures/chat-github-watches-browser-v1.mjs';
const f=await githubWatchFixture({dependencies:true});let checks=0;const check=(v,label)=>{assert.ok(v,label);checks++;};
try{
  const groupId=f.scalar('SELECT id FROM chat_github_watch_groups_v1'),members=f.value('$pdo->query("SELECT watch_id FROM chat_github_watch_members_v1 ORDER BY position")->fetchAll(PDO::FETCH_COLUMN)');
  const edges=[{dependent:members[0],requires:members[1]},{dependent:members[1],requires:members[2]}];
  let response=await f.call('dependencies_review',{group_id:groupId,edges});check(response.status===200&&response.data.review.ready,'actual controller reviews exact bounded dependency edges');
  check(Number(f.scalar('SELECT COUNT(*) FROM chat_github_dependencies_v1'))===0,'dependency review cannot persist a plan');
  const review=response.data.review,payload={group_id:groupId,edges,plan_revision:review.plan_revision,review_revision:review.review_revision};
  const simultaneous=await Promise.all([f.call('dependencies_save',payload),f.call('dependencies_save',payload),f.call('dependencies_save',payload)]);
  check(simultaneous.every(v=>v.status===200)&&new Set(simultaneous.map(v=>v.data.group.dependencies.revision)).size===1,'concurrent identical requests save and recover one reviewed plan revision');
  check(Number(f.scalar('SELECT COUNT(*) FROM chat_github_dependencies_v1'))===1,'concurrent HTTP workers retain one durable encrypted plan');
  response=await f.call('dependencies_review',{group_id:groupId,edges:[edges[0],{dependent:members[1],requires:members[0]}]});check(response.status===422,'actual controller rejects cyclic dependencies');
  response=await f.call('dependencies_save',{...payload,conversation_id:12});check(response.status===404||response.status===403,'another Chat cannot save or recover the original plan');
  response=await f.call('dependencies_save',{...payload,csrf_token:'wrong'});check(response.status===419,'dependency saves require current CSRF');
  response=await f.call('dependencies_review',{group_id:groupId,edges:'invalid'});check(response.status===422,'coerced edge lists are rejected');
  response=await f.call('dependencies_review',{group_id:groupId,edges:[{...edges[0],extra:true}]});check(response.status===422,'unreviewed edge fields are rejected');
  const empty=await f.call('dependencies_review',{group_id:groupId,edges:[]});
  await f.configure({heads:{17:'9'.repeat(40)}});f.worker('passed');
  response=await f.call('dependencies_save',{group_id:groupId,edges:[],plan_revision:empty.data.review.plan_revision,review_revision:empty.data.review.review_revision});check(response.status===409,'changed current source fences a stale actual HTTP plan save');
  response=await f.call('get',{group_id:groupId});check(response.data.group.dependencies.nodes.some(node=>node.status==='review_changed'),'the worker exposes source drift in the original graph');
  check(Number(f.scalar('SELECT COUNT(*) FROM chat_messages'))===1,'dependency progress preserves one original saved Chat message');
  check((await f.providerReads()).every(row=>!['dependencies_review','dependencies_save'].includes(row.action)),'review and save are local evidence checks with no provider or model dispatch');
  console.log('GITHUB_DEPENDENCIES_HTTP_V1=PASS '+checks+' checks');
}finally{await f.close();}
