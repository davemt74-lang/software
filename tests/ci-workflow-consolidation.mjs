import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';

const root=process.cwd();
const workflowDir=path.join(root,'.github','workflows');
const archiveDir=path.join(root,'.github','workflow-archive');

// Supplemental development rehearsals never replace a main release gate.
// Keep each separately pinned to the integration branch and its own evidence.
const reader='vp3-reader-windows.yml';
const r7='homeserver-r7-status-phone.yml';
const rehearsals=new Map([
  [reader,'python -B tests/vp3-windows-player.py'],
  [r7,'python -B tools/homeserver-qualification-r7.py ../native'],
  ['specialist-contention.yml','tests/cloud-session-recovery-v1.mjs --phase2'],
  ['specialist-phase7.yml','tests/phase7/paired-v8.py'],
  ['specialist-remediation.yml','tests/agent-finding-proof-v9.php --chat-open'],
  ['vp3-engagement-regressions.yml','tests/ob1-engagement-regression-v1.php --chat-open'],
]);
const activeExpected=[
  ...rehearsals.keys(),
  "agent-event-infrastructure-v1920.yml",
  "authority-section14.yml",
  "browser-capture-routing-r4.yml",
  "browser-companion-transaction-control-v2280.yml",
  "browser-local-screenshots.yml",
  "client-release-intelligence-v100.yml",
  "chat-unread.yml",
  "cloud-hosting-v100.yml",
  "cognitive-loop-release-v2360.yml",
  "gmail-composer-v1.yml",
  "homeserver-runtime-journey.yml",
  "cloud-workspace.yml",
  "media-research-v1.yml",
  "music-analytics-v1.yml",
  "music-chat-v1.yml",
  "music-song-metadata-v1.yml",
  "package-entitlements-v340.yml",
  "profile-commerce-secure-file-v1130.yml",
  "public-funnel-onboarding-continuity.yml",
  "recovery-baseline.yml",
  "section15-hardware-automation.yml",
  "section16-app-control.yml",
  "specialist-management-v1.yml",
  "stem-editor-recovery.yml",
  "team-workspaces-v350.yml",
  "video-meetings-v18230.yml",
  "production-deploy-package.yml",
  "workspace-sync-v1.yml"
];

const yamlFiles=dir=>fs.readdirSync(dir).filter(name=>/\.ya?ml$/i.test(name)).sort();
const active=yamlFiles(workflowDir);
const archived=yamlFiles(archiveDir);

assert.deepEqual(active,[...activeExpected].sort(),'active GitHub workflow set drifted from the consolidated CI policy');
assert.equal(active.length,activeExpected.length,'normal CI should expose the reviewed active workflow definitions');
assert.ok(archived.length>=138,'historical workflow archive unexpectedly lost phase definitions');

