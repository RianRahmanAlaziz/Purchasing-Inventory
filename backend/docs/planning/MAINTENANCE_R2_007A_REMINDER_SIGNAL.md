# MGA-R2-007A — Preventive reminder signals and decision agenda

R2-006B5B full regression passed per user: 1107 tests / 10737 assertions / 263.07s on fd9b4a9. Benchmark budget assertions pass in full suite; individual measured query/time lines not provided. Formal release gates remain open.

## Basis
Draft RPD Maintenance GA v1.0 FR-04/05, VEH-03..09; D-02/D-03 service triggers and D-04 confirmed warning defaults/config. Existing R1 operational-control reminder stays manual and separate. No assumption about "Whatsup" integration or recipient identity. RPD requires approval of thresholds/cadence. No automatic delivery authorized yet.

## Implementation (not dispatch)
ProjectPreventiveReminderSignals consumes trusted server-side resolver snapshots only. One service signal per open cycle and aggregate due_soon/due/overdue stage; require active asset, positive IDs, verified baseline and pinned rule, at least one matching known target/current trigger. Preserve existing due precedence, no warning if aggregate unknown. Expiry signals expiring_soon/expires_today/expired for current approved selected version and required applicability. Check signals due_soon/due/overdue for approved completed check and pinned rule. Independent clocks; no automatic notification for unknown/missing/not_required/not_yet_valid/normal/valid, no assumed deadline. Missing/unknown remain visible in existing monitoring. Inactive excluded. No new thresholds or date calculations except defensive validation. No raw client input, storage access or free text. Pure projection not proof of fresh authorized evidence; future recording Action must re-resolve under appropriate locks and authorize recipient/scope. No real DB unique constraint or send guarantee yet.

Identity v1 SHA256 canonical ordered tuple [namespace,kind,owner_company_id,asset_id,vehicle_profile_id,subject_id,baseline_id,stage]. Service subject=plan, baseline=open cycle; expiry subject=requirement, baseline=accepted document version; check subject=requirement, baseline=verified check. Changes in observation time, measured reading and config warning do not create same-stage new identity. New cycle/version/check, owner or stage creates distinct identity. This is a candidate grouping key, not a delivery idempotency key or a once-ever policy. Correction version is new identity. Owner transfer must still follow D-06/D-11; no transfer flow implemented. Re-entry into same stage keeps key, even if temporary correction removed condition; recurrence policy pending. Do not derive a delivery claim from this key. Later recipient/channel/cadence slot and unique delivery identity plus outbox and retry need design.

## Decision agenda (confirmed by user 11 Dec 2026; formal GA sign-off pending)
A. Recipients: GA designated for owner PT and optionally active vehicle PIC; explicit authorized mapping, no guessing from default company or all admins; missing recipient blocked and visible. Document ownership vs asset PT distinct. Formal tenant scope pending.
B. Channel: in-app first using existing notification capability only after RBAC/recipient scope agreed; no external email/WhatsApp/Whatsup until explicitly enabled and verified. Keep manual logging separate from actual delivery.
C. Cadence: proposed one daily scan at 08:00 WIB (calendar days including holidays, no workday postponement of actual expiry); exact-time expiry evaluated at scan time, not promise of instant notification. Alternative scan hourly with same dedupe policy. No schedule registered.
D. Dedupe/escalation: proposed once per stage/recipient/channel; optional overdue repeat every 7 calendar days after initial overdue delivery, with explicit repeat slot, never on every scan. No implicit sending of skipped stages; current stage only. Decision needed for same-stage reentry/corrections, reassignment and warning version changes.
E. Unknown/missing: existing monitoring + manual follow-up initially; optional separate data-quality notification later, not due/expired. Inactive/not_required no preventive dispatch. Recheck fresh current state and recipient before actual send; stale candidates suppressed with reason. Do not erase historical events.
F. Delivery reliability: transactional intent/outbox, queue after commit, worker rechecks current state and scope; attempt log, bounded retries, failed/manual review, no secrets or document bytes. Exactly-once external delivery cannot be promised without provider idempotency; distinguish queued/authorized/sent/failed, no fabricated delivery. Separate formal approval for retry/cadence and external providers.

## Testing
25 unit cases using real pure due/validity evaluators and synthetic resolver-shaped snapshots; guard active/required/identity, precedence, independent clocks, exact expiry, stable grouping keys and allowlist. No database or external I/O. Runtime not executed by assistant. No migration, endpoint, scheduler, grants, notification delivery, stock or production changes. R2-007B history/config after policy decisions; formal GA D-04/D-10/D-11 and production gates still open.

```bash
php artisan optimize:clear
php artisan test --filter=ProjectPreventiveReminderSignalsTest
php artisan test
```
User reports full regression passed: 1132 tests / 10802 assertions / 224.22s on 245a213. All 25 added unit cases passed per user. No reset/reseed.

R2-007A technical gate passed. User explicitly approved A–F on 11 Dec 2026: designated owner-PT GA and vehicle PIC, in-app first, daily 08:00 WIB including holidays, once per stage then overdue/expired every 7 days, missing/unknown manual follow-up, queue after commit/bounded retry/failure history. Formal GA sign-off and D-11 remain open. R2-007B schema implemented; no scheduler or delivery yet.
