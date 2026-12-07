# Specialist Training

## First release

Operator → Connections → Specialist Training opens two paths. **Learn incoming calls** saves four checkpoints against the account. **Test my setup** saves a diagnostic attempt for an assigned number, with its date and starting browser family. The two paths use the same call receipts. Only lesson attempts contribute to course progress. A user can return to an unfinished attempt or finish a test with unconfirmed results. Running the Cloud database upgrade installs the attempt table.

A playback receipt can establish that a browser reported playback. The learner separately says whether they heard it. The voicemail step binds to the second call’s saved recording. The original-line exercise checks the learner’s answer in a practice review. It places no outbound call. The copied report contains fixed check names, timestamps, browser family and the last four digits of the assigned line. The private attempt retains source identifiers so the user can resume. It stores no recordings, transcripts or caller names.

## What the platform already records

| Existing source | What it can establish | How to reuse it |
| --- | --- | --- |
| includes/onboarding-intelligence.php | Account onboarding step, draft, interests, and dismissal | Offer relevant courses after setup and preserve the user's choice to defer. |
| includes/chat-onboarding-v241.php | Workspace availability, permission, configuration and activation status | Explain prerequisites before practice. A configured service still needs its own exercise. |
| includes/agent-onboarding-skill-v100.php | Read-only Agent view of onboarding and canonical account/device verification | Give the Agent a similarly scoped progress reader for “where did I leave off?” |
| includes/agent-visual-onboarding-v120.php | Visual setup, device readiness, and consent | Start visual lessons only after the current user grants the required sharing permission. |
| includes/agent-specialist-catalog-v1.php | 26 stable specialist identifiers, permissions, slot groups and admin-only roles | Key lessons by catalog ID and version. Check current access before showing practice data or opening the specialist. |

## Proposed first exercise for each specialist

These are curriculum candidates. Operator is implemented. The other rows describe the next exercise and the evidence adapter to verify before shipping it.

| Specialist | Guided steps | Evidence of the skill |
| --- | --- | --- |
| Operator | Receive two calls, inspect Chat and voicemail, identify the original callback line | Two distinct inbound receipts, playback and hearing recorded separately, matching voicemail, correct line |
| Tasks & Lists | Make a practice list, add an item, mark it complete, reopen the list | Same owner, list and item, with a saved completion |
| Planning & Scheduling | Create a practice event, reschedule it, inspect the updated time | Same event ID with the new time and selected timezone |
| Research | Save a finding, open its source, identify which claim the source supports | Saved source reference and a correct claim-to-source choice |
| Production | Create a practice story, save its shot list, reopen it in order | Saved story and ordered shot IDs |
| Brainstorm | Compare three candidate ideas, choose one, revise it after a constraint changes | Learner explains the choice and saves the revision |
| Curiosity | Review an Agent question, answer or defer it, find the result | Explicit decision on the same question |
| Profile | Open a private preview, review the public knowledge selection, identify what a visitor may see | Preview plus a correct visibility choice |
| Media & Entertainment | Build a short queue, reorder tracks, resume playback | Saved order and a playback receipt |
| Gmail | Select an approved practice message, review its scope, draft a reply | Owner-authorized source and saved draft; sending is a separate action |
| GitHub | Select a permitted repository and PR, locate a failing check, identify the blocking job | PR, commit and job match the selected fixture |
| Coding | Open a practice project, edit a component, run a check, inspect the result | Saved revision and check on that revision |
| App Suggestions | Review a suggested app, inspect its intended use, save or dismiss it | Decision tied to one suggestion in the shared Coding slot |
| Transcriptions | Open a permitted recording, inspect a segment, review a correction | Revision tied to the original segment |
| Video Specialist | Select approved takes, order them, preview a rough cut | Draft references the approved takes in the chosen order |
| Agent Images | Select an authorized reference, prepare a prompt, review a sample revision | Reference and reviewed revision; use a sample before any paid generation |
| Annotation | Annotate a practice passage, reopen the source, locate the exact highlight | Saved annotation anchored to the same source |
| Canvas Apps | Open a sample canvas, change it, save and reopen the revision | Same project and saved state |
| Missions | Define an objective, inspect a checkpoint, distinguish a proposed outcome from a verified one | Correct status choice against a mission receipt |
| Connected Sites | Inspect an authorized connection, locate the last successful check, explain what it tested | Selected site and dated connection receipt |
| Advertising Specialist | Review a private test campaign, inspect its placement and purchase trace | Correct campaign and private test order; no billable impression required |
| Marketing | Review a campaign result and draft a follow-up for its audience | Draft linked to the campaign and chosen metric |
| Commerce | Find a test order, inspect its payment state, trace a fixture refund | Order and refund refer to the same test transaction |
| Agent Eyes | Grant a scoped camera or screen share, inspect the preview, stop sharing | Consent and stop events from the same session |
| Location | Share a practice trip, inspect the destination, end sharing | Session ended; course credit needs no coordinates |
| Agent Development | Review a proposed workflow change, run a fixture and interpret its result | Admin-only exercise tied to the tested workflow revision |

