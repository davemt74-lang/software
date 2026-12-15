# Cloud checks and ZIP verification

For pull requests, changes to `upgrade.php` alone select Recovery Baseline, Cloud Workspace scope detection, Cloud Hosting, Package Entitlements and Section 14 Authority. Changes to a feature also select its existing suites. Shared bootstrap, permissions and schema filters still apply. Every merge to main retains the complete Cloud acceptance policy.

The Chat badge job runs navigation regression checks in Chromium and WebKit and exercises phone project recovery in mobile WebKit. CSS-only badge edits keep the focused Chromium path. The music browser fixture loads the production navigation guard. Phone learning tests insert private-looking digit sequences into opaque project identifiers, while retaining negative cases for leaked replies and identities.

## Packaging capacity

The 26 Cloud acceptance workflows share 18 job concurrency groups across pull requests and releases. Each group queues pending jobs with `queue: max` so a newer run does not replace an unrelated pending check. Only superseded revisions of the same pull request are canceled. The independent production packaging job uses none of these groups. This leaves headroom with 20 available runners. Other repositories, previous workflow revisions, the account limit and runner availability can still affect wait time.

## Verify a build

The existing producer stages the full deployment from the checked-out revision, then uploads the directory with hidden files. The packaging job downloads that exact Actions artifact by ID using read-only access, checks its SHA-256, verifies the expected file list and extracts it in a temporary directory. It regenerates the manifest from the extracted files and compares it to the original, including the Git tree, policy, run and attempt. No application code from the archive is executed by the verifier. A failure blocks the packaging job. A passing package check establishes archive integrity. Release approval still requires the other checks in `VP3_RELEASE_POLICY.json`.

For local regression coverage, run `node tests/ci-workflow-consolidation.mjs`, `python3 tests/verify-cloud-archive-v1.py`, `python3 tests/github-release-manifest-v1.py` and `php tests/phone-learning-privacy-v1.php`. Use `python3 tools/verify-cloud-archive-v1.py --help` to verify a production download against its original staging directory.

## FFmpeg in phone checks

The MySQL and browser jobs run the same local setup action after checkout. It encodes and probes a short 24 fps H.264/AAC clip. If the runner passes, setup skips both the download and the cache. Otherwise it checks the SHA-256 of the cached Linux x64 archive, downloading it again on a miss or mismatch. The network transfer has a 90-second limit and the setup step has a three-minute limit. Both export suites still run and block on failure.

The action exports absolute paths in `VP3_VIDEO_FFMPEG` and `VP3_VIDEO_FFPROBE`. The tools stay in runner temporary storage. Neither the binaries nor the action ships in the Cloud ZIP.

To refresh the pin in `.github/actions/setup-ffmpeg/setup.sh`, select a retained month-end Linux x64 GPL build from [FFmpeg-Builds](https://github.com/FFmpeg-Builds/FFmpeg-Builds/releases). Update the tag, bundle and SHA-256 together, checking the release asset digest against the published checksums. Refresh the November 2026 build before November 2028. Run `bash tests/ci-ffmpeg.sh` and both real export suites. The archive digest also selects the cache key.
