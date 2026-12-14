# Song inspection in the VP3 Stem Editor

Open **Inspect song** in the editor. **Inspect** reads the saved master and all loaded original stems, or the sources you select. **Play and inspect mix** plays the current arrangement from the beginning through the master bus. Stop playback and turn off looping before using it. The inspector flags unavailable inputs. A missing master never becomes the first stem.

Choose an inspected source. A waveform tick or list entry opens the finding. **Listen here** cues the original file around that point. **Go to timeline** seeks and selects the corresponding stem. For reused clips, choose a placement. The master uses its own clock, which may differ from the arrangement. Colored markers belong to the selected source and stay separate from shared notes and regions. Clearing inspection leaves saved reports alone.

## Production history

The artist owner opens **Inspect song → Production history** on a project with owned sources. This view works before the first inspection. Choose a source or type of activity to narrow the timeline. **Show more** extends the visible list. **Load earlier records** reads older credit, mix, edit or listening entries from VP3 in groups of up to 200 each.

- Studio supplies project imports, active stems, recording metadata, linked takes and currently listed credits. Dates reflect database entries and can differ from the performance date. VP3 labels unconfirmed take archives and leaves unavailable parent links unresolved.
- Your editor log supplies manual, Agent, restore and import entries. The view shows recognized controls and playhead positions. Transport and selection changes alone are omitted. Large changes can lack control details. Your saved mixes show their last save time.
- Each new saved report captures source metadata and counts of project credits, your editor entries, your saved mixes and completed listening reviews. The server creates the source event, links any matching phase 3 evidence and ignores supplied event fields. Older reports retain their original evidence. A report never reconstructs historical activity that Studio did not log.
- **Compare file** checks the loaded bytes against the saved browser fingerprint. **Compare settings** checks mix settings only. Use **Open findings** to reopen a current source and its markers. Earlier revisions remain available for comparison without placing obsolete findings on the current timeline.
- Astra history shows separate listening requests, their selected passage, result categories and associated VP3 references, including removal. Only completed requests count as reviews. **Cue in current mix** uses the saved position with matching stem versions. The arrangement or mix may differ. Reading history never enables AI Listening, sends audio or creates a preference.

The artist can review evidence and changes. A byte match, project credit, recording label or AI pattern cannot establish who created a recording. Deleting a report removes its private phase 3 through 7 evidence. The underlying sources, edit logs, credits and listening records keep their own lifecycle.

## Phase 5 · Compare a correction

In **Inspect song**, choose a technical marker and a placement. **Preview correction** uses a session-only report until the artist saves it. **Save & compare** records the report in VP3. The artist can also ask Studio to “explain this marker”, “preview this marker” or “what have you learned about this marker?” locally.

Hear **A · Original** and **B · Correction** on the same passage of up to eight seconds. Changing the strength requires another B pass. Switching between solo and in-mix playback requires both passes again. Compare sample peak, RMS, channel energy and full-scale counts. A smaller peak cannot restore samples that were already distorted.

- **Stem** adjusts volume for peak or clipping markers and pan for stereo imbalance. Apply writes automation with 60 ms transitions and keeps existing points outside the comparison. Densely edited lanes are refused before truncation.
- **Current mix** offers headroom across audible stem lanes as one undoable edit. The master worklet measures both passes. Inspect again after applying a mix change.
- **Saved song** attenuates the passage or its louder channel. Create a full 48 kHz float WAV in the browser and download or discard that copy. The upload is untouched. Creating a copy records its fingerprint on a saved comparison. It does not prove a download occurred.
- Origin patterns, silence, DC offset, gaps, phase and mix-wide stereo issues are for review. Nothing auto-applies. AI Listening remains separate, off by default and limited to an owner-approved passage.

## Phase 6 · Private learning

A saved comparison records the artist’s choice, the original and adjusted readings and the linked evidence. The default **History only** keeps the decision private without teaching suggestions. **Learn for this song** applies only to the same track. **Learn for my similar sources** uses matching sources within this artist’s workspace. Admin Soundbase reports counts for active workspace choices from the latest 1,000 decisions. It receives no new audio or song text.

