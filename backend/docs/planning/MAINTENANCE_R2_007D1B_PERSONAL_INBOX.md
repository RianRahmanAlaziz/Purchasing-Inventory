# MGA-R2-007D1B — Personal Maintenance notification inbox

D1A passed per user 1197 tests / 11587 assertions / 178.39s on 622ac52. 12 HTTP integration tests passed per user: 1209 tests / 11747 assertions / 231.34s on 6fdb2cc. A–F unchanged.

## Routes
GET /api/v1/maintenance/notifications
PATCH /api/v1/maintenance/notifications/{notification}/read
PATCH /api/v1/maintenance/notifications/read-all

Existing Sanctum/EnsureActiveAccount plus fresh shared-locked user and receivePreventiveReminders Gate for all operations. Existing global service/document read + receive permission required; no history/admin permission needed, no new grants. No recipient override, always own morph class and ID plus type maintenance_preventive_reminder and matching terminal sent event linked to delivery recipient. Foreign, orphan, missing or Purchasing UUID returns 404, unauthorized scope 403. No automatic grant to PIC. Historical notifications remain visible to still-authorized owner even if current stage/config/PIC changed or delivery switch off; this is historical inbox, not fresh eligibility, not tenant authorization. D-11 and role-pivot race restrictions remain release gates.

GET page 1..100000, per_page 1..100 (default 15), unread_only=0/1; reject unknown filters. Stable created_at DESC then UUID DESC, exact total after filter, unread_count across own inbox regardless of page/filter. Existing MySQL index and unique event notification ID. No per-row queries; no query-budget claim yet. Explicit allowlist derives identities/stage from joined ledger; generic title/message reconstructed with same D1A helper; validated optional date/document-type metadata from historical JSON, never raw payload. Read-only GET; no ledger mutations. No-store response. PATCH markRead uses row lock, only changes read_at/updated_at when unread, preserves first timestamp on repeat. PATCH markAllRead updates unread matching own typed sent rows, returns updated_count, repeat no-op. Transactions and shared user locks; no cross-user writes. Concurrent read-all vs new delivery semantics limited to DB statement/transaction timing (no global delivery fence). No user-supplied timestamp or recipient. No reset unread/delete/dispatch API. Existing Purchasing NotificationController and routes unchanged. No migration, seeder, scheduler, queue or production activation.

12 MySQL HTTP tests using actual D1A delivery in rolled-back fixtures: auth, permissions, inactive/role, actual personal inbox, foreign UUID, first read, mark all, pagination, wrong owner/orphan, malformed JSON metadata, Purchasing isolation, historical read and strict filters. Runtime not executed by assistant. D2 durable failure/retry and D3 scheduler/recovery, E concurrency and performance remain open.

```bash
php artisan optimize:clear
php artisan route:list --path=api/v1/maintenance/notifications
php artisan test --filter=MaintenanceNotificationInboxTest
php artisan test
```
Full regression passed per user. No migration/reset/reseed.
