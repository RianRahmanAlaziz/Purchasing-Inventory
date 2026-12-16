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
