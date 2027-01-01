# R7 Cloud private drafts, worker execution and incidents

This change uses the existing Cloud account, workflow engine, HTTPS session, approvals and HomeServer capability registry. The interoperability target is HomeServer R7 at `22beb998882bab110912e6913cf81c79b108ba29`. No new pairing, credentials, production scheduler changes or routine database migration are needed for a current installation.

## What the owner sees

1. **Private draft** opens an isolated Main Feed editor. Drafts last only in the open tab. Closing or refreshing can lose them. The Cloud editor has no supported path to the local HomeServer vault. See [private drafts](private-draft-r7.md) for sign-out and storage limits.
2. **Agent Workflows** offers **Find local models** on eligible HomeServer priorities with durable jobs enabled. Picking an Ollama model constrains only that job. Leaving the default uses the PC's local default. Ordinary Cloud priorities and the Chat model choice stay independent. A previously loaded Chat inventory may need a refresh.
3. **Execution history** reports completion or a reason to wait or review. It contains no generated answer from the local worker. A missing named model stops execution. A lost response triggers a status lookup for the same operation. An unresolved result requires review.
4. **Private incidents** stay on the trusted HomeServer channel. The Cloud bell, browser and phone push, return digests, voice and notification history exclude those records. See [incident delivery](private-alerts-r7.md).

## Workflow execution

The existing source rule identifies HomeServer priorities by a `homeserver_` prefix or `local_private` in the source. The server looks up the priority by account, key and revision. A model selection cannot change the target or overwrite an existing choice. The owner can explicitly delegate eligible ordinary work through the existing controls. Cloud handles inspection, preparation of the plan and verification. R7 executes only the approved local step.

| Capability | Local work |
| --- | --- |
| `agent.next_action` | Prepare a proposed next step |
| `calendar.review_conflict` | Review a calendar conflict |
| `calendar.prepare_commitment` | Prepare for a commitment |
| `scheduling.prepare_followup` | Draft a follow-up |
| `commerce.review_next_action` | Review the next commerce action |

These tasks grant no authority to send a message, change a calendar or complete a sale. The existing `agent-worker-v1910.php` runner must cover both Cloud and HomeServer work through `--executor=all` or separate `--executor=cloud` and `--executor=homeserver` runs. The minute runner alone skips HomeServer work.

The original workflow remains in Cloud. Its creation event records the optional model constraint. The relay queues a short-lived reference to the current claim. At pickup Cloud rechecks the live account, connection, session, approval, lease, action and choice and reconstructs the instruction. Completion requires a matching operation and local receipt with zero Cloud debit. Cancellation and revoked authority block pending delivery and late results. They cannot undo computation already begun on the PC. A recovered lease checks status without submitting again.

## Rollback and verification

For a simultaneous downgrade of Cloud and HomeServer, stop workers and drain outstanding requests first. Old receivers can ignore model restrictions. While the current Cloud code is available, an operator with database trigger privileges can run `php tools/homeserver-model-rollback-r7.php install` and then `php tools/homeserver-model-rollback-r7.php check`. Keep the guard during the downgrade. If verification fails, keep Cloud current. No web request installs a trigger.

The R7 integration workflow exercises the existing Cloud and native code against disposable accounts, a loopback HTTPS session and a simulated Ollama endpoint. The worker test checks the five mappings, explicit delegation, a missing model and exact usage receipts. Queue tests exercise cancellation, stale leases, changed approvals, timeouts, disconnects and late results. Browser tests use synthetic messages and simulated push. Physical device delivery, live inference quality and hardware recovery need separate qualification.