Each suggestion uses up to 12 matches by source type, role and issue from the latest 512 owner decisions. The default has a weight of two. Recent decisions carry more weight, same-track decisions count twice, adjustments teach the chosen strength and rejections favor smaller changes. This is bounded preference weighting in VP3. It requires no provider call or model training.

**Production history → Corrections and learning** shows the latest 100 decisions for this track. **Forget choice** ends the influence of a choice while retaining its comparison. Undo and Redo update the linked decision during the editing session. Removing a report also removes its choices. There is a limit of 256 decisions per report. A failed save is reported independently from the local edit.

## Phase 7 · Export and verify

The artist owner can choose **Save report → Export report** or **Saved reports → Export**. Select a scope and choose **Prepare report**. Check the preview before downloading offline HTML or JSON. **Print / Save PDF** uses the browser print dialog. You can also open and print the HTML offline.

- **Inspection summary** is the default every time. It covers every inspected source, skipped counts, measurements, time ranges and any local pattern screening the artist chose to save. It omits names, title, original file hashes and project history. Copies of a saved inspection share a pseudonymous reference.
- **Private production record** adds the current title, file or mix settings digests, available source snapshots, take links and project totals at inspection. Decisions include the passage, amount, A/B measurements, WAV digest when available, learning scope and current status for this inspection. The project timeline reflects activity at preparation, including edits, credit activity, mixes, listening requests and linked reference activity. It reads up to 1,000 records per paginated stream, flags earlier records and identifies unavailable sources of history. Other inspections stay separate.
- Both scopes exclude audio, paths, filenames, prompts, private notes, raw provider replies, credit names and account identifiers. Preparing or checking a report never starts AI Listening, trains a model or changes any choice.

VP3 prepares the report from saved records. It keeps a private receipt with scope, version, counts, first preparation time and a SHA-256 digest. Preparing identical content reuses that receipt. A receipt records preparation only. It cannot establish a download or who made the recording.

Use **Verify a JSON copy** in the same saved inspection. The browser hashes the original UTF-8 JSON bytes, including the final newline, and sends only the digest alongside the inspection and track IDs. A match confirms exact bytes. Editing or reformatting will break the match. HTML and PDF are readable copies. Only JSON can be checked. Earlier revisions allow verification only. Deleting the saved inspection removes its receipts. Copies you downloaded remain on your device.

## Phase 8 · My Soundbase

The artist can open **My Soundbase** from their own profile's Music tab, the Profile Agent settings or **Inspect song** in Studio. Use **Only this song** to narrow the history. The Learning tab always describes the artist's catalog. Production grants, public profile visits and admin roles do not grant access to a different artist's private records.

- **Passages** includes attempts, dispatch state, the selected time range, completed assessments and processing receipts. A failed request does not count as a completed review.
- **Reference WAVs** links each output to its review and the earlier feedback that guided it. **See where this feedback was used** shows later references. Removing a reference leaves its receipt and clears its vote. Download checks the existing WAV against its SHA-256 digest.
- **Inspections** links saved scans to their measurements, markers and export receipts. Earlier revisions remain separate. **Corrections** shows the starting strength when recorded, suggestion, compared strength, A/B measurements, source fingerprint and links to contributing decisions. A correction WAV created locally stays on the artist's device.
- **Learning** summarizes eligible choices among the latest 512 correction decisions across songs and the latest active reference vote per sound family and concern. Studio explains the actual matches used for a specific suggestion. The average shown in Learning describes previous choices. It does not predict the next suggestion.
- **Pause learning** skips one vote or choice until resumed. **Forget this preference** ends its influence permanently. **Review matching reset** counts matching choices, including paused ones, and affected songs before a separate confirmation. Reset applies only to the selected reference family and concern, or the same correction issue, source type, role and learning scope within the workspace. Song-only corrections stay within one song. A changed set invalidates confirmation. Historical output and earlier comparisons survive.
- **Admin → VP3 Soundbase → Music Brain** compares marker-only and feedback-guided correction outcomes among the latest 1,000 decisions. Only active, workspace-scoped choices contribute. WAV preference rates use retained references with current votes. The dashboard reports sample sizes and describes choices. It cannot establish improvement in audio quality.

