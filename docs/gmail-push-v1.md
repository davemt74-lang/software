# Gmail inbox push for VP3

Use the Google Cloud project that owns the Gmail OAuth client configured in VP3. The Gmail API and Pub/Sub API must be enabled. Use an authenticated, wrapped push subscription. The endpoint for a root installation is `https://vp3.me/api/gmail-push-v1.php`.

1. Create a topic in the OAuth client's project. Grant `roles/pubsub.publisher` on this topic to `serviceAccount:gmail-api-push@system.gserviceaccount.com`.
2. Create a dedicated service account for push authentication. The subscription creator needs permission to act as that account. The project's Pub/Sub service agent needs permission to mint an OpenID token for it. Bind the token creator role on the dedicated service account if needed.
3. Create a push subscription on the topic. Set the HTTPS endpoint, enable authentication, select the dedicated service account, and set the audience to the exact endpoint URL. Start with an acknowledgment deadline of 120 seconds and exponential retry. Keep payload unwrapping off.
4. Deploy VP3, run Database Upgrade, and set the four entries under `connections.gmail.push` in the existing server config. The full resource names include `projects/PROJECT/topics/NAME` and `projects/PROJECT/subscriptions/NAME`. The same settings can be supplied through `VP3_GMAIL_PUSH_TOPIC`, `VP3_GMAIL_PUSH_SUBSCRIPTION`, `VP3_GMAIL_PUSH_AUDIENCE`, and `VP3_GMAIL_PUSH_SERVICE_ACCOUNT` to both PHP web and CLI.
5. Keep the existing cloud Agent worker and phone push cron running. The next eligible scan registers each opted-in mailbox. VP3 renews the watch daily. The Gmail specialist displays the watch state and the last Google signal separately from the last scan attempt and success. Action notifications identify Gmail, and authorized full previews include email details.

## Verify delivery

After a successful scan, send a new email that matches no ignore or priority rule. Confirm one ordinary card in the established private Chat and one Gmail activity alert on the enrolled phone with activity notifications enabled. Tap the alert and verify the subject and sender. Let the timer run and check the card count again. Repeat with a priority-list sender and check the written brief and voice eligibility. Keep Chat closed for the phone test.

If scans are stale, use the scan attempt, trigger, successful scan and next due time to distinguish an idle worker from a failing scan. For a registration failure, check the topic project and publisher permission. For an active watch with no recorded signals, check Pub/Sub delivery metrics, endpoint responses, authentication identity, audience and server forwarding of Authorization. A 503 during concurrent scans or provider backoff requests redelivery. A Google notification or watch receipt never advances the mailbox cursor on its own.

[Google Gmail push guide](https://developers.google.com/workspace/gmail/api/guides/push) · [Authenticated Pub/Sub push](https://cloud.google.com/pubsub/docs/authenticate-push-subscriptions)
