# Shared footer media

David requested one upper-right footer pop-up for YouTube, active calls and
connected-phone video, including timeline restoration across new page loads.
This changes ongoing video navigation behavior; MC4A saved-session cards still
restore quietly and require their existing explicit Resume action.

`footer-media-v1.js` owns placement and bounded navigation hints. It delegates
playback to `chat-youtube-v1.js`, signaling to the native camera receiver/API and
call actions to the original native callbar. No parallel player, media ledger,
camera-start path or call executor is introduced. Per-account Web Locks prevent
copied tabs from automatically playing the same continuation at once.

The authenticated `dock_source` action resolves current owner/Chat/Agent or
separately saved playlist provenance. Storage cannot supply a URL or new grant.
Canonical playback identity and counters are reread before continuation. An
unknown or removed prior receipt suppresses history capture rather than
recreating it. Private selection, logout and source revocation fence replay.

Acceptance criteria: native footer placement at 1440/768/390/320 px; same iframe
through tool navigation; actual playhead/paused state through document loads;
uninterrupted playback on minimize with compact native Play/Pause; paused state
retained on minimize/expand; loading and blocked-autoplay compact controls;
honest autoplay recovery; one canonical listen; fresh source authorization;
same-owner Orb delegation; original call handlers; no hangup on minimize;
approved viewer reconnect without capture start; complete canonical packaging.
SQLite/MariaDB, authenticated HTTP, retained playback and browser results are
recorded by the implementation PR and hosted CI. Live handset, GPU, YouTube and
carrier acceptance are distinct and are not claimed by these fixtures.

Deployment and actual browser-call navigation limits:
[FOOTER-MEDIA-DEPLOY.txt](FOOTER-MEDIA-DEPLOY.txt).
