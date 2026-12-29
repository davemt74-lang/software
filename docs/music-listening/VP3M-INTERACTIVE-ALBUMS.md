# Interactive editions in VP3 Builder and Stoneward

## Private release flow

1. In **Tracks**, select approved masters or upload originals. Add alternate mixes, demos and instrumentals as playable tracks. Label each version. Use **Repeat** to reuse one recording while keeping an independent position, notes, lyrics and translations.
2. In **Photos**, put the cover first and review descriptions and captions. In **Extras**, order the booklet, add credits, dedication and a player note, choose a reader theme, and prepare any films. Keep personal details out of shared copies.
3. In Stoneward, start from a release and choose **Extras → From Living Album**. Include individual published stories, liner notes, song notes, gallery descriptions, photos or films. The picker uses the current public projection. An eligible file must be local, site-owned or owned by the signed-in administrator, publicly visible and cleared for download. Unavailable material stays online. The list accepts no client paths or remote URLs. Changes between listing and selection invalidate the affected choice. Selected bytes become independent copies in the draft. Subsequent changes and delisting leave those copies intact. Check photo credits and enter any video captions separately.
4. In **Review**, approve the exact prepared media and credits. A changed source or preview invalidates approval. A hold on a promised item blocks release. The **Online only** checklist stays in the private draft. The optional private cue trial never starts automatically and provides no public human-performance claim.
5. Build and freeze a test edition. Keep the file and its recovery materials separately. Check the file with the bundled offline reviewer or a compatible player. A revised edition needs new approval. Sales remain disabled.

## Signed content and limits

The existing VP3M v1 envelope and keys are unchanged. The encrypted signed edition binds track positions, extra labels, languages, text, captions, asset dimensions and digests. References target internal asset IDs. The player verifies bytes before display. Optional live services never supply a required offline asset.

| Item | Representation and bounds |
| --- | --- |
| Audio | MPEG-1 Layer III, 44.1 or 48 kHz, mono or stereo. Up to 40 positions and eight hours including repeats. A WAV upload creates an MP3 delivery rendition. |
| Booklet | Up to 20 ordered plain-text pages. A visible page number distinguishes duplicate titles. JPEG and PNG images live in Photos. |
| Lyrics | Plain or timed per position, with up to eight additional distinct language tags. Timed lyrics use sample offsets on the trimmed rendition. |
| Video | Up to four progressive fast-start H.264 MP4 clips, 24 MiB and five minutes each, up to 2,073,600 pixels with neither dimension above 1920. Optional mono or stereo AAC-LC. Compatible device codecs are required. |
| Captions | Enter plain WebVTT timing blocks. Use a language tag, a description and up to 512 non-overlapping caption intervals per video. Times are integer milliseconds. |
| Custom fields | Reader-defined themes, dedication, player note, approved question text and an optional public HTTPS artist website. No scripts, markup execution, automatic requests or automatic assistant uploads. |
| Combined limits | 272 MiB uncompressed across the edition, 256 tabs total and 32 per track or release. Large orders may need a smaller selection. |

Use a blank line between timed blocks. Skip CSS, cue settings, identifiers and external resources.

```text
00:00.000 --> 00:00.900
The lights come up.

00:01.000 --> 00:02.500
The curtain opens.
```

The **VP3M 1.1** reader profile identifies a signed `mp4` asset. Its detail tuple holds width, height, duration in milliseconds, description and caption triples of start, end and text. A `video` tab references that asset and declares the caption language. Builder verifies self-contained media references, codec headers and local chunk ranges, clears user-data boxes and container timestamps and requires an offline FFmpeg decode. Check the actual content for private information. A device without a compatible video decoder can still use the transcript and audio. Earlier readers may reject an edition containing the new asset type. Audio-only, image and text editions retain the **VP3M 1.0** profile.

The website action rejects credentials, local names, literal network addresses, query strings, fragments and nonstandard ports. The listener reviews the destination first. A legacy unsupported field grants no external capability. The reviewer displays inert text. The player allows a deliberate copy of approved question text only. The offer summary uses counts and categories without exposing a dedication, questions or contributor details.

## Verification from a checkout containing both repositories

Use the existing private test prerequisites including Node 24, FFmpeg, PHP, SQLite and Playwright. The media boundary test uses FFmpeg with libx264 to generate a synthetic color clip with silence.

```sh
node software/tests/vp3m-schema.mjs
node stoneward/tests/vp3m-schema.mjs
node software/tests/vp3m-extras.mjs stoneward
node software/tests/vp3-builder-worker.mjs stoneward
python3 -B stoneward/tests/vp3-builder-snapshots.py
python3 -B software/tests/vp3-builder-pair.py stoneward --extras
```

The paired suite freezes singles and albums on each site, blocks external requests during offline review and checks both independent readers. Chromium and mobile-width WebKit exercise browser behavior. They do not establish playback on a physical iPhone or native Windows recovery.
