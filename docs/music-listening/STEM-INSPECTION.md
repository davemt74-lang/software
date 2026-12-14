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

The artist can review evidence and changes. A byte match, project credit, recording label or AI pattern cannot establish who created a recording. Deleting a report removes its private phase 3 and 4 evidence. The underlying sources, edit logs, credits and listening records keep their own lifecycle.

## Data and privacy

Inspection runs in a browser worker with same-origin VP3 audio. Technical inspection requires no model. The artist owner can add [local AI pattern screening](STEM-ORIGIN.md) for a single scan. It leaves the existing artist-only AI Listening switch unchanged. The default report lasts for the editor session. Only **Save report** sends measurements to VP3. Artist owners can save, reopen and delete their private reports on projects with owned sources. The API accepts no provider receipts, feedback or future phase events. Data is unverified browser output. A measurement cannot establish creative authorship, AI origin or rights.

Run **Database Upgrade** after installation. The existing Soundbase migration creates four tables with versioned runs and related records. SQLite and MariaDB use the same logical model. Prior listening tables remain usable separately. Run IDs deduplicate repeated saves for a user, workspace, track, media revision, set of readings and production snapshot. Times are integer milliseconds on the source clock. The original-file fingerprint is SHA-256 of encoded bytes. A live mix uses a digest of editor settings together with the project media revision. It is not a hash of rendered audio. Reopening rejects changed revisions and changed live mix settings.

| Phase | Data | Release behavior |
| --- | --- | --- |
| 1. Full song and stems | `stem_inspection_runs` and `stem_inspection_sources` | One versioned run with source kind, identity, digest, measurements, 96-point level overview and skipped count |
| 2. Interactive findings | `stem_inspection_markers` | Source, ordinal, type, start, end and reading. Project the marker onto the current arrangement when viewing |
| 3. Synthetic audio indicators | `origin_signal` | Optional local pattern scores, passage boundaries and reasons for inconclusive readings |
| 4. Production history | `provenance` | Private source snapshots and links to local pattern evidence, alongside live Studio activity |
| 5. Correction previews | `preview` | Reserved for a linked candidate asset, prior settings and comparison measurements |
| 6. Recursive learning | `feedback` | Reserved for an artist decision on a specific proposal and its permitted scope |
| 7. Exportable record | `report` | Reserved for an export, its included evidence and version |

Phases 3 through 7 share `stem_inspection_events` with a phase-specific kind, source and optional marker, parent event, actor, timestamp, optional asset ID and versioned evidence JSON. The private report writer handles phases 3 and 4. Future writers must validate links, evidence and consent within the same artist scope. Deleting a report cascades through these records.

## Measurement boundaries

- One mono or stereo file at a time, up to 128 MiB encoded and 256 MiB estimated stereo PCM at 48 kHz. The live stereo capture budget is 128 MiB, about 5 minutes 49 seconds at 48 kHz. Device memory and codec support also apply. Oversized sources are reported and never scanned as a shortened excerpt.
- Complete decoded PCM passes through the worker in blocks of up to five seconds. It preserves loudness filter state and joins findings across blocks. LUFS uses gated 400 ms windows. Peaks are sample peaks. Five frequency bands estimate relative spectral power.
- A full-scale sample flags possible clipping. It cannot prove audible distortion. Quiet 50 ms windows below −60 dBFS mark interior gaps from 350 ms and quiet edges from two seconds. Mono loss requires correlation below −0.6 and more than 6 dB attenuation for at least 300 ms. Stereo imbalance above 12 dB and absolute window mean above 2.5% of full scale require a second.
- At most 80 technical markers per source are retained, with an omitted count. Saving supports 128 sources, 1 MiB per request and 30 reports per song per owner. No PCM, filenames, lyrics or free-form text are saved in inspection records.
- Run `node tests/stem-inspection.mjs`, `php tests/stem-inspection.php` and the existing Stem Editor Recovery browser suite for regression coverage.
