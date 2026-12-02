# Section 8 — Private GitHub project dashboard

The signed-in user's GitHub specialist workspace now opens an **Overview** of
permitted saved watches and original private Chat watch groups. **Watches & pull
requests** retains the existing source browser and watch controls. The Overview
reads saved observations only: opening, filtering or refreshing it does not
contact GitHub, dispatch a model, update Chat, create a watch or approve a write.
The existing server worker remains responsible for background observations.

Main Admin has a separate **GitHub connection status by user** link in
Connections. It shows VP3 user identity and saved connected, disconnected or
needs-reconnect status only. Its service selects no GitHub login, repository,
PR, token, code, log, policy or private Chat. Administrator roles cannot substitute
for another owner at the user-dashboard service or controller. Sharing is not
implemented. A saved connected status is not a live GitHub permission test.

## Behavior and limits

- Counts and repository, original-group and status filters operate on the owner's
  bounded set of at most 50 saved watches. Group selection covers the current
  ten-group page; Previous/Next navigates stable descending creation/id cursors.
- Cards show the exact saved PR head/base commits, branches, discovered check
  counts, last successful check, watch status and current worker/source health.
  Unknown mergeability, no successful checks, omitted checks, cancellations,
  stale sources and overdue workers cannot become passing observations.
  “Discovered checks passed” neither certifies branch rules nor authorizes merge.
- Private group cards reuse Section 7's reviewed dependency order and transitive
  blockers. Changed heads, grant changes and unsatisfied prerequisite merges keep
  their native meanings. The only group action opens its original private Agent
  and conversation; review and write authority stay in that Chat.
- Each read rechecks signed-in ownership, active account, participant exclusion,
  current grant/repository policy and saved watch generations. Private groups
  additionally require Agent reading, a current private owner Chat, its original
  assistant-card marker and unchanged membership/plan generations. Loss during
  projection rejects the complete response. Removed access redacts saved source
  identities. Missing optional dependency storage preserves normal watch cards.
- JSON controllers accept only an allowlist of fields and bounded POST bodies,
  with current CSRF and owner binding. Private responses use no-store. Reads
  create neither schema nor records. No new migration, cron or App permission
  is introduced by Section 8.
- Both views refresh saved records every minute while visible. Abort/sequence
  guards prevent late responses after navigation or access withdrawal; error,
  hidden-page, page-exit and owner-switch handling clears private rendered data.
  Titles/names use literal text, same-origin Chat links are validated, and PR
  links are reconstructed from validated repository/number fields.

## Software-verifiable scoring

The target is **10/10 for every row**. Scores below describe current evidence,
not an authorization to merge with missing hosted acceptance.

| Item | Current score | Evidence needed for 10/10 |
| --- | --- | --- |
| Signed-in owner isolation and fresh account access | 10/10 | Native SQLite/MariaDB plus real HTTP owner/admin/participant/revocation checks pass |
| Main Admin status-only privacy; sharing absent | 10/10 | Explicit field whitelist, poison credential data, role/permission loss and HTTP isolation pass |
| Exact, fresh and truthful observations | 10/10 | Head/base pins; missing, omitted, cancelled, unknown, stale and worker-health cases pass |
| Counts and repository/group/status filters | 8/10 | Native counts pass; production browser controls must pass on this exact head |
| Dependency order and transitive blockers | 10/10 | Native projection and existing dependency native/HTTP regressions pass |
| Original private Chat authority and withdrawal | 10/10 | Exact Agent/Chat/marker, sharing withdrawal and interleaved revocations pass |
| No hidden provider/model/write effects on reads | 10/10 | Whole-database snapshots and transport/model counters remain unchanged |
| Bounded pagination and upgrade/retry recovery | 10/10 | Native group/user pages, malformed cursors and missing optional storage pass |
| Desktop/320px, keyboard, literal data and stale-response handling | 7/10 | Production browser suite and retained desktop/320px images remain blocking |
| Exact-current-head supported-runtime and full regression release gates | 7/10 | Complete hosted discovery, PHP 8.1/8.4 native MySQL+SQLite, HTTP/browser and all applicable workflows must succeed |

## Validation

Local qualification: `GITHUB_PROJECT_DASHBOARD_NATIVE_V1=PASS 60` on SQLite and
MariaDB, `GITHUB_PROJECT_DASHBOARD_HTTP_V1=PASS 28`, existing dependency native
36/HTTP 13 and retry native 39. Both production pages render with their real
shared headers/navigation. Only host authentication/navigation seams and provider
transports are synthetic in the disposable HTTP/browser host.

The new production browser journey covers owner/Admin isolation, status/filter
changes, original Chat navigation, keyboard tabs, literal provider titles and
VP3 names, a deliberately delayed stale response, access loss, user pagination,
no nested scroll regions and desktop/320px wrapping. Local Chromium is blocked
by the environment's Unix socket restriction. Its launch failure is not a pass.
The suite is blocking in **Gmail, Reviewed Sources and Images**, with screenshots
retained under `reviewed-chat-source-command-evidence/github-dashboard/`.

Keep this PR separate from Section 7. While #1047 remains open, its base is
`feature/github-pr-dependencies-v1`. Once Section 7 merges, retarget to main,
preserve concurrent work and qualify the exact resulting revision again. Never
merge the dashboard into the Section 7 feature branch. Update the scores and PR
validation record only after the required evidence is actually reviewed.
