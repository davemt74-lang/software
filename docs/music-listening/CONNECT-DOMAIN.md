# VP3 Connect domain verification

Standard lets an authorized workspace manager approve a Stoneward installation without an inbound request to the artist site. The installation's claimed hostname stays unverified. Domain verification is a separate check for Enhanced connections. It grants no publishing or listener permissions on its own.

## Install and approve

1. Back up both applications, their databases and Stoneward private storage. Install VP3 Cloud and run **Database Upgrade**. Confirm that the provider at `/api/music-provider-v1.php` reports `connection_v2_ready` and `connection_ready` as true.
2. Install the matching Stoneward update. Close earlier approval windows and reload **Settings → VP3 Connect**. Choose Standard for a new installation or Enhanced for a domain that requires proof. Confirm the exact HTTPS address, workspace and eight-character code before approving. A fresh request replaces the previous request for that installation and expires after ten minutes.
3. Confirm access in Stoneward, select one public recording and test playback. Publishing remains off unless the manager opts in. An approved Standard installation cannot submit public artist details, obtain campaign access, participate in the edition pilot or claim a verified domain in playback attribution.
4. Set Stoneward’s public HTTPS base address and schedule the existing `php cron-vp3-catalog.php` worker at a host-supported interval for unattended renewal. Refreshing the dashboard can also renew. A renewal rotates the encrypted credential in the final seven days of access. Standard lasts 90 days. Enhanced offers 30, 60 or 90 days and rechecks the chosen proof each time. An expired credential requires a new approval.
5. Disconnect in Stoneward or revoke in VP3 **Sites & streaming**. If Stoneward cannot confirm remote revocation, revoke in VP3. A domain change needs new approval. Revoke access at the old address as part of the move.

## Choose an Enhanced method

| Method | How VP3 checks the domain | What to keep available for renewal |
| --- | --- | --- |
| HTTPS | VP3 requests `/api/vp3-connect-domain.php` on the exact artist origin over verified HTTPS, anonymously and without following redirects. | The current challenge must be readable as JSON. A browser challenge or login page prevents verification. |
| DNS | VP3 looks up a TXT record at `_vp3-connect.<artist-hostname>` with the exact value `vp3-connect=<challenge>` shown by Stoneward. | Keep the TXT record in place. Allow time for DNS updates before approval. If a connection is being replaced, keep its previous record until the replacement is confirmed. |
| Managed | VP3 checks the exact hostname and installation against a server-side mapping provisioned by the operator. | Keep the mapping, host address and installation secret consistent. Unprovisioned hosts cannot use this method. |

Choose DNS if the site requires browser verification and you want independent domain checks without changing firewall rules. Use the exact hostname, including `www` when present. Follow the DNS provider's convention for names relative to the zone. A DNS alias that returns the TXT record under another owner does not qualify.

## Provision a managed installation

1. Verify control of the exact artist hostname through the hosting account. Generate a new, unique random 32-byte value encoded as 64 lowercase hexadecimal characters. Treat the encoded string as the installation secret.
2. Set `STONEWARD_VP3_MANAGED_ORIGIN` to the exact HTTPS origin without a trailing slash and `STONEWARD_VP3_MANAGED_CONTROL` to the secret in Stoneward's private service environment. The web process and scheduled worker need the same values.
3. In VP3's private `config.php`, add the following entry to the returned configuration array. Replace the example host and placeholder. Compute the SHA-256 digest over the **64 text characters**, without a newline, using PHP's `hash('sha256', $control)` or equivalent.

```php
'music_connect' => [
    'managed_domains' => [
        'artist.example.com' => '<64 lowercase hexadecimal characters of the digest>',
    ],
],
```

4. Select Managed in Stoneward and approve the workspace in VP3. Keep the secret out of the browser, logs, source control and deployment archives. Each managed hostname requires its own secret. Revoke an existing connection in VP3 before decommissioning or transferring it. Removing a mapping prevents a future domain check from succeeding and does not itself revoke a current credential.

## Local checks

Run `php -d disable_functions=dns_get_record,curl_init tests/music-connect-domain-v2.php` to check all four modes, invalid proofs, challenge handling and error redaction with isolated test inputs. This test does not contact a live DNS resolver or artist site.
