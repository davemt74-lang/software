# Connected phone media and Video Editor

## Existing behavior audited

The paired phone can preview its camera locally or share a video-only WebRTC track with the private editor, Agent Chat, and tracking map. Each viewing surface negotiates separately. Ending sharing or losing its lease closes the source and its viewers. This live transport does not itself put a clip on the timeline.

Owner-requested recording already supports local recording, review, re-recording, optional device download, explicit submission, chunk retries, private storage, and a private Chat receipt. It requires an active sharing session and an owner recording request. Ordinary editor uploads and saved projects already exist, along with trimming, split/duplicate/delete, audio lanes, fades, opacity, and an Editor Agent command bridge.

## Changes in this branch

| Area | Result |
| --- | --- |
| Header | Menu and device controls stay in a row. Mobile retains Media and Exit access. |
| Library | All, Photos, Videos, and Audio filters have counts. The library scrolls within the viewport. |
| Imported media | A per-user, browser-local Auto-add to timeline toggle defaults off. It applies to editor uploads, incoming phone media, and an editor asset link. Enabling it does not add historical library items. |
| Incoming phone media | An open, visible editor refreshes private media every ten seconds. Repeated refreshes do not duplicate timeline clips. |
| Deletion | Each owned media item has Delete. Confirmation explains the permanent file removal and saved-project impact. Existing timeline entries remain as unavailable sources. Catalog music is not deleted. |
| Timeline | A hidden lane label previously left its track in a zero-width grid column. The track now occupies the lane width. |
| Inspector | A right slide-out overlays the canvas, opens from a clip or Inspector, and closes with Close or Escape. Hidden panels are inert. Opening the inspector reserves no canvas columns. |
| Companion Editor tab | A separate Editor tab offers Take photo, Record video, and Choose media. Review precedes an explicit Submit to owner action. It is available only when the main owner enables this phone's Editor uploads. |
| Editor permission | Connected phones → select phone → Permissions → Editor access. The permission defaults off, is independent of Inbox/camera requests, and is checked again on every upload chunk. Revocation closes the tab, stops pending uploads, and clears their staging. Re-enabling cannot resume an earlier permission revision. |
| Submission delivery | Pairing-bound chunks publish one private asset and a Video Specialist receipt. Top of Mind routes it to private Agent Chat as high priority, with a media preview and editor link. No model call is required for capture, transfer, or receipt delivery. |

Run the database upgrade after deploying. `upgrade.php` checks for the submission tables and the new per-phone Editor access table; the ordinary Phone schema installer creates them. Partial staging expires after one day and is removed on subsequent owner uploads; explicitly discarding a failed submission clears its staging immediately. Submitted assets remain available until the owner deletes them.

The main editor does not need to be open for a companion submission to save to the private media library or Chat. Timeline auto-add currently runs in a visible editor page and applies to newly arriving media in that project. An upload made while all editor pages are closed remains in the library for later selection. Automatic placement into a closed project's timeline requires an explicit project destination and server-side routing; the basic companion Editor tab grants upload/submission only.

Photos use JPEG, PNG, or WebP and are limited to the smaller of the account photo limit and 32 MB; the companion UI caps photos at 25 MB. Videos use MP4, WebM, or MOV and are limited to the smaller of the account video limit and 32 MB. Original media is preserved; MOV/MP4 container acceptance does not guarantee that every browser can decode its codec.

## Verification and remaining work

- Database tests cover unpaired/foreign/revoked access, generation and conversation changes, malformed media, chunk replay, duplicate submission, staging discard, private asset publication, and scoped Chat receipts.
- The HTTP test exercises real multipart requests without an open editor, the paired HttpOnly cookie, default-off Editor access, owner enable/revoke, origin rejection, owner-only file playback, and retry. Owner requests include the shared form's request nonce, so permission updates exercise the same input envelope as Connected phones.
- DOM tests cover categories, explicit add, automatic intake, deduplication, deletion cancellation/failure, retained timeline references, inspector controls, local review, upload retry, and permission-gated Editor navigation with immediate removal after revocation.
- Browser visual checks use rendered fixture pages. Three photos render as three visible five-second blocks; the desktop page fits the viewport. Canvas width remains 1075 pixels with the inspector open or closed at a 1363-pixel viewport. Phone-sized capture and editor navigation are inspected separately. Static visual fixtures do not verify project saving.
- Existing phone camera, requested recording, private Chat, and canonical editor checks remain applicable.
- Video Specialist tests verify private Chat hydration, secure media references, Top of Mind high-priority signals, owner/agent/conversation isolation, participant and stale-session rejection, read-only feed access, duplicate announcement claims, old receipts, and deleted sources. DOM tests cover the priority card, specialist label, scope fences, safe links, and escaped titles.

Physical iPhone/Android capture, Safari lock/resume, native picker behavior, and codec coverage still require device acceptance. HEIC conversion, large-video transfer, server transcoding, captions, and a final video export/render pipeline are separate follow-ups. This branch does not add an export renderer or claim these device checks passed.

## Video Specialist intake and future editing

The catalog now registers Video Specialist with stable ID `video`, kind `extra`, slot group `video`, capability `specialist.video.access`, and default disabled. Its deterministic intake validates each completed companion upload against the owning source and conversation, then saves its private Chat receipt in the upload transaction. Top of Mind exposes the receipt as high priority and the existing foreground Chat path claims its announcement once. Receipt saving works with all editor pages and Chat closed; a foreground voice announcement respects the user's existing Chat and voice controls. Claiming an announcement does not prove it was heard.

Basic submitted-media delivery depends on the phone's Editor permission, not the paid specialist slot. Turning the add-on off cannot discard an authorized upload or hide its receipt. Top of Mind's submission section remains separate from the specialist work-cycle roster. Reads create no editing jobs, model calls or background media analysis. Private history hydrates previews from the current source; generic history keeps a content-free marker, and missing/deleted media loses its preview and alert links.

The next editing scope should reuse the existing Editor Agent and canonical command bridge for the current owned project and selected media: choose clips, assemble a sequence, trim/reorder, set timing and audio, and explain applied changes through the edit ledger. These specialist editing tools are not implemented here. Enabling a specialist must not start camera capture or scan unrelated sources. Export, transcription/captions, music rights, and usage metering need explicit implementations before the specialist advertises those capabilities.