Database Upgrade adds `stem_reference_pauses`. Pausing a correction keeps undo status separate from learning. My Soundbase has no provider call, upload or consent action. AI Listening remains off by default. An artist must explicitly enable it and confirm a selected passage in Studio.

## Phase 9 · Adaptive Production

In **Inspect song**, run **Inspect** or **Play and inspect mix** and expand **Adaptive Production**. Studio ranks the current findings locally. In Studio chat, ask “Show my mix suggestions” to open the same list and hear about the first pending finding. **Show marker** opens the passage. **Dismiss** applies for this inspection session only. **Restore dismissed** brings the list back.

**Save & preview** saves the private inspection and checks the artist’s Soundbase choices. This is the first step that needs the saved measurements. A scan alone saves nothing. **Preview improvement** works on an already saved report. The current artist must own the recording and its sources. No part of Adaptive Production calls Astra, enables listening, submits recordings to a provider or changes the artist’s consent.

### What the artist can audition

- Full-scale samples, high peaks and stereo imbalance use the existing passage level or pan edits. The saved song uses a separate WAV copy. Silence, mono loss, gaps and possible DC offset require review. Skipped inputs stay visible.
- The EQ suggestion tests a cut in the band containing at least 45% of a stem’s measured power. Compression tests a 2:1 insert with a threshold 1–6 dB below the source peak on stems with a crest factor of at least 12 dB. The threshold is a starting point because the live mixer can change the level reaching that insert.
- Vocal space tests a midrange cut on a competing stem. A vocal and another audible track must overlap at the marker and both have at least 20% of their measured power in the same midrange band. These are full-source estimates. Listen in the mix to check for actual masking.
- Preview runs through the native mixer. Applying EQ, compression or vocal space adds one insert to the **whole stem**, with one Undo. It never replaces an existing insert. The preview requires a free slot. Changing the mix, source or eligible feedback invalidates a pending comparison.

### Test a recommendation

If the standard and learned settings differ, choose **Compare three versions** or **Blind comparison**. Play the same passage in all three versions. Blind mode randomizes A, B and C and hides the labels, settings and readings. Choosing reveals the versions. Close to discard the choice, or explicitly confirm the edit, WAV copy or original. The ordinary A/B preview still lets the artist adjust strength. The audio is played at the proposed levels, so a level change remains audible.

**History only** is the default. Learn for this song or similar sources to influence later suggestions. Each treatment has its own history, including separate EQ bands. Active matching choices use the same bounded weighting and ownership checks as Phase 6. Three successive matching learning decisions in favor of Standard suspend that treatment. VP3 uses the baseline until a new eligible choice changes the sequence or the artist changes which choices are active. Undo and Redo change the linked decision during the editing session. My Soundbase preserves pause, resume, forget and reset. A rejected or unconfirmed save is reported separately from the local edit.

### Compare revisions

Save a live mix inspection before and after editing. Under **Saved reports → Compare revisions**, choose two reports and select **Compare reports**. Read from the first selection to the second. Comparisons use matching source keys within this artist’s song. A mix fingerprint identifies settings. A file fingerprint identifies encoded bytes. Earlier revisions can be compared without applying their settings. Reports with different channel counts or durations more than 100 ms apart show a warning instead of deltas.

Fewer full-scale samples or reduced peaks above −1 dBFS count as technical improvements. Loudness, crest, correlation, stereo and quiet-time changes are shown without guessing artistic intent. Absent measurements and sources are never counted as zero.

### Music Brain

**Admin → VP3 Soundbase → Music Brain** shows separate aggregate blind and labeled outcomes when the artist filter is clear. Active similar-source decisions among the latest 1,000 are eligible. The rate is personalized wins divided by personalized plus standard wins. Original choices are separate. A 95% Wilson interval describes uncertainty, and fewer than ten decisive comparisons are labeled as a small sample. Repeated decisions need not be independent. These preferences cannot establish objective sound quality. Artist-only history and private production exports include the comparison. Inspection summaries omit it.

