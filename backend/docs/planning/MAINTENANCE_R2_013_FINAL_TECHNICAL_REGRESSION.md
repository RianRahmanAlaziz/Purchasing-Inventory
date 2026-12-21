# MGA-R2-013 — Targeted final technical regression

15 December 2026. Full regression passed per user: 1497 tests / 15410 assertions (308.16s) on d7216ee. Source audit on d7216ee, current local-intake linked WO MVP; Smart Salary deferred per CR-2026-SCOPE-01. No new production code, permission, schema or workflow. R2 technical acceptance is conditional on focused and full regression results; business and release acceptance separate.

## Coverage reviewed
| Existing requirement | Evidence (test source, full suite reported passing; not independently rerun) |
|---|---|
| Preventive service / calendar and due boundaries | Existing R2-002..004 suites, MaintenanceServiceConcurrencyTest |
| Document expiry, forbidden file, integrity and independent decisions | AccessMaintenanceDocumentFileTest, MaintenanceDocumentFileMonitoringApiTest, MaintenanceDocumentConcurrencyTest, InspectMaintenanceDocumentFileTest |
| Reminder dispatch/replay | PreventiveReminderConcurrencyTest and R2 reminder regression suites |
| Intake dedupe, authorization, state guards | CreateLocalMaintenanceRequestTest, request review/decision/conversion/cancellation tests |
| WO state, assigned access, rework, cancellation/replacement, audit, evidence | MaintenanceWorkOrderAssignmentApiTest, MaintenanceWorkOrderExecutionApiTest, MaintenanceWorkOrderVerificationApiTest, MaintenanceWorkOrderCancellationApiTest, MaintenanceActivityHistoryApiTest, MaintenanceAssignedWorkOrderApiTest, MaintenanceWorkOrderEvidenceApiTest |
| External dedupe | Deferred with Smart Salary; local intake replay covered, do not claim external coverage |

## New targeted tests
MaintenanceWorkOrderFinalRegressionTest: independent PHP processes and MySQL connection, barrier synchronized using existing document race harness pattern, committed isolated fixtures on purchasing_test only, serial; isolated private local disk in system temp, fixture-specific cleanup guarded by environment checks. Start vs cancel; competing replacement conversion; identical completion replay; close vs rework; optional evidence vs close including file presence/absence and linked state; assigned-list query-budget regression (<=32 Maintenance queries for two returned active WOs plus one lookahead, no predecessor history). Worker status 201 = new event, 200 = replay (internal convention, not HTTP contract). Verify parent and WO projection, event count, at most one non-cancelled WO and paired ledger fingerprint where appropriate; assert Inventory/asset-event counts unchanged at teardown. Unexpected SQL/runtime errors fail tests, not converted into a successful conflict. Query budget is a small-fixture regression threshold, not a production latency or scale claim. Does not exhaust all possible interleavings, or large predecessor histories.

Full regression passed per user: 1503 tests / 15533 assertions (304.35s) on 87948e0. Six new tests passed as part of the reported full suite. Technical R2-013 checkpoint accepted within current MVP scope; no independent runtime verification by assistant. No migration. Run serial: php artisan test --filter=MaintenanceWorkOrderFinalRegressionTest then php artisan test. Do not run against production, do not reset DB. Existing formal GA/PT/actor scope, mandatory evidence, standalone/on-behalf, production UAT/backup/restore, real benchmark and orphan reconciliation remain open. No Smart Salary work. On green, record technical R2 checkpoint with explicit deferred scope; transition to R3 decision review D-08/D-09/D-12 before stock mutation. Do not claim business-complete or enable production.