## Proposed platform progress model

The central training home should answer three questions for the signed-in user: Which lessons can I start? Where can I resume? Which skills have I demonstrated? Start with Tasks & Lists, Planning, and Production alongside Operator. Their saved records make verification concrete without requiring a live service. Keep locked specialists out of the recommended queue. Let the user browse available lessons and repeat them in any order.

| Record | Proposed fields | What it means |
| --- | --- | --- |
| Lesson definition | Stable specialist ID, lesson ID and version, capability, prerequisites, ordered skill IDs, instructions and verifier | The published learning contract |
| Learner attempt | Owner, lesson/version, practice or setup-test mode, start/update time, resume position, optional resource binding | One visit or a resumed exercise |
| Checkpoint evidence | Attempt, skill ID, evidence type, minimal source reference, verified time, outcome | Distinguishes reading, self-report, observed action and a checked answer |
| Learner skill summary | Owner, skill ID, relevant lesson version, best verified achievement, last practice date | An explanation the learner can inspect, with a suggested next step |
| Setup result | Owner, resource, coarse client, test date, per-check result | A dated operational result for a particular setup |

**Knowledge is a claim with evidence.** Opening instructions means introduced. Completing a guided action means practiced. A correct decision or independently verified outcome can support demonstrated, limited to that skill and version. A skipped lesson, lost receipt or broken device leaves the result unknown. A failed setup test does not erase earlier learning. Show “3 of 5 skills demonstrated” only when each counted skill has a defined verifier and observable evidence. Avoid an overall knowledge percentage across unrelated specialists.

**Access and lifecycle.** Owners should see and export their own progress. Start with private progress and explicit sharing if team or trainer views are introduced. Recheck specialist permissions when following a source link. If a source disappears, preserve the dated achievement and mark the source unavailable. Define reset, deletion and retention with the account lifecycle before collecting cross-specialist history. Changes to assessment criteria get a new version; carry credit forward only for skills with unchanged meaning. The Agent should read a small progress summary on request and respect dismissals.

**Rollout and acceptance**

1. Ship the Operator pilot. Verify cross-account isolation, two distinct calls, interrupted attempts, repeated form submissions, changed assignments, masked reports and callback review without dialing.
2. Add a private training home and a versioned registry. Register the first four courses. Offer Resume and Practice again, and verify that setup tests never award lesson credit.
3. Add skill-level evidence and a learner-facing “Why this is complete” view. Test permission loss, deleted sources, content revisions, explicit reset and multi-device resume.
4. Pilot the remaining specialists in groups by evidence type. Exercise privileged actions, external sends, paid providers, hardware and live services with clearly marked practice fixtures before enabling optional real-world exercises.

## Account dashboard and first list

Open **Specialist Training** in the member menu to see every registered specialist, including those turned off or restricted for the account. Published courses show earned checkpoints and a way back to the lesson. Upcoming courses have no progress score. Operator setup tests are excluded.

**Edit specialist** opens the selected entry in Chat Settings. The same private editor manages the display name, activity and versioned Soul. A specialist photo references an owned JPEG, PNG or WebP in Media Library. Clearing the photo removes the association and leaves the media asset available.

**My first list** saves a real list and task in the main Agent workspace through the existing task controls. The four checkpoints are list creation, item creation, completion and reopening the list with the same completed item. Each checkpoint and its native change commit together. Practicing with a new list preserves the earlier records and best verified progress.

A specialist can have multiple lessons. When shared shopping practice is installed, Tasks & Lists also shows its three native checkpoints and returns the owner to the latest eligible Agent workspace. Each published lesson counts once in the dashboard total.

The curriculum in `includes/specialist-training-curriculum-v1.php` lists two or more lessons for every canonical specialist. A lesson is identified by its specialist ID and lesson key. A new published lesson registers its own progress reader, checkpoint count, availability, and launch or resume URL. The dashboard renders the same course collection for every specialist. Planned lessons stay visible beside published lessons and contribute no completion credit. One edit action always refers to the specialist profile shared by its lessons.