Phase 9 reuses the Phase 8 tables. The existing Stem Editor Recovery workflow runs the new acceptance cases via the inspection and browser suites. The test entries are in `tests/stem-adaptive.mjs`, `tests/stem-adaptive.php` and `tests/stem-adaptive-browser.mjs`.

## Phase 10 · Private mix review and mastering

Run **Database Upgrade** once to install `stem_master_reviews` and `stem_master_blocks`. Open **Studio → Inspect song → Master & review** as the artist owner. Studio Chat also recognizes “Finish mixing this song. Keep my vocals forward.” The artist chooses when to start, share and approve. These actions never enable AI Listening, contact Astra or publish a track.

1. **Plan** measures the saved recording or captures the current mix from its start. Choose Preserve dynamics, Bring vocals forward or More impact. The plan flags full-scale samples, long quiet stretches and possible mono cancellation ahead of EQ, linked compression, stereo width and level. During live capture only, eligible unmuted Vocal or Vocals stems with room for another 1.5 dB get a temporary trim boost. Studio restores gains and the playhead. With a saved mix the presence adjustment affects the entire song.
2. **Reference track** decodes an optional file locally. The comparison shows source minus reference for gated loudness, crest factor, side energy, peak and five spectral bands. The renderer bounds changes to protect dynamics and headroom. A reference cannot guarantee a matching sound.
3. **Listen** compares the unmastered capture and three rendered alternatives. Choose an eight-second passage or the whole recording. Monitor playback is flat. Phone, car and earbud filters simulate typical responses. Mono folds down both channels. Optional matching attenuates louder previews toward −23 LUFS. Playback filters and matching stay out of downloads.
4. **Phone** lets the artist explicitly share the three versions with one approved VP3 Phone that has private Agent access. The default is up to eight seconds from the selected start. Full song is a separate option. Open **Requests** or tap the notification. Play A, B and C in any order, add up to 12 playhead notes, then choose a favorite. The order is randomized per review. The phone sees labels only after submitting. **Refresh reviews** returns the choice and notes to Studio. A matching capture can jump to each note.
5. **Adaptive mastering** uses eligible My Soundbase master and mix level decisions and the last 12 active choices for this song and goal. Open, Balanced and Forward use different EQ, compression and output targets. History alone contributes nothing. Only the artist can opt in to learning, pause, resume or forget a choice. Changing active decisions invalidates stale approval. Undo removes the saved approval and its learning. Copies already downloaded remain on the device.
6. **Export** decodes the rendered 48 kHz stereo 16-bit WAV again. Check file integrity, full scale, estimated intersample peaks, loudness, crest, phase, silence and original clipping. Invalid WAVs, digital overloads or an estimated peak at or above zero prevent approval. Other warnings call for listening. The peak estimate uses cubic interpolation and has no metering certification. Approving creates a separate download with a SHA-256 fingerprint in the private JSON report and approval history. VP3 keeps the original recording intact.

### Private storage and limits

- Saved audio and references must be decodable mono or stereo, 0.4 seconds through six minutes, up to 128 MiB per encoded file. Live capture also has the existing 128 MiB PCM limit, about 5 minutes 49 seconds at 48 kHz. Use the saved recording for longer captures. Memory and codec support depend on the browser.
- A desktop approval stores a digest, settings identifiers and the decision inside VP3. No desktop WAV or reference audio is uploaded. An explicit phone transfer stores the selected PCM temporarily in VP3, in verified blocks of up to six seconds. Access requires the same phone credential, current grant, current recording and active artist. Replacing a pairing or losing permission ends access. Notifications contain no song title, recording or notes.
- At most six transfers and twelve total source minutes can be pending per artist. Incomplete transfers expire in one hour. Open reviews expire after 24 hours. Each read checks expiry. The existing Phone push worker and the artist's next review session clear expired rows in bounded batches. Revoking a review removes the shared blocks. Submitting a vote removes the blocks and keeps the choice and notes private until forgotten.
- Run `node tests/stem-master-engine.mjs` for audio and SQLite cases, and `node tests/stem-recovery-browser-v235.mjs` for the paired browser flow. The test fixtures use generated audio, a synthetic phone credential and separate browser contexts. Listening on physical hardware, live push delivery and subjective sound quality require separate verification.

## Phase 11 · Private mix revisions

