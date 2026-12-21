# R4-002F — Physical custody

Full regression passed per user: 1615 tests / 17246 assertions (478.58s) on 7504703. Handover and return with explicit permission, sequence, reason, decimal KM and condition, server time, atomic event/header and replay. Asset lock and outstanding unique constraint protect custody; scheduled window and borrower entitlement checked at handover. Return may be late. KM evidence validates existing meter chronology and previous returned loans; does not write master meter or daily compliance. This is a technical choice, not a new meter authority; paired master reading integration remains deferred pending explicit permission/source policy. Three feature tests target 1618. Real concurrency and meter edge regression pending R4-002G. No migration or role grants.

Full regression passed per user: 1618 tests / 17280 assertions (464.74s) on 30b13d7.
