# Cloud and HomeServer R7 workspace exchange

Both Cloud integration lines share the approved R7 projection and privacy policy. Keep the following files identical across the two lines until the branches are integrated.

- includes/homeserver-workspace-sync-v1.php
- includes/workspace-sync-fields-r7.php
- includes/workspace-private-media-v1.php
- includes/workspace-native-actions-v1.php
- phone-files-store-v1.js
- tests/workspace_sync_v1.php and tests/vp3-recovery-privacy.py

## Upgrade behavior

The workspace catalog sends only registered, visible columns. It omits unregistered tables even from the unavailable list. Approval of a new field needs an explicit change to both schema maps. Existing owners, device permissions, downloaded copies and databases stay in place. There is no pairing migration.

A new canonical projection prefix changes the cache digest. An earlier Cloud snapshot or attachment request has to restart with a fresh prepare. Only authenticated R7 multipart uploads can persist incomplete fragments. An older peer can still submit a complete small message in memory if every field passes validation. An unsupported multipart sender must upgrade to R7. Keep existing copies until a full exchange succeeds.

Cloud, Phone Files and HomeServer classify protected materials using names, media types, structured fields and byte prefixes. Saved receipts and retry downloads carry explicit markers. They belong in the owner's recovery set. Preserve historical copies with their original filenames. An old unmarked receipt renamed to an ordinary document can be indistinguishable from a legitimate checksum. Keep those outside generic file sync. These checks do not remove historical items from a server or rewrite an existing backup.

## Rehearsal

Use the corresponding HomeServer integration checkout and a disposable profile. Run the following from the Cloud checkout with HOME_TREE pointing at HomeServer. The two final tests use local fixtures and a loopback HTTP server.

```sh
export VP3_CLOUD_SOURCE="$PWD"
php tests/workspace_sync_v1.php
php tests/workspace_native_actions.php
python3 tests/vp3-recovery-privacy.py
python3 "$HOME_TREE/tests/workspace_projection_r7.py"
python3 "$HOME_TREE/tests/workspace_sync_r7.py"
python3 "$HOME_TREE/tests/workspace_sync_http.py"
```

Only set VP3_WORKSPACE_MYSQL_DSN for a fresh disposable database. These tests create fixture tables and drop test tables. Keep the previous code and verified recovery copy for rollback. After reverting code, refresh the Cloud projection before resuming clients. Do not downgrade the client's retained trust history or enable production issuance.
