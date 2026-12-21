# Provisional local request review (development only)

User reported 1328 tests / 13239 assertions for intake and read API. This increment adds explicit review permission (no role grants), HTTP review and append-only requested -> reviewed transition for local own-intake only. Global read and global asset-read permissions are required in addition to review; no inferred company scope. Self-review is denied as a conservative provisional choice, not a formal GA sign-off. A reviewer selects an existing active asset; its owner is recorded from master data. Original report remains immutable. Replay acknowledges the original event, not current state. No approval, rejection, external intake, delegated entry, work order, stock or reminder changes. D-07/D-10/D-11/D-13 formal gates remain open.

Run migrations for local and separate testing database using existing project procedure. Run MaintenanceRequestReviewApiTest and full regression. Six new tests target 1334; execution not yet verified. Further concurrency, rollback and permission revocation testing required before release.

## Review API fixture hotfix
User reported focused review test 1 passed / 5 failed (21 assertions, 2.69s) on de96d28: maintenance.requests.review was missing in purchasing_test after the registration test rolled back. Apply the real review permission migration once inside each API test fixture before creating test actors; leave the standalone registration/no-role-grants test unchanged. No production Action, Policy, route, migration or grants changed. The actual review migration must still be applied to deployed/local databases. Full regression subsequently passed per user.

## Regression checkpoint
Full regression passed per user: 1334 tests / 13287 assertions (290.97s) on 6a46caf. Local review API fixture hotfix verified by reported full regression. Formal GA decisions D-07/D-10/D-11/D-13, external/delegated intake, final tenant authorization, decision transitions, rollback/revocation and concurrency coverage remain open; no production approval.
