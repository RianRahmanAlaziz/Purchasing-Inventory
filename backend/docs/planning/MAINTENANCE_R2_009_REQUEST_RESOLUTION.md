# MGA-R2-009 — Provisional request closure without Work Order

Baseline per user: 1345 tests / 13380 assertions (279.45s) on 0ee9f42, documented on 31ccfce. R2-001 choice B confirms closure without WO with reason and audit, after mandatory independent approval. Development only. Formal D-07/D-10/D-11/D-13 gates remain open.

POST /api/v1/maintenance/requests/{id}/close-without-wo requires reason (max 2000), resolution_note (max 5000), UUID idempotency_key. Strict allowlist, explicit maintenance.requests.resolve-without-wo plus global request/asset read scope. No role grants. Conservative provisional policy: requester/recorder cannot close own report; reviewer or approver with separate resolution permission may close after independent approval. No additional fourth-actor requirement is assumed. Active asset and unchanged reviewed owner required for new closure; replay acknowledges original closure under current authorization without recertifying activity. Local own-intake only, approved -> closed_without_wo terminal append sequence 3, original and approval immutable. Reason and note are stored in private audit data; receipt omits them. No evidence file upload in this increment.

Lock asset -> company -> actor -> request -> ledger, current locking projection, transactional append and UUID conflict/replay. WO domain not implemented: future conversion and cancellation must share the parent lock and enforce no active WO before closure. No stock, finance, meter, reminder or production changes. Eleven new tests target 1356, runtime pending, including rollback/revocation. True multiprocess concurrency and final tenant/source authorization still open.

```bash
php artisan optimize:clear
php artisan migrate
php artisan migrate --env=testing
php artisan test --filter=MaintenanceRequestResolutionApiTest
php artisan test
```

Verify purchasing_test connection before test migration; no reset/reseed.
