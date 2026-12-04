# Shared-list follow-through

Owner controls stay in the existing Tasks & Lists specialist popup. Phones use
Requests → Shared lists. This extends the V3 grants and canonical tasks.

| Section | Target | Required software evidence |
|---|---:|---|
| Assignments | 10/10 | Owner assigns a current check-enabled grant or clears it; competing claims serialize; stale revisions fail; credential rotation and revocation fence reads, writes and replay; membership and source policy remain current |
| Fast responses | 10/10 | Claim, Done, Blocked and text reply use real endpoints and durable receipts; voice commands use the existing capture lease; unknown speech remains editable; navigation cancels capture; desktop and mobile stay in existing surfaces |
| Reminders and notifications | 10/10 | Personal calendar-day reminders 1–30; bounded existing CLI worker; list and holder opt-ins; quiet hours; source checks at enqueue, send and open; no duplicate schedules/push; truthful queue/display states; completed or reassigned tasks suppress obsolete alerts |
| Specialist reporting and delivery | 10/10 | Current completed/blocked/overdue/urgent reports in Tasks and Top of Mind; explicitly selected private Chat; no token/provider calls; owner-only projection; source revalidation; native MySQL races and rollback; canonical release manifest and hosted checks |

Scores are earned by passing the exact revision's acceptance and regression
checks. Real microphone capture, installed cron and physical phone push remain
deployment acceptance. No feature enables an existing background worker or push
subscription. The owner opts into list alerts/Chat updates and each phone opts
into receiving that list's alerts.