Run **Admin → Database Upgrade** once to add `stem_revision_notes`, `stem_revision_edits` and `stem_revision_links`. In **Studio → Inspect song → Master & review → Revisions**, sign in as the artist owner. Existing Phase 10 reviews keep their original three choices.

1. **Collect a note.** Use the playhead, choose **Add to revisions** on a returned phone comment, or ask Studio Chat to “Flag the vocal at 1:18” and confirm the draft. “Show my mix notes” opens the list. Reopen, defer or resolve a note without teaching VP3. Phone comments remain plain text in the original review. Deleting the review also clears linked notes, comparisons and their preferences. Each song allows 200 notes and each note allows 40 applied attempts.
2. **Find a passage.** Verify the location manually for an older review, changed arrangement or saved stereo recording. Listen to the full mix, solo a stem or hear the passage without it. Overlapping energy suggests a possible conflict. The artist decides what to change. A stereo source by itself has no editable stems.
3. **Preview an edit.** Change the level or pan on one automation lane. The move ramps inside both edges for 60 ms. The editor rejects duplicate points, unsafe levels and lanes exceeding 64 points. Audition the original and revised full mix after each adjustment. Playback matching only attenuates the preview. Effects on the master remain separate.
4. **Apply or keep the original.** Apply saves a named pre-edit checkpoint, then makes one undoable edit. To recover an older mix, save current work and look up the name under **Find checkpoint** in Session checkpoints or saved mixes. **Retry history save** resends the decision without applying it again. Pending history may be lost if the browser tab closes. The retry record holds identifiers and measurements without text or audio.
5. **Ask for a second listen.** While the verified pair remains available, select one approved phone and explicitly confirm the destination. Only two equal passages of up to eight seconds transfer. A new comparison is needed after closing or reloading. Use **Requests** even when notifications are off. Play A and B before choosing either, No difference or Needs work. The same consent, cleanup, expiry and revocation rules as Phase 10 apply.
6. **Check the result.** Only the artist can keep and explicitly teach an edit. A pending comparison, tie, original win or Needs work prevents learning from that comparison. Only a matching stem and control in this song can use the preference. Pause, resume or forget it in Revisions or **My Soundbase → Learning**. Undo suspends its influence. **Check revised master** starts a fresh full mix check before separate WAV approval. Learning stays inside VP3. Astra listening stays off by default.

Run `node tests/stem-revisions.mjs` for passage processing and SQLite storage, and `node tests/stem-recovery-browser-v235.mjs` for the editor and paired phone. The browser fixture uses generated audio, two separate browser contexts and a simulated lost receipt. Physical listening and live notification delivery require device verification.

## Phase 12 · Named mix versions

Run **Admin → Database Upgrade** once. In the owner’s Stem Editor, open **Inspect song → Master & review → Revisions → Prepare Mix 2**.
You can also ask Studio “Prepare Mix 2 from my open notes.” Use “Show mix versions” to reopen a saved draft or comparison.

1. Review the original time, date and source. Only open notes enter a draft. Confirm a range to realign a note after a recording or mix change. Skip a note to leave it open.
2. Choose **Prepare suggestions**. Inspect the stems heard in each range, choose a move and adjust the amount. Unclear comments require a choice. Each note allows up to eight moves. Overlapping changes of the same amount on a lane merge. Resolve conflicting amounts before playing.
3. **Play changes** auditions each original and proposed passage in order. Up to 24 passages fit in a version. Each includes up to eight seconds of context. Original and revised replays share one clock. Matching lowers the louder replay only. Any edit requires a new audition.
4. **Save mix version** stores separate starting and revised mixer checkpoints. Leave both available and unchanged. To edit an alternative, use **Revise a copy**. Reopening verifies the recording, mixer and checkpoints. A new audition is required before applying.
5. Optionally, send up to six selected pairs to one approved phone. Confirm the destination and times. Phone → Requests opens one blind review. Each answer clears that pair’s temporary audio. Uploads expire after one hour and open requests after 24 hours. A partly answered request keeps submitted decisions when it expires or is revoked. The rest stay unanswered.
6. **Check whole song** compares both complete mixes before mastering. Inspect new findings before applying. The artist’s confirmation applies the combined automation as one native undo group. If Studio shows **Retry mix history**, retrying resends the decision without changing the mix again. Native Undo and Redo require the matching editor history entry. Use the saved mixes after a reload.

