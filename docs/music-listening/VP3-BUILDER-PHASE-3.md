# Phase 3 · Private VP3 Builder

This is the Revision 15 private rehearsal for both stores. VP3M 1.0 stays unchanged. The Builder creates a new test owner, signing keys and an offline review for each candidate. A test file cannot claim a production unit. No checkout, paid license, USB run, QR claim, device registration, customer mail, public streaming change or migration is enabled by this workflow.

## Operator setup

1. Use a separate private test installation and local test accounts. VP3 requires an enabled Music Workspace with owner or manager track access. Only the owner can build, freeze or retrieve the review kit. Stoneward requires a signed-in active administrator and scopes drafts to that site and user. To permit a Stoneward test publisher, set `SF_VP3_BUILDER_TEST_PUBLISHERS` to a comma-separated list of authorized numeric admin IDs. The default is empty. Connect or a stream URL cannot grant publication rights.
2. Use PHP 8.4 with a working session directory, fileinfo, database drivers and `proc_open`. Set `VP3_BUILDER_STORAGE` to an absolute, writable private directory outside all web roots. Use one stable location per site. If unset, the development default is a hidden, site-specific sibling of the web root. The worker and PHP account must be able to read the selected originals. Back up this area securely. It contains private working copies, test secrets and frozen files. Encryption of a .vp3 does not protect the working directory.
3. Run both sites against a trusted local checkout of the matching VP3 worker. Set `VP3_BUILDER_WORKER` to the absolute path of `software/tools/vp3m/build-edition.mjs` on each host and `VP3_BUILDER_NODE` to the Node 24 executable. Keep the checkout including `assets/vp3m` outside the document root. Use FFmpeg with libmp3lame on the service PATH. Isolate the service account and use a pinned, patched encoder. The VP3 development checkout can resolve its own local worker. Stoneward only needs a local path to the worker for preparation and review. No remote worker, Connect session or external transfer is required. The web deployment alone has no packaging tools.
4. Use HTTPS or localhost. Allow raw POST bodies up to the advertised chunk size (at most 1 MiB) and metadata edits up to 4 MiB subject to the installed PHP and proxy limits. Test disk space, process support, encoder availability, timeouts and Range responses on the intended host. A job uses a separate process and holds its HTTP request open, with a 180-second worker limit and one active job per scope. No queue runs from playback, Chat or cron.

## Artist walkthrough

- In VP3 open Music → VP3 Builder. In Stoneward open Admin → Music & Media → VP3 Builder. Choose New single, New EP or New album. You can also select Create .vp3 from an existing release. Reopening the same release reuses the draft. Check the list of local masters before importing.
- Add an MP3 or 16/24-bit PCM WAV at 44.1 or 48 kHz. An input may be up to 512 MiB before packaging. Select the same file again to resume an interrupted transfer. Idle partial uploads expire after 48 hours. The server rechecks every block and stores an immutable working copy. Repeat adds a new track position with independent lyrics and notes. A single has one position. An EP or album supports up to 40.
- Arrange photos, captions, alt text, liner notes and custom details. The first image is the cover. Browser-prepared JPEG and PNG images have a maximum edge of 2,560 pixels and 8 MiB per image. The reader also limits total pixels, total signed size and asset count. List a promised future video, booklet, playable stem or model as a held extra to block approval. Do not remove a hold without resolving the promise.
- Check Sources. Include every input, effect and return. Mark undisclosed details unknown. Server-known parts are pinned. Extra roles and credits are declarations, even when an artist selects Recorded. The test worker checks exact render evidence only when a trusted caller supplies it. Neither host accepts browser-supplied proof. The automated checks establish the scope of a test statement. They cannot prove that a performer is human. Test keys are disposable. The format allows 128 parts per recording and 512 signed statements total, including a statement per mix and per listed part. Overflow blocks packaging.
- Save draft persists a revision. Unsaved form text can be restored in that browser tab when session storage is available. For concurrent edits, choose Save as a copy or Reopen saved draft. Unavailable or changed sources must be reviewed and imported again. The Guest preview exposes no private contents. Buyer and Offline are private simulations.
- Prepare audio and listen. Compatible MP3 frames are retained. WAV creates an approved 256 kb/s listening copy. The worker reproduces the approved digest and trim details at build time. Check rights, declarations, sequence, signed size and final digest before freezing. Changes clear pending approval. A frozen test file retains its original bytes independently of future edits or catalog removal. Original source files remain untouched.
- From Review, download the frozen file, offline HTML reviewer, backup and test secret. In that reviewer select `media.vp3` and `backup.vp3b`, paste the secret, then open. The reviewer includes the matching root and snapshot. Use trusted local copies only. Keep the backup and secret separate in normal operation. The offline preview plays at most the first 12 MiB of each track. Full audio is verified by the paired reader tests. No renewal timer is added.

## Reproduce verification

Use disposable local SQLite sites with Chromium and WebKit installed for Python Playwright. Run from the VP3 checkout. Substitute the actual Stoneward checkout path. Use a fresh empty directory for examples. The tests generate synthetic silent masters and disposable test identities.

```sh
export VP3_BUILDER_WORKER="$PWD/tools/vp3m/build-edition.mjs"
node tests/vp3-builder-host.mjs
python3 -B ../stoneward/tests/vp3-builder-stoneward.py --browser
node tests/vp3-builder-worker.mjs ../stoneward
python3 -B tests/vp3-builder-pair.py ../stoneward --examples /tmp/vp3-builder-examples
python3 -B tests/vp3-builder-pair.py ../stoneward --volume
python3 -B tests/vp3m-regression.py ../stoneward --phase1
```

The paired browser exercise checks both sites, both readers, offline review, tab privacy, separate occurrences, gallery order, conflicts and wrong credentials. The volume exercise sends 30 small masters then a large silent MP3, resumes at 32 MiB, interrupts the download and verifies the full digest and 31 child records. See the Phase 2 procedure for optional R7 and maximum-boundary qualification.

## Recovery and limits

A failed edit, encoder, signing attempt or source recheck leaves the last saved version available. Only a committed frozen inventory permits downloads. Preserve the complete private storage tree across upgrades, including earlier drafts and test credentials. Disable publishing or roll back the paired application versions to remove the workflow. Never purge an edition because its catalog entry disappeared. Production storage retention, an isolated durable job service, an independently verified trust chain, capture hardware qualification, release operations and real-device offline recovery still require later work.
