# MGA-R2-007C3 — Preventive reminder configuration and history REST API

C2 passed per user: 1169 tests / 11202 assertions / 209.20s on 8c88252. 12 HTTP integration cases passed per user: 1181 tests / 11397 assertions / 212.34s on 68c58cd. A–F remain unchanged.

## Routes (prefix /api/v1/maintenance)
GET/POST /companies/{company}/preventive-reminder-configs
GET /companies/{company}/preventive-reminder-configs/effective
GET /preventive-reminder-signals
GET /preventive-reminder-signals/{signal}
GET /preventive-reminder-signals/{signal}/events
GET /preventive-reminder-deliveries
GET /preventive-reminder-deliveries/{delivery}
GET /preventive-reminder-deliveries/{delivery}/events

Existing Sanctum/EnsureActiveAccount. Config reads require config.view and global vehicle view; publication requires existing config.manage and global manage with strict FormRequest reused Action rules, fresh authorization inside transaction. 201 created / 200 replay / 409 conflict / normal 401,403,404,422. No patch/delete or public collection, queue, retry, manual send routes. New maintenance.preventive-reminders.history.view registered only, requires eligible active account and existing global service schedule/document read. Receive permission alone cannot inspect other recipients/history. Config and history independent. No automatic grants. PT filters not tenant security; D-11 remains production gate. No personal inbox integration yet.

Config history filters enabled=0/1, page/per_page; effective server UTC now with WIB date, missing/invalid/disabled/enabled, no historical query parameter. Serialized config includes explicit GA IDs and publication reason, no user profile. Signal filters owner_company_id, vehicle_profile_id, kind, stage, has_blocked_history=0/1; blocked count is historical, not current absence of recipient. Delivery additionally signal_id, recipient_user_id, repeat_slot, status (pending/queued/attempt_started/retryable_failure/sent/failed/suppressed). Correlated SQL selects terminal outcome first then latest event by ID; no event means pending. Same SQL in selection and bound status predicate, filter before exact pagination. Terminal precedence protects against misleading later imported event; not a full ledger validator or actual inbox verification. Signal events include signal-level blocked and delivery events; delivery events limited to that delivery. Filter event enum; stable ID descending (config date desc then ID desc). Page 1..1e6, per_page 1..100, strict unknown query rejection. No client as-of or history mutation. List counts and data not cross-request snapshot. No per-row status queries; full production workload/index benchmark E pending. Explicit allowlists exclude signal_key, internal details, notification UUID/payload, raw model/credentials/doc bytes. Scope/evaluation_basis indicate recorded history, not current eligibility. private no-store on successful/domain conflict responses; framework errors existing conventions. No scheduler, notification or Purchasing changes.

Tests synthetic ledger and real collector, no actual inbox delivery; publication replay, strict validation, permission separation, current global scope, config version boundary, signal/blocked filter, delivery ledger status/terminal precedence and pagination, no write routes. D requires actual durable queue, kill switch, fresh validation, atomic inbox delivery, failure handling. E concurrency and query budget. Runtime not executed by assistant.

```bash
php artisan optimize:clear
php artisan migrate
php artisan migrate --env=testing
php artisan route:list --path=api/v1/maintenance
php artisan test --filter=MaintenancePreventiveReminderApiTest
php artisan test --filter=DatabaseSeederTest
php artisan test
```
No reset or reseed.
