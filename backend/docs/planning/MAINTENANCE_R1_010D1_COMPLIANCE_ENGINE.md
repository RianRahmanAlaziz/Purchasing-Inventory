# MGA-R1-010D1 — Pure daily compliance decision

C2 baseline reported by user: 722 passed / 6761 assertions (105.83s) on 0ae6444.

D is split into D1 pure decision and D2 query/API integration. D1 adds EvaluateDailyVehicleCompliance and 23 unit cases. Target 745 tests, pending execution. No migration, new endpoint, permission grant, notification or production change.

## Decision contract

Caller must provide date-effective enrollment and calendar statuses and a validated approved exemption; no current-master inference. Date is WIB, as_of is an absolute instant, daily measurement window is half-open, cutoff 16:00:00 WIB inclusive. Only odometer logs with measurement and original entry not after as_of count; null original entry is retained as coverage but not proof of timeliness. Impossible entry chronology (entry before measurement) is treated as unreliable, conservatively. A proven timely log wins even if other logs are unreliable; otherwise unreliable evidence prevents a late classification. Corrections must not replace original created_at. Coverage independent of obligation. Future obligation date and invalid evidence status rejected.

D2 still must resolve enrollment-linked calendar (not current owner inference), holiday attestation, exemptions, historical roster, original timestamp evidence, PIC, scoped authorization and filter-before-pagination. Preserve GET /operational-control preview. No reminder in D1; E remains manual, F integration/concurrency/regression gate. D-10/D-11, lifecycle and formal GA sign-off remain open.

## Tests

```bash
php artisan test --filter=EvaluateDailyVehicleComplianceTest
php artisan test
```

23 cases (21 data rows and two invalid-input tests). Run full suite serial on purchasing_test. Runtime not verified by assistant.
