# VP3 Connected Devices / Device OS
Canonical planning entry point. Status: CD0 discovery complete; the first CD1 connection slice is implemented, with production board/media integration still pending. Read [status](DEVELOPMENT-STATUS.md), [handoff](CD1-ENGINEERING-HANDOFF.md), [security](SECURITY-AND-AUTHORITY.md) and [acceptance](ACCEPTANCE-CRITERIA.md) before coding. [Master](MASTER-SPECIFICATION.md), [audit](CD0-INFRASTRUCTURE-AUDIT.md), [intelligence](DEVICE-INTELLIGENCE.md), [runtime](DEVICE-OS.md), [VPS](VPS-ARCHITECTURE.md), [roadmap](DEVELOPMENT-ROADMAP.md), [decisions](ARCHITECTURE-DECISIONS.md), [agent instructions](AGENT-HANDOFF.md). Proposed contracts are not shipped features. Current source and verified tests supersede historical observations; record conflicts before changing decisions.

[Kit connection and visible diagnostics v1](KIT-CONNECTION-V1.md) adds actual
pairing, installation credentials, sessions, component reports and a private Chat
acknowledgement, exercised by explicit browser/Python simulators. Reported and
physical evidence remain separate. Existing bench firmware is still local-only.

[Live kit diagnostics](KIT-LIVE-DIAGNOSTICS-V1.md) adds an explicit read-only
HomeServer USB gateway for both bench protocols and exact-installation overlays
on the existing Builder diagram. Driver reports and physical acceptance remain
separate; see its current qualification and release gates.

[Guided Connect & Check Kit](KIT-GUIDED-CONNECT-CHECK-V1.md) brings purchased-unit
pairing, independent connection/component checks, private Chat round trips and
credential-free support downloads into the existing My hardware installation UI.

[Hardware Builds HB1](HARDWARE-BUILDS-V1.md) adds the owner 3D kit/build canvas, private storage, SDK service requirements and manual install/update history. It preserves Agent Chat and does not implement CD1 device pairing or firmware execution.

[VP3 Store v1](HARDWARE-STORE-V1.md) is the main VP3 product catalog, cart,
configured physical checkout and order/fulfillment module. Kits appear alongside
manufactured VP3 products and accessories. Each Hardware Builder kit's **Buy this
kit** action opens its listing in the same store; saved custom builds can request
a quote. Sale configuration remains separate from device pairing and SDK execution.

The [component catalog and sourcing review](HARDWARE-KIT-CATALOG-2026-12-01.md)
documents 13 canonical component products, both itemized kits, current supplier
observations, technical specifications and the remaining fulfillment conditions.

[My hardware and Tracky](HARDWARE-OWNED-TRACKY-V1.md) connects verified Store
purchases to distinct owner installation records and saved Hardware Builds.
Existing authenticated HomeServer/Tracky observations can be associated with a
unit. Source activity remains separate from kit pairing and verified firmware.

[Independent SDK and bench-to-production audit](SDK-INTEGRATION-AUDIT-2026-12-01.md) records verified defects, separate readiness scores, evidence and production blockers.
