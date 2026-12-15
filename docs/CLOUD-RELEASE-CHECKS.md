# Cloud checks and ZIP verification

For pull requests, changes to `upgrade.php` alone select Recovery Baseline, Cloud Workspace scope detection, Cloud Hosting, Package Entitlements and Section 14 Authority. Changes to a feature also select its existing suites. Shared bootstrap, permissions and schema filters still apply. Every merge to main retains the complete Cloud acceptance policy.

The Chat badge job runs navigation regression checks in Chromium and WebKit and exercises phone project recovery in mobile WebKit. CSS-only badge edits keep the focused Chromium path. The music browser fixture loads the production navigation guard. Phone learning tests insert private-looking digit sequences into opaque project identifiers, while retaining negative cases for leaked replies and identities.

## Packaging capacity

The 26 Cloud acceptance workflows share 18 job concurrency groups across pull requests and releases. Each group queues pending jobs with `queue: max` so a newer run does not replace an unrelated pending check. Only superseded revisions of the same pull request are canceled. The independent production packaging job uses none of these groups. This leaves headroom with 20 available runners. Other repositories, previous workflow revisions, the account limit and runner availability can still affect wait time.

## Verify a build

The existing producer stages the full deployment from the checked-out revision, then uploads the directory with hidden files. The packaging job downloads that exact Actions artifact by ID using read-only access, checks its SHA-256, verifies the expected file list and extracts it in a temporary directory. It regenerates the manifest from the extracted files and compares it to the original, including the Git tree, policy, run and attempt. No application code from the archive is executed by the verifier. A failure blocks the packaging job. A passing package check establishes archive integrity. Release approval still requires the other checks in `VP3_RELEASE_POLICY.json`.

For local regression coverage, run `node tests/ci-workflow-consolidation.mjs`, `python3 tests/verify-cloud-archive-v1.py`, `python3 tests/github-release-manifest-v1.py` and `php tests/phone-learning-privacy-v1.php`. Use `python3 tools/verify-cloud-archive-v1.py --help` to verify a production download against its original staging directory.
