# Main Feed private drafts

In Agent Chat, choose **Private draft** next to Chats. This opens a separate page with up to 12 recent plain-text messages from the signed-in owner's pinned Main Feed. The page excludes shared conversations, team and artist workspaces, phone turns and messages with extra context. It requires an active owner and permission to use both the account and Chat. An invalid or unavailable destination stops before the ordinary composer loads.

**Hold in tab** keeps a draft in memory. Up to 24 drafts fit in the tab, each with up to 6,000 text characters and one PNG, JPEG or WebP image up to 8 MB. The page holds a file reference without reading or uploading image bytes. It has no Send button, model, tool calls, camera, microphone, background delivery or draft recovery. Ordinary Cloud Chat drafts remain separate.

**Discard** clears the current editor. **Discard draft** removes a held item. Leaving, closing, refreshing or a browser crash can lose all drafts. The page prompts before leaving with unsaved work where browsers allow it. A restored page must load again under the current account. The editor also clears on local sign-out, session expiry and participant change events. Its offline snapshot cannot detect a server-side account change or sign-out in another tab. Close it before sharing the browser or changing accounts.

## HomeServer boundary

HomeServer release `22beb99` restricts `/api/v1/control/private-storage` to its local owner session and same-origin loopback requests. A paired Cloud browser has no private draft transfer path. This page disables network connections through its content security policy and reports no save or backup. The four existing Cloud Chat and phone reply endpoints reject requests marked for private storage with HTTP 409. This rejection is a safeguard for obsolete clients. A client must never send a private payload to Cloud in the first place.

## Verification

Run `node tests/chat-home-r7.mjs` with PHP, SQLite and Playwright Chromium. The disposable account fixture exercises the actual controllers, owner and feed checks, marked request rejection, content security policy, network and storage isolation, cleanup, and return to an existing ordinary draft. Run `node tests/chat-send-recovery.mjs` and `node tests/main-feed-canonical-ui-contract.mjs` for the ordinary editor and sidebar.