Resolve notes separately. Applied moves go into private history with learning off. Only the owner can intentionally teach an eligible single move on this recording. A multi-move comparison cannot identify a winning move. Keep Astra listening off for local-only analysis. A changed mix needs a new production plan, WAV check and approval before downloading a master.

## Data and privacy

Inspection runs in a browser worker with same-origin VP3 audio. Technical inspection requires no model. The artist owner can add [local AI pattern screening](STEM-ORIGIN.md) for a single scan. It leaves the existing artist-only AI Listening switch unchanged. The default report lasts for the editor session. **Save report** and **Save & compare** store the measurements in VP3. Artist owners can save, reopen and delete their private reports on projects with owned sources. The API accepts typed correction decisions and rejects arbitrary event writes. Data is unverified browser output. A measurement cannot establish creative authorship, AI origin or rights.

Run **Database Upgrade** after installation. The existing Soundbase migration creates four tables with versioned runs and related records. SQLite and MariaDB use the same logical model. Prior listening tables remain usable separately. Run IDs deduplicate repeated saves for a user, workspace, track, media revision, set of readings and production snapshot. Times are integer milliseconds on the source clock. The original-file fingerprint is SHA-256 of encoded bytes. A live mix uses a digest of editor settings together with the project media revision. It is not a hash of rendered audio. Reopening rejects changed revisions and changed live mix settings.

| Phase | Data | Release behavior |
| --- | --- | --- |
| 1. Full song and stems | `stem_inspection_runs` and `stem_inspection_sources` | One versioned run with source kind, identity, digest, measurements, 96-point level overview and skipped count |
| 2. Interactive findings | `stem_inspection_markers` | Source, ordinal, type, start, end and reading. Project the marker onto the current arrangement when viewing |
| 3. Synthetic audio indicators | `origin_signal` | Optional local pattern scores, passage boundaries and reasons for inconclusive readings |
| 4. Production history | `provenance` | Private source snapshots and links to local pattern evidence, alongside live Studio activity |
| 5. Correction previews | `preview` | Linked marker, measurements, proposal lineage and optional WAV fingerprint |
| 6. Recursive learning | `feedback` | Private decision, permitted scope and undo or forgetting status |
| 7. Exportable record | `report` | Owner-only preparation receipt for a versioned summary or private production record |

Phases 3 through 7 share `stem_inspection_events` with a phase-specific kind, source and optional marker, parent event, actor, timestamp, optional asset ID and versioned evidence JSON. Typed private writers handle phases 3 through 7. Future writers must validate links, evidence and consent within the same artist scope. Deleting a report cascades through these records.

## Measurement boundaries

- One mono or stereo file at a time, up to 128 MiB encoded and 256 MiB estimated stereo PCM at 48 kHz. The live stereo capture budget is 128 MiB, about 5 minutes 49 seconds at 48 kHz. Device memory and codec support also apply. Oversized sources are reported and never scanned as a shortened excerpt.
- Complete decoded PCM passes through the worker in blocks of up to five seconds. It preserves loudness filter state and joins findings across blocks. LUFS uses gated 400 ms windows. Peaks are sample peaks. Five frequency bands estimate relative spectral power.
- A full-scale sample flags possible clipping. It cannot prove audible distortion. Quiet 50 ms windows below −60 dBFS mark interior gaps from 350 ms and quiet edges from two seconds. Mono loss requires correlation below −0.6 and more than 6 dB attenuation for at least 300 ms. Stereo imbalance above 12 dB and absolute window mean above 2.5% of full scale require a second.
- At most 80 technical markers per source are retained, with an omitted count. Saving supports 128 sources, 1 MiB per request and 30 reports per song per owner. No PCM, filenames, lyrics or free-form text are saved in inspection records.
- Run `node tests/stem-inspection.mjs`, `php tests/stem-inspection.php` and the existing Stem Editor Recovery browser suite for regression coverage.
