# R4-002G — Vehicle loan concurrency regression

Full regression passed per user: 1618 tests / 17280 assertions (464.74s) on 30b13d7. Three real MySQL subprocess races: overlapping approvals, identical handover replay, handover versus cancellation. Isolated committed fixtures and targeted cleanup; testing database guard. Target 1621 pending. Further meter edge cases, overdue custody and return races still need coverage before closure. Formal GA/D10/D11 and scope admin interface pending. No production changes or migrations.
