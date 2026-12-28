'use strict';

const fs = require('node:fs');
const vm = require('node:vm');
const assert = require('node:assert/strict');
const path = require('node:path');

// Exercise the exact formatter in the shipped Chat script without starting browser polling.
const script = fs.readFileSync(path.join(__dirname, '..', 'chat-cognitive-presentation-v510.js'), 'utf8');
const detailFormatter=script.match(/^  function reviewDetails\(check\)\{.*?^  \}/ms);
assert.ok(detailFormatter);
const inspection=vm.runInNewContext('('+detailFormatter[0]+')',{initiativeDebugTime:at=>at,specialistFaultDetail:()=>''});
const inactive=JSON.stringify(inspection({coverage:'unconfigured',diagnostics:{review_reason:'source_inactive',
  inactive_since_epoch:1798210800,coverage_wait_seconds:10631,worker_wait_seconds:0}}));
assert.match(inactive,/Inactive since/);
assert.match(inactive,/10631s/);
assert.match(inactive,/No inspection credit/);
assert.match(JSON.stringify(inspection({coverage:'limited',diagnostics:{review_reason:'partial_active'}})),/open work/);
assert.match(JSON.stringify(inspection({coverage:'limited',diagnostics:{review_reason:'confirm_pages'}})),/second scan/);
assert.doesNotMatch(JSON.stringify(inspection({coverage:'limited',diagnostics:{review_reason:'private fixture'}})),/private fixture/);
const renderer = script.match(/^  function reviewDecisionLines\(reviews,id\) \{.*?^  \}/ms);
assert.ok(renderer && script.includes('parts.push(...reviewDecisionLines(current.snapshot?.engagement?.role_reviews,id))'));
const render = vm.runInNewContext('('+renderer[0]+')');
const recovery = script.match(/^  function workCheckpoint\(current,id\) \{.*?^  \}/ms);
assert.ok(recovery);
const retired = new Set();
const checkWork = vm.runInNewContext('('+recovery[0]+')', {
  performance:{now:()=>50000},initiativeSupersededRevisions:retired,debugSnapshotMaxAge:45000,
  initiativeDebugTime:at=>at,debugDashboardId:Number.isSafeInteger,specialistFaultDetail:fault=>fault.code,
});
const shortRead={checkpoint:{revision:'current',started:45000,at:'2026-12-25T15:05:00Z',roles:{
  gmail:{phase:'retry_scheduled',run_id:77,reader_fault:{code:'throttled'},checked_epoch:1798210800,coverage:'limited',
    private:'Do not show',findings:0},ob1:{phase:'reviewed'},video:{phase:'on_request'}
}}};
const proof=checkWork(shortRead,'gmail');
assert.equal(proof.label,'Retry scheduled');
assert.match(JSON.stringify(proof.pairs),/throttled/);
assert.match(JSON.stringify(proof.pairs),/Last verified review/);
assert.doesNotMatch(JSON.stringify(proof.pairs),/Do not show/);
assert.equal(checkWork(shortRead,'ob1').label,'Assessment verified');
assert.equal(checkWork(shortRead,'video').label,'On request');
assert.equal(checkWork(shortRead,'music'),null);
assert.equal(checkWork({checkpoint:{...shortRead.checkpoint,started:1}},'gmail'),null);
retired.add('current');
assert.equal(checkWork(shortRead,'gmail'),null);

const reviews = {
  authority: {
    tasks: { review: 'eligible', routes: { overdue: 'ask', completed: 'report', due_soon: 'prepare' } },
    video: { review: 'on_request_only', routes: {} },
    ob1: { review: 'coordinator' },
  },
  decisions: {
    tasks: { outcome: 'queued', depth: 'compare', basis: 'deadline', preference: 'applied', alternative: 'verify',
      next: 'prepare', source_bound: true, peer_input: true, evidence_count: 2, report_count: 1,
      assigned_count: 1, tools_ready: 3, private: 'sensitive example' },
    ob1: { outcome: 'no_assignment' },
  },
};
const lines = render(reviews, 'tasks').join('\n');
assert.match(lines, /ask 1 · report 1 · prepare 1/);
assert.match(lines, /preference applied/);
assert.match(lines, /Assignment queued/);
assert.doesNotMatch(lines, /delivered|posted|sensitive example/i);
assert.match(render(reviews, 'video').join(), /on request only/);
assert.match(render(reviews, 'ob1').join(), /Instruction use unverified/);
Object.assign(reviews.decisions.ob1,{decision_validated:false,no_assignment_reason:'no_validated_decision'});
assert.match(render(reviews,'ob1').join(),/No valid role decision was returned/);
assert.doesNotMatch(render(reviews,'ob1').join(),/Decision validated|Work started|Posted in Chat/);
assert.equal(render(null, 'tasks').length, 0);
Object.assign(reviews.decisions.tasks,{
  decision_validated:true,inspections_received:2,inspected_epoch:10,received_epoch:11,
  inspection:{fact:'occurrence',observations:2,gap:'conflict',reviewed:10,recheck:70},
  comparison:{advisor:'ob1',outcome:'dissent',effect:'venue_conflict',solo:'review',authority:'private proof'},
  next:'verify',
});
const detail=render(reviews,'tasks').join('\n');
assert.match(detail,/OB1 received 2 inspection/);
assert.match(detail,/Decision validated/);
assert.match(detail,/occurrence · 2 checked · conflict · review after 60s/);
assert.match(detail,/OB1 · dissent · venue conflict · solo review · next verify/);
assert.doesNotMatch(detail,/private proof|sensitive example|posted|delivered/);
reviews.decisions.tasks.comparison={outcome:'late',solo:'review'};
assert.match(render(reviews,'tasks').join(),/Peer review · late/);
reviews.decisions = null;
assert.match(render(reviews, 'tasks').join(), /receipt unavailable/);
console.log('SPECIALIST_DIAGNOSTICS_V8=PASS');

// Shared formatter feeds the detail panel and the exported report.
const schedule9=inspection({coverage:'ready',due:'2026-12-27T10:00:00Z',diagnostics:{phase:'inspecting',eligible_epoch:1798210800,
  inspection_until:1798210890},discovery:{state:'waiting',checked_at:1798210800,due_at:1798210830,
  chat_at:1798210790,chat_due_at:1798210820,worker_at:1798210800,worker_due_at:1798210830,
  office:{task:{state:'capacity'},'task-list':{state:'queued'},reminder:{state:'no_opportunity'},secret:{state:'PRIVATE'}}}});
const byLabel9=new Map(schedule9);
assert.match(byLabel9.get('Discovery'),/Awaiting selection/);
assert.match(byLabel9.get('Tasks'),/capacity/);
assert.equal(byLabel9.get('Lists'),'Queued');
assert.equal(byLabel9.get('Reminders'),'No new work found');
assert.notEqual(byLabel9.get('Chat coordination'),byLabel9.get('Server coordination'));
assert.ok(byLabel9.get('Inspection eligible from')&&byLabel9.get('Claim expires'));
const hidden9=inspection({coverage:'ready',discovery:{state:'PRIVATE',worker_at:'PRIVATE',chat_at:-4,office:{task:{state:'PRIVATE'}}}});
assert.doesNotMatch(JSON.stringify([hidden9,schedule9]),/PRIVATE/);
assert.match(script,/shared_question:'Grouped with the same question from another specialist'/);
console.log('SCHEDULER_DIAGNOSTICS_V9=PASS');
