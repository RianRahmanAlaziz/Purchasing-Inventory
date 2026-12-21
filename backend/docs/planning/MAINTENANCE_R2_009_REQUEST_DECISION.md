# MGA-R2-009 — Provisional local request approval/rejection

Baseline per user: 1334 tests / 13287 assertions (290.97s), hotfix 6a46caf; docs 68a4aa8. R2-001 user-confirmed mandatory independent approval is preserved; formal D-07/D-10/D-11/D-13 and external/delegated intake remain open. Development only. No role grants or production approval.

POST /api/v1/maintenance/requests/{id}/approve and /reject accept reason (required, max 2000) and idempotency_key (UUID). Strict allowlist; actor, target status, reviewed asset and PT are server derived. Separate explicit approve and reject permission definitions plus global request and asset read scope; no review permission implied. No requester/recorder/reviewer decisions. Only local own-intake; only reviewed -> approved/rejected; active asset and unchanged reviewed ownership required for new decisions (including rejection, conservative pending scope policy). No edits to original report. Append sequence 2; current locking projection, asset/company/actor/request/ledger lock order, transaction and unique replay conflict. Replay reauthorizes and acknowledges recorded event rather than recertifying asset activity. Permission fixture applies actual review and decision migrations in rollback transaction, separate no-grants test remains independent. HTTP 200 initial/replay, 401 guest, 403 unauthorized, 404 missing, 409 conflict, 422 invalid.

Full regression passed per user: 1345 tests / 13380 assertions (279.45s) on 0ee9f42. Eleven new MySQL feature tests included; runtime executed by user, not assistant. Rollback injection, revocation and maker-checker coverage included. True multi-process concurrency, legacy/corrupt ledger edge cases, final tenant/source policy and no-WO closure still pending. No WO, stock, finance, notification or production changes.

```bash
php artisan optimize:clear
php artisan migrate
php artisan migrate --env=testing
php artisan test --filter=MaintenanceRequestDecisionApiTest
php artisan test
```

Use existing isolated purchasing_test procedure and verify connection before testing migration; never reset/reseed operational data.

## Next checkpoint
Provisional approved -> closed_without_wo transition with independent explicit authorization, required reason and resolution note, immutable ledger, idempotency and scope validation. Formal GA sign-off, external/delegated intake and true concurrency remain open. No production activation.
