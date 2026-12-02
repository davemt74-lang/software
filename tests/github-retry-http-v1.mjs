import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import {githubWatchFixture} from './fixtures/chat-github-watches-browser-v1.mjs';
const f=await githubWatchFixture({retries:true});let checks=0;
const check=(value,label)=>{assert.ok(value,label);checks++;};
const writes=async()=>{try{return (await fs.readFile(f.root+'/retry-writes.jsonl','utf8')).trim().split('\n').filter(Boolean).length;}catch{return 0;}};
try{
  const watchId=f.scalar('SELECT id FROM agent_github_watches_v1 LIMIT 1');
  let response=await f.call('retry_review',{watch_id:watchId,run_id:102});
  check(response.status===200&&response.data.review.proof.failed_jobs[0].id===201,'actual controller returns a source-pinned failed-job review');
  check(await writes()===0&&Number(f.scalar('SELECT COUNT(*) FROM agent_github_retries_v1'))===0,'review performs no external write and creates no action receipt');
  const review=response.data.review,payload={watch_id:watchId,run_id:102,review_epoch:review.review_epoch,review_revision:review.review_revision};
  const simultaneous=await Promise.all([f.call('retry_approve',payload),f.call('retry_approve',payload),f.call('retry_approve',payload)]);
  check(simultaneous.every(item=>item.status===200)&&new Set(simultaneous.map(item=>item.data.retry.id)).size===1,'concurrent approvals recover one durable receipt');
  check(await writes()===1&&Number(f.scalar('SELECT COUNT(*) FROM agent_github_retries_v1'))===1,'concurrent HTTP workers dispatch exactly one retry');
  const id=simultaneous[0].data.retry.id;
  response=await f.call('retry_status',{retry_id:id});check(response.data.retry.state==='submitted'&&await writes()===1,'read-only status does not redispatch the original request');
  response=await f.call('retry_approve',{...payload,conversation_id:12});check(response.status===404||response.status===403,'another Chat cannot appropriate or resend the retry');
  response=await f.call('retry_approve',{...payload,csrf_token:'wrong'});check(response.status===419&&await writes()===1,'invalid CSRF cannot authorize a writer');
  response=await f.call('retry_approve',{...payload,run_id:'102'});check(response.status===422,'string-coerced run IDs are rejected');
  response=await f.call('retry_approve',{...payload,unexpected:true});check(response.status===422,'the retry controller rejects unreviewed fields');
  await f.configure({retry_attempt:2,states:{17:'running'}});f.worker('running');
  response=await f.call('retry_status',{retry_id:id});check(response.data.retry.state==='running'&&response.data.retry.observed_attempt===2,'existing closed-browser watch worker follows the retried attempt');
  await f.configure({retry_attempt:2,states:{17:'passed'}});f.worker('passed');
  response=await f.call('retry_status',{retry_id:id});check(response.data.retry.state==='passed'&&await writes()===1,'worker completion returns to the same retry without another action');
  check(Number(f.scalar('SELECT COUNT(*) FROM chat_messages'))===1,'retry review, submission and progress preserve the original Chat card');
  console.log('GITHUB_RETRY_HTTP_V1=PASS '+checks+' checks');
}finally{await f.close();}
