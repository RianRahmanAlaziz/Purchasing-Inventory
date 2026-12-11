# MGA-R2-006B1 — Document requirement and rule workflow

A2 user reports 1026 tests / 9379 assertions / 211.14s on 47a4365. 15 domain integration tests passed per user: 1041 / 9498 assertions / 202.84s on bc6549b.

Two migrations: nullable global unique UUID idempotency_key and fingerprint (legacy both null; new pair length CHECK, no MySQL-only functions); rollback refuses used key. Permission definitions maintenance.documents.rules.propose and maintenance.documents.rules.decide without grants. Existing viewDocuments, vehicle manage/global permissions and active eligible account required for both. Separate maker/reviewer, no self decision even reject. No changes to existing Purchasing role or seed. Hidden keys/fingerprint, immutable proposals/decisions.

ManageDocumentRules::propose(profileId,type,data,actor): row/replayed. Four supported types. Required explicit full config (interval months, check/expiry warning days, applicability, effective_from, reason, UUID); defaults remain UI/reference constants, no implicit overwrite of custom values. Nullable trimmed evidence reference, mandatory for not_required; documentary text not verified file. Reason 10..1000, evidence <=1000, strict unknown fields, warning <28*months, future WIB date. Natural owner from asset. Lock Asset -> Profile -> Requirement -> fresh actor -> proposal/global key. Atomic requirement creation only on valid first submission. Global key canonical fingerprint includes actor/profile/type/full normalized payload; identical retry returns existing even after effective date/decision, fresh authorization; mismatched 409. MySQL duplicate-key race handled by retry. No automatic active rule. Initial/prospective rules must have effective date strictly after today and after all already approved versions, including future ones. Competing pending proposals allowed; cannot approve behind accepted history. Does not store explicit expected prior version; later full config can supersede earlier approved config when effective dates are strictly increasing; reviewer must review full proposal.

ManageDocumentRules::decide(ruleId,approve,data,actor): row/replayed. Same lock order plus rule then fresh actor; approve requires eligible asset/current company, chronology, valid payload, future effective date and strictly later than approved history. Reject stale/inactive proposals with reason, no activation. Same reviewer/outcome/trimmed reason replay, other conflicts. DB transactions retry 3, immutable rows, unique constraints remain last line of defense. Existing B2 resolver uses only independent approved effective rules; pinned check cycle unchanged. No check/expiry reset, no file bytes or notification. Conservative no backdating even initial, no immediate effective day or emergency tightening; formal SOP pending. Reauthorization not full pivot-revocation serialization; global provisional D-11. Existing raw legacy inconsistent histories may require reconciliation.

No HTTP endpoints yet. Domain errors map to 409 later; auth 403, validation 422. B2 evidence submission and verification with uploaded bytes, B3 check approval, B4 REST routes/monitoring, B5 concurrency and rollback/regression gate. No production deployment; formal GA/D-04/D-10/D-11 pending.

## Run development/testing
```bash
php artisan optimize:clear
php artisan migrate
php artisan migrate --env=testing
php artisan test --filter=ManageDocumentRulesTest
php artisan test --filter=DatabaseSeederTest
php artisan test
```
Serial, no migrate:fresh/reset or reseeding. Runtime not executed by assistant; full regression passed per user.
