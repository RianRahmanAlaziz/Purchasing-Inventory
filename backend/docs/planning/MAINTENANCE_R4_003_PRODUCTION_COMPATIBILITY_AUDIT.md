# R4-003 — Production compatibility audit gate

## Production compatibility gate — user approved 2026-12-16

Production is the primary ERP reference. Development must extend existing workflows, not duplicate or replace them without explicit approval. Production HEAD inspected: a0e8a9ea2ba431e4c6682dc5721d44be9e034664; development baseline ab20565a9c87f79e21d637ea70b020491575d038; reported regression 1626 tests / 17406 assertions. No production writes.

R4-003 is paused pending compatibility audit:
- R4-003A: inspect existing AssetWorkflow, inventory transfer, distribution, reconciliation, schema and UI/API contracts.
- R4-003B: inspect OfficeAsset/MaintenanceAsset linkage, ownership/location consistency and historical snapshots.
- R4-003C: inspect cross-workflow guards, transaction/lock ordering, existing permissions and regression coverage.
- R4-003D: revise D-06 decision agenda based on evidence; obtain business approval before implementation.

Confirmed from source: OfficeAsset is existing individual asset identity; AssetWorkflow transferUnits changes company on receipt and does not synchronize linked MaintenanceAsset; existing AssetWorkflow is identical across branches. InventoryLedger is unchanged and tracks available office asset units. Assign subtracts one, good return adds one, damaged return adds none. Disposal must not leave a linked OfficeAsset available. No duplicate ledger or independent stock transfer. For linked assets, proposed canonical authority is OfficeAsset and existing inventory workflows; exact synchronization, ownership versus custody, disposal lifecycle and cross-PT authorization require design and approval. Existing paths must not bypass agreed guards. Unlinked legacy assets remain a separate case. Do not silently alter production business rules.

Before each implementation checkpoint verify production HEAD and branch divergence; review affected existing source and migrations; add cross-module tests. Do not merge/deploy without user authorization. Formal GA/PT scope and scope administration release gates remain open. Smart Salary deferred. This is an audit gate, not D-06 approval or a completed compatibility audit.

## R4-003A — production workflow source audit (2026-12-16)

Production a0e8a9ea2ba431e4c6682dc5721d44be9e034664; development 94ab9f1. Static audit, no runtime or production DB access.

Verified identical blobs across branches: TransferWorkflow, routes/api/inventory.php, StoreInventoryTransferRequest, 2026_11_26_120002_create_transfers_and_assets migration, AuditInventory, ReconcileInventory, MultiPtTransferAssetApiTest, MULTI_PT_INVENTORY.md, frontend/app/(cms)/inventory-transfers/page.tsx, frontend/features/modules/constants/apiModules.ts. Prior verified AssetWorkflow, OfficeAssetController, InventoryLedger. DeleteCompany differs and requires R4-003B review.

Existing transfer: draft editable/cancellable, sent deducts source and changes selected available OfficeAsset to in_transit, received credits destination and changes company/status available. No partial receipt; sent cancellation prohibited; return transfer after receipt. Same item/asset identities, whole units, source balance, active company, permission, atomic transactions and replay audit counts. Existing permissions inventory.transfer.view/create/send/receive and assets.view/manage. Existing UI uses inventory/asset-options and asset_ids. No independent approval in TransferWorkflow. Do not duplicate transfer or change contract without approval.

OfficeAsset schema: unique asset_code and source tuple; company/item FKs; status, condition, holder, serial, source; no explicit room/location column. AssetEvent tracks from/to status/company/holder, operation_key, fingerprint and references. Existing audit inventory:audit checks projection, available unit count, transit document count, allowed four statuses, condition/holder, registration history and location. Disposal design must extend audit, API filters, UI and reporting consistently; cannot simply deactivate MaintenanceAsset. ReconcileInventory rejects office_asset. Existing adjustment negative office_asset prohibited.

MULTI_PT_INVENTORY.md explicitly documents permissions cross-PT (not tenant membership), active distribution Preparing -> Completed with legacy endpoints retained, and controlled total available + Sent + in_use/damaged. Verify distribution action actual in C; do not restore old manual flow. No blanket scope changes. Ownership versus custody semantics remain unresolved (existing company_id documented as location). No new business decisions implied.

Existing MultiPtTransferAssetApiTest contains 15 test methods covering GRN, distribution/return, classification, transfer/replay, rollback, cancellation, permissions and asset identity. Existing concurrency and audit tests located but not rerun. R4-003A source audit completed for inspected contracts; remaining detailed distribution action, company deletion, item lifecycle, linkage and cross-workflow tests assigned to B/C. No full frontend/runtime audit or deployment readiness claim. R4-003B next. Baseline user-reported 1626/17406 unchanged.
