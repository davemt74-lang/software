'use strict';

const fs = require('node:fs');
const vm = require('node:vm');
const assert = require('node:assert/strict');
const path = require('node:path');

// Exercise the exact formatter in the shipped Chat script without starting browser polling.
const script = fs.readFileSync(path.join(__dirname, '..', 'chat-cognitive-presentation-v510.js'), 'utf8');
const renderer = script.match(/^  function reviewDecisionLines\(reviews,id\) \{.*?^  \}/ms);
assert.ok(renderer && script.includes('parts.push(...reviewDecisionLines(current.snapshot?.engagement?.role_reviews,id))'));
const render = vm.runInNewContext('('+renderer[0]+')');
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
assert.equal(render(null, 'tasks').length, 0);
reviews.decisions = null;
assert.match(render(reviews, 'tasks').join(), /receipt unavailable/);
console.log('SPECIALIST_DIAGNOSTICS_V8=PASS');
