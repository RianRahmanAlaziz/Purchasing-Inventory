# MGA-R2-005A — Document requirement and version schema

User confirmed D-04 A–G on 11 December 2026, authorizing schema work. Baseline 919/8550 (195.34s). Formal GA approval and legal evidence remain pending. 12 schema cases passed per user: 931 tests / 8694 assertions / 154.80s on eeffda1.

## ERD
maintenance_vehicle_profiles 1:N maintenance_document_requirements (unique profile/type)
requirement 1:N maintenance_document_rule_versions 1:0..1 maintenance_document_rule_decisions
requirement 1:N maintenance_document_versions 1:0..1 maintenance_document_decisions
document_version N:0..1 previous_version within same requirement (renewal/correction)
users: creator, proposer, submitter, verifier; companies: owner PT snapshot on document candidate.

## Scope
Four slots kir, stnk_registration, stnk_annual, insurance. One primary slot of each type per profile, no extra insurance coverage aggregation. Missing requirement or effective approved rule means unknown, not exemption or valid. Default check interval constants 6/12/12/12 calendar months, warning 14 days/check and 30 days/expiry; no auto inserts or actual expiry calculations. Rule proposal stores applicability required/not_required/unknown, effective date, interval and warnings, maker, timestamp and reason. Non-required requires nonblank evidence reference; one final independent decision and at most one approved rule per requirement/effective date via nullable approved_slot uniqueness; pending derived from no decision. Rejected proposals retained; retry new proposal permitted. Check warning <28*months is a conservative technical bound (not business rule).

Document candidate stores actual issued_on, valid_from, expires_on nullable, optional valid_from_at_utc/expires_at_utc and corresponding source timezone text. Date-only monitoring inclusive WIB; exact instant semantics and zone/date consistency will be validated by B/action, not inferred from strings. Dates may be unknown; do not count incomplete or unverified evidence as valid. Owner PT snapshot refers to asset owner, not necessarily legal holder, separate nullable document_holder_name. Number nullable, evidence reference and notes nonblank; no file path, file upload, auto expiry, check completion or status columns. Reference is descriptive text, not proof of authenticity. R2-006 must link securely uploaded private files and authorize access. Corrections/renewals link prior version within same requirement, immutable row and independent one-final decision. Initial candidates may coexist; approved historical/future versions may coexist. No current-version resolver, automatic activation or unique active coverage slot beyond primary requirement identity yet. B must choose effective approved version deterministically without masking validity gap, validate correction/replacement lineage, ensure no forked approved chain, preserve previous actual dates and no fallback from invalid newer accepted revision. No assumption of legal applicability or legal validity.

Database enforces restrictive FKs, composite proposal/document identity including maker, independent verifier CHECK, rule effective-date identity and one approved slot per date, one decision per candidate, required text and date/UTC-zone pairing, same-requirement predecessor. Does not enforce actor permission/active state, asset type, actual owner consistency, timezone validity/conversion, chronological approval, predecessor approved/acyclic/monotonic chain, or evidence authenticity. Future transactional Actions must enforce these with locks, reauthorization, idempotency and audit. Models guarded and immutable for ordinary Eloquent update/delete; raw SQL, quiet/bulk writes can bypass model guards. MySQL DDL is non-atomic; down checks all tables empty before dropping in reverse dependency order. No seed/permission, no API, no stock/finance/WO/servicing changes. Formal D-10/D-11, coverage policies and notification cadence remain pending.

## Run development and purchasing_test only
```bash
php artisan optimize:clear
php artisan migrate
php artisan migrate --env=testing
php artisan test --filter=MaintenanceDocumentSchemaTest
php artisan test --filter=DatabaseSeederTest
php artisan test
```
No migrate:fresh or reset. Runtime not executed by assistant; user reported full regression passed. R2-005B check history + validity resolver; R2-006 file storage and transactional API; R2-007 reminder. No production merge/deploy.
