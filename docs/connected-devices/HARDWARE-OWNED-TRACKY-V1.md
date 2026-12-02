# My hardware and Tracky observations v1

## Authorized scope

David requested the next purchase-to-installation milestone and explicitly
identified `/tracky.php` and the Cloud/HomeServer Tracky system for integration.
This implementation connects Store purchases, private Hardware Builds and
existing HomeServer observations. It does not implement the proposed CD1 wire
protocol or claim that a purchased kit has authenticated itself.

Baseline: software `c0cc14896556fa341564cdc1256351ebed257431`, including Store
PR #1027 and scheduled-call PR #1028. HomeServer source reviewed at Otro
`ed3249d111f36ea1d7a7b4a4a57535930b4f0983`.

## Purchase-backed hardware

The verified Stripe reconciliation path invokes the owner register in its
existing transaction after recording `payment_verified`. The register requires
a purchase, a payment identity, a paid timestamp and that server event. Browser
redirects, manually supplied paid flags, quotes, and initial late/reversed
payments cannot establish purchase-backed ownership.

Identity is deterministic from order ID, immutable order-line ID and unit
ordinal. Each kit or manufactured-product unit has its own record. Loose
components are grouped by purchased line and retain their quantity. A kit's
included components remain itemized purchase provenance; they are not counted
again as separately bought inventory.

Three additive tables store order registration markers, owner units and
installation history. Registration holds the same order lock as payment
reconciliation and can safely repeat. First-page owner POST reads reconcile a
bounded backlog of earlier verified purchases. Cursor pages remain read-only
and retain the pending-backfill flag; they do not insert new records above an
existing page boundary. Schema installation is restricted to
Setup/Database Upgrade; no ordinary read performs DDL.

New checkout snapshots freeze `kit_id`, `purchased_builder_draft` and the
Builder catalog version alongside the existing canonical component snapshots.
Automatic build creation requires component references, quantities and included
parent relationships that match the reviewed standard kit. An edited component
composition requires explicit reviewed linking even if the old kit ID remains.
Original orders remain immutable. Legacy purchases can use an already frozen
attached build draft; a missing historical configuration requires the owner to
link a reviewed saved build. Current catalog contents do not fill missing
historical facts.

Refunds and commercial review remain visible through the original order. They
do not erase installation records, imply receipt of a physical return, or
automatically revoke an independently authorized HomeServer.

## Installation records and Builder

Each unit records name, location, owner-reported receipt, installation status,
notes and substitutions. Writes use expected revisions, support an identical
lost-response retry, and append history. Purchased contents remain separate
from later setup changes.

A unit can create its own saved build from its purchased configuration or link
an existing owner build at a reviewed revision. A build cannot serve as the
mutable configuration of two purchased units. Linked Builder edits append the
exact configuration and revision to the unit's installation history. Manual
SDK reports remain labeled manual; they do not establish a verified running
version or executable installation support.

The My hardware canvas uses the existing Chat workspace, composer and Agent
orb. Entry points are provided in Store, Hardware Builds and Tracky. Switching
between these workspaces preserves owner-bound unsaved build edits. Account or
participant changes discard the previous scope's pending UI state.

## Reused Tracky/HomeServer boundary

The existing `/api/tracky-sync-v270.php` accepts `physical_context.v1` through
the HomeServer HTTPS bearer/session and `X-HomeServer-Device` identity. The
bridge selects an existing owner reporting site and, optionally, an exact
permitted native source in the mirrored fleet diagnostics. It reads installed
Cloud tables and leaves native credentials, physical authority, approvals and
sensor consent untouched.

Relevant current HomeServer sources are
`app/services/tracky_physical_context.py` and
`app/services/tracky_federation_fleet_health.py`. The fleet report currently
describes the local HomeServer; it is not an embedded-kit telemetry registry.
Native room-device automation and hardware adapters exist, but their existence
does not establish an exported per-kit runtime signal. No HomeServer code or
installer change is needed for the present association/read integration.

The UI therefore distinguishes:

| Information | Authority |
| --- | --- |
| Paid purchase and shipment | Verified Store order |
| Receipt, installation and substitutions | Explicit owner report |
| Saved configuration and reported SDK version | Owner Hardware Build |
| Site contact and activity | Existing authenticated HomeServer sync |
| Native source diagnostics | Permitted HomeServer fleet report |
| Purchased kit pairing and verified SDK | Not established by this integration |

Tracky plugin access, current account authority and native session identity are
checked before exposing sources. Unsupported/missing sources, revoked sessions,
unavailable schema, future timestamps, stale observations and unreconciled
connections do not become current-device claims. Exact native source selection
never falls back to all site activity.

The event reader uses the existing governed-event validation, rejects raw/local
perception content and excludes Agent Eyes scene-share observations. Output is
bounded to 25 events per response, a 200-row scan and a 30-day retained view,
with owner-scoped history cursors. Source activity is labeled with its actual
site/native origin and event timestamps. Refresh reads the mirror and never
requests new capture or physical action.

## Verification and release

Acceptance is added to the existing Section 15 workflow rather than a new
workflow. It includes purchase and setup behavior, SQLite and native MySQL,
concurrent registration and stale/replayed changes, Tracky source/privacy and
freshness cases, fresh/populated/missing-table Upgrade behavior, retained
Store/Builder behavior and desktop/mobile Chat browser journeys.

The production package verifies every new runtime file and includes
`docs/HARDWARE-OWNED-DEPLOY.txt`. Current local/hosted test results and the actual
PR/merge state are recorded in [living status](DEVELOPMENT-STATUS.md); this
scope document does not substitute for executed evidence.

## Remaining connected-device work

Direct kit identity, per-installation credentials, embedded SDK artifacts,
hardware-specific runtime reporting and physical acceptance remain separate
engineering work. Reuse the native HomeServer device/room adapters where
appropriate, and preserve their local authority. The present source association
must never be promoted into kit pairing or firmware verification without that
evidence.
