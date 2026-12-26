# Changelog

All notable changes to HRIZN are documented here.

## [1.2.2] - 2026-12-26

### Fixed
- Webhooks from HRIZN were rejected with 400 on VCTRbase 1.2.0 and later, so finished or
  failed content did not update, and its feed events and review tasks were never created.
  That release changed what the platform's default verifier
  signs; HRIZN signs the raw request body only
  ([its documentation](https://api-docs.hrizn.io/webhooks)). The plugin now asks for the
  body-only verifier when it registers.
- Existing installs are repaired by the update itself (a migration), in every tenant. The
  webhook URL and signing secret do not change.
- **Register Webhook** returned a 500 when the site address was not public `https`. It now
  answers 412 and says what to change, before creating or replacing anything.
- **Send Test** always said the event was sent. It now shows an error when HRIZN reports that it
  could not deliver it ([its documentation](https://api-docs.hrizn.io/api-reference/webhooks/test)).

### Notes
- **Check your HRIZN subscription after updating.** HRIZN switches a webhook off after 10
  failed deliveries in a row, and the update cannot switch it back on. If events still do not
  arrive, enable the webhook in the HRIZN dashboard, or press **Register Webhook** in the
  HRIZN settings. Events HRIZN gave up on while it was failing are not sent again by this update.
- Requires VCTRbase 1.2.0 or later. On an older version the update stops with a message and
  leaves 1.2.1 in place.
- Replays: HRIZN sends no signed timestamp or delivery-id header, so there is no time window.
  An exact copy of a delivery is dropped as a duplicate, and any change to it breaks the signature.

## [1.2.1] - 2026-08-22

### Fixed
- `HriznRelation::VEHICLE_TARGET_TYPE` now aliases core `EntityType::INVENTORY_VEHICLE`
  (`inventory.vehicle`) instead of the drifted literal `inventory_vehicle`, so HRIZN's
  vehicle EntityReference edges use the canonical value every sibling plugin queries.
  Code-only per owner decision — pre-existing rows keep the old value (no back-migration).

## [1.2.0] - 2026-08-17

### Changed
- Inbound webhooks now run entirely on core's Integration Fabric. The hand-rolled
  receiver, signature verifier, and public route (`/integrations/hrizn/webhook/{token}`)
  are removed; the HRIZN platform now posts to core's public ingress
  (`/api/webhooks/inbound/{slug}` → `InboundWebhookManager`), which resolves the tenant
  from an opaque per-tenant `WebhookEndpoint` slug, verifies the HMAC (core
  `HmacSha256Verifier`, `sha256=` scheme unchanged), enforces freshness, and dedupes
  replays. A synchronous listener (`HandleInboundWebhook`) runs the six lifecycle
  handlers inside the resolved tenant scope. **Operators must re-register the webhook**
  (Settings → register) to obtain the new slug-based callback URL.
- Each inbound webhook dispatch is recorded as a core `IntegrationRun`
  (`integration_type='hrizn_webhook'`, no cadence), so failed processing is now a
  durable, tenant-scoped record instead of a log line only.
- The per-tenant webhook signing secret moved out of the encrypted plugin namespace
  onto the core `WebhookEndpoint` (`secrets.signing_secret`, encrypted at rest);
  `removeApiKey` deactivates the endpoint so a disconnected tenant stops accepting
  deliveries.
- The content↔vehicle link relation verb now comes from core
  (`App\Support\EntityRelation::COVERS`); byte-identical on disk.

### Notes
- Zero core changes. No new plugin tables/migrations — the Fabric tables
  (`integration_runs`, `webhook_endpoints`, `webhook_deliveries`) are core-provisioned.

## [1.1.1] - 2026-08-05

### Changed
- `HriznDirectory::contentHealth` — renamed the `complianceFlagged` result key to
  `complianceNeedsAttention` to remove an ambiguity: the bucket counts rows needing
  a human look (`pending` awaiting verification OR `flagged`/`fail`), not strictly
  compliance failures. Added a doc-comment on the method spelling this out. This
  seam is new in 1.1.0 with no external consumers yet, so the key was renamed rather
  than left misleading.
- Strengthened the content↔vehicle link test to assert the persisted
  `entity_references` edge directly (`source_id` equals the local content id, plus
  `source_type`/`relation`/`target`), not only via the `linkedVehicles` round-trip.

## [1.1.0] - 2026-08-05

### Added
- Content-lifecycle events: when the HRIZN platform finishes an article, a feed
  event is raised and a "review & publish" task is created and assigned to the
  staff member who requested the article; a high-priority feed event is raised
  on content-generation failure; a "research ready" feed event is raised when an
  IdeaCloud completes.
- Content↔vehicle linking: `modellanding`/`comparison` articles can be linked to
  an inventory vehicle by VIN at generation time; linked vehicles surface on
  content detail (`linkedVehicles`).
- `HriznDirectory` — a PII-free, per-rooftop content-health seam (`contentHealth`,
  `contentFor`) for cross-plugin/manager consumption.
- Content UI: an optional vehicle picker for vehicle-specific article types,
  "Ready to publish" and linked-vehicle badges, and a
  `GET /api/v1/hrizn/vehicles/search` passthrough to the inventory directory.

### Notes
- All new cross-cutting effects are best-effort and degrade gracefully when
  inventory-hub is not installed. Zero core changes.
- Intelligence-recommendation events were evaluated and deferred: HRIZN has no
  recommendation webhook and no local mirror, so proactive rec-events would
  require added delta-detection state.

## [1.0.0] - 2026-07-14

### Added
- First-party PHP-native plugin scaffold extracted from the VCTRbase monorepo
  (`plugins/hrizn`), reshaped as a standalone signed release repo in the
  `Vctrs\Plugins\VbHrizn` namespace (kebab-cases to the install slug `vb-hrizn`,
  which the host's `RuntimeAutoloader` maps for autoloading).
- IdeaClouds — keyword-set IdeaClouds with create/list/show and admin
  soft-delete/restore (`HriznIdeacloud`, `IdeacloudController`,
  `IdeacloudAdminController`).
- Content library — generated-content store with list/show and admin
  soft-delete/restore (`HriznContent`, `ContentController`, `ContentAdminController`).
- Intelligence read endpoints against the HRIZN platform API
  (`IntelligenceController`, `HriznClient`).
- Settings — encrypted API-key store, content-generation defaults, and per-user
  notification preferences (`SettingsController`).
- Overview page and four dashboard widgets: total IdeaClouds, latest content,
  content by type, recent IdeaClouds.
- Release tooling copied from the vb-prana-buzz skeleton: signed release artifact
  via `tools/sign.php` + `tools/verify.php`.

### Divergences from the in-monorepo plugin
- Migrations reproduce the platform's fail-closed tenant row-level-security posture
  (per-table `tenant_type`/`tenant_id`, composite tenant FKs, `FORCE ROW LEVEL
  SECURITY`).
- `/api/v1/hrizn/*` returns the canonical `ApiResponse` envelope and is session-authed
  through the host `session-api` group (Sanctum SPA cookie + tenant context + RLS GUC),
  not Bearer tokens.
- Public HMAC webhook receiver (`WebhookController` + `HriznWebhookSignature`) for
  platform lifecycle events, backed by a per-tenant encrypted secret store.
- `HriznResponse::guard` now emits the canonical `ApiResponse` error envelope
  (`{traceId,data:null,status:error,error}`) so the vendored `@vctrs/plugin-ui`
  client kit can unwrap failures. The former `code` field returned on
  `HriznApiException` is dropped — `ApiResponse::error` carries only the `error`
  message (the code was unused by the reference frontend).
