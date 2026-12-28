# Annotated onboarding and diagnostics

This work carries forward the missing parts of [#246](https://github.com/davemt74-lang/software/pull/246) on the current Browser Companion device login. The separate Annotated transcript connector and the private Annotation specialist workspace keep their existing access rules.

## Installation and checks

1. Back up the application and database. Deploy the matching Cloud files together. Existing installations need **Database Upgrade** for `annotated_onboarding_v1` and `annotated_limits_v1`. Fresh setup installs these and the existing browser, search and research dependencies.
2. Open **Admin → Cloud processes → Check annotation health**. Check setup, quota, device, capture and research storage. The administrator can also use **DDD → Chat connection → Check annotation health**. The check reads aggregate counts on demand. It does not verify the contents of a managed ZIP or contact an extension.
3. Check which Browser Companion release the download controller selects. A managed stable package can take precedence over the bundled **22.26.1**. If it is older, verify and publish the matching package through the existing release process when ready. A paused or withdrawn rollout stays in effect. The bundled download requires PHP ZipArchive. Installing Cloud files does not update an installed extension.
4. Open **Connected Browsers → Review progress**, then use the paired extension's **Settings → Review progress**. Both read the same signed-in account. Seven optional milestones, including connecting or skipping the companion, never lower the percentage. A review records the welcome, introduction and offer, and checks existing activity for other milestones. First use that was already deleted before the first review may be unavailable. No background polling or full content is stored for these milestones.
5. Under **My Account → Privacy → Show counts**, verify the seven categories. An unreadable category shows **Unavailable**. Browser annotation counts cover shared browser notes. The progress milestone also recognizes completed page and email readings.
6. If an API reports a problem, copy the `X-VP3-Request-ID` response header into **Cloud processes** while the record is still available. DDD includes up to four recent matching web traces in the signed-in browser session. Extension requests use separate credentials. The process log is a limited sample.

## Usage controls

The selected API actions use 15 fixed-window limits shared by account across clients. The [policy](../includes/annotated-limits-v1.php) defines the values. Existing device limits still apply. HTTP 429 includes `Retry-After` in seconds. Existing API routes retain their earlier behavior while the table is absent and mark responses with `X-VP3-Usage-Control: upgrade-required`. The new progress API requires the upgrade. A storage error is distinct from a missing table.

These are API budgets. Separate server-rendered form submissions and internal workers are outside their scope. Signed-out public reads use daily pseudonyms derived with an existing installation secret. Sites without that secret share one anonymous pool. No guest address is saved in the counter table.

## Maintenance

The CLI job is independent of Chat, setup and web requests. Deployment adds no schedule. Preview one pass from the application directory.

```sh
php cron/annotated-retention-v1.php --dry-run --batch=50
```

Inspect the result for each category. The maximum batch is 200 per category. A missing index or a dependent table can prevent a category from running. The job rechecks eligibility before deletion. To schedule cleanup after reviewing the preview, use the same command with `--apply` in place of `--dry-run`.

- Usage counters become eligible after 48 hours.
- Eligible legacy sessions and unlinked connection requests must have expired more than seven days ago. Durable device credentials and linked approvals stay in place.
- Recent searches are excluded unless an operator explicitly passes `--recent-searches-user=ID` for one account. Only searches last used more than 180 days ago qualify. Saved searches, content and onboarding milestones are excluded.

## Verification

Run the standalone PHP and Node checks in a disposable checkout with SQLite, Node 22 and PHP CLI.

```sh
set -eu
for suite in tests/annotated-*.php; do php "$suite"; done
for suite in tests/annotated-*.mjs; do node "$suite"; done
node tests/ci-workflow-consolidation.mjs
```

The usage and retention suites also accept `VP3_LIMITS_MARIADB_DSN`, `VP3_LIMITS_DB_USER` and `VP3_LIMITS_DB_PASSWORD` for an isolated MariaDB test server with permission to create and drop temporary test databases.
