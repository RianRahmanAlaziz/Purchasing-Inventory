# R4-002G — Vehicle loan concurrency regression

Full regression passed per user: 1618 tests / 17280 assertions (464.74s) on 30b13d7. Three real MySQL subprocess races: overlapping approvals, identical handover replay, handover versus cancellation. Isolated committed fixtures and targeted cleanup; testing database guard. Target 1621 pending. Further meter edge cases, overdue custody and return races still need coverage before closure. Formal GA/D10/D11 and scope admin interface pending. No production changes or migrations.

Full regression passed per user: 1621 tests / 17331 assertions (374.16s) on fe8378a. Added three cases: overdue custody blocks next booking until return, competing returns, return after borrower scope revocation. Previous returned KM lower-bound checked. Existing master meter edge cases and explicit rollback injection remain pending. Target 1624.

Full regression passed per user: 1624 tests / 17369 assertions (361.51s) on 26ea00f. Added master odometer lower-bound checks for handover and return, no automatic meter write, synthetic exception after event insert with rollback and same-key retry. Target 1626 pending. Formal GA/PT release gates and scope admin interface remain open.

Full regression passed per user: 1626 tests / 17406 assertions (454.34s) on 5242943. Technical Vehicle Loan checkpoint closed; formal GA/PT release gates and scope administration interface remain open.
