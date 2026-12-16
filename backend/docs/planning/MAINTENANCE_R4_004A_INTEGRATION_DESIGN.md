# R4-004A — integration design working plan

User approved revised D-06 A–H on 2026-12-16. Production a0e8a9ea2ba431e4c6682dc5721d44be9e034664. Design checkpoint open; no runtime implementation yet.

## Candidate conflict matrix (technical proposal, validate exact actions before coding)

- Existing transfer send / distribution issue / assign: reject conflicting approved booking, outstanding physical loan, nonterminal WO or active disposal for linked assets, subject to precise conflict semantics. Unlinked ordinary Inventory units and consumables retain existing behavior.
- Existing transfer receive and asset return: preserve recovery and completion paths; do not strand physical custody. No automatic ownership change.
- New loan approval/handover and WO conversion/start: inspect linked OfficeAsset status and conflicting disposal/transfer; distinguish legitimate maintenance of damaged or in-use assets from incompatible custody. Do not impose blanket available-only WO rule.
- Disposal request/approval/completion: independent approval, physical release evidence; available -1 via existing ledger, damaged zero, in_use/in_transit blocked; legacy unlinked zero. Exact state machine and cancellation/replay rules R4-005.
- Existing metadata location audit remains; linked serial authority OfficeAsset, reconcile without rewriting history. Actual ownership transfer deferred.

## Lock protocol design gate

Existing inventory actions lock document/company/item/OfficeAsset; Maintenance often locks asset/company/request/WO/item; company deletion locks company then asset. Do not append reciprocal locks without resolving inversion. Evaluate common serialization boundary, lock ordering including multi-item operations, fresh state checks under transaction, deadlock retry, replay before new-state checks where safe, and no nested transaction partial commit. Verify registration and company deletion paths. No final lock strategy selected yet.

## Execution order

004A finalize conflict matrix and locking design from exact source; 004B implement shared guards and existing transfer integration; 004C reciprocal loan/WO/distribution integration and metadata/serial consistency; 004D cross-module regression and audit; 005 disposal design/schema/actions/API/regression. Subdivision is technical proposal, not new business approval. Existing transfer/distribution contracts preserved; no automatic GA approval or role grants. Formal GA/PT release gates and scope admin interface remain open. Smart Salary deferred.

Tests required: linked/unlinked and consumable regression, owner/location divergence, transfer vs loan/WO, distribution vs disposal, rollback/replay, company deletion, multi-item concurrency, inventory:audit. Production DB/runtime not verified. Baseline user reported 1626 tests / 17406 assertions.
