# Reviewed GitHub workflow retries

Section 6 adds a separately reviewed failed-job retry to the original private Chat
watch card. It does not reuse repair-publication consent. Its only external write
is `POST /repos/{owner}/{repo}/actions/runs/{id}/rerun-failed-jobs`; dependent jobs
may also run. GitHub App Actions write and the user's repository write permission
are checked through the connected user's current installed grant.

The two-minute review is HMAC-bound to the current owner grant and exact PR head,
base, run, attempt, workflow and complete bounded failed-job list. It requires an
active recent watch, the original saved card, enabled GitHub specialist, updates,
Agent access and a separate default-off retry preference. The original App
manifest remains read-only. Source reads use a bounded client and shared provider
backoff. No provider or model calls occur during stored-status projection.

A receipt is reserved before dispatch under the existing browser/session and
owner transaction gates. A unique repository/run/attempt constraint fences
concurrent or cross-Chat approvals. Fresh PR/run reads and a final browser/grant
check precede the fixed non-redirecting, non-retrying POST. Ambiguous acknowledgments
are retained; neither reads nor workers can redispatch them. Confirmed acceptance
is kept distinct from observation of a later attempt with unknown initiator.

The ordinary source watch updates the same receipt and existing Chat outbox.
New attempts are observed only on the pinned head/base and run. Another failure
requires new consent. Generic stored model context and the original message stay
unchanged. Owner access changes withdraw private proof. Optional projection
failures cannot discard a verified core source observation.

## Verification checklist

Each row must pass before declaring software verification complete. Hosted
qualification of the published head and a guarded merge remain release gates.

| Criterion | Evidence |
| --- | --- |
| Exact source and complete bounded jobs | Native SQLite/MySQL suites reject changed head/base, run, attempt, identity and job coverage |
| Separate consent and least authority | Default-off preference, installed Actions write, repository push, specialist and original Chat gates |
| Durable duplicate prevention | Native receipt uniqueness and three concurrent actual HTTP approvals produce one POST |
| Honest interruption recovery | Lost response retained; duplicate approvals, status reads and worker observations perform no second write |
| Fresh dispatch authority | Source drift after reservation, expired/forged review and changed browser binding fence writes |
| Shared provider backoff | Read/POST rate limits preserve the credential-wide watch pause |
| Closed-browser follow-through | Actual HTTP fixture runs the existing server watch through later running/passing attempts |
| Private original Chat delivery | One message/card, literal provider text, no token/body leakage, current access withdrawal |
| Desktop/mobile/keyboard usability | Production Chat browser journey with 1180/320-pixel screenshots and Escape focus restoration |
| Release quality | Existing regression suites, consolidated native MySQL/PHP matrix, HTTP/browser gate and all applicable current-head checks |

Deployment and live-installation boundaries:
[GITHUB-WORKFLOW-RETRIES-DEPLOY.txt](GITHUB-WORKFLOW-RETRIES-DEPLOY.txt).

API reference: [GitHub workflow runs](https://docs.github.com/en/rest/actions/workflow-runs#re-run-failed-jobs-from-a-workflow-run).