const gmail=fs.readFileSync(path.join(workflowDir,'gmail-composer-v1.yml'),'utf8');
assert.match(gmail,/php:\s*\['8\.1',\s*'8\.4'\]/,'Reviewed Chat sources retain supported PHP and current runtime coverage in the Gmail gate');
// Require the MySQL 8.0 manifest used in the #1321 database checks. Check
// service declarations, not comments or arbitrary image strings in scripts.
const mysql8='mirror.gcr.io/library/mysql@sha256:7dcddc01f13bab2f15cde676d44d01f61fc9f99fe7785e86196dfc07d358ae2b';
function assertMySQL8(workflow,total,label){
  const images=Array.from(workflow.matchAll(/^    services:\r?\n      mysql:\r?\n(?:        #[^\n]*\n)*        image: (\S+)\s*$/gm),m=>m[1]);
  assert.deepEqual(images,Array(total).fill(mysql8),label+' retains every pinned native MySQL 8.0 service');
}
assertMySQL8(gmail,3,'Reviewed Chat and Gmail');
for(const [file,n] of [['cloud-workspace.yml',3],['package-entitlements-v340.yml',1],['team-workspaces-v350.yml',1],
    ['authority-section14.yml',3],['homeserver-runtime-journey.yml',2],['workspace-sync-v1.yml',1]]){
  assertMySQL8(fs.readFileSync(path.join(workflowDir,file),'utf8'),n,file);
}
assert.match(gmail,/VP3_TEST_MYSQL_DSN:\s*['"]?mysql:/,'Source authority checks require a configured native MySQL DSN');
for(const test of ['chat-sources-v1.php','chat-sources-provider-v1.php','chat-sources-homeserver-v1.php','chat-image-references-v1.php']){
  assert.ok(gmail.includes(`php tests/${test}`),`The shared Gmail gate retains native source and image coverage: ${test}`);
}
for(const test of ['chat-sources-api.mjs','chat-source-commands-browser.mjs','chat-source-commands-chat-browser.mjs','chat-browser-research-ui.mjs','chat-image-composer-browser.mjs']){
  assert.ok(gmail.includes(`node tests/${test}`),`The shared Gmail gate retains source HTTP, Chat and routing coverage: ${test}`);
}
assert.match(gmail,/chat-source-commands-v1\.\*/,'Source command changes trigger the shared Gmail gate');
assert.match(gmail,/reviewed-chat-source-command-evidence/,'Source browser screenshots remain available for review');
assert.doesNotMatch(gmail,/continue-on-error:\s*true/,'Source and Gmail failures remain blocking');
assert.ok(gmail.includes('php tests/github-failure-investigation-v1.php'),'GitHub failure investigations retain blocking tests in the shared reviewed-sources workflow');
assert.ok(gmail.includes('includes/agent-github-*.php'),'Changes to the GitHub investigation engine trigger the shared workflow');

for(const test of ['github-retry-native-v1.php','github-retry-http-v1.mjs','github-retry-browser-v1.mjs']){
  assert.ok(gmail.includes('tests/'+test),'Reviewed retries retain blocking native database, HTTP and browser coverage: '+test);
}

for(const test of ['github-dependencies-native-v1.php','github-dependencies-http-v1.mjs','github-dependencies-browser-v1.mjs']){
  assert.ok(gmail.includes('tests/'+test),'Reviewed PR dependencies retain blocking native database, HTTP and browser coverage: '+test);
}

for(const test of ['github-project-dashboard-native-v1.php','github-project-dashboard-http-v1.mjs','github-project-dashboard-browser-v1.mjs',
  'github-ci-insights-native-v1.php','github-ci-insights-http-v1.mjs','github-ci-insights-browser-v1.mjs']){
  assert.ok(gmail.includes('tests/'+test),'Private dashboard and CI evidence retain blocking native, HTTP and browser coverage: '+test);
}
assert.ok(gmail.includes('VP3_TEST_MYSQL_DSN= php tests/github-ci-insights-native-v1.php'),'CI metrics retain independent SQLite acceptance alongside native MySQL');
assert.ok(gmail.includes('includes/github-ci-*.php'),'CI service/schema changes trigger the consolidated source gate');

for(const test of ['github-release-manifest-v1.py','github-release-proof-v1.php','github-release-package-v1.php','github-release-download-v1.php','github-release-native-v1.php','github-release-installation-v1.php','github-release-http-v1.mjs','github-release-browser-v1.mjs'])assert.ok(gmail.includes('tests/'+test),'Section 10 retains blocking producer, native, archive, HTTP and browser acceptance: '+test);
assert.ok(gmail.includes('VP3_TEST_MYSQL_DSN= php tests/github-release-native-v1.php'),'Release receipts retain independent SQLite alongside native MySQL');
assert.ok(gmail.includes('fileinfo, zip'),'Release qualification installs real ZipArchive');
for(const file of ['release-receipt-1365.png','release-receipt-320.png','release-original-chat-320.png'])assert.ok(gmail.includes('test -s artifacts/chat-source-commands/github-releases/'+file),'Release browser evidence is mandatory: '+file);
for(const test of ['github-release-compatibility-v1.php','github-release-coordination-native-v1.php','homeserver-linked-release-v1.php','github-release-coordination-http-v1.mjs','homeserver-linked-upload-http-v1.mjs','github-release-coordination-browser-v1.mjs'])assert.ok(gmail.includes('tests/'+test),'Section 11 keeps protocol, native, HTTP, publisher and browser acceptance: '+test);
assert.ok(gmail.includes('VP3_TEST_MYSQL_DSN= php tests/github-release-coordination-native-v1.php'),'Section 11 retains SQLite plus MySQL');
for(const file of ['linked-plan-1365.png','linked-plan-320.png','linked-original-chat-320.png'])assert.ok(gmail.includes('test -s artifacts/chat-source-commands/github-coordination/'+file),'Coordination screenshots remain mandatory: '+file);
const deploy=fs.readFileSync(path.join(workflowDir,'production-deploy-package.yml'),'utf8');
assert.ok(deploy.includes('python3 tools/github-release-manifest-v1.py'),'Established full Cloud producer binds payload to the exact Git tree');
assert.ok(deploy.includes('VP3_RELEASE_POLICY.json'),'Established producer retains committed release policy');
const phoneEditor=fs.readFileSync(path.join(workflowDir,'package-entitlements-v340.yml'),'utf8');
for(const test of ['phone-media-submission-v1.php','agent-video-specialist-v1.php','agent-video-specialist-dom-v1.mjs',
  'phone-media-submission-http-v1.mjs','phone-media-editor-v1.mjs','video-editor-canonical.mjs',
  'phone-project-routing-v1.php','phone-project-routing-mysql-v1.php','phone-project-routing-http-v1.mjs',
  'phone-project-routing-dom-v1.mjs','phone-project-companion-dom-v1.mjs']){
  assert.ok(phoneEditor.includes('tests/'+test),`Phone/editor coverage stays in the consolidated Phone gate: ${test}`);
}
assert.doesNotMatch(phoneEditor,/continue-on-error:\s*true/,'Phone/editor failures remain blocking');
assert.doesNotMatch(deploy,/\npull_request:/,'Production Deploy must not build artifacts for pull requests');
assert.match(deploy,/push:\s*\n\s*branches:\s*\[main\]/,'Production Deploy must run on merged main');

const browser=fs.readFileSync(path.join(workflowDir,'browser-companion-transaction-control-v2280.yml'),'utf8');
assert.doesNotMatch(browser,/\n\s{2}package:\s*\n/,'historical v22.80 workflow must not remain an artifact authority');
assert.match(browser,/browser-companion-transaction-release-gate-v2280\.mjs/,'Browser cumulative regression release gate must remain');

assert.ok(browser.includes("      - '**/annotated-*'"), 'Annotated API, service and test changes trigger Browser Companion');
for (const [extension, runtime] of [['php','php'], ['mjs','node']]) {
  assert.ok(browser.includes(`for suite in tests/annotated-*.${extension}; do ${runtime} "$suite"; done`),
    'Browser Companion runs the Annotated ' + extension + ' contracts');
}

const music=fs.readFileSync(path.join(workflowDir,'music-song-metadata-v1.yml'),'utf8');
assert.match(music,/pull_request:\s*\n\s+paths:/,'Music integration gate must remain path-filtered');
assert.match(music,/\n\s+workflow_dispatch:/,'Music integration gate must remain manually runnable');
assertMySQL8(music,3,'Music catalog');
assert.match(music,/MUSIC_TEST_MYSQL_DSN:\s*['"]?mysql:/,'Music MySQL acceptance must receive a configured DSN instead of silently skipping');
assert.match(music,/run:\s*php tests\/music-song-metadata-mysql-v1\.php/,'Music native MySQL migration and transaction checks must remain');
assert.match(music,/run:\s*node tests\/music-song-metadata-browser-v1\.mjs/,'Music desktop and phone editor acceptance must remain');
assert.match(music,/push:\s*\n\s+branches:\s*\[main\]/,'Music acceptance must verify relevant merged main changes');
assert.match(music,/node tests\/music-listening-api-v1\.mjs/,'Native listening must exercise the real HTTP boundary');
assert.match(music,/run:\s*php tests\/music-listening-mysql-v1\.php/,'Native listening must retain MySQL receipt and transaction acceptance');
assert.match(music,/run:\s*node tests\/music-listening-browser-v1\.mjs/,'Native playback recovery must run in a browser');
assert.doesNotMatch(music,/continue-on-error:\s*true/,'Music integration failures must not be downgraded to advisory checks');

const analytics=fs.readFileSync(path.join(workflowDir,'music-analytics-v1.yml'),'utf8');
assert.match(analytics,/pull_request:\s*\n\s+paths:/,'Artist analytics acceptance must remain path-filtered');
assert.match(analytics,/push:\s*\n\s+branches:\s*\[main\]/,'Artist analytics must verify relevant merged main changes');
assert.match(analytics,/\n\s+workflow_dispatch:/,'Artist analytics must remain manually runnable');
assertMySQL8(analytics,1,'Artist analytics');
assert.match(analytics,/MUSIC_TEST_MYSQL_DSN:\s*['"]?mysql:/,'Analytics MySQL checks require a configured DSN instead of silently skipping');
assert.match(analytics,/run:\s*php tests\/music-analytics-v1\.php/,'Artist analytics must retain service and snapshot acceptance');
assert.match(analytics,/run:\s*node tests\/music-analytics-api-v1\.mjs/,'Artist analytics must exercise actual HTTP authority');
assert.match(analytics,/run:\s*php tests\/music-analytics-mysql-v1\.php/,'Artist analytics must retain native MySQL reporting acceptance');
assert.match(analytics,/browser:\s*\[chromium,\s*webkit\]/,'Artist analytics must retain Chromium and WebKit acceptance');
assert.match(analytics,/run:\s*node tests\/music-analytics-browser-v1\.mjs/,'Artist analytics must exercise the real workspace browser flow');
assert.doesNotMatch(analytics,/continue-on-error:\s*true/,'Artist analytics failures must not be downgraded to advisory checks');

const musicChat=fs.readFileSync(path.join(workflowDir,'music-chat-v1.yml'),'utf8');
assert.match(musicChat,/pull_request:\s*\n\s+paths:/,'Music Chat acceptance must remain path-filtered');
assert.match(musicChat,/push:\s*\n\s+branches:\s*\[main\]/,'Music Chat acceptance must verify relevant merged main changes');
assert.match(musicChat,/\n\s+workflow_dispatch:/,'Music Chat acceptance must remain manually runnable');
assert.match(musicChat,/image:\s*mysql:8\.0/,'Music Chat must retain real MySQL acceptance');
assert.match(musicChat,/MUSIC_TEST_MYSQL_DSN:\s*['"]?mysql:/,'Music Chat MySQL checks require a configured DSN instead of silently skipping');
assert.match(musicChat,/run:\s*php tests\/music-chat-library-mysql-v1\.php/,'Music Chat must retain native MySQL transactions and independent request races');
assert.match(musicChat,/php tests\/music-chat-intent-v1\.php/,'Music Chat must exercise explicit intent, exact counts and source selection');
assert.match(musicChat,/php tests\/music-chat-library-v1\.php/,'Music Chat must retain private SQLite storage and current authority acceptance');
assert.match(musicChat,/node tests\/music-chat-api-v1\.mjs/,'Music Chat must exercise the actual HTTP access and mutation boundary');
assert.match(musicChat,/node tests\/music-chat-runtime-v1\.mjs/,'Music Chat must exercise shared response assembly and restoration');
assert.match(musicChat,/php-version:\s*['"]8\.1['"]/,'Music Chat must retain its supported PHP compatibility gate');
assert.match(musicChat,/php tests\/agent-connection-youtube-chat-v1\.php/,'Music Chat must preserve existing YouTube request and history regressions');
assert.match(musicChat,/php tests\/agent-connection-youtube-playlists-v1\.php/,'Music Chat must preserve existing YouTube playlist regressions');
assert.match(musicChat,/browser:\s*\[chromium,\s*webkit\]/,'Music Chat must retain Chromium and WebKit acceptance');
assert.match(musicChat,/run:\s*node tests\/music-chat-browser-v1\.mjs/,'Music Chat must exercise real browser requests and source switching');
assert.match(musicChat,/actions\/upload-artifact@v4/,'Music Chat browser evidence must remain available for release review');
assert.match(musicChat,/includes\/music-history-\*\.php/,'Shared Music Chat gate must include history source changes');
assert.match(musicChat,/php tests\/music-history-intent-v1\.php/,'History requests must retain exact source/date/time intent checks');
assert.match(musicChat,/php tests\/music-history-v1\.php/,'History must retain real SQLite filters, repeated receipts and pagination');
assert.match(musicChat,/run:\s*php tests\/music-history-mysql-v1\.php/,'History must retain native prepared MySQL acceptance');
assert.match(musicChat,/node tests\/music-history-api-v1\.mjs/,'History must retain actual HTTP authority and exact selected actions');
assert.match(musicChat,/node tests\/music-history-runtime-v1\.mjs/,'History must retain typed and voice restoration checks');
assert.match(musicChat,/run:\s*node tests\/music-history-browser-v1\.mjs/,'History must retain real browser queries and selected playback');
assert.doesNotMatch(musicChat,/continue-on-error:\s*true/,'Music Chat failures must not be downgraded to advisory checks');

const research=fs.readFileSync(path.join(workflowDir,'media-research-v1.yml'),'utf8');
assert.match(research,/pull_request:\s*\n\s+paths:/,'Media research acceptance must remain path-filtered');
assert.match(research,/push:\s*\n\s+branches:\s*\[main\]/,'Media research must verify relevant merged main changes');
assert.match(research,/\n\s+workflow_dispatch:/,'Media research must remain manually runnable');
assert.match(research,/image:\s*mysql:8\.0/,'Media research must retain native MySQL acceptance');
assert.match(research,/MEDIA_RESEARCH_MYSQL_DSN:\s*['"]?mysql:/,'Research MySQL checks require an explicit DSN');
assert.match(research,/php tests\/media-research-mysql\.php/,'The archive must retain native database authority and transaction coverage');
assert.match(research,/php tests\/media-research-reminders-mysql\.php/,'Source-bound reminders must retain native database coverage');
assert.match(research,/node tests\/media-research-api-v1\.mjs/,'Research must exercise actual HTTP, typed and voice boundaries');
assert.match(research,/browser:\s*\[chromium,\s*webkit\]/,'Research must retain Chromium and WebKit acceptance');
assert.match(research,/node tests\/media-research-browser-v1\.mjs/,'Research must exercise its actual browser journey');
assert.match(research,/if-no-files-found:\s*error/,'Research visual evidence must be required for review');
assert.doesNotMatch(research,/continue-on-error:\s*true/,'Research failures must not become advisory checks');

const specialists=fs.readFileSync(path.join(workflowDir,'specialist-management-v1.yml'),'utf8');
assert.match(specialists,/\n\s+pull_request:/,'Specialist management must verify pull requests');
assert.match(specialists,/push:\s*\n\s+branches:\s*\[main\]/,'Specialist management must verify merged main');
assert.match(specialists,/\n\s+workflow_dispatch:/,'Specialist management must remain manually runnable');
assert.match(specialists,/php:\s*\['8\.1',\s*'8\.4'\]/,'Specialist management must retain supported PHP and current runtime coverage');
assertMySQL8(specialists,3,'Specialist management');
assert.match(specialists,/VP3_TEST_MYSQL_DSN:\s*['"]?mysql:/,'Specialist concurrency checks require an explicit native MySQL DSN');
for(const test of [
  'agent-specialist-management-v1.php','agent-specialist-package-v1.php','agent-brain-soul-v1.php',
  'agent-specialist-runtime-v1.php','agent-specialist-runtime-jobs-v1.php','agent-specialist-initiative-v1.php',
  'agent-specialist-native-v1.php','agent-specialist-direct-v1.php','agent-specialist-email-canvas-v1.php',
  'agent-specialist-initiative-recovery-v1.php','agent-specialist-management-mysql-v1.php',
  'specialist-permissions-current-mysql-v1.php','agent-specialist-gmail-v1.php','ai-service-usage-v1.php',
  'agent-specialist-usage-v1.php','specialist-usage-balance-v1.php','ai-usage-report-v1.php','ai-usage-accounting-v032.php',
  'agent-specialist-pricing-v1.php','specialist-pricing-context-v1.php'
]){
  assert.ok(specialists.includes(`php tests/${test}`),`Specialist policy, runtime and accounting acceptance must retain ${test}`);
}
for(const test of ['specialist-management-http-v1.mjs','specialist-management-browser-v1.mjs','specialist-management-http-browser-v1.mjs',
  'specialist-usage-http-v1.mjs','specialist-usage-browser-v1.mjs','specialist-usage-http-browser-v1.mjs','ai-usage-report-browser-v1.mjs',
  'specialist-pricing-http-v1.mjs','specialist-pricing-browser-v1.mjs','specialist-pricing-http-browser-v1.mjs']){
  assert.ok(specialists.includes(`node tests/${test}`),`Specialist user/admin HTTP and desktop/mobile acceptance must retain ${test}`);
}
assert.match(specialists,/actions\/upload-artifact@v4/,'Specialist browser evidence must remain available for release review');
for(const command of ['php tests/agent-specialist-usage-v1.php mysql','php tests/specialist-usage-balance-v1.php mysql',
  'php tests/ai-usage-report-v1.php mysql','node tests/specialist-usage-http-v1.mjs mysql',
  'node tests/specialist-pricing-http-v1.mjs mysql','node tests/specialist-pricing-http-browser-v1.mjs mysql']){
  assert.ok(specialists.includes(command),`Specialist usage must retain native MySQL acceptance: ${command}`);
}
assert.doesNotMatch(specialists,/continue-on-error:\s*true/,'Specialist management failures must not become advisory checks');
assert.match(specialists,/VP3_SM2B_SCREENSHOT_DIR:\s*artifacts\/specialist-pricing/,'Package pricing must retain reviewable browser evidence');

const hardware=fs.readFileSync(path.join(workflowDir,'section15-hardware-automation.yml'),'utf8');
assert.match(hardware,/pull_request:\s*\n\s+paths:/,'Hardware acceptance remains path-filtered');
assert.match(hardware,/push:\s*\n\s+branches:\s*\[main\]/,'Hardware acceptance must verify relevant merged main changes');
assertMySQL8(hardware,1,'Hardware Builds');
assert.match(hardware,/VP3_TEST_MYSQL_DSN:\s*['"]?mysql:/,'Hardware Builds MySQL acceptance receives an explicit DSN');
for(const command of ['php tests/hardware-builds-v1.php','node tests/hardware-builds-browser-v1.mjs',
  'php tests/hardware-store-v1.php','php tests/hardware-store-payments-v1.php',
  'php tests/hardware-store-concurrency-v1.php','node tests/hardware-store-browser-v1.mjs',
  'php tests/hardware-owned-v1.php','php tests/hardware-tracky-v1.php','node tests/hardware-owned-browser-v1.mjs',
  'php tests/hardware-owned-concurrency-v1.php',
  'tests/hardware_automation_section15.php','tests/homeserver-v233-governed-actions-unit.php',
  'node tests/homeserver-v233-governed-actions-contract.mjs','bash tools/install-ci-chromium.sh']){
  assert.ok(hardware.includes(command),`Hardware gate must retain ${command}`);
}
assert.match(hardware,/if-no-files-found:\s*error/,'Hardware browser evidence must remain required');
assert.doesNotMatch(hardware,/continue-on-error:\s*true/,'Hardware failures remain blocking');

const policy=JSON.parse(fs.readFileSync(path.join(root,'VP3_RELEASE_POLICY.json'),'utf8'));
const paired="homeserver-runtime-journey.yml";
const acceptance=active.filter(file=>!rehearsals.has(file) && file!==paired && '.github/workflows/'+file!==policy.packager_workflow);
assert.deepEqual([...policy.required_workflows].sort(),acceptance.map(file=>'.github/workflows/'+file).sort(),
  'release approval must require every acceptance suite on the merged revision');
for(const file of active){
  const source=fs.readFileSync(path.join(workflowDir,file),'utf8');
  const push=source.match(/^  push:[^\n]*\n((?:    [^\n]*(?:\n|$))*)/m)?.[1] || '';
  if(rehearsals.has(file)){
    if(file===reader){
      assert.match(push,/^    branches: \[fix\/connect-artist-verification\]$/m);
      assert.match(source,/^    runs-on: windows-2025$/m);
      assert.match(source,/^        run: go test -count=1 -v \.$/m);
      for(const item of ['tests/vp3-windows-player.py','vp3-player.php','assets/vp3-player/**','assets/vp3m/**'])
        assert.ok(push.includes("'"+item+"'"),'Windows recovery trigger missing '+item);
    } else if(file===r7){
      assert.match(push,/^    branches: \[codex\/r7-cloud-status-phone\]$/m);
      assertMySQL8(source,2,'R7 diagnostics and compatibility');
      assert.match(source,/^      mariadb:\n        image: mariadb:11\.8$/m);
      for(const command of ['db_check mysql 3306','db_check mariadb 3307','php tests/fourbag-connect-v33.php','php tests/fitness-r29.php'])
        assert.ok(source.includes(command),'R7 integration must retain '+command);
    } else assert.match(push,/^    branches: \[vp3-specialist-remediation\]$/m);
    assert.equal(push.match(/^    branches(?:-ignore)?:/gm)?.length,1);
    assert.match(source,/^permissions:\n  contents: read\njobs:/m);
    assert.doesNotMatch(source,/continue-on-error:\s*true/);
    if (file === 'specialist-contention.yml' || file === 'specialist-remediation.yml') {
      assert.ok(source.includes('  group: ${{ github.workflow }}-${{ github.event_name }}-${{ github.run_attempt == 1 && github.event.pull_request.number || github.run_id }}-${{ github.run_attempt }}'),
        file+' isolates each workflow, PR, push and rerun');
      assert.ok(source.includes("  cancel-in-progress: ${{ github.event_name == 'pull_request' && github.run_attempt == 1 }}"),
        file+' only cancels superseded PR checks');
    }
    assert.ok(source.includes(rehearsals.get(file)),file+' must retain its rehearsal checks');
    continue;
  }
  assert.match(push,/\bmain\b/,file+' must verify the main release');
  if(file===paired){
    assert.match(push,/paths:/);
    assert.match(push,/VP3_LINKED_RELEASE\.json/);
    assert.doesNotMatch(push,/canvas|chat\.js/);
    continue;
  }
  assert.doesNotMatch(push,/^    paths(?:-ignore)?:/m,file+' must run for every release');
}
const badges=fs.readFileSync(path.join(workflowDir,'chat-unread.yml'),'utf8');
for(const test of ['agent-chat-read-api','chat-message-unread-browser','phone-workspace-v1-browser']){
  assert.ok(badges.includes('node tests/'+test+'.mjs'),'Badge edits must exercise '+test);
}

for(const name of archived){
  assert.ok(!active.includes(name),`historical workflow ${name} must not be both active and archived`);
}

// Every Cloud acceptance job shares one of 18 repository-wide groups. A
// single-pending concurrency group would discard proofs across unrelated SHAs.
const groups=new Set();
const upgradeReview=[];
for(const file of acceptance){
  const source=fs.readFileSync(path.join(workflowDir,file),'utf8');
  const jobs=source.split(/^jobs:\s*$/m)[1].split(/^  [\w-]+:\s*$/m).slice(1);
  assert.ok(jobs.length,file+' has no Cloud jobs');
  for(const job of jobs){
    const group=job.match(/^    concurrency:\n      group: vp3-cloud-test-(.+)\n      queue: max$/m)?.[1];
    assert.ok(group,file+' must queue every acceptance job without canceling pending releases');
    const slots=/^\d+$/.test(group)?[group]:[...group.matchAll(/(?:&&|\|\|) '(\d+)'/g)].map(m=>m[1]);
    assert.ok(slots.length && slots.every(id=>Number(id)>=1 && Number(id)<=18),file+' exceeds the Cloud runner budget');
    slots.forEach(id=>groups.add(id));
  }
  const filter=source.match(/^  pull_request:\s*\n((?:    .*\n)+)/m)?.[1]||'';
  if(/- ["']upgrade\.php["']/.test(filter) || filter.includes('paths-ignore:'))upgradeReview.push(file);
}
assert.equal(groups.size,18);
assert.deepEqual(upgradeReview.sort(),['authority-section14.yml','cloud-hosting-v100.yml','cloud-workspace.yml',
  'package-entitlements-v340.yml','recovery-baseline.yml']);
assert.doesNotMatch(deploy,/vp3-cloud-test-|^    needs:/m);
for(const token of ['include-hidden-files: true','steps.cloud.outputs.artifact-id','steps.cloud.outputs.artifact-digest',
  'python3 tools/verify-cloud-archive-v1.py'])assert.ok(deploy.includes(token),'Missing Cloud archive check '+token);
for(const token of ['page-navigation-v1.js','VP3_REPLY_WEBKIT=1 node tests/page-navigation-v1.mjs',
  'VP3_PROJECT_OWNER_WEBKIT','node tests/phone-work-browser-v1.mjs --recovery'])assert.ok(badges.includes(token),'Missing WebKit coverage '+token);
assert.ok(phoneEditor.includes('php tests/phone-learning-privacy-v1.php'));
for(const flag of ['--learning','--learning --decisions','--recovery']){
  assert.equal(phoneEditor.split('php tests/phone-work-v1.php '+flag+'\n').length-1,2,'Retain SQLite and MySQL for '+flag);
}

console.log(`CI_WORKFLOW_CONSOLIDATION=PASS active=${active.length} archived=${archived.length}`);
